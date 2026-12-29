<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * HTTP 安全响应头契约：
 *   - SecurityHeaders 是 /app/ 域头清单唯一 SSOT（此前 Response/admin 两份手抄已漂移，
 *     admin 缺 Permissions-Policy、health.php 全裸）。
 *   - HSTS 仅在 HTTPS 请求下发出。
 *   - 三入口（前台 Response::send / admin/index.php / admin/health.php）全部接线。
 */
final class SecurityHeadersContractTest extends TestCase
{
    public function testBaselineHeadersCoverClickjackSniffReferrerAndPermissions(): void
    {
        $headers = SecurityHeaders::headers(false);

        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        self::assertSame('1; mode=block', $headers['X-XSS-Protection']);
        self::assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
        self::assertSame('camera=(), microphone=(), geolocation=(), payment=()', $headers['Permissions-Policy']);
        self::assertArrayNotHasKey('Strict-Transport-Security', $headers, 'HTTP 明文请求不得发 HSTS');
    }

    public function testHstsSentOnlyOnHttps(): void
    {
        $headers = SecurityHeaders::headers(true);

        self::assertSame('max-age=31536000; includeSubDomains', $headers['Strict-Transport-Security']);
    }

    /**
     * send() 必须把 SSOT 头逐条经 header() 发出（变异测试补缺）：
     * 空 foreach / 拼接错位 / header() 移除在 CLI 下不可见，走 php-cgi 观察真实响应头。
     */
    public function testSendActuallyEmitsEveryHeaderLine(): void
    {
        $cgi = dirname(PHP_BINARY) . '/php-cgi';
        if (!is_file($cgi)) {
            $cgi = 'php-cgi';
        }
        $script = <<<'PHP'
<?php
require getenv('WXC_APP_ROOT') . '/core/modules/HttpSecurityHeaders/SecurityHeaders.php';
SecurityHeaders::send();
echo 'BODY';
PHP;
        $file = tempnam(sys_get_temp_dir(), 'wxc_hdr_') . '.php';
        file_put_contents($file, $script);

        $process = proc_open(
            [$cgi, $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['REDIRECT_STATUS' => '200', 'WXC_APP_ROOT' => APP_ROOT]
        );
        self::assertIsResource($process, 'php-cgi 必须可用');
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        @unlink($file);

        $head = substr($stdout, 0, (int) strpos($stdout, "\r\n\r\n") ?: strlen($stdout));
        self::assertStringContainsString('X-Content-Type-Options: nosniff', $head);
        self::assertStringContainsString('X-Frame-Options: SAMEORIGIN', $head);
        self::assertStringContainsString('X-XSS-Protection: 1; mode=block', $head);
        self::assertStringContainsString('Referrer-Policy: strict-origin-when-cross-origin', $head);
        self::assertStringContainsString('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()', $head);
        self::assertStringContainsString('BODY', $stdout);
    }

    public function testHttpsDetectionHonorsOnlyConfiguredProxyForwardedProto(): void
    {
        $savedServer = $_SERVER;
        EnvConfig::setForTesting(['TRUSTED_PROXIES' => ['127.0.0.1']]);

        try {
            $_SERVER['REMOTE_ADDR'] = '203.0.113.71';
            unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
            self::assertFalse(SecurityHeaders::isHttpsRequest());

            $_SERVER['HTTPS'] = 'on';
            self::assertTrue(SecurityHeaders::isHttpsRequest());

            $_SERVER['HTTPS'] = 'off';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            self::assertFalse(SecurityHeaders::isHttpsRequest(), '非可信来源自报 HTTPS 不得触发 HSTS');

            $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
            self::assertTrue(SecurityHeaders::isHttpsRequest(), '可信反代 TLS 终止仍需识别 X-Forwarded-Proto');
        } finally {
            $_SERVER = $savedServer;
            EnvConfig::setForTesting([]);
        }
    }

    public function testAllThreeEntrypointsWireSharedHelper(): void
    {
        foreach (['core/Response.php', 'admin/index.php', 'admin/health.php'] as $relative) {
            $source = (string) file_get_contents(APP_ROOT . '/' . $relative);
            self::assertStringContainsString('SecurityHeaders::', $source, "$relative 必须经 SecurityHeaders SSOT 发安全头");
        }
    }

    /**
     * H-06：wxpreview 薄入口（nginx 直入，不走 Response::send）此前手抄 3 头
     * （缺 X-XSS-Protection / Permissions-Policy / HSTS），且 session_start 前
     * 无 Cookie 加固。入口必须走 SecurityHeaders SSOT 并对齐前台 Cookie 参数。
     */
    public function testWxpreviewThinEntrypointWiresSharedHelperAndHardensSessionCookie(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/wxpreview/index.php');

        self::assertStringContainsString('SecurityHeaders::send()', $source, 'wxpreview 入口必须经 SecurityHeaders SSOT 发安全头');
        self::assertStringNotContainsString("header('X-Frame-Options", $source, 'wxpreview 入口不得再手抄安全头');
        self::assertStringNotContainsString("header('X-Content-Type-Options", $source, 'wxpreview 入口不得再手抄安全头');

        self::assertStringContainsString('SessionBootstrap::start(', $source, 'wxpreview 入口必须复用共享会话启动器');
        $bootstrap = (string) file_get_contents(APP_ROOT . '/core/SessionBootstrap.php');
        $startPos = strpos($bootstrap, 'session_start();');
        self::assertIsInt($startPos, 'SessionBootstrap 必须调用 session_start()');
        foreach (['session.cookie_secure', 'session.cookie_httponly', 'session.cookie_samesite', 'session.use_strict_mode'] as $ini) {
            $iniPos = strpos($bootstrap, $ini);
            self::assertIsInt($iniPos, "SessionBootstrap 缺会话 Cookie 加固 {$ini}");
            self::assertLessThan($startPos, $iniPos, "{$ini} 必须先于 session_start()");
        }
    }

    public function testNoDuplicateHandWrittenHeaderListsRemain(): void
    {
        $response = (string) file_get_contents(APP_ROOT . '/core/Response.php');
        self::assertStringNotContainsString("'X-Frame-Options' =>", $response, 'Response 不得再自带手抄头清单');

        $admin = (string) file_get_contents(APP_ROOT . '/admin/index.php');
        self::assertStringNotContainsString("header('X-Frame-Options", $admin, 'admin 入口不得再手抄安全头');
        self::assertStringContainsString('Content-Security-Policy', $admin, 'admin CSP 是入口特有策略，保留在原位');
    }
}

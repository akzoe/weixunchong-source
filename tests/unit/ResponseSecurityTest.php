<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ResponseSecurityTest extends TestCase
{
    public function testRedirectRejectsHeaderInjectionNewline(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Response())->redirect("/app/order\r\nX-Injected: yes");
    }

    public function testRedirectStillAllowsExternalPaymentProviderUrls(): void
    {
        $response = (new Response())->redirect('https://openapi.alipay.com/gateway.do?charset=UTF-8');
        $info = $this->extractResponse($response);

        $this->assertSame(302, $info['status']);
        $this->assertSame('https://openapi.alipay.com/gateway.do?charset=UTF-8', $info['headers']['Location']);
    }

    public function testCustomHeaderRejectsHeaderInjectionNewline(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Response())->header('X-Test', "ok\nX-Injected: yes");
    }

    public function testCustomHeaderNameRejectsInjectionNewline(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Response())->header("X-Injected\r\nSet-Cookie", 'yes');
    }

    /**
     * send() 必须真实发出安全头 + CSP + 自定义头并输出 body。
     * CLI 下 header() 不可观测，经 php-cgi 子进程抓完整响应头。
     */
    public function testSendEmitsSecurityHeadersCspCustomHeadersAndBody(): void
    {
        $cgi = trim((string) @shell_exec('command -v php-cgi 2>/dev/null'));
        if ($cgi === '') {
            self::markTestSkipped('php-cgi not available');
        }

        $script = sys_get_temp_dir() . '/wxc_resp_send_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($script, "<?php\nrequire " . var_export(APP_ROOT . '/tests/bootstrap.php', true) . ";\n"
            . "(new Response())->content('BODY-OK')->header('X-Probe', 'yes')->send();\n");

        try {
            $lines = [];
            $exit = 0;
            // 注意：必须用位置参数传脚本；-f 下 CGI 会先发 Content-type 头，
            // bootstrap 的 ini_set 警告随即触发 headers_sent，header() 全部失效。
            exec(escapeshellarg($cgi) . ' ' . escapeshellarg($script) . ' 2>&1', $lines, $exit);
        } finally {
            @unlink($script);
        }

        $raw = implode("\n", $lines);
        self::assertSame(0, $exit, $raw);
        self::assertStringContainsString('X-Content-Type-Options: nosniff', $raw);
        self::assertStringContainsString('X-Frame-Options: SAMEORIGIN', $raw);
        self::assertStringContainsString("Content-Security-Policy: default-src 'self'", $raw);
        self::assertStringContainsString('X-Probe: yes', $raw);
        self::assertStringContainsString('BODY-OK', $raw);
    }

    public function testHomeNoLongerLoadsRetiredTencentMapJsonp(): void
    {
        $frontendCsp = Response::frontendContentSecurityPolicy();
        $homeScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/home.js');

        $this->assertStringNotContainsString('https://apis.map.qq.com/ws/location/v1/ip?output=jsonp', $homeScript);
        $this->assertStringNotContainsString('tencentMapCallback_', $homeScript);
        $this->assertStringNotContainsString('https://apis.map.qq.com', $frontendCsp);
    }

    public function testFrontendCspAllowsOnlyLoopbackWebsocketConnects(): void
    {
        $csp = Response::frontendContentSecurityPolicy();

        $this->assertStringContainsString("connect-src 'self' https://api.weixin.qq.com", $csp);
        $this->assertStringContainsString('ws://127.0.0.1:*', $csp);
        $this->assertStringContainsString('ws://localhost:*', $csp);
        $this->assertStringNotContainsString('connect-src ws:', $csp);
        $this->assertStringNotContainsString(' wss: ', $csp);
    }

    /**
     * 前端零内联 <script> / 零内联 on*= 事件处理器，jsData 经 htmlspecialchars 后走 data 属性注入。
     * script-src 必须收紧、移除 'unsafe-inline'（XSS 容器化，对齐 admin 严格 CSP）；
     * style-src 因 CSS-vars 内联白名单仍需保留 'unsafe-inline'。
     */
    public function testFrontendCspScriptSrcDropsUnsafeInline(): void
    {
        $directives = self::parseCspDirectives(Response::frontendContentSecurityPolicy());

        $this->assertArrayHasKey('script-src', $directives, 'CSP 必须显式声明 script-src');
        $scriptSrc = $directives['script-src'];

        $this->assertNotContains("'unsafe-inline'", $scriptSrc, "前端 CSP script-src 不应含 'unsafe-inline'");
        $this->assertContains("'self'", $scriptSrc);
        $this->assertContains('https://res.wx.qq.com', $scriptSrc);
        $this->assertNotContains('https://apis.map.qq.com', $scriptSrc);

        $this->assertArrayHasKey('style-src', $directives);
        $this->assertContains("'unsafe-inline'", $directives['style-src'], 'style-src 仍需 unsafe-inline（CSS-vars 内联白名单）');
    }

    /**
     * @return array<string, string[]> directive name → source token list
     */
    private static function parseCspDirectives(string $csp): array
    {
        $directives = [];
        foreach (explode(';', $csp) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $segment) ?: [];
            $name = (string) array_shift($parts);
            if ($name !== '') {
                $directives[$name] = $parts;
            }
        }

        return $directives;
    }

    public function testDebugAutoLoginUsesProductionEnvironmentGate(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/Authentication/Auth.php');

        $this->assertStringContainsString('Config::isProduction()', $source);
        $this->assertStringContainsString('DEBUG_MODE attempted in production, blocked', $source);
        $this->assertStringNotContainsString("strpos(\$_SERVER['SERVER_NAME']", $source);
    }

    /**
     * @return array{status:int,headers:array<string,string>,content:string}
     */
    private function extractResponse(Response $response): array
    {
        $ref = new ReflectionClass($response);
        $status = wxc_test_accessible($ref->getProperty('statusCode'));
        $headers = wxc_test_accessible($ref->getProperty('headers'));
        $content = wxc_test_accessible($ref->getProperty('content'));
        if (PHP_VERSION_ID < 80100) {
            $status->setAccessible(true);
            $headers->setAccessible(true);
            $content->setAccessible(true);
        }

        return [
            'status' => (int) $status->getValue($response),
            'headers' => (array) $headers->getValue($response),
            'content' => (string) $content->getValue($response),
        ];
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SearchSubmitService 单元测试
 *
 * 测试范围：SSRF 防御、参数验证、配置缺失处理
 * 注：涉及网络请求的完整流程测试归集成测试
 */
final class SearchSubmitServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::resetForTesting();
    }

    private function invokeSubmit(string $method, string $url): array
    {
        $fn = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, $method));
        if (PHP_VERSION_ID < 80100) {
            $fn->setAccessible(true);
        }
        return (array) $fn->invoke(null, $url);
    }

    private function endpointAllowed(string $endpoint): bool
    {
        $method = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, 'isEndpointAllowed'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return (bool) $method->invoke(null, $endpoint);
    }

    // ── SSRF 防御：host 白名单验证 ────────────────────────────────

    /** @return array<string, array{0:string}> */
    public static function maliciousHostProvider(): array
    {
        return [
            'localhost'            => ['http://localhost/'],
            '127.0.0.1'            => ['http://127.0.0.1/'],
            'private IP 10.x'      => ['http://10.0.0.1/'],
            'private IP 172.16.x'  => ['http://172.16.0.1/'],
            'private IP 192.168.x' => ['http://192.168.1.1/'],
            'link-local'           => ['http://169.254.169.254/'],
            'unknown host'         => ['http://evil.com/'],
            'file protocol'        => ['file:///etc/passwd'],
            'ftp protocol'         => ['ftp://example.com/'],
        ];
    }

    /**
     * @dataProvider maliciousHostProvider
     * 注：此测试验证 SSRF 防御逻辑，需要通过反射访问私有方法
     * 或通过集成测试验证完整流程
     */
    public function testSearchSubmitServiceRejectsMaliciousHosts(string $maliciousUrl): void
    {
        $this->assertFalse($this->endpointAllowed($maliciousUrl));
    }

    // ── 配置缺失场景：静默跳过 ────────────────────────────────────

    public function testSubmitToBaiduSkipsWhenConfigMissing(): void
    {
        EnvConfig::setForTesting([]);

        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/123.html');

        $this->assertSame(['skipped' => true, 'reason' => 'baidu_not_configured'], $result);
    }

    public function testSubmitToToutiaoSkipsWhenConfigMissing(): void
    {
        EnvConfig::setForTesting([]);

        $result = $this->invokeSubmit('submitToToutiao', 'https://www.weixunchong.com/page/123.html');

        $this->assertSame(['skipped' => true, 'reason' => 'toutiao_not_configured'], $result);
    }

    public function testPublicPosterHasNoClientCdnWhileServerBeaconRemainsConfigured(): void
    {
        $root = dirname(__DIR__, 2);
        $poster = (string) file_get_contents($root . '/controllers/PosterController.php');
        $service = (string) file_get_contents($root . '/core/modules/SearchSubmission/SearchSubmitService.php');
        $response = (string) file_get_contents($root . '/core/Response.php');

        $this->assertFileDoesNotExist($root . '/assets/js/pages/toutiao-push.js');
        $this->assertStringNotContainsString('toutiao-push.js', $poster);
        $this->assertStringNotContainsString('toutiaoPushToken', $poster);
        $this->assertStringContainsString("private const TOUTIAO_BEACON_ENDPOINT = 'https://zhanzhang.toutiao.com/s.gif';", $service);
        $this->assertStringContainsString('private static function submitToToutiao(string $url): array', $service);
        $this->assertStringContainsString("script-src 'self' https://res.wx.qq.com", $response);
        $this->assertStringNotContainsString('bytegoofy.com', $response);
        $this->assertStringNotContainsString('toutiao.com', $response);
    }

    // ── URL 验证 ──────────────────────────────────────────────────

    /** @return array<string, array{0:string}> */
    public static function invalidUrlProvider(): array
    {
        return [
            'empty string'         => [''],
            'no protocol'          => ['www.example.com'],
            'javascript protocol'  => ['javascript:alert(1)'],
            'data protocol'        => ['data:text/html,<script>alert(1)</script>'],
            'relative path'        => ['/path/to/page'],
        ];
    }

    /**
     * @dataProvider invalidUrlProvider
     * 注：此测试验证 URL 格式验证逻辑
     */
    public function testSearchSubmitServiceRejectsInvalidUrls(string $invalidUrl): void
    {
        $this->assertFalse($this->endpointAllowed($invalidUrl));
    }

    // ── 私网 IP 检测 ──────────────────────────────────────────────

    /** @return array<string, array{0:string}> */
    public static function privateIpProvider(): array
    {
        return [
            '10.0.0.0/8'       => ['10.0.0.1'],
            '172.16.0.0/12'    => ['172.16.0.1'],
            '192.168.0.0/16'   => ['192.168.1.1'],
            '127.0.0.0/8'      => ['127.0.0.1'],
            '169.254.0.0/16'   => ['169.254.169.254'],
            'localhost'        => ['localhost'],
        ];
    }

    /**
     * @dataProvider privateIpProvider
     * 注：此测试验证私网 IP 检测逻辑（防 DNS rebinding）
     */
    public function testSearchSubmitServiceRejectsPrivateIps(string $privateIp): void
    {
        $this->assertFalse($this->endpointAllowed('http://' . $privateIp . '/'));
    }

    // ── 允许的 host 白名单 ────────────────────────────────────────

    /** @return array<string, array{0:string}> */
    public static function allowedHostProvider(): array
    {
        return [
            'baidu'    => ['http://data.zz.baidu.com/urls'],
            'toutiao'  => ['https://zhanzhang.toutiao.com/s.gif'],
        ];
    }

    /**
     * @dataProvider allowedHostProvider
     * 注：此测试验证白名单 host 通过验证
     */
    public function testSearchSubmitServiceAcceptsWhitelistedHosts(string $allowedUrl): void
    {
        $host = (string) parse_url($allowedUrl, PHP_URL_HOST);
        if (gethostbyname($host) === $host) {
            $this->markTestSkipped('DNS unavailable for whitelisted host: ' . $host);
        }

        $this->assertTrue($this->endpointAllowed($allowedUrl));
    }

    // ── 错误处理：API 调用失败 ────────────────────────────────────

    public function testSubmitToBaiduHandlesApiFailureGracefully(): void
    {
        EnvConfig::setForTesting([
            'BAIDU_SUBMIT_SITE' => 'https://www.weixunchong.com/?bad=query',
            'BAIDU_SUBMIT_TOKEN' => 'token123',
        ]);

        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/123.html');

        $this->assertTrue($result['skipped']);
        $this->assertSame('baidu_site_invalid_format', $result['reason']);
    }

    public function testSubmitToToutiaoHandlesApiFailureGracefully(): void
    {
        EnvConfig::setForTesting([
            'TOUTIAO_PUSH_TOKEN' => 'not-a-hex-token',
        ]);

        $result = $this->invokeSubmit('submitToToutiao', 'https://www.weixunchong.com/page/123.html');

        $this->assertTrue($result['skipped']);
        $this->assertSame('toutiao_token_invalid_format', $result['reason']);
    }

    public function testDueOrderIsNotMarkedSubmittedWhenAnyAttemptedChannelFails(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, 'shouldMarkSearchSubmitted'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->assertFalse($method->invoke(null, [
            ['skipped' => false, 'success' => false, 'error' => 'baidu failed'],
            ['skipped' => false, 'success' => true],
        ]), 'partial channel failure must keep order retryable');
        $this->assertFalse($method->invoke(null, [
            ['skipped' => true, 'reason' => 'baidu_not_configured'],
            ['skipped' => true, 'reason' => 'toutiao_not_configured'],
        ]), 'all skipped should not mark submitted');
        $this->assertTrue($method->invoke(null, [
            ['skipped' => true, 'reason' => 'baidu_not_configured'],
            ['skipped' => false, 'success' => true],
        ]), 'configured successful channels may mark submitted when the other channel is skipped');
        $this->assertTrue($method->invoke(null, [
            ['skipped' => false, 'success' => true],
            ['skipped' => false, 'success' => true],
        ]));
    }

    // ── 配置边界：任一缺失即按未配置跳过 ─────────────────────────

    public function testSubmitToBaiduSkipsWhenOnlyOneConfigPresent(): void
    {
        EnvConfig::setForTesting(['BAIDU_SUBMIT_TOKEN' => 'token123']);
        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/1.html');
        $this->assertTrue($result['skipped']);
        $this->assertSame('baidu_not_configured', $result['reason']);

        EnvConfig::setForTesting(['BAIDU_SUBMIT_SITE' => 'www.weixunchong.com']);
        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/1.html');
        $this->assertTrue($result['skipped']);
        $this->assertSame('baidu_not_configured', $result['reason']);
    }

    // ── 防注入：site 正则必须全串匹配，前缀/内嵌 URL 一律拒绝 ────

    public function testSubmitToBaiduRejectsSiteWithEmbeddedUrlPayload(): void
    {
        EnvConfig::setForTesting([
            'BAIDU_SUBMIT_SITE' => 'evil.com/https://ok.com/x',
            'BAIDU_SUBMIT_TOKEN' => 'token123',
        ]);

        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/1.html');
        $this->assertTrue($result['skipped']);
        $this->assertSame('baidu_site_invalid_format', $result['reason']);
    }

    public function testSubmitToBaiduAcceptsUppercaseSchemeAndProceeds(): void
    {
        EnvConfig::setForTesting([
            'BAIDU_SUBMIT_SITE' => 'HTTPS://EXAMPLE.COM',
            'BAIDU_SUBMIT_TOKEN' => 'token123',
        ]);

        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/1.html');
        $this->assertNotSame('baidu_site_invalid_format', $result['reason'] ?? '');
        $this->assertFalse($result['skipped'], '合法大写 scheme 的 site 不应被跳过');
    }

    public function testSubmitToBaiduProceedsWithCanonicalSite(): void
    {
        EnvConfig::setForTesting([
            'BAIDU_SUBMIT_SITE' => 'https://www.weixunchong.com',
            'BAIDU_SUBMIT_TOKEN' => 'token123',
        ]);

        $result = $this->invokeSubmit('submitToBaidu', 'https://www.weixunchong.com/page/1.html');
        $this->assertFalse($result['skipped'], '合法 site 必须真正发起提交尝试');
    }

    // ── 防注入：toutiao token 必须全串 hex ─────────────────────────

    public function testSubmitToToutiaoRejectsNonHexBoundaries(): void
    {
        foreach (['zzabcdef', 'abcdef!x', 'abc-def'] as $badToken) {
            EnvConfig::setForTesting(['TOUTIAO_PUSH_TOKEN' => $badToken]);
            $result = $this->invokeSubmit('submitToToutiao', 'https://www.weixunchong.com/page/1.html');
            $this->assertTrue($result['skipped']);
            $this->assertSame('toutiao_token_invalid_format', $result['reason'], "token={$badToken}");
        }
    }

    public function testSubmitToToutiaoProceedsWithUppercaseHexToken(): void
    {
        EnvConfig::setForTesting(['TOUTIAO_PUSH_TOKEN' => 'ABCDEF0123']);

        $result = $this->invokeSubmit('submitToToutiao', 'https://www.weixunchong.com/page/1.html');
        $this->assertFalse($result['skipped'], '大写 hex token 合法，必须发起 beacon 尝试');
    }

}

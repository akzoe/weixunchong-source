<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RequestIpTrustTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::setForTesting([]);
        parent::tearDown();
    }

    public function testForwardedHeadersFromUntrustedRemoteAreIgnored(): void
    {
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
        ]);
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.77',
            'HTTP_X_REAL_IP' => '198.51.100.88',
        ];
        $_GET = [];

        self::assertSame('203.0.113.10', (new Request())->ip());
    }

    public function testForwardedHeadersFromTrustedProxyAreAccepted(): void
    {
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
            'TRUSTED_HEADERS' => ['X-FORWARDED-FOR'],
        ]);
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.77, 10.0.0.1',
            'HTTP_X_REAL_IP' => '198.51.100.88',
        ];
        $_GET = [];

        self::assertSame('198.51.100.77', (new Request())->ip());
    }

    public function testHostPrefersHttpHostThenServerNameThenLoopback(): void
    {
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTP_HOST' => '127.0.0.1:8788',
            'SERVER_NAME' => 'ignored.example',
        ];
        self::assertSame('127.0.0.1:8788', (new Request())->host());

        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'SERVER_NAME' => 'preview.local',
        ];
        self::assertSame('preview.local', (new Request())->host());

        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTP_HOST' => 'bad host!',
            'SERVER_NAME' => 'also bad!',
        ];
        self::assertSame('127.0.0.1', (new Request())->host());
    }

    public function testInputPrefersPostThenQueryThenDefault(): void
    {
        // coalesce 顺序错位会让 default 抢在 query 值之前返回。
        EnvConfig::setForTesting([]);
        $_GET = ['q' => 'from-query'];
        $_POST = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/app/'];
        $request = new Request();
        self::assertSame('from-query', $request->input('q', 'dflt'));
        self::assertSame('dflt', $request->input('missing', 'dflt'));

        $savedPost = $_POST;
        try {
            $_POST = ['q' => 'from-post'];
            $request = new Request();
            self::assertSame('from-post', $request->input('q', 'dflt'));
        } finally {
            $_POST = $savedPost;
        }
    }

    public function testHostNormalizesCaseAndWhitespace(): void
    {
        EnvConfig::setForTesting([]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTP_HOST' => '  EXAMPLE.com  ',
            'SERVER_NAME' => 'fallback.local',
        ];
        self::assertSame('example.com', (new Request())->host());
    }

    public function testHostFallsBackWhenHeaderContainsIllegalChars(): void
    {
        EnvConfig::setForTesting([]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTP_HOST' => 'bad host!',
            'SERVER_NAME' => 'fallback.local',
        ];
        self::assertSame('fallback.local', (new Request())->host());
    }

    public function testHostFallsBackToLoopbackWhenServerNameAlsoIllegal(): void
    {
        EnvConfig::setForTesting([]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTP_HOST' => 'bad host!',
            'SERVER_NAME' => '  ALSO_BAD!!  ',
        ];
        // SERVER_NAME 同样需 trim+strtolower+合法性校验，否则返回 127.0.0.1
        self::assertSame('127.0.0.1', (new Request())->host());
    }

    public function testHostNormalizesServerNameCaseAndWhitespace(): void
    {
        EnvConfig::setForTesting([]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTP_HOST' => 'bad host!',
            'SERVER_NAME' => '  VALID.Local  ',
        ];
        self::assertSame('valid.local', (new Request())->host());
    }

    public function testRealIpTakesPrecedenceOverForwardedForWhenBothTrusted(): void
    {
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
            'TRUSTED_HEADERS' => ['X-REAL-IP', 'X-FORWARDED-FOR'],
        ]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_REAL_IP' => '198.51.100.88',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.77, 10.0.0.1',
        ];
        self::assertSame('198.51.100.88', (new Request())->ip());
    }

    public function testForwardedForIgnoredWhenNotInTrustedHeaderList(): void
    {
        // && 弱化为 || 后，只要 XFF 非空就会被采信，即使不在白名单。
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
            'TRUSTED_HEADERS' => ['X-REAL-IP'],
        ]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.77, 10.0.0.1',
        ];
        self::assertSame('127.0.0.1', (new Request())->ip());
    }

    public function testForwardedForFirstHopIsTrimmed(): void
    {
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
            'TRUSTED_HEADERS' => ['X-FORWARDED-FOR'],
        ]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '  198.51.100.77 , 10.0.0.1',
        ];
        self::assertSame('198.51.100.77', (new Request())->ip());
    }

    public function testTrustedHeaderNamesAreNormalizedCaseAndUnderscore(): void
    {
        // 配置的 'x_real_ip' 需规范化为 'X-REAL-IP' 后才参与 in_array 比较；
        // 去掉 array_map / str_replace / strtoupper 任一环都会静默失配。
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
            'TRUSTED_HEADERS' => ['x_real_ip'],
        ]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_REAL_IP' => '198.51.100.88',
        ];
        self::assertSame('198.51.100.88', (new Request())->ip());
    }

    public function testIsHttpsReadsCapturedServerNotLiveGlobals(): void
    {
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'HTTPS' => 'on',
        ];
        $https = new Request();
        $_SERVER['HTTPS'] = 'off';
        self::assertTrue($https->isHttps());

        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
        ];
        self::assertFalse((new Request())->isHttps());
    }

    public function testIsHttpsIgnoresForwardedProtoFromUntrustedRemote(): void
    {
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
        ]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ];
        self::assertFalse((new Request())->isHttps());
    }

    public function testIsHttpsHonorsForwardedProtoFromTrustedProxy(): void
    {
        EnvConfig::setForTesting([
            'TRUSTED_PROXIES' => ['127.0.0.1'],
        ]);
        $_GET = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ];
        self::assertTrue((new Request())->isHttps());
    }

    public function testTrustedProxySettingsAreDocumentedInEnvExample(): void
    {
        $example = (string) file_get_contents(APP_ROOT . '/.env.php.example');

        self::assertStringContainsString('TRUSTED_PROXIES', $example);
        self::assertStringContainsString('TRUSTED_HEADERS', $example);
    }
}

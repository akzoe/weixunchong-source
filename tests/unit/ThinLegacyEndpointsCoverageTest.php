<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * 薄 legacy 端点的真实执行覆盖（exit 在 php -S 下只结束当前请求）：
 *
 *   - controllers/weixin/callback.php → 302 /app/login/callback（透传 query）
 *   - controllers/weixin/index.php    → 302 /app/login
 *   - controllers/weixin/login.php    → 302 /app/login/start
 *   - core/payment/alipay/query-simple.php → 410 JSON 下线响应
 *
 * 做法：`php -S` 以仓库根为 docroot 直接 dispatch 到 .php 文件；
 * stream_context http follow_location=0 截住 302 断言 Location。
 * 端点无任何 require / 配置依赖，是纯 HTTP 层行为刻画。
 */
final class ThinLegacyEndpointsCoverageTest extends TestCase
{
    /** @var resource|null */
    private static $serverProc = null;
    /** @var array<int,resource> */
    private static array $serverPipes = [];
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr(strrchr($address, ':'), 1);

        self::$serverProc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', APP_ROOT],
            [
                0 => ['pipe', 'r'],
                1 => ['file', sys_get_temp_dir() . '/thin-legacy-php-s-out.log', 'a'],
                2 => ['file', sys_get_temp_dir() . '/thin-legacy-php-s-err.log', 'a'],
            ],
            $pipes,
            APP_ROOT,
            [
                'PATH' => (string) getenv('PATH'),
                'HOME' => (string) getenv('HOME'),
            ]
        );
        self::assertIsResource(self::$serverProc, 'php -S docroot 启动失败');
        self::$serverPipes = $pipes;

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . self::$port . '/tests/fixtures/php-s-ping-thin-legacy.php',
            'thin-legacy-php-s',
            sys_get_temp_dir() . '/thin-legacy-php-s-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        self::$serverPipes = [];
        if (is_resource(self::$serverProc)) {
            proc_terminate(self::$serverProc);
            proc_close(self::$serverProc);
            self::$serverProc = null;
        }
        parent::tearDownAfterClass();
    }

    /** @return array{status:int,headers:array<int,string>,body:string} */
    private function httpGet(string $path): array
    {
        $ctx = stream_context_create(['http' => [
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ]]);
        $body = @file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $ctx);
        $headers = $http_response_header ?? [];
        $status = 0;
        if (isset($headers[0]) && preg_match('#HTTP/\S+\s+(\d{3})#', $headers[0], $m)) {
            $status = (int) $m[1];
        }
        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }

    private function location(array $headers): string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'Location:') === 0) {
                return trim(substr($h, 9));
            }
        }
        return '';
    }

    // ------------------------------------------------------------------
    // weixin/callback.php → /app/login/callback
    // ------------------------------------------------------------------

    public function testWeixinCallbackRedirectsWithoutQuery(): void
    {
        $res = $this->httpGet('/controllers/weixin/callback.php');
        self::assertSame(302, $res['status']);
        self::assertSame('/app/login/callback', $this->location($res['headers']));
        self::assertSame('', $res['body'], '重定向前不得有任何输出');
    }

    public function testWeixinCallbackPreservesQueryString(): void
    {
        $res = $this->httpGet('/controllers/weixin/callback.php?code=oauth-code&state=st-1');
        self::assertSame(302, $res['status']);
        // QUERY_STRING 原样透传（OAuth code/state 必须完整交给 AuthController）
        self::assertSame('/app/login/callback?code=oauth-code&state=st-1', $this->location($res['headers']));
    }

    // ------------------------------------------------------------------
    // weixin/index.php → /app/login
    // ------------------------------------------------------------------

    public function testWeixinIndexRedirectsToLogin(): void
    {
        $res = $this->httpGet('/controllers/weixin/index.php');
        self::assertSame(302, $res['status']);
        self::assertSame('/app/login', $this->location($res['headers']));
    }

    public function testWeixinIndexPreservesQueryString(): void
    {
        $res = $this->httpGet('/controllers/weixin/index.php?from=legacy');
        self::assertSame(302, $res['status']);
        self::assertSame('/app/login?from=legacy', $this->location($res['headers']));
    }

    // ------------------------------------------------------------------
    // weixin/login.php → /app/login/start
    // ------------------------------------------------------------------

    public function testWeixinLoginRedirectsToLoginStart(): void
    {
        $res = $this->httpGet('/controllers/weixin/login.php');
        self::assertSame(302, $res['status']);
        self::assertSame('/app/login/start', $this->location($res['headers']));
    }

    public function testWeixinLoginPreservesQueryString(): void
    {
        $res = $this->httpGet('/controllers/weixin/login.php?force=1');
        self::assertSame(302, $res['status']);
        self::assertSame('/app/login/start?force=1', $this->location($res['headers']));
    }

    // ------------------------------------------------------------------
    // alipay/query-simple.php → 410 Gone
    // ------------------------------------------------------------------

    public function testAlipayQuerySimpleReturnsGoneJson(): void
    {
        $res = $this->httpGet('/core/payment/alipay/query-simple.php?out_trade_no=X');

        self::assertSame(410, $res['status']);
        $payload = json_decode($res['body'], true);
        self::assertIsArray($payload);
        self::assertFalse($payload['success']);
        self::assertSame(410, $payload['code']);
        self::assertStringContainsString('已下线', (string) $payload['message']);

        $hasJsonContentType = false;
        foreach ($res['headers'] as $h) {
            if (stripos($h, 'Content-Type:') === 0 && strpos($h, 'application/json') !== false) {
                $hasJsonContentType = true;
            }
        }
        self::assertTrue($hasJsonContentType, '必须返回 application/json Content-Type');
    }
}

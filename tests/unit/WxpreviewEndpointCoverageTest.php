<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * wxpreview 薄入口的真实 HTTP SAPI 覆盖（补足 WxpreviewContractTest 的源码级断言）。
 *
 * `php -S` + tests/fixtures/wxpreview-router.php：
 *   - router 注入 RecordingFakeDatabase 单例（订单查询不触真库）；
 *   - Auth 走 EnvConfig 的 DEBUG_MODE/DEBUG_AUTO_LOGIN 测试旁路（经 APP_CONFIG_PATH
 *     env 文件注入 —— cli-server 下 setForTesting 被守卫拒绝）；
 *   - scenario 由 ?__scenario= 按请求切换：ok / notfound / dbfail / inactive / noauth。
 *
 * 覆盖：订单号解析（query + path 两种形态）、鉴权 302、订单查询绑 openid 的
 * 404/503、成功渲染 show.php。renderContext 503 分支在现有 fake 行模型下不可达
 * （renderContext 对自身所有输入做了兜底），报告中说明。
 */
final class WxpreviewEndpointCoverageTest extends TestCase
{
    private const OPENID = 'o_wxpreview_fixture_01';
    private const ORDER = '20260101000000abcdef01';

    private static string $tmpDir = '';
    /** @var resource|null */
    private static $serverProc = null;
    /** @var array<int,resource> */
    private static array $serverPipes = [];
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        self::$tmpDir = sys_get_temp_dir() . '/wxc_wxp_' . bin2hex(random_bytes(4));
        mkdir(self::$tmpDir, 0755, true);

        // DEBUG 自动登录环境（Auth::ensureDebugSession 需要非生产 ENV）
        $envBase = self::$tmpDir . '/env.php';
        file_put_contents($envBase, '<?php return ' . var_export([
            'ENV' => 'testing',
            'DEBUG_MODE' => true,
            'DEBUG_AUTO_LOGIN' => true,
            'TEST_OPENID' => self::OPENID,
            'TEST_USER_ID' => 1,
        ], true) . ';');
        // noauth：无 DEBUG 配置 → getCurrentOpenId 返回 null
        file_put_contents($envBase . '.noauth', '<?php return ' . var_export([
            'ENV' => 'testing',
        ], true) . ';');

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr(strrchr($address, ':'), 1);

        self::$serverProc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, APP_ROOT . '/tests/fixtures/wxpreview-router.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', self::$tmpDir . '/srv-out.log', 'a'],
                2 => ['file', self::$tmpDir . '/srv-err.log', 'a'],
            ],
            $pipes,
            APP_ROOT,
            [
                'PATH' => (string) getenv('PATH'),
                'HOME' => (string) getenv('HOME'),
                'PHPRC' => php_ini_loaded_file() ?: '',
                'WXPREVIEW_ENV_FILE' => $envBase,
                'WXPREVIEW_SCENARIO' => 'ok',
            ]
        );
        self::assertIsResource(self::$serverProc, 'php -S wxpreview fixture 启动失败');
        self::$serverPipes = $pipes;

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . self::$port . '/?__ping',
            'wxpreview-php-s',
            self::$tmpDir . '/srv-err.log'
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
        foreach (glob(self::$tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir(self::$tmpDir)) {
            @rmdir(self::$tmpDir);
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
    // 订单号解析 → 400
    // ------------------------------------------------------------------

    public function testMissingOrderNumberReturns400(): void
    {
        $res = $this->httpGet('/?__scenario=ok');
        self::assertSame(400, $res['status']);
        self::assertStringContainsString('参数错误', $res['body']);
    }

    public function testInvalidOrderNumberParamReturns400(): void
    {
        $res = $this->httpGet('/?__scenario=ok&order_number=' . rawurlencode('!!!bad'));
        self::assertSame(400, $res['status']);
    }

    public function testInvalidPathOrderNumberReturns400(): void
    {
        $res = $this->httpGet('/wxpreview/' . rawurlencode('!!bad!!') . '?__scenario=ok');
        self::assertSame(400, $res['status']);
    }

    // ------------------------------------------------------------------
    // 鉴权 → 302
    // ------------------------------------------------------------------

    public function testUnauthenticatedRequestRedirectsToLogin(): void
    {
        $res = $this->httpGet('/?__scenario=noauth&order_number=' . self::ORDER);
        self::assertSame(302, $res['status']);
        $loc = $this->location($res['headers']);
        self::assertStringStartsWith('/app/login?return=', $loc);
        self::assertStringContainsString(rawurlencode('order_number=' . self::ORDER), $loc);
    }

    public function testInactiveAccountSessionIsClearedAndRedirects(): void
    {
        // DEBUG 注入 openid 但 wx_users 查无/已注销 → isActiveSessionOpenId 拒 → 302
        $res = $this->httpGet('/?__scenario=inactive&order_number=' . self::ORDER);
        self::assertSame(302, $res['status']);
        self::assertStringStartsWith('/app/login?return=', $this->location($res['headers']));
    }

    // ------------------------------------------------------------------
    // 订单查询 → 404 / 503 / 200
    // ------------------------------------------------------------------

    public function testMissingOrderRenders404(): void
    {
        $res = $this->httpGet('/?__scenario=notfound&order_number=' . self::ORDER);
        self::assertSame(404, $res['status']);
        self::assertStringContainsString('未找到订单', $res['body']);
    }

    public function testDbFailureRenders503(): void
    {
        $res = $this->httpGet('/?__scenario=dbfail&order_number=' . self::ORDER);
        self::assertSame(503, $res['status']);
        self::assertStringContainsString('预览暂时不可用', $res['body']);
    }

    public function testPathStyleOrderNumberReachesLookup(): void
    {
        // /wxpreview/{order} URI 形态 → 解析成功 → 走 DB 查询 → notfound 404
        $res = $this->httpGet('/wxpreview/' . self::ORDER . '?__scenario=notfound');
        self::assertSame(404, $res['status']);
    }

    public function testOkScenarioRendersShowPage(): void
    {
        $res = $this->httpGet('/?__scenario=ok&order_number=' . self::ORDER);
        self::assertSame(200, $res['status']);
        self::assertStringContainsString('朝阳区寻狗', $res['body'], 'adContent 必须渲染进 show.php');
        self::assertStringContainsString('wxp-avatar', $res['body']);
        self::assertStringContainsString('brand-avatar.png', $res['body'], '无照片 → 默认品牌头像');
    }

    public function testOkViaPathStyleRendersShowPage(): void
    {
        $res = $this->httpGet('/wxpreview/' . self::ORDER . '?__scenario=ok');
        self::assertSame(200, $res['status']);
        self::assertStringContainsString('朝阳区寻狗', $res['body']);
    }
}

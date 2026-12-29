<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WxpayBase.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * WxpayBaseCoverageTest —— 补齐 WxpayBaseTest/ContractTest 未覆盖的分支。
 *
 * 覆盖：
 *   - xmlToArray('') → warning + []
 *   - curlPost 数组 postData → http_build_query 转换（走代理拒绝路径）
 *   - curlPost 自定义 options（CURLOPT_NOPROXY 等）注入
 *   - curlPost 真 HTTP 成功/非 200 路径 —— 经本地 `php -S 127.0.0.1` loopback
 *     （不触外网；NOPROXY 防环境代理劫持）
 *
 * 不覆盖并说明：
 *   - L51-53 getConfig 非数组分支：EnvConfig::all() 声明 `: array`，
 *     恒返回数组，`!is_array` 为防御性死代码。
 */
final class WxpayBaseCoverageTest extends TestCase
{
    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];
    /** @var resource|null */
    private $serverProc = null;
    /** @var resource[] */
    private array $serverPipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_wxb_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting([
            'MCHID' => 'm', 'WECHAT_APP_ID' => 'a',
            'API_KEY' => 'k', 'API_V3_KEY' => str_repeat('v', 32),
        ]);
        $this->resetConfigCache();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        $this->restoreProxyEnv();
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetConfigCache();
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── xmlToArray ────────────────────────────────────────────────

    public function testXmlToArrayEmptyStringLogsWarningAndReturnsEmpty(): void
    {
        self::assertSame([], WxpayBase::xmlToArray(''));
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('xmlToArray() 收到空 XML 字符串', $log);
    }

    public function testXmlToArrayGarbageLogsPerErrorDetail(): void
    {
        self::assertSame([], WxpayBase::xmlToArray('<xml><unclosed>'));
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('XML 解析错误', $log);
    }

    // ── curlPost 参数处理 ─────────────────────────────────────────

    public function testCurlPostConvertsArrayPostDataToQueryString(): void
    {
        $this->forceConnectionRefused();
        try {
            WxpayBase::curlPost('https://api.mch.weixin.qq.com/unreachable', ['a' => 'b', 'c' => 'd']);
            self::fail('unreachable endpoint must throw');
        } catch (Exception $e) {
            self::assertStringContainsString('cURL请求失败', $e->getMessage());
        }
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('curlPost 失败', $log);
    }

    public function testCurlPostAppliesCustomOptions(): void
    {
        $this->forceConnectionRefused();
        try {
            WxpayBase::curlPost('https://api.mch.weixin.qq.com/unreachable', 'raw=1', [
                CURLOPT_HTTPHEADER => ['X-Test: 1'],
                CURLOPT_TIMEOUT => 5,
            ]);
            self::fail('unreachable endpoint must throw');
        } catch (Exception $e) {
            self::assertStringContainsString('cURL请求失败', $e->getMessage());
        }
    }

    // ── curlPost 真 HTTP 往返（本地 loopback）──────────────────────

    public function testCurlPostReturnsBodyOnHttp200(): void
    {
        $port = $this->startServer();
        $body = WxpayBase::curlPost(
            'http://127.0.0.1:' . $port . '/ok',
            'x=1',
            [CURLOPT_NOPROXY => '*']
        );

        self::assertSame('local-ok', $body);
    }

    public function testCurlPostLogsWarningOnNon200(): void
    {
        $port = $this->startServer();
        $body = WxpayBase::curlPost(
            'http://127.0.0.1:' . $port . '/missing',
            'x=1',
            [CURLOPT_NOPROXY => '*']
        );

        self::assertSame('local-404', $body, '非 200 仍须返回响应体');
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('curlPost HTTP 异常', $log);
        self::assertStringContainsString('404', $log);
    }

    // ── helpers ──────────────────────────────────────────────────

    private function startServer(): int
    {
        $docroot = $this->tmpDir . '/srv';
        mkdir($docroot, 0775, true);
        file_put_contents(
            $docroot . '/index.php',
            '<?php
            if (isset($_GET["__ping"])) {
                header("Content-Type: text/plain; charset=utf-8");
                echo "wxpaybase-php-s";
                exit;
            }
            if (strpos($_SERVER["REQUEST_URI"], "/ok") === 0) {
                http_response_code(200);
                echo "local-ok";
            } else {
                http_response_code(404);
                echo "local-404";
            }'
        );

        $php = PHP_BINDIR . '/php';
        self::assertFileExists($php, 'PHP_BINDIR/php 不可用，无法起本地 HTTP fixture');

        // 内核分配空闲端口（同 AuthCoverageTest），避免随机段撞陈旧 server。
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);
        $cmd = sprintf(
            '%s -S 127.0.0.1:%d -t %s %s',
            escapeshellarg($php),
            $port,
            escapeshellarg($docroot),
            escapeshellarg($docroot . '/index.php')
        );
        $this->serverProc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['file', $this->tmpDir . '/srv-out.log', 'a'],
            2 => ['file', $this->tmpDir . '/srv-err.log', 'a'],
        ], $pipes);
        $this->serverPipes = $pipes;
        self::assertIsResource($this->serverProc, 'php -S 启动失败');

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $port . '/?__ping',
            'wxpaybase-php-s',
            $this->tmpDir . '/srv-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
        return $port;
    }

    private function stopServer(): void
    {
        if (is_resource($this->serverProc)) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->serverPipes = [];
    }

    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->previousProxyEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->previousProxyEnv = [];
    }

    private function resetConfigCache(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))
            ->setValue(null, null);
    }
}

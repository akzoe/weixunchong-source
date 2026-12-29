<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/tests/unit/support/MitmTlsAuthority.php';
require_once APP_ROOT . '/core/modules/SearchSubmission/SearchSubmitService.php';

/**
 * SearchSubmitService 刻画性覆盖测试（补齐 SearchSubmitServiceTest 未达的分支）。
 *
 * 分层：
 *  1. 进程内反射：配置矩阵 / site|token 防注入 / shouldMarkSearchSubmitted /
 *     curl errno 分支（proxy 指向死端口 → 连接拒绝）。
 *  2. 子进程 + 本地代理：真实 curl 请求经 http_proxy / https_proxy 落到
 *     tests/fixtures/https-connect-proxy.php（CONNECT→TLS MITM 处理头条 s.gif；
 *     absolute-form 明文处理百度 http://data.zz.baidu.com），capture 断言
 *     请求行/方法/header/body。worker：tests/tools/search-submit-worker.php。
 *
 * 网络不变式：一切 curl 都必须走路由到 127.0.0.1 的代理或死端口，
 * 进程外请求绝不直连真实百度/头条。
 * 前置：isEndpointAllowed 依赖 gethostbyname 真实 DNS；DNS 不可用则跳过网络用例。
 */
final class SearchSubmitServiceCoverageTest extends TestCase
{
    private const ORDER_NUMBER = 'ORD-SRCH-0001';
    private const PAGE_URL = 'https://www.weixunchong.com/page/' . self::ORDER_NUMBER . '.html';

    /** @var mixed */
    private $previousEnv;
    private string $tmpDir = '';
    /** @var resource|null */
    private $proxyProc = null;
    /** @var array<int,resource> */
    private array $proxyPipes = [];
    /** @var array<string,mixed> */
    private array $proxyEnvBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = EnvConfig::all();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_srch_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        Logger::setLogDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        $this->restoreProxyEnv();
        $this->stopProxy();
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function invokePrivate(string $method, string $url): array
    {
        $m = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, $method));
        return (array) $m->invoke(null, $url);
    }

    private function invokeShouldMark(array $results): bool
    {
        $m = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, 'shouldMarkSearchSubmitted'));
        // invoke 是 variadic：直接把数组当第一个实参，勿再包一层
        return (bool) $m->invoke(null, $results);
    }

    private function dnsAvailable(): bool
    {
        foreach (['data.zz.baidu.com', 'zhanzhang.toutiao.com'] as $host) {
            if (@gethostbyname($host) === $host) {
                return false;
            }
        }
        return true;
    }

    private function requireDns(): void
    {
        if (!$this->dnsAvailable()) {
            self::markTestSkipped('data.zz.baidu.com / zhanzhang.toutiao.com DNS 不可解析');
        }
    }

    // ------------------------------------------------------------------
    // isEndpointAllowed：补充边界
    // ------------------------------------------------------------------

    /** @dataProvider endpointBlockedProvider */
    public function testEndpointGuardBlocksMalformedAndLookalike(string $endpoint): void
    {
        $m = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, 'isEndpointAllowed'));
        self::assertFalse((bool) $m->invoke(null, $endpoint));
    }

    /** @return array<string,array{0:string}> */
    public static function endpointBlockedProvider(): array
    {
        return [
            'empty'              => [''],
            'no host'            => ['http://'],
            'gopher scheme'      => ['gopher://data.zz.baidu.com/x'],
            'lookalike suffix'   => ['http://data.zz.baidu.com.evil.example/'],
            'lookalike prefix'   => ['http://evil-data.zz.baidu.com/'],
            'uppercase host'     => ['https://ZHANZHANG.TOUTIAO.COM/s.gif'],
            'urlencoded host'    => ['http://data.zz.baidu.com%2eevil.com/'],
        ];
    }

    public function testEndpointGuardAcceptsWhitelistedHostsWhenDnsUp(): void
    {
        $this->requireDns();
        $m = wxc_test_accessible(new ReflectionMethod(SearchSubmitService::class, 'isEndpointAllowed'));
        self::assertTrue((bool) $m->invoke(null, 'http://data.zz.baidu.com/urls?site=x&token=y'));
        self::assertTrue((bool) $m->invoke(null, 'https://zhanzhang.toutiao.com/s.gif?url=x&token=y'));
    }

    // ------------------------------------------------------------------
    // submitToBaidu 配置矩阵（进程内，不发请求的分支）
    // ------------------------------------------------------------------

    /** @dataProvider baiduConfigMatrixProvider */
    public function testSubmitToBaiduConfigMatrix(array $env, string $expectedReason): void
    {
        EnvConfig::setForTesting($env);
        $result = $this->invokePrivate('submitToBaidu', self::PAGE_URL);
        self::assertTrue($result['skipped']);
        self::assertSame($expectedReason, $result['reason']);
    }

    /** @return array<string,array{0:array,1:string}> */
    public static function baiduConfigMatrixProvider(): array
    {
        return [
            'both missing' => [[], 'baidu_not_configured'],
            'site only'    => [['BAIDU_SUBMIT_SITE' => 'www.weixunchong.com'], 'baidu_not_configured'],
            'token only'   => [['BAIDU_SUBMIT_TOKEN' => 'tok123'], 'baidu_not_configured'],
            'site space'   => [[
                'BAIDU_SUBMIT_SITE' => 'www.exa mple.com',
                'BAIDU_SUBMIT_TOKEN' => 'tok123',
            ], 'baidu_site_invalid_format'],
            'site query'   => [[
                'BAIDU_SUBMIT_SITE' => 'www.evil.com/?a=1',
                'BAIDU_SUBMIT_TOKEN' => 'tok123',
            ], 'baidu_site_invalid_format'],
            'token space'  => [[
                'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tok en',
            ], 'baidu_token_invalid_format'],
            'token symbol' => [[
                'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tok+en=',
            ], 'baidu_token_invalid_format'],
        ];
    }

    public function testSubmitToToutiaoTokenMatrix(): void
    {
        EnvConfig::setForTesting([]);
        self::assertSame('toutiao_not_configured', $this->invokePrivate('submitToToutiao', self::PAGE_URL)['reason']);

        foreach (['xyz123', 'ABC DEF', 'abc-def', 'abc_123'] as $bad) {
            EnvConfig::setForTesting(['TOUTIAO_PUSH_TOKEN' => $bad]);
            self::assertSame('toutiao_token_invalid_format', $this->invokePrivate('submitToToutiao', self::PAGE_URL)['reason'], $bad);
        }
    }

    // ------------------------------------------------------------------
    // curl errno 分支（进程内：proxy 指死端口 → 连接拒绝；绝不直连外网）
    // ------------------------------------------------------------------

    public function testSubmitToBaiduCurlErrorBranch(): void
    {
        $this->requireDns();
        EnvConfig::setForTesting([
            'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
            'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
        ]);
        $this->pointProxiesAtDeadPort();

        $result = $this->invokePrivate('submitToBaidu', self::PAGE_URL);

        self::assertFalse($result['skipped']);
        self::assertFalse($result['success']);
        self::assertArrayHasKey('error', $result);
        self::assertStringContainsString('curl_errno=', (string) file_get_contents($this->tmpDir . '/default.log'));
    }

    public function testSubmitToBaiduBareDomainSiteProceedsToTransport(): void
    {
        $this->requireDns();
        EnvConfig::setForTesting([
            'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com', // 无 scheme → 走第二条正则
            'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
        ]);
        $this->pointProxiesAtDeadPort();

        $result = $this->invokePrivate('submitToBaidu', self::PAGE_URL);

        self::assertFalse($result['skipped'], '纯域名 site 合法，必须进入 transport');
    }

    public function testSubmitToToutiaoCurlErrorBranch(): void
    {
        $this->requireDns();
        EnvConfig::setForTesting(['TOUTIAO_PUSH_TOKEN' => 'abcdef0123456789']);
        $this->pointProxiesAtDeadPort();

        $result = $this->invokePrivate('submitToToutiao', self::PAGE_URL);

        self::assertFalse($result['skipped']);
        self::assertFalse($result['success']);
        self::assertArrayHasKey('error', $result);
    }

    // ------------------------------------------------------------------
    // shouldMarkSearchSubmitted 边界
    // ------------------------------------------------------------------

    public function testShouldMarkSearchSubmittedEdgeCases(): void
    {
        self::assertFalse($this->invokeShouldMark([]), '无渠道结果不得标记');
        self::assertFalse($this->invokeShouldMark([['skipped' => false, 'success' => false]]));
        self::assertTrue($this->invokeShouldMark([['skipped' => false, 'success' => true]]));
        self::assertFalse($this->invokeShouldMark([
            ['skipped' => true],
            ['skipped' => true],
        ]));
    }

    // ------------------------------------------------------------------
    // 子进程：真实 curl 经本地代理（MITM / forward）
    // ------------------------------------------------------------------

    public function testSubmitDueOrdersEmptyList(): void
    {
        $out = $this->runSearchWorker(['mode' => 'due', 'orders' => [], 'env' => []]);
        self::assertSame(['total' => 0, 'baidu_ok' => 0, 'toutiao_ok' => 0, 'skipped' => 0], $out['stats']);
        self::assertSame([], $out['updates']);
    }

    public function testSubmitDueOrdersAllSkippedWhenUnconfigured(): void
    {
        // findDueForSearchSubmit 已过滤空 order_number → total=1；
        // 唯一订单双渠道未配置 → skipped++，不标记
        $out = $this->runSearchWorker(['mode' => 'due', 'orders' => ['', self::ORDER_NUMBER], 'env' => []]);

        self::assertSame(1, $out['stats']['total']);
        self::assertSame(1, $out['stats']['skipped']);
        self::assertSame(0, $out['stats']['baidu_ok']);
        self::assertSame(0, $out['stats']['toutiao_ok']);
        self::assertSame([], $out['updates']);
    }

    public function testSubmitDueOrdersSuccessMarksSubmittedAndCapturesWireShape(): void
    {
        $this->requireDns();
        $proxy = $this->startProxyWithHostModes([
            'data.zz.baidu.com' => 'baidu_ok',
            'zhanzhang.toutiao.com' => 'gif0',
        ]);

        $out = $this->runSearchWorker([
            'mode' => 'due',
            'orders' => [self::ORDER_NUMBER],
            'env' => [
                'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
                'TOUTIAO_PUSH_TOKEN' => 'abcdef0123456789',
            ],
        ], $proxy);

        self::assertSame(1, $out['stats']['total']);
        self::assertSame(1, $out['stats']['baidu_ok']);
        self::assertSame(1, $out['stats']['toutiao_ok']);
        self::assertSame(0, $out['stats']['skipped']);

        // markSearchSubmitted：写 search_submitted_at，按 order_number 绑主体
        self::assertCount(1, $out['updates']);
        $upd = $out['updates'][0];
        self::assertSame('wx_submitted_info', $upd['table']);
        self::assertSame('order_number = ?', $upd['where']);
        self::assertSame([self::ORDER_NUMBER], $upd['params']);
        self::assertGreaterThan(0, (int) $upd['data']['search_submitted_at']);

        // 百度 wire 形状：absolute-form POST、text/plain body 为页面 URL
        self::assertStringContainsString(
            'POST http://data.zz.baidu.com/urls?site=www.weixunchong.com&token=tokabc123 HTTP/1.1',
            $out['capture']
        );
        self::assertStringContainsString('Host: data.zz.baidu.com', $out['capture']);
        self::assertStringContainsString('Content-Type: text/plain', $out['capture']);
        self::assertStringContainsString(self::PAGE_URL, $out['capture']);

        // 头条 wire 形状：CONNECT zhanzhang.toutiao.com:443 后 GET /s.gif
        self::assertStringContainsString('GET /s.gif?url=', $out['capture']);
        self::assertStringContainsString('token=abcdef0123456789', $out['capture']);
        self::assertStringContainsString('weixunchong-bot/1.0', $out['capture']);
        self::assertStringContainsString(urlencode(self::PAGE_URL), $out['capture']);
    }

    public function testSubmitDueOrdersBaiduHttpFailureSkipsMark(): void
    {
        $this->requireDns();
        $proxy = $this->startProxyWithHostModes([
            'data.zz.baidu.com' => 'http500',
            'zhanzhang.toutiao.com' => 'gif0',
        ]);

        $out = $this->runSearchWorker([
            'mode' => 'due',
            'orders' => [self::ORDER_NUMBER],
            'env' => [
                'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
                'TOUTIAO_PUSH_TOKEN' => 'abcdef0123456789',
            ],
        ], $proxy);

        self::assertSame(0, $out['stats']['baidu_ok']);
        self::assertSame(1, $out['stats']['toutiao_ok']);
        self::assertSame([], $out['updates'], '任一实际渠道失败 → 不标记，下轮重试');
    }

    public function testSubmitDueOrdersToutiaoRejectionSkipsMark(): void
    {
        $this->requireDns();
        $proxy = $this->startProxyWithHostModes([
            'data.zz.baidu.com' => 'baidu_ok',
            'zhanzhang.toutiao.com' => 'gif42',
        ]);

        $out = $this->runSearchWorker([
            'mode' => 'due',
            'orders' => [self::ORDER_NUMBER],
            'env' => [
                'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
                'TOUTIAO_PUSH_TOKEN' => 'abcdef0123456789',
            ],
        ], $proxy);

        self::assertSame(1, $out['stats']['baidu_ok']);
        self::assertSame(0, $out['stats']['toutiao_ok'], 'size=42 占位 gif = 头条拒绝');
        self::assertSame([], $out['updates']);
    }

    public function testSubmitDueOrdersPartialConfigMarksWhenAttemptedChannelOk(): void
    {
        $this->requireDns();
        $proxy = $this->startProxyWithHostModes(['data.zz.baidu.com' => 'baidu_ok']);

        $out = $this->runSearchWorker([
            'mode' => 'due',
            'orders' => [self::ORDER_NUMBER],
            'env' => [
                'BAIDU_SUBMIT_SITE' => 'www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
                // toutiao 未配置 → skipped；baidu 成功 → 标记
            ],
        ], $proxy);

        self::assertSame(1, $out['stats']['baidu_ok']);
        self::assertSame(0, $out['stats']['toutiao_ok']);
        self::assertSame(0, $out['stats']['skipped'], '一渠道配置一渠道缺失不算 skipped');
        self::assertCount(1, $out['updates']);
    }

    /** @dataProvider toutiaoBeaconModeProvider */
    public function testToutiaoBeaconResponseMapping(string $mode, array $expect): void
    {
        $this->requireDns();
        $proxy = $this->startProxyWithHostModes(['zhanzhang.toutiao.com' => $mode]);

        $out = $this->runSearchWorker([
            'mode' => 'toutiao',
            'url' => self::PAGE_URL,
            'env' => ['TOUTIAO_PUSH_TOKEN' => 'abcdef0123456789'],
        ], $proxy);

        foreach ($expect as $k => $v) {
            self::assertSame($v, $out['result'][$k] ?? null, "key={$k}");
        }
    }

    /** @return array<string,array{0:string,1:array}> */
    public static function toutiaoBeaconModeProvider(): array
    {
        return [
            'size 0 → 收录接受' => ['gif0', [
                'skipped' => false, 'success' => true, 'mode' => 'beacon', 'response_size' => 0,
            ]],
            'size 42 → 占位拒绝' => ['gif42', [
                'skipped' => false, 'success' => false, 'reason' => 'rejected_by_toutiao', 'response_size' => 42,
            ]],
            'http 500 → http_code' => ['http500', [
                'skipped' => false, 'success' => false, 'http_code' => 500,
            ]],
        ];
    }

    public function testBaiduPostSuccessViaProxy(): void
    {
        $this->requireDns();
        $proxy = $this->startProxyWithHostModes(['data.zz.baidu.com' => 'baidu_ok']);

        $out = $this->runSearchWorker([
            'mode' => 'baidu',
            'url' => self::PAGE_URL,
            'env' => [
                'BAIDU_SUBMIT_SITE' => 'https://www.weixunchong.com',
                'BAIDU_SUBMIT_TOKEN' => 'tokabc123',
            ],
        ], $proxy);

        self::assertFalse($out['result']['skipped']);
        self::assertTrue($out['result']['success']);
        self::assertSame('{"remain":4999,"success":1}', $out['result']['response']);
        // site 带 scheme → 第一正则合法 → site 原样拼接
        self::assertStringContainsString(
            'site=https://www.weixunchong.com&token=tokabc123',
            $out['capture']
        );
    }

    // ------------------------------------------------------------------
    // 基建：代理 + worker
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $hostModes host → mode 路由
     * @return array{port:int,capture:string}
     */
    private function startProxyWithHostModes(array $hostModes): array
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('openssl extension required for MITM fixture');
        }
        $cert = MitmTlsAuthority::issue($this->tmpDir, ['zhanzhang.toutiao.com']);
        $modeFile = $this->tmpDir . '/mode_' . bin2hex(random_bytes(3)) . '.txt';
        $capFile = $this->tmpDir . '/cap_' . bin2hex(random_bytes(3)) . '.txt';
        $lines = [];
        foreach ($hostModes as $host => $mode) {
            $lines[] = $host . '=' . $mode;
        }
        file_put_contents($modeFile, implode("\n", $lines) . "\n");

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);

        $proc = proc_open(
            [
                PHP_BINARY,
                APP_ROOT . '/tests/fixtures/https-connect-proxy.php',
                (string) $port,
                $cert['cert'],
                $cert['key'],
                $modeFile,
                $capFile,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            APP_ROOT
        );
        self::assertIsResource($proc, 'proxy 启动失败');
        $this->proxyProc = $proc;
        $this->proxyPipes = $pipes;
        $this->certCa = $cert['ca'];

        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            if (is_file($capFile . '.ready')) {
                $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if (is_resource($conn)) {
                    fclose($conn);
                    return ['port' => $port, 'capture' => $capFile];
                }
            }
            usleep(50000);
        }
        self::fail('proxy 未就绪');
    }

    private string $certCa = '';

    /**
     * @param array{port:int,capture:string}|null $proxy
     * @return array{stats?:array,updates?:array,result?:array,capture:string}
     */
    private function runSearchWorker(array $config, ?array $proxy = null): array
    {
        $workerConfig = $this->tmpDir . '/wcfg_' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($workerConfig, json_encode($config, JSON_UNESCAPED_UNICODE));

        $cmd = [PHP_BINARY];
        $env = [
            'APP_ENV' => 'testing',
            'PATH' => (string) getenv('PATH'),
            'HOME' => (string) getenv('HOME'),
            'no_proxy' => '',
            'NO_PROXY' => '',
        ];
        if ($proxy !== null) {
            $proxyUrl = 'http://127.0.0.1:' . $proxy['port'];
            $env['http_proxy'] = $proxyUrl;
            $env['https_proxy'] = $proxyUrl;
            $env['HTTP_PROXY'] = $proxyUrl;
            $env['HTTPS_PROXY'] = $proxyUrl;
            if ($this->certCa !== '') {
                $cmd[] = '-d';
                $cmd[] = 'openssl.cafile=' . $this->certCa;
            }
        }
        $cmd[] = APP_ROOT . '/tests/tools/search-submit-worker.php';
        $cmd[] = $workerConfig;

        $process = proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            APP_ROOT,
            $env
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertSame(0, $code, 'worker stderr: ' . $stderr);

        $lines = array_values(array_filter(explode("\n", trim($stdout))));
        $decoded = json_decode((string) end($lines), true);
        self::assertIsArray($decoded, 'worker stdout: ' . $stdout);
        // mode=due → {stats,updates}；mode=baidu|toutiao → 结果数组本身 → 归一化为 {result}
        if (!isset($decoded['stats'])) {
            $decoded = ['result' => $decoded];
        }
        $decoded['capture'] = ($proxy !== null && is_file($proxy['capture']))
            ? (string) file_get_contents($proxy['capture'])
            : '';
        return $decoded;
    }

    private function stopProxy(): void
    {
        if (is_resource($this->proxyProc)) {
            proc_terminate($this->proxyProc);
            proc_close($this->proxyProc);
            $this->proxyProc = null;
        }
        foreach ($this->proxyPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->proxyPipes = [];
    }

    private function pointProxiesAtDeadPort(): void
    {
        foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            if (!array_key_exists($name, $this->proxyEnvBackup)) {
                $this->proxyEnvBackup[$name] = getenv($name);
            }
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            if (!array_key_exists($name, $this->proxyEnvBackup)) {
                $this->proxyEnvBackup[$name] = getenv($name);
            }
            putenv($name);
        }
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->proxyEnvBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->proxyEnvBackup = [];
    }
}

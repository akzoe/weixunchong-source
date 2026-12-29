<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/MomentsStudio/MomentsStudioService.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';

/**
 * MomentsStudioService 刻画性覆盖测试（补齐 MomentsStudioServiceTest 未达的 IO 分支）。
 *
 * 策略：
 *  - cacheRemoteImage / resolvePublicHostIp / fetchRemoteImage / decodePhotos
 *    全部经反射直测，分层隔离：scheme/host 白名单 → cache hit → DNS 解析 →
 *    fetch（http_proxy → 127.0.0.1 上的 http-canned-server.php）→ 图片校验 → 写盘。
 *  - fetchRemoteImage 还用 CURLOPT_RESOLVE 实测：白名单 host 钉到 127.0.0.1:80
 *    （docker 内 unprivileged port start=0，可绑 80；宿主环境绑不了则 skip）。
 *  - 真网络不变式：一切远程图片请求经 http_proxy 或 RESOLVE=127.0.0.1 落地到
 *    本地 fixture，绝不直连 img.weixunchong.com。
 *  - DNS 用例依赖 gethostbyname/dns_get_record 真实解析白名单 host；
 *    不可解析时 skip（与 SearchSubmitServiceTest 同款 guard）。
 */
final class MomentsStudioServiceCoverageTest extends TestCase
{
    private const GIF_HEX = '47494638396101000100800000000000ffffff21f90401000000002c00000000010001000002024401003b';
    private const HOST = 'img.weixunchong.com';

    private string $tmpDir = '';
    private string $cacheDir = '';
    /** @var resource|null */
    private $cannedProc = null;
    /** @var array<int,resource> */
    private array $cannedPipes = [];
    private int $cannedPort = 0;
    private string $cannedModeFile = '';
    private string $cannedCapture = '';
    /** @var array<string,mixed> */
    private array $proxyBackup = [];
    /** @var array<int,string> */
    private array $createdCacheFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_mmts_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        $this->cacheDir = $this->tmpDir . '/cache';
        Logger::setLogDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        $this->stopCanned();
        $this->restoreProxyEnv();
        foreach ($this->createdCacheFiles as $f) {
            @unlink($f);
        }
        $this->removeTree($this->tmpDir);
        Logger::reset();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function invoke(string $method, ...$args)
    {
        $m = wxc_test_accessible(new ReflectionMethod(MomentsStudioService::class, $method));
        return $m->invoke(null, ...$args);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? $this->removeTree($f) : @unlink($f);
        }
        @rmdir($dir);
    }

    private function requireDnsForWhitelistedHost(): void
    {
        if (@gethostbyname(self::HOST) === self::HOST) {
            self::markTestSkipped(self::HOST . ' DNS 不可解析');
        }
    }

    private function clearAllProxyEnv(): void
    {
        foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            if (!array_key_exists($name, $this->proxyBackup)) {
                $this->proxyBackup[$name] = getenv($name);
            }
            putenv($name);
        }
    }

    private function pointHttpProxyToCanned(): void
    {
        $this->clearAllProxyEnv();
        $this->startCanned();
        $url = 'http://127.0.0.1:' . $this->cannedPort;
        putenv('http_proxy=' . $url);
        putenv('https_proxy=' . $url);
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->proxyBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->proxyBackup = [];
    }

    private function startCanned(): void
    {
        if ($this->cannedProc !== null) {
            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->cannedPort = (int) substr(strrchr($address, ':'), 1);
        $this->cannedModeFile = $this->tmpDir . '/canned_mode.txt';
        $this->cannedCapture = $this->tmpDir . '/canned_capture.jsonl';
        file_put_contents($this->cannedModeFile, "ok\n");

        $this->cannedProc = proc_open(
            [wxc_test_php_cli(), '-S', '127.0.0.1:' . $this->cannedPort, APP_ROOT . '/tests/fixtures/http-canned-server.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $this->tmpDir . '/canned-out.log', 'a'],
                2 => ['file', $this->tmpDir . '/canned-err.log', 'a'],
            ],
            $pipes,
            APP_ROOT,
            [
                'PATH' => (string) getenv('PATH'),
                'HOME' => (string) getenv('HOME'),
                'WXC_CANNED_MODE_FILE' => $this->cannedModeFile,
                'WXC_CAPTURE_FILE' => $this->cannedCapture,
            ]
        );
        self::assertIsResource($this->cannedProc, 'canned server 启动失败');
        $this->cannedPipes = $pipes;

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $this->cannedPort . '/?__ping',
            'canned-php-s',
            $this->tmpDir . '/canned-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
    }

    private function cannedMode(string $mode): void
    {
        $this->startCanned();
        file_put_contents($this->cannedModeFile, $mode . "\n");
    }

    private function stopCanned(): void
    {
        foreach ($this->cannedPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->cannedPipes = [];
        if (is_resource($this->cannedProc)) {
            proc_terminate($this->cannedProc);
            proc_close($this->cannedProc);
            $this->cannedProc = null;
        }
        $this->cannedPort = 0;
    }

    // ------------------------------------------------------------------
    // decodePhotos 剩余分支（经反射直测）
    // ------------------------------------------------------------------

    /** @dataProvider decodePhotosProvider */
    public function testDecodePhotosMatrix($raw, array $expected): void
    {
        self::assertSame($expected, $this->invoke('decodePhotos', $raw));
    }

    /** @return array<string,array{0:mixed,1:array}> */
    public static function decodePhotosProvider(): array
    {
        return [
            'direct array'        => [['a.jpg', '', 'b.jpg'], ['a.jpg', 'b.jpg']],
            'non-string non-array int' => [123, []],
            'null'                => [null, []],
            'blank string'        => ['   ', []],
            'json scalar → explode' => ['5', ['5']],
            'json object values'  => ['{"a":"u1","b":"u2"}', ['u1', 'u2']],
            'json nested non-string' => ['[["x"],7,"u3"]', ['u3']],
            'comma list w blanks' => ['u1,, u2 ,', ['u1', 'u2']],
        ];
    }

    // ------------------------------------------------------------------
    // cacheRemoteImage —— 前置短路（不触网）
    // ------------------------------------------------------------------

    public function testCacheRemoteImageEmptySourceReturnsNull(): void
    {
        self::assertNull($this->invoke('cacheRemoteImage', '', $this->cacheDir));
    }

    /** @dataProvider badSchemeProvider */
    public function testCacheRemoteImageRejectsNonHttpSchemes(string $url): void
    {
        self::assertNull($this->invoke('cacheRemoteImage', $url, $this->cacheDir));
    }

    /** @return array<string,array{0:string}> */
    public static function badSchemeProvider(): array
    {
        return [
            'ftp'      => ['ftp://img.weixunchong.com/x.jpg'],
            'data uri' => ['data:image/png;base64,AAAA'],
            'relative' => ['/upload/x.jpg'],
            'scheme-relative' => ['//img.weixunchong.com/x.jpg'],
        ];
    }

    public function testCacheRemoteImageRejectsDisallowedHost(): void
    {
        self::assertNull($this->invoke('cacheRemoteImage', 'https://evil.example.com/x.jpg', $this->cacheDir));
        self::assertNull($this->invoke('cacheRemoteImage', 'https://img.weixunchong.com.evil.com/x.jpg', $this->cacheDir));
    }

    public function testCacheRemoteImageReturnsNullWhenCacheDirUncreatable(): void
    {
        // cacheDir 是已存在的文件 → mkdir 必败 → null。
        // 生产用裸 mkdir（warning 落 PHP 日志）；测试期吞掉该 warning 防 error 转换。
        $blocker = $this->tmpDir . '/not-a-dir';
        file_put_contents($blocker, 'x');

        set_error_handler(static function (): bool {
            return true;
        }, E_WARNING);
        try {
            $result = $this->invoke(
                'cacheRemoteImage',
                'https://img.weixunchong.com/x.jpg',
                $blocker . '/sub'
            );
        } finally {
            restore_error_handler();
        }

        self::assertNull($result);
    }

    public function testCacheRemoteImageCacheHitShortCircuitsBeforeDns(): void
    {
        mkdir($this->cacheDir, 0755, true);
        $url = 'https://img.weixunchong.com/seeded.jpg';
        $cacheFile = $this->cacheDir . '/' . md5($url) . '.jpg';
        file_put_contents($cacheFile, 'seeded');

        self::assertSame($cacheFile, $this->invoke('cacheRemoteImage', $url, $this->cacheDir));
    }

    // ------------------------------------------------------------------
    // resolvePublicHostIp —— 私有/解析失败/成功
    // ------------------------------------------------------------------

    public function testResolvePublicHostIpEmptyHost(): void
    {
        self::assertNull($this->invoke('resolvePublicHostIp', ''));
    }

    public function testResolvePublicHostIpRejectsPrivateResolution(): void
    {
        // localhost → A 127.0.0.1 → NO_PRIV_RANGE 拒 → null
        self::assertNull($this->invoke('resolvePublicHostIp', 'localhost'));
    }

    public function testResolvePublicHostIpReturnsNullWhenUnresolvable(): void
    {
        // 64 字符 label 超 DNS 上限 → dns_get_record false + gethostbyname 回落失败 → null
        // （不用 .invalid：部分 resolver 劫持 NXDOMAIN 到伪 IP）
        self::assertNull($this->invoke('resolvePublicHostIp', str_repeat('a', 64) . '.com'));
    }

    public function testResolvePublicHostIpReturnsPublicIpForWhitelistedHost(): void
    {
        $this->requireDnsForWhitelistedHost();
        $ip = $this->invoke('resolvePublicHostIp', self::HOST);
        self::assertIsString($ip);
        self::assertNotFalse(
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        );
    }

    // ------------------------------------------------------------------
    // fetchRemoteImage —— CURLOPT_RESOLVE 钉 127.0.0.1，零外网
    // ------------------------------------------------------------------

    private function cannedOnPort80(): bool
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:80', $errno, $error);
        if (!is_resource($socket)) {
            return false;
        }
        fclose($socket);
        // 占用真实 80 起 canned
        $this->cannedModeFile = $this->tmpDir . '/canned80_mode.txt';
        $this->cannedCapture = $this->tmpDir . '/canned80_capture.jsonl';
        file_put_contents($this->cannedModeFile, "img\n");
        $this->cannedProc = proc_open(
            [wxc_test_php_cli(), '-S', '127.0.0.1:80', APP_ROOT . '/tests/fixtures/http-canned-server.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $this->tmpDir . '/canned80-out.log', 'a'],
                2 => ['file', $this->tmpDir . '/canned80-err.log', 'a'],
            ],
            $pipes,
            APP_ROOT,
            [
                'PATH' => (string) getenv('PATH'),
                'HOME' => (string) getenv('HOME'),
                'WXC_CANNED_MODE_FILE' => $this->cannedModeFile,
                'WXC_CAPTURE_FILE' => $this->cannedCapture,
            ]
        );
        if (!is_resource($this->cannedProc)) {
            return false;
        }
        $this->cannedPipes = $pipes;
        $error = PhpServerFixture::wait(
            'http://127.0.0.1:80/?__ping',
            'canned-php-s',
            $this->tmpDir . '/canned80-err.log'
        );
        if ($error !== '') {
            return false;
        }
        return true;
    }

    public function testFetchRemoteImageSuccessViaResolvePin(): void
    {
        $this->clearAllProxyEnv();
        if (!$this->cannedOnPort80()) {
            self::markTestSkipped('无法绑定 127.0.0.1:80（非 unprivileged 环境）');
        }

        // RESOLVE 把白名单 host 钉到 127.0.0.1:80 → curl 直连本地 canned
        $binary = $this->invoke(
            'fetchRemoteImage',
            'http://img.weixunchong.com/pet.jpg',
            'img.weixunchong.com',
            'http',
            '127.0.0.1'
        );

        self::assertSame(hex2bin(self::GIF_HEX), $binary);
        self::assertNotFalse(@getimagesizefromstring((string) $binary));
        $cap = (string) file_get_contents($this->cannedCapture);
        self::assertStringContainsString('pet.jpg', $cap);
        self::assertStringContainsString('img.weixunchong.com', $cap, 'Host 头必须保持原 host');
    }

    public function testFetchRemoteImageNon200ReturnsFalse(): void
    {
        $this->clearAllProxyEnv();
        if (!$this->cannedOnPort80()) {
            self::markTestSkipped('无法绑定 127.0.0.1:80');
        }
        file_put_contents($this->cannedModeFile, "redir\n");

        $binary = $this->invoke(
            'fetchRemoteImage',
            'http://img.weixunchong.com/pet.jpg',
            'img.weixunchong.com',
            'http',
            '127.0.0.1'
        );

        self::assertFalse($binary, '302 + FOLLOWLOCATION=false → httpCode=302 → false');
    }

    public function testFetchRemoteImageIpv6ResolveBracketFormat(): void
    {
        $this->clearAllProxyEnv();
        // IPv6 ip → RESOLVE 条目走 [ip] 括号分支；::1:443 无服务 → 连接失败 → false
        $binary = $this->invoke(
            'fetchRemoteImage',
            'https://img.weixunchong.com/pet.jpg',
            'img.weixunchong.com',
            'https',
            '::1'
        );

        self::assertFalse($binary);
    }

    // ------------------------------------------------------------------
    // cacheRemoteImage —— fetch 经 http_proxy 到 canned（零外网）
    // ------------------------------------------------------------------

    public function testCacheRemoteImageFetchFailureReturnsNull(): void
    {
        $this->requireDnsForWhitelistedHost();
        $this->pointHttpProxyToCanned();
        $this->cannedMode('err500');

        $result = $this->invoke('cacheRemoteImage', 'http://img.weixunchong.com/miss.jpg', $this->cacheDir);

        self::assertNull($result);
    }

    /** @dataProvider nonImageBodyProvider */
    public function testCacheRemoteImageRejectsNonImage200Body(string $mode): void
    {
        $this->requireDnsForWhitelistedHost();
        $this->pointHttpProxyToCanned();
        $this->cannedMode($mode);

        $result = $this->invoke('cacheRemoteImage', 'http://img.weixunchong.com/notimg-' . $mode . '.jpg', $this->cacheDir);

        self::assertNull($result, "mode={$mode} 的 200 body 非图片 → getimagesizefromstring 拒");
    }

    /** @return array<string,array{0:string}> */
    public static function nonImageBodyProvider(): array
    {
        return [
            'json body'  => ['ok'],
            '42 x bytes' => ['gif42'],
        ];
    }

    public function testCacheRemoteImageFullSuccessWritesCacheFile(): void
    {
        $this->requireDnsForWhitelistedHost();
        $this->pointHttpProxyToCanned();
        $this->cannedMode('img');

        $url = 'http://img.weixunchong.com/real-' . bin2hex(random_bytes(3)) . '.jpg';
        $expected = $this->cacheDir . '/' . md5($url) . '.jpg';
        $this->createdCacheFiles[] = $expected;

        $result = $this->invoke('cacheRemoteImage', $url, $this->cacheDir);

        self::assertSame($expected, $result);
        self::assertFileExists($expected);
        self::assertSame(hex2bin(self::GIF_HEX), (string) file_get_contents($expected));

        // 第二次命中缓存（file_exists 短路）
        self::assertSame($expected, $this->invoke('cacheRemoteImage', $url, $this->cacheDir));
    }

    public function testCacheRemoteImageWriteFailureReturnsNull(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root 下 0555 目录仍可写');
        }
        $this->requireDnsForWhitelistedHost();
        $this->pointHttpProxyToCanned();
        $this->cannedMode('img');

        $roDir = $this->tmpDir . '/readonly';
        mkdir($roDir, 0555, true);

        $result = $this->invoke(
            'cacheRemoteImage',
            'http://img.weixunchong.com/wfail-' . bin2hex(random_bytes(3)) . '.jpg',
            $roDir
        );

        self::assertNull($result, 'file_put_contents 失败 → null');
        chmod($roDir, 0755);
    }

    // ------------------------------------------------------------------
    // resolveImageUrl —— preview→raw 两级回退链（经 renderContext）
    // ------------------------------------------------------------------

    private function renderImageUrl(array $orderData): string
    {
        $ctx = MomentsStudioService::renderContext($orderData + [
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25',
            'pay_lostlocation' => '国贸',
            'pay_photos' => '',
        ], 'final');
        return (string) $ctx['imageUrl'];
    }

    public function testResolveImageUrlFallsBackFromPreviewToRaw(): void
    {
        $this->requireDnsForWhitelistedHost();
        // preview 请求必失败（死 proxy）；raw 预置缓存命中 → 返回 raw 缓存 URL
        $this->pointHttpProxyToCanned();
        $this->cannedMode('err500');

        $raw = 'https://img.weixunchong.com/rawonly-' . bin2hex(random_bytes(3)) . '.jpg';
        $appCacheDir = APP_ROOT . '/upload/wxpreview-cache';
        if (!is_dir($appCacheDir)) {
            mkdir($appCacheDir, 0755, true);
        }
        $rawFile = $appCacheDir . '/' . md5($raw) . '.jpg';
        file_put_contents($rawFile, 'raw-bytes');
        $this->createdCacheFiles[] = $rawFile;
        $previewFile = $appCacheDir . '/' . md5($raw . '!PYQ_preview.jpg') . '.jpg';
        @unlink($previewFile); // 确保 preview 无缓存 → 必须走 fetch 失败分支

        $url = $this->renderImageUrl(['pay_photos' => '["' . $raw . '"]']);

        self::assertSame('/app/upload/wxpreview-cache/' . rawurlencode(basename($rawFile)), $url);
    }

    public function testResolveImageUrlDefaultsWhenBothAttemptsFail(): void
    {
        $this->requireDnsForWhitelistedHost();
        $this->pointHttpProxyToCanned();
        $this->cannedMode('err500');

        $url = $this->renderImageUrl([
            'pay_photos' => '["https://img.weixunchong.com/never-' . bin2hex(random_bytes(3)) . '.jpg"]',
        ]);

        self::assertSame(MomentsStudioService::defaultImageUrl(), $url);
    }

    public function testResolveImageUrlDefaultsForNonHttpPhoto(): void
    {
        // 非 http(s) 源在 scheme 闸直接拒 → 两级都 null → 默认头像（无需 DNS/网络）
        $url = $this->renderImageUrl(['pay_photos' => '["data:image/png;base64,AAAA"]']);

        self::assertSame(MomentsStudioService::defaultImageUrl(), $url);
    }

    public function testRenderContextIsPreviewForUnknownQualityIsFalse(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25',
            'pay_lostlocation' => '国贸',
            'pay_photos' => '',
        ], 'anything-else');

        self::assertFalse($ctx['isPreview']);
        self::assertSame(MomentsStudioService::defaultImageUrl(), $ctx['imageUrl']);
    }
}

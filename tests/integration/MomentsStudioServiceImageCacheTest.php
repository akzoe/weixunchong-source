<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../core/modules/MomentsStudio/MomentsStudioService.php';

/**
 * MomentsStudioService · cacheRemoteImage / cacheDir IO 边界 集成测试
 *
 * 与 tests/unit/MomentsStudioServiceTest.php 互补：
 *   - unit 文件覆盖纯函数（composeAdContent / defaultImageUrl）
 *   - 本文件覆盖 IO 副作用（cacheRemoteImage 的 reject 路径 + 缓存命中 + cacheDir）
 *
 * 不覆盖：
 *   - 真实远程下载（依赖网络，归 e2e / 手动验证）
 *
 * IO 边界（cacheRemoteImage 通过 reflection 访问）：
 *   - 空 URL / 非 http(s) 协议 / 白名单外 host → null
 *   - 缓存命中（file_exists 短路）→ 直接返回 cacheFile，不再网络读
 *   - cacheDir 不存在时自动 mkdir
 */
final class MomentsStudioServiceImageCacheTest extends IntegrationTestCase
{
    private string $sandboxDir;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        // 每个 test 独立沙盒目录，tearDown 清理
        $this->sandboxDir = sys_get_temp_dir()
            . '/moments_studio_cache_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (isset($this->sandboxDir) && is_dir($this->sandboxDir)) {
            $this->cleanDirectory($this->sandboxDir);
        }
        parent::tearDown();
    }

    // ── cacheDir 路径决议 ─────────────────────────────────────────────

    public function testCacheDirReturnsAppRootRelativePath(): void
    {
        $cacheDir = $this->callCacheDir();
        self::assertStringEndsWith('/upload/wxpreview-cache', $cacheDir);
        self::assertStringContainsString(APP_ROOT, $cacheDir);
    }

    // ── cacheRemoteImage reject 路径 ──────────────────────────────────

    public function testCacheRemoteImageReturnsNullForEmptyUrl(): void
    {
        self::assertNull($this->callCacheRemoteImage('', $this->sandboxDir));
    }

    public function testCacheRemoteImageReturnsNullForFtpScheme(): void
    {
        self::assertNull($this->callCacheRemoteImage(
            'ftp://img.weixunchong.com/foo.jpg',
            $this->sandboxDir
        ));
    }

    public function testCacheRemoteImageReturnsNullForRelativeUrl(): void
    {
        self::assertNull($this->callCacheRemoteImage(
            '/upload/foo.jpg',
            $this->sandboxDir
        ));
    }

    public function testCacheRemoteImageReturnsNullForBlockedHost(): void
    {
        // evil.example.com 不在 ALLOWED_IMG_HOSTS 白名单 → 拒绝（即使不联网也立即返 null）
        self::assertNull($this->callCacheRemoteImage(
            'https://evil.example.com/img.jpg',
            $this->sandboxDir
        ));
    }

    public function testCacheRemoteImageReturnsNullForMalformedUrl(): void
    {
        self::assertNull($this->callCacheRemoteImage(
            'http://[malformed',
            $this->sandboxDir
        ));
    }

    public function testResolvePublicHostIpRejectsPrivateOrReservedAddress(): void
    {
        self::assertNull($this->callResolvePublicHostIp('localhost'));
    }

    public function testFetchRemoteImageDisablesRedirectsAndPinsResolvedHost(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/MomentsStudio/MomentsStudioService.php');

        self::assertStringContainsString('CURLOPT_FOLLOWLOCATION => false', $source);
        self::assertStringContainsString('CURLOPT_RESOLVE => [$host .', $source);
        self::assertStringContainsString('FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE', $source);
        self::assertMatchesRegularExpression(
            '/filter_var\(\$ip,\s*FILTER_VALIDATE_IP,\s*FILTER_FLAG_NO_PRIV_RANGE \| FILTER_FLAG_NO_RES_RANGE\) === false\) \{\s*return null;/s',
            $source,
            '任一解析 IP 命中私网/保留段时必须拒绝整个 URL，不能只挑一个公网 IP 继续请求。'
        );
    }

    // ── cacheRemoteImage 缓存命中（不联网） ───────────────────────────

    public function testCacheRemoteImageReturnsCachedPathWhenFileExists(): void
    {
        // 预埋一份伪缓存：md5(url) + .jpg
        $sourceUrl = 'https://img.weixunchong.com/seed.jpg';
        $expectedFile = $this->sandboxDir . '/' . md5($sourceUrl) . '.jpg';

        // 创建沙盒目录和缓存文件
        self::assertTrue(mkdir($this->sandboxDir, 0755, true));
        self::assertNotFalse(file_put_contents($expectedFile, 'fake-jpg-bytes'));

        $result = $this->callCacheRemoteImage($sourceUrl, $this->sandboxDir);

        self::assertSame($expectedFile, $result, '缓存命中应直接返回 cacheFile，不发起网络请求');
        // 文件未被改写（验证短路）
        self::assertSame('fake-jpg-bytes', file_get_contents($expectedFile));
    }

    // ── cacheRemoteImage cacheDir 自动创建 ────────────────────────────

    public function testCacheRemoteImageCreatesCacheDirWhenAbsent(): void
    {
        // sandboxDir 不存在，传入 reject URL 触发 cacheDir 创建后 reject
        self::assertFalse(is_dir($this->sandboxDir));

        // 用 reject 路径验证：URL 解析失败前会先 mkdir
        $this->callCacheRemoteImage(
            'https://evil.example.com/img.jpg',
            $this->sandboxDir
        );

        self::assertTrue(
            is_dir($this->sandboxDir),
            'cacheRemoteImage 应在拒绝前先创建 cacheDir（mkdir 失败时也返 null）'
        );
    }

    // ── 工具 ──────────────────────────────────────────────────────────

    private function callCacheRemoteImage(string $sourceUrl, string $cacheDir): ?string
    {
        $method = wxc_test_accessible(new ReflectionMethod(MomentsStudioService::class, 'cacheRemoteImage'));
        $result = $method->invoke(null, $sourceUrl, $cacheDir);
        return $result === null ? null : (string) $result;
    }

    private function callCacheDir(): string
    {
        $method = wxc_test_accessible(new ReflectionMethod(MomentsStudioService::class, 'cacheDir'));
        return (string) $method->invoke(null);
    }

    private function callResolvePublicHostIp(string $host): ?string
    {
        $method = wxc_test_accessible(new ReflectionMethod(MomentsStudioService::class, 'resolvePublicHostIp'));
        $result = $method->invoke(null, $host);
        return $result === null ? null : (string) $result;
    }

    private function cleanDirectory(string $dir): void
    {
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->cleanDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

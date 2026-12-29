<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/DraftPreview/PreviewService.php';
require_once APP_ROOT . '/core/modules/InputSafety/InputFilter.php';

final class PreviewServiceTest extends TestCase
{
    /** @var string[] */
    private array $pathsToRemove = [];

    protected function setUp(): void
    {
        parent::setUp();
    }

    private function requireGd(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('gd extension is required for preview JPEG fixtures');
        }
    }

    /** @param array<string,mixed> $data */
    private function generatePreview(int $draftId, array $data): ?string
    {
        $this->requireGd();
        return PreviewService::generate($draftId, $data);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->pathsToRemove) as $path) {
            // A symlink to a directory is_dir()=true; rmdir() does not remove
            // the link and leaves a dangling test fixture across runtimes.
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                @rmdir($path);
            }
        }
        $this->pathsToRemove = [];
        parent::tearDown();
    }

    public function testGenerateRejectsNonPositiveDraftIdWithoutTouchingGd(): void
    {
        self::assertNull(PreviewService::generate(0, ['pay_photos' => ['/app/upload/x.jpg']]));
        self::assertNull(PreviewService::generate(-3, []));
    }

    /**
     * @dataProvider firstPhotoExtractionProvider
     * @param array<string,mixed> $data
     */
    public function testExtractFirstPhotoReadsCanonicalThenLegacyPayloads(array $data, ?string $expected): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'extractFirstPhoto'));
        self::assertSame($expected, $method->invoke(null, $data));
    }

    /** @return array<string,array{0:array<string,mixed>,1:?string}> */
    public static function firstPhotoExtractionProvider(): array
    {
        return [
            'empty' => [[], null],
            'empty canonical blocks legacy' => [['pay_photos' => [], 'photos' => 'https://cdn.example/a.jpg'], null],
            'canonical csv' => [['pay_photos' => ' a.jpg ,b.jpg '], 'a.jpg'],
            'canonical blank csv' => [['pay_photos' => '  ,b.jpg'], null],
            'legacy csv' => [['photos' => 'legacy.jpg'], 'legacy.jpg'],
            'canonical list' => [['pay_photos' => [' /x.jpg ', 'y.jpg']], '/x.jpg'],
            'canonical blank list' => [['pay_photos' => ['  ']], null],
            'canonical non-string first' => [['pay_photos' => [1]], null],
            'photos as int' => [['photos' => 7], null],
        ];
    }

    public function testAllocatePreviewFilenameWritesIntoPreviewDir(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'allocatePreviewFilename'));
        $filename = $method->invoke(null, 42);
        self::assertIsString($filename);
        self::assertMatchesRegularExpression('/^42_\d+_[0-9a-f]{8}\.jpg$/', $filename);
        self::assertTrue(is_dir(APP_ROOT . '/upload/previews/'));
    }

    /**
     * @dataProvider previewSourceImageProvider
     */
    public function testPreviewSourceImageRejectsUnusableUrls(?string $url): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'previewSourceImage'));
        self::assertNull($method->invoke(null, $url));
    }

    /** @return array<string,array{0:?string}> */
    public static function previewSourceImageProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'not an image path' => ['/app/upload/notes.txt'],
            'control char' => ["https://cdn.example/a.jpg\n"],
        ];
    }

    public function testLocalAppUploadPhotoIsReadFromApprovedUploadRoot(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/allowed.jpg');

        $previewUrl = $this->generatePreview(9001, [
            'pay_photos' => ['/app' . substr($source, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([20, 20], $this->imageDimensions($previewPath));
    }

    public function testCanonicalPayPhotosTakesPrecedenceOverLegacyPhotos(): void
    {
        $canonical = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/canonical.jpg', 20, 20);
        $legacy = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/legacy.jpg', 30, 30);

        $previewUrl = $this->generatePreview(9006, [
            'pay_photos' => ['/app' . substr($canonical, strlen(APP_ROOT))],
            'photos' => ['/app' . substr($legacy, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([20, 20], $this->imageDimensions($previewPath));
    }

    public function testEmptyCanonicalPayPhotosDoesNotFallBackToConflictingLegacyPhotos(): void
    {
        $legacy = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/legacy-only.jpg');

        $previewUrl = $this->generatePreview(9007, [
            'pay_photos' => [],
            'photos' => ['/app' . substr($legacy, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testTraversalLocalPhotoFallsBackToPlaceholder(): void
    {
        $secret = $this->createJpegFixture(APP_ROOT . '/tmp/phpunit-preview-service/traversal-secret.jpg');

        $previewUrl = $this->generatePreview(9002, [
            'photos' => ['/app/upload/../..' . substr($secret, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testEncodedTraversalLocalPhotoFallsBackToPlaceholder(): void
    {
        $secret = $this->createJpegFixture(APP_ROOT . '/tmp/phpunit-preview-service/encoded-secret.jpg');

        $previewUrl = $this->generatePreview(9004, [
            'photos' => ['/app/upload/%252e%252e/%252e%252e' . substr($secret, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testLocalPublicPhotoIsReadFromApprovedPublicRoot(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/public/phpunit-preview-service/public.jpg');

        $previewUrl = $this->generatePreview(9005, [
            'photos' => ['/app' . substr($source, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([20, 20], $this->imageDimensions($previewPath));
    }

    public function testNonUploadLocalPhotoFallsBackToPlaceholder(): void
    {
        $secret = $this->createJpegFixture(APP_ROOT . '/tmp/phpunit-preview-service/non-upload-secret.jpg');

        $previewUrl = $this->generatePreview(9003, [
            'photos' => [substr($secret, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testRemotePhotoFromDisallowedHostFallsBackToPlaceholder(): void
    {
        $previewUrl = $this->generatePreview(9010, [
            'pay_photos' => ['https://evil.example.com/pet.jpg'],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testRemotePhotoWithInvalidSchemeFallsBackToPlaceholder(): void
    {
        $previewUrl = $this->generatePreview(9011, [
            'pay_photos' => ['file:///etc/passwd'],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testRemotePhotoWithPrivateLoopbackHostFallsBackToPlaceholder(): void
    {
        $previewUrl = $this->generatePreview(9012, [
            'pay_photos' => ['http://127.0.0.1/pet.jpg'],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testConfiguredCosHostIsAcceptedBySharedPhotoUrlPolicy(): void
    {
        $previous = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($previous, [
            'COS_BUCKET' => 'phpunit-preview-bucket',
            'COS_REGION' => 'ap-shanghai',
        ]));

        try {
            self::assertTrue(
                InputFilter::isAllowedPhotoUrl('https://phpunit-preview-bucket.cos.ap-shanghai.myqcloud.com/pet.jpg')
            );

            $source = (string) file_get_contents(APP_ROOT . '/core/modules/DraftPreview/PreviewService.php');
            self::assertStringContainsString('InputFilter::isAllowedPhotoUrl($url)', $source);
        } finally {
            EnvConfig::setForTesting($previous);
        }
    }

    public function testRemoteImageOptionsPinTheActualUrlPort(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'remoteImageOptions'));
        $cases = [
            ['https://img.weixunchong.com/pet.jpg', 443],
            ['http://img.weixunchong.com/pet.jpg', 80],
            ['https://img.weixunchong.com:443/pet.jpg', 443],
            ['http://img.weixunchong.com:80/pet.jpg', 80],
            ['https://img.weixunchong.com:8443/pet.jpg', 8443],
            ['http://img.weixunchong.com:8080/pet.jpg', 8080],
            ['https://img.weixunchong.com:65535/pet.jpg', 65535],
        ];
        foreach ($cases as [$url, $port]) {
            self::assertTrue(InputFilter::isAllowedPhotoUrl($url), $url);
            $options = $method->invoke(null, parse_url($url), '93.184.216.34');
            self::assertSame(['img.weixunchong.com:' . $port . ':93.184.216.34'], $options[CURLOPT_RESOLVE], $url);
            self::assertFalse($options[CURLOPT_FOLLOWLOCATION], $url);
            $handle = curl_init($url);
            try {
                self::assertTrue(curl_setopt_array($handle, $options), $url);
            } finally {
                curl_close($handle);
            }
        }
    }

    public function testGeneratedFilenameContainsDraftIdTimestampAndEightHexSuffix(): void
    {
        $previewUrl = $this->generatePreview(9013, ['pay_photos' => []]);
        self::assertIsString($previewUrl);
        $this->pathsToRemove[] = APP_ROOT . $previewUrl;

        self::assertMatchesRegularExpression(
            '#^/upload/previews/9013_\d+_[0-9a-f]{8}\.jpg$#',
            $previewUrl
        );
    }

    public function testPreviewDirectoryCreatedWithOwnerWritablePermissions(): void
    {
        $dir = APP_ROOT . '/upload/previews';
        $backup = APP_ROOT . '/upload/previews.bak-phpunit';
        $moved = false;
        if (is_dir($dir) && !is_dir($backup)) {
            self::assertTrue(rename($dir, $backup));
            $moved = true;
        }

        try {
            $previewUrl = $this->generatePreview(9014, ['pay_photos' => []]);
            self::assertIsString($previewUrl);
            $previewPath = APP_ROOT . $previewUrl;
            self::assertFileExists($previewPath);

            $perms = fileperms($dir);
            self::assertNotFalse($perms);
            self::assertSame(0755, $perms & 0777);
        } finally {
            if (is_file($previewPath ?? '')) {
                @unlink($previewPath);
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            if ($moved && is_dir($backup)) {
                rename($backup, $dir);
            }
        }
    }

    public function testWhitespacePaddedPhotoUrlIsTrimmedBeforeValidation(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/padded.jpg');

        $previewUrl = $this->generatePreview(9015, [
            'pay_photos' => ['  /app' . substr($source, strlen(APP_ROOT)) . '  '],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([20, 20], $this->imageDimensions($previewPath));
    }

    public function testSingleEncodedLocalPhotoPathIsDecodedThenResolved(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/shallow.jpg');
        $encoded = rawurlencode('/app' . substr($source, strlen(APP_ROOT)));

        $previewUrl = $this->generatePreview(9016, ['pay_photos' => [$encoded]]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([20, 20], $this->imageDimensions($previewPath));
    }

    public function testFourTimesEncodedLocalPhotoPathStaysRejected(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/deep.jpg');
        $encoded = '/app' . substr($source, strlen(APP_ROOT));
        for ($i = 0; $i < 4; $i++) {
            $encoded = rawurlencode($encoded);
        }

        $previewUrl = $this->generatePreview(9017, ['pay_photos' => [$encoded]]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testDoubleSlashUploadPrefixStaysRejected(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/dslash.jpg');

        $previewUrl = $this->generatePreview(9018, [
            'pay_photos' => ['//' . substr($source, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testWatermarkDrawsOverlayBandAndCaption(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/wide.jpg', 200, 100);

        $previewUrl = $this->generatePreview(9019, [
            'pay_photos' => ['/app' . substr($source, strlen(APP_ROOT))],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        $img = imagecreatefromjpeg($previewPath);
        self::assertNotFalse($img);
        try {
            // 200x100 图：barY=20，白条覆盖 y∈[20,80]，alpha=80 的白色叠加红底实测 ~(207,106,106)
            $overlay = [207, 106, 106];
            $this->assertPixelNear($img, 190, 50, $overlay);
            $this->assertPixelNear($img, 0, 50, $overlay);
            $this->assertPixelNear($img, 100, 30, $overlay);
            $this->assertPixelNear($img, 100, 75, $overlay);
            $this->assertPixelNear($img, 100, 80, $overlay, 25);
            $this->assertPixelNear($img, 100, 79, $overlay);
            $this->assertPixelNear($img, 100, 10, [180, 20, 20]);
            $this->assertPixelNear($img, 100, 19, [180, 20, 20]);

            // 文字 '预览 / 未支付' fontSize=5，textX=(200-tw)/2，textY=20+(60-fh)/2
            $fontSize = 5;
            $textWidth = imagefontwidth($fontSize) * strlen('预览 / 未支付');
            $textX = (int) ((200 - $textWidth) / 2);
            $textY = (int) (20 + (60 - imagefontheight($fontSize)) / 2);
            // 字形经 JPEG 色度抽样与底条混合成暗色像素，统计整个预期文字框
            $isDarkened = function (int $r, int $g, int $b): bool {
                return $r < 200 && ($r - $g > 20 || $r < 150);
            };
            $this->assertTextGlyphCount(
                $img, $textX - 1, $textX + $textWidth + 1,
                $textY - 1, $textY + imagefontheight($fontSize),
                $isDarkened, 10
            );
            // 文字起始列附近必须存在字形像素（位置右移/左移的 mutant 会清空该窄条）
            $this->assertTextGlyphCount(
                $img, $textX - 2, $textX + 10,
                $textY - 1, $textY + imagefontheight($fontSize),
                $isDarkened, 2
            );
        } finally {
            imagedestroy($img);
        }
    }

    public function testPlaceholderCanvasHasBackgroundAndCenteredCaption(): void
    {
        $previewUrl = $this->generatePreview(9020, ['pay_photos' => []]);
        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));

        $img = imagecreatefromjpeg($previewPath);
        self::assertNotFalse($img);
        try {
            $this->assertPixelNear($img, 5, 5, [240, 240, 240]);
            $this->assertPixelNear($img, 395, 295, [240, 240, 240]);

            $fontSize = 5;
            $textWidth = imagefontwidth($fontSize) * strlen('暂无图片');
            $textX = (int) ((400 - $textWidth) / 2);
            $textY = (int) ((300 - imagefontheight($fontSize)) / 2);
            $isDarkened = function (int $r, int $g, int $b): bool {
                return $r < 215;
            };
            $this->assertTextGlyphCount(
                $img, $textX - 1, $textX + $textWidth + 1,
                $textY - 1, $textY + imagefontheight($fontSize),
                $isDarkened, 10
            );
            $this->assertTextGlyphCount(
                $img, $textX - 2, $textX + 10,
                $textY - 1, $textY + imagefontheight($fontSize),
                $isDarkened, 2
            );
        } finally {
            imagedestroy($img);
        }
    }

    public function testImageUrlValidatorBoundaryAndFormatRules(): void
    {
        $method = new ReflectionMethod(PreviewService::class, 'isValidImageUrl');
        $method->setAccessible(true);

        // 长度恰为 2048 的 URL 应通过长度检查
        $url2048 = 'http://www.weixunchong.com/' . str_repeat('a', 2048 - strlen('http://www.weixunchong.com/') - 4) . '.jpg';
        self::assertSame(2048, strlen($url2048));
        self::assertTrue($method->invoke(null, $url2048));

        // 非 http 前缀时扩展名必须在结尾锚定（http 前缀由 || strpos 分支放行）
        self::assertFalse($method->invoke(null, '/upload/a.jpg.exe'));
        // http 前缀但无图片扩展名：strpos($url,'http')===0 分支
        self::assertTrue($method->invoke(null, 'http://www.weixunchong.com/page'));
        self::assertFalse($method->invoke(null, ''));
    }

    public function testSymlinkedPhotoOutsideApprovedRootStaysRejected(): void
    {
        $secret = $this->createJpegFixture(APP_ROOT . '/tmp/phpunit-preview-service/symlink-secret.jpg');
        $link = APP_ROOT . '/upload/phpunit-preview-service/link-out.jpg';
        if (!is_dir(dirname($link))) {
            self::assertTrue(mkdir(dirname($link), 0755, true));
            $this->pathsToRemove[] = dirname($link);
        }
        if (!function_exists('symlink') || !@symlink($secret, $link)) {
            self::markTestSkipped('symlink unavailable');
        }
        $this->pathsToRemove[] = $link;

        $previewUrl = $this->generatePreview(9021, [
            'pay_photos' => ['/app/upload/phpunit-preview-service/link-out.jpg'],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath));
    }

    public function testLocalPathResolverRejectsUrlWithoutPath(): void
    {
        $method = new ReflectionMethod(PreviewService::class, 'resolveLocalImagePath');
        $method->setAccessible(true);

        self::assertNull($method->invoke(null, 'http://no-path.example.com'));
    }

    // ── 变异测试补缺（2026-09-22 ledger core_modules_DraftPreview_PreviewService）──

    /**
     * 水印渲染契约：预览图必须与「同管线参考渲染」逐像素一致。
     * 同一 GD 库渲染两侧，采样逐点严格相等 → 条带位置/高度/透明度/文字/质量
     * 任一漂移都会改变解码像素而被捕，且不依赖跨环境的绝对像素值。
     */
    public function testWatermarkedPhotoMatchesReferenceRender(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/wmref.jpg', 200, 100);

        $previewUrl = $this->generatePreview(9021, [
            'pay_photos' => ['/app' . substr($source, strlen(APP_ROOT))],
        ]);
        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        // 参考渲染：与 addWatermark 完全相同的绘制序列
        $ref = imagecreatefromjpeg($source);
        self::assertNotFalse($ref);
        try {
            $width = imagesx($ref);
            $height = imagesy($ref);
            $barHeight = 60;
            $barY = (int) (($height - $barHeight) / 2);
            $overlay = imagecolorallocatealpha($ref, 255, 255, 255, 80);
            $textColor = imagecolorallocate($ref, 100, 100, 100);
            imagefilledrectangle($ref, 0, $barY, $width, $barY + $barHeight, $overlay);
            $fontSize = 5;
            $textWidth = imagefontwidth($fontSize) * strlen('预览 / 未支付');
            $textX = (int) (($width - $textWidth) / 2);
            $textY = (int) ($barY + ($barHeight - imagefontheight($fontSize)) / 2);
            imagestring($ref, $fontSize, $textX, $textY, '预览 / 未支付', $textColor);

            $refPath = $source . '.ref.jpg';
            $this->pathsToRemove[] = $refPath;
            self::assertTrue(imagejpeg($ref, $refPath, 85));
        } finally {
            imagedestroy($ref);
        }

        $this->assertSampledPixelsEqual($previewPath, $refPath, 4);
    }

    /**
     * 占位图渲染契约：与水印同理，参考画布逐像素比对——
     * 画布尺寸/底色/填充/文字位置/质量漂移都会改变解码像素。
     */
    public function testPlaceholderMatchesReferenceRender(): void
    {
        $previewUrl = $this->generatePreview(9022, ['pay_photos' => []]);
        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        $ref = imagecreatetruecolor(400, 300);
        self::assertNotFalse($ref);
        $refPath = APP_ROOT . '/upload/phpunit-preview-service/placeholder.ref.jpg';
        try {
            $bgColor = imagecolorallocate($ref, 240, 240, 240);
            $textColor = imagecolorallocate($ref, 150, 150, 150);
            imagefill($ref, 0, 0, $bgColor);
            $fontSize = 5;
            $textX = (int) ((400 - imagefontwidth($fontSize) * strlen('暂无图片')) / 2);
            $textY = (int) ((300 - imagefontheight($fontSize)) / 2);
            imagestring($ref, $fontSize, $textX, $textY, '暂无图片', $textColor);
            if (!is_dir(dirname($refPath))) {
                mkdir(dirname($refPath), 0755, true);
                $this->pathsToRemove[] = dirname($refPath);
            }
            $this->pathsToRemove[] = $refPath;
            self::assertTrue(imagejpeg($ref, $refPath, 90));
        } finally {
            imagedestroy($ref);
        }

        $this->assertSampledPixelsEqual($previewPath, $refPath, 4);
    }

    /**
     * SSRF scheme 闸：合法 https + 白名单 host 不得触发「无效 scheme」或
     * 「不允许的主机」警告（Coalesce/LogicalNot 漂移会让合法 URL 被误判拦截）。
     */
    public function testAllowedRemotePhotoDoesNotTriggerSchemeOrHostWarnings(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc_preview_log_' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $previewUrl = $this->generatePreview(9023, [
                'pay_photos' => ['https://www.weixunchong.com/app/upload/a.jpg'],
            ]);
            self::assertIsString($previewUrl);
            $this->pathsToRemove[] = APP_ROOT . $previewUrl;

            $log = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringNotContainsString('阻止无效 scheme', $log);
            self::assertStringNotContainsString('阻止不允许的主机', $log);
        } finally {
            Logger::reset();
        }
    }

    /**
     * SSRF host 闸：非白名单 host 的审计日志必须含完整
     * 「[PreviewService] 阻止不允许的主机: <host>」——拼接顺序/缺省值/调用移除都会失真。
     */
    public function testDisallowedRemotePhotoLogsHostRejection(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc_preview_log_' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $previewUrl = $this->generatePreview(9024, [
                'pay_photos' => ['https://evil.example.com/pet.jpg'],
            ]);
            self::assertIsString($previewUrl);
            $this->pathsToRemove[] = APP_ROOT . $previewUrl;

            $log = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringContainsString(
                '[PreviewService] 阻止不允许的主机: evil.example.com',
                $log,
                '审计日志须含前缀+被拒 host（顺序为 prefix.host）'
            );
        } finally {
            Logger::reset();
        }
    }

    /**
     * imagejpeg 成功时不得误写「写入失败」错误日志（LogicalNot 反转会产生虚假错误）。
     */
    public function testSuccessfulWriteDoesNotLogImagejpegFailure(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc_preview_log_' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $previewUrl = $this->generatePreview(9025, ['pay_photos' => []]);
            self::assertIsString($previewUrl);
            $this->pathsToRemove[] = APP_ROOT . $previewUrl;

            $log = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringNotContainsString('imagejpeg 写入失败', $log);
        } finally {
            Logger::reset();
        }
    }

    /**
     * pay_photos 存在时不得访问缺失的 photos 键（Coalesce 漂移会触碰
     * 未定义键 → E_WARNING）。占位路径下静默返回即契约。
     */
    public function testMissingLegacyPhotosKeyDoesNotWarn(): void
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });
        try {
            $previewUrl = $this->generatePreview(9026, ['pet_name' => '小白']);
        } finally {
            restore_error_handler();
        }
        self::assertIsString($previewUrl);
        $this->pathsToRemove[] = APP_ROOT . $previewUrl;
        self::assertSame([], $warnings, '缺失 photos 键的兼容回退须以 ?? 静默求值，不得触发未定义键警告');
    }

    /**
     * isValidImageUrl 边界补测（独立于既有环境断言）：
     * 长度恰为 2048 通过；mb_strlen 须按字符数而非字节数；
     * http 前缀 OR 扩展名后缀是两独立放行条件，锚定与比较边界都是契约。
     */
    public function testImageUrlValidatorBoundaryContract(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'isValidImageUrl'));

        // http 前缀放行（无图片扩展名也可）——===0 边界
        self::assertTrue($method->invoke(null, 'http://www.weixunchong.com/page'));
        // 扩展名必须锚定结尾，非 http 前缀 URL 内嵌 .jpg 不得放行
        self::assertFalse($method->invoke(null, 'x/a.jpg.exe'));
        self::assertFalse($method->invoke(null, 'ftp://www.weixunchong.com/a.jpg.bak'));
        // 长度恰为 2048（>2048 才拒绝）
        $url2048 = 'http://www.weixunchong.com/' . str_repeat('a', 2048 - strlen('http://www.weixunchong.com/') - 4) . '.jpg';
        self::assertSame(2048, strlen($url2048));
        self::assertTrue($method->invoke(null, $url2048));
        // 多字节字符按 mb_strlen 计：700 个「图」字符数远小于 2048 但字节数超
        $mbUrl = 'http://x/' . str_repeat('图', 700);
        self::assertTrue($method->invoke(null, $mbUrl), '长度判断须用 mb_strlen 字符数');
    }

    /**
     * 前缀白名单是真正的 SSRF 防线：/upload/ 下的符号链接不得逃逸到
     * upload/public 根之外（含 APP_ROOT 内部目录）。
     */
    public function testSymlinkedUploadPathCannotEscapeApprovedRoots(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('symlink unavailable');
        }
        $sandbox = APP_ROOT . '/tmp/phpunit-preview-escape';
        if (!is_dir($sandbox)) {
            self::assertTrue(mkdir($sandbox, 0755, true));
            $this->pathsToRemove[] = $sandbox;
        }
        $source = $this->createJpegFixture($sandbox . '/escaped.jpg');
        $linkName = 'phpunit-preview-escape-link-' . bin2hex(random_bytes(4));
        $link = APP_ROOT . '/upload/' . $linkName;
        self::assertTrue(@symlink($sandbox, $link));
        $this->pathsToRemove[] = $link;

        $previewUrl = $this->generatePreview(9027, [
            'pay_photos' => ['/app/upload/' . $linkName . '/escaped.jpg'],
        ]);

        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;

        self::assertSame([400, 300], $this->imageDimensions($previewPath), '符号链接逃逸 upload 根必须回落占位图');
    }

    /**
     * 两图按步长采样逐像素严格相等（同 GD 渲染确定性，容忍 JPEG 文件头差异）。
     */
    private function assertSampledPixelsEqual(string $pathA, string $pathB, int $step): void
    {
        $imgA = imagecreatefromjpeg($pathA);
        $imgB = imagecreatefromjpeg($pathB);
        self::assertNotFalse($imgA);
        self::assertNotFalse($imgB);
        try {
            self::assertSame(imagesx($imgB), imagesx($imgA), '宽度不一致');
            self::assertSame(imagesy($imgB), imagesy($imgA), '高度不一致');
            for ($y = 0; $y < imagesy($imgA); $y += $step) {
                for ($x = 0; $x < imagesx($imgA); $x += $step) {
                    self::assertSame(
                        imagecolorat($imgB, $x, $y),
                        imagecolorat($imgA, $x, $y),
                        "像素($x,$y) 不一致"
                    );
                }
            }
        } finally {
            imagedestroy($imgA);
            imagedestroy($imgB);
        }
    }

    /**
     * 在预期文字区域内统计满足“字形影响”判定的像素数。
     * JPEG 色度抽样会把细笔画混入底色，不能用单一颜色断言。
     */
    private function assertTextGlyphCount($img, int $x0, int $x1, int $y0, int $y1, callable $isGlyph, int $min): void
    {
        $found = 0;
        for ($y = max(0, $y0); $y <= $y1; $y++) {
            for ($x = max(0, $x0); $x <= $x1; $x++) {
                $rgb = imagecolorat($img, $x, $y);
                if ($rgb === false) {
                    continue;
                }
                if ($isGlyph(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF)) {
                    $found++;
                }
            }
        }
        self::assertGreaterThanOrEqual($min, $found, "expected >= $min glyph-affected pixels in box ($x0,$y0)-($x1,$y1), found $found");
    }

    /**
     * @param array{int,int,int} $expected
     */
    private function assertPixelNear($img, int $x, int $y, array $expected, int $tolerance = 10): void
    {
        $rgb = imagecolorat($img, $x, $y);
        self::assertNotFalse($rgb);
        $actual = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        foreach ($expected as $i => $v) {
            self::assertLessThanOrEqual(
                $tolerance,
                abs($actual[$i] - $v),
                "pixel($x,$y) channel $i: expected ~$v, got {$actual[$i]}"
            );
        }
    }

    private function createJpegFixture(string $path, int $width = 20, int $height = 20): string
    {
        $this->requireGd();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            self::assertTrue(mkdir($dir, 0755, true));
            $this->pathsToRemove[] = $dir;
        }

        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        $color = imagecolorallocate($image, 180, 20, 20);
        imagefill($image, 0, 0, $color);
        self::assertTrue(imagejpeg($image, $path, 90));
        imagedestroy($image);

        $this->pathsToRemove[] = $path;
        return $path;
    }

    /**
     * @return array{int, int}
     */
    private function imageDimensions(string $path): array
    {
        $size = getimagesize($path);
        self::assertIsArray($size);

        return [(int) $size[0], (int) $size[1]];
    }

    public function testIsValidImageUrlRejectsEmptyControlCharsAndNonImages(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'isValidImageUrl'));
        self::assertFalse($method->invoke(null, ''));
        self::assertFalse($method->invoke(null, str_repeat('a', 2049) . '.jpg'));
        self::assertFalse($method->invoke(null, "https://example.com/a\n.jpg"));
        self::assertFalse($method->invoke(null, '/upload/notes.txt'));
        self::assertTrue($method->invoke(null, '/upload/pet.jpg'));
        self::assertTrue($method->invoke(null, 'https://cdn.example/pet'));
    }

    public function testResolveLocalImagePathRejectsTraversalAndNonApprovedRoots(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'resolveLocalImagePath'));
        self::assertNull($method->invoke(null, ''));
        self::assertNull($method->invoke(null, '/upload/../core/Database.php'));
        self::assertNull($method->invoke(null, "/upload/\x00pet.jpg"));
        self::assertNull($method->invoke(null, '/tmp/secret.jpg'));
        self::assertNull($method->invoke(null, '/upload/missing-' . bin2hex(random_bytes(3)) . '.jpg'));
        self::assertNull($method->invoke(null, 'upload/phpunit-preview-guard/pixel.png'));
    }

    public function testResolveLocalImagePathRejectsEncodedTraversalAndSymlinkEscape(): void
    {
        $dir = APP_ROOT . '/upload/phpunit-preview-guard';
        if (!is_dir($dir)) {
            self::assertTrue(mkdir($dir, 0755, true));
            $this->pathsToRemove[] = $dir;
        }
        $png = $dir . '/pixel.png';
        if (!is_file($png)) {
            file_put_contents($png, 'png');
            $this->pathsToRemove[] = $png;
        }
        $outside = sys_get_temp_dir() . '/wxc-preview-secret-' . bin2hex(random_bytes(3));
        file_put_contents($outside, 'secret');
        $this->pathsToRemove[] = $outside;
        $link = $dir . '/escape-link.png';
        if (file_exists($link) || !@symlink($outside, $link)) {
            self::markTestSkipped('symlink unavailable');
        }
        $this->pathsToRemove[] = $link;

        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'resolveLocalImagePath'));
        self::assertNull($method->invoke(null, '/upload/phpunit-preview-guard/../phpunit-preview-guard/pixel.png'));
        self::assertSame(
            realpath($png),
            $method->invoke(null, '/app/upload/phpunit-preview-guard%2fpixel.png')
        );
        self::assertNull($method->invoke(null, '/app/upload/phpunit-preview-guard/escape-link.png'));
    }

    public function testLoadImageFromUrlBlocksPrivateAndDisallowedRemoteHosts(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'loadImageFromUrl'));
        $logDir = sys_get_temp_dir() . '/wxc-preview-ssrf-' . bin2hex(random_bytes(3));
        mkdir($logDir, 0755, true);
        Logger::setLogDir($logDir);
        try {
            self::assertNull($method->invoke(null, '/upload/missing.jpg'));
            self::assertNull($method->invoke(null, 'ftp://example.com/pet.jpg'));
            self::assertNull($method->invoke(null, 'https://evil.example.com/pet.jpg'));
            self::assertNull($method->invoke(null, 'https://127.0.0.1/pet.jpg'));
            self::assertNull($method->invoke(null, 'http://www.weixunchong.com/missing-phpunit.jpg'));
            $log = is_file($logDir . '/default.log') ? (string) file_get_contents($logDir . '/default.log') : '';
            self::assertStringContainsString('阻止不允许的主机', $log);
            self::assertStringContainsString('evil.example.com', $log);
        } finally {
            Logger::reset();
            foreach ((glob($logDir . '/*') ?: []) as $file) {
                @unlink($file);
            }
            @rmdir($logDir);
        }
    }

    public function testLocalUploadFileResolvesAndUnknownBytesDoNotLoad(): void
    {
        $dir = APP_ROOT . '/upload/phpunit-preview-guard';
        if (!is_dir($dir)) {
            self::assertTrue(mkdir($dir, 0755, true));
            $this->pathsToRemove[] = $dir;
        }
        $png = $dir . '/pixel.png';
        $txt = $dir . '/notes.txt';
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        file_put_contents($txt, 'not an image');
        $this->pathsToRemove[] = $png;
        $this->pathsToRemove[] = $txt;

        $resolve = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'resolveLocalImagePath'));
        $create = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'createImageFromFile'));
        $load = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'loadImageFromUrl'));

        $resolved = $resolve->invoke(null, '/app/upload/phpunit-preview-guard/pixel.png');
        self::assertSame(realpath($png), $resolved);
        self::assertNull($create->invoke(null, $txt));
        $loaded = $load->invoke(null, '/app/upload/phpunit-preview-guard/pixel.png');
        if (function_exists('imagecreatefrompng')) {
            self::assertNotFalse($loaded);
            if (is_resource($loaded) || (is_object($loaded) && get_class($loaded) === 'GdImage')) {
                imagedestroy($loaded);
            }
        } else {
            self::assertNull($loaded);
        }
    }

    public function testGenerateZeroDraftIdDoesNotWritePreviewFile(): void
    {
        $dir = APP_ROOT . '/upload/previews';
        if (!is_dir($dir)) {
            self::assertTrue(mkdir($dir, 0755, true));
        }
        $before = glob($dir . '/0_*.jpg') ?: [];
        self::assertNull(PreviewService::generate(0, [
            'pay_photos' => ['/app/upload/phpunit-preview-service/allowed.jpg'],
        ]));
        self::assertSame($before, glob($dir . '/0_*.jpg') ?: []);
    }

    public function testPreviewSourceImageRejectsNonImageExtensionEvenWhenFileExists(): void
    {
        $dir = APP_ROOT . '/upload/phpunit-preview-guard';
        if (!is_dir($dir)) {
            self::assertTrue(mkdir($dir, 0755, true));
            $this->pathsToRemove[] = $dir;
        }
        $disguised = $dir . '/notes.txt';
        $this->createJpegFixture($disguised);
        $this->pathsToRemove[] = $disguised;

        $method = wxc_test_accessible(new ReflectionMethod(PreviewService::class, 'previewSourceImage'));
        self::assertNull($method->invoke(null, '/app/upload/phpunit-preview-guard/notes.txt'));
    }

    public function testThreeTimesEncodedLocalPhotoPathResolves(): void
    {
        $source = $this->createJpegFixture(APP_ROOT . '/upload/phpunit-preview-service/triple.jpg');
        $encoded = '/app' . substr($source, strlen(APP_ROOT));
        for ($i = 0; $i < 3; $i++) {
            $encoded = rawurlencode($encoded);
        }

        $previewUrl = $this->generatePreview(9031, ['pay_photos' => [$encoded]]);
        self::assertIsString($previewUrl);
        $previewPath = APP_ROOT . $previewUrl;
        $this->pathsToRemove[] = $previewPath;
        self::assertSame([20, 20], $this->imageDimensions($previewPath));
    }
}

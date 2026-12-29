<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * MomentsStudioService 单元测试
 *
 * 不触网络 / DB / 文件系统的纯函数覆盖：
 *   - composeAdContent（通过 renderContext 间接测）
 *   - defaultImageUrl
 *
 * 远程图片缓存（cacheRemoteImage）属于 IO 副作用，归集成测试。
 */
final class MomentsStudioServiceTest extends TestCase
{
    // ── renderContext · 文案合成 ─────────────────────────────────────

    public function testRenderContextDogProducesExpectedAd(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25 10:00:00',
            'pay_lostlocation' => '东三环国贸',
            'pay_photos' => '',
        ], 'final');

        $this->assertSame('朝阳区寻狗，4月25日走失于东三环国贸', $ctx['adContent']);
        $this->assertFalse($ctx['isPreview']);
    }

    public function testRenderContextCatProducesCatLabel(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '海淀区',
            'pay_species' => 'CAT',
            'pay_losttime' => '2026-03-08 18:00:00',
            'pay_lostlocation' => '中关村',
            'pay_photos' => '',
        ], 'final');

        $this->assertSame('海淀区寻猫，3月8日走失于中关村', $ctx['adContent']);
    }

    public function testRenderContextUnknownSpeciesFallsBackToGenericLabel(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '某区',
            'pay_species' => 'OTHER',
            'pay_losttime' => '2026-01-01',
            'pay_lostlocation' => '某地',
            'pay_photos' => '',
        ], 'final');

        $this->assertStringContainsString('寻宠物', $ctx['adContent']);
    }

    public function testRenderContextEmptyDataFallsBackToDefaultCopy(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '',
            'pay_species' => '',
            'pay_losttime' => '',
            'pay_lostlocation' => '',
            'pay_photos' => '',
        ], 'final');

        $this->assertSame('寻宠线索征集中，欢迎帮忙留意。', $ctx['adContent']);
    }

    public function testRenderContextLongCopyTruncatesAt40Chars(): void
    {
        $longLocation = str_repeat('北京朝阳区国贸中心地铁站东南口', 5);
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '北京市',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25',
            'pay_lostlocation' => $longLocation,
            'pay_photos' => '',
        ], 'final');

        $this->assertLessThanOrEqual(45, mb_strlen($ctx['adContent'], 'UTF-8')); // 40 + "..."
        $this->assertStringEndsWith('...', $ctx['adContent']);
    }

    public function testRenderContextInvalidDateFallsBackToToday(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => 'not-a-date',
            'pay_lostlocation' => '某地',
            'pay_photos' => '',
        ], 'final');

        // 不抛异常 + 含"走失于"
        $this->assertStringContainsString('走失于', $ctx['adContent']);
    }

    // ── renderContext · 图片 fallback ────────────────────────────────

    public function testRenderContextNoPhotosFallsBackToDefaultImage(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25',
            'pay_lostlocation' => '某地',
            'pay_photos' => '',
        ], 'final');

        $this->assertSame(MomentsStudioService::defaultImageUrl(), $ctx['imageUrl']);
    }

    // ── renderContext · quality 参数 ─────────────────────────────────

    public function testRenderContextPreviewQualityFlagsIsPreview(): void
    {
        $ctx = MomentsStudioService::renderContext([
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25',
            'pay_lostlocation' => '某地',
            'pay_photos' => '',
        ], 'preview');

        $this->assertTrue($ctx['isPreview']);
    }

    // ── defaultImageUrl ─────────────────────────────────────────────

    public function testDefaultImageUrlPath(): void
    {
        $this->assertSame(
            '/app/controllers/wxpreview/img/brand-avatar.png',
            MomentsStudioService::defaultImageUrl()
        );
    }

    // ── composeAdContent 边界 ────────────────────────────────────────

    private function ctx(array $orderData): array
    {
        return MomentsStudioService::renderContext($orderData + [
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-04-25 10:00:00',
            'pay_lostlocation' => '国贸',
            'pay_photos' => '',
        ], 'final');
    }

    public function testDistrictIsTrimmedBeforeCompose(): void
    {
        $ctx = $this->ctx(['pay_district' => '  朝阳区  ']);
        $this->assertSame('朝阳区寻狗，4月25日走失于国贸', $ctx['adContent']);
    }

    public function testLocationIsTrimmedBeforeCompose(): void
    {
        $ctx = $this->ctx(['pay_lostlocation' => '  国贸  ']);
        $this->assertSame('朝阳区寻狗，4月25日走失于国贸', $ctx['adContent']);
    }

    public function testDistrictOnlyStillProducesComposedCopy(): void
    {
        $ctx = $this->ctx(['pay_district' => '', 'pay_lostlocation' => '国贸']);
        $this->assertSame('寻狗，4月25日走失于国贸', $ctx['adContent']);
    }

    public function testTrailingCommaIsTrimmedFromComposedCopy(): void
    {
        $ctx = $this->ctx(['pay_lostlocation' => '，']);
        $this->assertSame('朝阳区寻狗，4月25日走失于', $ctx['adContent']);
    }

    public function testContentAtExactly40CharsIsNotTruncated(): void
    {
        // 14 chars 固定部分 + 26 = 恰好 40
        $ctx = $this->ctx(['pay_lostlocation' => str_repeat('走', 26)]);
        $expected = '朝阳区寻狗，4月25日走失于' . str_repeat('走', 26);
        $this->assertSame(40, mb_strlen($expected, 'UTF-8'));
        $this->assertSame($expected, $ctx['adContent']);
    }

    public function testContentOver40CharsTruncatesFromStartWithEllipsis(): void
    {
        $ctx = $this->ctx(['pay_lostlocation' => str_repeat('走', 30)]);
        $expected = mb_substr('朝阳区寻狗，4月25日走失于' . str_repeat('走', 30), 0, 40, 'UTF-8') . '...';
        $this->assertSame($expected, $ctx['adContent']);
        $this->assertStringStartsWith('朝阳区寻狗', $ctx['adContent']);
    }

    // ── resolveImageUrl / decodePhotos / cacheRemoteImage ───────────

    private function seedCache(string $sourceUrl): string
    {
        $dir = APP_ROOT . '/upload/wxpreview-cache';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $file = $dir . '/' . md5($sourceUrl) . '.jpg';
        file_put_contents($file, 'fake-jpg');
        return '/app/upload/wxpreview-cache/' . rawurlencode(basename($file));
    }

    private function cleanupCache(array $urls): void
    {
        $dir = APP_ROOT . '/upload/wxpreview-cache';
        foreach ($urls as $u) {
            @unlink($dir . '/' . md5($u) . '.jpg');
        }
    }

    public function testJsonPhotoArrayUsesFirstPhoto(): void
    {
        $url = 'https://img.weixunchong.com/one.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '["' . $url . '"]']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testCommaSeparatedPhotoStringIsParsed(): void
    {
        $url = 'https://img.weixunchong.com/a.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => $url . ',https://img.weixunchong.com/b.jpg']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testBlankItemsInJsonPhotosAreSkipped(): void
    {
        $url = 'https://img.weixunchong.com/a.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '[" ", "' . $url . '"]']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testEmptyStringItemInJsonPhotosIsSkipped(): void
    {
        $url = 'https://img.weixunchong.com/a.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '["", "' . $url . '"]']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testNonStringItemInJsonPhotosIsSkipped(): void
    {
        $url = 'https://img.weixunchong.com/a.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '[0, "' . $url . '"]']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testAssocJsonPhotosUsesValues(): void
    {
        $url = 'https://img.weixunchong.com/a.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '{"k":"' . $url . '"}']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testHttpSchemeIsAcceptedForAllowedHost(): void
    {
        $url = 'http://img.weixunchong.com/a.jpg';
        $expected = $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '["' . $url . '"]']);
            $this->assertSame($expected, $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testDisallowedHostNeverReachesCacheLookup(): void
    {
        // 预置"恶意"缓存文件：若白名单校验被绕过会错误命中缓存
        $url = 'https://evil.example.com/a.jpg';
        $this->seedCache($url . '!PYQ_preview.jpg');
        try {
            $ctx = $this->ctx(['pay_photos' => '["' . $url . '"]']);
            $this->assertSame(MomentsStudioService::defaultImageUrl(), $ctx['imageUrl']);
        } finally {
            $this->cleanupCache([$url . '!PYQ_preview.jpg', $url]);
        }
    }

    public function testPaidUsingOrderForOwnerDoesNotQueryWithoutIdentity(): void
    {
        $db = new RecordingFakeDatabase(['order_number' => 'should-not-see']);
        $this->assertNull(MomentsStudioService::paidUsingOrderForOwner($db, '20260605000000abcdef01', ''));
        $this->assertNull(MomentsStudioService::paidUsingOrderForOwner($db, '', 'o-owner'));
        $this->assertSame([], $db->queries);
    }

    public function testPaidUsingOrderForOwnerBindsOrderAndOpenid(): void
    {
        $row = [
            'openid' => 'o-owner',
            'pay_district' => '朝阳区',
            'order_number' => '20260605000000abcdef01',
        ];
        $db = new RecordingFakeDatabase($row);
        $found = MomentsStudioService::paidUsingOrderForOwner($db, '20260605000000abcdef01', 'o-owner');
        $this->assertSame($row, $found);
        $this->assertSame(['20260605000000abcdef01', 'o-owner'], $db->queries[0]['params']);
        $this->assertStringContainsString('AND openid = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString("trade_state = 'SUCCESS'", $db->queries[0]['sql']);
        $this->assertStringContainsString("order_state = 'USING'", $db->queries[0]['sql']);
    }
}

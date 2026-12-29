<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * PublicPoster::prepareData 行为契约（经 load() 公共入口 + 注入 rowLoader）。
 *
 * 覆盖：species 映射 / district 尾段提取 / petName 默认 / description 三级回退 /
 *       shareDesc 100 字截断 / photos JSON·CSV 解析 / lostDays 计算 / 字段 trim。
 */
final class PublicPosterPrepareDataTest extends TestCase
{
    private function poster(array $row): PublicPoster
    {
        return new PublicPoster(static function (string $orderNumber) use ($row): ?array {
            return $row;
        });
    }

    private function baseRow(array $overrides = []): array
    {
        return $overrides + [
            'order_number'     => '20260604000000abcdef05',
            'pay_species'      => 'CAT',
            'pay_petname'      => '  咪咪  ',
            'pay_pettype'      => ' 英短 ',
            'pay_petsex'       => ' 母 ',
            'pay_petsize'      => ' 小型 ',
            'pay_furcolor'     => ' 橘白 ',
            'pay_losttime'     => ' 2026-08-01 ',
            'pay_lostarea'     => ' 北京市 朝阳区 ',
            'pay_lostlocation' => ' 国贸 ',
            'pay_number'       => '138-0013-8000',
            'pay_content'      => '',
            'pay_photos'       => ' ["https://img.weixunchong.com/a.jpg", "", "https://img.weixunchong.com/b.jpg"] ',
            'ai_polished_text' => ' 寻猫启事 ',
        ];
    }

    public function testGoldenPreparedShape(): void
    {
        $data = $this->poster($this->baseRow())->load('20260604000000abcdef05');
        self::assertIsArray($data);
        self::assertCount(2, $data['photos']);
        self::assertSame($data['photos'][0], $data['primaryPhoto']);
        self::assertStringStartsWith('/app/poster/page/20260604000000abcdef05?photo=0&v=', $data['primaryPhoto']);
        unset($data['photos'], $data['primaryPhoto']);

        $expectedDays = max(0, (int) floor((time() - strtotime('2026-08-01')) / 86400));
        self::assertSame([
            'orderNumber'  => '20260604000000abcdef05',
            'species'      => '猫咪',
            'speciesEn'    => 'CAT',
            'petName'      => '咪咪',
            'petType'      => '英短',
            'petSex'       => '母',
            'petSize'      => '小型',
            'furColor'     => '橘白',
            'lostTime'     => '2026-08-01',
            'lostArea'     => '北京市 朝阳区',
            'lostLocation' => '国贸',
            'contactPhone' => '138-0013-8000',
            'description'  => '寻猫启事',
            'district'     => '朝阳区',
            'lostDays'     => $expectedDays,
            'shareTitle'   => '急寻朝阳区走失猫咪 · 咪咪',
            'shareDesc'    => '寻猫启事',
        ], $data);
    }

    public function testDescriptionFallsBackToPayContentThenTemplate(): void
    {
        // ai_polished_text 空 → pay_content
        $data = $this->poster($this->baseRow([
            'ai_polished_text' => '',
            'pay_content'      => ' 主人手写描述 ',
        ]))->load('20260604000000abcdef05');
        self::assertSame('主人手写描述', $data['description']);
        self::assertSame('主人手写描述', $data['shareDesc']);

        // 两者皆空 → 模板句
        $data = $this->poster($this->baseRow([
            'ai_polished_text' => '  ',
            'pay_content'      => '',
        ]))->load('20260604000000abcdef05');
        // 模板句：时间/地点行字段未 trim；走失区域按展示折叠直辖市重复市名
        self::assertSame('咪咪于 2026-08-01 在北京市 朝阳区 国贸 走失，恳请帮忙留意。', $data['description']);
    }

    public function testShareDescTruncatesAtHundredChars(): void
    {
        $long = str_repeat('寻', 120) . "\n" . str_repeat('宠', 10);
        $data = $this->poster($this->baseRow(['ai_polished_text' => $long]))->load('20260604000000abcdef05');
        self::assertSame(100, mb_strlen($data['shareDesc'], 'UTF-8'));
        self::assertSame(mb_substr(preg_replace('/\s+/u', ' ', $long), 0, 100), $data['shareDesc']);
    }

    public function testLostDaysBoundaryAndFutureClamp(): void
    {
        // 今天 → 0 天
        $data = $this->poster($this->baseRow(['pay_losttime' => date('Y-m-d H:i:s')]))->load('20260604000000abcdef05');
        self::assertSame(0, $data['lostDays']);

        // 未来时间 → floor 为负 → 钳到 0
        $data = $this->poster($this->baseRow(['pay_losttime' => date('Y-m-d H:i:s', time() + 7200)]))->load('20260604000000abcdef05');
        self::assertSame(0, $data['lostDays']);

        // 无效时间 → 0
        $data = $this->poster($this->baseRow(['pay_losttime' => 'not-a-date']))->load('20260604000000abcdef05');
        self::assertSame(0, $data['lostDays']);
    }

    private function assertPhotoSources(string $raw, array $expected): void
    {
        $observed = [];
        $row = $this->baseRow(['pay_photos' => $raw]);
        $poster = new PublicPoster(static function () use ($row): array { return $row; },
            static function (string $url) use (&$observed): array {
                $observed[] = $url;
                return ['content' => 'synthetic-raster-bytes', 'content_type' => 'image/png'];
            });
        $data = $poster->load('20260604000000abcdef05');
        self::assertCount(count($expected), $data['photos']);
        self::assertSame($data['photos'][0] ?? '', $data['primaryPhoto']);
        foreach ($data['photos'] as $index => $url) {
            self::assertStringStartsWith('/app/poster/page/20260604000000abcdef05?photo=', $url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame((string) $index, $query['photo']);
            self::assertSame('photo', $poster->loadPhoto('20260604000000abcdef05', $index, $query['v'])['kind']);
        }
        self::assertSame($expected, $observed, 'Only the server-side reader sees normalized source URLs');
    }

    public function testPhotoParsingVariants(): void
    {
        $this->assertPhotoSources('{"k":"https://img.weixunchong.com/first.jpg"}', ['https://img.weixunchong.com/first.jpg']);
        $this->assertPhotoSources('[0, "https://img.weixunchong.com/a.jpg", ""]', ['https://img.weixunchong.com/a.jpg']);
        $this->assertPhotoSources(' https://img.weixunchong.com/a.jpg , ; https://img.weixunchong.com/b.jpg ', ['https://img.weixunchong.com/a.jpg', 'https://img.weixunchong.com/b.jpg']);
        $this->assertPhotoSources(',https://img.weixunchong.com/a.jpg,,https://img.weixunchong.com/b.jpg', ['https://img.weixunchong.com/a.jpg', 'https://img.weixunchong.com/b.jpg']);
        $this->assertPhotoSources('[null, [], {"url":"private"}, "   ", "https://img.weixunchong.com/a.jpg"]', ['https://img.weixunchong.com/a.jpg']);
    }

    public function testSiteOwnedAbsoluteAssetUrlsBecomeHostRelative(): void
    {
        $this->assertPhotoSources('["https://www.weixunchong.com/app/assets/img/logo.png","https://img.weixunchong.com/a.jpg"]',
            ['/app/assets/img/logo.png', 'https://img.weixunchong.com/a.jpg']);
    }

    public function testRefundPrefixedOrderNumbersAreNotPublic(): void
    {
        // 大写与小写 RF/RP 前缀单号都不允许公开海报
        foreach (['RF20260604000000abcdef05', 'rf20260604000000abcdef05', 'RP20260604000000abcdef05', 'rp20260604000000abcdef05'] as $orderNumber) {
            $data = $this->poster($this->baseRow())->load($orderNumber);
            self::assertNull($data, $orderNumber);
        }
        // 同主体普通单号可加载
        self::assertIsArray($this->poster($this->baseRow())->load('20260604000000abcdef05'));
    }

    public function testPetNameDefaultsAndDistrictFallbacks(): void
    {
        // petname 空 → 爱宠；area 空白 → 本地
        $data = $this->poster($this->baseRow([
            'pay_petname'  => '   ',
            'pay_lostarea' => '   ',
        ]))->load('20260604000000abcdef05');
        self::assertSame('爱宠', $data['petName']);
        self::assertSame('本地', $data['district']);
        self::assertSame('急寻本地走失猫咪 · 爱宠', $data['shareTitle']);

        // 单段 area 无空格
        $data = $this->poster($this->baseRow(['pay_lostarea' => '朝阳区']))->load('20260604000000abcdef05');
        self::assertSame('朝阳区', $data['district']);

        $data = $this->poster($this->baseRow(['pay_lostarea' => '北京市 北京市 朝阳区']))->load('20260604000000abcdef05');
        self::assertSame('北京市 朝阳区', $data['lostArea']);
        self::assertSame('朝阳区', $data['district']);
    }
}

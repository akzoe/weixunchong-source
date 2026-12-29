<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/OrderRecords/OrderTimeline.php';

/**
 * OrderBenefitService 单元测试
 *
 * 只测 calculateStates()（纯函数，已接受 $now 参数，无需 DB）。
 *
 * upsertOrderStatus / persistStatesToDb 涉及 DB，归集成测试覆盖。
 */
final class OrderBenefitServiceTest extends TestCase
{
    private const PAY_TS = 1700000000; // 固定基准时间戳

    // ── 基础边界 ──────────────────────────────────────────────────

    public function testEmptyPayTimeReturnsEmpty(): void
    {
        $this->assertSame([], OrderBenefitService::calculateStates(0, 3));
        $this->assertSame([], OrderBenefitService::calculateStates(-1, 3));
    }

    public function testInitialStateRightAfterPay(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 10);
        $this->assertSame('1of3', $states['v_page_state']);
        $this->assertSame('1of3', $states['v_top_state']);
        $this->assertSame('1of2', $states['v_first_state']);
        $this->assertSame('1of5', $states['v_PYQ_state']);
    }

    // ── 15 分钟节点（900s）─────────────────────────────────────────

    public function testAt15MinStateAdvances(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 901);
        $this->assertSame('2of3', $states['v_page_state']);
        $this->assertSame('2of3', $states['v_a4_poster_state']);
        $this->assertSame('2of3', $states['v_phone_poster_state']);
        $this->assertSame('2of3', $states['v_baidu_submit_state']);
        $this->assertSame('2of3', $states['v_douyin_submit_state']);
        $this->assertSame('2of4', $states['v_ai_edit_state']);
        $this->assertSame('2of5', $states['v_PYQ_state']);
        $this->assertSame('2of3', $states['v_pdf_state']);
    }

    public function testExactly15MinNotYetAdvanced(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 900);
        $this->assertSame('1of3', $states['v_page_state']); // 需 > 900
    }

    // ── 30 分钟节点（1800s）────────────────────────────────────────

    public function testAt30MinStateAdvances(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 1801);
        $this->assertSame('3of3', $states['v_page_state']);
        $this->assertSame('2of3', $states['v_top_state']);
        $this->assertSame('3of3', $states['v_phone_poster_state']);
        $this->assertSame('3of5', $states['v_PYQ_state']);
    }

    // ── 1 小时节点（3600s）─────────────────────────────────────────

    public function testAt1HourStateAdvances(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 3601);
        $this->assertSame('2of2', $states['v_first_state']);
        $this->assertSame('3of3', $states['v_a4_poster_state']);
        $this->assertSame('3of3', $states['v_baidu_submit_state']);
        $this->assertSame('3of3', $states['v_douyin_submit_state']);
    }

    public function testPaidE2eFixturesSitPastTheStrictOneHourBoundary(): void
    {
        $phpSeeder = (string) file_get_contents(APP_ROOT . '/tests/tools/seed-interaction-fixtures.php');
        $jsSeeder = (string) file_get_contents(APP_ROOT . '/tests/e2e/fixture-helper.js');

        self::assertStringContainsString('$paidTs = time() - 5400;', $phpSeeder);
        self::assertStringContainsString('$payTs = time() - 5400;', $jsSeeder);
    }

    // ── 12 小时节点 SEO 阶段（43200s）──────────────────────────────

    public function testAt12HourSeoStateAdvances(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 43201);
        $this->assertSame('2of3', $states['v_baidu_seo_state']);
        $this->assertSame('2of3', $states['v_douyin_seo_state']);
        $this->assertSame('4of4', $states['v_ai_edit_state']);
    }

    // ── SEO 完成阈值差异：3 天套餐 vs 7 天套餐 ─────────────────────

    public function testSeoCompleteStandardAt26Hours(): void
    {
        // 3 天套餐：SEO 阈值 93600s (26h)
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 93601);
        $this->assertSame('3of3', $states['v_baidu_seo_state']);
        $this->assertSame('3of3', $states['v_douyin_seo_state']);
        $this->assertSame('5of5', $states['v_PYQ_state']);
    }

    public function testSeoIncompletePremiumAt26Hours(): void
    {
        // 7 天套餐：SEO 阈值 180000s (50h)，26h 时仍未完成
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 7, self::PAY_TS + 93601);
        $this->assertSame('2of3', $states['v_baidu_seo_state'], 'premium 套餐 26h 时 SEO 尚未完成');
        $this->assertSame('2of3', $states['v_douyin_seo_state']);
    }

    public function testSeoCompletePremiumAt50Hours(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 7, self::PAY_TS + 180001);
        $this->assertSame('3of3', $states['v_baidu_seo_state']);
        $this->assertSame('3of3', $states['v_douyin_seo_state']);
        $this->assertSame('5of5', $states['v_PYQ_state']);
    }

    // ── VIP 到期节点 ──────────────────────────────────────────────

    public function testStandardExpiresAt3Days(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 3 * 86400 + 1);
        $this->assertSame('3of3', $states['v_top_state']);
        $this->assertSame('2of2', $states['v_sms_state']);
        $this->assertSame('3of3', $states['v_pdf_state']);
    }

    public function testPremiumStillActiveAt3Days(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 7, self::PAY_TS + 3 * 86400 + 1);
        $this->assertNotSame('3of3', $states['v_top_state'], 'premium 套餐 3 天时仍在活跃期');
    }

    public function testPremiumExpiresAt7Days(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 7, self::PAY_TS + 7 * 86400 + 1);
        $this->assertSame('3of3', $states['v_top_state']);
        $this->assertSame('2of2', $states['v_sms_state']);
    }

    // ── vipDays 边界保护 ──────────────────────────────────────────

    public function testVipDaysClampedToMin1(): void
    {
        // vipDays=0 被 clamp 为 1，1 天 = 86400s
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 0, self::PAY_TS + 86401);
        $this->assertSame('3of3', $states['v_top_state']);
    }

    public function testVipDaysClampedToMax365(): void
    {
        // vipDays=1000 被 clamp 为 365
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 1000, self::PAY_TS + 366 * 86400);
        $this->assertSame('3of3', $states['v_top_state']);
    }

    // ── 无 $now 参数时默认用 time() ───────────────────────────────

    public function testDefaultNowUsesCurrentTime(): void
    {
        $states = OrderBenefitService::calculateStates(time() - 10, 3);
        // 付款 10 秒后应为初始状态
        $this->assertSame('1of3', $states['v_page_state']);
    }

    public function testPosterBenefitCopyMatchesHtmlSaveCapabilities(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 3601);
        $benefits = OrderBenefitService::buildBenefitsList(
            $states,
            3,
            '2023-11-17 00:00:00',
            '20260604000000abcdef01',
            'cat'
        );
        $byId = [];
        foreach ($benefits as $benefit) {
            $byId[$benefit['id']] = $benefit;
        }

        self::assertStringContainsString('浏览器打印功能', $byId['v_a4_poster']['desc']);
        self::assertStringContainsString('另存为 PDF', $byId['v_a4_poster']['desc']);
        self::assertStringContainsString('手机长截屏保存本页', $byId['v_phone_poster']['desc']);
        self::assertStringNotContainsString('即可下载', $byId['v_a4_poster']['desc']);
        self::assertStringNotContainsString('即可下载', $byId['v_phone_poster']['desc']);
    }

    public function testBenefitViewModelsPreserveOrderCopyAndStatusSemantics(): void
    {
        $states = [
            'v_page_state' => '3of3',
            'v_first_state' => '2of2',
            'v_top_state' => '3of3',
            'v_sms_state' => '2of2',
            'v_a4_poster_state' => '3of3',
            'v_phone_poster_state' => '2of3',
            'v_baidu_submit_state' => '3of3',
            'v_baidu_seo_state' => '2of3',
            'v_douyin_submit_state' => '1of3',
            'v_douyin_seo_state' => '3of3',
            'v_PYQ_state' => '4of5',
            'v_pdf_state' => '2of3',
        ];

        $benefits = OrderBenefitService::buildBenefitsList(
            $states,
            7,
            '2026-08-01 12:00:00',
            '20260723000000abcdef01',
            'DOG'
        );
        $byId = array_column($benefits, null, 'id');

        self::assertSame([
            'v_page',
            'v_first',
            'v_top',
            'v_sms',
            'v_a4_poster',
            'v_phone_poster',
            'v_baidu_submit',
            'v_baidu_seo',
            'v_douyin_submit',
            'v_douyin_seo',
            'v_PYQ',
            'v_pdf',
        ], array_column($benefits, 'id'));
        self::assertSame('已完成', $byId['v_page']['title']);
        self::assertStringContainsString('/page/20260723000000abcdef01.html', $byId['v_page']['desc']);
        self::assertSame('status-done', $byId['v_first']['statusClass']);
        self::assertSame('status-expired', $byId['v_top']['statusClass']);
        self::assertSame('status-expired', $byId['v_sms']['statusClass']);
        self::assertStringContainsString('订单页状态为准', $byId['v_sms']['desc']);
        self::assertStringNotContainsString('即时发送', $byId['v_sms']['desc']);
        self::assertSame('制作中', $byId['v_phone_poster']['title']);
        self::assertSame('status-active', $byId['v_baidu_seo']['statusClass']);
        self::assertSame('status-processing', $byId['v_douyin_submit']['statusClass']);
        self::assertSame('status-done', $byId['v_douyin_seo']['statusClass']);
        self::assertSame('status-active', $byId['v_PYQ']['statusClass']);
        self::assertStringContainsString('(48小时或2000人次，以先到为准)', $byId['v_PYQ']['desc']);
        self::assertStringContainsString('https://www.weixunchong.com/app/public/ebook/FindMyDog.pdf?utm=20260723000000abcdef01', $byId['v_pdf']['desc']);
        self::assertSame('立即下载', $byId['v_pdf']['title']);
        self::assertStringContainsString('有效期至：2026-08-01 12:00:00', $byId['v_pdf']['desc']);
        self::assertStringContainsString('/wxpreview/20260723000000abcdef01', $byId['v_PYQ']['desc']);
        self::assertSame('vip_days_7', $byId['v_baidu_seo']['extraClass']);
        self::assertSame('vip_days_7', $byId['v_douyin_seo']['extraClass']);
    }

    // ── 严格大于边界：恰好 1800/3600 秒不得越级 ──────────────────

    public function testExactly30MinNotYetAdvanced(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 1800);
        $this->assertSame('2of3', $states['v_page_state']); // 需 > 1800 才到 3of3
        $this->assertSame('1of3', $states['v_top_state']);
    }

    public function testExactly1HourNotYetAdvanced(): void
    {
        $states = OrderBenefitService::calculateStates(self::PAY_TS, 3, self::PAY_TS + 3600);
        $this->assertSame('1of2', $states['v_first_state']); // 需 > 3600 才到 2of2
        $this->assertSame('2of3', $states['v_a4_poster_state']);
    }

    // ── persistStatesToDb：非法列跳过而非中断；值统一写为字符串 ──

    public function testPersistStatesSkipsIllegalColumnButStillWritesLegalOnes(): void
    {
        $db = new RecordingFakeDatabase(null);
        OrderBenefitService::persistStatesToDb($db, 'ORDER-X-1', [
            'bogus_column' => '9of9',
            'v_page_state' => '2of3',
        ]);

        self::assertCount(1, $db->updates);
        self::assertSame(['v_page_state' => '2of3'], $db->updates[0]['data']);
    }

    public function testPersistStatesCastsValuesToString(): void
    {
        $db = new RecordingFakeDatabase(null);
        OrderBenefitService::persistStatesToDb($db, 'ORDER-X-1', ['v_page_state' => 2]);

        self::assertSame('2', $db->updates[0]['data']['v_page_state']);
    }

    public function testPersistStatesSkipsRegressionWithoutHaltingLaterColumns(): void
    {
        // 当前行 v_page_state 已到 3of3；提交 1of3 属倒退，应跳过但不得中断后续合法列。
        $db = new RecordingFakeDatabase(['v_page_state' => '3of3']);
        OrderBenefitService::persistStatesToDb($db, 'ORDER-X-1', [
            'v_page_state' => '1of3',
            'v_top_state' => '2of3',
        ]);

        self::assertCount(1, $db->updates);
        self::assertSame(['v_top_state' => '2of3'], $db->updates[0]['data']);
    }

    // ── 时间戳解析的显式边界 ──────────────────────────────────────

    public function testResolveCreatedTimestampFallsBackToZeroForNonDigitOrderNumber(): void
    {
        self::assertSame(0, OrderTimeline::resolveEffectivePayTimestamp([
            'submit_time' => '', 'order_number' => 'XC-AB12', 'trade_state' => 'SUCCESS',
        ]));
    }

    public function testResolveCreatedTimestampParsesOrderNumberDatePrefix(): void
    {
        // submit_time 缺失时按订单号 YmdHis 前缀解析；纯数字强转会溢出成未来时刻。
        self::assertSame(
            strtotime('2026-09-29 17:37:53'),
            OrderTimeline::resolveEffectivePayTimestamp([
                'submit_time' => '', 'order_number' => '20260929173753aa29fbf07215ed54',
                'trade_state' => 'SUCCESS',
            ])
        );
    }

    public function testResumeNotPayableForFutureSubmitTime(): void
    {
        // 损坏数据/时钟漂移产生的未来 submit_time 不得让订单无限期可支付。
        $now = 2000000000;
        self::assertFalse(OrderTimeline::isResumePayable(self::pendingRow($now + 600), $now));
    }

    public function testRecordedPaymentTimeWinsOverCreationTime(): void
    {
        self::assertSame(5, OrderTimeline::resolveEffectivePayTimestamp(
            ['pay_time_stamp' => 5, 'trade_state' => 'SUCCESS', 'submit_time' => '2020-01-01 00:00:00']
        ));
    }

    // ── isResumePayable：「还能不能付」全站唯一判定源（#409）──────
    // 列表 normalize / 详情 / 续付 resolve 必须共用本函数，
    // 窗口一律取自 payment.order_resume_window（默认 1800s）。

    private static function pendingRow(int $createdTs, array $over = []): array
    {
        return array_merge([
            'order_number' => '20260421120000abcdef03',
            'order_state' => 'PENDINGPAY',
            'submit_time' => date('Y-m-d H:i:s', $createdTs),
            'pay_time_stamp' => 0,
            'trade_state' => 'PENDING',
        ], $over);
    }

    public function testResumePayableInsideWindow(): void
    {
        $now = 2000000000;
        self::assertTrue(OrderTimeline::isResumePayable(self::pendingRow($now - 100), $now));
        self::assertTrue(OrderTimeline::isResumePayable(self::pendingRow($now - 1799), $now));
    }

    public function testResumeNotPayableAtOrBeyondWindow(): void
    {
        $now = 2000000000;
        self::assertFalse(OrderTimeline::isResumePayable(self::pendingRow($now - 1800), $now));
        self::assertFalse(OrderTimeline::isResumePayable(self::pendingRow($now - 7200), $now));
    }

    public function testResumeNotPayableWhenStoredCanceled(): void
    {
        $now = 2000000000;
        // 存储态已关闭的订单绝不可因 submit_time 新鲜而复活为可支付。
        self::assertFalse(OrderTimeline::isResumePayable(
            self::pendingRow($now - 60, ['order_state' => 'CANCELED']), $now
        ));
        self::assertFalse(OrderTimeline::isResumePayable(
            self::pendingRow($now - 60, ['order_state' => 'canceled']), $now
        ));
    }

    public function testResumeNotPayableWhenPaid(): void
    {
        $now = 2000000000;
        self::assertFalse(OrderTimeline::isResumePayable(
            self::pendingRow($now - 60, ['pay_time_stamp' => $now - 30, 'trade_state' => 'SUCCESS']), $now
        ));
        // trade_state SUCCESS 但 pay_time_stamp 缺失：仍以「已付」计
        self::assertFalse(OrderTimeline::isResumePayable(
            self::pendingRow($now - 60, ['trade_state' => 'SUCCESS']), $now
        ));
    }

    public function testResumeNotPayableWithoutCreatedTimestamp(): void
    {
        $now = 2000000000;
        self::assertFalse(OrderTimeline::isResumePayable(
            self::pendingRow(0, ['submit_time' => '', 'order_number' => 'XC-INVALID']), $now
        ));
    }
}

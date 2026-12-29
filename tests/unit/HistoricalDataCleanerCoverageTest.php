<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';
require_once APP_ROOT . '/core/modules/HistoricalMaintenance/HistoricalDataCleaner.php';

/**
 * HistoricalDataCleanerCoverageTest — 历史数据清理器刻画。
 *
 * 契约：
 *   - 清理历史 wx_pending_vouchers：processed 满保留期且有匹配的凭证，保留 failed、未证实完成和现行交付；
 *     wx_refund_requests(rejected 且无 refund_no, created_at < cutoff)；
 *   - 返回 ['pending_vouchers'=>N,'refund_requests'=>N,'cutoff'=>datetime]；
 *   - cutoff = now - cutoffDays 天（默认 90，可被参数覆盖）。
 *
 * completed/failed+refund_no 的退款行受幂等保护不可删 —— 该约束体现在
 * deleteRejectedRefundRequestsWithoutRefundNoBefore 的 where 形态上（契约断言）。
 */
final class HistoricalDataCleanerCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    public function testDefaultCutoffIsNinetyDays(): void
    {
        self::assertSame(90, HistoricalDataCleaner::CUTOFF_DAYS);

        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        $before = time();
        $result = HistoricalDataCleaner::run();
        $after = time();

        self::assertSame(1, $result['pending_vouchers'], 'delete 返回值必须透传为计数');
        self::assertSame(1, $result['refund_requests']);

        $cutoffTs = strtotime($result['cutoff']);
        self::assertNotFalse($cutoffTs);
        self::assertGreaterThanOrEqual($before - 90 * 86400 - 2, $cutoffTs);
        self::assertLessThanOrEqual($after - 90 * 86400 + 2, $cutoffTs);
    }

    public function testCustomCutoffDaysShiftsCutoff(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        $result = HistoricalDataCleaner::run(30);

        $expected = strtotime('-30 days');
        self::assertLessThanOrEqual(3, abs(strtotime($result['cutoff']) - $expected), 'cutoff 必须是 now-30d');
    }

    public function testDeletesTargetTerminalRowsOnly(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        $result = HistoricalDataCleaner::run(90);

        self::assertCount(2, $db->deletes, '必须恰好两类清理删除');

        $pending = $db->deletes[0];
        self::assertSame('wx_pending_vouchers', $pending['table']);
        self::assertStringContainsString("'processed'", $pending['where']);
        self::assertStringNotContainsString("'failed'", $pending['where']);
        self::assertStringContainsString('processed_at < ?', $pending['where']);
        self::assertStringContainsString('v.wx_transaction_id = wx_pending_vouchers.transaction_id', $pending['where']);
        self::assertStringContainsString('v.price = wx_pending_vouchers.amount', $pending['where']);
        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM wx_pet_deliveries', $pending['where']);
        self::assertSame([$result['cutoff'], $result['cutoff']], $pending['params']);

        $refunds = $db->deletes[1];
        self::assertSame('wx_refund_requests', $refunds['table']);
        self::assertStringContainsString("'rejected'", $refunds['where']);
        self::assertStringContainsString('refund_no', $refunds['where'], '有 refund_no 的行是幂等护栏，必须被排除');
        self::assertSame([$result['cutoff']], $refunds['params']);
    }
}

<?php
/**
 * 历史数据清理器 — 清理已证实完成满 90 天的历史补偿及未进入执行的拒绝退款
 *
 * 来源：原 tasks/cleanup_historical_data.php 顶层脚本抽取，供 CLI cron 复用。
 */

require_once dirname(__DIR__, 2) . '/Database.php';

class HistoricalDataCleaner
{
    public const CUTOFF_DAYS = 90;

    /**
     * @return array{pending_vouchers: int, refund_requests: int, cutoff: string}
     */
    public static function run(int $cutoffDays = self::CUTOFF_DAYS): array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$cutoffDays} days"));
        $db = Database::getInstance();

        // Failed/unproven payment evidence and current managed deliveries are retained.
        $deleted1 = $db->deleteTerminalPendingVouchersBefore($cutoff);

        // wx_refund_requests: rejected rows never entered the refund/idempotency guard.
        // Completed rows, and failed rows with refund_no, are durable audit/duplicate
        // guards and must not be deleted by routine cleanup.
        $deleted2 = $db->deleteRejectedRefundRequestsWithoutRefundNoBefore($cutoff);

        $summary = "pending_vouchers:{$deleted1} refund_requests:{$deleted2}";
        Logger::channel('default')->info("[CLEANUP] {$summary} cutoff:{$cutoff}");

        return [
            'pending_vouchers' => $deleted1,
            'refund_requests'  => $deleted2,
            'cutoff'           => $cutoff,
        ];
    }
}

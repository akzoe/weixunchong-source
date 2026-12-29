<?php
/**
 * 退款补偿处理器 — 处理 admin 已批准但网关调用未完成的退款请求
 *
 * 业务流：dashboard admin 在 RefundController::approve 中将记录置为 status='approved'
 * 后，本处理器周期性扫描该状态记录，调用对应支付渠道退款 API，按状态机推进：
 *
 *   approved/refunding+external-success-marker (retry<5, next_retry_at<=now)
 *     ├─► gateway success → refunding (wechat 异步) | completed (alipay 同步)
 *     ├─► external-success-marker → retry local sync only, no second gateway call
 *     ├─► gateway unconfirmed → approved (retry++, next_retry_at=now+backoff)
 *     └─► retry >= 5          → approved（停止自动重试，保留权益保护，需 admin 核验）
 *
 * 调度通道：
 *   crontab: every 5 minutes - bin/console refund:process
 *
 * 与 dashboard RefundController::executeRefund 共用同一退款渠道路由（voucher 判定），
 * 但本处理器幂等：依赖 status WHERE 子句 + flock 防并发，不会重复扣款。
 *
 * 数据源：
 *   wx_refund_requests INNER JOIN wx_voucher ON v.id = r.voucher_id
 *   其中 voucher 提供 wx_transaction_id（微信退款必需）/ out_trade_no（支付宝退款必需）
 *   / price（用于校验退款金额上限）/ source 与 payment_channel（路由微信 vs 支付宝）
 */

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';
require_once __DIR__ . '/../ProviderCircuit/CircuitBreaker.php';
require_once __DIR__ . '/../RuntimeMetrics/MetricsCollector.php';
require_once __DIR__ . '/RefundExecutionService.php';
require_once __DIR__ . '/ManagedRefundExecution.php';

class RefundsRetryProcessor
{
    private const MAX_RETRIES = 5;

    /**
     * 处理退款补偿队列
     *
     * @param int $batchSize 单批最大处理条数
     * @return array{processed:int, initiated:int, retried:int, exhausted:int, quarantined:int, reconciled:int, blocked:int, circuit_breaker_trips:int, skipped?:string}
     */
    public static function run(int $batchSize = 50): array
    {
        $lockDir = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2)) . '/tmp';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }
        $lockFp = @fopen($lockDir . '/refunds_retry_processor.lock', 'c');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp) { fclose($lockFp); }
            return [
                'processed' => 0,
                'initiated' => 0,
                'retried' => 0,
                'exhausted' => 0,
                'quarantined' => 0,
                'reconciled' => 0,
                'blocked' => 0,
                'circuit_breaker_trips' => 0,
                'skipped' => 'another instance running',
            ];
        }

        try {
            $db = Database::getInstance();
            $stats = [
                'processed' => 0,
                'initiated' => 0,
                'retried' => 0,
                'exhausted' => 0,
                'quarantined' => 0,
                'reconciled' => 0,
                'blocked' => 0,
                'circuit_breaker_trips' => 0,
            ];

            $wechatManualReview = RefundManualReviewGate::isWechatManualReviewRequired();
            $alipayManualReview = RefundManualReviewGate::isAlipayManualReviewRequired();
            $gatewayWhere = ["r.status = 'approved'"];
            $gatewayParams = [];
            if ($wechatManualReview) {
                $gatewayWhere[] = "BINARY COALESCE(v.payment_channel, '') <> 'wechat'";
            }
            if ($alipayManualReview) {
                $gatewayWhere[] = "BINARY COALESCE(v.payment_channel, '') <> 'alipay'";
            }
            if ($wechatManualReview && $alipayManualReview) {
                Logger::channel('refund')->warning('[RefundsRetry] manual review valves enabled; canonical gateway rows paused');
            }

            $where = [
                "((r.status IN ('approved', 'refunding') AND r.last_error LIKE ?) OR ("
                . implode(' AND ', $gatewayWhere)
                . " AND r.retry_count < ?))",
                '(r.next_retry_at IS NULL OR r.next_retry_at <= NOW())',
            ];
            $params = array_merge(['%' . RefundExecutionService::EXTERNAL_SUCCESS_MARKER . '%'], $gatewayParams, [self::MAX_RETRIES]);

            // Reserve the first bounded slice for managed recovery under normal
            // batches. A one-item batch alternates the first lane durably, so a
            // permanent closure backlog cannot starve legacy work (or vice versa).
            $managedFirst = $batchSize > 1 || self::nextSingleSlotLane($lockDir) === 'managed';
            if ($managedFirst) {
                $managedBudget = $batchSize === 1 ? 1 : max(1, (int) ceil($batchSize / 2));
                self::mergeManagedStats(
                    $stats,
                    (new ManagedRefundExecution($db))->retryDue($managedBudget)
                );

                self::processLegacyRows($db, $where, $params, $batchSize - $stats['processed'], $stats);
            } else {
                self::processLegacyRows($db, $where, $params, $batchSize, $stats);
                $managedBudget = $batchSize - $stats['processed'];
                if ($managedBudget > 0) {
                    self::mergeManagedStats(
                        $stats,
                        (new ManagedRefundExecution($db))->retryDue($managedBudget)
                    );
                }
            }

            if ($stats['circuit_breaker_trips'] > 0) {
                MetricsCollector::recordCircuitBreakerTrip(
                    'refund_retry_processor',
                    $stats['circuit_breaker_trips']
                );
            }

            MetricsCollector::recordRetryCount(
                'refund_retry_processor',
                $stats['retried'] + $stats['exhausted']
            );
            MetricsCollector::recordPaymentSuccess(
                'refund_retry_processor',
                $stats['retried'] === 0
                    && $stats['exhausted'] === 0
                    && $stats['blocked'] === 0
            );

            if ($wechatManualReview && $alipayManualReview && $stats['processed'] === 0) {
                return $stats + ['skipped' => 'manual review valves enabled'];
            }

            return $stats;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * Alternates one-item batches across restarts while the processor lock is held.
     * The marker contains no account or payment data.
     */
    private static function nextSingleSlotLane(string $lockDir): string
    {
        $path = $lockDir . '/refunds_retry_single_slot_lane';
        $previous = @file_get_contents($path);
        $lane = trim(is_string($previous) ? $previous : '') === 'managed' ? 'legacy' : 'managed';
        if (@file_put_contents($path, $lane, LOCK_EX) !== false) {
            return $lane;
        }

        // The processor lock is still held, but a durable turn marker is unavailable.
        // Degrade to the five-minute cron slot so consecutive normal runs continue to
        // alternate rather than silently pinning every one-item batch to one ledger.
        Logger::channel('refund')->warning('[RefundsRetry] single-slot fairness marker unavailable');
        return intdiv(time(), 300) % 2 === 0 ? 'managed' : 'legacy';
    }

    /** @param array<string,int> $stats @param array{processed:int,initiated:int,reconciled:int,blocked:int} $managedStats */
    private static function mergeManagedStats(array &$stats, array $managedStats): void
    {
        $stats['processed'] += $managedStats['processed'];
        $stats['initiated'] += $managedStats['initiated'];
        $stats['reconciled'] += $managedStats['reconciled'];
        $stats['blocked'] += $managedStats['blocked'];
    }

    /** @param list<string> $where @param list<mixed> $params @param array<string,int> $stats */
    private static function processLegacyRows(Database $db, array $where, array $params, int $budget, array &$stats): void
    {
        if ($budget < 1) {
            return;
        }
        foreach (static::loadEligibleRows($db, $where, $params, $budget) as $row) {
            $stats['processed']++;
            static::processOne($db, $row, $stats);
        }
    }

    /**
     * @param list<string> $where
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    protected static function loadEligibleRows(Database $db, array $where, array $params, int $batchSize): array
    {
        $params[] = $batchSize;
        return $db->getAllStrict(
            "SELECT r.id, r.voucher_id, r.refund_no, r.refund_amount, r.retry_count, r.last_error,
                    v.voucher_code, v.wx_transaction_id, v.out_trade_no, v.price,
                    v.source, v.payment_channel, v.status AS voucher_status, v.wx_refund_id,
                    v.id AS voucher_row_id
               FROM wx_refund_requests r
          INNER JOIN wx_voucher v ON v.id = r.voucher_id
              WHERE " . implode(' AND ', $where) . "
              ORDER BY r.created_at ASC
              LIMIT ?",
            $params
        );
    }

    protected static function processOne(Database $db, array $row, array &$stats): void
    {
        $reqId = (int) $row['id'];
        $codeDisplay = substr((string) ($row['voucher_code'] ?? ''), 0, 6) . '***';

        $refundNo = (string) ($row['refund_no'] ?? '');
        $refundAmountYuan = (float) ($row['refund_amount'] ?? 0);
        $service = static::makeRefundExecutionService($db);
        $result = $service->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $reqId,
            $row,
            $refundNo,
            $refundAmountYuan,
            [
                'voucher_id' => (int) ($row['voucher_id'] ?? 0),
                'voucher_status' => (string) ($row['voucher_status'] ?? ''),
                'retry_count' => (int) ($row['retry_count'] ?? 0),
                'max_retries' => self::MAX_RETRIES,
                'last_error' => (string) ($row['last_error'] ?? ''),
            ]
        ));

        if (!empty($result->gatewayResult()['circuit_breaker_tripped'])) {
            $stats['circuit_breaker_trips']++;
        }

        if ($result->outcome() === 'gateway_success_synced') {
            if (strpos((string) ($row['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                $stats['reconciled']++;
                Logger::channel('refund')->info("[RefundsRetry] reconciled reqId={$reqId} code={$codeDisplay}");
                return;
            }

            $stats['initiated']++;
            Logger::channel('refund')->info("[RefundsRetry] initiated reqId={$reqId} code={$codeDisplay}");
            return;
        }

        if ($result->outcome() === 'cron_circuit_breaker') {
            $stats['blocked']++;
            Logger::channel('refund')->warning(
                "[RefundsRetry] circuit breaker blocked reqId={$reqId} code={$codeDisplay}"
            );
            return;
        }

        if ($result->outcome() === 'manual_review_required') {
            Logger::channel('refund')->warning("[RefundsRetry] manual review valve blocked reqId={$reqId} code={$codeDisplay}");
            return;
        }

        if ($result->outcome() === 'unsupported_refund_channel') {
            $stats['quarantined']++;
            Logger::channel('refund')->error("[RefundsRetry] channel quarantine reqId={$reqId} code={$codeDisplay} err=" . $result->message());
            return;
        }

        if ($result->outcome() === 'cron_exhausted') {
            $stats['exhausted']++;
            Logger::channel('refund')->error("[RefundsRetry] exhausted reqId={$reqId} code={$codeDisplay} err=" . $result->message());
            return;
        }

        if ($result->outcome() === 'dispatch_outcome_unknown') {
            $stats['blocked']++;
            Logger::channel('refund')->critical(
                "[RefundsRetry] dispatch outcome unknown reqId={$reqId} code={$codeDisplay}; manual reconciliation required"
            );
            return;
        }

        $stats['retried']++;
        Logger::channel('refund')->warning(
            "[RefundsRetry] will retry at " . (string) $result->nextRetryAt()
            . " reqId={$reqId} code={$codeDisplay} err=" . $result->message()
        );
    }

    protected static function withJitter(int $baseBackoff): int
    {
        return RefundExecutionService::withJitter($baseBackoff);
    }

    protected static function makeRefundExecutionService(Database $db): RefundExecutionService
    {
        return new RefundExecutionService($db);
    }

}

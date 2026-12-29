<?php

declare(strict_types=1);

require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/RefundGateway.php';
require_once __DIR__ . '/Internal/AlipayRefundGateway.php';
require_once __DIR__ . '/Internal/WechatRefundGateway.php';
require_once __DIR__ . '/RefundIntent.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/Internal/RefundManualReviewGate.php';
require_once __DIR__ . '/../Logging/Logger.php';

/**
 * Executes and settles the managed-refund ledger. Provider I/O is always after
 * the short dispatch-ownership transaction; unknown ownership never retries.
 */
class ManagedRefundExecution
{
    private Database $db;
    /** @var callable|null */
    private $queryPost;
    private const CALLBACK_TIMEOUT_MINUTES = 10;
    private const STALE_DISPATCH = "r.provider_succeeded_at IS NULL AND (
        (r.status = 'approved' AND r.dispatch_token IS NOT NULL
            AND r.dispatch_started_at <= NOW() - INTERVAL 10 MINUTE)
        OR (r.status = 'refunding' AND r.payment_channel = 'wechat'
            AND COALESCE(r.dispatch_started_at, r.approved_at) <= NOW() - INTERVAL " . self::CALLBACK_TIMEOUT_MINUTES . " MINUTE))";
    public const ATTENTION_SQL = "(r.status IN ('reconciliation_required', 'failed_review') OR ("
        . self::STALE_DISPATCH . '))';
    public const CALLBACK_TIMEOUT_ERROR = '微信退款回调超时，待查证';

    /** @var array<string,RefundGateway> */
    private array $gateways;

    private const REFUND_COLUMNS = 'id, delivery_id, version_number, out_trade_no, payment_channel, provider_transaction_id, '
        . 'refund_amount, refund_no, status, provider_refund_id, provider_succeeded_at, retry_count, next_retry_at, '
        . 'last_error, dispatch_token, dispatch_started_at, approved_at';

    /** @param array<string,RefundGateway>|null $gateways */
    public function __construct(?Database $db = null, ?array $gateways = null, ?callable $queryPost = null)
    {
        $this->queryPost = $queryPost;
        $this->db = $db ?? Database::getInstance();
        $this->gateways = $gateways ?? [
            'wechat' => new WechatRefundGateway(),
            'alipay' => new AlipayRefundGateway(),
        ];
    }

    /**
     * Handles a bounded recovery slice for the managed ledger. It only retries a
     * provider when the prior attempt was explicitly not accepted; a provider
     * success fact can only re-run local delivery closure.
     *
     * @return array{processed:int,initiated:int,reconciled:int,blocked:int}
     */
    public function retryDue(int $batchSize = 10): array
    {
        $batchSize = max(1, min(50, $batchSize));
        $stats = ['processed' => 0, 'initiated' => 0, 'reconciled' => 0, 'blocked' => 0];
        
        $closureBudget = max(1, (int) floor($batchSize / 2));
        $stats = $this->processClosureRows($closureBudget, $stats);
        
        $staleDispatchBudget = $batchSize - $stats['processed'];
        if ($staleDispatchBudget > 0) {
            $stats = $this->processStaleDispatches($staleDispatchBudget, $stats);
        }
        
        $dispatchBudget = $batchSize - $stats['processed'];
        if ($dispatchBudget >= 1) {
            $stats = $this->processDispatchRows($dispatchBudget, $stats);
        }
        
        return $stats;
    }

    private function processClosureRows(int $budget, array $stats): array
    {
        $closureRows = $this->db->getAllStrict(
            "SELECT id, refund_no, status, provider_refund_id, provider_succeeded_at, retry_count FROM wx_pet_delivery_refunds "
            . "WHERE status = 'reconciliation_required' AND provider_succeeded_at IS NOT NULL "
            . "AND retry_count < 5 AND next_retry_at IS NOT NULL AND next_retry_at <= NOW() "
            . 'ORDER BY approved_at ASC, id ASC LIMIT ?',
            [$budget]
        );
        
        foreach ($closureRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $refundId = (int) ($row['id'] ?? 0);
            $refundNo = trim((string) ($row['refund_no'] ?? ''));
            if ($refundId <= 0 || $refundNo === '') {
                continue;
            }
            $stats['processed']++;
            $result = $this->completeFromTrustedSuccess(
                $refundId,
                $refundNo,
                (string) ($row['provider_refund_id'] ?? '')
            );
            if (($result['state'] ?? '') === 'REFUNDED') {
                $stats['reconciled']++;
                continue;
            }
            $this->deferClosureRetry($row, 'managed delivery closure still pending');
            $stats['blocked']++;
        }
        
        return $stats;
    }

    private function processStaleDispatches(int $budget, array $stats): array
    {
        $staleDispatches = $this->db->getAllStrict(
            'SELECT id, refund_no, status FROM wx_pet_delivery_refunds r WHERE ' . self::STALE_DISPATCH
            . ' ORDER BY dispatch_started_at ASC, id ASC LIMIT ?',
            [$budget]
        );
        
        foreach ($staleDispatches as $staleDispatch) {
            if (!is_array($staleDispatch)) {
                continue;
            }
            $refundId = (int) ($staleDispatch['id'] ?? 0);
            $refundNo = trim((string) ($staleDispatch['refund_no'] ?? ''));
            if ($refundId <= 0 || $refundNo === '') {
                continue;
            }
            $stats['processed']++;
            $wechat = ($staleDispatch['status'] ?? '') === 'refunding';
            $this->db->update('wx_pet_delivery_refunds', [
                'status' => 'reconciliation_required',
                'last_error' => $wechat ? self::CALLBACK_TIMEOUT_ERROR : 'managed refund dispatch outcome requires review',
            ], 'id = ? AND refund_no = ? AND status = ? AND provider_succeeded_at IS NULL',
                [$refundId, $refundNo, $wechat ? 'refunding' : 'approved']);
            $stats['blocked']++;
        }
        
        return $stats;
    }

    private function processDispatchRows(int $budget, array $stats): array
    {
        $dispatchRows = $this->db->getAllStrict(
            "SELECT id, refund_no, status, provider_refund_id, provider_succeeded_at FROM wx_pet_delivery_refunds "
            . "WHERE status IN ('approved', 'retry_pending') AND dispatch_token IS NULL "
            . "AND retry_count < 5 AND next_retry_at IS NOT NULL AND next_retry_at <= NOW() "
            . 'ORDER BY approved_at ASC, id ASC LIMIT ?',
            [$budget]
        );
        
        foreach ($dispatchRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $refundId = (int) ($row['id'] ?? 0);
            $refundNo = trim((string) ($row['refund_no'] ?? ''));
            if ($refundId <= 0 || $refundNo === '') {
                continue;
            }
            $stats['processed']++;
            $result = $this->dispatchApproved($refundId, $refundNo);
            $stats[($result['kind'] ?? '') === 'accepted' ? 'initiated' : 'blocked']++;
        }
        
        return $stats;
    }

    public static function canVerifyWechat(array $row): bool
    {
        $started = strtotime((string) ($row['dispatch_started_at'] ?? $row['approved_at'] ?? ''));
        return ($row['payment_channel'] ?? '') === 'wechat'
            && in_array($row['status'] ?? '', ['refunding', 'reconciliation_required'], true)
            && ($row['provider_succeeded_at'] ?? null) === null
            && $started !== false && $started <= time() - self::CALLBACK_TIMEOUT_MINUTES * 60;
    }

    public static function canRetryClosure(array $row): bool
    {
        return ($row['status'] ?? '') === 'failed_review' && (int) ($row['retry_count'] ?? 0) >= 5
            && trim((string) ($row['provider_succeeded_at'] ?? '')) !== '';
    }

    public function verifyWechat(int $refundId): array
    {
        $row = $this->recoveryRow($refundId);
        $no = (string) ($row['refund_no'] ?? '');
        if ($row === null || !self::canVerifyWechat($row)) {
            return $this->reconciling($refundId, $no);
        }
        $providerId = WechatRefundGateway::confirmedManagedRefundId($row, $this->queryPost);
        if ($providerId === null) {
            return ['kind' => 'conflict', 'state' => 'REFUND_RECONCILING', 'refund_no' => $no,
                'message' => '未查到匹配的微信退款成功回执，素材未关闭，请稍后再查。'];
        }
        $marked = $this->db->update('wx_pet_delivery_refunds', $this->successEvidence($providerId),
            'id = ? AND refund_no = ? AND status = ? AND provider_succeeded_at IS NULL AND provider_refund_id <=> ? '
            . 'AND payment_channel = ? AND out_trade_no = ? AND provider_transaction_id = ? AND refund_amount = ? AND delivery_id = ?',
            [$refundId, $no, $row['status'], $row['provider_refund_id'], 'wechat', $row['out_trade_no'],
                $row['provider_transaction_id'], $row['refund_amount'], $row['delivery_id']]);
        if ($marked !== 1) {
            return $this->reconciling($refundId, $no);
        }
        return $this->closeDeliveryAndComplete($refundId, $no, $providerId, [
            'deliveryId' => (int) $row['delivery_id'], 'versionNumber' => (int) $row['version_number'],
        ]);
    }

    public function retryClosure(int $refundId): array
    {
        try {
            return $this->db->runInTransaction(function () use ($refundId): array {
                $row = $this->recoveryRow($refundId, true);
                $no = (string) ($row['refund_no'] ?? '');
                if ($row === null || !self::canRetryClosure($row)) {
                    return $this->reconciling($refundId, $no);
                }
                if (!(new PetMaterialDelivery($this->db))->closeForCompletedRefund((int) $row['delivery_id'])
                    || $this->db->update('wx_pet_delivery_refunds', [
                        'status' => 'completed', 'refund_time' => date('Y-m-d H:i:s'), 'last_error' => null,
                    ], 'id = ? AND refund_no = ? AND status = ? AND provider_succeeded_at IS NOT NULL',
                        [$refundId, $no, 'failed_review']) !== 1) {
                    throw new RuntimeException('managed delivery closure retry failed');
                }
                SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::REFUNDED, $refundId);
                return $this->completed($refundId, $no);
            });
        } catch (Throwable $error) {
            Logger::channel('refund')->error('[ManagedRefundExecution] closure retry failed for ' . $refundId);
            return $this->reconciling($refundId, '');
        }
    }

    private function recoveryRow(int $refundId, bool $lock = false): ?array
    {
        $row = $this->db->getRowStrict(
            'SELECT r.id, r.delivery_id, r.version_number, r.refund_no, r.status, r.provider_refund_id, r.provider_succeeded_at, '
            . 'r.retry_count, r.payment_channel, r.out_trade_no, r.provider_transaction_id, r.refund_amount, r.dispatch_started_at, r.approved_at '
            . 'FROM wx_pet_delivery_refunds r INNER JOIN wx_pet_deliveries d ON d.id = r.delivery_id '
            . 'AND d.payment_intent_id = r.payment_intent_id AND d.out_trade_no = r.out_trade_no '
            . 'INNER JOIN wx_payment_intents i ON i.id = r.payment_intent_id AND i.out_trade_no = r.out_trade_no '
            . 'AND i.amount = r.refund_amount AND i.provider_transaction_id = r.provider_transaction_id '
            . "AND i.payment_confirmed_at IS NOT NULL AND i.provider_transaction_id <> '' "
            . "AND ((r.payment_channel = 'wechat' AND LEFT(i.channel, 7) = 'wechat_') OR (r.payment_channel = 'alipay' AND i.channel = 'alipay')) "
            . 'WHERE r.id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), [$refundId]
        );
        return is_array($row) && (int) $row['delivery_id'] > 0 && (int) $row['version_number'] > 0
            && (float) $row['refund_amount'] > 0 && trim((string) $row['refund_no']) !== '' ? $row : null;
    }

    /** @return array{kind:string,state:string,message:string,refund_no:string,audit_ref:string} */
    public function dispatchApproved(int $refundId, string $refundNo): array
    {
        $refund = $this->claimDispatch($refundId, $refundNo);
        if ($refund === null) {
            return [
                'kind' => 'conflict', 'state' => 'REFUND_RECONCILING',
                'message' => '退款正在人工核对，不能重复发起。', 'refund_no' => $refundNo,
                'audit_ref' => 'managed-refund:' . $refundId,
            ];
        }

        $channel = (string) $refund['payment_channel'];
        if (($channel === 'wechat' && RefundManualReviewGate::isWechatManualReviewRequired())
            || ($channel === 'alipay' && RefundManualReviewGate::isAlipayManualReviewRequired())) {
            $this->markReviewBlocked($refundId, (string) ($refund['dispatch_token'] ?? ''));
            return [
                'kind' => 'accepted', 'state' => 'REFUND_PROCESSING',
                'message' => '退款等待渠道人工复核。', 'refund_no' => $refundNo,
                'audit_ref' => 'managed-refund:' . $refundId,
            ];
        }
        $gateway = $this->gateways[$channel] ?? null;
        if (!$gateway instanceof RefundGateway) {
            $this->markReconciliation($refundId, 'unsupported managed refund channel');
            return $this->reconciling($refundId, $refundNo);
        }

        try {
            $gatewayResult = $gateway->refund($this->gatewayIntent($refund));
        } catch (Throwable $error) {
            $this->markReconciliation($refundId, 'managed refund gateway exception');
            Logger::channel('refund')->error('[ManagedRefundExecution] gateway exception: ' . $error->getMessage());
            return $this->reconciling($refundId, $refundNo);
        }
        if (empty($gatewayResult['success'])) {
            $failureType = (string) ($gatewayResult['failure_type'] ?? 'unknown');
            if ($failureType === 'preflight_rejected') {
                $this->markRetryPending($refund, (string) ($gatewayResult['message'] ?? '渠道未受理'));
                return [
                    'kind' => 'accepted', 'state' => 'REFUND_PROCESSING',
                    'message' => '退款尚未受理，将按原退款单重试。', 'refund_no' => $refundNo,
                    'audit_ref' => 'managed-refund:' . $refundId,
                ];
            }
            $this->markReconciliation($refundId, 'managed refund provider outcome unknown');
            return $this->reconciling($refundId, $refundNo);
        }

        if ($channel === 'wechat') {
            $this->db->update('wx_pet_delivery_refunds', [
                'status' => 'refunding',
                'provider_refund_id' => (string) ($gatewayResult['refund_id'] ?? ''),
                'last_error' => null,
            ], 'id = ? AND status = ? AND dispatch_token IS NOT NULL', [$refundId, 'approved']);
            return [
                'kind' => 'accepted', 'state' => 'REFUND_PROCESSING',
                'message' => '退款已提交，等待支付平台确认。', 'refund_no' => $refundNo,
                'audit_ref' => 'managed-refund:' . $refundId,
            ];
        }

        return $this->completeFromTrustedSuccess($refundId, $refundNo, (string) ($gatewayResult['refund_id'] ?? ''));
    }

    /** @param array<string,mixed> $refund @return array{kind:string,state:string,message:string,refund_no:string,audit_ref:string} */
    public function settleFromNotify(array $refund, string $refundNo, bool $succeeded, string $providerRefundId = ''): array
    {
        $id = (int) ($refund['id'] ?? 0);
        if ($id <= 0) {
            return $this->reconciling($id, $refundNo);
        }
        if ((string) ($refund['status'] ?? '') === 'completed') {
            return $this->completed($id, $refundNo);
        }
        if (!$succeeded) {
            $this->markReconciliation($id, 'managed refund provider reported failure');
            return $this->reconciling($id, $refundNo);
        }
        return $this->completeFromTrustedSuccess($id, $refundNo, $providerRefundId);
    }

    /** @return array<string,mixed>|null */
    protected function claimDispatch(int $refundId, string $refundNo): ?array
    {
        try {
            return $this->db->runInTransaction(function () use ($refundId, $refundNo): ?array {
                $refund = $this->db->getRowStrict(
                    'SELECT ' . self::REFUND_COLUMNS . ' FROM wx_pet_delivery_refunds WHERE id = ? AND refund_no = ? LIMIT 1 FOR UPDATE',
                    [$refundId, $refundNo]
                );
                if (!is_array($refund)
                    || !in_array((string) ($refund['status'] ?? ''), ['approved', 'retry_pending'], true)
                    || trim((string) ($refund['dispatch_token'] ?? '')) !== '') {
                    return null;
                }
                $token = bin2hex(random_bytes(16));
                $updated = $this->db->update('wx_pet_delivery_refunds', [
                    'status' => 'approved',
                    'dispatch_token' => $token,
                    'dispatch_started_at' => date('Y-m-d H:i:s'),
                    'last_error' => '[managed_refund_dispatch_pending]',
                ], 'id = ? AND refund_no = ? AND status IN (?, ?) AND dispatch_token IS NULL', [$refundId, $refundNo, 'approved', 'retry_pending']);
                if ($updated !== 1) {
                    return null;
                }
                $refund['dispatch_token'] = $token;
                return $refund;
            });
        } catch (Throwable $error) {
            Logger::channel('refund')->error('[ManagedRefundExecution] dispatch claim failed: ' . $error->getMessage());
            return null;
        }
    }

    /** @param array<string,mixed> $refund */
    protected function gatewayIntent(array $refund): RefundIntent
    {
        $facts = [
            'id' => 0,
            'out_trade_no' => (string) $refund['out_trade_no'],
            'wx_transaction_id' => (string) $refund['provider_transaction_id'],
            'price' => (float) $refund['refund_amount'],
            'payment_channel' => (string) $refund['payment_channel'],
        ];
        return new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            0,
            $facts,
            (string) $refund['refund_no'],
            (float) $refund['refund_amount'],
            ['subject_type' => 'managed_delivery']
        );
    }

    /** @return array{kind:string,state:string,message:string,refund_no:string,audit_ref:string} */
    private function completeFromTrustedSuccess(int $refundId, string $refundNo, string $providerRefundId): array
    {
        $closureResult = $this->markProviderSuccess($refundId, $refundNo, $providerRefundId);
        
        if (!$closureResult['marked']) {
            return $this->reconciling($refundId, $refundNo);
        }
        
        if ($closureResult['alreadyCompleted']) {
            return $this->completed($refundId, $refundNo);
        }
        
        return $this->closeDeliveryAndComplete($refundId, $refundNo, $providerRefundId, $closureResult);
    }

    private function markProviderSuccess(int $refundId, string $refundNo, string $providerRefundId): array
    {
        $deliveryId = 0;
        $versionNumber = 0;
        $alreadyCompleted = false;
        
        try {
            $marked = $this->db->runInTransaction(function () use ($refundId, $refundNo, &$providerRefundId, &$deliveryId, &$versionNumber, &$alreadyCompleted): bool {
                $locked = $this->db->getRowStrict(
                    'SELECT ' . self::REFUND_COLUMNS . ' FROM wx_pet_delivery_refunds WHERE id = ? AND refund_no = ? LIMIT 1 FOR UPDATE',
                    [$refundId, $refundNo]
                );
                if (!is_array($locked)) {
                    return false;
                }
                if (($locked['status'] ?? '') === 'failed_review') {
                    return false;
                }
                if ((string) ($locked['status'] ?? '') === 'completed') {
                    $alreadyCompleted = true;
                    return true;
                }
                $deliveryId = (int) ($locked['delivery_id'] ?? 0);
                $versionNumber = (int) ($locked['version_number'] ?? 0);
                $recordedProviderId = trim((string) ($locked['provider_refund_id'] ?? ''));
                if ($recordedProviderId !== '' && $providerRefundId !== ''
                    && !hash_equals($recordedProviderId, $providerRefundId)) {
                    // A later or conflicting callback must never replace known
                    // successful provider evidence during local-only recovery.
                    return false;
                }
                $providerRefundId = $providerRefundId !== '' ? $providerRefundId : $recordedProviderId;
                $succeededAt = (string) ($locked['provider_succeeded_at'] ?? '');
                if ((string) ($locked['status'] ?? '') === 'reconciliation_required'
                    && $succeededAt !== '' && $recordedProviderId === $providerRefundId) {
                    // MySQL reports 0 affected rows for an unchanged UPDATE.
                    // Durable success can already exist from a failed closure;
                    // treat its idempotent replay as success and retry closure.
                    return true;
                }
                return $this->db->update('wx_pet_delivery_refunds', $this->successEvidence($providerRefundId, $succeededAt),
                    'id = ? AND refund_no = ? AND status <> ?', [$refundId, $refundNo, 'completed']) === 1;
            });
            
            return ['marked' => $marked, 'alreadyCompleted' => $alreadyCompleted, 'deliveryId' => $deliveryId, 'versionNumber' => $versionNumber];
        } catch (Throwable $error) {
            $this->fallbackMarkProviderSuccess($refundId, $refundNo, $providerRefundId);
            return ['marked' => false, 'alreadyCompleted' => false, 'deliveryId' => 0, 'versionNumber' => 0];
        }
    }

    private function successEvidence(string $providerRefundId, string $succeededAt = ''): array
    {
        $data = [
            'status' => 'reconciliation_required',
            'provider_refund_id' => $providerRefundId !== '' ? $providerRefundId : null,
            'provider_succeeded_at' => $succeededAt !== '' ? $succeededAt : date('Y-m-d H:i:s'),
            'last_error' => '[managed_external_success_pending_closure]',
        ];
        if ($succeededAt === '') {
            $data['retry_count'] = 0;
            $data['next_retry_at'] = date('Y-m-d H:i:s', time() + 60);
        }
        return $data;
    }

    private function fallbackMarkProviderSuccess(int $refundId, string $refundNo, string $providerRefundId): void
    {
        $this->db->update('wx_pet_delivery_refunds', $this->successEvidence($providerRefundId),
            'id = ? AND refund_no = ? AND status <> ? AND provider_succeeded_at IS NULL '
            . "AND (provider_refund_id IS NULL OR provider_refund_id = '' OR provider_refund_id = ?)",
            [$refundId, $refundNo, 'completed', $providerRefundId]);
        Logger::channel('refund')->critical('[ManagedRefundExecution] provider success closure pending: ' . $providerRefundId);
    }

    private function closeDeliveryAndComplete(int $refundId, string $refundNo, string $providerRefundId, array $closureResult): array
    {
        $deliveryId = $closureResult['deliveryId'];
        $versionNumber = $closureResult['versionNumber'];
        
        try {
            if ($deliveryId > 0 && $versionNumber > 0
                && !(new PetMaterialDelivery($this->db))->closeForCompletedRefund($deliveryId)) {
                throw new RuntimeException('managed delivery closure failed after provider success');
            }

            $completed = $this->db->runInTransaction(function () use ($refundId, $refundNo, $providerRefundId): bool {
                return $this->db->update('wx_pet_delivery_refunds', [
                    'status' => 'completed',
                    'provider_refund_id' => $providerRefundId !== '' ? $providerRefundId : null,
                    'refund_time' => date('Y-m-d H:i:s'),
                    'last_error' => null,
                ], 'id = ? AND refund_no = ? AND status = ? AND provider_succeeded_at IS NOT NULL',
                    [$refundId, $refundNo, 'reconciliation_required']) === 1;
            });
            
            if ($completed) {
                SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::REFUNDED, $refundId);
                return $this->completed($refundId, $refundNo);
            }
        } catch (Throwable $error) {
            Logger::channel('refund')->error('[ManagedRefundExecution] delivery closure pending for ' . $refundId);
        }

        return $this->reconciling($refundId, $refundNo);
    }

    private function completed(int $refundId, string $refundNo): array
    {
        return [
            'kind' => 'accepted', 'state' => 'REFUNDED', 'message' => '退款已完成，素材访问已关闭。',
            'refund_no' => $refundNo, 'audit_ref' => 'managed-refund:' . $refundId,
        ];
    }

    private function markReviewBlocked(int $refundId, string $dispatchToken): void
    {
        if ($refundId <= 0 || $dispatchToken === '') {
            return;
        }
        $this->db->update('wx_pet_delivery_refunds', [
            'status' => 'retry_pending',
            'dispatch_token' => null,
            'dispatch_started_at' => null,
            'next_retry_at' => date('Y-m-d H:i:s', time() + 300),
            'last_error' => '渠道当前要求人工复核',
        ], 'id = ? AND status = ? AND dispatch_token = ?', [$refundId, 'approved', $dispatchToken]);
    }

    /** @param array<string,mixed> $refund */
    protected function markRetryPending(array $refund, string $message): void
    {
        $refundId = (int) ($refund['id'] ?? 0);
        $nextRetryCount = (int) ($refund['retry_count'] ?? 0) + 1;
        if ($refundId <= 0) {
            return;
        }
        if ($nextRetryCount >= 5) {
            $this->db->update('wx_pet_delivery_refunds', [
                'status' => 'failed_review', 'last_error' => mb_substr($message, 0, 500),
                'next_retry_at' => null,
            ], 'id = ? AND status = ?', [$refundId, 'approved']);
            return;
        }
        $this->db->update('wx_pet_delivery_refunds', [
            'status' => 'retry_pending', 'dispatch_token' => null, 'dispatch_started_at' => null,
            'last_error' => mb_substr($message, 0, 500), 'retry_count' => $nextRetryCount,
            'next_retry_at' => date('Y-m-d H:i:s', time() + (60 * (1 << min(3, $nextRetryCount - 1)))),
        ], 'id = ? AND status = ?', [$refundId, 'approved']);
    }

    /** @param array<string,mixed> $refund */
    private function deferClosureRetry(array $refund, string $message): void
    {
        $refundId = (int) ($refund['id'] ?? 0);
        $retryCount = (int) ($refund['retry_count'] ?? 0) + 1;
        if ($refundId <= 0) {
            return;
        }
        if ($retryCount >= 5) {
            $this->db->update('wx_pet_delivery_refunds', [
                'status' => 'failed_review',
                'retry_count' => $retryCount,
                'next_retry_at' => null,
                'last_error' => mb_substr($message, 0, 500),
            ], 'id = ? AND status = ? AND provider_succeeded_at IS NOT NULL', [$refundId, 'reconciliation_required']);
            return;
        }
        $this->db->update('wx_pet_delivery_refunds', [
            'retry_count' => $retryCount,
            'next_retry_at' => date('Y-m-d H:i:s', time() + (60 * (1 << min(3, $retryCount - 1)))),
            'last_error' => mb_substr($message, 0, 500),
        ], 'id = ? AND status = ? AND provider_succeeded_at IS NOT NULL', [$refundId, 'reconciliation_required']);
    }

    private function markReconciliation(int $refundId, string $message): void
    {
        $this->db->update('wx_pet_delivery_refunds', [
            'status' => 'reconciliation_required', 'last_error' => mb_substr($message, 0, 500),
        ], 'id = ? AND status <> ? AND provider_succeeded_at IS NULL', [$refundId, 'completed']);
    }

    /** @return array{kind:string,state:string,message:string,refund_no:string,audit_ref:string} */
    private function reconciling(int $refundId, string $refundNo): array
    {
        return [
            'kind' => 'conflict', 'state' => 'REFUND_RECONCILING',
            'message' => '退款正在人工核对，不能重复发起。', 'refund_no' => $refundNo,
            'audit_ref' => 'managed-refund:' . $refundId,
        ];
    }
}

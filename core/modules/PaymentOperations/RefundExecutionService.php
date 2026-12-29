<?php

require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../EnvConfig.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';
require_once __DIR__ . '/../RefundRecords/RefundRequestRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../ProviderCircuit/CircuitBreaker.php';
require_once __DIR__ . '/Internal/RefundManualReviewGate.php';
require_once __DIR__ . '/RefundGateway.php';
require_once __DIR__ . '/Internal/AlipayRefundGateway.php';
require_once __DIR__ . '/Internal/WechatRefundGateway.php';
require_once __DIR__ . '/RefundIntent.php';
require_once __DIR__ . '/RefundExecutionResult.php';

class RefundExecutionService
{
    public const DEFAULT_MAX_RETRIES = 5;
    public const EXTERNAL_SUCCESS_MARKER = '[external_success_pending_local_sync]';
    public const DISPATCH_PENDING_MARKER = '[refund_dispatch_pending]';

    /** 1min / 5min / 15min / 1h / 24h. */
    private const BACKOFF_SECONDS = [60, 300, 900, 3600, 86400];

    private Database $db;

    /** @var array<string, RefundGateway> */
    private array $gateways;

    /**
     * 本次 execute() 在短事务中领取的唯一 dispatch ownership token。
     * 非空即表示 provider I/O 已获准；持久真值仍在 wx_refund_requests.dispatch_token。
     */
    private ?string $activeDispatchToken = null;

    /** @param array<string, RefundGateway>|null $gateways */
    public function __construct(?Database $db = null, ?array $gateways = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->gateways = $gateways ?? [
            'alipay' => $this->buildProviderGateway('alipay'),
            'wechat' => $this->buildProviderGateway('wechat'),
        ];
    }

    protected function createProviderTransport(string $provider): ?callable
    {
        unset($provider);
        return null;
    }

    /** @return array<string,mixed>|null */
    protected function createProviderConfiguration(string $provider): ?array
    {
        unset($provider);
        return null;
    }

    private function buildProviderGateway(string $provider): RefundGateway
    {
        $transport = $this->createProviderTransport($provider);
        $configuration = $this->createProviderConfiguration($provider) ?? [];
        if ($transport === null) {
            return $provider === 'alipay'
                ? new AlipayRefundGateway()
                : new WechatRefundGateway();
        }

        if ($provider === 'alipay') {
            return new AlipayRefundGateway($transport, $configuration);
        }

        $apiKey = (string) ($configuration['api_key'] ?? '');
        $appId = (string) ($configuration['app_id'] ?? '');
        $merchantId = (string) ($configuration['merchant_id'] ?? '');
        return new WechatRefundGateway(static function (
            string $transactionId,
            string $refundNo,
            int $totalFen,
            int $refundFen,
            string $notifyUrl
        ) use ($transport, $apiKey, $appId, $merchantId): array {
            $xml = $transport($transactionId, $refundNo, $totalFen, $refundFen, $notifyUrl);
            return WechatRefundResponseVerifier::verify((string) $xml, [
                'appid' => $appId,
                'mch_id' => $merchantId,
                'transaction_id' => $transactionId,
                'out_refund_no' => $refundNo,
                'total_fee' => $totalFen,
                'refund_fee' => $refundFen,
            ], $apiKey);
        });
    }

    public function execute(RefundIntent $intent): RefundExecutionResult
    {
        $this->activeDispatchToken = null;
        
        if ($intent->name() === RefundIntent::CRON_RETRY) {
            return $this->executeCronRetry($intent);
        }

        if ($intent->name() !== RefundIntent::NOTIFY_COMPLETE) {
            $preDispatchResult = $this->handlePreDispatchChecks($intent);
            if ($preDispatchResult !== null) {
                return $preDispatchResult;
            }
        }

        return $this->executeGatewayDispatch($intent);
    }

    private function executeCronRetry(RefundIntent $intent): RefundExecutionResult
    {
        if ($this->hasExternalSuccessPendingLocalSync($intent)) {
            try {
                return $this->reconcileExternalSuccessPendingLocalSync($intent);
            } catch (Throwable $e) {
                return $this->handleTerminalSyncFailure($intent, $e, $intent->lastError());
            }
        }

        if ($this->refundChannel($intent->voucher()) === '') {
            return $this->handleUnsupportedChannel(
                $intent,
                $this->unsupportedChannelResult()
            );
        }

        if ($this->hasPendingDispatchOwnership($intent)) {
            return new RefundExecutionResult(
                false,
                '退款渠道结果尚未确认，已停止重复发起，请人工核对',
                'dispatch_outcome_unknown',
                $intent->refundNo(),
                false,
                true
            );
        }

        $invalid = $this->validateCronIntent($intent);
        if ($invalid !== null) {
            return $this->handleCronIntentInvalidation($intent, $invalid);
        }

        $preDispatchResult = $this->handlePreDispatchChecks($intent);
        if ($preDispatchResult !== null) {
            return $preDispatchResult;
        }

        return $this->executeGatewayDispatch($intent);
    }

    private function handleCronIntentInvalidation(RefundIntent $intent, string $invalid): RefundExecutionResult
    {
        try {
            if (!$this->failRequestAndRestoreVoucher($intent, $invalid)) {
                return new RefundExecutionResult(
                    false,
                    '退款渠道结果尚未确认，已停止重复发起，请人工核对',
                    'dispatch_outcome_unknown',
                    $intent->refundNo(),
                    false,
                    true
                );
            }
        } catch (Throwable $e) {
            return $this->handleTerminalSyncFailure($intent, $e);
        }
        return new RefundExecutionResult(false, $invalid, 'cron_exhausted', $intent->refundNo(), false, true);
    }

    private function handlePreDispatchChecks(RefundIntent $intent): ?RefundExecutionResult
    {
        if ($this->hasExternalSuccessPendingLocalSync($intent)) {
            return new RefundExecutionResult(
                false,
                '退款已有外部成功证据，不能再次发起退款，等待本地同步',
                'external_success_evidence_locked',
                $intent->refundNo(),
                false,
                true
            );
        }

        $manualReviewMessage = RefundManualReviewGate::blockedMessageForVoucher($intent->voucher());
        if ($manualReviewMessage !== null) {
            return $this->handleManualReviewRequired($intent, $manualReviewMessage);
        }

        $dispatchClaim = $this->claimGatewayDispatch($intent);
        if ($dispatchClaim !== null) {
            return $dispatchClaim;
        }

        return null;
    }

    private function executeGatewayDispatch(RefundIntent $intent): RefundExecutionResult
    {
        try {
            $gatewayResult = $this->dispatchGateway($intent);
        } catch (Throwable $e) {
            return $this->handleGatewayException($intent, $e);
        }

        if (empty($gatewayResult['success'])) {
            try {
                return $this->handleGatewayFailure($intent, $gatewayResult);
            } catch (Throwable $e) {
                return $this->handleTerminalSyncFailure($intent, $e);
            }
        }

        return $this->syncAfterGatewaySuccess($intent, $gatewayResult);
    }

    /**
     * 在事务内锁定退款单和卡券快照，再领取不可重入的渠道 dispatch ownership。
     *
     * 事务只保护本地事实和 ownership；Provider I/O 永远发生在 commit 后，避免长事务占锁。
     * 任意进程一旦已跨过这道门，本地无法确认其外部结果前都必须 fail closed，绝不能再调 refund()。
     */
    private function claimGatewayDispatch(RefundIntent $intent): ?RefundExecutionResult
    {
        $requestId = $intent->requestId();
        if ($requestId <= 0) {
            Logger::channel('refund')->error(
                '[RefundExecutionService] 资金不变量违反：网关退款缺退款单ID intent=' . $intent->name() . ' refund_no=' . $intent->refundNo()
            );
            return new RefundExecutionResult(false, '退款单缺失，已拒绝执行', 'invariant_no_request', $intent->refundNo(), false, true);
        }

        $repo = new RefundRequestRepository($this->db);
        $this->db->beginTransaction();
        try {
            $snapshot = $repo->lockGatewayPreconditionById($requestId);
            if (!$this->gatewayPreconditionMatchesIntent($snapshot, $intent)) {
                $this->db->rollback();
                Logger::channel('refund')->error(
                    '[RefundExecutionService] 资金不变量违反：退款单或卡券绑定与退款意图不匹配 reqId=' . $requestId
                    . ' intent=' . $intent->name()
                );
                return new RefundExecutionResult(false, '退款前置校验不一致，已拒绝执行', 'invariant_precondition_mismatch', $intent->refundNo(), false, true);
            }

            if ($this->hasPendingDispatchClaim($snapshot)) {
                $this->db->commit();
                return new RefundExecutionResult(
                    false,
                    '退款渠道结果尚未确认，已停止重复发起，请人工核对',
                    'dispatch_outcome_unknown',
                    $intent->refundNo(),
                    false,
                    true
                );
            }

            $token = bin2hex(random_bytes(16));
            $marker = self::DISPATCH_PENDING_MARKER . ' refund_no=' . $intent->refundNo();
            $affected = (int) $this->db->update('wx_refund_requests', [
                'dispatch_token' => $token,
                'dispatch_started_at' => date('Y-m-d H:i:s'),
                'last_error' => $marker,
            ], 'id = ? AND status = ? AND (dispatch_token IS NULL OR dispatch_token = ?)', [$requestId, 'approved', '']);
            if ($affected !== 1) {
                throw new RuntimeException('refund dispatch claim compare-and-set failed');
            }
            $this->db->commit();
            $this->activeDispatchToken = $token;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('refund')->error(
                '[RefundExecutionService] 退款 dispatch ownership 领取失败，拒绝调用网关 reqId=' . $requestId . ' err=' . $e->getMessage()
            );
            return new RefundExecutionResult(false, '退款前置校验失败，已拒绝执行', 'invariant_precondition_unavailable', $intent->refundNo(), false, true);
        }

        return null;
    }

    /** @param array<string,mixed>|null $snapshot */
    private function hasPendingDispatchClaim(?array $snapshot): bool
    {
        if (!$snapshot) {
            return false;
        }

        return trim((string) ($snapshot['dispatch_token'] ?? '')) !== ''
            || strpos((string) ($snapshot['last_error'] ?? ''), self::DISPATCH_PENDING_MARKER) !== false;
    }

    private function hasPendingDispatchOwnership(RefundIntent $intent): bool
    {
        if ($intent->requestId() <= 0) {
            return false;
        }

        $repo = new RefundRequestRepository($this->db);
        $this->db->beginTransaction();
        try {
            $snapshot = $repo->lockGatewayPreconditionById($intent->requestId());
            $this->db->commit();
            return $this->hasPendingDispatchClaim($snapshot);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /** @param array<string,mixed>|null $snapshot */
    private function gatewayPreconditionMatchesIntent(?array $snapshot, RefundIntent $intent): bool
    {
        if (!$snapshot || (string) ($snapshot['status'] ?? '') !== 'approved') {
            return false;
        }
        if ((int) ($snapshot['voucher_id'] ?? 0) <= 0
            || (int) ($snapshot['voucher_id'] ?? 0) !== (int) ($snapshot['voucher_row_id'] ?? 0)
            || (int) ($snapshot['voucher_id'] ?? 0) !== $intent->voucherId()
            || (string) ($snapshot['refund_no'] ?? '') !== $intent->refundNo()
            || !$this->sameMoney($snapshot['refund_amount'] ?? null, $intent->refundAmount())
        ) {
            return false;
        }

        $voucher = $intent->voucher();
        $intentVoucherStatus = $intent->voucherStatus() ?? (string) ($voucher['status'] ?? '');
        $currentVoucherStatus = (string) ($snapshot['voucher_status'] ?? '');
        $allowedStatuses = [
            VoucherStatus::PENDING,
            VoucherStatus::EXPIRED,
            VoucherStatus::REFUNDING,
        ];
        // 售后退款不回滚已核销权益；审核与 cron 都只能在意图和当前快照同为 used 时继续。
        if (in_array($intent->name(), [RefundIntent::REVIEW_APPROVE, RefundIntent::CRON_RETRY], true)) {
            $allowedStatuses[] = VoucherStatus::USED;
        }
        if (!in_array($intentVoucherStatus, $allowedStatuses, true)
            || $currentVoucherStatus !== $intentVoucherStatus
            || !$this->sameMoney($snapshot['price'] ?? null, $voucher['price'] ?? null)
        ) {
            return false;
        }
        foreach (['payment_channel', 'wx_transaction_id', 'out_trade_no'] as $field) {
            if ((string) ($snapshot[$field] ?? '') !== (string) ($voucher[$field] ?? '')) {
                return false;
            }
        }

        $currentRefundNo = (string) ($snapshot['wx_refund_id'] ?? '');
        if ($currentRefundNo !== '' && $currentRefundNo !== $intent->refundNo()) {
            return false;
        }
        if ($intent->name() === RefundIntent::DIRECT_REFUND && $currentRefundNo !== $intent->refundNo()) {
            return false;
        }

        return true;
    }

    private function sameMoney($left, $right): bool
    {
        return (int) round((float) $left * 100) === (int) round((float) $right * 100);
    }

    public function completeFromNotify(RefundIntent $intent, bool $succeeded, string $failureMessage): RefundExecutionResult
    {
        $repo = new RefundRequestRepository($this->db);
        $this->db->beginTransaction();
        try {
            $locked = $repo->lockStatusById($intent->requestId());
            if (!$locked) {
                $this->db->rollback();
                return new RefundExecutionResult(true, 'record missing', 'notify_missing', $intent->refundNo(), false, true);
            }

            $lockedStatus = (string) ($locked['status'] ?? '');
            if (in_array($lockedStatus, ['completed', 'failed'], true)) {
                $this->db->commit();
                return new RefundExecutionResult(true, 'already handled', 'notify_idempotent', $intent->refundNo(), false, true);
            }

            if ($succeeded) {
                $now = date('Y-m-d H:i:s');
                $notifyMarker = $this->markNotifySuccessPendingLocalSync($intent, $now);
                $this->db->commit();

                try {
                    $this->syncCompletedExternalRefund($intent, ['success' => true, 'message' => 'notify success'], $now);
                } catch (Throwable $e) {
                    return $this->handleTerminalSyncFailure($intent, $e, $notifyMarker);
                }

                return new RefundExecutionResult(true, 'notify handled', 'notify_completed', $intent->refundNo(), false, true);
            } else {
                // 渠道失败通知可能先于已发出的退款调用抵达。只要 ownership 尚在，
                // 外部调用仍可能随后成功；此时绝不能清退款号、恢复权益或重开退款入口。
                if (trim((string) ($locked['dispatch_token'] ?? '')) !== '') {
                    $this->db->commit();
                    return new RefundExecutionResult(
                        true,
                        '退款渠道结果尚未确认，已保留调用隔离，请人工核对',
                        'notify_failure_deferred',
                        $intent->refundNo(),
                        false,
                        true
                    );
                }

                $this->restoreVoucherAfterRefundFailure($intent->voucherId());
                $repo->markFailed($intent->requestId(), $failureMessage);
                $outcome = 'notify_failed';
            }

            $this->db->commit();
            return new RefundExecutionResult(true, 'notify handled', $outcome, $intent->refundNo(), false, true);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    public function syncVoucherRefundSucceeded(int $voucherId, string $refundNo, string $now): void
    {
        $voucher = $this->loadVoucherForRefundUpdate($voucherId);
        $status = (string) ($voucher['status'] ?? '');
        $repo = new VoucherRepository($this->db);

        if ($status === VoucherStatus::REFUNDING) {
            $extras = ['refund_time' => $now];
            if ($refundNo !== '') {
                $extras['wx_refund_id'] = $refundNo;
            }
            $affected = $repo->transitionStatus($voucherId, VoucherStatus::REFUNDING, VoucherStatus::REFUNDED, $extras);
        } elseif (in_array($status, [VoucherStatus::PENDING, VoucherStatus::EXPIRED], true)) {
            $extras = ['refund_time' => $now];
            if ($refundNo !== '') {
                $extras['wx_refund_id'] = $refundNo;
            }
            $affected = $repo->transitionStatus($voucherId, $status, VoucherStatus::REFUNDED, $extras);
        } elseif ($status === VoucherStatus::USED) {
            $extras = ['refund_time' => $now];
            if ($refundNo !== '') {
                $extras['wx_refund_id'] = $refundNo;
            }
            $affected = $repo->attachFields($voucherId, VoucherStatus::USED, $extras);
        } elseif ($status === VoucherStatus::REFUNDED) {
            $affected = 1;
        } else {
            throw new RuntimeException('unexpected voucher status for refund success: ' . $status);
        }

        if ($affected !== 1) {
            throw new RuntimeException('voucher refund success sync failed');
        }
    }

    public function restoreVoucherAfterRefundFailure(int $voucherId): void
    {
        $voucher = $this->loadVoucherForRefundUpdate($voucherId);
        $status = (string) ($voucher['status'] ?? '');
        $expectedStatus = $status;
        $repo = new VoucherRepository($this->db);

        if ($status === VoucherStatus::REFUNDING) {
            $expectedStatus = $this->refundFailureRestoreStatus($voucher);
            $affected = $repo->transitionStatus(
                $voucherId,
                VoucherStatus::REFUNDING,
                $expectedStatus,
                ['wx_refund_id' => null, 'refund_time' => null]
            );
        } elseif (in_array($status, [VoucherStatus::PENDING, VoucherStatus::EXPIRED, VoucherStatus::USED], true)) {
            $affected = $repo->attachFields($voucherId, $status, ['wx_refund_id' => null, 'refund_time' => null]);
        } else {
            throw new RuntimeException('unexpected voucher status for refund failure: ' . $status);
        }

        if ($affected !== 1) {
            $this->assertVoucherFieldsMatch(
                $voucherId,
                $expectedStatus,
                ['wx_refund_id' => null, 'refund_time' => null],
                'voucher refund failure sync failed'
            );
        }
    }

    public static function withJitter(int $baseBackoff): int
    {
        $baseBackoff = max(1, $baseBackoff);
        $jitter = (int) round($baseBackoff * random_int(-20, 20) / 100);
        return max(1, $baseBackoff + $jitter);
    }

    /** @return array<string, mixed> */
    protected function dispatchGateway(RefundIntent $intent): array
    {
        $channel = $this->refundChannel($intent->voucher());
        if ($channel === '') {
            return $this->unsupportedChannelResult();
        }

        $gateway = $this->gateways[$channel] ?? null;
        if ($gateway === null) {
            return $this->unsupportedChannelResult();
        }

        if ($intent->name() !== RefundIntent::CRON_RETRY) {
            return $gateway->refund($intent);
        }

        return CircuitBreaker::call($channel . '_refund', function () use ($gateway, $intent) {
            return $gateway->refund($intent);
        });
    }

    /** @return array<string,mixed> */
    private function unsupportedChannelResult(): array
    {
        return [
            'success' => false,
            'message' => '不支持的退款支付渠道，请人工核对',
            'provider' => '',
            'failure_type' => 'unsupported_channel',
            'completion' => 'none',
        ];
    }

    private function validateCronIntent(RefundIntent $intent): ?string
    {
        if ($intent->refundNo() === '') {
            return 'refund_no missing on approved row';
        }

        $refundAmount = $intent->refundAmount();
        $voucherPrice = (float) ($intent->voucher()['price'] ?? 0);
        if ($refundAmount <= 0 || $voucherPrice <= 0 || $refundAmount > $voucherPrice) {
            return sprintf('amount invalid: refund=%.2f price=%.2f', $refundAmount, $voucherPrice);
        }

        return null;
    }

    private function handleManualReviewRequired(RefundIntent $intent, string $message): RefundExecutionResult
    {
        if ($intent->requestId() > 0) {
            $this->db->update('wx_refund_requests', [
                'last_error' => mb_substr($message, 0, 500),
                'next_retry_at' => null,
            ], 'id = ?', [$intent->requestId()]);
        }

        Logger::channel('refund')->warning(
            '[RefundExecutionService] manual review valve blocked intent='
            . $intent->name()
            . ' refund_no='
            . $intent->refundNo()
            . ' channel='
            . $this->refundChannel($intent->voucher())
        );

        $success = in_array($intent->name(), [
            RefundIntent::REVIEW_APPROVE,
            RefundIntent::DIRECT_REFUND,
            RefundIntent::BATCH_REFUND,
        ], true);

        return new RefundExecutionResult(
            $success,
            $message,
            'manual_review_required',
            $intent->refundNo(),
            false,
            $this->refundChannel($intent->voucher()) === 'alipay'
        );
    }

    private function handleGatewayException(RefundIntent $intent, Throwable $e): RefundExecutionResult
    {
        // Provider 抛异常时无法证明没有出款。保留 dispatch ownership，所有后续入口均 fail closed。
        if ($this->activeDispatchToken !== null) {
            return $this->handleDispatchOutcomeUnknown($intent, $e->getMessage());
        }

        if ($intent->name() === RefundIntent::CRON_RETRY) {
            return $this->scheduleCronGatewayRetry($intent, $e->getMessage());
        }

        $this->markRequestLastError($intent->requestId(), $e->getMessage());
        if ($intent->name() === RefundIntent::BATCH_REFUND) {
            $this->clearBatchRefundTime($intent);
        }

        $success = $intent->name() !== RefundIntent::BATCH_REFUND;
        return new RefundExecutionResult($success, 'gateway exception deferred', 'gateway_exception_deferred', $intent->refundNo(), true, false);
    }

    /** @param array<string,mixed> $gatewayResult */
    private function handleUnsupportedChannel(RefundIntent $intent, array $gatewayResult): RefundExecutionResult
    {
        $message = (string) ($gatewayResult['message'] ?? '不支持的退款支付渠道，请人工核对');
        if ($intent->requestId() > 0) {
            $this->db->update('wx_refund_requests', [
                'last_error' => mb_substr($message, 0, 500),
                'next_retry_at' => null,
                'retry_count' => max($intent->retryCount(), $intent->maxRetries()),
            ], 'id = ?', [$intent->requestId()]);
        }

        Logger::channel('refund')->error(
            '[RefundExecutionService] unsupported refund channel intent='
            . $intent->name()
            . ' refund_no='
            . $intent->refundNo()
        );

        return new RefundExecutionResult(
            false,
            $message,
            'unsupported_refund_channel',
            $intent->refundNo(),
            false,
            true,
            $gatewayResult
        );
    }

    private function handleDispatchOutcomeUnknown(RefundIntent $intent, string $message): RefundExecutionResult
    {
        $safeMessage = mb_substr($message !== '' ? $message : 'provider outcome unknown', 0, 300);
        if ($intent->requestId() > 0 && $this->activeDispatchToken !== null) {
            try {
                $affected = (int) $this->db->update('wx_refund_requests', [
                    'last_error' => self::DISPATCH_PENDING_MARKER
                        . ' refund_no=' . $intent->refundNo()
                        . ' outcome_unknown=' . preg_replace('/\s+/', '_', $safeMessage),
                    'next_retry_at' => null,
                ], "id = ? AND dispatch_token = ? AND status NOT IN ('completed', 'failed')", [
                    $intent->requestId(),
                    $this->activeDispatchToken,
                ]);
                if ($affected !== 1) {
                    Logger::channel('refund')->warning(
                        '[RefundExecutionService] dispatch outcome 未知写入失去 ownership，不覆盖终态 reqId='
                        . $intent->requestId()
                    );
                }
            } catch (Throwable $writeFailure) {
                Logger::channel('refund')->critical(
                    '[RefundExecutionService] 退款 dispatch outcome 未知且隔离写入失败 reqId='
                    . $intent->requestId() . ' err=' . $writeFailure->getMessage()
                );
            }
        }
        $this->activeDispatchToken = null;

        Logger::channel('refund')->critical(
            '[RefundExecutionService] provider outcome unknown; automatic redispatch locked reqId='
            . $intent->requestId() . ' refund_no=' . $intent->refundNo()
        );

        return new RefundExecutionResult(
            false,
            '退款渠道结果尚未确认，已停止重复发起，请人工核对',
            'dispatch_outcome_unknown',
            $intent->refundNo(),
            false,
            true
        );
    }

    /** @param array<string, mixed> $gatewayResult */
    private function handleGatewayFailure(RefundIntent $intent, array $gatewayResult): RefundExecutionResult
    {
        if ((string) ($gatewayResult['failure_type'] ?? '') === 'unsupported_channel') {
            if (!$this->releaseDispatchClaimAfterConfirmedFailure(
                $intent,
                (string) ($gatewayResult['message'] ?? 'unsupported channel'),
                false
            )) {
                return $this->handleDispatchOutcomeUnknown($intent, 'unsupported channel ownership release failed');
            }
            return $this->handleUnsupportedChannel($intent, $gatewayResult);
        }

        $message = (string) ($gatewayResult['message'] ?? 'unknown error');
        if (!empty($gatewayResult['circuit_breaker']) && $intent->name() === RefundIntent::CRON_RETRY) {
            if (!$this->releaseDispatchClaimAfterConfirmedFailure($intent, $message, true)) {
                return $this->handleDispatchOutcomeUnknown($intent, 'circuit breaker ownership release failed');
            }
            return new RefundExecutionResult(false, $message, 'cron_circuit_breaker', $intent->refundNo(), true, false, $gatewayResult);
        }

        if ($this->gatewayOutcomeIsUnknown($gatewayResult)) {
            return $this->handleDispatchOutcomeUnknown($intent, $message);
        }

        $preflightRejected = $this->gatewayOutcomeIsPreflightRejected($gatewayResult);
        if (!$this->releaseDispatchClaimAfterConfirmedFailure($intent, $message, true)) {
            return $this->handleDispatchOutcomeUnknown($intent, 'gateway failure ownership release failed: ' . $message);
        }

        if (in_array($intent->name(), [
            RefundIntent::REVIEW_APPROVE,
            RefundIntent::DIRECT_REFUND,
            RefundIntent::BATCH_REFUND,
        ], true)) {
            $this->markRequestLastError($intent->requestId(), $message);
            if ($intent->name() === RefundIntent::BATCH_REFUND) {
                $this->clearBatchRefundTime($intent);
            }
            $success = $intent->name() !== RefundIntent::BATCH_REFUND;
            return new RefundExecutionResult(
                $success,
                $message,
                $preflightRejected ? 'gateway_preflight_deferred' : 'gateway_failure_deferred',
                $intent->refundNo(),
                true,
                false,
                $gatewayResult
            );
        }

        return $this->scheduleCronGatewayRetry($intent, $message, $gatewayResult);
    }

    /** @param array<string, mixed> $gatewayResult */
    private function gatewayOutcomeIsUnknown(array $gatewayResult): bool
    {
        $failureType = trim((string) ($gatewayResult['failure_type'] ?? ''));
        if ($failureType === '') {
            // Adapter 未给出可验证的失败分类时，外部 I/O 可能已发生。
            // 只能按未知结果隔离，绝不能把此类格式异常当作可安全重派的业务拒绝。
            return true;
        }

        // 仅明确渠道拒绝或明确尚未跨越 Provider I/O 的本地预检失败，才可释放调用权。
        // 其余未识别分类都可能是适配器协议漂移，必须按外部结果未知隔离。
        return !in_array($failureType, ['business_rejected', 'preflight_rejected'], true);
    }

    /** @param array<string, mixed> $gatewayResult */
    private function gatewayOutcomeIsPreflightRejected(array $gatewayResult): bool
    {
        return trim((string) ($gatewayResult['failure_type'] ?? '')) === 'preflight_rejected';
    }

    private function releaseDispatchClaimAfterConfirmedFailure(
        RefundIntent $intent,
        string $message,
        bool $scheduleRetry
    ): bool
    {
        if ($this->activeDispatchToken === null) {
            return true;
        }

        $patch = [
            'dispatch_token' => null,
            'dispatch_started_at' => null,
            'last_error' => mb_substr($message, 0, 500),
        ];
        if ($scheduleRetry) {
            $patch['next_retry_at'] = $this->nextRetryAt($intent->retryCount());
        }

        $affected = (int) $this->db->update('wx_refund_requests', $patch, 'id = ? AND status = ? AND dispatch_token = ?', [
            $intent->requestId(),
            'approved',
            $this->activeDispatchToken,
        ]);
        if ($affected !== 1) {
            return false;
        }
        $this->activeDispatchToken = null;
        return true;
    }

    /** @param array<string, mixed> $gatewayResult */
    private function syncAfterGatewaySuccess(RefundIntent $intent, array $gatewayResult): RefundExecutionResult
    {
        $completed = (string) ($gatewayResult['completion'] ?? '') === 'completed';
        if (!$completed && (string) ($gatewayResult['completion'] ?? '') !== 'submitted') {
            return $this->handleDispatchOutcomeUnknown($intent, 'refund gateway success completion missing');
        }
        $now = date('Y-m-d H:i:s');

        try {
            $externalSuccessMarker = $this->markExternalSuccessPendingLocalSync($intent, $gatewayResult, $now);
        } catch (Throwable $e) {
            $recovered = $this->recoverExternalSuccessOwnershipLoss($intent, $gatewayResult);
            if ($recovered !== null) {
                return $recovered;
            }
            // Provider 已确认成功；证据写失败也必须保留 pre-dispatch claim，不能退化为普通 retry。
            return $this->handleDispatchOutcomeUnknown($intent, 'external success evidence persistence failed: ' . $e->getMessage());
        }

        $this->db->beginTransaction();
        try {
            $this->syncVoucherAfterGatewaySuccess($intent, $gatewayResult, $completed, $now);
            $this->updateRequestAfterGatewaySuccess($intent, $completed, $now);
            $this->db->commit();
            $this->activeDispatchToken = null;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            return $this->handleTerminalSyncFailure($intent, $e, $externalSuccessMarker);
        }

        $message = $completed ? '退款成功' : '退款已提交，等待支付平台处理';
        return new RefundExecutionResult(true, $message, 'gateway_success_synced', $intent->refundNo(), false, $completed, $gatewayResult);
    }

    /** @param array<string, mixed> $gatewayResult */
    private function recoverExternalSuccessOwnershipLoss(RefundIntent $intent, array $gatewayResult): ?RefundExecutionResult
    {
        if ($intent->requestId() <= 0) {
            return null;
        }

        $repo = new RefundRequestRepository($this->db);
        $this->db->beginTransaction();
        try {
            $snapshot = $repo->lockGatewayPreconditionById($intent->requestId());
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('refund')->warning(
                '[RefundExecutionService] 外部成功 ownership 丢失后无法重读状态 reqId='
                . $intent->requestId() . ' err=' . $e->getMessage()
            );
            return null;
        }

        if (!$snapshot) {
            return null;
        }

        $status = (string) ($snapshot['status'] ?? '');
        if ($status === 'completed') {
            $this->activeDispatchToken = null;
            return new RefundExecutionResult(
                true,
                '退款成功',
                'gateway_success_synced',
                $intent->refundNo(),
                false,
                true,
                $gatewayResult
            );
        }

        if ($status === VoucherStatus::REFUNDING
            || strpos((string) ($snapshot['last_error'] ?? ''), self::EXTERNAL_SUCCESS_MARKER) !== false
        ) {
            $this->activeDispatchToken = null;
            return new RefundExecutionResult(
                true,
                '退款已提交，等待支付平台处理',
                'gateway_success_synced',
                $intent->refundNo(),
                false,
                false,
                $gatewayResult
            );
        }

        return null;
    }

    private function updateRequestAfterGatewaySuccess(RefundIntent $intent, bool $completed, string $now): void
    {
        $patch = [
            'status' => $completed ? 'completed' : VoucherStatus::REFUNDING,
            'refund_time' => $completed ? $now : null,
            'last_error' => null,
            'next_retry_at' => null,
            'dispatch_token' => null,
            'dispatch_started_at' => null,
        ];
        $where = 'id = ?';
        $params = [$intent->requestId()];
        if ($this->activeDispatchToken !== null) {
            $where .= ' AND dispatch_token = ?';
            $params[] = $this->activeDispatchToken;
        }
        $affected = (int) $this->db->update('wx_refund_requests', $patch, $where, $params);
        if ($affected !== 1) {
            throw new RuntimeException('refund success request ownership lost');
        }
        if ($completed) {
            SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::VOUCHER_REFUNDED, $intent->requestId());
        }
        $this->activeDispatchToken = null;
    }

    private function reconcileExternalSuccessPendingLocalSync(RefundIntent $intent): RefundExecutionResult
    {
        $gatewayResult = $this->gatewayResultFromPendingMarker($intent);
        if ($gatewayResult === null
            || (string) ($gatewayResult['provider'] ?? '') !== $this->refundChannel($intent->voucher())
        ) {
            return $this->handleUnsupportedExternalSuccessMarker($intent);
        }

        $now = date('Y-m-d H:i:s');
        $completed = (string) ($gatewayResult['completion'] ?? '') === 'completed';

        try {
            if ($completed) {
                $this->syncCompletedExternalRefund($intent, $gatewayResult, $now);
                return new RefundExecutionResult(true, '退款成功', 'gateway_success_synced', $intent->refundNo(), false, true, $gatewayResult);
            }

            $this->syncSubmittedExternalRefund($intent, $gatewayResult, $now, true);
            return new RefundExecutionResult(true, '退款已提交，等待支付平台处理', 'gateway_success_synced', $intent->refundNo(), false, false, $gatewayResult);
        } catch (Throwable $e) {
            return $this->handleTerminalSyncFailure($intent, $e, $intent->lastError());
        }
    }

    private function handleUnsupportedExternalSuccessMarker(RefundIntent $intent): RefundExecutionResult
    {
        if ($intent->requestId() > 0) {
            $this->db->update('wx_refund_requests', [
                'retry_count' => max($intent->retryCount(), $intent->maxRetries()),
                'next_retry_at' => null,
            ], 'id = ?', [$intent->requestId()]);
        }

        Logger::channel('refund')->error(
            '[RefundExecutionService] external success marker requires manual channel reconciliation refund_no='
            . $intent->refundNo()
        );

        return new RefundExecutionResult(
            false,
            '退款渠道无法确认，已保留外部成功证据，请人工核对',
            'unsupported_refund_channel',
            $intent->refundNo(),
            false,
            true
        );
    }

    /** @param array<string, mixed> $gatewayResult */
    protected function syncVoucherAfterGatewaySuccess(RefundIntent $intent, array $gatewayResult, bool $completed, string $now): void
    {
        $voucher = $intent->voucher();
        $voucherId = $intent->voucherId();
        $currentStatus = $intent->voucherStatus() ?? (string) ($voucher['status'] ?? ($voucher['voucher_status'] ?? ''));
        $refundIdentifier = $this->refundIdentifierForGatewaySuccess($intent, $gatewayResult, $completed);
        $repo = new VoucherRepository($this->db);

        if ($currentStatus === VoucherStatus::USED) {
            if (!in_array($intent->name(), [
                RefundIntent::REVIEW_APPROVE,
                RefundIntent::CRON_RETRY,
                RefundIntent::NOTIFY_COMPLETE,
            ], true)) {
                throw new RuntimeException('voucher refund sync failed during execution');
            }
            $extras = ['wx_refund_id' => $refundIdentifier];
            if ($completed) {
                $extras['refund_time'] = $now;
            }
            $affected = $repo->attachFields($voucherId, VoucherStatus::USED, $extras);
            if ($affected !== 1) {
                throw new RuntimeException('voucher used attach failed');
            }
            return;
        }

        if (!$completed && $currentStatus === VoucherStatus::REFUNDING) {
            $this->assertVoucherFieldsMatch($voucherId, VoucherStatus::REFUNDING, ['wx_refund_id' => $refundIdentifier], 'voucher refund submission sync failed');
            return;
        }

        if (!in_array($currentStatus, [VoucherStatus::PENDING, VoucherStatus::EXPIRED], true)) {
            throw new RuntimeException('unexpected voucher status for refund execution: ' . $currentStatus);
        }

        $nextVoucherStatus = $completed ? VoucherStatus::REFUNDED : VoucherStatus::REFUNDING;
        $extras = ['wx_refund_id' => $refundIdentifier];
        if ($completed) {
            $extras['refund_time'] = $now;
        }

        $affected = $repo->transitionStatus($voucherId, $currentStatus, $nextVoucherStatus, $extras);
        if ($affected !== 1) {
            throw new RuntimeException('voucher refund sync failed during execution');
        }
    }

    /** @param array<string, mixed> $gatewayResult */
    private function syncSubmittedExternalRefund(RefundIntent $intent, array $gatewayResult, string $now, bool $allowCurrentStateReconcile = false): void
    {
        $this->db->beginTransaction();
        try {
            if ($allowCurrentStateReconcile) {
                $this->syncVoucherAfterExternalSuccessReconcile($intent, $gatewayResult, false, $now);
                $this->db->update('wx_refund_requests', [
                    'status' => VoucherStatus::REFUNDING,
                    'refund_time' => null,
                ], 'id = ?', [$intent->requestId()]);
            } else {
                $this->syncVoucherAfterGatewaySuccess($intent, $gatewayResult, false, $now);
            }
            $this->clearLocalSyncRetryMarker($intent->requestId());
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $gatewayResult */
    private function syncCompletedExternalRefund(RefundIntent $intent, array $gatewayResult, string $refundTime): void
    {
        $repo = new RefundRequestRepository($this->db);
        $this->db->beginTransaction();
        try {
            $this->syncVoucherAfterExternalSuccessReconcile($intent, $gatewayResult, true, $refundTime);
            $repo->markCompleted($intent->requestId(), $refundTime);
            SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::VOUCHER_REFUNDED, $intent->requestId());
            $this->clearLocalSyncRetryMarker($intent->requestId());
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $gatewayResult */
    private function syncVoucherAfterExternalSuccessReconcile(RefundIntent $intent, array $gatewayResult, bool $completed, string $now): void
    {
        $voucher = $this->loadVoucherForRefundUpdate($intent->voucherId());
        $status = (string) ($voucher['status'] ?? '');
        $refundIdentifier = $this->refundIdentifierForGatewaySuccess($intent, $gatewayResult, $completed);
        $repo = new VoucherRepository($this->db);

        if ($completed) {
            $extras = ['refund_time' => $now];
            if ($refundIdentifier !== '') {
                $extras['wx_refund_id'] = $refundIdentifier;
            }

            if ($status === VoucherStatus::REFUNDING) {
                $affected = $repo->transitionStatus($intent->voucherId(), VoucherStatus::REFUNDING, VoucherStatus::REFUNDED, $extras);
            } elseif (in_array($status, [VoucherStatus::PENDING, VoucherStatus::EXPIRED], true)) {
                $affected = $repo->transitionStatus($intent->voucherId(), $status, VoucherStatus::REFUNDED, $extras);
            } elseif ($status === VoucherStatus::USED) {
                $affected = $repo->attachFields($intent->voucherId(), VoucherStatus::USED, $extras);
            } elseif ($status === VoucherStatus::REFUNDED) {
                $affected = 1;
            } else {
                throw new RuntimeException('unexpected voucher status for refund success: ' . $status);
            }

            if ($affected !== 1) {
                throw new RuntimeException('voucher refund success sync failed');
            }
            return;
        }

        if ($status === VoucherStatus::USED) {
            $affected = $repo->attachFields($intent->voucherId(), VoucherStatus::USED, ['wx_refund_id' => $refundIdentifier]);
        } elseif ($status === VoucherStatus::REFUNDING) {
            $affected = $repo->attachFields($intent->voucherId(), VoucherStatus::REFUNDING, ['wx_refund_id' => $refundIdentifier]);
        } elseif (in_array($status, [VoucherStatus::PENDING, VoucherStatus::EXPIRED], true)) {
            $affected = $repo->transitionStatus($intent->voucherId(), $status, VoucherStatus::REFUNDING, ['wx_refund_id' => $refundIdentifier]);
        } else {
            throw new RuntimeException('unexpected voucher status for refund execution: ' . $status);
        }

        if ($affected !== 1) {
            throw new RuntimeException('voucher refund submission sync failed');
        }
    }

    private function clearLocalSyncRetryMarker(int $requestId): void
    {
        if ($requestId <= 0) {
            return;
        }

        $this->db->update('wx_refund_requests', [
            'last_error' => null,
            'retry_count' => 0,
            'next_retry_at' => null,
        ], 'id = ?', [$requestId]);
    }

    private function handleTerminalSyncFailure(RefundIntent $intent, Throwable $e, ?string $externalSuccessMarker = null): RefundExecutionResult
    {
        $message = $e->getMessage();
        $syncFailureMessage = $externalSuccessMarker !== null
            ? mb_substr($externalSuccessMarker . ' sync_error=' . $message, 0, 500)
            : $message;

        if ($intent->name() === RefundIntent::DIRECT_REFUND) {
            $patch = ['last_error' => mb_substr($syncFailureMessage, 0, 500)];
            $where = 'id = ?';
            $params = [$intent->requestId()];
            if ($this->activeDispatchToken !== null) {
                $where .= " AND dispatch_token = ? AND status NOT IN ('completed', 'failed')";
                $params[] = $this->activeDispatchToken;
            }
            $affected = (int) $this->db->update('wx_refund_requests', $patch, $where, $params);
            if ($this->activeDispatchToken !== null && $affected !== 1) {
                Logger::channel('refund')->warning(
                    '[RefundExecutionService] direct local sync 写入失去 ownership，不覆盖终态 reqId='
                    . $intent->requestId()
                );
            }
            $this->activeDispatchToken = null;
            return new RefundExecutionResult(true, 'terminal sync deferred', 'terminal_sync_deferred', $intent->refundNo(), true, false);
        }

        if ($intent->name() === RefundIntent::CRON_RETRY) {
            $nextRetry = $this->nextRetryAt($intent->retryCount());
            $patch = [
                'next_retry_at' => $nextRetry,
                'last_error' => mb_substr($syncFailureMessage, 0, 500),
            ];
            $where = 'id = ?';
            $params = [$intent->requestId()];
            if ($this->activeDispatchToken !== null) {
                $where .= " AND dispatch_token = ? AND status NOT IN ('completed', 'failed')";
                $params[] = $this->activeDispatchToken;
            }
            $affected = (int) $this->db->update('wx_refund_requests', $patch, $where, $params);
            if ($this->activeDispatchToken !== null && $affected !== 1) {
                Logger::channel('refund')->warning(
                    '[RefundExecutionService] local sync retry 写入失去 ownership，不覆盖终态 reqId='
                    . $intent->requestId()
                );
            }
            $this->activeDispatchToken = null;
            return new RefundExecutionResult(false, $message, 'cron_terminal_sync_deferred', $intent->refundNo(), true, false, [], $nextRetry);
        }

        if ($externalSuccessMarker !== null && $intent->requestId() > 0) {
            $patch = [
                'last_error' => mb_substr($syncFailureMessage, 0, 500),
                'next_retry_at' => $this->nextRetryAt(0),
            ];
            $where = 'id = ?';
            $params = [$intent->requestId()];
            if ($this->activeDispatchToken !== null) {
                $where .= " AND dispatch_token = ? AND status NOT IN ('completed', 'failed')";
                $params[] = $this->activeDispatchToken;
            }
            $affected = (int) $this->db->update('wx_refund_requests', $patch, $where, $params);
            if ($this->activeDispatchToken !== null && $affected !== 1) {
                Logger::channel('refund')->warning(
                    '[RefundExecutionService] local sync evidence 写入失去 ownership，不覆盖终态 reqId='
                    . $intent->requestId()
                );
            }
        }
        $this->activeDispatchToken = null;

        return new RefundExecutionResult($intent->name() === RefundIntent::REVIEW_APPROVE, 'terminal sync deferred', 'terminal_sync_deferred', $intent->refundNo(), true, false);
    }

    /** @param array<string, mixed> $gatewayResult */
    private function markExternalSuccessPendingLocalSync(RefundIntent $intent, array $gatewayResult, ?string $nextRetryBaseAt = null): ?string
    {
        if ($intent->requestId() <= 0 || $intent->name() === RefundIntent::NOTIFY_COMPLETE) {
            return null;
        }
        if ($this->activeDispatchToken === null) {
            throw new RuntimeException('external refund success evidence requires active dispatch ownership');
        }

        $channel = $this->refundChannel($intent->voucher());
        $completion = (string) ($gatewayResult['completion'] ?? '');
        $payload = self::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=' . $intent->refundNo()
            . ' channel=' . $channel
            . ' completion=' . $completion;
        if (!empty($gatewayResult['refund_id'])) {
            $payload .= ' refund_id=' . preg_replace('/\s+/', '_', (string) $gatewayResult['refund_id']);
        }

        $status = $intent->name() === RefundIntent::REVIEW_APPROVE ? 'approved' : VoucherStatus::REFUNDING;

        $where = "id = ? AND status = 'approved'";
        $params = [$intent->requestId()];
        if ($this->activeDispatchToken !== null) {
            $where .= ' AND dispatch_token = ?';
            $params[] = $this->activeDispatchToken;
        }

        $affected = (int) $this->db->update('wx_refund_requests', [
            'status' => $status,
            'last_error' => mb_substr($payload, 0, 500),
            'next_retry_at' => $this->nextRetryAtFrom(0, $nextRetryBaseAt),
        ], $where, $params);
        if ($affected !== 1) {
            throw new RuntimeException('external refund success evidence ownership lost');
        }

        return $payload;
    }

    private function markNotifySuccessPendingLocalSync(RefundIntent $intent, string $nextRetryBaseAt): string
    {
        $channel = $this->refundChannel($intent->voucher());
        // 已验证的退款成功通知意味着 provider 端已完成；本地收尾重试必须保留该事实。
        $completion = 'completed';
        $payload = self::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=' . $intent->refundNo()
            . ' channel=' . $channel
            . ' completion=' . $completion
            . ' source=notify';

        $this->db->update('wx_refund_requests', [
            'status' => VoucherStatus::REFUNDING,
            'last_error' => mb_substr($payload, 0, 500),
            'next_retry_at' => $this->nextRetryAtFrom(0, $nextRetryBaseAt),
        ], 'id = ?', [$intent->requestId()]);

        return $payload;
    }

    private function hasExternalSuccessPendingLocalSync(RefundIntent $intent): bool
    {
        return strpos($intent->lastError(), self::EXTERNAL_SUCCESS_MARKER) !== false;
    }

    /** @return array<string, mixed>|null */
    private function gatewayResultFromPendingMarker(RefundIntent $intent): ?array
    {
        $marker = $intent->lastError();
        $fields = [];
        foreach (['refund_no', 'channel', 'completion', 'refund_id', 'source'] as $field) {
            if (preg_match('/\\b' . $field . '=([^\\s]+)/', $marker, $match)) {
                $fields[$field] = $match[1];
            }
        }

        $channel = (string) ($fields['channel'] ?? '');
        $completion = (string) ($fields['completion'] ?? '');
        $source = (string) ($fields['source'] ?? '');
        // 旧版本 marker 只记录 channel；该格式仅按严格 canonical channel 推导既有平台语义。
        // 新格式必须显式保存 completion，避免未来渠道或畸形值被宽松解释。
        if ($completion === '' && in_array($channel, ['alipay', 'wechat'], true)) {
            $completion = ($channel === 'alipay' || ($channel === 'wechat' && $source === 'notify'))
                ? 'completed'
                : 'submitted';
        }
        $validCompletion = ($channel === 'alipay' && $completion === 'completed')
            || ($channel === 'wechat' && $completion === 'submitted')
            || ($channel === 'wechat' && $completion === 'completed' && $source === 'notify');
        if (($fields['refund_no'] ?? '') !== $intent->refundNo()
            || !in_array($channel, ['alipay', 'wechat'], true)
            || !in_array($completion, ['completed', 'submitted'], true)
            || !$validCompletion
        ) {
            return null;
        }

        $result = [
            'success' => true,
            'message' => 'external success pending local sync',
            'provider' => $channel,
            'failure_type' => 'none',
            'completion' => $completion,
        ];
        if (isset($fields['refund_id'])) {
            $result['refund_id'] = $fields['refund_id'];
        }

        return $result;
    }

    /** @param array<string, mixed> $gatewayResult */
    private function scheduleCronGatewayRetry(RefundIntent $intent, string $message, array $gatewayResult = []): RefundExecutionResult
    {
        $retryCount = $intent->retryCount() + 1;
        $errMsg = mb_substr($message !== '' ? $message : 'unknown error', 0, 500);

        if ($retryCount >= $intent->maxRetries()) {
            $this->db->update('wx_refund_requests', [
                'retry_count' => $retryCount,
                'next_retry_at' => null,
                'last_error' => $errMsg,
            ], 'id = ?', [$intent->requestId()]);
            return new RefundExecutionResult(false, $errMsg, 'cron_exhausted', $intent->refundNo(), true, false, $gatewayResult);
        }

        $nextRetry = $this->nextRetryAt($retryCount - 1);
        $this->db->update('wx_refund_requests', [
            'retry_count' => $retryCount,
            'next_retry_at' => $nextRetry,
            'last_error' => $errMsg,
        ], 'id = ?', [$intent->requestId()]);

        return new RefundExecutionResult(false, $errMsg, 'cron_retry_scheduled', $intent->refundNo(), true, false, $gatewayResult, $nextRetry);
    }

    private function nextRetryAt(int $backoffIndex): string
    {
        return $this->nextRetryAtFrom($backoffIndex, null);
    }

    private function nextRetryAtFrom(int $backoffIndex, ?string $baseAt): string
    {
        $baseBackoff = self::BACKOFF_SECONDS[$backoffIndex] ?? 86400;
        $baseTs = $baseAt !== null && strtotime($baseAt) !== false ? (int) strtotime($baseAt) : time();
        return date('Y-m-d H:i:s', $baseTs + self::withJitter((int) $baseBackoff));
    }

    private function markRequestLastError(int $requestId, string $message): void
    {
        if ($requestId <= 0) {
            return;
        }
        $this->db->update('wx_refund_requests', [
            'last_error' => mb_substr($message, 0, 500),
        ], 'id = ?', [$requestId]);
    }

    private function failRequestAndRestoreVoucher(RefundIntent $intent, string $message): bool
    {
        if ($intent->requestId() <= 0 || $intent->voucherId() <= 0) {
            throw new RuntimeException('refund terminal failure context missing');
        }

        $repo = new RefundRequestRepository($this->db);
        $this->db->beginTransaction();
        try {
            $snapshot = $repo->lockGatewayPreconditionById($intent->requestId());
            if ($this->hasPendingDispatchClaim($snapshot)) {
                $this->db->commit();
                return false;
            }

            $this->restoreVoucherAfterRefundFailure($intent->voucherId());
            $affected = (int) $this->db->update('wx_refund_requests', [
                'status' => 'failed',
                'refund_no' => null,
                'last_error' => mb_substr($message, 0, 500),
                'next_retry_at' => null,
            ], "id = ? AND status = 'approved' AND (dispatch_token IS NULL OR dispatch_token = '')", [$intent->requestId()]);
            if ($affected !== 1) {
                throw new RuntimeException('refund terminal failure ownership lost');
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    private function clearBatchRefundTime(RefundIntent $intent): void
    {
        try {
            $affected = (new VoucherRepository($this->db))->attachFields(
                $intent->voucherId(),
                VoucherStatus::EXPIRED,
                ['refund_time' => null]
            );
            if ($affected !== 1) {
                $this->assertVoucherFieldsMatch($intent->voucherId(), VoucherStatus::EXPIRED, ['refund_time' => null], 'voucher refund failure marker sync failed during execution');
            }
        } catch (Throwable $e) {
            Logger::channel('refund')->error('[RefundExecutionService::clearBatchRefundTime] ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $expectedFields
     */
    public static function assertVoucherRowMatches(array $row, string $expectedStatus, array $expectedFields, string $message): void
    {
        if (!$row || (string) ($row['status'] ?? '') !== $expectedStatus) {
            throw new RuntimeException($message);
        }

        foreach ($expectedFields as $field => $expectedValue) {
            $actualValue = $row[$field] ?? null;
            if ($expectedValue === null) {
                if ($actualValue !== null) {
                    throw new RuntimeException($message);
                }
                continue;
            }
            if ((string) $actualValue !== (string) $expectedValue) {
                throw new RuntimeException($message);
            }
        }
    }

    /** @param array<string, mixed> $expectedFields */
    private function assertVoucherFieldsMatch(int $voucherId, string $expectedStatus, array $expectedFields, string $message): void
    {
        $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertVoucherRowMatches($row ?: [], $expectedStatus, $expectedFields, $message);
    }

    /** @param array<string, mixed> $voucher */
    private function refundFailureRestoreStatus(array $voucher): string
    {
        $expireTime = trim((string) ($voucher['expire_time'] ?? ''));
        if ($expireTime !== '' && strtotime($expireTime) !== false && strtotime($expireTime) <= time()) {
            return VoucherStatus::EXPIRED;
        }
        return VoucherStatus::PENDING;
    }

    /** @return array<string, mixed> */
    private function loadVoucherForRefundUpdate(int $voucherId): array
    {
        $voucher = (new VoucherRepository($this->db))->findRefundUpdateSnapshotForUpdate($voucherId);
        if (!$voucher) {
            throw new RuntimeException('voucher not found for refund update: ' . $voucherId);
        }
        return $voucher;
    }

    /** @param array<string, mixed> $voucher */
    private function refundChannel(array $voucher): string
    {
        $channel = (string) ($voucher['payment_channel'] ?? '');
        return in_array($channel, ['alipay', 'wechat'], true) ? $channel : '';
    }

    /** @param array<string, mixed> $gatewayResult */
    private function refundIdentifierForGatewaySuccess(RefundIntent $intent, array $gatewayResult, bool $completed): string
    {
        if (!$completed
            && in_array($intent->name(), [RefundIntent::BATCH_REFUND, RefundIntent::CRON_RETRY], true)
            && !empty($gatewayResult['refund_id'])
        ) {
            return (string) $gatewayResult['refund_id'];
        }

        return $intent->refundNo();
    }
}

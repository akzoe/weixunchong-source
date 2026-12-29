<?php

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../RefundRecords/RefundRequestRepository.php';
require_once __DIR__ . '/../NotifyCircuit/NotifyCircuitBreaker.php';
require_once __DIR__ . '/Internal/NotifyStopRetryAudit.php';
require_once __DIR__ . '/RefundExecutionService.php';
require_once __DIR__ . '/ManagedRefundExecution.php';
require_once __DIR__ . '/RefundNotifySettlementResult.php';
require_once __DIR__ . '/NotifyFailureClassifier.php';

/**
 * Settles verified provider refund facts through one context and execution path.
 */
class RefundNotifySettlement
{
    public const PROVIDER_WECHAT = 'wechat';
    public const PROVIDER_ALIPAY = 'alipay';

    private const MANAGED_REFUND_COLUMNS = 'r.id, r.aftersales_case_id, r.delivery_id, r.version_number, r.payment_intent_id, '
        . 'r.out_trade_no, r.payment_channel, r.provider_transaction_id, r.refund_amount, r.refund_no, r.status, '
        . 'r.provider_refund_id, r.provider_succeeded_at, r.approved_by, r.approved_at, r.retry_count, r.next_retry_at, '
        . 'r.last_error, r.dispatch_token, r.dispatch_started_at, r.refund_time, r.created_at, r.updated_at';

    private ?NotifyCircuitBreaker $breaker = null;

    /**
     * @param array<string,mixed>|null $payload
     */
    public function settle(string $provider, ?array $payload, string $rawBody = ''): RefundNotifySettlementResult
    {
        $this->assertProvider($provider);
        
        $validationResult = $this->validatePayload($provider, $payload, $rawBody);
        if ($validationResult !== null) {
            return $validationResult;
        }

        $facts = $this->normalizeFacts($provider, $payload);
        if ($this->isMissingRequiredFields($provider, $payload, $facts)) {
            return new RefundNotifySettlementResult(true, 'missing_fields', '参数缺失');
        }

        $settlementResult = $this->settleByRefundType($facts, $provider);
        $this->logSettlementOutcome($settlementResult, $facts, $provider);
        
        return $settlementResult;
    }

    private function validatePayload(string $provider, ?array $payload, string $rawBody): ?RefundNotifySettlementResult
    {
        if ($payload === null) {
            $this->log(
                $provider === self::PROVIDER_WECHAT ? 'error' : 'warning',
                $this->logPrefix($provider) . ' 签名/解密验证失败，返回FAIL触发重试'
            );
            return new RefundNotifySettlementResult(false, 'invalid_signature', '签名错误');
        }
        
        if ($provider === self::PROVIDER_WECHAT && $rawBody === '' && $payload === []) {
            return new RefundNotifySettlementResult(true, 'empty_body', '空请求体');
        }
        
        return null;
    }

    private function isMissingRequiredFields(string $provider, array $payload, array $facts): bool
    {
        return $facts['refund_no'] === ''
            || ($provider === self::PROVIDER_WECHAT && (string) ($payload['refund_status'] ?? '') === '');
    }

    private function settleByRefundType(array $facts, string $provider): RefundNotifySettlementResult
    {
        $refund = $this->loadRefundRequest($facts['refund_no']);
        $managedRefund = null;
        
        if ($refund === null && strpos($facts['refund_no'], 'PMR') === 0) {
            $managedRefund = $this->loadManagedRefund($facts['refund_no']);
        }
        
        if ($refund === null && $managedRefund === null) {
            $this->log(
                'warning',
                $this->logPrefix($provider) . ' 未找到退款记录: refund_no=' . $this->safeLogValue($facts['refund_no'])
            );
            return new RefundNotifySettlementResult(true, 'refund_missing', '退款记录不存在');
        }
        
        if ($managedRefund !== null) {
            return $this->settleManagedRefundWithValidation($managedRefund, $provider, $facts);
        }
        
        return $this->settleRegularRefundWithValidation($refund, $facts, $provider);
    }

    private function settleManagedRefundWithValidation(array $managedRefund, string $provider, array $facts): RefundNotifySettlementResult
    {
        if (!$this->managedContextMatches($managedRefund, $provider, $facts)) {
            $this->log(
                'warning',
                $this->logPrefix($provider) . ' 素材退款回调上下文不匹配: refund_no=' . $this->safeLogValue($facts['refund_no'])
            );
            return new RefundNotifySettlementResult(false, 'context_mismatch', '上下文不匹配');
        }
        
        $managed = $this->settleManagedRefund(
            $managedRefund,
            $facts['refund_no'],
            (bool) $facts['succeeded'],
            (string) ($facts['provider_refund_id'] ?? '')
        );
        
        return new RefundNotifySettlementResult(
            true,
            (string) ($managed['kind'] ?? 'reconciliation_required'),
            (string) ($managed['message'] ?? '退款正在处理')
        );
    }

    private function settleRegularRefundWithValidation(array $refund, array $facts, string $provider): RefundNotifySettlementResult
    {
        if (!$this->contextMatches($refund, $facts)) {
            $this->log(
                'warning',
                $this->logPrefix($provider) . ' 退款回调上下文不匹配: refund_no=' . $this->safeLogValue($facts['refund_no'])
            );
            return new RefundNotifySettlementResult(false, 'context_mismatch', '上下文不匹配');
        }

        $execution = $this->completeRefund(
            $refund,
            $facts['refund_no'],
            $facts['succeeded'],
            $facts['failure_message']
        );

        return new RefundNotifySettlementResult(true, $execution->outcome(), $this->formatExecutionMessage($execution));
    }

    private function formatExecutionMessage($execution): string
    {
        $outcome = $execution->outcome();
        if ($outcome === 'notify_idempotent') {
            return '已处理';
        }
        if ($outcome === 'notify_missing') {
            return '记录已删除';
        }
        return '成功';
    }

    private function logSettlementOutcome(RefundNotifySettlementResult $result, array $facts, string $provider): void
    {
        $outcome = $result->outcome();
        if (in_array($outcome, ['context_mismatch', 'refund_missing'], true)) {
            return;
        }
        $refundNo = $this->safeLogValue($facts['refund_no']);
        $status = $this->safeLogValue($facts['provider_status']);
        
        if ($outcome === 'notify_idempotent') {
            $localStatus = $this->safeLogValue((string) ($this->loadRefundRequest($facts['refund_no'])['status'] ?? ''));
            $this->log(
                'info',
                $this->logPrefix($provider) . ' 幂等跳过（已终态）: refund_no=' . $refundNo . ' status=' . $localStatus
            );
        } elseif ($outcome === 'notify_missing') {
            $this->log('warning', $this->logPrefix($provider) . ' 结算时退款记录已删除: refund_no=' . $refundNo);
        } elseif (in_array($outcome, ['conflict', 'reconciliation_required'], true)) {
            $this->log('warning', $this->logPrefix($provider) . ' 退款待核对: refund_no=' . $refundNo);
        } elseif ($facts['succeeded']) {
            $this->log('info', $this->logPrefix($provider) . ' 退款成功: refund_no=' . $refundNo);
        } else {
            $this->log('warning', $this->logPrefix($provider) . ' 退款异常: status=' . $status . ', no=' . $refundNo);
        }
    }

    /** @param array<string,mixed> $payload */
    public function failed(
        string $provider,
        Throwable $error,
        string $rawBody = '',
        array $payload = []
    ): RefundNotifySettlementResult {
        $this->assertProvider($provider);
        $this->log('error',
            '[RefundNotifySettlement][' . $provider . '] ' . $error->getMessage()
        );

        $scope = $provider . '_refund';
        $temporary = NotifyFailureClassifier::isTemporary($error);
        if ($temporary) {
            $this->recordTemporaryFailure($scope);
        }
        $shouldBreak = $this->shouldBreak($scope);
        if ($temporary && $shouldBreak) {
            $this->recordStopRetryAudit($scope, $scope, $error, $rawBody, $payload);
        }

        return new RefundNotifySettlementResult(
            false,
            $temporary ? 'temporary_failure' : 'terminal_failure',
            '处理失败'
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    protected function normalizeFacts(string $provider, array $payload): array
    {
        if ($provider === self::PROVIDER_ALIPAY) {
            $tradeStatus = (string) ($payload['trade_status'] ?? '');
            $refundFee = $payload['refund_fee'] ?? null;
            $amountFen = 0;
            if ($refundFee !== null && is_numeric($refundFee)) {
                $amountFen = (int) round((float) $refundFee * 100);
            }
            return [
                'refund_no' => trim((string) ($payload['out_biz_no'] ?? ($payload['out_request_no'] ?? ''))),
                'out_trade_no' => trim((string) ($payload['out_trade_no'] ?? '')),
                'transaction_id' => trim((string) ($payload['trade_no'] ?? '')),
                'amount_fen' => $amountFen,
                'succeeded' => $tradeStatus === 'TRADE_SUCCESS'
                    || trim((string) ($payload['gmt_refund'] ?? '')) !== '',
                'failure_message' => 'trade_status=' . $tradeStatus,
                'provider_status' => $tradeStatus,
                'provider_refund_id' => trim((string) ($payload['refund_id'] ?? '')),
            ];
        }

        $refundFee = $payload['settlement_refund_fee'] ?? ($payload['refund_fee'] ?? null);
        $wechatAmounts = array_intersect_key($payload, array_flip(['refund_fee', 'settlement_refund_fee', 'total_fee']));
        $amountFen = null;
        if ($refundFee !== null && is_numeric($refundFee)) {
            $amountFen = (int) $refundFee;
        }
        return [
            'refund_no' => trim((string) ($payload['out_refund_no'] ?? '')),
            'out_trade_no' => trim((string) ($payload['out_trade_no'] ?? '')),
            'transaction_id' => trim((string) ($payload['transaction_id'] ?? '')),
            'amount_fen' => $amountFen,
            'wechat_amounts' => $wechatAmounts,
            'succeeded' => (string) ($payload['refund_status'] ?? '') === 'SUCCESS',
            'failure_message' => 'refund_status=' . (string) ($payload['refund_status'] ?? ''),
            'provider_status' => (string) ($payload['refund_status'] ?? ''),
            'provider_refund_id' => trim((string) ($payload['refund_id'] ?? '')),
        ];
    }

    private function assertProvider(string $provider): void
    {
        if (!in_array($provider, [self::PROVIDER_WECHAT, self::PROVIDER_ALIPAY], true)) {
            throw new InvalidArgumentException('Unsupported refund notify provider: ' . $provider);
        }
    }

    private function logPrefix(string $provider): string
    {
        return $provider === self::PROVIDER_WECHAT
            ? '[notifyWechatRefund]'
            : '[notifyAlipayRefund]';
    }

    private function safeLogValue(string $value): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim($value));
        return substr((string) $sanitized, 0, 128);
    }

    protected function log(string $level, string $message): void
    {
        $logger = Logger::channel('refund');
        if ($level === 'error') {
            $logger->error($message);
        } elseif ($level === 'warning') {
            $logger->warning($message);
        } else {
            $logger->info($message);
        }
    }

    protected function recordTemporaryFailure(string $scope): void
    {
        $this->circuitBreaker()->recordTemporaryError($scope);
    }

    protected function shouldBreak(string $scope): bool
    {
        return $this->circuitBreaker()->shouldBreak($scope);
    }

    /** @param array<string,mixed> $payload */
    protected function recordStopRetryAudit(
        string $scope,
        string $gateway,
        Throwable $error,
        string $rawBody,
        array $payload
    ): void {
        (new NotifyStopRetryAudit())->record($scope, $gateway, $error, $rawBody, $payload);
    }

    private function circuitBreaker(): NotifyCircuitBreaker
    {
        return $this->breaker ??= new NotifyCircuitBreaker();
    }


    /** @param array<string,mixed> $refund */
    protected function settleManagedRefund(
        array $refund,
        string $refundNo,
        bool $succeeded,
        string $providerRefundId
    ): array {
        return (new ManagedRefundExecution(Database::getInstance()))->settleFromNotify(
            $refund,
            $refundNo,
            $succeeded,
            $providerRefundId
        );
    }

    /** @return array<string,mixed>|null */
    protected function loadManagedRefund(string $refundNo): ?array
    {
        $row = Database::getInstance()->getRowStrict(
            'SELECT ' . self::MANAGED_REFUND_COLUMNS . ', d.payment_intent_id AS delivery_payment_intent_id, d.current_version, d.status AS delivery_status, '
            . 'i.out_trade_no AS intent_out_trade_no, i.channel AS intent_channel, i.amount AS intent_amount, '
            . 'i.provider_transaction_id AS intent_transaction_id, i.payment_confirmed_at '
            . 'FROM wx_pet_delivery_refunds r '
            . 'INNER JOIN wx_pet_deliveries d ON d.id = r.delivery_id '
            . 'INNER JOIN wx_payment_intents i ON i.id = r.payment_intent_id '
            . 'WHERE r.refund_no = ? LIMIT 1',
            [$refundNo]
        );
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $refund @param array<string,mixed> $facts */
    private function managedContextMatches(array $refund, string $provider, array $facts): bool
    {
        $channel = (string) ($refund['payment_channel'] ?? '');
        $expectedProvider = $channel === 'wechat' ? self::PROVIDER_WECHAT : self::PROVIDER_ALIPAY;
        $expectedAmountFen = (int) round((float) ($refund['refund_amount'] ?? 0) * 100);
        if (!$this->amountsMatch($facts, $expectedAmountFen, $expectedAmountFen)) {
            return false;
        }
        return in_array((string) ($refund['status'] ?? ''), ['approved', 'retry_pending', 'refunding', 'reconciliation_required', 'completed'], true)
            && $expectedProvider === $provider
            && trim((string) ($refund['refund_no'] ?? '')) !== ''
            && hash_equals((string) $refund['refund_no'], (string) $facts['refund_no'])
            && trim((string) ($refund['out_trade_no'] ?? '')) !== ''
            && hash_equals((string) $refund['out_trade_no'], (string) $facts['out_trade_no'])
            && trim((string) ($refund['provider_transaction_id'] ?? '')) !== ''
            && hash_equals((string) $refund['provider_transaction_id'], (string) $facts['transaction_id'])
            && (int) ($refund['delivery_payment_intent_id'] ?? 0) === (int) ($refund['payment_intent_id'] ?? 0)
            && trim((string) ($refund['intent_out_trade_no'] ?? '')) !== ''
            && hash_equals((string) $refund['out_trade_no'], (string) $refund['intent_out_trade_no'])
            && trim((string) ($refund['intent_transaction_id'] ?? '')) !== ''
            && hash_equals((string) $refund['provider_transaction_id'], (string) $refund['intent_transaction_id'])
            && (int) round((float) ($refund['intent_amount'] ?? 0) * 100) === $expectedAmountFen
            && trim((string) ($refund['payment_confirmed_at'] ?? '')) !== '';
    }

    /** @return array<string,mixed>|null */
    protected function loadRefundRequest(string $refundNo): ?array
    {
        return (new RefundRequestRepository(Database::getInstance()))
            ->findNotifyPayloadByRefundNo($refundNo);
    }

    /** @param array<string,mixed> $refund */
    protected function completeRefund(
        array $refund,
        string $refundNo,
        bool $succeeded,
        string $failureMessage
    ): RefundExecutionResult {
        return (new RefundExecutionService(Database::getInstance()))->completeFromNotify(
            new RefundIntent(
                RefundIntent::NOTIFY_COMPLETE,
                (int) $refund['id'],
                $refund,
                $refundNo,
                (float) ($refund['refund_amount'] ?? 0),
                ['voucher_id' => (int) $refund['voucher_id']]
            ),
            $succeeded,
            $failureMessage
        );
    }

    /**
     * @param array<string,mixed> $refund
     * @param array<string,mixed> $facts
     */
    private function contextMatches(array $refund, array $facts): bool
    {
        $expectedOrder = trim((string) ($refund['out_trade_no'] ?? ''));
        $expectedTransaction = trim((string) ($refund['wx_transaction_id'] ?? ''));
        $expectedAmountFen = (int) round((float) ($refund['refund_amount'] ?? 0) * 100);

        return $expectedOrder !== ''
            && $facts['out_trade_no'] !== ''
            && hash_equals($expectedOrder, $facts['out_trade_no'])
            && $expectedTransaction !== ''
            && $facts['transaction_id'] !== ''
            && hash_equals($expectedTransaction, $facts['transaction_id'])
            && $this->amountsMatch($facts, $expectedAmountFen, (int) round((float) ($refund['price'] ?? 0) * 100));
    }

    private function amountsMatch(array $facts, int $refundFen, int $totalFen): bool
    {
        if ($refundFen <= 0 || $facts['amount_fen'] !== $refundFen) {
            return false;
        }
        if (!isset($facts['wechat_amounts'])) {
            return true;
        }
        $amounts = $facts['wechat_amounts'];
        if (!isset($amounts['refund_fee'])) {
            return false;
        }
        foreach ($amounts as $field => $amount) {
            $expected = $field === 'total_fee' ? $totalFen : $refundFen;
            if ($expected <= 0 || (!is_int($amount) && !is_string($amount)) || (string) $amount !== (string) $expected) {
                return false;
            }
        }
        return true;
    }
}

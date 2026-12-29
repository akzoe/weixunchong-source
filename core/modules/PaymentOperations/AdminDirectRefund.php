<?php

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/RefundExecutionService.php';
require_once __DIR__ . '/RefundOutcomeGuidance.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';

/**
 * Owns one complete Admin direct-refund journey.
 */
final class AdminDirectRefund
{
    private Database $db;
    private RefundExecutionService $executionService;

    public function __construct(Database $db, ?RefundExecutionService $executionService = null)
    {
        $this->db = $db;
        $this->executionService = $executionService ?? new RefundExecutionService($db);
    }

    private function withActionOutcome(array $result, int $id): array
    {
        if (($result['success'] ?? false) !== true) return $result;
        $nextState = (string) ($result['next_state'] ?? (isset($result['amount']) ? 'refunded' : 'refunding'));
        $result['outcome'] = (string) ($result['outcome'] ?? ($nextState === 'refunded' ? 'completed' : 'processing'));
        $result['next_state'] = $nextState;
        $result['audit_ref'] = (string) ($result['audit_ref'] ?? ('voucher:' . $id));
        $result['funds_effect'] = (string) ($result['funds_effect'] ?? ($nextState === 'refunded'
            ? '退款已完成，资金状态已更新'
            : '退款已提交，资金结果处理中'));
        $result['recommended_next_action'] = (string) ($result['recommended_next_action'] ?? ($nextState === 'refunded'
            ? '继续处理当前筛选中的下一条订单'
            : '刷新核对退款状态，不要重复发起退款'));
        return $result;
    }

    /**
     * 直接退款核心逻辑：软锁建退款单（phase A 事务）+ 调网关并按 outcome 归类（phase B/C）。
     *
     * 从 refund() 抽出，便于在 IP/二次密码/限流之外独立验证退款语义。
     * @return array{success:bool, message:string, refund_no?:string, amount?:mixed}
     */
    public function refund(int $id, string $adminUser): array
    {
        $db = $this->db;
        $refundRequestId = 0;
        $refundNo = '';
        $isAlipay = false;
        $order = [];

        try {
            $db->beginTransaction();

            $order = $this->lockVoucherForRefund($id);
            if (!$order) {
                return $this->rollbackWithFailure($db, '订单不存在或已删除，请刷新列表后重新选择');
            }

            $channel = (string) ($order['payment_channel'] ?? '');
            if (!in_array($channel, ['alipay', 'wechat'], true)) {
                return $this->rollbackWithFailure($db, '不支持的退款支付渠道，请人工核对');
            }
            $isAlipay = $channel === 'alipay';
            if (($reason = $this->refundOrderRejectionReason($order, $isAlipay)) !== null) {
                return $this->rollbackWithFailure($db, $reason);
            }

            $blocking = $this->blockingRefundOutcome((int) $order['id']);
            if ($blocking !== null) {
                $db->rollback();
                return $blocking;
            }

            $refundNo = $this->resolveRefundNo($order);
            $refundRequestId = $this->insertRefundRequest($order, $refundNo, $adminUser);
            $this->attachRefundMarker($id, $order, $refundNo);

            $db->commit();
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollback();
            }
            Logger::channel('refund')->error('[Admin][AdminDirectRefund::refund phaseA] ID:' . $id . ', Error: ' . $e->getMessage());
            return ['success' => false, 'message' => '退款记录创建失败，请稍后重试'];
        }

        return $this->withActionOutcome(
            $this->dispatchDirectRefund($id, $order, $refundNo, $isAlipay, $refundRequestId),
            $id
        );
    }

    /**
     * 软锁阶段 1：行锁读取待退款卡券。
     * @return array<string,mixed>|null
     */
    private function lockVoucherForRefund(int $id): ?array
    {
        return (new VoucherRepository($this->db))->lockAdminRefundVoucherById($id);
    }

    /**
     * 退款前置校验：返回首个拒绝文案，全部通过返回 null。
     * 支付宝缺 wx_transaction_id 允许放行（探针），但 out_trade_no 必填。
     * @param array<string,mixed> $order
     */
    private function refundOrderRejectionReason(array $order, bool $isAlipay): ?string
    {
        if (!in_array($order['status'], ['pending', 'expired'], true)) {
            return '当前状态不能直接退款，请刷新列表并前往退款审核核对';
        }
        if (empty($order['wx_transaction_id']) && !$isAlipay) {
            return '缺少微信支付交易号，不能退款；请先核对支付记录';
        }
        if (empty($order['price']) || floatval($order['price']) <= 0) {
            return '退款金额无效，请核对订单金额后再处理';
        }
        if ($isAlipay && empty($order['out_trade_no'])) {
            return '缺少支付宝商户订单号，不能退款；请先核对支付记录';
        }
        return null;
    }

    /**
     * 软锁阶段 2：已存在生效/失败退款单的分流结果（FOR UPDATE 行锁；不回滚，事务由调用方收尾）。
     * @return array<string,mixed>|null
     */
    private function blockingRefundOutcome(int $voucherId): ?array
    {
        $existingRefund = $this->db->getRowStrict(
            "SELECT id, refund_no, status, last_error, dispatch_token FROM wx_refund_requests
                                WHERE voucher_id = ?
                                    AND (status IN ('approved', 'refunding', 'completed')
                                             OR (status = 'failed' AND refund_no IS NOT NULL AND refund_no <> ''))
              ORDER BY id DESC LIMIT 1 FOR UPDATE",
            [$voucherId]
        );
        if (!$existingRefund) {
            return null;
        }
        $existingStatus = (string) ($existingRefund['status'] ?? '');
        $lastError = (string) ($existingRefund['last_error'] ?? '');
        $hasPendingDispatch = trim((string) ($existingRefund['dispatch_token'] ?? '')) !== ''
            || strpos($lastError, RefundExecutionService::DISPATCH_PENDING_MARKER) !== false;
        if (strpos($lastError, RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
            $externalSuccess = $this->externalSuccessOutcome($lastError, (string) ($existingRefund['refund_no'] ?? ''));
            if ($externalSuccess['verified'] || !$hasPendingDispatch) {
                return [
                    'success' => false,
                    'message' => $externalSuccess['message'],
                    'outcome' => 'external_success_evidence_locked',
                    'next_state' => 'manual-review',
                    'audit_ref' => 'voucher:' . $voucherId,
                    'refund_no' => $existingRefund['refund_no'] ?? '',
                    'funds_effect' => $externalSuccess['funds_effect'],
                    'recommended_next_action' => $externalSuccess['recommended_next_action'],
                ];
            }
        }
        if ($hasPendingDispatch) {
            return [
                'success' => false,
                'message' => '退款渠道结果尚未确认，已停止重复发起，请人工核对',
                'outcome' => 'dispatch_outcome_unknown',
                'next_state' => 'manual-review',
                'audit_ref' => 'voucher:' . $voucherId,
                'refund_no' => $existingRefund['refund_no'] ?? '',
                'funds_effect' => '退款渠道结果未知，资金状态待人工核对',
                'recommended_next_action' => '已停止渠道自动重派；请按退款号人工核对支付平台结果与审计日志',
            ];
        }
        if ($existingStatus === 'completed') {
            return [
                'success' => true,
                'message' => '退款已完成，无需重复处理',
                'outcome' => 'completed',
                'next_state' => 'refunded',
                'refund_no' => $existingRefund['refund_no'] ?? '',
                'funds_effect' => '退款已完成，资金状态已更新',
                'recommended_next_action' => '继续处理当前筛选中的下一条订单',
            ];
        }
        return [
            'success' => $existingStatus !== 'failed',
            'message' => $existingStatus === 'failed'
                ? '该订单已有失败退款单，请在退款审核中按原退款单处理'
                : '退款请求已存在，后台任务将继续处理',
            'outcome' => $existingStatus === 'failed' ? 'failed' : 'processing',
            'next_state' => $existingStatus === 'failed' ? 'failed' : 'processing',
            'refund_no' => $existingRefund['refund_no'] ?? '',
            'funds_effect' => $existingStatus === 'failed'
                ? '退款未完成，资金状态需人工核对'
                : '退款请求已存在，资金状态处理中',
            'recommended_next_action' => $existingStatus === 'failed'
                ? '前往退款审核按原退款单处理，不要新建退款'
                : '查看退款审核状态，不要重复发起退款',
        ];
    }

    /** @return array{message:string, funds_effect:string, recommended_next_action:string, verified:bool} */
    private function externalSuccessOutcome(string $lastError, string $refundNo): array
    {
        $fields = [];
        foreach (['refund_no', 'channel', 'completion', 'source'] as $field) {
            if (preg_match('/\\b' . $field . '=([^\\s]+)/', $lastError, $match)) {
                $fields[$field] = (string) $match[1];
            }
        }
        $channel = (string) ($fields['channel'] ?? '');
        $completion = (string) ($fields['completion'] ?? '');
        $source = (string) ($fields['source'] ?? '');
        if ($completion === '' && in_array($channel, ['alipay', 'wechat'], true)) {
            $completion = ($channel === 'alipay' || ($channel === 'wechat' && $source === 'notify'))
                ? 'completed'
                : 'submitted';
        }
        $valid = (string) ($fields['refund_no'] ?? '') === $refundNo
            && (($channel === 'alipay' && $completion === 'completed')
                || ($channel === 'wechat' && $completion === 'submitted')
                || ($channel === 'wechat' && $completion === 'completed' && $source === 'notify'));
        if (!$valid) {
            return [
                'message' => '退款外部状态无法确认，已停止重派，请人工核对',
                'funds_effect' => '退款结果未知，资金状态待人工核对',
                'recommended_next_action' => '已停止渠道重派；请按退款号人工核对支付平台结果与审计日志',
                'verified' => false,
            ];
        }
        if ($completion === 'submitted') {
            return [
                'message' => '退款已获渠道受理证据，不能再次发起退款，等待后台同步',
                'funds_effect' => '渠道已受理退款，资金结果处理中，本地状态待后台同步',
                'recommended_next_action' => '已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入',
                'verified' => true,
            ];
        }
        return [
            'message' => '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
            'funds_effect' => '支付平台退款成功，本地状态待后台收尾',
            'recommended_next_action' => '已停止渠道重派；后台将自动完成本地收尾，仅持续失败或出现告警时人工介入',
            'verified' => true,
        ];
    }
    /**
     * 复用卡券上已有退款号，缺失则生成新号。
     * @param array<string,mixed> $order
     */
    private function resolveRefundNo(array $order): string
    {
        $refundNo = trim((string) ($order['wx_refund_id'] ?? ''));
        return $refundNo !== '' ? $refundNo : VoucherService::generateRefundNumber();
    }

    /**
     * 软锁阶段 3a：插入 approved 退款单（cron 延迟 60s 补偿）。
     * @param array<string,mixed> $order
     */
    private function insertRefundRequest(array $order, string $refundNo, string $adminUser): int
    {
        $now = date('Y-m-d H:i:s');
        $cronDeferUntil = date('Y-m-d H:i:s', time() + 60);

        $refundRequestId = (int) $this->db->insert('wx_refund_requests', [
            'voucher_id'    => (int) $order['id'],
            'voucher_code'  => $order['voucher_code'],
            'user_openid'   => (string) ($order['user_openid'] ?? ''),
            'user_phone'    => $order['user_phone'] ?? null,
            'refund_reason' => '管理员直接退款',
            'refund_amount' => $order['price'],
            'status'        => 'approved',
            'admin_note'    => '订单页直接退款',
            'approved_by'   => $adminUser,
            'approved_at'   => $now,
            'refund_no'     => $refundNo,
            'retry_count'   => 0,
            'next_retry_at' => $cronDeferUntil,
        ]);
        if ($refundRequestId <= 0) {
            throw new RuntimeException('Refund request insert failed');
        }
        return $refundRequestId;
    }

    /**
     * 软锁阶段 3b：把退款号写回卡券；attach 失败时按幂等重核（并发已写入同号视为成功）。
     * @param array<string,mixed> $order
     */
    private function attachRefundMarker(int $id, array $order, string $refundNo): void
    {
        $affected = (new VoucherRepository($this->db))->attachFields(
            (int) $id,
            (string) $order['status'],
            ['wx_refund_id' => $refundNo]
        );
        if ($affected === 1) {
            return;
        }
        $marker = $this->db->getRowStrict('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ? FOR UPDATE', [(int) $id]);
        $markerAlreadyAttached = $marker
            && (string) ($marker['status'] ?? '') === (string) $order['status']
            && (string) ($marker['wx_refund_id'] ?? '') === $refundNo;
        if (!$markerAlreadyAttached) {
            throw new RuntimeException('Voucher refund marker attach failed');
        }
    }

    /**
     * Phase B/C：调用退款网关并把 RefundExecutionResult 的 outcome 翻成订单页 JSON 语义。
     * @return array{success:bool, message:string, refund_no?:string, amount?:mixed}
     */
    private function dispatchDirectRefund(int $id, array $order, string $refundNo, bool $isAlipay, int $refundRequestId): array
    {
        $execution = $this->executionService->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            $refundRequestId,
            $order,
            $refundNo,
            (float) $order['price'],
            ['voucher_id' => (int) $id]
        ));

        $outcome = $execution->outcome();
        $handler = $this->getRefundOutcomeHandler($outcome);
        
        return $handler($execution, $id, $order, $refundNo, $isAlipay);
    }

    private function getRefundOutcomeHandler(string $outcome): callable
    {
        return function ($execution, $id, $order, $refundNo, $isAlipay) use ($outcome) {
            $guidance = RefundOutcomeGuidance::forOutcome(
                $outcome,
                $execution->message(),
                RefundOutcomeGuidance::SCOPE_DIRECT,
                $execution->terminal()
            );
            if ($guidance === null) {
                return ['success' => false, 'message' => '退款处理异常，请稍后重试'];
            }

            if ($guidance['audit_event'] !== '') {
                $line = 'ID:' . $id . ' CODE:' . $order['voucher_code'] . ' REFUND_NO:' . $refundNo;
                if ($guidance['audit_reason'] !== '') {
                    $line .= ' REASON:' . $guidance['audit_reason'];
                }
                if ($guidance['audit_outcome']) {
                    $line .= ' OUTCOME:' . $outcome;
                }
                if ($guidance['audit_channel']) {
                    $line .= ' CHANNEL:' . ($isAlipay ? 'alipay' : 'wechat');
                }
                if ($guidance['audit_amount']) {
                    $line .= ' AMOUNT:' . $order['price'];
                }
                AdminOpService::log($guidance['audit_event'], $line);
            }

            $result = [
                'success' => $guidance['success'],
                'message' => $guidance['message'],
                'outcome' => $guidance['outcome'],
                'next_state' => $guidance['next_state'],
            ];
            if ($guidance['has_audit_ref']) {
                $result['audit_ref'] = 'voucher:' . $id;
            }
            $result['refund_no'] = $refundNo;
            $result['funds_effect'] = $guidance['funds_effect'];
            $result['recommended_next_action'] = $guidance['recommended_next_action'];
            if ($guidance['amount_on_terminal'] && $execution->terminal()) {
                $result['amount'] = $order['price'];
            }
            return $result;
        };
    }

    /**
     * 软锁阶段校验失败：回滚事务并返回标准失败结构。
     * @return array{success:false, message:string}
     */
    private function rollbackWithFailure(Database $db, string $message): array
    {
        if ($db->inTransaction()) {
            $db->rollback();
        }
        return ['success' => false, 'message' => $message];
    }

}

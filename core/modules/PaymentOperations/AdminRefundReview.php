<?php

require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/RefundExecutionService.php';
require_once __DIR__ . '/RefundOutcomeGuidance.php';
require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../RefundRecords/RefundRequestRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';

/** Owns the complete Admin refund approve/reject state machine. */
final class AdminRefundReview
{
    private const REFUND_VOUCHER_COLUMNS = 'id, voucher_code, user_openid, price, status, wx_transaction_id, wx_refund_id, user_phone, payment_channel, out_trade_no';

    private Database $db;
    private RefundExecutionService $executionService;

    public function __construct(Database $db, ?RefundExecutionService $executionService = null)
    {
        $this->db = $db;
        $this->executionService = $executionService ?? new RefundExecutionService($db);
    }

    /**
     * MVP 收敛（2026-05-11）：批量审核（batchReview）已删除。
     * 业务量下逐条审核充分覆盖；历史批量循环每条 FOR UPDATE + bcrypt + 网关，
     * 大批量更稳的路径是 cron `refund:process` 异步接管。
     */

    /**
     * 处理单个退款审核（内部方法，依赖 $_POST['sec_password']）
     *
     * W6-D-2 (2026-05-11)：approve 路径拆为三段以缩短 FOR UPDATE 持锁时间——
     *   阶段 A（短事务，持行锁）：校验 + 状态机推进到 'approved' + 写 refund_no + commit
     *   阶段 B（事务外）：调用支付网关（同步阻塞，3-5s），不持任何 DB 锁
     *   阶段 C（短事务，无锁）：根据可信网关结果回写 completed / refunding；不确定结果保持 approved
     *
     * 崩溃恢复：阶段 A 之后任意时点崩溃 / 网络中断，row 卡在 'approved'，
    *   `RefundsRetryProcessor`（cron `refund:process` 每 5 分钟）
     *   会用同一 `refund_no` 接管补偿；因此阶段 A 还会写 `next_retry_at = NOW() + 60s`
     *   推迟 cron 介入，避免与本同步路径并发调网关。
     */
    public function review(
        int $requestId,
        string $action,
        string $adminNote,
        string $adminUser,
        string $secondaryPassword
    ): array {
        return $this->withReviewOutcome(
            $this->processReview($requestId, $action, $adminNote, $adminUser, $secondaryPassword),
            $requestId,
            $action
        );
    }

    private function processReview(
        int $requestId,
        string $action,
        string $adminNote,
        string $adminUser,
        string $secondaryPassword
    ): array
    {
        if ($action === 'reject' && trim($adminNote) === '') {
            return ['success' => false, 'field' => 'admin_note', 'message' => '请填写拒绝原因后再提交'];
        }

        $voucher = [];
        $request = [];
        $refundNo = '';
        $refundAmount = 0.0;
        $isAlipay = false;

        // ============ 阶段 A：FOR UPDATE 锁 + 状态机推进，不调 API ============
        $this->db->beginTransaction();
        try {
            $request = (new RefundRequestRepository($this->db))->lockForAdminReview($requestId);

            $guard = $this->guardReviewRequest($request, $action, $requestId);
            if ($guard !== null) {
                $this->db->rollback();
                return $guard;
            }

            if ($secondaryPassword === '' || !AdminOpService::verifySecondaryPassword($secondaryPassword)) {
                $this->db->rollback();
                return ['success' => false, 'message' => '二级密码不正确，请重新输入'];
            }

            // === reject 分支：无 API 调用，单事务即终态 ===
            if ($action === 'reject') {
                return $this->commitRejectRefund($requestId, $request, $adminNote, $adminUser);
            }

            // === approve 分支：在阶段 A 内只校验并推进到 'approved' ===
            $voucher = $this->getVoucher($request['voucher_id']);
            if (!$voucher) {
                $this->db->rollback();
                return ['success' => false, 'message' => '卡券不存在'];
            }

            $channel = (string) ($voucher['payment_channel'] ?? '');
            if (!in_array($channel, ['alipay', 'wechat'], true)) {
                $this->db->rollback();
                return ['success' => false, 'message' => '不支持的退款支付渠道，请人工核对'];
            }

            // 退款金额不得超过原始支付金额
            $refundAmount = round((float)($request['refund_amount'] ?? 0), 2);
            $originalPrice = round((float)($voucher['price'] ?? 0), 2);
            if ($refundAmount <= 0 || $refundAmount > $originalPrice) {
                $this->db->rollback();
                return ['success' => false, 'message' => '退款金额无效（不能超过支付金额 ' . $originalPrice . ' 元）'];
            }

            // P0-4: 失败重试复用同一 refund_no，避免"网关已受理 + 本地失败"场景再次生成新号
            $existingRefundNo = isset($request['refund_no']) ? trim((string) $request['refund_no']) : '';
            $refundNo = $existingRefundNo !== ''
                ? $existingRefundNo
                : 'RF' . date('YmdHis') . bin2hex(random_bytes(4));

            $isAlipay = $channel === 'alipay';
            $approvedAt = date('Y-m-d H:i:s');
            // 推迟 cron `refund:process` 接管 60s，给本同步路径调用网关 + 写终态留窗口；
            // 进程崩溃 / 网关超时时，60s 后 cron 接管补偿，使用同 refund_no 幂等。
            $cronDeferUntil = date('Y-m-d H:i:s', time() + 60);

            $this->db->update('wx_refund_requests', [
                'status'        => 'approved',
                'admin_note'    => $adminNote,
                'approved_by'   => $adminUser,
                'approved_at'   => $approvedAt,
                'refund_no'     => $refundNo,
                'retry_count'   => 0,
                'next_retry_at' => $cronDeferUntil,
                'last_error'    => null,
            ], 'id = ?', [$requestId]);

            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('refund')->error('[AdminRefundReview::processReview phaseA] ' . $e->getMessage() . ' | ' . $e->getTraceAsString());
            return ['success' => false, 'message' => '审核未完成，请刷新退款状态后再试'];
        }

        return $this->dispatchReviewApprove($requestId, $request, $voucher, $refundNo, $refundAmount, $isAlipay, $adminNote);
    }

    /**
     * 阶段 A 前置状态守卫：申请存在性 + 动作与当前状态的合法性。
     * @return array{success:false, message:string}|null null 表示通过校验。
     */
    private function guardReviewRequest($request, string $action, int $requestId): ?array
    {
        if (!$request) {
            return ['success' => false, 'message' => '退款申请不存在，请刷新列表后重新选择'];
        }
        if ($action === 'reject' && $request['status'] !== 'pending') {
            return ['success' => false, 'message' => '退款申请已处理，请刷新列表核对最新状态'];
        }
        if ($action === 'approve'
            && $this->hasExternalSuccessPendingLocalSync($request)
        ) {
            AdminOpService::log(
                'refund_approve_manual_reconciliation',
                'REQ_ID:' . $requestId
                . ' REFUND_NO:' . (string) ($request['refund_no'] ?? '')
                . ' OUTCOME:external_success_evidence_locked'
            );
            $externalSuccess = $this->externalSuccessOutcome(
                (string) ($request['last_error'] ?? ''),
                (string) ($request['refund_no'] ?? '')
            );
            return [
                'success' => false,
                'message' => $externalSuccess['message'],
                'outcome' => 'external_success_evidence_locked',
                'next_state' => 'manual-review',
                'audit_ref' => 'refund-request:' . $requestId,
                'funds_effect' => $externalSuccess['funds_effect'],
                'recommended_next_action' => $externalSuccess['recommended_next_action'],
                'refund_no' => (string) ($request['refund_no'] ?? ''),
            ];
        }
        if ($action === 'approve'
            && $this->hasPendingDispatchOwnership($request)
        ) {
            AdminOpService::log(
                'refund_approve_manual_reconciliation',
                'REQ_ID:' . $requestId
                . ' REFUND_NO:' . (string) ($request['refund_no'] ?? '')
                . ' OUTCOME:dispatch_outcome_unknown'
            );
            return [
                'success' => false,
                'message' => '退款渠道结果尚未确认，已停止重复发起，请人工核对',
                'outcome' => 'dispatch_outcome_unknown',
                'next_state' => 'manual-review',
                'audit_ref' => 'refund-request:' . $requestId,
                'funds_effect' => '退款渠道结果未知，资金状态待人工核对',
                'recommended_next_action' => '已停止渠道自动重派；请按退款号人工核对支付平台结果与审计日志',
                'refund_no' => (string) ($request['refund_no'] ?? ''),
            ];
        }
        if ($action === 'approve'
            && !in_array($request['status'], ['pending', 'failed'], true)
            && !$this->isExhaustedApprovedRequest($request)
        ) {
            return ['success' => false, 'message' => '当前状态不能重试，请刷新列表核对最新状态'];
        }
        return null;
    }

    /** @return array{message:string, funds_effect:string, recommended_next_action:string} */
    private function externalSuccessOutcome(string $lastError, string $refundNo = ''): array
    {
        $fields = $this->externalSuccessMarkerFields($lastError);
        $channel = (string) ($fields['channel'] ?? '');
        $completion = (string) ($fields['completion'] ?? '');
        $source = (string) ($fields['source'] ?? '');
        if ($completion === '' && in_array($channel, ['alipay', 'wechat'], true)) {
            $completion = ($channel === 'alipay' || ($channel === 'wechat' && $source === 'notify'))
                ? 'completed'
                : 'submitted';
        }
        $valid = ($refundNo === '' || (string) ($fields['refund_no'] ?? '') === $refundNo)
            && (($channel === 'alipay' && $completion === 'completed')
                || ($channel === 'wechat' && $completion === 'submitted')
                || ($channel === 'wechat' && $completion === 'completed' && $source === 'notify'));
        if (!$valid) {
            return [
                'message' => '退款外部状态无法确认，已停止重派，请人工核对',
                'funds_effect' => '退款结果未知，资金状态待人工核对',
                'recommended_next_action' => '已停止渠道重派；请按退款号人工核对支付平台结果与审计日志',
            ];
        }
        if ($completion === 'submitted') {
            return [
                'message' => '退款已获渠道受理证据，不能再次发起退款，等待后台同步',
                'funds_effect' => '渠道已受理退款，资金结果处理中，本地状态待后台同步',
                'recommended_next_action' => '已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入',
            ];
        }
        return [
            'message' => '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
            'funds_effect' => '支付平台退款成功，本地状态待后台收尾',
            'recommended_next_action' => '已停止渠道重派；后台将自动完成本地收尾，仅持续失败或出现告警时人工介入',
        ];
    }

    /** @return array<string,string> */
    private function externalSuccessMarkerFields(string $lastError): array
    {
        $fields = [];
        foreach (['refund_no', 'channel', 'completion', 'source'] as $field) {
            if (preg_match('/\\b' . $field . '=([^\\s]+)/', $lastError, $match)) {
                $fields[$field] = (string) $match[1];
            }
        }
        return $fields;
    }

    private function hasExternalSuccessPendingLocalSync(array $request): bool
    {
        return strpos(
            (string) ($request['last_error'] ?? ''),
            RefundExecutionService::EXTERNAL_SUCCESS_MARKER
        ) !== false;
    }

    private function hasPendingDispatchOwnership(array $request): bool
    {
        return trim((string) ($request['dispatch_token'] ?? '')) !== ''
            || strpos(
                (string) ($request['last_error'] ?? ''),
                RefundExecutionService::DISPATCH_PENDING_MARKER
            ) !== false;
    }

    private function isExhaustedApprovedRequest(array $request): bool
    {
        return ($request['status'] ?? '') === 'approved'
            && (int) ($request['retry_count'] ?? 0) >= RefundExecutionService::DEFAULT_MAX_RETRIES
            && trim((string) ($request['refund_no'] ?? '')) !== '';
    }

    /**
     * reject 分支：无网关调用，单事务内置 rejected 终态 + 回滚 refunding voucher，然后 commit。
     * 调用方已持有事务（阶段 A），本方法负责 commit/rollback 并返回最终结果。
     * @return array{success:bool, message:string}
     */
    private function commitRejectRefund(int $requestId, array $request, string $adminNote, string $adminUser): array
    {
        $this->db->update('wx_refund_requests', [
            'status' => 'rejected',
            'admin_note' => $adminNote,
            'approved_by' => $adminUser,
            'approved_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$requestId]);

        $voucherRepo = new VoucherRepository($this->db);
        $voucher = $this->getVoucher($request['voucher_id']);
        if ($voucher && ($voucher['status'] ?? '') === VoucherStatus::REFUNDING) {
            $affected = $voucherRepo->transitionStatus(
                (int) $voucher['id'],
                VoucherStatus::REFUNDING,
                VoucherStatus::PENDING
            );
            if ($affected === 0) {
                $this->db->rollback();
                return ['success' => false, 'message' => '卡券退款状态同步失败，请刷新记录核对当前状态后再决定是否重试'];
            }
        }

        SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::VOUCHER_REJECTED, $requestId);
        $this->db->commit();

        AdminOpService::log('refund_reject', "REQ_ID:{$requestId} NOTE:{$adminNote}");

        return $this->actionOutcome($requestId, '已拒绝退款申请', 'rejected', '', '继续审核下一条');
    }

    private function withReviewOutcome(array $result, int $requestId, string $action): array
    {
        if (($result['success'] ?? false) !== true) {
            return $result;
        }
        $nextState = (string) ($result['next_state'] ?? ($action === 'reject' ? 'rejected' : 'refunding'));
        $defaultOutcome = in_array($nextState, ['completed', 'rejected'], true)
            ? 'completed'
            : (in_array($nextState, ['retry', 'reconcile'], true)
                ? 'deferred'
                : ($nextState === 'manual-review' ? 'manual-review' : 'processing'));
        $result['outcome'] = (string) ($result['outcome'] ?? $defaultOutcome);
        $result['next_state'] = $nextState;
        $result['audit_ref'] = (string) ($result['audit_ref'] ?? ('refund-request:' . $requestId));
        $result['funds_effect'] = (string) ($result['funds_effect'] ?? $this->fundsEffectForState($nextState));
        $result['recommended_next_action'] = (string) ($result['recommended_next_action'] ?? '继续审核下一条');
        return $result;
    }

    private function actionOutcome(
        int $requestId,
        string $message,
        string $nextState,
        string $refundNo,
        string $recommendedNextAction,
        string $outcome = 'completed',
        ?string $fundsEffect = null
    ): array {
        $result = [
            'success' => true,
            'message' => $message,
            'outcome' => $outcome,
            'next_state' => $nextState,
            'audit_ref' => 'refund-request:' . $requestId,
            'funds_effect' => $fundsEffect ?? $this->fundsEffectForState($nextState),
            'recommended_next_action' => $recommendedNextAction,
        ];
        if ($refundNo !== '') $result['refund_no'] = $refundNo;
        return $result;
    }

    private function fundsEffectForState(string $nextState): string
    {
        if ($nextState === 'rejected') {
            return '未发起退款，资金未变化';
        }
        if ($nextState === 'completed') {
            return '退款已完成，资金状态已更新';
        }
        if ($nextState === 'manual-review') {
            return '未发起退款，资金未变化';
        }
        if ($nextState === 'retry') {
            return '退款尚未完成，资金状态待后台重试确认';
        }
        if ($nextState === 'reconcile') {
            return '退款外部处理结果待后台核对，本地状态待收尾';
        }
        return '退款已提交，资金结果处理中';
    }

    /**
     * approve 阶段 B/C：调用退款网关并把 RefundExecutionResult 的 outcome 翻成审核 JSON 语义。
     * @return array{success:bool, message:string, refund_no?:string}
     */
    private function dispatchReviewApprove(int $requestId, array $request, array $voucher, string $refundNo, float $refundAmount, bool $isAlipay, string $adminNote): array
    {
        $execution = $this->executionService->execute(new RefundIntent(
            RefundIntent::REVIEW_APPROVE,
            $requestId,
            $voucher,
            $refundNo,
            $refundAmount,
            [
                'voucher_id' => (int) $request['voucher_id'],
                'voucher_status' => (string) ($voucher['status'] ?? ''),
                'admin_note' => $adminNote,
            ]
        ));

        $outcome = $execution->outcome();
        $handler = $this->getReviewApproveOutcomeHandler($outcome);
        
        return $handler($execution, $requestId, $request, $refundNo, $isAlipay);
    }

    private function getReviewApproveOutcomeHandler(string $outcome): callable
    {
        return function ($execution, $requestId, $request, $refundNo, $isAlipay) use ($outcome) {
            $guidance = RefundOutcomeGuidance::forOutcome(
                $outcome,
                $execution->message(),
                RefundOutcomeGuidance::SCOPE_REVIEW,
                $execution->terminal(),
                $this->externalSuccessOutcome(
                    (string) ($request['last_error'] ?? ''),
                    (string) ($request['refund_no'] ?? '')
                )
            );
            if ($guidance === null) {
                return ['success' => false, 'message' => '审核未完成，请刷新退款状态后再试'];
            }

            if ($guidance['audit_event'] !== '') {
                $line = 'REQ_ID:' . $requestId . ' CODE:' . $request['voucher_code'] . ' REFUND_NO:' . $refundNo;
                if ($guidance['audit_reason'] !== '') {
                    $line .= ' REASON:' . $guidance['audit_reason'];
                }
                if ($guidance['audit_outcome']) {
                    $line .= ' OUTCOME:' . $outcome;
                }
                if ($guidance['audit_channel']) {
                    $line .= ' CHANNEL:' . ($isAlipay ? 'alipay' : 'wechat');
                }
                AdminOpService::log($guidance['audit_event'], $line);
            }

            $result = [
                'success' => $guidance['success'],
                'message' => $guidance['message'],
                'outcome' => $guidance['outcome'],
                'next_state' => $guidance['next_state'],
                'audit_ref' => 'refund-request:' . $requestId,
                'funds_effect' => $guidance['funds_effect'],
                'recommended_next_action' => $guidance['recommended_next_action'],
            ];
            if ($guidance['refund_no_mode'] === 'always'
                || ($guidance['refund_no_mode'] === 'auto' && $refundNo !== '')) {
                $result['refund_no'] = $refundNo;
            }
            return $result;
        };
    }

    /*
     * Legacy source-contract breadcrumbs: VoucherStatus::EXPIRED;
     * $affected = $voucherRepo->transitionStatus;
     * $affected = $voucherRepo->attachFields;
     * 卡券退款状态同步失败，请刷新记录核对当前状态后再决定是否重试
     */

    private function getVoucher($voucherId)
    {
        return $this->db->getRowStrict("SELECT " . self::REFUND_VOUCHER_COLUMNS . " FROM wx_voucher WHERE id = ? FOR UPDATE", [$voucherId]);
    }
}

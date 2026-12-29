<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/AdminCompensation.php';
require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../PaymentOperations/RefundExecutionService.php';
require_once __DIR__ . '/../PaymentOperations/RefundOutcomeGuidance.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';

/**
 * Owns Admin compensation candidate selection and batch refund execution.
 */
final class AdminCompensationRefunds
{
    private const REFUND_BATCH_MAX_SIZE = 10;
    private const REFUND_AMOUNT_FALLBACK_MAX = 999999.99;
    private const REFUNDABLE_PAYMENT_CONDITION = "((BINARY payment_channel = 'alipay' AND out_trade_no IS NOT NULL AND out_trade_no <> '') OR (BINARY payment_channel = 'wechat' AND wx_transaction_id IS NOT NULL AND wx_transaction_id <> '') OR payment_channel IS NULL OR BINARY payment_channel NOT IN ('alipay', 'wechat'))";
    private const REFUND_VOUCHER_COLUMNS = 'id, voucher_code, user_openid, price, status, wx_transaction_id, wx_refund_id, user_phone, payment_channel, out_trade_no';

    private Database $db;
    private RefundExecutionService $executionService;

    public function __construct(Database $db, ?RefundExecutionService $executionService = null)
    {
        $this->db = $db;
        $this->executionService = $executionService ?? new RefundExecutionService($db);
    }

    /**
     * @param array<string,mixed> $aggregate
     * @return array{candidates:array<int,array<string,mixed>>,scope:array<string,mixed>}
     */
    public function plan(array $aggregate): array
    {
        $candidates = $this->loadRefundCandidates();
        return [
            'candidates' => $candidates,
            'scope' => $this->refundExecutionScope($aggregate, $candidates),
        ];
    }

    /** @return array{status:int,payload:array<string,mixed>} */
    public function review(array $aggregate = []): array
    {
        try {
            $aggregate = $aggregate ?: $this->loadAggregate();
            $plan = $this->plan($aggregate);
            $proof = AdminOpService::issueAuthorizationProof('compensation_execute');
            $snapshot = AdminCompensation::confirmableSnapshot($plan['candidates']);

            return $this->response(200, [
                'success' => true,
                'stats' => [
                    'pending_refund' => $this->stat($aggregate, 'pending'),
                    'expired_retry' => $this->stat($aggregate, 'expired'),
                    'today_refunded' => $this->stat($aggregate, 'today'),
                ],
                'execution_scope' => array_merge(
                    $plan['scope'],
                    $snapshot,
                    ['authorization_proof' => $proof['proof'], 'authorization_expires_at' => $proof['expires_at']]
                ),
            ]);
        } catch (Throwable $error) {
            Logger::channel('admin')->error('[AdminCompensationRefunds::review] ' . $error->getMessage());
            return $this->response(500, ['success' => false, 'message' => '查询失败，请稍后重试']);
        }
    }

    /** @return array{status:int,payload:array<string,mixed>} */
    public function executeConfirmed(string $scopeToken, string $adminUser): array
    {
        try {
            $candidates = $this->plan([])['candidates'];
            $scope = AdminCompensation::verifySnapshot($scopeToken, $candidates);
            if (!$scope['valid']) {
                AdminOpService::log('compensation_scope_rejected', 'REASON:' . $scope['reason']);
                return $this->response(409, [
                    'success' => false,
                    'message' => '资金补偿范围已变化，未执行任何资金操作',
                    'outcome' => 'scope_drift',
                    'next_state' => 'confirmation_required',
                    'audit_ref' => 'operation:compensation_scope_rejected',
                    'funds_effect' => '未调用退款渠道，资金未变化',
                    'recommended_next_action' => '刷新退款统计，重新核对候选与金额后确认',
                ]);
            }

            if ($candidates === []) {
                return $this->response(200, array_merge([
                    'success' => true,
                    'message' => '没有需要退款的卡券',
                    'stats' => $this->emptyStats(),
                    'details' => [],
                ], $this->outcome('empty', '检查退款审核队列')));
            }

            $results = $this->execute($candidates, $adminUser);
            Logger::channel('admin')->info(sprintf(
                '[AdminCompensationRefunds] processed=%d success=%d failed=%d admin=%s',
                $results['total'],
                $results['success'],
                $results['failed'],
                $adminUser
            ));
            $attention = $results['failed'] > 0;

            return $this->response(200, array_merge([
                'success' => true,
                'message' => '退款任务执行完成',
                'stats' => $results,
                'details' => $results['details'],
            ], $this->outcome(
                $attention ? 'attention_required' : 'completed',
                $attention ? '前往审计日志核对失败记录' : '检查退款审核队列'
            )));
        } catch (Throwable $error) {
            Logger::channel('admin')->error('[AdminCompensationRefunds::executeConfirmed] ' . $error->getMessage());
            return $this->response(500, [
                'success' => false,
                'message' => '退款执行失败，请查看日志',
                'stats' => $this->emptyStats(),
                'details' => [],
                'outcome' => 'failed',
                'next_state' => 'unknown',
                'audit_ref' => 'operation:manual_refund',
                'funds_effect' => '资金结果未确认，请勿立即重复执行',
                'recommended_next_action' => '刷新退款统计并查看审计日志，确认是否已有后台任务接管',
            ]);
        }
    }

    /** @return array<string,mixed> */
    private function loadAggregate(): array
    {
        return $this->db->getRow(
            "SELECT
                SUM(CASE WHEN status = 'pending' AND expire_time < NOW() AND " . self::REFUNDABLE_PAYMENT_CONDITION . " THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN status = 'pending' AND expire_time < NOW() AND " . self::REFUNDABLE_PAYMENT_CONDITION . " THEN price ELSE 0 END) AS pending_amount,
                SUM(CASE WHEN status = 'expired' AND " . self::REFUNDABLE_PAYMENT_CONDITION . " THEN 1 ELSE 0 END) AS expired_count,
                SUM(CASE WHEN status = 'expired' AND " . self::REFUNDABLE_PAYMENT_CONDITION . " THEN price ELSE 0 END) AS expired_amount,
                SUM(CASE WHEN status = 'refunded' AND DATE(refund_time) = CURDATE() THEN 1 ELSE 0 END) AS today_count,
                SUM(CASE WHEN status = 'refunded' AND DATE(refund_time) = CURDATE() THEN price ELSE 0 END) AS today_amount
             FROM wx_voucher"
        ) ?: [];
    }

    /** @return array{count:int,amount:float} */
    private function stat(array $aggregate, string $prefix): array
    {
        return [
            'count' => (int) ($aggregate[$prefix . '_count'] ?? 0),
            'amount' => (float) ($aggregate[$prefix . '_amount'] ?? 0),
        ];
    }

    /** @return array<string,mixed> */
    private function outcome(string $nextState, string $recommendedNextAction): array
    {
        $fundsEffect = $nextState === 'empty'
            ? '未发生资金变化'
            : ($nextState === 'completed' ? '批次已执行，逐笔资金结果见下方' : '部分资金结果待复核');
        return [
            'outcome' => 'completed',
            'next_state' => $nextState,
            'audit_ref' => 'operation:manual_retry_refund',
            'funds_effect' => $fundsEffect,
            'recommended_next_action' => $recommendedNextAction,
        ];
    }

    /** @return array{total:int,success:int,failed:int,skipped:int,details:array} */
    private function emptyStats(): array
    {
        return ['total' => 0, 'success' => 0, 'failed' => 0, 'skipped' => 0, 'details' => []];
    }

    /** @return array{status:int,payload:array<string,mixed>} */
    private function response(int $status, array $payload): array
    {
        return ['status' => $status, 'payload' => $payload];
    }

    /** @return array<int,array<string,mixed>> */
    private function loadRefundCandidates(): array
    {
        // 未知渠道每轮只占一个可见槽位；按持久 id 轮转，避免同一条坏历史记录
        // 永久遮蔽后续待人工核对的记录，同时已知渠道仍保留九个补偿槽位。
        $canonicalRows = $this->loadRefundCandidatesForChannels(
            "BINARY payment_channel IN ('alipay', 'wechat')",
            self::REFUND_BATCH_MAX_SIZE - 1
        );
        $unknownRows = $this->loadUnknownRefundCandidates(1);

        if ($unknownRows === [] && count($canonicalRows) < self::REFUND_BATCH_MAX_SIZE) {
            $canonicalRows = array_merge($canonicalRows, $this->loadRefundCandidatesForChannels(
                "BINARY payment_channel IN ('alipay', 'wechat')",
                self::REFUND_BATCH_MAX_SIZE - count($canonicalRows),
                count($canonicalRows)
            ));
        }

        return array_merge($canonicalRows, $unknownRows);
    }

    /** @return array<int,array<string,mixed>> */
    private function loadUnknownRefundCandidates(int $limit, int $offset = 0): array
    {
        if ($limit <= 0) {
            return [];
        }

        $rows = $this->db->getAllStrict(
            "SELECT " . self::REFUND_VOUCHER_COLUMNS . " FROM wx_voucher
             LEFT JOIN wx_refund_channel_quarantines quarantine ON quarantine.voucher_id = wx_voucher.id
             WHERE wx_voucher.status = ?
             AND " . self::REFUNDABLE_PAYMENT_CONDITION . "
             AND (wx_voucher.payment_channel IS NULL OR BINARY wx_voucher.payment_channel NOT IN ('alipay', 'wechat'))
             AND NOT EXISTS (
                 SELECT 1 FROM wx_refund_requests active_refund
                  WHERE active_refund.voucher_id = wx_voucher.id
                    AND active_refund.status IN ('pending', 'approved', 'refunding')
             )
             ORDER BY
                 (quarantine.voucher_id IS NOT NULL) ASC,
                 quarantine.last_selected_at ASC,
                 wx_voucher.id ASC
             LIMIT " . $limit . " OFFSET " . $offset,
            ['expired']
        );
        if (!is_array($rows)) {
            throw new RuntimeException('unknown refund candidate query returned no result');
        }
        return $rows;
    }

    /** @return array<int,array<string,mixed>> */
    private function loadRefundCandidatesForChannels(string $channelCondition, int $limit, int $offset = 0): array
    {
        $rows = $this->db->getAllStrict(
            "SELECT " . self::REFUND_VOUCHER_COLUMNS . " FROM wx_voucher
             WHERE status = ?
             AND " . self::REFUNDABLE_PAYMENT_CONDITION . "
             AND " . $channelCondition . "
             AND NOT EXISTS (
                 SELECT 1 FROM wx_refund_requests active_refund
                  WHERE active_refund.voucher_id = wx_voucher.id
                    AND active_refund.status IN ('pending', 'approved', 'refunding')
             )
             ORDER BY expire_time ASC, id ASC
             LIMIT " . $limit . " OFFSET " . $offset,
            ['expired']
        );
        if (!is_array($rows)) {
            throw new RuntimeException('refund candidate query returned no result');
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $aggregate
     * @param array<int,array<string,mixed>> $candidates
     * @return array<string,mixed>
     */
    private function refundExecutionScope(array $aggregate, array $candidates): array
    {
        $selectedAmountCents = 0;
        $voucherCodes = [];
        foreach ($candidates as $candidate) {
            $selectedAmountCents += (int) round(((float) ($candidate['price'] ?? 0)) * 100);
            $voucherCodes[] = (string) ($candidate['voucher_code'] ?? '');
        }

        return [
            'status' => 'expired',
            'batch_limit' => self::REFUND_BATCH_MAX_SIZE,
            'eligible_count' => (int) ($aggregate['expired_count'] ?? 0),
            'eligible_amount' => (float) ($aggregate['expired_amount'] ?? 0),
            'selected_count' => count($candidates),
            'selected_amount' => round($selectedAmountCents / 100, 2),
            'voucher_codes' => $voucherCodes,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    private function execute(array $vouchers, string $adminUser): array
    {
        $stats = ['total' => count($vouchers), 'success' => 0, 'failed' => 0, 'skipped' => 0, 'total_amount' => 0, 'details' => []];
        $reservedBatchAmount = 0.0;

        foreach ($vouchers as $voucher) {
            $reservation = $this->reserveVoucherForRefund($voucher, $reservedBatchAmount, $adminUser);
            if ($reservation['detail'] !== null) {
                $stats['details'][] = $reservation['detail'];
            }
            if ($reservation['outcome'] !== 'reserved') {
                if ($reservation['failed']) {
                    $stats['failed']++;
                } else {
                    $stats['skipped']++;
                }
                continue;
            }

            $reservedBatchAmount = $reservation['reservedBatchAmount'];
            $this->dispatchReservedRefund($stats, $reservation['context'], $voucher);
        }

        return $stats;
    }

    /**
     * Phase A（软锁）：FOR UPDATE 锁卡券、状态/金额校验、状态机转移、写 approved 死信行，全部在一个事务内完成。
     *
     * @return array{outcome:string, failed:bool, detail:?array, reservedBatchAmount:float, context:?array}
     *   outcome=reserved 时 context 携带 currentVoucher/refundNo/refundRequestId/refundAmountYuan/isAlipay 供 phase B/C 使用。
     */
    private function reserveVoucherForRefund(array $voucher, float $reservedBatchAmount, string $adminUser): array
    {
        $this->db->beginTransaction();

        try {
            $currentVoucher = (new VoucherRepository($this->db))->lockAdminRefundVoucherById((int) $voucher['id']);

            if (!$currentVoucher || !in_array($currentVoucher['status'], ['pending', 'expired'], true)) {
                $this->db->rollback();
                return $this->reservationSkipped($voucher, '状态已变更', $reservedBatchAmount);
            }

            $channel = (string) ($currentVoucher['payment_channel'] ?? '');
            if (!in_array($channel, ['alipay', 'wechat'], true)) {
                $this->recordRefundChannelQuarantine($currentVoucher);
                $this->db->commit();
                return $this->reservationFailed($voucher, '不支持的退款支付渠道，请人工核对', $reservedBatchAmount);
            }
            $isAlipay = $channel === 'alipay';
            $existingRefundNo = trim((string)($currentVoucher['wx_refund_id'] ?? ''));
            $refundNo = $existingRefundNo !== ''
                ? $existingRefundNo
                : 'RF' . date('YmdHis') . bin2hex(random_bytes(4));

            $activeRefund = $this->db->getRowStrict(
                "SELECT id, refund_no, status FROM wx_refund_requests
                  WHERE voucher_id = ? AND status IN ('approved', 'refunding')
                  ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [(int) $voucher['id']]
            );
            if ($activeRefund) {
                $this->db->commit();
                return $this->reservationSkipped($voucher, '退款已在处理中', $reservedBatchAmount, $activeRefund['refund_no'] ?? '');
            }

            $terminalSameRefund = $this->db->getRowStrict(
                "SELECT id, status FROM wx_refund_requests
                  WHERE voucher_id = ? AND refund_no = ? AND status IN ('failed', 'completed')
                  ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [(int) $voucher['id'], $refundNo]
            );
            if ($terminalSameRefund && (string)($terminalSameRefund['status'] ?? '') === 'completed') {
                $this->db->rollback();
                return $this->reservationFailed($voucher, '退款记录已完成但卡券未同步，请人工核对', $reservedBatchAmount);
            }

            $refundAmountYuan = round((float)($currentVoucher['price'] ?? 0), 2);
            $amountError = $this->validateRefundAmount($refundAmountYuan, $reservedBatchAmount);
            if ($amountError !== null) {
                $this->db->rollback();
                return $this->reservationFailed($voucher, $amountError, $reservedBatchAmount);
            }

            $this->markVoucherExpiredForRefund($voucher, $currentVoucher, $refundNo);
            $refundRequestId = $this->writeApprovedRefundRecord($voucher, $currentVoucher, $refundNo, $refundAmountYuan, $adminUser, $terminalSameRefund);

            $this->db->commit();

            return [
                'outcome'             => 'reserved',
                'failed'              => false,
                'detail'              => null,
                'reservedBatchAmount' => round($reservedBatchAmount + $refundAmountYuan, 2),
                'context'             => [
                    'currentVoucher'  => $currentVoucher,
                    'refundNo'        => $refundNo,
                    'refundRequestId' => $refundRequestId,
                    'refundAmountYuan' => $refundAmountYuan,
                    'isAlipay'        => $isAlipay,
                ],
            ];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('refund')->error('[AdminCompensationRefunds::execute phaseA] code=' . ($voucher['voucher_code'] ?? '?') . ' err=' . $e->getMessage());
            return $this->reservationFailed($voucher, '退款处理异常，请查看日志', $reservedBatchAmount);
        }
    }

    /**
     * 持久记录错误渠道：它是人工复核证据，不属于退款状态机。
     *
     * 调用方已锁定 voucher 并位于事务内；不写 wx_refund_requests，
     * 不修改 voucher 状态、退款号或权益。
     */
    private function recordRefundChannelQuarantine(array $voucher): void
    {
        $voucherId = (int) ($voucher['id'] ?? 0);
        if ($voucherId <= 0) {
            throw new RuntimeException('unsupported refund channel voucher id missing');
        }

        $now = date('Y-m-d H:i:s');
        $channel = (string) ($voucher['payment_channel'] ?? '');
        $existing = $this->db->getRowStrict(
            'SELECT seen_count FROM wx_refund_channel_quarantines WHERE voucher_id = ? FOR UPDATE',
            [$voucherId]
        );
        $payload = [
            'detected_channel' => $channel === '' ? null : $channel,
            'reason' => 'unsupported_refund_channel',
            'last_seen_at' => $now,
            'last_selected_at' => $now,
        ];

        if (!$existing) {
            $this->db->insert('wx_refund_channel_quarantines', $payload + [
                'voucher_id' => $voucherId,
                'first_seen_at' => $now,
                'seen_count' => 1,
                'review_status' => 'pending',
            ]);
            return;
        }

        $payload['seen_count'] = max(1, (int) ($existing['seen_count'] ?? 0)) + 1;
        $this->db->update(
            'wx_refund_channel_quarantines',
            $payload,
            'voucher_id = ?',
            [$voucherId]
        );
    }

    /**
     * 软锁阶段「跳过」结果：不计入 failed。可选携带 refund_no（用于「退款已在处理中」）。
     */
    private function reservationSkipped(array $voucher, string $message, float $reservedBatchAmount, ?string $refundNo = null): array
    {
        $detail = [
            'voucher_code' => $voucher['voucher_code'],
            'status'       => 'skipped',
            'message'      => $message,
            'next_step'    => $refundNo !== null && trim($refundNo) !== ''
                ? '后台继续处理；请按退款号复核后再决定是否重试'
                : '刷新退款统计并核对当前卡券状态',
        ];
        if ($refundNo !== null && trim($refundNo) !== '') {
            $detail['refund_no'] = $refundNo;
        }

        return ['outcome' => 'skipped', 'failed' => false, 'detail' => $detail, 'reservedBatchAmount' => $reservedBatchAmount, 'context' => null];
    }

    /**
     * 软锁阶段「失败」结果：计入 failed。
     */
    private function reservationFailed(array $voucher, string $message, float $reservedBatchAmount): array
    {
        return [
            'outcome'             => 'failed',
            'failed'              => true,
            'detail'              => [
                'voucher_code' => $voucher['voucher_code'],
                'status'       => 'error',
                'message'      => $message,
                'next_step'    => '查看审计日志并核对卡券状态；确认状态后再重试',
            ],
            'reservedBatchAmount' => $reservedBatchAmount,
            'context'             => null,
        ];
    }

    /**
     * 状态机转移：pending → expired（走 transitionStatus + 写 wx_refund_id），
     * expired → expired（重试场景，仅补写 wx_refund_id，幂等校验既有值匹配）。
     */
    private function markVoucherExpiredForRefund(array $voucher, array $currentVoucher, string $refundNo): void
    {
        $voucherRepo = new VoucherRepository($this->db);
        if (($currentVoucher['status'] ?? '') === VoucherStatus::PENDING) {
            $affected = $voucherRepo->transitionStatus(
                (int) $voucher['id'],
                VoucherStatus::PENDING,
                VoucherStatus::EXPIRED,
                ['wx_refund_id' => $refundNo]
            );
            if ($affected !== 1) {
                throw new RuntimeException('voucher expire transition failed during system batch');
            }
            return;
        }

        $affected = $voucherRepo->attachFields(
            (int) $voucher['id'],
            VoucherStatus::EXPIRED,
            ['wx_refund_id' => $refundNo]
        );
        if ($affected !== 1) {
            $this->assertVoucherFieldsMatch(
                (int) $voucher['id'],
                VoucherStatus::EXPIRED,
                ['wx_refund_id' => $refundNo],
                'voucher refund marker attach failed during system batch'
            );
        }
    }

    /**
     * W7-1 PAY-A02: 退出软锁事务前写一条 wx_refund_requests 死信行（status='approved'，
     * retry_count=0，next_retry_at=NOW()+60s）。phase B/C 失败时 refund:process cron
     * 会用同一 refund_no 幂等接管，确保用户钱不会丢。terminal 同号行复用其 id。
     */
    private function writeApprovedRefundRecord(array $voucher, array $currentVoucher, string $refundNo, float $refundAmountYuan, string $adminUser, ?array $terminalSameRefund): int
    {
        $refundPayload = [
            'voucher_id'    => $voucher['id'],
            'voucher_code'  => $voucher['voucher_code'],
            'user_openid'   => $currentVoucher['user_openid'] ?? null,
            'user_phone'    => $currentVoucher['user_phone'] ?? null,
            'refund_reason' => 'admin_batch_refund',
            'refund_amount' => $refundAmountYuan,
            'status'        => 'approved',
            'admin_note'    => 'system batch refund',
            'approved_by'   => $adminUser,
            'approved_at'   => date('Y-m-d H:i:s'),
            'refund_no'     => $refundNo,
            'retry_count'   => 0,
            'next_retry_at' => date('Y-m-d H:i:s', time() + 60),
            'last_error'    => null,
        ];

        if ($terminalSameRefund) {
            $refundRequestId = (int) $terminalSameRefund['id'];
            $affected = $this->db->update('wx_refund_requests', $refundPayload, 'id = ?', [$refundRequestId]);
            if ($affected !== 1) {
                throw new RuntimeException('refund request reuse update failed during system batch');
            }
            return $refundRequestId;
        }

        $refundRequestId = (int) $this->db->insert('wx_refund_requests', $refundPayload);
        if ($refundRequestId <= 0) {
            throw new RuntimeException('refund request insert failed during system batch');
        }
        return $refundRequestId;
    }

    /**
     * Phase B/C（事务外）：调用退款网关并按 outcome 归类统计（success/skipped/failed/error）。
     * 直接更新 $stats（success/failed/total_amount/details）。
     */
    private function dispatchReservedRefund(array &$stats, array $context, array $voucher): void
    {
        $currentVoucher = $context['currentVoucher'];
        $refundNo = $context['refundNo'];
        $refundAmountYuan = $context['refundAmountYuan'];
        $isAlipay = $context['isAlipay'];

        try {
            $execution = $this->executionService->execute(new RefundIntent(
                RefundIntent::BATCH_REFUND,
                $context['refundRequestId'],
                $currentVoucher,
                $refundNo,
                $refundAmountYuan,
                [
                    'voucher_id' => (int) $voucher['id'],
                    'voucher_status' => VoucherStatus::EXPIRED,
                ]
            ));
        } catch (Exception $e) {
            Logger::channel('refund')->error('[AdminCompensationRefunds::execute execution] code=' . ($voucher['voucher_code'] ?? '?') . ' err=' . $e->getMessage());
            $stats['failed']++;
            $stats['details'][] = [
                'voucher_code' => $voucher['voucher_code'],
                'status'       => 'deferred',
                'message'      => '退款处理异常，请查看日志',
                'refund_no'    => $refundNo,
                'next_step'    => '后台继续处理；请按退款号复核后再决定是否重试',
            ];
            return;
        }

        $guidance = RefundOutcomeGuidance::forBatchOutcome(
            $execution->outcome(),
            $execution->message(),
            $execution->terminal(),
            $execution->deferred()
        );
        if ($guidance === null) {
            Logger::channel('refund')->error('[AdminCompensationRefunds::execute phaseC] code=' . ($voucher['voucher_code'] ?? '?') . ' outcome=' . $execution->outcome() . ' msg=' . $execution->message());
            $stats['failed']++;
            $stats['details'][] = [
                'voucher_code' => $voucher['voucher_code'],
                'status'       => 'error',
                'message'      => '退款处理异常，请查看日志',
                'refund_no'    => $refundNo,
                'next_step'    => '查看审计日志并核对卡券状态；确认状态后再重试',
            ];
            return;
        }

        if ($guidance['audit_event'] !== '') {
            $line = 'VOUCHER:' . ($voucher['voucher_code'] ?? '?')
                . ' REFUND_NO:' . $refundNo;
            if ($guidance['audit_outcome']) {
                $line .= ' OUTCOME:' . $execution->outcome();
            }
            if ($guidance['audit_amount']) {
                $line .= ' AMOUNT:' . number_format($refundAmountYuan, 2, '.', '');
            }
            if ($guidance['audit_channel']) {
                $line .= ' CHANNEL:' . ($isAlipay ? 'alipay' : 'wechat');
            }
            AdminOpService::log($guidance['audit_event'], $line);
        }

        $stats[$guidance['stats']]++;
        if ($guidance['stats'] === 'success') {
            $stats['total_amount'] += $refundAmountYuan;
        }

        $detail = [
            'voucher_code' => $voucher['voucher_code'],
            'status'       => $guidance['detail_status'],
        ];
        if ($guidance['amount']) {
            $detail['amount'] = $refundAmountYuan;
        }
        $detail['refund_no'] = $refundNo;
        $detail['message'] = $guidance['message'];
        if ($guidance['funds_effect'] !== null) {
            $detail['funds_effect'] = $guidance['funds_effect'];
        }
        $detail['next_step'] = $guidance['next_step'];
        $stats['details'][] = $detail;
    }

    private function validateRefundAmount(float $amount, float $reservedBatchAmount = 0.0): ?string
    {
        if ($amount <= 0 || is_nan($amount) || is_infinite($amount)) {
            return '退款金额无效';
        }

        $singleMax = $this->refundSingleMaxAmount();
        if ($amount > $singleMax) {
            return '退款金额超过单笔上限';
        }

        if (round($reservedBatchAmount + $amount, 2) > $this->refundBatchMaxAmount()) {
            return '退款金额超过批量上限';
        }

        return null;
    }

    private function refundSingleMaxAmount(): float
    {
        $max = 0.0;
        foreach (ConfigLoader::getPlans() as $plan) {
            $price = round((float)($plan['price'] ?? 0), 2);
            if ($price > $max) {
                $max = $price;
            }
        }
        return $max > 0 ? $max : self::REFUND_AMOUNT_FALLBACK_MAX;
    }

    private function refundBatchMaxAmount(): float
    {
        return round($this->refundSingleMaxAmount() * self::REFUND_BATCH_MAX_SIZE, 2);
    }

    private function assertVoucherFieldsMatch(int $voucherId, string $expectedStatus, array $expectedFields, string $message): void
    {
        $columns = ['status'];
        foreach (array_keys($expectedFields) as $column) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', (string) $column)) {
                throw new RuntimeException($message);
            }
            $columns[] = '`' . $column . '`';
        }

        $row = $this->db->getRowStrict('SELECT ' . implode(', ', $columns) . ' FROM wx_voucher WHERE id = ? FOR UPDATE', [$voucherId]);
        RefundExecutionService::assertVoucherRowMatches($row ?: [], $expectedStatus, $expectedFields, $message);
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../PaymentOperations/ManagedRefundExecution.php';

/**
 * Owns managed delivery refund approval facts. It never creates vouchers or
 * legacy refund requests. Provider dispatch and settlement consume this ledger.
 */
final class PetMaterialRefund
{
    private const APPROVED = 'approved';

    private Database $db;
    private ManagedRefundExecution $execution;

    /** @var callable */
    private $dispatchApproved;

    public function __construct(
        ?Database $db = null,
        ?ManagedRefundExecution $execution = null,
        ?callable $dispatchApproved = null
    ) {
        $this->db = $db ?? Database::getInstance();
        $this->execution = $execution ?? new ManagedRefundExecution($this->db);
        $this->dispatchApproved = $dispatchApproved ?? function (int $refundId, string $refundNo): array {
            return $this->execution->dispatchApproved($refundId, $refundNo);
        };
    }

    /**
     * Creates exactly one approved full refund from a durable unable-to-deliver
     * decision and verified PaymentIntent evidence. No caller supplies an amount.
     *
     * @return array{kind:string,state?:string,message:string,refund_no?:string,audit_ref?:string}
     */
    public function approveAuthorizedCase(int $caseId, string $admin): array
    {
        if ($caseId <= 0 || trim($admin) === '') {
            return $this->invalid();
        }

        try {
            $this->db->beginTransaction();
            $case = $this->lockAuthorizedCase($caseId);
            if ($case === null) {
                return $this->rollBack($this->conflict('当前人工决定不能进入退款审核。'));
            }
            // 锁序与支付确认产线统一为 intent → delivery：先快照读取交付行
            // 上的支付意图引用，再按该顺序加锁；与回调确认事务交错时双方
            // 都先取意图行锁，不构成循环等待。
            $deliveryRef = $this->readDeliveryIntentRef($case);
            if ($deliveryRef === null) {
                return $this->rollBack($this->unavailable());
            }
            $intent = $this->lockVerifiedPaymentIntent($deliveryRef);
            if ($intent === null) {
                return $this->rollBack($this->conflict('缺少已核验的支付证据，不能发起退款。'));
            }
            $delivery = $this->lockManagedDelivery($case);
            if ($delivery === null
                || (int) $delivery['payment_intent_id'] !== (int) $intent['id']
                || (string) $delivery['out_trade_no'] !== (string) $intent['out_trade_no']) {
                return $this->rollBack($this->unavailable());
            }
            $existing = $this->lockExistingRefund((int) $intent['id']);
            if ($existing !== null) {
                return $this->rollBack($this->existingOutcome($existing));
            }

            $refundNo = $this->newRefundNo();
            $amount = number_format((float) $intent['amount'], 2, '.', '');
            $now = date('Y-m-d H:i:s');
            $id = (int) $this->db->insert('wx_pet_delivery_refunds', [
                'aftersales_case_id' => (int) $case['id'],
                'delivery_id' => (int) $delivery['id'],
                'version_number' => (int) $case['version_number'],
                'payment_intent_id' => (int) $intent['id'],
                'out_trade_no' => (string) $intent['out_trade_no'],
                'payment_channel' => $this->canonicalChannel((string) $intent['channel']),
                'provider_transaction_id' => (string) $intent['provider_transaction_id'],
                'refund_amount' => $amount,
                'refund_no' => $refundNo,
                'status' => self::APPROVED,
                'approved_by' => trim($admin),
                'approved_at' => $now,
                'retry_count' => 0,
                'next_retry_at' => date('Y-m-d H:i:s', time() + 60),
            ]);
            if ($id <= 0) {
                throw new RuntimeException('managed refund insert failed');
            }

            AdminOpService::log(
                'managed_refund_approved',
                'CASE:' . $caseId . ' DELIVERY:' . (int) $delivery['id'] . ' REFUND:' . $refundNo
            );
            $this->db->commit();

            $dispatch = $this->dispatchApproved;
            return $dispatch($id, $refundNo);
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            Logger::channel('refund')->error('[PetMaterialRefund::approveAuthorizedCase] ' . $error->getMessage());
            return $this->unavailable();
        }
    }

    public function recover(int $refundId, string $action, string $admin): array
    {
        if ($refundId <= 0 || trim($admin) === '' || !in_array($action, ['verify', 'retry_closure'], true)) {
            return $this->invalid();
        }
        $audit = 'managed_refund_' . $action;
        $target = 'REFUND_ID:' . $refundId;
        try {
            AdminOpService::log($audit, $target, $admin);
            $result = $action === 'verify'
                ? $this->execution->verifyWechat($refundId)
                : $this->execution->retryClosure($refundId);
            AdminOpService::log($audit . '_result', $target . ' STATE:' . $result['state'], $admin);
            return $result;
        } catch (Throwable $error) {
            Logger::channel('refund')->error('[PetMaterialRefund::recover] ' . $audit . ' ' . $target);
            return $this->unavailable();
        }
    }

    /** @return array{cases:array<int,array<string,mixed>>,pagination:array{page:int,page_size:int,total:int,total_pages:int}} */
    public function listForAdmin(string $status, int $page = 1, int $pageSize = 30): array
    {
        $statuses = ['all', 'attention', 'pending_approval', 'approved', 'retry_pending', 'refunding', 'reconciliation_required', 'failed_review', 'completed'];
        $status = in_array($status, $statuses, true) ? $status : 'pending_approval';
        $pageSize = min(100, max(1, $pageSize));
        $page = max(1, $page);
        $base = ' FROM wx_pet_delivery_aftersales a '
            . 'INNER JOIN wx_pet_deliveries d ON d.id = a.delivery_id '
            . 'INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = a.delivery_id AND v.version_number = a.version_number '
            . 'INNER JOIN wx_payment_intents i ON i.id = d.payment_intent_id AND i.out_trade_no = d.out_trade_no '
            . 'LEFT JOIN wx_pet_delivery_refunds r ON r.delivery_id = d.id AND r.payment_intent_id = i.id '
            . "WHERE a.status = 'resolved' AND a.resolution_code = 'unable_to_deliver' "
            . "AND a.decision_by IS NOT NULL AND a.decision_by <> '' "
            . "AND a.decision_at IS NOT NULL AND a.decision_note IS NOT NULL AND a.decision_note <> '' "
            . "AND d.owner_openid IS NOT NULL AND d.owner_openid <> '' "
            . "AND (r.id IS NULL OR r.aftersales_case_id = a.id) "
            . "AND (r.id IS NOT NULL OR d.status <> 'refunded') "
            . "AND (r.id IS NOT NULL OR i.status = 'matched') "
            . "AND i.provider_transaction_id IS NOT NULL AND i.provider_transaction_id <> '' "
            . 'AND i.payment_confirmed_at IS NOT NULL ';
        $filter = $status === 'all' ? '' : ($status === 'pending_approval' ? 'AND r.id IS NULL ' : 'AND r.status = ? ');
        $params = in_array($status, ['all', 'pending_approval'], true) ? [] : [$status];
        if ($status === 'attention') {
            $filter = 'AND ' . ManagedRefundExecution::ATTENTION_SQL . ' ';
            $params = [];
        }
        $totalRow = $this->db->getRowStrict('SELECT COUNT(*) AS total' . $base . $filter, $params);
        $total = is_array($totalRow) ? max(0, (int) ($totalRow['total'] ?? 0)) : 0;
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $totalPages);
        $rows = $this->db->getAllStrict(
            'SELECT r.id, a.id AS aftersales_case_id, d.id AS delivery_id, a.version_number, r.refund_no, '
            . 'r.refund_amount, r.status, r.approved_at, r.refund_time, i.amount AS candidate_amount, '
            . 'r.payment_channel, r.dispatch_started_at, r.provider_succeeded_at, r.retry_count, r.last_error, d.out_trade_no, v.snapshot_json'
            . $base . $filter . 'ORDER BY COALESCE(r.approved_at, a.decision_at) ASC, a.id ASC LIMIT ? OFFSET ?',
            array_merge($params, [$pageSize, ($page - 1) * $pageSize])
        );
        $refunds = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $refundStatus = (string) ($row['status'] ?? '');
            $snapshot = json_decode((string) ($row['snapshot_json'] ?? ''), true);
            $verify = ManagedRefundExecution::canVerifyWechat($row);
            $retryClosure = ManagedRefundExecution::canRetryClosure($row);
            $label = $this->labelForRefund($refundStatus);
            if ($verify) {
                $label = $refundStatus === 'refunding' || ($row['last_error'] ?? '') === ManagedRefundExecution::CALLBACK_TIMEOUT_ERROR
                    ? ManagedRefundExecution::CALLBACK_TIMEOUT_ERROR : '微信退款结果待查证';
            } elseif ($retryClosure) {
                $label = '渠道已退款，素材待关闭（自动重试已达上限）';
            }
            $refunds[] = [
                'id' => (int) ($row['id'] ?? 0),
                'case_id' => (int) ($row['aftersales_case_id'] ?? 0),
                'pet_name' => is_array($snapshot) ? trim((string) ($snapshot['pet_name'] ?? '')) : '',
                'order_tail' => substr((string) ($row['out_trade_no'] ?? ''), -6),
                'refund_no' => (string) ($row['refund_no'] ?? ''),
                'refund_amount' => (string) ($row['refund_amount'] ?? $row['candidate_amount'] ?? ''),
                'state' => $this->stateForRefund($refundStatus),
                'label' => $label,
                'can_verify' => $verify,
                'can_retry_closure' => $retryClosure,
                'can_approve' => $refundStatus === '',
                'approved_at' => (string) ($row['approved_at'] ?? ''),
                'refund_time' => (string) ($row['refund_time'] ?? ''),
            ];
        }
        return ['cases' => $refunds, 'pagination' => [
            'page' => $page, 'page_size' => $pageSize, 'total' => $total, 'total_pages' => $totalPages,
        ]];
    }

    /** @return array{kind:string,state?:string,label?:string,message?:string} */
    public function ownerProjection(int $deliveryId, int $versionNumber, string $openid): array
    {
        $row = $this->db->getRowStrict(
            'SELECT r.status FROM wx_pet_delivery_refunds r INNER JOIN wx_pet_deliveries d ON d.id = r.delivery_id '
            . 'WHERE r.delivery_id = ? AND d.current_version = ? AND d.owner_openid = ? LIMIT 1',
            [$deliveryId, $versionNumber, trim($openid)]
        );
        if (!is_array($row)) {
            return ['kind' => 'none'];
        }
        $status = (string) ($row['status'] ?? '');
        return [
            'kind' => 'refund',
            'state' => $this->stateForRefund($status),
            'label' => $this->labelForRefund($status),
            'message' => $this->messageForRefund($status),
        ];
    }

    private function stateForRefund(string $status): string
    {
        if ($status === '') {
            return 'PENDING_APPROVAL';
        }
        if ($status === 'completed') {
            return 'REFUNDED';
        }
        if (in_array($status, ['reconciliation_required', 'failed_review'], true)) {
            return 'REFUND_RECONCILING';
        }
        return 'REFUND_PROCESSING';
    }

    private function labelForRefund(string $status): string
    {
        if ($status === '') {
            return '待审核退款';
        }
        if ($status === 'completed') {
            return '退款已完成';
        }
        if (in_array($status, ['reconciliation_required', 'failed_review'], true)) {
            return '退款人工核对中';
        }
        return '退款处理中';
    }

    private function messageForRefund(string $status): string
    {
        if ($status === '') {
            return '退款正在等待管理员逐笔审核。';
        }
        if ($status === 'completed') {
            return '退款已完成，素材访问已关闭。';
        }
        if (in_array($status, ['reconciliation_required', 'failed_review'], true)) {
            return '退款正在人工核对，请勿重复操作。';
        }
        return '退款处理中，请勿重复操作。';
    }

    /** @return array<string,mixed>|null */
    private function lockAuthorizedCase(int $caseId): ?array
    {
        $row = $this->db->getRowStrict(
            "SELECT id, delivery_id, version_number, status, resolution_code, decision_by, decision_at, decision_note "
            . "FROM wx_pet_delivery_aftersales WHERE id = ? LIMIT 1 FOR UPDATE",
            [$caseId]
        );
        if (!is_array($row)
            || (string) ($row['status'] ?? '') !== 'resolved'
            || (string) ($row['resolution_code'] ?? '') !== 'unable_to_deliver'
            || trim((string) ($row['decision_by'] ?? '')) === ''
            || trim((string) ($row['decision_at'] ?? '')) === ''
            || trim((string) ($row['decision_note'] ?? '')) === '') {
            return null;
        }
        return $row;
    }

    /** @param array<string,mixed> $case @return array<string,mixed>|null */
    private function readDeliveryIntentRef(array $case): ?array
    {
        $row = $this->db->getRowStrict(
            "SELECT payment_intent_id, out_trade_no FROM wx_pet_deliveries "
            . "WHERE id = ? AND owner_openid IS NOT NULL AND owner_openid <> '' "
            . "AND status <> 'awaiting_payment' AND status <> 'refunded' LIMIT 1",
            [(int) $case['delivery_id']]
        );
        return is_array($row) && (int) ($row['payment_intent_id'] ?? 0) > 0 ? $row : null;
    }

    /** @param array<string,mixed> $case @return array<string,mixed>|null */
    private function lockManagedDelivery(array $case): ?array
    {
        $row = $this->db->getRowStrict(
            "SELECT id, payment_intent_id, out_trade_no, owner_openid, current_version, status FROM wx_pet_deliveries "
            . "WHERE id = ? AND owner_openid IS NOT NULL AND owner_openid <> '' "
            . "AND status <> 'awaiting_payment' AND status <> 'refunded' LIMIT 1 FOR UPDATE",
            [(int) $case['delivery_id']]
        );
        return is_array($row) && (int) ($row['payment_intent_id'] ?? 0) > 0 ? $row : null;
    }

    /** @param array<string,mixed> $delivery @return array<string,mixed>|null */
    private function lockVerifiedPaymentIntent(array $delivery): ?array
    {
        $row = $this->db->getRowStrict(
            "SELECT id, out_trade_no, channel, amount, status, provider_transaction_id, payment_confirmed_at "
            . "FROM wx_payment_intents WHERE id = ? AND out_trade_no = ? LIMIT 1 FOR UPDATE",
            [(int) $delivery['payment_intent_id'], (string) $delivery['out_trade_no']]
        );
        if (!is_array($row)
            || (string) ($row['status'] ?? '') !== 'matched'
            || !in_array($this->canonicalChannel((string) ($row['channel'] ?? '')), ['wechat', 'alipay'], true)
            || (float) ($row['amount'] ?? 0) <= 0
            || trim((string) ($row['provider_transaction_id'] ?? '')) === ''
            || trim((string) ($row['payment_confirmed_at'] ?? '')) === '') {
            return null;
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    private function lockExistingRefund(int $paymentIntentId): ?array
    {
        $row = $this->db->getRowStrict(
            'SELECT id, refund_no, status, dispatch_token, provider_succeeded_at FROM wx_pet_delivery_refunds '
            . 'WHERE payment_intent_id = ? LIMIT 1 FOR UPDATE',
            [$paymentIntentId]
        );
        return is_array($row) ? $row : null;
    }

    private function canonicalChannel(string $channel): string
    {
        if ($channel === 'alipay') {
            return 'alipay';
        }
        return strpos($channel, 'wechat_') === 0 ? 'wechat' : '';
    }

    private function newRefundNo(): string
    {
        return 'PMR' . date('YmdHis') . bin2hex(random_bytes(5));
    }

    /** @param array<string,mixed> $refund @return array{kind:string,state:string,message:string,refund_no:string} */
    private function existingOutcome(array $refund): array
    {
        $status = (string) ($refund['status'] ?? '');
        if ($status === 'completed') {
            return ['kind' => 'accepted', 'state' => 'REFUNDED', 'message' => '退款已完成，无需重复处理。', 'refund_no' => (string) $refund['refund_no']];
        }
        if (trim((string) ($refund['dispatch_token'] ?? '')) !== '' || $status === 'reconciliation_required') {
            return ['kind' => 'conflict', 'state' => 'REFUND_RECONCILING', 'message' => '退款正在人工核对，不能重复发起。', 'refund_no' => (string) $refund['refund_no']];
        }
        return ['kind' => 'accepted', 'state' => 'REFUND_PROCESSING', 'message' => '退款已在处理中，请勿重复发起。', 'refund_no' => (string) $refund['refund_no']];
    }

    /** @return array{kind:string,message:string} */
    private function invalid(): array
    {
        return ['kind' => 'invalid', 'message' => '退款审核请求无效。'];
    }

    /** @return array{kind:string,message:string} */
    private function unavailable(): array
    {
        return ['kind' => 'unavailable', 'message' => '退款暂时无法处理，请稍后核对。'];
    }

    /** @return array{kind:string,message:string} */
    private function conflict(string $message): array
    {
        return ['kind' => 'conflict', 'message' => $message];
    }

    private function rollBack(array $result): array
    {
        $this->db->rollBack();
        return $result;
    }

    private function rollbackQuietly(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}

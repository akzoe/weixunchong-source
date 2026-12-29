<?php

declare(strict_types=1);

require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../../OpaqueTokenCodec.php';

/**
 * Owns manual after-sales cases for managed pet-material deliveries.
 * It never creates vouchers, refunds, or payment-gateway work.
 */
final class PetMaterialAfterSales
{
    private const PENDING = 'pending';
    private const PROCESSING = 'processing';
    private const RESOLVED = 'resolved';

    private Database $db;
    private string $workspaceSecret;

    public function __construct(?Database $db = null, ?string $workspaceSecret = null)
    {
        $this->db = $db ?? Database::getInstance();
        $configured = trim((string) EnvConfig::get('PET_MATERIAL_AFTERSALES_SECRET', ''));
        if ($configured === '') {
            $configured = trim((string) EnvConfig::get('PET_MATERIAL_PUBLIC_ACTION_SECRET', ''));
        }
        if ($configured === '') {
            $configured = trim((string) EnvConfig::get('PET_MATERIAL_DOWNLOAD_SECRET', ''));
        }
        $this->workspaceSecret = trim((string) ($workspaceSecret ?? $configured));
    }

    public function issueWorkspaceToken(int $deliveryId, int $versionNumber): string
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || $this->workspaceSecret === '') {
            return '';
        }
        $payload = $deliveryId . '.' . $versionNumber . '.' . (time() + 1800);
        $token = OpaqueTokenCodec::seal($payload, $this->workspaceSecret);
        if ($token === '') {
            throw new RuntimeException('managed after-sales workspace is unavailable');
        }
        return $token;
    }

    /** @return array{delivery_id:int,version_number:int} */
    public function redeemWorkspaceToken(string $token): array
    {
        $payload = OpaqueTokenCodec::open($token, $this->workspaceSecret);
        $parts = $payload !== null ? explode('.', $payload) : [];
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])
            || !ctype_digit($parts[2]) || (int) $parts[2] < time()) {
            throw new RuntimeException('managed after-sales workspace is unavailable');
        }
        return ['delivery_id' => (int) $parts[0], 'version_number' => (int) $parts[1]];
    }

    /**
     * @return array{kind:string,state?:string,label?:string,message?:string,request_message?:string,requested_at?:string,resolved_at?:?string}
     */
    public function ownerProjection(int $deliveryId, int $versionNumber, string $openid): array
    {
        $delivery = $this->ownedDelivery($deliveryId, $versionNumber, $openid, false);
        if ($delivery === null) {
            return ['kind' => 'unavailable'];
        }
        $case = $this->db->getRowStrict(
            'SELECT status, request_message, user_message, requested_at, resolved_at FROM wx_pet_delivery_aftersales '
            . 'WHERE delivery_id = ? AND version_number = ? LIMIT 1',
            [$deliveryId, $versionNumber]
        );
        return is_array($case) ? $this->ownerCaseProjection($case) : ['kind' => 'none'];
    }

    /**
     * #479：验签 token + 属主成立后可核对的最小身份（宠物名 + 订单尾号）
     * 与回到本单素材工作区的安全入口。只读查询绑 owner_openid；不输出
     * 手机号、下载 token、openid 或完整订单号以外的任何主体字段。
     *
     * @return array{kind:string,pet_name?:string,order_tail?:string,order_url?:string}
     */
    public function ownerSubject(int $deliveryId, int $versionNumber, string $openid): array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
            return ['kind' => 'unavailable'];
        }
        $row = $this->db->getRowStrict(
            'SELECT d.out_trade_no, v.snapshot_json FROM wx_pet_deliveries d '
            . 'INNER JOIN wx_pet_delivery_versions v '
            . 'ON v.delivery_id = d.id AND v.version_number = d.current_version '
            . 'WHERE d.id = ? AND d.owner_openid = ? AND d.current_version = ? LIMIT 1',
            [$deliveryId, trim($openid), $versionNumber]
        );
        if (!is_array($row)) {
            return ['kind' => 'unavailable'];
        }
        $snapshot = json_decode((string) ($row['snapshot_json'] ?? ''), true);
        $outTradeNo = trim((string) ($row['out_trade_no'] ?? ''));
        return [
            'kind' => 'subject',
            'pet_name' => is_array($snapshot) ? trim((string) ($snapshot['pet_name'] ?? '')) : '',
            'order_tail' => substr($outTradeNo, -6),
            'order_url' => $outTradeNo !== ''
                ? '/app/order?n=' . rawurlencode($outTradeNo) . '#material-' . $deliveryId
                : '/app/orders',
        ];
    }

    /**
     * @return array{kind:string,state?:string,message:string}
     */
    public function submitForOwner(int $deliveryId, int $versionNumber, string $openid, string $requestMessage): array
    {
        $requestMessage = $this->sanitizeMessage($requestMessage);
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '' || $requestMessage === '') {
            return $this->invalidRequest();
        }

        try {
            $this->db->beginTransaction();
            (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($openid);
            $delivery = $this->ownedDelivery($deliveryId, $versionNumber, $openid, true);
            if ($delivery === null || (string) ($delivery['status'] ?? '') === 'awaiting_payment') {
                return $this->rollBack($this->unavailable());
            }
            $existing = $this->lockCase($deliveryId, $versionNumber);
            if ($existing !== null) {
                return $this->rollBack($this->caseOutcome($existing));
            }
            $caseId = $this->db->insert('wx_pet_delivery_aftersales', [
                'delivery_id' => $deliveryId,
                'version_number' => $versionNumber,
                'status' => self::PENDING,
                'request_message' => $requestMessage,
            ]);
            if ((int) $caseId <= 0) {
                throw new RuntimeException('managed after-sales case insert failed');
            }
            $this->db->commit();
            return [
                'kind' => 'accepted',
                'state' => 'APPLIED',
                'message' => '已提交，等待人工处理。',
            ];
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            Logger::channel('default')->warning('[PetMaterialAfterSales::submitForOwner] ' . $error->getMessage());
            return $this->unavailable();
        }
    }

    /**
     * @return array{kind:string,state?:string,message:string,audit_ref?:string}
     */
    public function claimForAdmin(int $caseId, string $admin): array
    {
        if ($caseId <= 0 || trim($admin) === '') {
            return $this->invalidRequest();
        }
        try {
            $this->db->beginTransaction();
            $case = $this->lockCaseById($caseId);
            if ($case === null) {
                return $this->rollBack($this->unavailable());
            }
            if ((string) $case['status'] !== self::PENDING) {
                return $this->rollBack($this->caseConflict($case));
            }
            $updated = $this->db->update(
                'wx_pet_delivery_aftersales',
                ['status' => self::PROCESSING, 'handled_by' => $admin, 'handled_at' => date('Y-m-d H:i:s')],
                'id = ? AND status = ?',
                [$caseId, self::PENDING]
            );
            if ($updated !== 1) {
                return $this->rollBack($this->caseConflict($case));
            }
            AdminOpService::log('managed_aftersales_claim', 'CASE:' . $caseId . ' DELIVERY:' . (int) $case['delivery_id']);
            $this->db->commit();
            return [
                'kind' => 'accepted',
                'state' => 'IN_PROCESS',
                'message' => '已接单，正在处理。',
                'audit_ref' => 'managed-aftersales:' . $caseId,
            ];
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            Logger::channel('admin')->error('[PetMaterialAfterSales::claimForAdmin] ' . $error->getMessage());
            return $this->unavailable();
        }
    }

    /**
     * Records one explicit, non-financial inability-to-deliver decision.
     * A separate managed refund approval must consume this durable fact later.
     *
     * @return array{kind:string,state?:string,message:string,audit_ref?:string}
     */
    public function authorizeUnavailableForAdmin(
        int $caseId,
        string $userMessage,
        string $decisionNote,
        string $admin
    ): array {
        $userMessage = $this->sanitizeMessage($userMessage);
        $decisionNote = $this->sanitizeMessage($decisionNote);
        if ($caseId <= 0 || trim($admin) === '' || $userMessage === '' || $decisionNote === '') {
            return $this->invalidRequest();
        }

        try {
            $this->db->beginTransaction();
            $case = $this->lockCaseById($caseId);
            if ($case === null) {
                return $this->rollBack($this->unavailable());
            }
            if ((string) $case['status'] !== self::PROCESSING) {
                return $this->rollBack($this->caseConflict($case));
            }
            $delivery = $this->managedDeliveryForDecision(
                (int) ($case['delivery_id'] ?? 0),
                (int) ($case['version_number'] ?? 0)
            );
            if ($delivery === null) {
                return $this->rollBack($this->unavailable());
            }
            $now = date('Y-m-d H:i:s');
            $updated = $this->db->update(
                'wx_pet_delivery_aftersales',
                [
                    'status' => self::RESOLVED,
                    'resolution_code' => 'unable_to_deliver',
                    'user_message' => $userMessage,
                    'decision_by' => $admin,
                    'decision_at' => $now,
                    'decision_note' => $decisionNote,
                    'handled_by' => $admin,
                    'resolved_at' => $now,
                ],
                'id = ? AND status = ? AND resolution_code IS NULL',
                [$caseId, self::PROCESSING]
            );
            if ($updated !== 1) {
                return $this->rollBack($this->caseConflict($case));
            }
            AdminOpService::log(
                'managed_aftersales_unavailable_authorized',
                'CASE:' . $caseId . ' DELIVERY:' . (int) $case['delivery_id']
            );
            SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::RESOLVED, $caseId);
            $this->db->commit();
            return [
                'kind' => 'accepted',
                'state' => 'REFUND_PENDING_APPROVAL',
                'message' => '无法交付决定已记录，退款仍需单独审核。',
                'audit_ref' => 'managed-aftersales:' . $caseId,
            ];
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            Logger::channel('admin')->error('[PetMaterialAfterSales::authorizeUnavailableForAdmin] ' . $error->getMessage());
            return $this->unavailable();
        }
    }

    /**
     * @return array{kind:string,state?:string,message:string,audit_ref?:string}
     */
    public function completeForAdmin(int $caseId, string $userMessage, string $adminNote, string $admin): array
    {
        $userMessage = $this->sanitizeMessage($userMessage);
        $adminNote = $this->sanitizeMessage($adminNote);
        if ($caseId <= 0 || trim($admin) === '' || $userMessage === '') {
            return $this->invalidRequest();
        }
        try {
            $this->db->beginTransaction();
            $case = $this->lockCaseById($caseId);
            if ($case === null) {
                return $this->rollBack($this->unavailable());
            }
            if ((string) $case['status'] !== self::PROCESSING) {
                return $this->rollBack($this->caseConflict($case));
            }
            $updated = $this->db->update(
                'wx_pet_delivery_aftersales',
                [
                    'status' => self::RESOLVED,
                    'resolution_code' => 'handled',
                    'user_message' => $userMessage,
                    'admin_note' => $adminNote !== '' ? $adminNote : null,
                    'handled_by' => $admin,
                    'resolved_at' => date('Y-m-d H:i:s'),
                ],
                'id = ? AND status = ?',
                [$caseId, self::PROCESSING]
            );
            if ($updated !== 1) {
                return $this->rollBack($this->caseConflict($case));
            }
            AdminOpService::log('managed_aftersales_complete', 'CASE:' . $caseId . ' DELIVERY:' . (int) $case['delivery_id']);
            SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::RESOLVED, $caseId);
            $this->db->commit();
            return [
                'kind' => 'accepted',
                'state' => 'COMPLETED',
                'message' => $userMessage,
                'audit_ref' => 'managed-aftersales:' . $caseId,
            ];
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            Logger::channel('admin')->error('[PetMaterialAfterSales::completeForAdmin] ' . $error->getMessage());
            return $this->unavailable();
        }
    }

    /** @return array{cases:array<int,array<string,mixed>>,pagination:array{page:int,page_size:int,total:int,total_pages:int}} */
    public function listForAdmin(string $status, int $page = 1, int $pageSize = 30): array
    {
        $status = $this->normalizeAdminStatus($status);
        $pageSize = min(100, max(1, $pageSize));
        $page = max(1, $page);
        $params = [];
        $where = '';
        if ($status !== 'all') {
            $where = 'WHERE a.status = ? ';
            $params[] = $status;
        }
        $totalRow = $this->db->getRowStrict(
            'SELECT COUNT(*) AS total FROM wx_pet_delivery_aftersales a ' . $where,
            $params
        );
        $total = is_array($totalRow) ? max(0, (int) ($totalRow['total'] ?? 0)) : 0;
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $totalPages);
        $rows = $this->db->getAllStrict(
            'SELECT a.id, a.delivery_id, a.version_number, a.status, a.request_message, a.user_message, '
            . 'a.requested_at, a.handled_at, a.resolved_at, v.snapshot_json '
            . 'FROM wx_pet_delivery_aftersales a INNER JOIN wx_pet_deliveries d ON d.id = a.delivery_id '
            . 'INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = a.delivery_id AND v.version_number = a.version_number '
            . $where . 'ORDER BY a.requested_at ASC, a.id ASC LIMIT ? OFFSET ?',
            array_merge($params, [$pageSize, ($page - 1) * $pageSize])
        );
        $cases = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                continue;
            }
            $snapshot = json_decode((string) ($row['snapshot_json'] ?? ''), true);
            $cases[] = [
                'id' => (int) $row['id'],
                'delivery_id' => (int) $row['delivery_id'],
                'version_number' => (int) $row['version_number'],
                'pet_name' => is_array($snapshot) ? trim((string) ($snapshot['pet_name'] ?? '')) : '',
                'state' => $this->stateForStatus((string) ($row['status'] ?? '')),
                'label' => $this->labelForStatus((string) ($row['status'] ?? '')),
                'request_message' => (string) ($row['request_message'] ?? ''),
                'user_message' => (string) ($row['user_message'] ?? ''),
                'requested_at' => (string) ($row['requested_at'] ?? ''),
                'handled_at' => (string) ($row['handled_at'] ?? ''),
                'resolved_at' => (string) ($row['resolved_at'] ?? ''),
            ];
        }
        return [
            'cases' => $cases,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    private function ownedDelivery(int $deliveryId, int $versionNumber, string $openid, bool $forUpdate): ?array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
            return null;
        }
        $sql = 'SELECT id, current_version, status FROM wx_pet_deliveries '
            . 'WHERE id = ? AND owner_openid = ? AND current_version = ? LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->db->getRowStrict($sql, [$deliveryId, trim($openid), $versionNumber]);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function lockCase(int $deliveryId, int $versionNumber): ?array
    {
        $row = $this->db->getRowStrict(
            'SELECT id, status, request_message, user_message, requested_at, resolved_at FROM wx_pet_delivery_aftersales '
            . 'WHERE delivery_id = ? AND version_number = ? LIMIT 1 FOR UPDATE',
            [$deliveryId, $versionNumber]
        );
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function managedDeliveryForDecision(int $deliveryId, int $versionNumber): ?array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0) {
            return null;
        }
        $row = $this->db->getRowStrict(
            "SELECT id, owner_openid, current_version, status FROM wx_pet_deliveries "
            . "WHERE id = ? AND current_version = ? AND owner_openid IS NOT NULL AND owner_openid <> '' "
            . "AND status <> 'awaiting_payment' LIMIT 1 FOR UPDATE",
            [$deliveryId, $versionNumber]
        );
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function lockCaseById(int $caseId): ?array
    {
        $row = $this->db->getRowStrict(
            'SELECT id, delivery_id, version_number, status, resolution_code FROM wx_pet_delivery_aftersales WHERE id = ? LIMIT 1 FOR UPDATE',
            [$caseId]
        );
        return is_array($row) ? $row : null;
    }

    /** @return array{kind:string,state:string,label:string,message:string,request_message:string,requested_at:string,resolved_at:?string} */
    private function ownerCaseProjection(array $case): array
    {
        $status = (string) ($case['status'] ?? '');
        return [
            'kind' => 'case',
            'state' => $this->stateForStatus($status),
            'label' => $this->labelForStatus($status),
            'message' => trim((string) ($case['user_message'] ?? '')) !== ''
                ? trim((string) $case['user_message'])
                : $this->defaultMessage($status),
            'request_message' => (string) ($case['request_message'] ?? ''),
            'requested_at' => (string) ($case['requested_at'] ?? ''),
            'resolved_at' => ($case['resolved_at'] ?? null) !== null ? (string) $case['resolved_at'] : null,
        ];
    }

    /** @return array{kind:string,state:string,message:string} */
    private function caseOutcome(array $case): array
    {
        $status = (string) ($case['status'] ?? '');
        return [
            'kind' => 'accepted',
            'state' => $this->stateForStatus($status),
            'message' => $this->defaultMessage($status),
        ];
    }

    /** @return array{kind:string,state:string,message:string} */
    private function caseConflict(array $case): array
    {
        return [
            'kind' => 'conflict',
            'state' => $this->stateForStatus((string) ($case['status'] ?? '')),
            'message' => '当前状态已变化，请刷新后再试。',
        ];
    }

    /** @return array{kind:string,message:string} */
    private function unavailable(): array
    {
        return ['kind' => 'unavailable', 'message' => '暂时无法处理，请刷新后重试。'];
    }

    /** @return array{kind:string,message:string} */
    private function invalidRequest(): array
    {
        return ['kind' => 'invalid', 'message' => '请填写处理说明后再提交。'];
    }

    private function sanitizeMessage(string $value): string
    {
        return InputFilter::sanitizeString($value, 500);
    }

    private function stateForStatus(string $status): string
    {
        if ($status === self::PROCESSING) {
            return 'IN_PROCESS';
        }
        if ($status === self::RESOLVED) {
            return 'COMPLETED';
        }
        return 'APPLIED';
    }

    private function labelForStatus(string $status): string
    {
        if ($status === self::PROCESSING) {
            return '处理中';
        }
        if ($status === self::RESOLVED) {
            return '已完成';
        }
        return '已提交';
    }

    private function defaultMessage(string $status): string
    {
        if ($status === self::PROCESSING) {
            return '已接单，正在处理。';
        }
        if ($status === self::RESOLVED) {
            return '人工处理已完成。';
        }
        return '已提交，等待人工处理。';
    }

    private function normalizeAdminStatus(string $status): string
    {
        return in_array($status, ['pending', 'processing', 'resolved'], true) ? $status : 'all';
    }

    /** @param array{kind:string,message:string}|array{kind:string,state:string,message:string} $result */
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

<?php

require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';

/**
 * RefundRequestRepository — `wx_refund_requests` read/write boundary.
 *
 * Keeps user-facing refund duplicate guards, history lists, and notify state writes
 * out of controllers while leaving transaction ownership with callers.
 */
final class RefundRequestRepository
{
    private Database $db;
    private const REFUND_REQUEST_COLUMNS = 'id, voucher_id, voucher_code, user_openid, user_phone, refund_reason, refund_amount, status, admin_note, approved_by, approved_at, refund_no, retry_count, next_retry_at, last_error, dispatch_token, dispatch_started_at, created_at, updated_at, refund_time';

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function findBlockingByVoucherId(int $voucherId, bool $forUpdate = false): ?array
    {
        if ($voucherId <= 0) {
            return null;
        }
        if ($forUpdate && !$this->db->inTransaction()) {
            throw new \LogicException('RefundRequestRepository::findBlockingByVoucherId requires an active transaction');
        }

        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $sql = 'SELECT ' . self::REFUND_REQUEST_COLUMNS . " FROM wx_refund_requests
              WHERE voucher_id = ?
                AND (status IN ('pending', 'approved', 'refunding', 'completed')
                     OR (status = 'failed' AND refund_no IS NOT NULL AND refund_no <> ''))
              ORDER BY id DESC LIMIT 1" . $lock;
        $row = $forUpdate
            ? $this->db->getRowStrict($sql, [$voucherId])
            : $this->db->getRow($sql, [$voucherId]);

        return $row ?: null;
    }

    public function insertPending(
        int $voucherId,
        string $voucherCode,
        string $openid,
        string $phone,
        string $reason,
        float $amount,
        ?string $createdAt = null
    ): int {
        if ($voucherId <= 0 || $voucherCode === '' || $amount <= 0) {
            return 0;
        }

        $id = (int) $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => $voucherCode,
            'user_openid' => $openid,
            'user_phone' => $phone,
            'refund_reason' => $reason,
            'refund_amount' => $amount,
            'status' => 'pending',
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ]);
        SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::VOUCHER_RECEIVED, $id);
        return $id;
    }

    public function findLatestByVoucherId(int $voucherId): ?array
    {
        if ($voucherId <= 0) {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT ' . self::REFUND_REQUEST_COLUMNS . ' FROM wx_refund_requests WHERE voucher_id = ? ORDER BY created_at DESC LIMIT 1',
            [$voucherId]
        );

        return $row ?: null;
    }

    public function findNotifyPayloadByRefundNo(string $refundNo): ?array
    {
        if ($refundNo === '') {
            return null;
        }

        $row = $this->db->getRowStrict(
            "SELECT r.id, r.voucher_id, r.status, r.refund_no, r.refund_amount,
                    v.out_trade_no, v.wx_transaction_id, v.price, v.payment_channel
               FROM wx_refund_requests r
          LEFT JOIN wx_voucher v ON v.id = r.voucher_id
              WHERE r.refund_no = ?
              ORDER BY CASE
                  WHEN r.status IN ('approved', 'refunding') THEN 0
                  WHEN r.status NOT IN ('completed', 'failed') THEN 1
                  ELSE 2
              END, r.id DESC
              LIMIT 1",
            [$refundNo]
        );

        return $row ?: null;
    }

    public function lockStatusById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('RefundRequestRepository::lockStatusById requires an active transaction');
        }

        $row = $this->db->getRowStrict(
            'SELECT id, status, dispatch_token FROM wx_refund_requests WHERE id = ? FOR UPDATE',
            [$id]
        );

        return $row ?: null;
    }

    /**
     * 后台审核前锁定读取完整退款申请字段。
     */
    public function lockForAdminReview(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('RefundRequestRepository::lockForAdminReview requires an active transaction');
        }

        $row = $this->db->getRowStrict(
            'SELECT ' . self::REFUND_REQUEST_COLUMNS . ' FROM wx_refund_requests WHERE id = ? FOR UPDATE',
            [$id]
        );
        return $row ?: null;
    }

    /**
     * 网关退款前严格读取退款单与卡券绑定快照。
     *
     * 这里是主动资金退出的最后一道 Database seam：数据库故障必须抛出，
     * 绝不能被调用方误判为「退款单不存在」或「未批准」。
     */
    public function findGatewayPreconditionById(int $id): ?array
    {
        return $this->gatewayPreconditionById($id, false);
    }

    /**
     * 主动退款在调用渠道前锁定退款单与卡券快照。
     *
     * 调用方必须在短事务中调用：锁只用于验证并领取 dispatch ownership，绝不跨渠道 I/O 持有。
     */
    public function lockGatewayPreconditionById(int $id): ?array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('RefundRequestRepository::lockGatewayPreconditionById requires an active transaction');
        }

        return $this->gatewayPreconditionById($id, true);
    }

    private function gatewayPreconditionById(int $id, bool $forUpdate): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $row = $this->db->getRowStrict(
            'SELECT r.id, r.voucher_id, r.status, r.refund_no, r.refund_amount, r.last_error, r.dispatch_token, r.dispatch_started_at, '
            . 'v.id AS voucher_row_id, v.status AS voucher_status, v.wx_refund_id, v.price, v.payment_channel, v.wx_transaction_id, v.out_trade_no '
            . 'FROM wx_refund_requests r '
            . 'INNER JOIN wx_voucher v ON v.id = r.voucher_id '
            . 'WHERE r.id = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$id]
        );

        return $row ?: null;
    }

    public function markCompleted(int $id, string $refundTime): int
    {
        if ($id <= 0 || $refundTime === '') {
            return 0;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('RefundRequestRepository::markCompleted requires an active transaction');
        }

        return (int) $this->db->update('wx_refund_requests', [
            'status' => 'completed',
            'refund_time' => $refundTime,
            'dispatch_token' => null,
            'dispatch_started_at' => null,
        ], 'id = ?', [$id]);
    }

    public function markFailed(int $id, string $adminNote): int
    {
        if ($id <= 0) {
            return 0;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('RefundRequestRepository::markFailed requires an active transaction');
        }

        return (int) $this->db->update('wx_refund_requests', [
            'status' => 'failed',
            'refund_no' => null,
            'admin_note' => mb_substr($adminNote, 0, 500),
            'dispatch_token' => null,
            'dispatch_started_at' => null,
        ], 'id = ?', [$id]);
    }

    public function anonymizeByOpenid(string $openid): int
    {
        if ($openid === '') {
            return 0;
        }

        return (int) $this->db->update('wx_refund_requests', [
            'refund_reason' => '',
            'user_phone' => '',
        ], 'user_openid = ?', [$openid]);
    }

    public function anonymizeByVoucherSubjectOpenid(string $openid): int
    {
        if ($openid === '') {
            return 0;
        }

        return (int) $this->db->update('wx_refund_requests', [
            'refund_reason' => '',
            'user_phone' => '',
        ], 'voucher_id IN (SELECT id FROM wx_voucher WHERE user_openid = ? OR phone_bound_openid = ?)', [$openid, $openid]);
    }

    /** @return array<int, array<string, mixed>> */
    public function listRecentByOpenid(string $openid, int $limit = 10): array
    {
        if ($openid === '') {
            return [];
        }

        return $this->listRecentBySubject('user_openid', $openid, $limit);
    }

    /** @return array<int, array<string, mixed>> */
    public function listRecentByPhone(string $phone, int $limit = 10): array
    {
        if ($phone === '') {
            return [];
        }

        return $this->listRecentBySubject('user_phone', $phone, $limit);
    }

    /** @return array<int, array<string, mixed>> */
    private function listRecentBySubject(string $column, string $value, int $limit): array
    {
        $boundedLimit = max(1, min(50, $limit));

        return $this->db->getAll(
            "SELECT r.id, r.voucher_id, r.voucher_code, r.user_openid, r.user_phone, r.refund_reason, r.refund_amount, r.status, r.admin_note, r.approved_by, r.approved_at, r.refund_no, r.retry_count, r.next_retry_at, r.last_error, r.created_at, r.updated_at, r.refund_time, v.plan_type FROM wx_refund_requests r
             LEFT JOIN wx_voucher v ON r.voucher_id = v.id
             WHERE r.{$column} = ? ORDER BY r.created_at DESC LIMIT " . $boundedLimit,
            [$value]
        );
    }
}

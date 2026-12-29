<?php
/**
 * VoucherRepository — `wx_voucher` 表写路径与状态机收敛入口（S1，2026-05-19）。
 *
 * 设计目标：
 * - 把散布在退款管理控制器、订单管理控制器、系统控制器与支付回调控制器的 9 处状态写收敛到这里。
 * - 唯一允许写 `wx_voucher.status` 的入口；CAS 模式（WHERE status = expected）
 *   保留所有现有锁语义。
 * - 调用方仍负责开启事务、调用 FOR UPDATE SELECT、调用后处理 affected rows = 0
 *   的并发场景。Repository 不接管事务边界（保持 LIMITS 「surgical changes」）。
 *
 * 不做（按 S1 LIMITS）：
 * - 不改 schema
 * - 不引入新依赖
 *
 * W5 Phase 8 扩展（2026-05-20）：
 * - 解禁只读 SELECT：开放 `findPendingByOpenid` / `findByCodeAndOpenidForUpdate`
 *   两个 SubmissionService::redeemVoucher 必需的查询；其余 list/count/stats 仍留 controller。
 *
 * 状态机真值见 VoucherStatus::TRANSITIONS。
 */
final class VoucherRepository
{
    private Database $db;

    private const SUCCESS_PAYLOAD_COLUMNS = 'voucher_code, auto_use, auto_use_species, user_openid, price, plan_type, payment_channel, out_trade_no, status, order_id';
    private const REFUND_SUBJECT_COLUMNS = 'id, voucher_code, user_openid, user_phone, plan_type, price, status, purchase_time, expire_time, use_time, order_id, draft_id, refund_time, wx_transaction_id, wx_refund_id, payment_channel, out_trade_no';
    // out_trade_no 供 #410 核销复用提交即立的待支付订单行
    private const REDEEM_COLUMNS = 'id, voucher_code, user_openid, user_phone, plan_type, price, status, expire_time, draft_id, out_trade_no';
    private const ADMIN_REFUND_COLUMNS = 'id, voucher_code, user_openid, price, status, wx_transaction_id, wx_refund_id, user_phone, payment_channel, out_trade_no';

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * 执行状态转移：CAS 写 status=$next（WHERE id=? AND status=$expected），可选 extras 同步写入。
     *
     * @param int    $id       voucher 主键
     * @param string $expected 期望当前状态（与 CAS WHERE 子句对齐）
     * @param string $next     目标状态
     * @param array  $extras   同事务额外写入的字段（如 wx_refund_id / refund_time / use_time）
     *                         禁止含 'status' 键（status 由本方法独占）。
     * @return int affected rows（0 表示 expected 与 DB 不一致，并发已飘移）
     *
     * @throws IllegalVoucherTransition 当 (expected, next) 不在 TRANSITIONS 矩阵
     * @throws \InvalidArgumentException 当 extras 含 'status' 键
     */
    public function transitionStatus(int $id, string $expected, string $next, array $extras = []): int
    {
        if (array_key_exists('status', $extras)) {
            throw new \InvalidArgumentException('VoucherRepository::transitionStatus extras must not contain "status" key');
        }
        VoucherStatus::assertCanTransitionTo($expected, $next);

        $patch = array_merge(['status' => $next], $extras);
        return (int) $this->db->update('wx_voucher', $patch, 'id = ? AND status = ?', [$id, $expected]);
    }

    /**
     * 非状态转移的字段写：CAS 写 patch 字段（WHERE id=? AND status=$expected），不动 status。
     *
     * 用于：used voucher 仅 attach wx_refund_id（售后路径）、SystemController phaseC 失败仅写 refund_time
     * 等场景。expected 防止状态飘移。
     *
     * @param int    $id       voucher 主键
     * @param string $expected 期望当前状态（CAS WHERE）
     * @param array  $patch    要写入的字段。禁止含 'status' 键。
     * @return int affected rows
     *
     * @throws \InvalidArgumentException 当 patch 为空或含 'status' 键
     */
    public function attachFields(int $id, string $expected, array $patch): int
    {
        if (empty($patch)) {
            throw new \InvalidArgumentException('VoucherRepository::attachFields patch must not be empty');
        }
        if (array_key_exists('status', $patch)) {
            throw new \InvalidArgumentException('VoucherRepository::attachFields patch must not contain "status" key (use transitionStatus)');
        }
        return (int) $this->db->update('wx_voucher', $patch, 'id = ? AND status = ?', [$id, $expected]);
    }

    /**
     * 查询用户所有 pending 卡券（按购买时间倒序，最多 N 张）。
     * W5 Phase 8：SubmissionService::redeemVoucher 自动选券路径用。
     *
     * @return array[] voucher row 列表
     */
    public function findPendingByOpenid(string $openid, int $limit = 2): array
    {
        $boundedLimit = max(1, min(50, $limit));
        return $this->db->getAll(
            "SELECT voucher_code FROM wx_voucher WHERE user_openid = ? AND status = 'pending' ORDER BY purchase_time DESC LIMIT " . $boundedLimit,
            [$openid]
        );
    }

    /**
     * 按 voucher_code + openid 锁定查询（FOR UPDATE）。
     * W5 Phase 8：SubmissionService::redeemVoucher 核销前的鉴权 + 行锁。
     * 调用方必须已在事务内。
     *
     * @return array|null voucher row；不存在或不属于该用户返回 null
     */
    public function findByCodeAndOpenidForUpdate(string $code, string $openid): ?array
    {
        if ($code === '' || $openid === '') {
            return null;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('VoucherRepository::findByCodeAndOpenidForUpdate must be called inside an active transaction');
        }
        $row = $this->db->getRow(
            "SELECT " . self::REDEEM_COLUMNS . " FROM wx_voucher WHERE voucher_code = ? AND user_openid = ? FOR UPDATE",
            [$code, $openid]
        );
        return $row ?: null;
    }

    /**
     * 后台资金操作按主键锁定读取完整退款所需字段。
     * 调用方必须先开启事务，避免在 Controller 中暴露原始 mysqli。
     */
    public function lockAdminRefundVoucherById(int $voucherId): ?array
    {
        if ($voucherId <= 0) {
            return null;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('VoucherRepository::lockAdminRefundVoucherById requires an active transaction');
        }

        $row = $this->db->getRowStrict(
            'SELECT ' . self::ADMIN_REFUND_COLUMNS . ' FROM wx_voucher WHERE id = ? FOR UPDATE',
            [$voucherId]
        );
        return $row ?: null;
    }

    /**
     * 后台人工核销前锁定读取最小字段。
     */
    public function lockForAdminVerification(int $voucherId): ?array
    {
        if ($voucherId <= 0) {
            return null;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('VoucherRepository::lockForAdminVerification requires an active transaction');
        }

        $row = $this->db->getRowStrict(
            'SELECT voucher_code, status FROM wx_voucher WHERE id = ? FOR UPDATE',
            [$voucherId]
        );
        return $row ?: null;
    }

    /**
     * 用户侧退款按卡券码 + 主体读取卡券，可选行锁。
     * openid 优先；匿名/短信领取场景退回 phone 绑定，避免裸 code 查询。
     */
    public function findByCodeForRefundSubject(string $code, string $openid, string $phone, bool $forUpdate = false): ?array
    {
        if ($code === '' || ($openid === '' && $phone === '')) {
            return null;
        }
        if ($forUpdate && !$this->db->inTransaction()) {
            throw new \LogicException('VoucherRepository::findByCodeForRefundSubject requires an active transaction');
        }

        $lock = $forUpdate ? ' FOR UPDATE' : '';
        if ($openid !== '') {
            $row = $this->db->getRow(
                "SELECT " . self::REFUND_SUBJECT_COLUMNS . " FROM wx_voucher WHERE voucher_code = ? AND user_openid = ?" . $lock,
                [$code, $openid]
            );
            return $row ?: null;
        }

        $row = $this->db->getRow(
            "SELECT " . self::REFUND_SUBJECT_COLUMNS . " FROM wx_voucher WHERE voucher_code = ? AND user_phone = ?" . $lock,
            [$code, $phone]
        );

        return $row ?: null;
    }

    /**
     * 售后申请同步退款请求时，按已鉴权订单 id 读取卡券退款字段。
     */
    public function findRefundPayloadByOrderId(int $orderId, bool $forUpdate = false): ?array
    {
        if ($orderId <= 0) {
            return null;
        }
        if ($forUpdate && !$this->db->inTransaction()) {
            throw new LogicException('VoucherRepository after-sales lock requires an active transaction');
        }

        $sql = 'SELECT id, voucher_code, user_phone, price FROM wx_voucher WHERE order_id = ? LIMIT 1'
            . ($forUpdate ? ' FOR UPDATE' : '');
        $row = $forUpdate
            ? $this->db->getRowStrict($sql, [$orderId])
            : $this->db->getRow($sql, [$orderId]);

        return $row ?: null;
    }

    public function findPendingCodeByOpenid(string $openid): ?array
    {
        if ($openid === '') {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT voucher_code FROM wx_voucher WHERE user_openid = ? AND status = ? LIMIT 1',
            [$openid, VoucherStatus::PENDING]
        );

        return $row ?: null;
    }

    /** @param array<int,int> $draftIds */
    public function findTerminationBlockingVoucher(string $openid, array $draftIds): ?array
    {
        $conditions = [];
        $params = [VoucherStatus::PENDING, VoucherStatus::EXPIRED, VoucherStatus::REFUNDING];
        if ($openid !== '') {
            $conditions[] = 'user_openid = ?';
            $conditions[] = 'phone_bound_openid = ?';
            $params[] = $openid;
            $params[] = $openid;
        }

        $draftIds = array_values(array_unique(array_filter(array_map('intval', $draftIds), static fn(int $id): bool => $id > 0)));
        if ($draftIds !== []) {
            $conditions[] = 'draft_id IN (' . implode(',', array_fill(0, count($draftIds), '?')) . ')';
            array_push($params, ...$draftIds);
        }

        if ($conditions === []) {
            return null;
        }

        $row = $this->db->getRowStrict(
            'SELECT voucher_code, status, expire_time FROM wx_voucher WHERE status IN (?,?,?) AND (' . implode(' OR ', $conditions) . ') LIMIT 1',
            $params
        );
        return $row ?: null;
    }

    /**
     * 账户行动投影读取最小凭证状态字段；不取手机号等 PII。
     *
     * @return array[]
     */
    public function findAccountProjectionRowsByOpenid(string $openid): array
    {
        if ($openid === '') {
            return [];
        }

        return $this->db->getAllStrict(
            "SELECT v.voucher_code, v.status, v.expire_time, "
            . "(SELECT r.status FROM wx_refund_requests r WHERE r.voucher_id = v.id "
            . "   AND r.status IN ('pending','approved','refunding','completed','failed') ORDER BY r.id DESC LIMIT 1) AS refund_status "
            . "FROM wx_voucher v "
            . "WHERE v.user_openid = ? AND v.status IN ('pending','refunding','refunded') "
            . "ORDER BY v.created_at DESC",
            [$openid]
        );
    }

    public function findRefundUpdateSnapshotForUpdate(int $voucherId): ?array
    {
        if ($voucherId <= 0) {
            return null;
        }
        if (!$this->db->inTransaction()) {
            throw new \LogicException('VoucherRepository::findRefundUpdateSnapshotForUpdate requires an active transaction');
        }

        $row = $this->db->getRow(
            'SELECT id, status, expire_time FROM wx_voucher WHERE id = ? FOR UPDATE',
            [$voucherId]
        );

        return $row ?: null;
    }

    public function anonymizeByOpenid(string $openid): int
    {
        if ($openid === '') {
            return 0;
        }

        return (int) $this->db->update('wx_voucher', [
            'user_phone' => '',
            'phone_bound_openid' => null,
            'phone_bound_at' => null,
            'claim_token_hash' => null,
        ], 'user_openid = ? OR phone_bound_openid = ?', [$openid, $openid]);
    }

    /**
     * 支付成功页按商户订单号读取卡券交付参数。
     */
    public function findSuccessPayloadByOutTradeNoForPaymentReturn(string $outTradeNo): ?array
    {
        if ($outTradeNo === '') {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT ' . self::SUCCESS_PAYLOAD_COLUMNS . ' FROM wx_voucher WHERE out_trade_no = ? ORDER BY id DESC LIMIT 1',
            [$outTradeNo]
        );

        return $row ?: null;
    }

    /**
     * 支付成功页按卡券码读取交付参数。
     */
    public function findSuccessPayloadByCodeForPaymentReturn(string $code): ?array
    {
        if ($code === '') {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT ' . self::SUCCESS_PAYLOAD_COLUMNS . ' FROM wx_voucher WHERE voucher_code = ? LIMIT 1',
            [$code]
        );

        return $row ?: null;
    }

    /**
     * 匿名领取 token 生成前读取最小卡券信息。
     */
    public function findClaimPayloadByCodeForAnonymousClaim(string $code): ?array
    {
        if ($code === '') {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT voucher_code, user_openid, out_trade_no, claim_token_hash, status, expire_time FROM wx_voucher WHERE voucher_code = ? LIMIT 1',
            [$code]
        );

        return $row ?: null;
    }

    public function issueClaimTokenHashIfEmpty(string $code, string $tokenHash): int
    {
        if ($code === '' || $tokenHash === '') {
            return 0;
        }

        return (int) $this->db->update(
            'wx_voucher',
            ['claim_token_hash' => $tokenHash],
            'voucher_code = ? AND (claim_token_hash IS NULL OR claim_token_hash = ?)',
            [$code, '']
        );
    }

    public function findClaimTokenHashByCode(string $code): string
    {
        if ($code === '') {
            return '';
        }

        $row = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ? LIMIT 1',
            [$code]
        );

        return (string) ($row['claim_token_hash'] ?? '');
    }

    public function bindClaimOpenidIfEmpty(string $code, string $openid, string $boundAt): int
    {
        if ($code === '' || $openid === '' || $boundAt === '') {
            return 0;
        }

        return (int) $this->db->update(
            'wx_voucher',
            [
                'user_openid' => $openid,
                'phone_bound_openid' => $openid,
                'phone_bound_at' => $boundAt,
                'claim_token_hash' => null,
            ],
            'voucher_code = ? AND user_openid IS NULL',
            [$code]
        );
    }

    public function findOwnerOpenidByCode(string $code): ?string
    {
        if ($code === '') {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT user_openid FROM wx_voucher WHERE voucher_code = ? LIMIT 1',
            [$code]
        );

        $openid = (string) ($row['user_openid'] ?? '');
        return $openid !== '' ? $openid : null;
    }

    /**
     * 支付状态轮询读取卡券状态。
     */
    public function findPaymentStatusByOutTradeNoForCheckoutPolling(string $outTradeNo): ?array
    {
        if ($outTradeNo === '') {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT status, voucher_code, user_openid, user_phone, auto_use, auto_use_species FROM wx_voucher WHERE out_trade_no = ? LIMIT 1',
            [$outTradeNo]
        );

        return $row ?: null;
    }

    /**
     * 匿名领取页将 checkout guard 中的手机号补写到空 user_phone。
     */
    public function attachUserPhoneIfEmpty(string $code, string $phone): int
    {
        if ($code === '' || $phone === '') {
            return 0;
        }

        return (int) $this->db->update(
            'wx_voucher',
            ['user_phone' => $phone],
            "voucher_code = ? AND (user_phone IS NULL OR user_phone = '')",
            [$code]
        );
    }
}

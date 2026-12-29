<?php
/**
 * OrderRepository — `wx_submitted_info` 表的查询封装（Pilot，W2-3）。
 *
 * 设计目标：
 * - 把散布在 OrderController / dashboard/OrderController / SearchSubmitService
 *   里的裸 SQL 收敛到 Repository 层
 * - 返回 array（DB row），**暂不返回 OrderEntity**（Entity 尚未抽，避免 Pilot 范围蔓延）
 * - 读接口 `find*`；写接口分两类：`insert*` 立行、`mark*`/`cancel*`/`complete*Pending*`
 *   带 WHERE 守卫的窄更新（不做无守卫 save/update；幂等守卫内嵌在 SQL 里）
 *
 * 使用约定：
 * - 新代码优先走 Repository
 * - 旧代码渐进迁移，不强制
 *
 * 不做：
 * - 不封装 business logic（权益推导/多步状态机留在 Service 层；守卫条件属幂等约束）
 * - 不做 caching（DB 单例自带 PDO prepared statement 缓存已够用）
 */
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/OrderState.php';

final class OrderRepository
{
    private ?Database $db;

    private const ACCOUNT_COLUMNS = 'order_number, order_state, order_msg, submit_time, pay_time_stamp, vip_days, trade_state, aftersales_state';

    private const EXCLUDE_PAID_DELIVERIES = "AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d "
        . "WHERE d.out_trade_no = wx_submitted_info.order_number AND d.status <> 'awaiting_payment') ";

    private const LIST_COLUMNS = 'order_number, order_state, order_msg, submit_time, pay_time_stamp, vip_days, pay_plan, pay_name, pay_petname, trade_state, aftersales_state';

    private const DETAIL_COLUMNS = 'order_number, pay_time_stamp, vip_days, pay_plan, pay_name, pay_number, pay_losttime, pay_lostarea, pay_lostlocation, pay_petname, pay_furcolor, pay_pettype, pay_petsize, pay_petsex, pay_content, pay_photos, pay_species, order_state, order_msg, submit_time, trade_state, trade_msg, ai_polished_text, ai_polish_status, aftersales_state, aftersales_request, aftersales_apply_time, aftersales_partial_amount, aftersales_response, aftersales_response_time, aftersales_contact_phone, aftersales_description, aftersales_issue_type';

    public function __construct(?Database $db = null)
    {
        $this->db = $db;
    }

    private function db(): Database
    {
        if ($this->db === null) {
            $this->db = Database::getInstance();
        }

        return $this->db;
    }

    /**
     * 订单详情页读取完整展示快照。
     */
    public function findDetailByOrderNumberAndOpenid(string $orderNumber, string $openid): ?array
    {
        if ($orderNumber === '' || $openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return null;
        }

        $row = $this->db()->getRow(
            'SELECT ' . self::DETAIL_COLUMNS . ' FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $openid]
        );

        return $row ?: null;
    }

    /**
     * 订单状态同步读取最小快照。
     */
    public function findSyncSnapshotByOrderNumberAndOpenid(string $orderNumber, string $openid): ?array
    {
        if ($orderNumber === '' || $openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return null;
        }

        $row = $this->db()->getRow(
            'SELECT order_number, pay_time_stamp, vip_days, order_state, order_msg, submit_time, trade_state FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $openid]
        );

        return $row ?: null;
    }

    /**
     * 续付收银台读取订单支付参数。
     */
    public function findResumeCheckoutSnapshotByOrderNumberAndOpenid(string $orderNumber, string $openid): ?array
    {
        if ($orderNumber === '' || $openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return null;
        }

        $row = $this->db()->getRow(
            'SELECT id, order_number, pay_number, pay_plan, vip_days, pay_time_stamp, submit_time, order_state, trade_state,
                    pay_name, pay_species, pay_petname, pay_pettype, pay_petsex, pay_petsize, pay_furcolor,
                    pay_losttime, pay_lostarea, pay_lostlocation, pay_content, pay_photos
               FROM wx_submitted_info
              WHERE order_number = ? AND openid = ?
              LIMIT 1',
            [$orderNumber, $openid]
        );

        return $row ?: null;
    }

    /**
     * 售后申请页读取最小订单快照。
     */
    public function findAftersalesApplySnapshotByOrderNumberAndOpenid(string $orderNumber, string $openid, bool $forUpdate = false): ?array
    {
        if ($orderNumber === '' || $openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return null;
        }
        if ($forUpdate && !$this->db()->inTransaction()) {
            throw new LogicException('OrderRepository after-sales lock requires an active transaction');
        }

        $db = $this->db();
        $sql = 'SELECT id, aftersales_state, pay_plan, pay_number, trade_state, pay_time_stamp FROM wx_submitted_info WHERE order_number = ? AND openid = ?'
            . ($forUpdate ? ' FOR UPDATE' : '');
        $row = $forUpdate
            ? $db->getRowStrict($sql, [$orderNumber, $openid])
            : $db->getRow($sql, [$orderNumber, $openid]);

        return $row ?: null;
    }

    /**
     * 注销账户前检查是否仍存在未完成订单。
     */
    public function findDeletionBlockingOrderByOpenid(string $openid): ?array
    {
        if ($openid === '') {
            return null;
        }

        // #410 起表单提交即立 PENDINGPAY 行：只有仍在续付窗口内的待支付单才构成
        // 「进行中的承诺」，过期未付单等同已关闭，不得永久阻塞账户注销。
        $window = (int) ConfigLoader::getTimeout('payment.order_resume_window', 1800);
        $pendingCutoff = date('Y-m-d H:i:s', time() - max(0, $window));

        $row = $this->db()->getRowStrict(
            "SELECT order_number, order_state FROM wx_submitted_info s WHERE openid = ? "
            . "AND (order_state IN (?, '进行中') OR (order_state = ? AND submit_time >= ?) OR order_state IS NULL) "
            . "AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d JOIN wx_pet_delivery_refunds r "
            . "ON r.delivery_id = d.id AND r.payment_intent_id = d.payment_intent_id "
            . "WHERE d.out_trade_no = s.order_number AND d.owner_openid = s.openid "
            . "AND d.status = 'refunded' AND r.status = 'completed') LIMIT 1",
            [$openid, OrderState::USING, OrderState::PENDINGPAY, $pendingCutoff]
        );

        return $row ?: null;
    }

    /**
     * 前台订单与卡券的统一时间线页。所有行先按当前 openid 限定，再按
     * (时间、来源、主键) 固定排序；cursor 只允许继续读取下一段，不能越过主体边界。
     *
     * @param array{sort_time:string,source_type:string,sort_id:int}|null $cursor
     * @return array<int,array<string,mixed>>
     */
    public function findListPageByOpenid(string $openid, int $limit, ?array $cursor = null): array
    {
        if ($openid === '') {
            return [];
        }
        $limit = max(1, min(51, $limit));
        $cursorSql = '';
        $cursorParams = [];
        if ($cursor !== null) {
            $sortTime = (string) ($cursor['sort_time'] ?? '');
            $sourceType = (string) ($cursor['source_type'] ?? '');
            $sortId = (int) ($cursor['sort_id'] ?? 0);
            if ($sortTime !== '' && in_array($sourceType, ['order', 'voucher', 'material'], true) && $sortId > 0) {
                $cursorSql = ' WHERE sort_time < ? OR (sort_time = ? AND source_type > ?)'
                    . ' OR (sort_time = ? AND source_type = ? AND sort_id < ?)';
                $cursorParams = [$sortTime, $sortTime, $sourceType, $sortTime, $sourceType, $sortId];
            }
        }

        $sql = 'SELECT ' . self::LIST_COLUMNS . ', sort_id, sort_time, source_type, voucher_code, voucher_status, '
            . 'refund_status, plan_type, generation_failed, has_new_clue, expire_time FROM ('
            . 'SELECT ' . self::ACCOUNT_COLUMNS . ", 'order' AS source_type, 0 AS generation_failed, 0 AS has_new_clue, '' AS refund_status, "
            . "pay_plan, pay_name, pay_petname, id AS sort_id, submit_time AS sort_time, '' AS voucher_code, '' AS voucher_status, '' AS plan_type, NULL AS expire_time "
            . 'FROM wx_submitted_info WHERE openid = ? ' . self::EXCLUDE_PAID_DELIVERIES
            . 'UNION ALL '
            . "SELECT '' AS order_number, '' AS order_state, '' AS order_msg, purchase_time AS submit_time, 0 AS pay_time_stamp, "
            . "0 AS vip_days, '' AS trade_state, '' AS aftersales_state, 'voucher' AS source_type, 0 AS generation_failed, 0 AS has_new_clue, "
            . "(SELECT r.status FROM wx_refund_requests r WHERE r.voucher_id = v.id "
            . "AND r.status IN ('pending','approved','refunding','completed','failed') ORDER BY r.id DESC LIMIT 1) AS refund_status, "
            . "price AS pay_plan, '' AS pay_name, '' AS pay_petname, id AS sort_id, purchase_time AS sort_time, voucher_code, status AS voucher_status, plan_type, expire_time "
            . 'FROM wx_voucher v WHERE user_openid = ? '
            . 'UNION ALL ' . self::paidMaterialSql(true)
            . ') AS owner_records'
            . $cursorSql
            . ' ORDER BY sort_time DESC, source_type ASC, sort_id DESC LIMIT ' . $limit;

        return $this->db()->getAllStrict($sql, array_merge([$openid, $openid, $openid], $cursorParams));
    }

    /**
     * 账户行动投影读取最小订单状态字段；不取联系人/手机号/宠物名等 PII。
     *
     * @return array[]
     */
    public function findAccountProjectionRowsByOpenid(string $openid): array
    {
        if ($openid === '') {
            return [];
        }

        return $this->db()->getAllStrict(
            'SELECT ' . self::ACCOUNT_COLUMNS . ", 'order' AS source_type, 0 AS generation_failed, 0 AS has_new_clue, '' AS refund_status "
            . 'FROM wx_submitted_info WHERE openid = ? ' . self::EXCLUDE_PAID_DELIVERIES
            . 'UNION ALL ' . self::paidMaterialSql(false) . 'ORDER BY order_number DESC',
            [$openid, $openid]
        );
    }

    private static function paidMaterialSql(bool $forList): string
    {
        $listColumns = $forList
            ? ", i.amount AS pay_plan, '' AS pay_name, "
                . "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(v.snapshot_json), v.snapshot_json, '{}'), '$.pet_name')) AS pay_petname, "
                . "d.id AS sort_id, d.created_at AS sort_time, '' AS voucher_code, '' AS voucher_status, d.plan_type, NULL AS expire_time "
            : ' ';

        return 'SELECT d.out_trade_no AS order_number, '
            . "CASE WHEN d.status = 'refunded' THEN 'FINISHED' ELSE 'USING' END AS order_state, "
            . "'素材交付' AS order_msg, d.created_at AS submit_time, UNIX_TIMESTAMP(i.payment_confirmed_at) AS pay_time_stamp, "
            . "0 AS vip_days, 'SUCCESS' AS trade_state, "
            . "CASE WHEN d.status = 'refunded' OR r.status = 'completed' THEN 'COMPLETED' "
            . "WHEN r.id IS NOT NULL OR a.status = 'processing' OR EXISTS ("
            . "SELECT 1 FROM wx_pet_delivery_aftersales decision WHERE decision.delivery_id = d.id "
            . "AND decision.status = 'resolved' AND decision.resolution_code = 'unable_to_deliver' "
            . "AND decision.decision_by <> '' AND decision.decision_at IS NOT NULL AND decision.decision_note <> '') THEN 'IN_PROCESS' "
            . "WHEN a.status = 'pending' THEN 'APPLIED' WHEN a.status = 'resolved' THEN 'COMPLETED' ELSE 'NOT_APPLIED' END AS aftersales_state, "
            . "'material' AS source_type, "
            . "(d.status <> 'refunded' AND r.id IS NULL AND (d.status = 'generation_failed' OR EXISTS ("
            . "SELECT 1 FROM wx_pet_delivery_jobs j WHERE j.delivery_id = d.id AND j.version_number = d.current_version AND j.status = 'failed'))) AS generation_failed, "
            . "(d.status <> 'refunded' AND r.id IS NULL AND EXISTS ("
            . "SELECT 1 FROM wx_pet_delivery_clues c WHERE c.delivery_id = d.id AND c.status = 'new')) AS has_new_clue, "
            . 'r.status AS refund_status' . $listColumns
            . 'FROM wx_pet_deliveries d INNER JOIN wx_payment_intents i ON i.id = d.payment_intent_id AND i.out_trade_no = d.out_trade_no '
            . 'INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = d.id AND v.version_number = d.current_version '
            . 'LEFT JOIN wx_pet_delivery_aftersales a ON a.delivery_id = d.id AND a.version_number = d.current_version '
            . 'LEFT JOIN wx_pet_delivery_refunds r ON r.delivery_id = d.id AND r.payment_intent_id = i.id '
            . "WHERE d.owner_openid = ? AND d.status <> 'awaiting_payment' AND i.status = 'matched' "
            . "AND i.provider_transaction_id IS NOT NULL AND i.provider_transaction_id <> '' AND i.payment_confirmed_at IS NOT NULL ";
    }

    /**
     * 按 openid + 订单号集合读取列表展示字段。
     *
     * @param string[] $orderNumbers
     * @return array[]
     */
    public function findListRowsByOpenidAndOrderNumbers(string $openid, array $orderNumbers): array
    {
        if ($openid === '' || empty($orderNumbers)) {
            return [];
        }

        $safe = [];
        foreach ($orderNumbers as $orderNumber) {
            $orderNumber = (string) $orderNumber;
            if (self::isValidSubmittedInfoOrderNumber($orderNumber)) {
                $safe[$orderNumber] = $orderNumber;
            }
        }
        if (empty($safe)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($safe), '?'));
        return $this->db()->getAll(
            'SELECT ' . self::LIST_COLUMNS . " FROM wx_submitted_info WHERE openid = ? AND order_number IN ($placeholders) ORDER BY order_number DESC",
            array_merge([$openid], array_values($safe))
        );
    }

    /**
     * 待使用卡券投影为订单列表所需字段。
     *
     * 2026-07-02 用户旅程审查：退款域凭证（退款审核中/退款中/已退款）此前不出现在任何 tab，
     * 用户已付的钱在退款过程中从列表"蒸发"。此处补 status 与最新生效退款单状态（refund_status），
     * 由 OrderController 映射为可见的虚拟订单状态。
     *
     * @return array[] voucher row 列表（含 status / refund_status）
     */
    public function findPendingVouchersAsOrderRows(string $openid, int $limit = 100): array
    {
        if ($openid === '') {
            return [];
        }

        $limit = max(1, min(200, $limit));
        return $this->db()->getAll(
            "SELECT v.voucher_code, v.plan_type, v.price, v.purchase_time, v.expire_time, v.status, "
            . "(SELECT r.status FROM wx_refund_requests r WHERE r.voucher_id = v.id "
            . "   AND r.status IN ('pending','approved','refunding','completed','failed') ORDER BY r.id DESC LIMIT 1) AS refund_status "
            . "FROM wx_voucher v "
            . "WHERE v.user_openid = ? AND v.status IN ('pending','refunding','refunded') "
            . "ORDER BY v.created_at DESC LIMIT $limit",
            [$openid]
        );
    }


    /**
     * 查最近 24h 内已付款、未提交搜索引擎的订单（SearchSubmitService 用）。
     *
     * 兼容 `search_submitted_at` 列尚未迁移的环境：捕获列不存在异常后降级为
     * "不过滤已提交标记"，让调用方仍能继续推送（迁移落地前的过渡期）。
     *
     * @return string[] order_number 列表
     */
    public function findDueForSearchSubmit(int $limit = 50): array
    {
        try {
            $rows = $this->db()->getAll(self::buildDueForSearchSubmitSql($limit, true));
        } catch (Exception $e) {
            if (!self::isMissingSearchSubmittedAtColumn($e)) {
                Logger::channel('default')->error('[OrderRepository] findDueForSearchSubmit failed: ' . $e->getMessage());
                return [];
            }
            Logger::channel('default')->warning('[OrderRepository] column search_submitted_at missing, run migration first: ' . $e->getMessage());
            $rows = $this->db()->getAll(self::buildDueForSearchSubmitSql($limit, false));
        }

        $out = [];
        foreach ($rows as $row) {
            $n = (string) ($row['order_number'] ?? '');
            if ($n !== '') {
                $out[] = $n;
            }
        }
        return $out;
    }

    /**
     * 标记订单已向搜索引擎推送（写 `search_submitted_at` 为当前 UNIX 时间）。
     * 列不存在时静默忽略（迁移未落地的环境）。
     */
    public function markSearchSubmitted(string $orderNumber): void
    {
        if ($orderNumber === '') {
            return;
        }
        try {
            $this->db()->update('wx_submitted_info', [
                'search_submitted_at' => time(),
            ], 'order_number = ?', [$orderNumber]);
        } catch (Exception $e) {
            // 列不存在则忽略（与 findDueForSearchSubmit 一致）
            if (!self::isMissingSearchSubmittedAtColumn($e)) {
                Logger::channel('default')->error('[OrderRepository] markSearchSubmitted failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function countSearchSubmittedByDay(int $days = 7): array
    {
        $windowDays = max(1, min(30, $days));
        return $this->db()->getAll(
            "SELECT FROM_UNIXTIME(search_submitted_at, '%Y-%m-%d') AS day,
                    COUNT(*) AS cnt
             FROM wx_submitted_info
             WHERE search_submitted_at IS NOT NULL
               AND search_submitted_at > UNIX_TIMESTAMP(NOW() - INTERVAL {$windowDays} DAY)
             GROUP BY day
             ORDER BY day DESC"
        );
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function sampleRecentSearchSubmittedOrderNumbers(int $limit): array
    {
        $sample = max(1, min(50, $limit));
        return $this->db()->getAll(
            "SELECT order_number FROM wx_submitted_info
             WHERE search_submitted_at IS NOT NULL
               AND search_submitted_at > UNIX_TIMESTAMP(NOW() - INTERVAL 7 DAY)
             ORDER BY RAND()
             LIMIT " . $sample
        );
    }

    /**
     * 卡券核销时创建订单（写入 `wx_submitted_info`），返回 lastInsertId。
     * W5 Phase 8：SubmissionService::redeemVoucher 事务内调用；事务边界仍由 service 负责。
     *
     * @param array $orderData 完整订单 row（含 order_number / openid / pay_* / order_state / 等）
     * @return int 自增主键 id
     */
    public function insertFromVoucherRedemption(array $orderData): int
    {
        return $this->insertOrderRow($orderData);
    }

    /**
     * 表单提交时创建待支付订单行（#410 提交即立单），返回 lastInsertId。
     *
     * @param array $orderData 完整订单 row（含 order_number / openid / pay_* / order_state / 等）
     * @return int 自增主键 id
     */
    public function insertPendingPayOrder(array $orderData): int
    {
        return $this->insertOrderRow($orderData);
    }

    /** @param array<string,mixed> $orderData */
    private function insertOrderRow(array $orderData): int
    {
        return (int) $this->db()->insert('wx_submitted_info', $orderData);
    }

    /**
     * 复投超驰（#412）：用户改动表单字段后重投时，把旧的未付待支付订单标记为已关闭，
     * 保证同一属主至多一笔可支付订单、且不拦截已被结算的行。
     *
     * @return int 影响行数；0 = 行不存在 / 非属主 / 已付或已关闭
     */
    public function cancelPendingPayOrder(string $orderNumber, string $openid): int
    {
        if ($openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return 0;
        }

        return (int) $this->db()->update('wx_submitted_info', [
            'order_state' => OrderState::CANCELED,
            'order_msg' => '已关闭',
        ], 'order_number = ? AND openid = ? AND (pay_time_stamp IS NULL OR pay_time_stamp = 0) AND (trade_state IS NULL OR trade_state != ?)', [
            $orderNumber,
            $openid,
            'SUCCESS',
        ]);
    }

    /**
     * #412 复投复用时刷新待支付订单的表单载荷（pay_* 列），只作用未付行。
     *
     * @param array<string,mixed> $fields 仅 pay_* / vip_days 字段
     * @return int 影响行数；0 = 行不存在 / 非属主 / 已付
     */
    public function updatePendingPayOrderFields(string $orderNumber, string $openid, array $fields): int
    {
        if ($openid === '' || $fields === [] || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return 0;
        }

        return (int) $this->db()->update(
            'wx_submitted_info',
            $fields,
            'order_number = ? AND openid = ? AND (pay_time_stamp IS NULL OR pay_time_stamp = 0)',
            [$orderNumber, $openid]
        );
    }

    /**
     * 支付确认时把提交即立的待支付订单行翻转为已付（#410）。
     *
     * WHERE 守卫保证只作用仍未付的待支付行：重复回调 / 补偿重放 / 已取消
     * 订单都不会被回退。返回影响行数（0 = 该行不是待支付状态或不存在）。
     */
    public function markPendingPayOrderPaid(string $orderNumber, int $paidTs, string $tradeMsg): int
    {
        if (!self::isValidSubmittedInfoOrderNumber($orderNumber) || $paidTs <= 0) {
            return 0;
        }

        return (int) $this->db()->update('wx_submitted_info', [
            'order_state' => OrderState::USING,
            'order_msg' => '生效中',
            'pay_time' => date('Y-m-d H:i:s', $paidTs),
            'pay_time_stamp' => $paidTs,
            'trade_state' => 'SUCCESS',
            'trade_msg' => $tradeMsg,
        ], 'order_number = ? AND (pay_time_stamp IS NULL OR pay_time_stamp = 0) AND (trade_state IS NULL OR trade_state != ?)', [
            $orderNumber,
            'SUCCESS',
        ]);
    }

    /**
     * 卡券核销复用提交即立的待支付订单行（#410）：同一 out_trade_no 不另立订单。
     *
     * @param array $fields 核销表单覆盖的 pay_* 字段与已付标记
     * @return int 影响行数；0 = 行不存在 / 已付（调用方应回退到 insert 路径）
     */
    public function completePendingOrderRedemption(string $orderNumber, string $openid, array $fields): int
    {
        if ($openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return 0;
        }

        return (int) $this->db()->update(
            'wx_submitted_info',
            $fields,
            'order_number = ? AND openid = ? AND (pay_time_stamp IS NULL OR pay_time_stamp = 0)',
            [$orderNumber, $openid]
        );
    }

    /**
     * 写入 GET 计算得到的订单状态快照。
     */
    public function updateNormalizedSnapshot(string $orderNumber, string $openid, array $updates): int
    {
        if ($orderNumber === '' || $openid === '' || empty($updates) || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return 0;
        }

        return (int) $this->db()->update('wx_submitted_info', $updates, 'order_number = ? AND openid = ?', [$orderNumber, $openid]);
    }

    public function attachOpenidIfEmptyByOrderNumber(string $orderNumber, string $openid): int
    {
        if ($orderNumber === '' || $openid === '') {
            return 0;
        }

        return (int) $this->db()->update(
            'wx_submitted_info',
            ['openid' => $openid],
            "order_number = ? AND (openid IS NULL OR openid = '')",
            [$orderNumber]
        );
    }

    /**
     * 售后申请乐观锁写入，兼容历史中文 "未申请" 状态。
     */
    public function markAftersalesApplied(
        string $orderNumber,
        string $openid,
        string $issueTypes,
        string $phone,
        string $description,
        string $requestType,
        $partialAmount
    ): int {
        if ($orderNumber === '' || $openid === '' || !self::isValidSubmittedInfoOrderNumber($orderNumber)) {
            return 0;
        }

        return (int) $this->db()->update('wx_submitted_info', [
            'aftersales_state' => AftersalesState::APPLIED,
            'aftersales_issue_type' => $issueTypes,
            'aftersales_contact_phone' => $phone,
            'aftersales_description' => $description,
            'aftersales_request' => $requestType,
            'aftersales_partial_amount' => $partialAmount,
            'aftersales_apply_time' => date('Y-m-d H:i:s'),
        ], 'order_number = ? AND openid = ? AND (aftersales_state = ? OR aftersales_state = ?)', [
            $orderNumber,
            $openid,
            AftersalesState::NOT_APPLIED,
            AftersalesState::LEGACY_NOT_APPLIED_CN,
        ]);
    }

    public function anonymizeByOpenid(string $openid): int
    {
        if ($openid === '') {
            return 0;
        }

        return (int) $this->db()->update('wx_submitted_info', [
            'pay_name' => '',
            'pay_number' => '',
            'pay_photos' => '',
            'pay_petname' => '',
            'pay_furcolor' => '',
            'pay_pettype' => '',
            'pay_petsex' => '',
            'pay_petsize' => '',
            'pay_losttime' => '',
            'pay_lostarea' => '',
            'pay_district' => '',
            'pay_lostlocation' => '',
            'pay_content' => '',
            'ai_polished_text' => null,
            'ai_polished_at' => null,
            'ai_polish_status' => null,
            'aftersales_issue_type' => null,
            'aftersales_contact_phone' => null,
            'aftersales_description' => null,
            'aftersales_request' => null,
            'aftersales_partial_amount' => null,
            'aftersales_apply_time' => null,
        ], 'openid = ?', [$openid]);
    }

    private static function isMissingSearchSubmittedAtColumn(Exception $e): bool
    {
        $msg = $e->getMessage();
        return stripos($msg, 'search_submitted_at') !== false
            && (stripos($msg, 'Unknown column') !== false || stripos($msg, 'no such column') !== false);
    }

    private static function isValidSubmittedInfoOrderNumber(string $orderNumber): bool
    {
        // 14 位日期 + 8 或 16 hex（2026-06 防枚举把随机后缀从 4 字节加宽到 8 字节），或 18 位纯数字。
        // 与 InputFilter::validateOrderNumber 的接受集对齐（订单详情/续付/同步/售后鉴权读取共用本守卫）；
        // 不接受 RF/RP 退款前缀——wx_submitted_info 的 order_number 永不带退款前缀。
        return preg_match('/^(?:\d{18}|\d{14}[0-9a-fA-F]{8}(?:[0-9a-fA-F]{8})?)$/', $orderNumber) === 1;
    }

    private static function buildDueForSearchSubmitSql(int $limit, bool $withSearchSubmittedMarker): string
    {
        $boundedLimit = max(1, min(200, $limit));
        $sql = "SELECT order_number FROM wx_submitted_info\n"
            . "                WHERE trade_state = 'SUCCESS'\n"
            . "                  AND order_state = 'USING'\n"
            . "                  AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = wx_submitted_info.order_number COLLATE utf8mb4_unicode_ci)\n"
            . "                  AND pay_time_stamp > UNIX_TIMESTAMP(NOW() - INTERVAL 24 HOUR)";
        if ($withSearchSubmittedMarker) {
            $sql .= "\n                  AND (search_submitted_at IS NULL OR search_submitted_at = 0)";
        }
        return $sql . "\n                LIMIT " . $boundedLimit;
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/AccountTerminationResult.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../PaymentOperations/PaymentMetadataCodec.php';
require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../PetMaterialDelivery/PrivateArtifactPurge.php';
require_once __DIR__ . '/../RefundRecords/RefundRequestRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';

final class AccountTerminationLifecycle
{
    private const RETENTION_FACTS = [
        '账号昵称和头像地址会被清除；草稿内容、订单中的姓名、电话、照片地址、宠物名称与详细寻宠内容、售后联系方式与描述会被清除或匿名化。',
        '已上传的图片文件当前不会随账号注销自动删除；已保存的原始图片链接可能仍可访问。',
        '订单、支付与退款的业务状态、账号关联标识，以及核对交易所需的宠物种类和省市等概括信息会保留。',
        '无法从现有记录证明属于该账号的独立支付联系方式不会按手机号批量删除。',
        '当前会话会结束，已注销的微信身份无法再次登录。',
    ];

    private Database $db;
    private AccountSubjectWriteGuard $subjectGuard;
    private OrderRepository $orders;
    private VoucherRepository $vouchers;
    private RefundRequestRepository $refunds;

    public function __construct(Database $db)
    {
        $this->db = $db;
        $this->subjectGuard = new AccountSubjectWriteGuard($db);
        $this->orders = new OrderRepository($db);
        $this->vouchers = new VoucherRepository($db);
        $this->refunds = new RefundRequestRepository($db);
    }

    public function preflight(string $openid): AccountTerminationResult
    {
        if (trim($openid) === '') {
            return $this->unavailable('暂时无法确认是否可以注销，请刷新后重试。');
        }
        try {
            $account = $this->readAccountRow($openid, false);
            if (!is_array($account) || (string) ($account['username'] ?? '') === '已注销') {
                return $this->unavailable('暂时无法确认是否可以注销，请刷新后重试。');
            }
            $draftIds = $this->findDraftIds($openid, false);
            $materialBlockers = $this->findMaterialAfterSalesBlockers($openid, false);
            $paymentIntents = $this->findOwnedPaymentIntents($openid, $draftIds, false);
            $pendingVouchers = $this->findOwnedPendingVouchers($openid, $draftIds, $paymentIntents, false);
            return $this->evaluateBlockers($openid, $draftIds, $paymentIntents, $pendingVouchers, $materialBlockers);
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountTerminationLifecycle::preflight] ' . $e->getMessage());
            return $this->unavailable('暂时无法确认是否可以注销，请刷新后重试。');
        }
    }

    public function terminate(string $openid): AccountTerminationResult
    {
        if (trim($openid) === '') {
            return $this->unavailable('暂时没有处理成功，请稍后再试。');
        }
        try {
            $this->db->beginTransaction();
            $this->subjectGuard->lockActiveAccount($openid);
            $draftIds = $this->findDraftIds($openid, true);
            $materialBlockers = $this->findMaterialAfterSalesBlockers($openid, true);
            $paymentIntents = $this->findOwnedPaymentIntents($openid, $draftIds, true);
            $pendingVouchers = $this->findOwnedPendingVouchers($openid, $draftIds, $paymentIntents, true);
            $result = $this->evaluateBlockers($openid, $draftIds, $paymentIntents, $pendingVouchers, $materialBlockers);
            if (!$result->isReady()) {
                $this->db->rollback();
                return $result;
            }

            $updated = (int) $this->db->update('wx_users', [
                'username' => '已注销',
                'avatar_url' => '',
                'admin_role' => null,
                'last_visit_time' => date('Y-m-d H:i:s'),
            ], 'openid = ?', [$openid]);
            if ($updated !== 1) {
                throw new RuntimeException('account termination marker update did not affect one row');
            }
            $this->anonymize($openid, $paymentIntents, $pendingVouchers);
            $this->db->commit();

            return new AccountTerminationResult('terminated', self::RETENTION_FACTS, '账号已注销');
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('default')->error('[AccountTerminationLifecycle::terminate] ' . $e->getMessage());
            return $this->unavailable('暂时没有处理成功，请稍后再试。');
        }
    }

    /**
     * @param array<int,int> $draftIds
     * @param array<int,array{id:int,out_trade_no:string,status:string}> $paymentIntents
     * @param array<int,array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string}> $pendingVouchers
     * @param array{open_case:bool,unsettled_refund:bool} $materialBlockers
     */
    private function evaluateBlockers(
        string $openid,
        array $draftIds,
        array $paymentIntents,
        array $pendingVouchers,
        array $materialBlockers
    ): AccountTerminationResult {
        $voucher = $this->vouchers->findTerminationBlockingVoucher($openid, $draftIds);
        if ($voucher !== null) {
            $reason = VoucherService::pendingBlockReason($voucher);
            if ($reason === VoucherService::PENDING_BLOCK_REFUNDING) {
                return new AccountTerminationResult(
                    'blocked',
                    self::RETENTION_FACTS,
                    '凭证退款正在处理中，请在退款完成后再申请注销。',
                    '/app/orders?status=aftersales',
                    '查看退款进度'
                );
            }
            if ($reason === VoucherService::PENDING_BLOCK_EXPIRED) {
                return new AccountTerminationResult(
                    'blocked',
                    self::RETENTION_FACTS,
                    '您有已过期的凭证，请先通过「联系我们」核对退款情况，再申请注销。',
                    '/app/user#account-menu-support',
                    '前往帮助与支持'
                );
            }
            return new AccountTerminationResult(
                'blocked',
                self::RETENTION_FACTS,
                '您还有待使用的凭证，请先填写或申请退款后再注销。',
                '/app/orders?status=pending_use',
                '前往待填写凭证'
            );
        }
        if ($this->orders->findDeletionBlockingOrderByOpenid($openid)) {
            return new AccountTerminationResult(
                'blocked',
                self::RETENTION_FACTS,
                '您还有进行中的订单，处理完成后即可注销。',
                '/app/orders',
                '前往我的订单'
            );
        }
        if ($materialBlockers['unsettled_refund']) {
            return new AccountTerminationResult(
                'blocked',
                self::RETENTION_FACTS,
                '您还有待退款或退款处理中的素材售后，请等待退款完成后再注销。',
                '/app/user/materials',
                '查看退款进度'
            );
        }
        if ($materialBlockers['open_case']) {
            return new AccountTerminationResult(
                'blocked',
                self::RETENTION_FACTS,
                '您还有处理中的素材售后，请等待处理完成后再注销。',
                '/app/user/materials',
                '查看售后进度'
            );
        }
        $paymentBlockerMessage = $this->paymentBlockerMessage($paymentIntents, $pendingVouchers);
        if ($paymentBlockerMessage !== '') {
            return new AccountTerminationResult(
                'blocked',
                self::RETENTION_FACTS,
                $paymentBlockerMessage,
                '/app/user#account-menu-support',
                '联系支持'
            );
        }

        return new AccountTerminationResult(
            'ready',
            self::RETENTION_FACTS,
            '当前没有待填写凭证或进行中订单，可以继续注销。'
        );
    }

    /** @return array<string,mixed>|null */
    private function readAccountRow(string $openid, bool $forUpdate): ?array
    {
        if ($openid === '') {
            return null;
        }

        $sql = 'SELECT openid, username FROM wx_users WHERE openid = ? LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->db->getRowStrict($sql, [$openid]);
        return is_array($row) ? $row : null;
    }

    /** @return array<int,int> */
    private function findDraftIds(string $openid, bool $forUpdate): array
    {
        if ($openid === '') {
            return [];
        }

        $sql = 'SELECT id FROM wx_drafts WHERE user_openid = ? ORDER BY id';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $rows = $this->db->getAllStrict($sql, [$openid]);
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        ksort($ids);
        return array_values($ids);
    }

    /**
     * Unsettled managed after-sales/refund duties must block termination:
     * anonymizing the delivery would make the refund approval lose its subject.
     *
     * @return array{open_case:bool,unsettled_refund:bool}
     */
    private function findMaterialAfterSalesBlockers(string $openid, bool $forUpdate): array
    {
        if ($openid === '') {
            return ['open_case' => false, 'unsettled_refund' => false];
        }

        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $openCase = $this->db->getRowStrict(
            'SELECT a.id FROM wx_pet_delivery_aftersales a '
            . 'INNER JOIN wx_pet_deliveries d ON d.id = a.delivery_id '
            . "WHERE d.owner_openid = ? AND a.status IN ('pending','processing') LIMIT 1" . $lock,
            [$openid]
        );
        $unsettledRefund = $this->db->getRowStrict(
            'SELECT a.id FROM wx_pet_delivery_aftersales a '
            . 'INNER JOIN wx_pet_deliveries d ON d.id = a.delivery_id '
            . 'LEFT JOIN wx_pet_delivery_refunds r ON r.delivery_id = d.id AND r.payment_intent_id = d.payment_intent_id '
            . "WHERE d.owner_openid = ? AND a.status = 'resolved' AND a.resolution_code = 'unable_to_deliver' "
            . "AND (r.id IS NULL OR r.status <> 'completed') LIMIT 1" . $lock,
            [$openid]
        );

        return [
            'open_case' => is_array($openCase),
            'unsettled_refund' => is_array($unsettledRefund),
        ];
    }

    private function unavailable(string $message): AccountTerminationResult
    {
        return new AccountTerminationResult(
            'unavailable',
            self::RETENTION_FACTS,
            $message,
            '/app/user',
            '刷新账户状态'
        );
    }

    /**
     * @param array<int,int> $draftIds
     * @return array<int,array{id:int,out_trade_no:string,status:string}>
     */
    private function findOwnedPaymentIntents(string $openid, array $draftIds, bool $forUpdate): array
    {
        $conditions = ['owner_openid = ?'];
        $params = [$openid];
        if ($draftIds !== []) {
            $conditions[] = 'draft_id IN (' . implode(',', array_fill(0, count($draftIds), '?')) . ')';
            array_push($params, ...$draftIds);
        }

        $sql = 'SELECT id, out_trade_no, status FROM wx_payment_intents WHERE '
            . implode(' OR ', $conditions) . ' ORDER BY id';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $rows = $this->db->getAllStrict($sql, $params);
        $intents = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $intents[$id] = [
                    'id' => $id,
                    'out_trade_no' => trim((string) ($row['out_trade_no'] ?? '')),
                    'status' => trim((string) ($row['status'] ?? '')),
                ];
            }
        }
        ksort($intents);
        return array_values($intents);
    }

    /**
     * @param array<int,int> $draftIds
     * @param array<int,array{id:int,out_trade_no:string,status:string}> $paymentIntents
     * @return array<int,array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string}>
     */
    private function findOwnedPendingVouchers(
        string $openid,
        array $draftIds,
        array $paymentIntents,
        bool $forUpdate
    ): array
    {
        $conditions = ['openid = ?'];
        $params = [$openid];
        $outTradeNos = $this->paymentIntentOrderNumbers($paymentIntents);
        if ($outTradeNos !== []) {
            $conditions[] = 'out_trade_no IN (' . implode(',', array_fill(0, count($outTradeNos), '?')) . ')';
            array_push($params, ...$outTradeNos);
        }

        $sql = 'SELECT id, out_trade_no, openid, status, callback_data FROM wx_pending_vouchers WHERE ('
            . implode(' OR ', $conditions) . ') ORDER BY id';
        $rows = $this->db->getAllStrict($sql, $params);
        foreach ($draftIds as $draftId) {
            if ($draftId <= 0) {
                continue;
            }
            $candidateSql = "SELECT id, out_trade_no, openid, status, callback_data FROM wx_pending_vouchers "
                . "WHERE (openid IS NULL OR openid = '') AND callback_data LIKE ? ORDER BY id";
            $candidates = $this->db->getAllStrict($candidateSql, ['%' . $draftId . '%']);
            foreach ($candidates as $candidate) {
                if ($this->pendingVoucherDraftId($candidate) === $draftId) {
                    $rows[] = $candidate;
                }
            }
        }
        $result = $this->normalizePendingVoucherRows($rows);
        if (!$forUpdate || $result === []) {
            return $result;
        }

        $ids = array_column($result, 'id');
        $lockedRows = $this->db->getAllStrict(
            'SELECT id, out_trade_no, openid, status, callback_data FROM wx_pending_vouchers WHERE id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id FOR UPDATE',
            $ids
        );
        $locked = $this->normalizePendingVoucherRows($lockedRows);
        if (count($locked) !== count($result)) {
            throw new RuntimeException('pending voucher ownership rows changed during termination');
        }
        foreach ($locked as $row) {
            if (!$this->pendingVoucherBelongsToSubject($row, $openid, $draftIds, $outTradeNos)) {
                throw new RuntimeException('pending voucher ownership changed during termination');
            }
        }

        return $locked;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string}>
     */
    private function normalizePendingVoucherRows(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $result[$id] = [
                'id' => $id,
                'out_trade_no' => trim((string) ($row['out_trade_no'] ?? '')),
                'openid' => trim((string) ($row['openid'] ?? '')),
                'status' => (string) ($row['status'] ?? ''),
                'callback_data' => (string) ($row['callback_data'] ?? ''),
            ];
        }
        ksort($result);
        return array_values($result);
    }

    /**
     * @param array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string} $row
     * @param array<int,int> $draftIds
     * @param array<int,string> $outTradeNos
     */
    private function pendingVoucherBelongsToSubject(
        array $row,
        string $openid,
        array $draftIds,
        array $outTradeNos
    ): bool {
        if ($row['openid'] !== '' && $openid !== '' && hash_equals($openid, $row['openid'])) {
            return true;
        }
        if ($row['out_trade_no'] !== '' && in_array($row['out_trade_no'], $outTradeNos, true)) {
            return true;
        }

        $draftId = $this->pendingVoucherDraftId($row);
        return $draftId > 0 && in_array($draftId, $draftIds, true);
    }

    /**
     * @param array<int,array{id:int,out_trade_no:string,status:string}> $paymentIntents
     * @param array<int,array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string}> $pendingVouchers
     */
    private function paymentBlockerMessage(array $paymentIntents, array $pendingVouchers): string
    {
        foreach ($pendingVouchers as $pendingVoucher) {
            if (in_array($pendingVoucher['status'], ['pending', 'failed'], true)) {
                return '您还有支付结果正在处理或需要人工核对，请先联系支持确认后再注销。';
            }
        }

        $outTradeNos = $this->paymentIntentOrderNumbers($paymentIntents);
        if ($outTradeNos === []) {
            return $paymentIntents !== []
                ? '暂时无法确认支付请求状态，请先联系支持确认后再注销。'
                : '';
        }
        $rows = $this->db->getAllStrict(
            'SELECT out_trade_no FROM wx_voucher WHERE out_trade_no IN ('
                . implode(',', array_fill(0, count($outTradeNos), '?')) . ')',
            $outTradeNos
        );
        $resolved = [];
        foreach ($rows as $row) {
            $outTradeNo = trim((string) ($row['out_trade_no'] ?? ''));
            if ($outTradeNo !== '') {
                $resolved[$outTradeNo] = true;
            }
        }
        $managedRows = $this->db->getAllStrict(
            'SELECT d.out_trade_no FROM wx_pet_deliveries d INNER JOIN wx_payment_intents p '
            . 'ON p.out_trade_no = d.out_trade_no WHERE p.out_trade_no IN ('
            . implode(',', array_fill(0, count($outTradeNos), '?')) . ') '
            . "AND d.status <> 'awaiting_payment'",
            $outTradeNos
        );
        foreach ($managedRows as $row) {
            $outTradeNo = trim((string) ($row['out_trade_no'] ?? ''));
            if ($outTradeNo !== '') {
                $resolved[$outTradeNo] = true;
            }
        }
        foreach ($paymentIntents as $paymentIntent) {
            $outTradeNo = $paymentIntent['out_trade_no'];
            if ($outTradeNo !== '' && isset($resolved[$outTradeNo])) {
                continue;
            }
            if ($paymentIntent['status'] === 'created') {
                return '检测到尚未确认关闭的支付请求。为避免遗漏已付款结果，请先联系支持核对后再注销。';
            }
            return '您还有支付结果尚未完成交付或核对，请先联系支持确认后再注销。';
        }
        return '';
    }

    /**
     * @param array<int,array{id:int,out_trade_no:string,status:string}> $paymentIntents
     * @return array<int,string>
     */
    private function paymentIntentOrderNumbers(array $paymentIntents): array
    {
        $outTradeNos = [];
        foreach ($paymentIntents as $paymentIntent) {
            $outTradeNo = trim((string) ($paymentIntent['out_trade_no'] ?? ''));
            if ($outTradeNo !== '') {
                $outTradeNos[$outTradeNo] = $outTradeNo;
            }
        }
        ksort($outTradeNos);
        return array_values($outTradeNos);
    }

    /**
     * @param array<int,array{id:int,out_trade_no:string,status:string}> $paymentIntents
     * @param array<int,array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string}> $pendingVouchers
     */
    private function anonymize(string $openid, array $paymentIntents, array $pendingVouchers): void
    {
        $this->db->update('wx_drafts', [
            'status' => 'deleted',
            'data' => '{}',
            'preview_image' => null,
        ], 'user_openid = ?', [$openid]);
        $this->orders->anonymizeByOpenid($openid);
        $this->refunds->anonymizeByOpenid($openid);
        $this->refunds->anonymizeByVoucherSubjectOpenid($openid);
        $this->vouchers->anonymizeByOpenid($openid);
        $this->anonymizeMaterialDeliveryOwnership($openid);
        $this->db->delete('wx_sms_verifications', 'request_openid = ?', [$openid]);
        $this->anonymizeProcessedPendingVouchers($pendingVouchers);
        foreach ($paymentIntents as $paymentIntent) {
            $this->db->update('wx_payment_intents', [
                'phone' => '',
            ], 'id = ?', [$paymentIntent['id']]);
        }
    }

    /**
     * A completed refund keeps its unable_to_deliver case as financial evidence;
     * only personal free text is removed. Any still-unresolved duty fails closed.
     *
     * @param array<int,int> $deliveryIds
     * @return array<int,int> delivery id => retained after-sales case id
     */
    private function preserveCompletedRefundCases(array $deliveryIds): array
    {
        if ($deliveryIds === []) {
            return [];
        }

        $rows = $this->db->getAllStrict(
            'SELECT a.id, a.delivery_id, a.status, a.resolution_code, r.status AS refund_status, r.aftersales_case_id '
            . 'FROM wx_pet_delivery_aftersales a '
            . 'INNER JOIN wx_pet_deliveries d ON d.id = a.delivery_id '
            . 'LEFT JOIN wx_pet_delivery_refunds r ON r.delivery_id = d.id AND r.payment_intent_id = d.payment_intent_id '
            . 'WHERE a.delivery_id IN (' . implode(',', array_fill(0, count($deliveryIds), '?')) . ')',
            $deliveryIds
        );
        $preserved = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $caseId = (int) ($row['id'] ?? 0);
            $deliveryId = (int) ($row['delivery_id'] ?? 0);
            $status = (string) ($row['status'] ?? '');
            $resolution = (string) ($row['resolution_code'] ?? '');
            $refundStatus = (string) ($row['refund_status'] ?? '');
            if ($status !== 'resolved') {
                throw new RuntimeException('material after-sales case became unresolved during termination');
            }
            if ($refundStatus === 'completed') {
                if ($caseId > 0 && $deliveryId > 0) {
                    $preserved[$deliveryId] = (int) ($row['aftersales_case_id'] ?? $caseId);
                }
                continue;
            }
            if ($resolution === 'unable_to_deliver') {
                throw new RuntimeException('material refund obligation became unresolved during termination');
            }
        }

        return $preserved;
    }

    private function anonymizeMaterialDeliveryOwnership(string $openid): void
    {
        $deliveries = $this->db->getAllStrict(
            'SELECT d.id, j.artifact_ref FROM wx_pet_deliveries d '
            . 'LEFT JOIN wx_pet_delivery_jobs j ON j.delivery_id = d.id '
            . 'WHERE d.owner_openid = ? FOR UPDATE',
            [$openid]
        );
        $deliveryIds = [];
        foreach ($deliveries as $delivery) {
            if (!is_array($delivery) || (int) ($delivery['id'] ?? 0) <= 0) {
                continue;
            }
            $deliveryId = (int) $delivery['id'];
            $deliveryIds[$deliveryId] = true;
            $artifactRef = trim((string) ($delivery['artifact_ref'] ?? ''));
            if ($artifactRef !== '') {
                (new PrivateArtifactPurge($this->db))->enqueue($artifactRef);
            }
        }
        $preservedCases = $this->preserveCompletedRefundCases(array_keys($deliveryIds));
        foreach (array_keys($deliveryIds) as $deliveryId) {
            $this->db->delete(
                'wx_pet_delivery_binding_candidates',
                'delivery_id = ?',
                [$deliveryId]
            );
            $this->db->delete(
                'wx_pet_delivery_escalations',
                'delivery_id = ?',
                [$deliveryId]
            );
            if (isset($preservedCases[$deliveryId])) {
                $this->db->update(
                    'wx_pet_delivery_aftersales',
                    [
                        'request_message' => '',
                        'user_message' => null,
                        'admin_note' => null,
                        'decision_note' => null,
                    ],
                    'delivery_id = ?',
                    [$deliveryId]
                );
            } else {
                $this->db->delete(
                    'wx_pet_delivery_aftersales',
                    'delivery_id = ?',
                    [$deliveryId]
                );
            }
            $this->db->delete(
                'wx_pet_delivery_clues',
                'delivery_id = ?',
                [$deliveryId]
            );
            $this->db->delete(
                'wx_pet_delivery_version_actions',
                'delivery_id = ?',
                [$deliveryId]
            );
            $this->db->delete(
                'wx_pet_delivery_public_expiry_reminders',
                'delivery_id = ?',
                [$deliveryId]
            );
            $this->db->delete(
                'wx_pet_delivery_jobs',
                'delivery_id = ?',
                [$deliveryId]
            );
            $this->db->delete(
                'wx_pet_delivery_versions',
                'delivery_id = ?',
                [$deliveryId]
            );
            $this->db->update(
                'wx_pet_deliveries',
                [
                    'owner_openid' => null,
                    'contact_phone' => '',
                    'status' => 'closed',
                    'public_id' => null,
                    'public_contact_enabled' => 0,
                    'expires_at' => null,
                ],
                'id = ? AND owner_openid = ?',
                [$deliveryId, $openid]
            );
        }
    }

    /** @param array<int,array{id:int,out_trade_no:string,openid:string,status:string,callback_data:string}> $rows */
    private function anonymizeProcessedPendingVouchers(array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['status'] !== 'processed') {
                throw new RuntimeException('unresolved pending voucher reached anonymization');
            }
            $callback = json_decode($row['callback_data'], true);
            if (!is_array($callback)) {
                throw new RuntimeException('processed pending voucher callback is not a JSON object');
            }
            $json = json_encode($this->sanitizePendingVoucherCallback($callback), JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new RuntimeException('processed pending voucher callback anonymization failed');
            }
            $updated = (int) $this->db->update('wx_pending_vouchers', [
                'openid' => '',
                'callback_data' => $json,
            ], 'id = ?', [$row['id']]);
            if ($updated !== 1) {
                throw new RuntimeException('processed pending voucher anonymization did not affect one row');
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function pendingVoucherDraftId(array $row): int
    {
        $callbackDataJson = (string) ($row['callback_data'] ?? '');
        if ($callbackDataJson === '') {
            return 0;
        }
        $callbackData = json_decode($callbackDataJson, true);
        if (!is_array($callbackData)) {
            return 0;
        }

        $attachData = null;
        if (isset($callbackData['attach_data']) && is_array($callbackData['attach_data'])) {
            $attachData = $callbackData['attach_data'];
        } elseif (isset($callbackData['options']) && is_array($callbackData['options'])) {
            $attachData = $callbackData['options'];
        } elseif (isset($callbackData['passback_params']) && is_string($callbackData['passback_params'])) {
            $attachData = PaymentMetadataCodec::decode(urldecode($callbackData['passback_params']));
        } elseif (isset($callbackData['attach']) && is_string($callbackData['attach'])) {
            $attachData = PaymentMetadataCodec::decode($callbackData['attach']);
        } elseif (isset($callbackData['draft_id'])) {
            $attachData = ['draft_id' => (int) $callbackData['draft_id']];
        }

        return is_array($attachData) ? max(0, (int) ($attachData['draft_id'] ?? 0)) : 0;
    }

    /** @param array<string,mixed> $callback @return array<string,mixed> */
    private function sanitizePendingVoucherCallback(array $callback): array
    {
        foreach ($callback as $key => $value) {
            $key = (string) $key;
            if ($key === 'openid' || in_array($key, ['buyer_id', 'buyer_open_id', 'buyer_logon_id'], true)) {
                $callback[$key] = '';
                continue;
            }
            if (in_array($key, ['phone', 'user_phone'], true)) {
                $callback[$key] = '';
                continue;
            }
            if ($key === 'draft_id') {
                $callback[$key] = null;
                continue;
            }
            if ($key === 'attach' && is_string($value)) {
                $callback[$key] = $this->sanitizedPendingVoucherAttach($value);
                continue;
            }
            if ($key === 'passback_params' && is_string($value)) {
                $callback[$key] = urlencode($this->sanitizedPendingVoucherAttach(urldecode($value)));
                continue;
            }
            if (is_array($value)) {
                $callback[$key] = $this->sanitizePendingVoucherCallback($value);
            }
        }
        return $callback;
    }

    private function sanitizedPendingVoucherAttach(string $raw): string
    {
        $attach = PaymentMetadataCodec::decode($raw);
        $params = [];
        if (!empty($attach['auto_use'])) {
            $params['au'] = '1';
        }
        if ((string) $attach['species'] !== '') {
            $params['sp'] = (string) $attach['species'];
        }
        return $params === [] ? 'pay' : http_build_query($params);
    }
}

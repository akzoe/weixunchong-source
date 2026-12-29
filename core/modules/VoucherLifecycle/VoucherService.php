<?php

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/VoucherEntity.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';

class VoucherService
{
    public const PENDING_BLOCK_USED = 'used';
    public const PENDING_BLOCK_REFUNDED = 'refunded';
    public const PENDING_BLOCK_REFUNDING = 'refunding';
    public const PENDING_BLOCK_EXPIRED = 'expired';
    public const PENDING_BLOCK_INVALID = 'invalid';

    public const EXPIRE_GRACE_SECONDS = 5;
    private const VOUCHER_ENTITY_COLUMNS = 'id, voucher_code, user_openid, user_phone, plan_type, price, status, purchase_time, expire_time, use_time, order_id, draft_id, refund_time, wx_transaction_id, wx_refund_id, source, ip, created_at, updated_at, auto_use, auto_use_species';

    /** Generate a voucher code while excluding visually ambiguous characters. */
    private static function generateCode($prefix = 'XC', $length = 8)
    {
        $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = $prefix;
        $max = strlen($chars) - 1;

        for ($i = 0; $i < $length; $i++) {
            $code .= $chars[random_int(0, $max)];
        }

        return $code;
    }

    private static function generateUniqueCode($db, $prefix = 'XC', $maxAttempts = 10)
    {
        for ($i = 0; $i < $maxAttempts; $i++) {
            $code = self::generateCode($prefix);
            if (!$db->getRow('SELECT id FROM wx_voucher WHERE voucher_code = ?', [$code])) {
                return $code;
            }
        }

        Logger::channel('voucher')->warning("[VoucherHelper] generateUniqueCode 失败 - 尝试 {$maxAttempts} 次后仍无法生成唯一卡券码");
        return null;
    }

    public static function generateOrderNumber($prefix = '')
    {
        return $prefix . date('YmdHis') . bin2hex(random_bytes(8));
    }

    public static function generateRefundNumber()
    {
        return self::generateOrderNumber('RF');
    }

    public static function validateCodeFormat($code)
    {
        return preg_match('/^XC[A-Z0-9]{8}$/', $code) === 1;
    }

    public static function getPlanConfig($planType = null)
    {
        if ($planType === null) {
            return ConfigLoader::getPlans();
        }

        $plan = ConfigLoader::getPlans($planType);
        return !empty($plan) ? $plan : null;
    }

    /** @return array{redemption_expiry:string,service_days:int} */
    public static function timingForDisplay(array $voucher): array
    {
        $plan = self::getPlanConfig((string) ($voucher['plan_type'] ?? ''));
        return [
            'redemption_expiry' => (string) ($voucher['expire_time'] ?? ''),
            'service_days' => (int) ($plan['days'] ?? 0),
        ];
    }

    private static function getPlanTypeByPrice($price)
    {
        $price = (string) floatval($price);
        foreach (self::getPlanConfig() as $planType => $config) {
            if (isset($config['price']) && self::priceEquals($price, (string) floatval($config['price']))) {
                return $planType;
            }
        }

        Logger::channel('voucher')->warning("[VoucherHelper] getPlanTypeByPrice 无法匹配价格: {$price}");
        return null;
    }

    private static function validatePaymentAmount($planType, $paidAmount)
    {
        $planConfig = self::getPlanConfig($planType);
        if (!$planConfig || !isset($planConfig['price'])) {
            return false;
        }

        $paidAmount = floatval($paidAmount);
        if ($paidAmount <= 0 || is_nan($paidAmount) || is_infinite($paidAmount)) {
            return false;
        }

        return self::priceEquals((string) $paidAmount, (string) $planConfig['price']);
    }

    public static function pendingBlockReason(array $voucher, ?int $now = null): ?string
    {
        $status = (string) ($voucher['status'] ?? '');
        if ($status !== VoucherStatus::PENDING) {
            $reasons = [
                VoucherStatus::USED => self::PENDING_BLOCK_USED,
                VoucherStatus::REFUNDED => self::PENDING_BLOCK_REFUNDED,
                VoucherStatus::REFUNDING => self::PENDING_BLOCK_REFUNDING,
                VoucherStatus::EXPIRED => self::PENDING_BLOCK_EXPIRED,
            ];
            return $reasons[$status] ?? self::PENDING_BLOCK_INVALID;
        }
        if (!empty($voucher['expire_time']) && strtotime($voucher['expire_time']) < ($now ?? time()) - self::EXPIRE_GRACE_SECONDS) {
            return self::PENDING_BLOCK_EXPIRED;
        }
        return null;
    }

    public static function assertPending(array $voucher, string $action = '使用'): void
    {
        $reason = self::pendingBlockReason($voucher);
        if ($reason === null) {
            return;
        }
        $statusMessages = [
            self::PENDING_BLOCK_USED => '该凭证已被使用',
            self::PENDING_BLOCK_REFUNDED => '该凭证已退款',
            self::PENDING_BLOCK_REFUNDING => '该凭证退款中',
            self::PENDING_BLOCK_EXPIRED => '该凭证已过期',
            self::PENDING_BLOCK_INVALID => '该凭证状态异常',
        ];
        throw new Exception("无法{$action}: " . $statusMessages[$reason]);
    }

    /**
     * B2 Pilot: 按 voucher_code 查询并返回强类型 `VoucherEntity`。
     *
     * 与 VoucherController::findVoucher 语义对齐：openid 优先，无 openid 时
     * 用 phone scope 查询，两者都空返 null。
     *
     * 新代码推荐使用此方法；旧代码可继续 `Database::getRow(... FROM wx_voucher ...)`
     * 直到自然淘汰。不支持 FOR UPDATE（锁场景暂留原 array 路径）。
     */
    public static function getByCode(string $code, ?string $openid = null, ?string $phone = null): ?VoucherEntity
    {
        if ($code === '') {
            return null;
        }

        if ($openid !== null && $openid !== '') {
            $db = Database::getInstance();
            $row = $db->getRow(
                'SELECT ' . self::VOUCHER_ENTITY_COLUMNS . ' FROM wx_voucher WHERE voucher_code = ? AND user_openid = ?',
                [$code, $openid]
            );
        } elseif ($phone !== null && $phone !== '') {
            $db = Database::getInstance();
            $row = $db->getRow(
                'SELECT ' . self::VOUCHER_ENTITY_COLUMNS . ' FROM wx_voucher WHERE voucher_code = ? AND user_phone = ?',
                [$code, $phone]
            );
        } else {
            return null;
        }

        return $row ? VoucherEntity::fromRow($row) : null;
    }

    public static function createVoucher($openid, $amount, $transactionId, $source, $orderNumber = '', $userIp = null, $userPhone = '', $options = [])
    {
        $amount = floatval($amount);
        if ($amount <= 0 || $amount > 999999.99 || is_nan($amount) || is_infinite($amount)) {
            $amountLabel = is_nan($amount) ? 'NaN' : (is_infinite($amount) ? 'INF' : (string)$amount);
            Logger::channel('voucher')->error("[VoucherService] createVoucher 金额无效: {$amountLabel}");
            return ['success' => false, 'voucher_code' => '', 'msg' => '金额无效'];
        }

        if (empty($transactionId)) {
            Logger::channel('voucher')->error('[VoucherService] createVoucher 参数缺失: txn=' . LogSanitizer::transactionId($transactionId));
            return ['success' => false, 'voucher_code' => '', 'msg' => '参数缺失'];
        }

        // 截断字符串防止超长输入；openid 允许为空（H5 匿名付款，稍后绑定）
        $openid = mb_substr((string)$openid, 0, 64);
        $transactionId = mb_substr((string)$transactionId, 0, 64);
        $orderNumber = mb_substr((string)$orderNumber, 0, 64);
        $source = mb_substr((string)$source, 0, 32);

        $allowedSources = ['wechat', 'wechat_pay', 'wechat_jsapi', 'wechat_h5', 'wechat_pc', 'wechat_active_query', 'alipay', 'manual'];
        if (!in_array($source, $allowedSources, true)) {
            Logger::channel('voucher')->error("[VoucherService] createVoucher 无效 source: {$source}");
            return ['success' => false, 'voucher_code' => '', 'msg' => '参数错误'];
        }

        $db = Database::getInstance();

        // 死锁/竞态重试：最多 3 次，指数退避
        // QXS F2-7 (LOW · Reviewed 2026-04-26): usleep 阻塞 FPM worker 累计 ≤ 300ms。
        //   生产 deadlock 极罕见（MySQL InnoDB 自动检测后立即释放一方），可接受。
        //   未来若进入秒杀级并发场景，改为入补偿队列异步处理。
        $maxRetries = 3;
        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $result = self::attemptCreateVoucher($db, $openid, $amount, $transactionId, $source, $orderNumber, $userIp, $userPhone, $options);
            if ($result !== null) {
                return $result;
            }
            // 死锁或锁等待超时，退避后重试
            if ($attempt < $maxRetries) {
                usleep($attempt * 100000); // 100ms, 200ms
            }
        }

        Logger::channel('voucher')->error('[VoucherService] createVoucher 重试耗尽 - order=' . LogSanitizer::orderNumber($orderNumber) . ', txn=' . LogSanitizer::transactionId($transactionId));
        return ['success' => false, 'voucher_code' => '', 'msg' => '卡券创建失败，请稍后重试'];
    }

    /**
     * 单次创建尝试。成功或永久失败返回 array，可重试异常返回 null。
     */
    private static function attemptCreateVoucher($db, $openid, $amount, $transactionId, $source, $orderNumber, $userIp, $userPhone = '', $options = []): ?array
    {
        try {
            $db->beginTransaction();

            $subject = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
                (string) $openid,
                (string) $userPhone,
                (string) $orderNumber,
                (int) ($options['draft_id'] ?? 0)
            );
            $openid = $subject['openid'];
            $userPhone = $subject['phone'];
            if ($subject['draft_id'] > 0) {
                $options['draft_id'] = $subject['draft_id'];
            } else {
                unset($options['draft_id']);
            }

            // 幂等：行锁防并发重复发放（wx_transaction_id / out_trade_no 双键查重）
            $reprint = self::findReprintByIdempotencyKeys($db, $transactionId, $orderNumber);
            if ($reprint !== null) {
                $db->commit();
                return $reprint;
            }

            $orderNumber = trim((string) $orderNumber);

            $planType = self::getPlanTypeByPrice($amount);
            if (!$planType) {
                throw new Exception("无法匹配套餐 (金额: {$amount})");
            }
            if (!self::validatePaymentAmount($planType, $amount)) {
                throw new Exception("金额校验失败");
            }

            $voucherCode = self::generateUniqueCode($db);
            if (!$voucherCode) {
                throw new Exception("生成卡券码失败");
            }

            $planConfig = self::getPlanConfig($planType);
            $voucherDays = $planConfig['voucher_days'] ?? 30;

            [$data, $autoUse, $autoUseSpecies] = self::buildVoucherRow(
                $voucherCode, $openid, $amount, $planType, $voucherDays,
                $transactionId, $orderNumber, $source, $userIp, $userPhone, $options
            );

            $insertId = $db->insert('wx_voucher', $data);
            if (!$insertId) {
                throw new Exception("数据库插入失败");
            }

            $db->commit();
            Logger::channel('voucher')->info('[VoucherService] createVoucher 成功: code=' . LogSanitizer::voucherCode($voucherCode) . ", plan={$planType}, order=" . LogSanitizer::orderNumber($orderNumber) . ($autoUse ? ", auto_use=1, species={$autoUseSpecies}" : ''));

            return ['success' => true, 'voucher_code' => $voucherCode, 'msg' => '发放成功', 'is_reprint' => false, 'auto_use' => $autoUse, 'auto_use_species' => $autoUseSpecies];

        } catch (Exception $e) {
            return self::handleCreateVoucherException($db, $e, $transactionId, $orderNumber, $openid);
        }
    }

    /**
     * 幂等查重：先按 wx_transaction_id，再按 out_trade_no（均 FOR UPDATE 持锁）。
     * 命中返回 is_reprint 结果，未命中返回 null。调用方负责 commit。
     * @return array{success:true, voucher_code:string, msg:string, is_reprint:true}|null
     */
    private static function findReprintByIdempotencyKeys($db, $transactionId, $orderNumber): ?array
    {
        $existing = $db->getRow(
            "SELECT voucher_code FROM wx_voucher WHERE wx_transaction_id = ? FOR UPDATE",
            [$transactionId]
        );
        if ($existing) {
            return ['success' => true, 'voucher_code' => $existing['voucher_code'], 'msg' => '卡券已存在', 'is_reprint' => true];
        }

        $orderNumber = trim((string) $orderNumber);
        if ($orderNumber !== '') {
            $existingByOrder = $db->getRow(
                "SELECT voucher_code FROM wx_voucher WHERE out_trade_no = ? FOR UPDATE",
                [$orderNumber]
            );
            if ($existingByOrder) {
                return ['success' => true, 'voucher_code' => $existingByOrder['voucher_code'], 'msg' => '卡券已存在', 'is_reprint' => true];
            }
        }

        return null;
    }

    /**
     * 组装 wx_voucher 插入行，处理可选字段（手机号 / 草稿关联 / 自动核销物种）。
     * @return array{0:array<string,mixed>, 1:int, 2:string} [插入数据, autoUse, autoUseSpecies]
     */
    private static function buildVoucherRow(string $voucherCode, $openid, $amount, string $planType, $voucherDays, $transactionId, $orderNumber, $source, $userIp, $userPhone, array $options): array
    {
        $data = [
            'voucher_code' => $voucherCode,
            'user_openid' => $openid !== '' ? $openid : null,
            'plan_type' => $planType,
            'price' => $amount,
            'status' => 'pending',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', strtotime("+{$voucherDays} days")),
            'wx_transaction_id' => $transactionId,
            'out_trade_no' => $orderNumber,
            'source' => $source,
            'payment_channel' => $source === 'alipay' ? 'alipay' : (strpos($source, 'wechat') === 0 ? 'wechat' : null),
            'ip' => $userIp ?: '0.0.0.0'
        ];
        if (!empty($userPhone)) {
            $data['user_phone'] = mb_substr((string)$userPhone, 0, 20);
        }

        // 草稿关联（用于转化追踪）
        if (!empty($options['draft_id'])) {
            $data['draft_id'] = (int)$options['draft_id'];
        }

        // 自动核销标志（Phase A 流程简化）
        $autoUse = !empty($options['auto_use']) ? 1 : 0;
        $autoUseSpecies = '';
        if ($autoUse && !empty($options['species'])) {
            $autoUseSpecies = strtoupper(mb_substr((string)$options['species'], 0, 10));
            if (!in_array($autoUseSpecies, ['CAT', 'DOG'], true)) {
                $autoUseSpecies = '';
            }
        }
        $data['auto_use'] = $autoUse;
        if ($autoUseSpecies !== '') {
            $data['auto_use_species'] = $autoUseSpecies;
        }

        return [$data, $autoUse, $autoUseSpecies];
    }

    /**
     * 创建失败异常分类：UNIQUE 冲突回查既有（幂等重复），死锁/锁超时返回 null 触发重试，
     * 其余记日志返回失败结果。
     * @return array{success:bool, voucher_code:string, msg:string, is_reprint?:bool}|null
     */
    private static function handleCreateVoucherException($db, Exception $e, $transactionId, $orderNumber, $openid): ?array
    {
        if ($db->inTransaction()) {
            $db->rollback();
        }
        $msg = $e->getMessage();

        // UNIQUE 约束冲突 = 幂等重复，查询已存在记录返回。
        // 与 findReprintByIdempotencyKeys 对称：先按 wx_transaction_id，未命中再按 out_trade_no
        // （并发窗口下另一事务可能已占用相同 out_trade_no 而 transaction_id 不同）。
        if (strpos($msg, 'Duplicate entry') !== false || $e->getCode() == 1062) {
            $existing = $db->getRow(
                "SELECT voucher_code FROM wx_voucher WHERE wx_transaction_id = ?",
                [$transactionId]
            );
            $orderNumber = trim((string) $orderNumber);
            if (!$existing && $orderNumber !== '') {
                $existing = $db->getRow(
                    "SELECT voucher_code FROM wx_voucher WHERE out_trade_no = ?",
                    [$orderNumber]
                );
            }
            if ($existing) {
                return ['success' => true, 'voucher_code' => $existing['voucher_code'], 'msg' => '卡券已存在', 'is_reprint' => true];
            }
        }

        // subject 快照漂移、死锁或锁等待超时 → 从 account 锁开始重试。
        if ($msg === AccountSubjectWriteGuard::SUBJECT_CHANGED
            || strpos($msg, 'Deadlock') !== false || strpos($msg, 'Lock wait timeout') !== false
            || $e->getCode() == 1213 || $e->getCode() == 1205) {
            Logger::channel('voucher')->warning('[VoucherService] subject 变化或锁冲突，将重试 - order=' . LogSanitizer::orderNumber($orderNumber));
            return null;
        }

        Logger::channel('voucher')->error('[VoucherService] createVoucher 失败 - order=' . LogSanitizer::orderNumber($orderNumber) . ', openid=' . LogSanitizer::openid($openid) . " - Exception: {$msg} in {$e->getFile()}:{$e->getLine()}");
        return ['success' => false, 'voucher_code' => '', 'msg' => '卡券创建失败，请稍后重试'];
    }

    private static function priceEquals($a, $b): bool
    {
        return (int) round((float) $a * 100) === (int) round((float) $b * 100);
    }
}

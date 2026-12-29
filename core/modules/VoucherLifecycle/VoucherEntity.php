<?php
/**
 * VoucherEntity — `wx_voucher` 表的值对象。
 *
 * B2 Pilot 目标：
 * - 用强类型属性代替 `$row['voucher_code']` 之类的 array-key 访问，IDE 可跳转
 * - `fromRow()` 作为从 DB row 构造的工厂；`toArray()` 反向输出，保持 view/json
 *   兼容性（字段名与数据库 snake_case 一致）
 *
 * 设计取舍（最小必要原则）：
 * - 仅描述字段，不做业务逻辑（validation / 状态转换 / 查询均留在 Service / Helper）
 * - 属性 public 可读写，依赖调用方自律；后续需要可升级为 getter
 * - 日期字段保留 string（MySQL 'Y-m-d H:i:s'），不强制 DateTime，避免与既有
 *   代码（直接 `echo $voucher['expire_time']`）不兼容
 */
class VoucherEntity
{
    public int $id = 0;
    public string $voucherCode = '';
    public ?string $userOpenid = null;
    public ?string $userPhone = null;
    public string $planType = '';
    public float $price = 0.0;
    public string $status = 'pending';
    public ?string $purchaseTime = null;
    public ?string $expireTime = null;
    public ?string $useTime = null;
    public ?int $orderId = null;
    public ?int $draftId = null;
    public ?string $refundTime = null;
    public ?string $wxTransactionId = null;
    public ?string $wxRefundId = null;
    public string $source = 'buy';
    public ?string $ip = null;
    public ?string $createdAt = null;
    public ?string $updatedAt = null;
    public int $autoUse = 0;
    public ?string $autoUseSpecies = null;

    /**
     * 从数据库 row（snake_case）构造。缺字段取安全默认；空字符串 → null（对可空字段）。
     */
    public static function fromRow(array $row): self
    {
        $e = new self();
        $e->id               = (int) ($row['id'] ?? 0);
        $e->voucherCode      = (string) ($row['voucher_code'] ?? '');
        $e->userOpenid       = self::nullableString($row['user_openid'] ?? null);
        $e->userPhone        = self::nullableString($row['user_phone'] ?? null);
        $e->planType         = (string) ($row['plan_type'] ?? '');
        $e->price            = (float) ($row['price'] ?? 0);
        $e->status           = (string) ($row['status'] ?? 'pending');
        $e->purchaseTime     = self::nullableString($row['purchase_time'] ?? null);
        $e->expireTime       = self::nullableString($row['expire_time'] ?? null);
        $e->useTime          = self::nullableString($row['use_time'] ?? null);
        $e->orderId          = self::nullableInt($row['order_id'] ?? null);
        $e->draftId          = self::nullableInt($row['draft_id'] ?? null);
        $e->refundTime       = self::nullableString($row['refund_time'] ?? null);
        $e->wxTransactionId  = self::nullableString($row['wx_transaction_id'] ?? null);
        $e->wxRefundId       = self::nullableString($row['wx_refund_id'] ?? null);
        $e->source           = (string) ($row['source'] ?? 'buy');
        $e->ip               = self::nullableString($row['ip'] ?? null);
        $e->createdAt        = self::nullableString($row['created_at'] ?? null);
        $e->updatedAt        = self::nullableString($row['updated_at'] ?? null);
        $e->autoUse          = (int) ($row['auto_use'] ?? 0);
        $e->autoUseSpecies   = self::nullableString($row['auto_use_species'] ?? null);
        return $e;
    }

    /**
     * 反向输出为 snake_case array，保持与原 DB row 形态一致，便于逐步迁移
     * （view / json response 无需同步修改）。
     */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'voucher_code'       => $this->voucherCode,
            'user_openid'        => $this->userOpenid,
            'user_phone'         => $this->userPhone,
            'plan_type'          => $this->planType,
            'price'              => $this->price,
            'status'             => $this->status,
            'purchase_time'      => $this->purchaseTime,
            'expire_time'        => $this->expireTime,
            'use_time'           => $this->useTime,
            'order_id'           => $this->orderId,
            'draft_id'           => $this->draftId,
            'refund_time'        => $this->refundTime,
            'wx_transaction_id'  => $this->wxTransactionId,
            'wx_refund_id'       => $this->wxRefundId,
            'source'             => $this->source,
            'ip'                 => $this->ip,
            'created_at'         => $this->createdAt,
            'updated_at'         => $this->updatedAt,
            'auto_use'           => $this->autoUse,
            'auto_use_species'   => $this->autoUseSpecies,
        ];
    }

    private static function nullableString($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return (string) $v;
    }

    private static function nullableInt($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        return (int) $v;
    }
}

<?php
/**
 * PaymentIntentStatus — `wx_payment_intents.status` 值域常量集中地。
 *
 * 设计同 VoucherStatus（PHP 7.4 final class + const，模拟 enum）。
 * DB 约定全小写，与 ENUM('created','matched','mismatched') byte-for-byte 对齐。
 *
 * 语义：支付意图金额核验状态（回调金额必须能对齐本地 checkout 意图）。
 *   created 已创建意图 → matched 回调金额与意图一致
 *   created → mismatched 回调金额与意图不一致（风控/拒发）
 *
 * 使用原则（非强制）：新代码优先用常量，旧字面量渐进迁移。本类不做状态机校验。
 */
final class PaymentIntentStatus
{
    public const CREATED    = 'created';
    public const MATCHED    = 'matched';
    public const MISMATCHED = 'mismatched';

    /** @var string[] 全量值域 */
    public const ALL = [
        self::CREATED,
        self::MATCHED,
        self::MISMATCHED,
    ];

    /** 禁止实例化 */
    private function __construct() {}
}

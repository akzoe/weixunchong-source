<?php
/**
 * PendingVoucherStatus — `wx_pending_vouchers.status` 的 caller-facing 值域。
 *
 * 设计同 VoucherStatus（PHP 7.4 final class + const，模拟 enum）。
 * DB 约定全小写，与 ENUM('pending','processed','failed') byte-for-byte 对齐。
 *
 * 语义：支付回调补偿队列条目状态。
 *   pending 待处理（回调失败入队）→ processed 已落地为正式卡券
 *   pending → failed 处理失败（达重试上限/不可恢复）
 *
 * 使用原则（非强制）：新代码优先用常量，旧字面量渐进迁移。本类不做状态机校验。
 */
final class PendingVoucherStatus
{
    public const PENDING   = 'pending';
    public const PROCESSED = 'processed';
    public const FAILED    = 'failed';

    /** @var string[] 全量值域 */
    public const ALL = [
        self::PENDING,
        self::PROCESSED,
        self::FAILED,
    ];

    /** 禁止实例化 */
    private function __construct() {}
}

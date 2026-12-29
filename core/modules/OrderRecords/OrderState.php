<?php
/**
 * OrderState — `wx_submitted_info.order_state` 值域常量集中地。
 *
 * 设计同 VoucherStatus（PHP 7.4 final class + const，模拟 enum）。
 *
 * 状态生命周期：
 *   PENDINGPAY → USING → FINISHED   （正常流）
 *   PENDINGPAY → CANCELED            （未支付超时）
 *   PENDINGUSE                       （T4：原 wx_voucher pending 转虚拟订单的标记，
 *                                     非 wx_submitted_info 实存值）
 *
 * 使用原则：
 * - 新代码优先 `OrderState::PENDINGPAY`，避免散布的 `'PENDINGPAY'` 字面量
 * - 旧代码渐进迁移；本类不做状态机校验（那是 OrderService 职责）
 */
final class OrderState
{
    public const PENDINGPAY = 'PENDINGPAY';
    public const USING      = 'USING';
    public const FINISHED   = 'FINISHED';
    public const CANCELED   = 'CANCELED';
    public const PENDINGUSE = 'PENDINGUSE';

    /** @var string[] 全量值域 */
    public const ALL = [
        self::PENDINGPAY,
        self::USING,
        self::FINISHED,
        self::CANCELED,
        self::PENDINGUSE,
    ];

    /** 禁止实例化 */
    private function __construct() {}
}

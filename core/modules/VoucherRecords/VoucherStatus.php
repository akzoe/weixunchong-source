<?php
/**
 * VoucherStatus — `wx_voucher.status` 值域常量集中地。
 *
 * 设计背景：
 * - 原有四个状态字面量 `'pending'` / `'used'` / `'refunded'` / `'expired'`
 *   分散在 VoucherEntity（构造）、VoucherService、Controller、View / 组件
 *   至少四个目录，typo 不会在任何阶段报错
 * - PHP 7.4 无原生 enum；用 `final class` + `public const` 作为替代，
 *   IDE 可跳转、静态分析可检测未定义常量
 *
 * 使用原则（非强制）：
 * - 新代码优先使用 `VoucherStatus::PENDING` 等常量
 * - 旧代码可保持字符串字面量，渐进迁移
 * - 本类不做状态机 / 合法性业务校验（那是 VoucherService 的职责），
 *   仅提供值域枚举
 */
final class VoucherStatus
{
    public const PENDING   = 'pending';
    public const USED      = 'used';
    public const REFUNDING = 'refunding';  // 退款 API 已受理、回调未到的中间态（2026-05-03 正式入常量）
    public const REFUNDED  = 'refunded';
    public const EXPIRED   = 'expired';

    /** @var string[] 全量值域，顺序与状态典型生命周期对齐 */
    public const ALL = [
        self::PENDING,
        self::USED,
        self::REFUNDING,
        self::REFUNDED,
        self::EXPIRED,
    ];

    /**
     * 状态机转移矩阵 — S1 收敛（2026-05-19）。
     *
     * 唯一允许的状态写路径：core/modules/VoucherRecords/VoucherRepository::transitionStatus()。
     * 自转移（X→X）不在矩阵内，应走 attachFields() 写字段而不改 status。
     *
     * 真值来源：
     * - PENDING→USED          admin OrderController::verify, VoucherController 用券
     * - PENDING→REFUNDING     admin OrderController::refund 微信路径, RefundController phaseC 微信
     * - PENDING→REFUNDED      admin OrderController::refund 支付宝路径, RefundController phaseC 支付宝
     * - PENDING→EXPIRED       admin SystemController 批量补偿 phaseA 锁定（soft-lock 同时写 refund_no）
     * - REFUNDING→REFUNDED    PaymentNotifyController 微信/支付宝退款回调成功
    * - REFUNDING→PENDING     PaymentNotifyController 退款回调失败回滚（未过期卡券）
    * - REFUNDING→EXPIRED     PaymentNotifyController 退款回调失败回滚（已过期卡券）
     * - EXPIRED→REFUNDING     admin OrderController::refund 微信路径处理 expired voucher
     * - EXPIRED→REFUNDED      admin OrderController::refund 支付宝路径处理 expired voucher;
     *                         admin SystemController 批量补偿 phaseC 成功
     */
    public const TRANSITIONS = [
        self::PENDING   => [self::USED, self::REFUNDING, self::REFUNDED, self::EXPIRED],
        self::USED      => [],
        self::REFUNDING => [self::REFUNDED, self::PENDING, self::EXPIRED],
        self::REFUNDED  => [],
        self::EXPIRED   => [self::REFUNDING, self::REFUNDED],
    ];

    /**
     * 判断 from→to 是否合法转移。同状态不视为合法转移（属于字段更新，非状态机动作）。
     */
    public static function canTransitionTo(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * 不合法即抛 IllegalVoucherTransition。
     */
    public static function assertCanTransitionTo(string $from, string $to): void
    {
        if (!self::canTransitionTo($from, $to)) {
            throw new IllegalVoucherTransition($from, $to);
        }
    }

    /** 禁止实例化 */
    private function __construct() {}
}

/**
 * voucher 状态机拒绝转移时抛出。caller 应作为 5xx / 事务回滚处理。
 */
class IllegalVoucherTransition extends \RuntimeException
{
    public function __construct(string $from, string $to)
    {
        parent::__construct("Illegal voucher state transition: {$from} -> {$to}");
    }
}

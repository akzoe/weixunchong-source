<?php

/**
 * 续付（resume）决策结果值对象。
 *
 * paid：订单已支付，应回跳成功页；
 * pending_confirmation：已有 provider handoff，必须等待异步 callback；
 * resume：未支付且在窗口内，已签发新 checkout（带 checkoutId/method）；
 * closed：属主订单存在但不可续付（超时/取消/数据不可用），落「已关闭」页（#411）。
 */
final class CheckoutResumeOutcome
{
    const PAID = 'paid';
    const RESUME = 'resume';
    const PENDING_CONFIRMATION = 'pending_confirmation';
    const CLOSED = 'closed';

    public string $kind;
    public string $checkoutId;
    public string $method;

    private function __construct(string $kind, string $checkoutId, string $method)
    {
        $this->kind = $kind;
        $this->checkoutId = $checkoutId;
        $this->method = $method;
    }

    public static function paid(): self
    {
        return new self(self::PAID, '', '');
    }

    public static function resume(string $checkoutId, string $method): self
    {
        return new self(self::RESUME, $checkoutId, $method);
    }

    public static function pendingConfirmation(): self
    {
        return new self(self::PENDING_CONFIRMATION, '', '');
    }

    public static function closed(): self
    {
        return new self(self::CLOSED, '', '');
    }

    public function isPaid(): bool
    {
        return $this->kind === self::PAID;
    }
}

<?php

/**
 * Provider-neutral result returned to refund notification adapters.
 */
final class RefundNotifySettlementResult
{
    private bool $acknowledge;
    private string $outcome;
    private string $message;

    public function __construct(bool $acknowledge, string $outcome, string $message)
    {
        $this->acknowledge = $acknowledge;
        $this->outcome = $outcome;
        $this->message = $message;
    }

    public function shouldAcknowledge(): bool
    {
        return $this->acknowledge;
    }

    public function outcome(): string
    {
        return $this->outcome;
    }

    public function message(): string
    {
        return $this->message;
    }
}

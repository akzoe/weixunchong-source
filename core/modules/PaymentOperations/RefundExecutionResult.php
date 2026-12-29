<?php

/**
 * 退款执行结果值对象。
 * 统一入口：require core/modules/PaymentOperations/RefundExecutionService.php（会加载本文件）。
 */
final class RefundExecutionResult
{
    private bool $success;
    private string $message;
    private string $outcome;
    private string $refundNo;
    private bool $deferred;
    private bool $terminal;
    /** @var array<string, mixed> */
    private array $gatewayResult;
    private ?string $nextRetryAt;

    /** @param array<string, mixed> $gatewayResult */
    public function __construct(
        bool $success,
        string $message,
        string $outcome,
        string $refundNo,
        bool $deferred = false,
        bool $terminal = false,
        array $gatewayResult = [],
        ?string $nextRetryAt = null
    ) {
        $this->success = $success;
        $this->message = $message;
        $this->outcome = $outcome;
        $this->refundNo = $refundNo;
        $this->deferred = $deferred;
        $this->terminal = $terminal;
        $this->gatewayResult = $gatewayResult;
        $this->nextRetryAt = $nextRetryAt;
    }

    public function success(): bool
    {
        return $this->success;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function outcome(): string
    {
        return $this->outcome;
    }

    public function refundNo(): string
    {
        return $this->refundNo;
    }

    public function deferred(): bool
    {
        return $this->deferred;
    }

    public function terminal(): bool
    {
        return $this->terminal;
    }

    /** @return array<string, mixed> */
    public function gatewayResult(): array
    {
        return $this->gatewayResult;
    }

    public function nextRetryAt(): ?string
    {
        return $this->nextRetryAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'message' => $this->message,
            'refund_no' => $this->refundNo,
            'outcome' => $this->outcome,
            'deferred' => $this->deferred,
        ];
    }
}

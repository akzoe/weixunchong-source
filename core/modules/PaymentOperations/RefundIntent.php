<?php

/**
 * 退款意图值对象。
 * 统一入口：require core/modules/PaymentOperations/RefundExecutionService.php（会加载本文件）。
 */
final class RefundIntent
{
    public const REVIEW_APPROVE = 'review_approve';
    public const DIRECT_REFUND = 'direct_refund';
    public const BATCH_REFUND = 'batch_refund';
    public const CRON_RETRY = 'cron_retry';
    public const NOTIFY_COMPLETE = 'notify_complete';

    /** @var string[] */
    private const VALID_INTENTS = [
        self::REVIEW_APPROVE,
        self::DIRECT_REFUND,
        self::BATCH_REFUND,
        self::CRON_RETRY,
        self::NOTIFY_COMPLETE,
    ];

    private string $name;
    private string $subjectType;
    private int $requestId;
    private int $voucherId;
    /** @var array<string, mixed> */
    private array $voucher;
    private string $refundNo;
    private float $refundAmount;
    private string $adminNote;
    private ?string $voucherStatus;
    private int $retryCount;
    private int $maxRetries;
    private string $lastError;

    /**
     * @param array<string, mixed> $voucher
     * @param array<string, mixed> $options
     */
    public function __construct(
        string $name,
        int $requestId,
        array $voucher,
        string $refundNo,
        float $refundAmount,
        array $options = []
    ) {
        if (!in_array($name, self::VALID_INTENTS, true)) {
            throw new InvalidArgumentException('Unknown refund intent: ' . $name);
        }

        $this->name = $name;
        $this->subjectType = (string) ($options['subject_type'] ?? 'voucher');
        if (!in_array($this->subjectType, ['voucher', 'managed_delivery'], true)) {
            throw new InvalidArgumentException('Unknown refund subject: ' . $this->subjectType);
        }
        if ($this->subjectType === 'managed_delivery' && $name === self::BATCH_REFUND) {
            throw new InvalidArgumentException('Managed delivery refunds cannot be batched');
        }
        $this->requestId = $requestId;
        $this->voucher = $voucher;
        $this->voucherId = (int) ($options['voucher_id'] ?? ($voucher['id'] ?? ($voucher['voucher_id'] ?? 0)));
        $this->refundNo = $refundNo;
        $this->refundAmount = $refundAmount;
        $this->adminNote = (string) ($options['admin_note'] ?? '');
        $this->voucherStatus = array_key_exists('voucher_status', $options) ? (string) $options['voucher_status'] : null;
        $this->retryCount = (int) ($options['retry_count'] ?? 0);
        $this->maxRetries = (int) ($options['max_retries'] ?? RefundExecutionService::DEFAULT_MAX_RETRIES);
        $this->lastError = (string) ($options['last_error'] ?? '');
    }

    public function name(): string
    {
        return $this->name;
    }

    public function subjectType(): string
    {
        return $this->subjectType;
    }

    public function requestId(): int
    {
        return $this->requestId;
    }

    public function voucherId(): int
    {
        return $this->voucherId;
    }

    /** @return array<string, mixed> */
    public function voucher(): array
    {
        return $this->voucher;
    }

    public function refundNo(): string
    {
        return $this->refundNo;
    }

    public function refundAmount(): float
    {
        return $this->refundAmount;
    }

    public function adminNote(): string
    {
        return $this->adminNote;
    }

    public function voucherStatus(): ?string
    {
        return $this->voucherStatus;
    }

    public function retryCount(): int
    {
        return $this->retryCount;
    }

    public function maxRetries(): int
    {
        return $this->maxRetries;
    }

    public function lastError(): string
    {
        return $this->lastError;
    }
}

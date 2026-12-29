<?php
declare(strict_types=1);

final class AfterSalesIntakeResult
{
    public const READY = 'ready';
    public const INVALID_ORDER = 'invalid_order';
    public const NOT_FOUND = 'not_found';
    public const ALREADY_APPLIED = 'already_applied';
    public const UNPAID = 'unpaid';
    public const INVALID_INPUT = 'invalid_input';
    public const DUPLICATE_REFUND = 'duplicate_refund';
    public const ACCEPTED = 'accepted';
    public const FAILED = 'failed';
    public const MANAGED_DELIVERY = 'managed_delivery';

    private string $outcome;
    private ?string $message;
    private array $order;
    private array $formValues;
    private array $fieldErrors;

    public function __construct(
        string $outcome,
        ?string $message = null,
        array $order = [],
        array $formValues = [],
        array $fieldErrors = []
    )
    {
        $this->outcome = $outcome;
        $this->message = $message;
        $this->order = $order;
        $this->formValues = $formValues;
        $this->fieldErrors = $fieldErrors;
    }

    public function outcome(): string
    {
        return $this->outcome;
    }

    public function message(): ?string
    {
        return $this->message;
    }

    public function order(): array
    {
        return $this->order;
    }

    public function formValues(): array
    {
        return $this->formValues;
    }

    /** @return array<string,string> */
    public function fieldErrors(): array
    {
        return $this->fieldErrors;
    }
}

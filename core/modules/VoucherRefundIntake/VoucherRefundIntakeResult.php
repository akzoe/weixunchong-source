<?php
declare(strict_types=1);

final class VoucherRefundIntakeResult
{
    public const ACCEPTED = 'accepted';
    public const CONFLICT = 'conflict';
    public const INVALID_STATE = 'invalid_state';
    public const UNAVAILABLE = 'unavailable';
    public const INVALID_INPUT = 'invalid_input';

    private string $outcome;
    private ?string $publicMessage;

    private function __construct(string $outcome, ?string $publicMessage = null)
    {
        $this->outcome = $outcome;
        $this->publicMessage = $publicMessage;
    }

    public static function accepted(): self
    {
        return new self(self::ACCEPTED);
    }

    public static function conflict(string $publicMessage): self
    {
        return new self(self::CONFLICT, $publicMessage);
    }

    public static function invalidState(string $publicMessage): self
    {
        return new self(self::INVALID_STATE, $publicMessage);
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE, '操作失败，请稍后重试');
    }

    public static function invalidInput(string $publicMessage): self
    {
        return new self(self::INVALID_INPUT, $publicMessage);
    }

    public function isAccepted(): bool
    {
        return $this->outcome === self::ACCEPTED;
    }

    public function outcome(): string
    {
        return $this->outcome;
    }

    public function publicMessage(): ?string
    {
        return $this->publicMessage;
    }
}

<?php
declare(strict_types=1);

/** Public compatibility value returned by RuntimeHealthSnapshot. */
final class RuntimeHealthFact
{
    public const AVAILABLE = 'available';
    public const UNAVAILABLE = 'unavailable';
    public const UNAVAILABLE_MESSAGE = 'runtime health probe unavailable';

    private string $state;
    /** @var mixed */
    private $value;
    /** @var array{exception:string,message:string}|null */
    private ?array $error;

    /** @param mixed $value */
    private function __construct(string $state, $value, ?array $error)
    {
        $this->state = $state;
        $this->value = $value;
        $this->error = $error;
    }

    /** @param mixed $value */
    public static function available($value): self
    {
        return new self(self::AVAILABLE, $value, null);
    }

    public static function unavailable(string $exception): self
    {
        $safeException = preg_replace('/[^a-z0-9_\\\\:-]/i', '_', $exception) ?: 'RuntimeCheckFailed';
        return new self(self::UNAVAILABLE, null, [
            'exception' => $safeException,
            'message' => self::UNAVAILABLE_MESSAGE,
        ]);
    }

    public function state(): string
    {
        return $this->state;
    }

    public function isAvailable(): bool
    {
        return $this->state === self::AVAILABLE;
    }

    /** @return mixed */
    public function value()
    {
        return $this->value;
    }

    /** @return array{exception:string,message:string}|null */
    public function error(): ?array
    {
        return $this->error;
    }
}

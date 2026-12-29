<?php
declare(strict_types=1);

final class FakeMigrationStore implements MigrationStore
{
    /** @var array<string,string|null> */
    public array $appliedRows = [];
    /** @var string[] */
    public array $executed = [];
    /** @var string[] */
    public array $events = [];
    public ?Throwable $ensureError = null;
    public ?Throwable $claimError = null;
    public ?Throwable $executeError = null;
    public ?Throwable $finishError = null;
    public bool $executeDuplicateRecovered = false;

    public function ensureTracker(): void
    {
        if ($this->ensureError instanceof Throwable) {
            throw $this->ensureError;
        }
        $this->events[] = 'ensure';
    }

    /** @return array<string,string|null> */
    public function applied(): array
    {
        $this->events[] = 'applied';
        return $this->appliedRows;
    }

    public function claim(string $filename): void
    {
        if ($this->claimError instanceof Throwable) {
            throw $this->claimError;
        }
        $this->events[] = 'claim:' . $filename;
        $this->appliedRows[$filename] = self::IN_PROGRESS;
    }

    public function finish(string $filename, string $checksum): void
    {
        if ($this->finishError instanceof Throwable) {
            throw $this->finishError;
        }
        $this->events[] = 'finish:' . $filename;
        $this->appliedRows[$filename] = $checksum;
    }

    public function execute(string $sql): void
    {
        if ($this->executeError instanceof Throwable) {
            throw $this->executeError;
        }
        if ($this->executeDuplicateRecovered) {
            $this->events[] = 'duplicate-skip';
            return;
        }
        $this->executed[] = $sql;
        $this->events[] = 'execute';
    }
}

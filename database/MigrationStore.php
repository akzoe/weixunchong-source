<?php
declare(strict_types=1);

interface MigrationStore
{
    public const IN_PROGRESS = 'in_progress';

    public function ensureTracker(): void;

    /** @return array<string,string|null> */
    public function applied(): array;

    public function claim(string $filename): void;

    public function finish(string $filename, string $checksum): void;

    public function execute(string $sql): void;
}

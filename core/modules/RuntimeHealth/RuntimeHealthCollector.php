<?php
declare(strict_types=1);

/** Supplies one sample for each operational runtime fact. */
interface RuntimeHealthCollector
{
    public function database(): bool;

    public function diskFreeMb(): int;

    /** @return array{pending:int,failed:int} */
    public function queueCounts(): array;

    public function refundPending(): int;

    public function managedAfterSalesPending(): int;

    /**
     * @return array{generation_failed:int,stale_jobs:int,escalations_pending:int,reminders_attention:int,purges_attention:int,managed_refund_pending:int,managed_refunds_attention:int,payments_attention:int}
     */
    public function managedDeliveryOperations(): array;

    public function capturedAt(): int;
}

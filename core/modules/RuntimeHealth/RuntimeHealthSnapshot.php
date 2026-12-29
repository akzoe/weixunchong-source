<?php
declare(strict_types=1);

require_once __DIR__ . '/RuntimeHealthCollector.php';
require_once __DIR__ . '/Internal/DatabaseRuntimeHealthCollector.php';
require_once __DIR__ . '/RuntimeHealthFact.php';

final class RuntimeHealthSnapshot
{
    private RuntimeHealthFact $database;
    private RuntimeHealthFact $diskFreeMb;
    private RuntimeHealthFact $queue;
    private RuntimeHealthFact $refundPending;
    private RuntimeHealthFact $managedAfterSalesPending;
    private RuntimeHealthFact $managedDeliveryOperations;
    private RuntimeHealthFact $capturedAt;

    private function __construct(
        RuntimeHealthFact $database,
        RuntimeHealthFact $diskFreeMb,
        RuntimeHealthFact $queue,
        RuntimeHealthFact $refundPending,
        RuntimeHealthFact $managedAfterSalesPending,
        RuntimeHealthFact $managedDeliveryOperations,
        RuntimeHealthFact $capturedAt
    ) {
        $this->database = $database;
        $this->diskFreeMb = $diskFreeMb;
        $this->queue = $queue;
        $this->refundPending = $refundPending;
        $this->managedAfterSalesPending = $managedAfterSalesPending;
        $this->managedDeliveryOperations = $managedDeliveryOperations;
        $this->capturedAt = $capturedAt;
    }

    public static function captureDefault(): self
    {
        return self::capture(new DatabaseRuntimeHealthCollector());
    }

    public static function capture(RuntimeHealthCollector $collector): self
    {
        return new self(
            self::captureFact(static function () use ($collector): bool {
                return $collector->database();
            }),
            self::captureFact(static function () use ($collector): int {
                return $collector->diskFreeMb();
            }),
            self::captureQueue($collector),
            self::captureFact(static function () use ($collector): int {
                return $collector->refundPending();
            }),
            self::captureFact(static function () use ($collector): int {
                return $collector->managedAfterSalesPending();
            }),
            self::captureManagedDeliveryOperations($collector),
            self::captureFact(static function () use ($collector): int {
                return $collector->capturedAt();
            })
        );
    }

    public function database(): RuntimeHealthFact
    {
        return $this->database;
    }

    public function diskFreeMb(): RuntimeHealthFact
    {
        return $this->diskFreeMb;
    }

    public function queue(): RuntimeHealthFact
    {
        return $this->queue;
    }

    public function refundPending(): RuntimeHealthFact
    {
        return $this->refundPending;
    }

    public function managedAfterSalesPending(): RuntimeHealthFact
    {
        return $this->managedAfterSalesPending;
    }

    public function managedDeliveryOperations(): RuntimeHealthFact
    {
        return $this->managedDeliveryOperations;
    }

    public function capturedAt(): RuntimeHealthFact
    {
        return $this->capturedAt;
    }

    private static function captureFact(callable $capture): RuntimeHealthFact
    {
        try {
            return RuntimeHealthFact::available($capture());
        } catch (Throwable $exception) {
            return RuntimeHealthFact::unavailable(get_class($exception));
        }
    }

    private static function captureManagedDeliveryOperations(RuntimeHealthCollector $collector): RuntimeHealthFact
    {
        return self::captureFact(static function () use ($collector): array {
            $counts = $collector->managedDeliveryOperations();
            $keys = ['generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention', 'purges_attention', 'managed_refund_pending', 'managed_refunds_attention', 'payments_attention'];
            foreach ($keys as $key) {
                if (!array_key_exists($key, $counts) || !is_int($counts[$key]) || $counts[$key] < 0) {
                    throw new UnexpectedValueException('managed delivery health collector returned invalid shape');
                }
            }
            return array_intersect_key($counts, array_flip($keys));
        });
    }

    private static function captureQueue(RuntimeHealthCollector $collector): RuntimeHealthFact
    {
        return self::captureFact(static function () use ($collector): array {
            $queue = $collector->queueCounts();
            foreach (['pending', 'failed'] as $key) {
                if (!array_key_exists($key, $queue)
                    || !is_int($queue[$key])
                    || $queue[$key] < 0) {
                    throw new UnexpectedValueException('queue health collector returned invalid shape');
                }
            }
            return [
                'pending' => $queue['pending'],
                'failed' => $queue['failed'],
            ];
        });
    }
}

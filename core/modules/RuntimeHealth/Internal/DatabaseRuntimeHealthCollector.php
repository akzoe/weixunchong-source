<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/RuntimeHealthCollector.php';
require_once dirname(__DIR__, 2) . '/PaymentOperations/ManagedRefundExecution.php';

final class DatabaseRuntimeHealthCollector implements RuntimeHealthCollector
{
    public const STALLED_PAYMENT_MATCH = "(i.status = 'matched' AND d.status = 'awaiting_payment'
        AND d.out_trade_no = i.out_trade_no AND i.updated_at < NOW() - INTERVAL 15 MINUTE
        AND (i.provider_transaction_id IS NULL OR TRIM(i.provider_transaction_id) = '' OR i.payment_confirmed_at IS NULL))";

    public const GENERATION_FAILURE = "d.status <> 'refunded'
        AND NOT EXISTS (SELECT 1 FROM wx_pet_delivery_refunds r WHERE r.delivery_id = d.id)
        AND (d.status = 'generation_failed' OR EXISTS (
            SELECT 1 FROM wx_pet_delivery_jobs j WHERE j.delivery_id = d.id
            AND j.version_number = d.current_version AND j.status = 'failed'))";
    public const PAYMENT_REVIEW_SCOPE = "FROM wx_payment_intents i
        LEFT JOIN wx_pet_deliveries d ON d.payment_intent_id = i.id
        WHERE (i.status = 'mismatched'
            OR (i.status = 'created' AND i.created_at <= NOW() - INTERVAL 60 MINUTE)
            OR " . self::STALLED_PAYMENT_MATCH . ')';

    private ?Database $db;
    private ?int $diskFreeMb;
    private ?int $capturedAt;
    /** @var callable():Database */
    private $databaseFactory;
    private ?Throwable $databaseFailure = null;

    public function __construct(
        ?Database $db = null,
        ?int $diskFreeMb = null,
        ?int $capturedAt = null,
        ?callable $databaseFactory = null
    )
    {
        $this->db = $db;
        $this->diskFreeMb = $diskFreeMb;
        $this->capturedAt = $capturedAt;
        $this->databaseFactory = $databaseFactory ?? static function (): Database {
            return Database::getInstance();
        };
    }

    public function database(): bool
    {
        $row = $this->databaseInstance()->getRow('SELECT 1 AS ping', []);
        if (!is_array($row) || (int) ($row['ping'] ?? 0) !== 1) {
            throw new RuntimeException('database health query returned no result');
        }
        return true;
    }

    public function diskFreeMb(): int
    {
        if ($this->diskFreeMb !== null) {
            return $this->diskFreeMb;
        }

        $freeBytes = @disk_free_space(self::appRoot());
        if ($freeBytes === false) {
            throw new RuntimeException('disk health probe unavailable');
        }
        return (int) round($freeBytes / 1048576);
    }

    public function queueCounts(): array
    {
        $row = $this->databaseInstance()->getRowStrict(
            "SELECT
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count
             FROM wx_pending_vouchers
             WHERE status IN ('pending', 'failed')"
        );
        if (!is_array($row)
            || !array_key_exists('pending_count', $row)
            || !array_key_exists('failed_count', $row)) {
            throw new RuntimeException('queue health query returned no result');
        }

        return [
            'pending' => (int) ($row['pending_count'] ?? 0),
            'failed' => (int) ($row['failed_count'] ?? 0),
        ];
    }

    public function refundPending(): int
    {
        $row = $this->databaseInstance()->getRow(
            "SELECT COUNT(*) AS n FROM wx_refund_requests WHERE status = 'pending'"
        );
        if (!is_array($row) || !array_key_exists('n', $row)) {
            throw new RuntimeException('refund health query returned no result');
        }
        return (int) $row['n'];
    }

    public function managedAfterSalesPending(): int
    {
        $row = $this->databaseInstance()->getRow(
            "SELECT COUNT(*) AS n FROM wx_pet_delivery_aftersales WHERE status = 'pending'"
        );
        if (!is_array($row) || !array_key_exists('n', $row)) {
            throw new RuntimeException('managed after-sales health query returned no result');
        }
        return (int) $row['n'];
    }

    /**
     * @return array{generation_failed:int,stale_jobs:int,escalations_pending:int,reminders_attention:int,purges_attention:int,managed_refund_pending:int,managed_refunds_attention:int,payments_attention:int}
     */
    public function managedDeliveryOperations(): array
    {
        $payments = self::PAYMENT_REVIEW_SCOPE;
        $generationFailure = self::GENERATION_FAILURE;
        $row = $this->databaseInstance()->getRowStrict(
            "SELECT
                SUM(CASE WHEN $generationFailure THEN 1 ELSE 0 END) AS generation_failed,
                (SELECT COUNT(*) FROM wx_pet_delivery_jobs
                    WHERE (status = 'queued' AND COALESCE(next_attempt_at, created_at) <= NOW() - INTERVAL 10 MINUTE)
                    OR (status = 'running' AND (lease_expires_at IS NULL OR lease_expires_at <= NOW()))) AS stale_jobs,
                (SELECT COUNT(*) FROM wx_pet_delivery_escalations
                    WHERE status IN ('pending', 'processing') AND requested_by_openid IS NOT NULL) AS escalations_pending,
                (SELECT COUNT(*) FROM wx_pet_delivery_public_expiry_reminders
                    WHERE status = 'failed'
                    OR (status = 'queued' AND COALESCE(next_attempt_at, created_at) <= NOW() - INTERVAL 10 MINUTE)
                    OR (status = 'running' AND (lease_expires_at IS NULL OR lease_expires_at <= NOW()))) AS reminders_attention,
                (SELECT COUNT(*) FROM wx_pet_delivery_artifact_purges
                    WHERE status = 'failed'
                    OR (status = 'queued' AND COALESCE(next_attempt_at, created_at) <= NOW() - INTERVAL 10 MINUTE)
                    OR (status = 'running' AND (lease_expires_at IS NULL OR lease_expires_at <= NOW()))) AS purges_attention,
                (SELECT COUNT(*) FROM wx_pet_delivery_aftersales a
                    INNER JOIN wx_pet_deliveries d ON d.id = a.delivery_id
                    INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = a.delivery_id AND v.version_number = a.version_number
                    INNER JOIN wx_payment_intents i ON i.id = d.payment_intent_id AND i.out_trade_no = d.out_trade_no
                    LEFT JOIN wx_pet_delivery_refunds r ON r.delivery_id = d.id AND r.payment_intent_id = i.id
                    WHERE a.status = 'resolved' AND a.resolution_code = 'unable_to_deliver'
                    AND a.decision_by IS NOT NULL AND a.decision_by <> '' AND a.decision_at IS NOT NULL
                    AND a.decision_note IS NOT NULL AND a.decision_note <> ''
                    AND d.owner_openid IS NOT NULL AND d.owner_openid <> '' AND d.status <> 'refunded'
                    AND i.provider_transaction_id IS NOT NULL AND i.provider_transaction_id <> ''
                    AND i.payment_confirmed_at IS NOT NULL AND i.status = 'matched' AND r.id IS NULL) AS managed_refund_pending,
                (SELECT COUNT(*) FROM wx_pet_delivery_refunds r
                    WHERE " . ManagedRefundExecution::ATTENTION_SQL . ") AS managed_refunds_attention,
                (SELECT COUNT(*) $payments) AS payments_attention
             FROM wx_pet_deliveries d"
        );
        $keys = ['generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention', 'purges_attention', 'managed_refund_pending', 'managed_refunds_attention', 'payments_attention'];
        if (!is_array($row)) {
            throw new RuntimeException('managed delivery health query returned no result');
        }
        $counts = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row)) {
                throw new RuntimeException('managed delivery health query returned incomplete result');
            }
            $counts[$key] = (int) ($row[$key] ?? 0);
        }
        return $counts;
    }

    public function capturedAt(): int
    {
        return $this->capturedAt ?? time();
    }

    private function databaseInstance(): Database
    {
        if ($this->db !== null) {
            return $this->db;
        }
        if ($this->databaseFailure !== null) {
            throw $this->databaseFailure;
        }

        try {
            $factory = $this->databaseFactory;
            $this->db = $factory();
        } catch (Throwable $exception) {
            $this->databaseFailure = $exception;
            throw $exception;
        }
        return $this->db;
    }

    private static function appRoot(): string
    {
        return defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 4);
    }
}

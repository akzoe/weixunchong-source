<?php

require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../RuntimeMetrics/MetricsCollector.php';
require_once __DIR__ . '/../AlertFiltering/AlertFilter.php';
require_once __DIR__ . '/RuntimeHealthCollector.php';
require_once __DIR__ . '/RuntimeHealthSnapshot.php';
require_once __DIR__ . '/Internal/DatabaseRuntimeHealthCollector.php';

/**
 * Public/deploy adapter for the shared runtime health snapshot.
 */
class HealthCheck
{
    public const STALLED_PAYMENT_MATCH = DatabaseRuntimeHealthCollector::STALLED_PAYMENT_MATCH;
    public const GENERATION_FAILURE = DatabaseRuntimeHealthCollector::GENERATION_FAILURE;
    public const PAYMENT_REVIEW_SCOPE = DatabaseRuntimeHealthCollector::PAYMENT_REVIEW_SCOPE;

    public static function isDetailedRequest(array $server): bool
    {
        $expected = (string) (EnvConfig::get('ADMIN_HEALTH_TOKEN', '') ?: EnvConfig::get('DEPLOY_HEALTH_TOKEN', ''));
        if ($expected === '') {
            return false;
        }

        $provided = (string) ($server['HTTP_X_HEALTH_TOKEN'] ?? '');
        return $provided !== '' && hash_equals($expected, $provided);
    }

    public static function databaseCollector(
        ?Database $db = null,
        ?int $diskFreeMb = null,
        ?int $capturedAt = null,
        ?callable $databaseFactory = null
    ): RuntimeHealthCollector {
        return new DatabaseRuntimeHealthCollector($db, $diskFreeMb, $capturedAt, $databaseFactory);
    }

    public static function buildPayload(bool $detailed, ?RuntimeHealthSnapshot $snapshot = null): array
    {
        $snapshot = $snapshot ?? RuntimeHealthSnapshot::capture(self::databaseCollector());
        $checks = [];
        $checkErrors = [];
        $healthy = true;

        self::applyDatabaseCheck($snapshot->database(), $checks, $checkErrors, $healthy);
        $diskFreeMb = self::applyDiskCheck($snapshot->diskFreeMb(), $checks, $checkErrors, $healthy);
        $pendingQueue = self::applyQueueCheck($snapshot->queue(), $checks, $checkErrors, $healthy);
        self::applyRequiredFactCheck('refund_pending', $snapshot->refundPending(), $checks, $checkErrors, $healthy);
        self::applyRequiredFactCheck('managed_aftersales', $snapshot->managedAfterSalesPending(), $checks, $checkErrors, $healthy);
        self::applyRequiredFactCheck('managed_delivery', $snapshot->managedDeliveryOperations(), $checks, $checkErrors, $healthy);
        self::applyTmpWritableCheck($checks, $checkErrors, $healthy);
        $missingClasses = self::applyClassmapCheck($checks, $checkErrors, $healthy);
        $checks['memory'] = true;
        $capturedAt = self::applyTimestampCheck($snapshot->capturedAt(), $checkErrors, $healthy);

        $payload = [
            'status' => $healthy ? 'ok' : 'degraded',
            'timestamp' => date('c', $capturedAt),
            'detailed' => $detailed,
            'checks' => $checks,
        ];
        if ($detailed) {
            $payload['details'] = [
                'disk_free_mb' => $diskFreeMb,
                'pending_queue' => $pendingQueue,
                'memory_usage_mb' => (int) round(memory_get_usage(true) / 1024 / 1024),
                'classmap_missing' => $missingClasses,
                'check_errors' => $checkErrors,
                'metrics' => MetricsCollector::aggregateAll(),
                'alerts' => AlertFilter::getAllAlerts(),
            ];
        }

        return [
            'healthy' => $healthy,
            'payload' => $payload,
        ];
    }

    private static function applyDatabaseCheck(RuntimeHealthFact $databaseFact, array &$checks, array &$checkErrors, bool &$healthy): void
    {
        $checks['db'] = $databaseFact->isAvailable() && $databaseFact->value() === true;
        if ($checks['db']) {
            return;
        }
        $checkErrors['db'] = self::recordCheckError('db', $databaseFact->error() ?? [
            'exception' => 'RuntimeCheckFailed',
            'message' => 'database health probe failed',
        ]);
        $healthy = false;
    }

    private static function applyDiskCheck(RuntimeHealthFact $diskFact, array &$checks, array &$checkErrors, bool &$healthy): int
    {
        $diskFreeMb = $diskFact->isAvailable() ? (int) $diskFact->value() : 0;
        $checks['disk'] = $diskFact->isAvailable() && $diskFreeMb >= self::diskFreeMinMb();
        if (!$checks['disk']) {
            $checkErrors['disk'] = self::recordCheckError('disk', $diskFact->error() ?? [
                'exception' => 'ThresholdExceeded',
                'message' => 'disk_free_mb=' . $diskFreeMb . ' min=' . self::diskFreeMinMb(),
            ]);
            $healthy = false;
        }
        return $diskFreeMb;
    }

    private static function applyQueueCheck(RuntimeHealthFact $queueFact, array &$checks, array &$checkErrors, bool &$healthy): int
    {
        $queue = $queueFact->isAvailable() && is_array($queueFact->value())
            ? $queueFact->value()
            : null;
        $pendingQueue = $queue !== null && array_key_exists('pending', $queue)
            ? (int) $queue['pending']
            : -1;
        $checks['queue'] = $queueFact->isAvailable()
            && $pendingQueue >= 0
            && $pendingQueue <= self::pendingQueueMax();
        if (!$checks['queue']) {
            $checkErrors['queue'] = self::recordCheckError('queue', $queueFact->error() ?? [
                'exception' => $pendingQueue < 0 ? 'RuntimeCheckFailed' : 'ThresholdExceeded',
                'message' => $pendingQueue < 0
                    ? 'queue health probe returned no result'
                    : 'pending_queue=' . $pendingQueue . ' max=' . self::pendingQueueMax(),
            ]);
            $healthy = false;
        }
        return $pendingQueue;
    }

    /**
     * Availability-only: missing tables / failed reads must fail deploy health.
     * Non-zero operational counts stay on backlog monitor, not this HTTP status.
     */
    private static function applyRequiredFactCheck(
        string $name,
        RuntimeHealthFact $fact,
        array &$checks,
        array &$checkErrors,
        bool &$healthy
    ): void {
        $checks[$name] = $fact->isAvailable();
        if ($checks[$name]) {
            return;
        }
        $checkErrors[$name] = self::recordCheckError($name, $fact->error() ?? [
            'exception' => 'RuntimeCheckFailed',
            'message' => $name . ' health probe failed',
        ]);
        $healthy = false;
    }

    private static function applyTmpWritableCheck(array &$checks, array &$checkErrors, bool &$healthy): void
    {
        $checks['tmp_writable'] = is_writable(self::appRoot() . '/tmp');
        if ($checks['tmp_writable']) {
            return;
        }
        $checkErrors['tmp_writable'] = [
            'exception' => 'RuntimeCheckFailed',
            'message' => 'tmp directory is not writable',
        ];
        Logger::channel('monitoring')->warning('[HealthCheck] check failed check=tmp_writable exception=RuntimeCheckFailed message=tmp directory is not writable');
        $healthy = false;
    }

    /** @return list<string> */
    private static function applyClassmapCheck(array &$checks, array &$checkErrors, bool &$healthy): array
    {
        $criticalClasses = [
            'OrderRepository',
            'VoucherRepository',
            'PendingVouchersProcessor',
            'WechatNotifyHandler',
            'AlipayNotifyHandler',
        ];
        $missingClasses = [];
        foreach ($criticalClasses as $className) {
            if (!class_exists($className)) {
                $missingClasses[] = $className;
            }
        }
        $checks['classmap_ok'] = empty($missingClasses);
        if ($checks['classmap_ok']) {
            return $missingClasses;
        }
        $checkErrors['classmap_ok'] = [
            'exception' => 'RuntimeCheckFailed',
            'message' => 'missing=' . implode(',', $missingClasses),
        ];
        Logger::channel('monitoring')->warning('[HealthCheck] check failed check=classmap_ok exception=RuntimeCheckFailed message={message}', [
            'message' => $checkErrors['classmap_ok']['message'],
        ]);
        $healthy = false;
        return $missingClasses;
    }

    private static function applyTimestampCheck(RuntimeHealthFact $capturedAtFact, array &$checkErrors, bool &$healthy): int
    {
        $capturedAt = $capturedAtFact->isAvailable() ? (int) $capturedAtFact->value() : time();
        if ($capturedAtFact->isAvailable()) {
            return $capturedAt;
        }
        $checkErrors['timestamp'] = self::recordCheckError('timestamp', $capturedAtFact->error() ?? [
            'exception' => 'RuntimeCheckFailed',
            'message' => 'health timestamp unavailable',
        ]);
        $healthy = false;
        return $capturedAt;
    }

    private static function appRoot(): string
    {
        return defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
    }

    private static function diskFreeMinMb(): int
    {
        return max(1, (int) EnvConfig::get('HEALTH_DISK_FREE_MIN_MB', 500));
    }

    private static function pendingQueueMax(): int
    {
        return max(1, (int) EnvConfig::get('HEALTH_PENDING_QUEUE_MAX', 50));
    }

    /**
     * @return array{exception:string,message:string}
     */
    private static function recordCheckError(string $checkName, array $error): array
    {
        $safeCheck = preg_replace('/[^a-z0-9_:-]/i', '_', $checkName) ?: 'unknown';
        $safeError = [
            'exception' => preg_replace(
                '/[^a-z0-9_\\\\:-]/i',
                '_',
                (string) ($error['exception'] ?? 'RuntimeCheckFailed')
            ) ?: 'RuntimeCheckFailed',
            'message' => mb_substr(
                preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) ($error['message'] ?? 'health check failed')) ?: '',
                0,
                180,
                'UTF-8'
            ),
        ];
        Logger::channel('monitoring')->warning('[HealthCheck] check failed check={check} exception={exception} message={message}', [
            'check' => $safeCheck,
            'exception' => $safeError['exception'],
            'message' => $safeError['message'],
        ]);

        return $safeError;
    }
}

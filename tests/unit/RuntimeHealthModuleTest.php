<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php';
require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';

final class RuntimeHealthModuleTest extends TestCase
{
    public function testPublicAdapterPreservesThresholdsTimestampAndDisclosure(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 500; }
            public function queueCounts(): array { return ['pending' => 50, 'failed' => 4]; }
            public function refundPending(): int { return 23; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array { return ['generation_failed' => 2, 'stale_jobs' => 1, 'escalations_pending' => 3, 'reminders_attention' => 4, 'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0]; }
            public function capturedAt(): int { return 1784635200; }
        };
        $public = HealthCheck::buildPayload(false, RuntimeHealthSnapshot::capture($collector));
        self::assertSame($public['healthy'] ? 'ok' : 'degraded', $public['payload']['status']);
        self::assertSame(date('c', 1784635200), $public['payload']['timestamp']);
        self::assertFalse($public['payload']['detailed']);
        self::assertSame(true, $public['payload']['checks']['db']);
        self::assertSame(true, $public['payload']['checks']['disk']);
        self::assertSame(true, $public['payload']['checks']['queue']);
        self::assertSame(true, $public['payload']['checks']['refund_pending']);
        self::assertSame(true, $public['payload']['checks']['managed_aftersales']);
        self::assertSame(true, $public['payload']['checks']['managed_delivery']);
        self::assertArrayNotHasKey('details', $public['payload']);

        $detailed = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture($collector));
        self::assertSame(500, $detailed['payload']['details']['disk_free_mb']);
        self::assertSame(50, $detailed['payload']['details']['pending_queue']);
        self::assertArrayHasKey('memory_usage_mb', $detailed['payload']['details']);
        self::assertArrayHasKey('classmap_missing', $detailed['payload']['details']);
        self::assertArrayHasKey('check_errors', $detailed['payload']['details']);
        self::assertArrayHasKey('metrics', $detailed['payload']['details']);
        self::assertArrayHasKey('alerts', $detailed['payload']['details']);
        self::assertArrayNotHasKey('refund_pending', $detailed['payload']['details']);
    }

    public function testPublicAdapterKeepsUnavailableFactsExplicitAndSanitized(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc_runtime_health_' . bin2hex(random_bytes(4));
        mkdir($logDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($logDir);
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool
            {
                throw new RuntimeException(
                    'DB_PASSWORD=prod-pass client_secret=client-raw '
                    . 'access_token=oauth-raw refresh_token=refresh-raw '
                    . 'AWS_SECRET_ACCESS_KEY=aws-raw '
                    . '{"access_token":"json-raw"} password="correct horse battery staple"'
                );
            }
            public function diskFreeMb(): int
            {
                throw new RuntimeException(
                    'API_V3_KEY=v3-raw ALIPAY_PRIVATE_KEY=ali-raw '
                    . 'SSH_PRIVATE_KEY=ssh-raw DB_PASS=db-raw '
                    . '-----BEGIN PRIVATE KEY----- ABCDEF -----END PRIVATE KEY-----'
                );
            }
            public function queueCounts(): array
            {
                throw new RuntimeException(
                    'queue unavailable password=hunter2 token raw-token '
                    . 'dsn=https://alice:ultra-secret@internal.example/private '
                    . 'Authorization: Bearer bearer-secret '
                    . 'Authorization: Digest username=admin,response=digest-raw '
                    . 'at /Users/private/runtime/config.php C:\\private\\config.php core/private/config.php'
                );
            }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array { return ['generation_failed' => 2, 'stale_jobs' => 1, 'escalations_pending' => 3, 'reminders_attention' => 4, 'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0]; }
            public function capturedAt(): int { return 1784635200; }
        };
        try {
            $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture($collector));
            $public = HealthCheck::buildPayload(false, RuntimeHealthSnapshot::capture($collector));
            $log = (string) file_get_contents($logDir . '/monitoring.log');
        } finally {
            Logger::reset();
            foreach (glob($logDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($logDir);
        }

        self::assertFalse($result['healthy']);
        self::assertSame('degraded', $result['payload']['status']);
        self::assertFalse($result['payload']['checks']['queue']);
        self::assertSame(-1, $result['payload']['details']['pending_queue']);
        self::assertSame(RuntimeException::class, $result['payload']['details']['check_errors']['queue']['exception']);
        $message = $result['payload']['details']['check_errors']['queue']['message'];
        self::assertSame('runtime health probe unavailable', $message);
        self::assertStringNotContainsString('hunter2', $message);
        self::assertStringNotContainsString('raw-token', $message);
        self::assertStringNotContainsString('ultra-secret', $message);
        self::assertStringNotContainsString('internal.example', $message);
        self::assertStringNotContainsString('bearer-secret', $message);
        self::assertStringNotContainsString('/Users/private/runtime/config.php', $message);
        self::assertStringNotContainsString('C:\\private\\config.php', $message);
        self::assertStringNotContainsString('core/private/config.php', $message);
        $databaseMessage = $result['payload']['details']['check_errors']['db']['message'];
        self::assertSame('runtime health probe unavailable', $databaseMessage);
        self::assertStringNotContainsString('prod-pass', $databaseMessage);
        self::assertStringNotContainsString('client-raw', $databaseMessage);
        self::assertStringNotContainsString('oauth-raw', $databaseMessage);
        self::assertStringNotContainsString('refresh-raw', $databaseMessage);
        self::assertStringNotContainsString('aws-raw', $databaseMessage);
        $diskMessage = $result['payload']['details']['check_errors']['disk']['message'];
        self::assertSame('runtime health probe unavailable', $diskMessage);
        self::assertStringNotContainsString('v3-raw', $diskMessage);
        self::assertStringNotContainsString('ali-raw', $diskMessage);
        self::assertStringNotContainsString('ssh-raw', $diskMessage);
        self::assertStringNotContainsString('db-raw', $diskMessage);

        self::assertArrayNotHasKey('details', $public['payload']);
        foreach (['hunter2', 'raw-token', 'prod-pass', 'client-raw', 'oauth-raw', 'refresh-raw', 'aws-raw', 'json-raw', 'correct horse battery staple', 'v3-raw', 'ali-raw', 'ssh-raw', 'db-raw', 'ABCDEF', 'ultra-secret', 'internal.example', 'bearer-secret', 'digest-raw', 'C:\\private\\config.php', 'core/private/config.php'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
    }

    public function testPublicAdapterPreservesControlledThresholdDiagnostics(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 499; }
            public function queueCounts(): array { return ['pending' => 51, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array { return ['generation_failed' => 2, 'stale_jobs' => 1, 'escalations_pending' => 3, 'reminders_attention' => 4, 'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0]; }
            public function capturedAt(): int { return 1784635200; }
        };

        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture($collector));

        self::assertFalse($result['payload']['checks']['disk']);
        self::assertFalse($result['payload']['checks']['queue']);
        self::assertSame('ThresholdExceeded', $result['payload']['details']['check_errors']['disk']['exception']);
        self::assertSame('disk_free_mb=499 min=500', $result['payload']['details']['check_errors']['disk']['message']);
        self::assertSame('ThresholdExceeded', $result['payload']['details']['check_errors']['queue']['exception']);
        self::assertSame('pending_queue=51 max=50', $result['payload']['details']['check_errors']['queue']['message']);
    }

    public function testMalformedQueueShapeIsUnavailableInsteadOfHealthyZero(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 900; }
            public function queueCounts(): array { return []; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array { return ['generation_failed' => 2, 'stale_jobs' => 1, 'escalations_pending' => 3, 'reminders_attention' => 4, 'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0]; }
            public function capturedAt(): int { return 1784635200; }
        };

        $snapshot = RuntimeHealthSnapshot::capture($collector);
        $queueFact = $snapshot->queue();
        $signals = AdminHealthInterface::fromSnapshot($snapshot)->details();

        self::assertFalse($queueFact->isAvailable());
        $queueError = $queueFact->error();
        self::assertIsArray($queueError);
        self::assertSame(UnexpectedValueException::class, $queueError['exception']);
        self::assertNull($queueFact->value());
        self::assertSame('unknown', $signals['queue_pending']['severity']);
        self::assertSame('unknown', $signals['queue_failed']['severity']);
        self::assertSame('未采集', $signals['queue_pending']['value']);
        self::assertSame('未采集', $signals['queue_failed']['value']);
    }

    public function testCaptureSamplesEachFactOnceAndPreservesHealthyZeroes(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            /** @var array<string,int> */
            public array $calls = [];

            public function database(): bool
            {
                $this->record(__FUNCTION__);
                return true;
            }

            public function diskFreeMb(): int
            {
                $this->record(__FUNCTION__);
                return 800;
            }

            public function queueCounts(): array
            {
                $this->record(__FUNCTION__);
                return ['pending' => 0, 'failed' => 0];
            }

            public function refundPending(): int
            {
                $this->record(__FUNCTION__);
                return 0;
            }

            public function managedAfterSalesPending(): int
            {
                $this->record(__FUNCTION__);
                return 0;
            }

            public function managedDeliveryOperations(): array
            {
                $this->record(__FUNCTION__);
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }

            public function capturedAt(): int
            {
                $this->record(__FUNCTION__);
                return 1784635200;
            }

            private function record(string $method): void
            {
                $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
            }
        };

        $snapshot = RuntimeHealthSnapshot::capture($collector);
        $queue = $snapshot->queue()->value();

        self::assertTrue($snapshot->database()->value());
        self::assertSame(800, $snapshot->diskFreeMb()->value());
        self::assertIsArray($queue);
        self::assertSame(0, $queue['pending']);
        self::assertSame(0, $queue['failed']);
        self::assertSame(0, $snapshot->refundPending()->value());
        self::assertSame(0, $snapshot->managedAfterSalesPending()->value());
        self::assertSame(1784635200, $snapshot->capturedAt()->value());
        foreach ([$snapshot->database(), $snapshot->diskFreeMb(), $snapshot->queue(), $snapshot->refundPending(), $snapshot->managedAfterSalesPending(), $snapshot->capturedAt()] as $fact) {
            self::assertTrue($fact->isAvailable());
            self::assertNull($fact->error());
        }
        self::assertSame([
            'database' => 1,
            'diskFreeMb' => 1,
            'queueCounts' => 1,
            'refundPending' => 1,
            'managedAfterSalesPending' => 1,
            'managedDeliveryOperations' => 1,
            'capturedAt' => 1,
        ], $collector->calls);
    }

    public function testCaptureMarksFailuresUnavailableAndSanitizesErrors(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            /** @var array<string,int> */
            public array $calls = [];

            public function database(): bool
            {
                return $this->fail(__FUNCTION__);
            }

            public function diskFreeMb(): int
            {
                return $this->fail(__FUNCTION__);
            }

            public function queueCounts(): array
            {
                return $this->fail(__FUNCTION__);
            }

            public function refundPending(): int
            {
                return $this->fail(__FUNCTION__);
            }

            public function managedAfterSalesPending(): int
            {
                return $this->fail(__FUNCTION__);
            }

            public function managedDeliveryOperations(): array
            {
                return $this->fail(__FUNCTION__);
            }

            public function capturedAt(): int
            {
                return $this->fail(__FUNCTION__);
            }

            private function fail(string $method)
            {
                $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
                throw new RuntimeException(
                    'probe failed password=hunter2 token=raw-token at /Users/private/runtime/config.php'
                );
            }
        };

        $snapshot = RuntimeHealthSnapshot::capture($collector);
        $facts = [
            'database' => $snapshot->database(),
            'disk' => $snapshot->diskFreeMb(),
            'queue' => $snapshot->queue(),
            'refund' => $snapshot->refundPending(),
            'managed_aftersales' => $snapshot->managedAfterSalesPending(),
            'managed_delivery_operations' => $snapshot->managedDeliveryOperations(),
            'timestamp' => $snapshot->capturedAt(),
        ];

        foreach ($facts as $fact) {
            self::assertFalse($fact->isAvailable());
            self::assertNull($fact->value());
            $error = $fact->error();
            self::assertIsArray($error);
            self::assertSame(RuntimeException::class, $error['exception']);
            self::assertSame('runtime health probe unavailable', $error['message']);
            self::assertStringNotContainsString('hunter2', $error['message']);
            self::assertStringNotContainsString('raw-token', $error['message']);
            self::assertStringNotContainsString('/Users/private/runtime/config.php', $error['message']);
        }
        self::assertSame([
            'database' => 1,
            'diskFreeMb' => 1,
            'queueCounts' => 1,
            'refundPending' => 1,
            'managedAfterSalesPending' => 1,
            'managedDeliveryOperations' => 1,
            'capturedAt' => 1,
        ], $collector->calls);
    }

    public function testDatabaseCollectorUsesOneQueueAggregateAndKeepsEmptyCountsAvailable(): void
    {
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                return ['ping' => 1];
            }
            if (strpos($sql, 'wx_pending_vouchers') !== false) {
                return ['pending_count' => null, 'failed_count' => null];
            }
            if (strpos($sql, 'wx_refund_requests') !== false
                || (strpos($sql, 'wx_pet_delivery_aftersales') !== false && strpos($sql, 'AS generation_failed') === false)) {
                return ['n' => 0];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [
                    'generation_failed' => null,
                    'stale_jobs' => 0,
                    'escalations_pending' => 0,
                    'reminders_attention' => 0,
                    'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }
            return null;
        }) extends RecordingFakeDatabase {
        };

        $snapshot = RuntimeHealthSnapshot::capture(
            HealthCheck::databaseCollector($db, 800, 1784635200)
        );
        $queue = $snapshot->queue()->value();

        self::assertTrue($snapshot->database()->value());
        self::assertIsArray($queue);
        self::assertSame(0, $queue['pending']);
        self::assertSame(0, $queue['failed']);
        self::assertSame(0, $snapshot->refundPending()->value());
        self::assertSame(0, $snapshot->managedAfterSalesPending()->value());
        self::assertSame([
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ], $snapshot->managedDeliveryOperations()->value());
        self::assertSame(800, $snapshot->diskFreeMb()->value());
        self::assertSame(1784635200, $snapshot->capturedAt()->value());
        self::assertCount(5, $db->queries);
        self::assertCount(1, array_filter($db->queries, static function (array $query): bool {
            return strpos($query['sql'], 'wx_pending_vouchers') !== false;
        }));
    }

    public function testManagedDeliveryHealthGivesFreshQueuedJobsTimeForTheMinuteWorkerToClaimThem(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [
                    'generation_failed' => 0,
                    'stale_jobs' => 0,
                    'escalations_pending' => 0,
                    'reminders_attention' => 0,
                    'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }
            return null;
        });

        self::assertSame([
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ], HealthCheck::databaseCollector($db, 800, 1784635200)->managedDeliveryOperations());

        $sql = $db->queries[0]['sql'];
        self::assertStringContainsString("status = 'queued'", $sql);
        self::assertStringContainsString('COALESCE(next_attempt_at, created_at) <= NOW() - INTERVAL 10 MINUTE', $sql);
        self::assertStringNotContainsString('created_at <= NOW() - INTERVAL 10 MINUTE', $sql);
        self::assertStringContainsString("status = 'running' AND (lease_expires_at IS NULL OR lease_expires_at <= NOW())", $sql);
    }

    public function testManagedDeliveryHealthOnlyFlagsStalledOrFailedAuxiliaryWork(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [
                    'generation_failed' => 0,
                    'stale_jobs' => 0,
                    'escalations_pending' => 0,
                    'reminders_attention' => 0,
                    'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }
            return null;
        });

        self::assertSame([
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ], HealthCheck::databaseCollector($db, 800, 1784635200)->managedDeliveryOperations());

        $sql = $db->queries[0]['sql'];
        self::assertStringNotContainsString("status IN ('queued', 'running', 'failed')", $sql);
        foreach (['wx_pet_delivery_public_expiry_reminders', 'wx_pet_delivery_artifact_purges'] as $table) {
            self::assertStringContainsString($table, $sql);
        }
        self::assertSame(2, substr_count($sql, "WHERE status = 'failed'"));
        self::assertStringContainsString("j.version_number = d.current_version AND j.status = 'failed'", $sql);
        self::assertSame(3, substr_count($sql, 'COALESCE(next_attempt_at, created_at) <= NOW() - INTERVAL 10 MINUTE'));
        self::assertSame(3, substr_count($sql, "status = 'running' AND (lease_expires_at IS NULL OR lease_expires_at <= NOW())"));
        self::assertStringNotContainsString('(next_attempt_at IS NULL OR next_attempt_at <= NOW())', $sql);
    }

    public function testDatabaseCollectorCachesTheFirstConnectionFailure(): void
    {
        $calls = 0;
        $factory = static function () use (&$calls): Database {
            $calls++;
            throw new RuntimeException('connection failed');
        };
        $snapshot = RuntimeHealthSnapshot::capture(
            HealthCheck::databaseCollector(null, 800, 1784635200, $factory)
        );

        self::assertSame(1, $calls);
        self::assertFalse($snapshot->database()->isAvailable());
        self::assertFalse($snapshot->queue()->isAvailable());
        self::assertFalse($snapshot->refundPending()->isAvailable());
        self::assertFalse($snapshot->managedAfterSalesPending()->isAvailable());
        self::assertFalse($snapshot->managedDeliveryOperations()->isAvailable());
        self::assertSame(800, $snapshot->diskFreeMb()->value());
        self::assertSame(1784635200, $snapshot->capturedAt()->value());
    }

    public function testManagedDeliveryShapeIsValidatedAndFilteredToKnownKeys(): void
    {
        $malformed = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 800; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 'soon', 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $fact = RuntimeHealthSnapshot::capture($malformed)->managedDeliveryOperations();
        self::assertFalse($fact->isAvailable());
        $error = $fact->error();
        self::assertIsArray($error);
        self::assertSame(UnexpectedValueException::class, $error['exception']);
        self::assertNull($fact->value());

        $withExtraKey = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 800; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 1, 'stale_jobs' => 2, 'escalations_pending' => 3, 'reminders_attention' => 4, 'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0, 'rogue' => 9];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $filtered = RuntimeHealthSnapshot::capture($withExtraKey)->managedDeliveryOperations();
        self::assertTrue($filtered->isAvailable());
        self::assertSame([
            'generation_failed' => 1,
            'stale_jobs' => 2,
            'escalations_pending' => 3,
            'reminders_attention' => 4,
            'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ], $filtered->value());
    }

    public function testDatabasePingAcceptsStringOneAndRejectsBadRows(): void
    {
        $stringPing = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return ['ping' => '1'];
            }),
            800,
            1784635200
        );
        self::assertTrue($stringPing->database());

        foreach ([[], ['ping' => 0], null] as $row) {
            $collector = HealthCheck::databaseCollector(
                new RecordingFakeDatabase(static function () use ($row): ?array {
                    return $row;
                }),
                800,
                1784635200
            );
            try {
                $collector->database();
                self::fail('database() must reject row ' . var_export($row, true));
            } catch (RuntimeException $e) {
                self::assertSame('database health query returned no result', $e->getMessage());
            }
        }
    }

    public function testQueueCountsRequireBothKeysAndReturnInts(): void
    {
        $collector = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return ['pending_count' => '7', 'failed_count' => '3'];
            }),
            800,
            1784635200
        );
        self::assertSame(['pending' => 7, 'failed' => 3], $collector->queueCounts());

        $missingPending = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return ['failed_count' => 3];
            }),
            800,
            1784635200
        );
        try {
            $missingPending->queueCounts();
            self::fail('queueCounts() must reject a row missing pending_count');
        } catch (RuntimeException $e) {
            self::assertSame('queue health query returned no result', $e->getMessage());
        }
    }

    public function testScalarCountProbesReturnIntsAndRejectMalformedRows(): void
    {
        $collector = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (string $sql): ?array {
                return ['n' => '5'];
            }),
            800,
            1784635200
        );
        self::assertSame(5, $collector->refundPending());
        self::assertSame(5, $collector->managedAfterSalesPending());

        $nullRow = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return null;
            }),
            800,
            1784635200
        );
        try {
            $nullRow->refundPending();
            self::fail('refundPending() must reject a null row');
        } catch (RuntimeException $e) {
            self::assertSame('refund health query returned no result', $e->getMessage());
        }
        try {
            $nullRow->managedAfterSalesPending();
            self::fail('managedAfterSalesPending() must reject a null row');
        } catch (RuntimeException $e) {
            self::assertSame('managed after-sales health query returned no result', $e->getMessage());
        }

        $missingN = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return ['other' => 1];
            }),
            800,
            1784635200
        );
        try {
            $missingN->refundPending();
            self::fail('refundPending() must reject a row missing n');
        } catch (RuntimeException $e) {
            self::assertSame('refund health query returned no result', $e->getMessage());
        }
        try {
            $missingN->managedAfterSalesPending();
            self::fail('managedAfterSalesPending() must reject a row missing n');
        } catch (RuntimeException $e) {
            self::assertSame('managed after-sales health query returned no result', $e->getMessage());
        }
    }

    public function testManagedDeliveryOperationsValidatesRowAndCastsCounts(): void
    {
        $collector = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return [
                    'generation_failed' => '4',
                    'stale_jobs' => 2,
                    'escalations_pending' => 1,
                    'reminders_attention' => 0,
                    'purges_attention' => 3, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }),
            800,
            1784635200
        );
        self::assertSame([
            'generation_failed' => 4,
            'stale_jobs' => 2,
            'escalations_pending' => 1,
            'reminders_attention' => 0,
            'purges_attention' => 3, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ], $collector->managedDeliveryOperations());

        $nullRow = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return null;
            }),
            800,
            1784635200
        );
        try {
            $nullRow->managedDeliveryOperations();
            self::fail('managedDeliveryOperations() must reject a null row');
        } catch (RuntimeException $e) {
            self::assertSame('managed delivery health query returned no result', $e->getMessage());
        }

        $missingKey = HealthCheck::databaseCollector(
            new RecordingFakeDatabase(static function (): ?array {
                return [
                    'generation_failed' => 0,
                    'escalations_pending' => 0,
                    'reminders_attention' => 0,
                    'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }),
            800,
            1784635200
        );
        try {
            $missingKey->managedDeliveryOperations();
            self::fail('managedDeliveryOperations() must reject a row missing stale_jobs');
        } catch (RuntimeException $e) {
            self::assertSame('managed delivery health query returned incomplete result', $e->getMessage());
        }
    }

    public function testDatabaseFactoryFailurePropagatesOriginalException(): void
    {
        $collector = HealthCheck::databaseCollector(null, 800, 1784635200, static function (): Database {
            throw new RuntimeException('connection failed');
        });

        try {
            $collector->database();
            self::fail('database() must propagate the factory exception');
        } catch (RuntimeException $e) {
            self::assertSame('connection failed', $e->getMessage());
        }
    }

    public function testQueueShapeRequiresBothPendingAndFailedKeys(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 800; }
            public function queueCounts(): array { return ['pending' => 'soon', 'failed' => 3]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $fact = RuntimeHealthSnapshot::capture($collector)->queue();
        self::assertFalse($fact->isAvailable());
        $error = $fact->error();
        self::assertIsArray($error);
        self::assertSame(UnexpectedValueException::class, $error['exception']);
        self::assertNull($fact->value());
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private static function collectorWith(array $overrides): RuntimeHealthCollector
    {
        return new class($overrides) implements RuntimeHealthCollector {
            /** @var array<string,mixed> */
            private array $o;

            /** @param array<string,mixed> $o */
            public function __construct(array $o)
            {
                $this->o = $o;
            }

            public function database(): bool { return $this->o['database'] ?? true; }
            public function diskFreeMb(): int { return $this->o['disk'] ?? 800; }
            public function queueCounts(): array { return $this->o['queue'] ?? ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };
    }

    /**
     * @dataProvider unavailableRequiredProbeProvider
     */
    public function testUnavailableRequiredProbeDegradesPublicHealthEvenWhenDbAndQueueAreUp(string $failedCheck): void
    {
        $collector = new class($failedCheck) implements RuntimeHealthCollector {
            private string $failedCheck;

            public function __construct(string $failedCheck)
            {
                $this->failedCheck = $failedCheck;
            }

            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 800; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int
            {
                if ($this->failedCheck === 'refund_pending') {
                    throw new RuntimeException('Table wx_refund_requests does not exist');
                }
                return 0;
            }
            public function managedAfterSalesPending(): int
            {
                if ($this->failedCheck === 'managed_aftersales') {
                    throw new RuntimeException('Table wx_pet_delivery_aftersales does not exist');
                }
                return 0;
            }
            public function managedDeliveryOperations(): array
            {
                if ($this->failedCheck === 'managed_delivery') {
                    throw new RuntimeException('Table wx_pet_deliveries does not exist');
                }
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $result = HealthCheck::buildPayload(false, RuntimeHealthSnapshot::capture($collector));

        self::assertFalse($result['healthy']);
        self::assertSame('degraded', $result['payload']['status']);
        self::assertTrue($result['payload']['checks']['db']);
        self::assertTrue($result['payload']['checks']['queue']);
        self::assertFalse($result['payload']['checks'][$failedCheck]);
        self::assertArrayNotHasKey('details', $result['payload']);
    }

    /** @return array<string,array{0:string}> */
    public function unavailableRequiredProbeProvider(): array
    {
        return [
            'managed_delivery' => ['managed_delivery'],
            'refund_pending' => ['refund_pending'],
            'managed_aftersales' => ['managed_aftersales'],
        ];
    }

    public function testAllGreenCollectorYieldsHealthyPayloadWithAllCheckKeys(): void
    {
        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith([])));

        self::assertTrue($result['healthy']);
        self::assertSame('ok', $result['payload']['status']);
        self::assertSame(true, $result['payload']['checks']['db']);
        self::assertSame(true, $result['payload']['checks']['disk']);
        self::assertSame(true, $result['payload']['checks']['queue']);
        self::assertSame(true, $result['payload']['checks']['refund_pending']);
        self::assertSame(true, $result['payload']['checks']['managed_aftersales']);
        self::assertSame(true, $result['payload']['checks']['managed_delivery']);
        self::assertSame(true, $result['payload']['checks']['tmp_writable']);
        self::assertSame(true, $result['payload']['checks']['classmap_ok']);
        self::assertSame(true, $result['payload']['checks']['memory']);
    }

    public function testDatabaseFalseValueMarksCheckFailed(): void
    {
        // 探针正常返回 false（非异常）→ 必须标为不健康
        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith(['database' => false])));

        self::assertFalse($result['healthy']);
        self::assertFalse($result['payload']['checks']['db']);
        self::assertSame('degraded', $result['payload']['status']);
    }

    public function testDiskUnavailableReportsZeroMbInDetails(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { throw new RuntimeException('df failed'); }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture($collector));

        self::assertFalse($result['healthy']);
        self::assertFalse($result['payload']['checks']['disk']);
        self::assertSame(0, $result['payload']['details']['disk_free_mb']);
    }

    public function testQueuePendingZeroIsHealthy(): void
    {
        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith(['queue' => ['pending' => 0, 'failed' => 0]])));

        self::assertTrue($result['payload']['checks']['queue']);
        self::assertTrue($result['healthy']);
    }

    public function testQueueMissingPendingKeyIsUnhealthy(): void
    {
        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith([])));
        // 对照：先确认健康基线
        self::assertTrue($result['healthy']);

        $badCollector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 800; }
            public function queueCounts(): array { return ['failed' => 3]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $bad = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture($badCollector));
        self::assertFalse($bad['payload']['checks']['queue']);
        self::assertFalse($bad['healthy']);
        self::assertSame(-1, $bad['payload']['details']['pending_queue']);
    }

    public function testMemoryUsageIsRoundedIntMegabytes(): void
    {
        $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith([])));

        $expected = (int) round(memory_get_usage(true) / 1024 / 1024);
        self::assertSame($expected, $result['payload']['details']['memory_usage_mb']);
    }

    public function testDiskThresholdEnvZeroFallsBackToMinimumOne(): void
    {
        EnvConfig::setForTesting(['HEALTH_DISK_FREE_MIN_MB' => '0']);
        try {
            $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith(['disk' => 0])));
            self::assertFalse($result['payload']['checks']['disk'], '阈值下限 1：disk=0 应判不健康');
        } finally {
            EnvConfig::resetForTesting();
        }
    }

    public function testDiskThresholdEnvOne(): void
    {
        EnvConfig::setForTesting(['HEALTH_DISK_FREE_MIN_MB' => '1']);
        try {
            $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith(['disk' => 1])));
            self::assertTrue($result['payload']['checks']['disk'], 'disk=1 达到 min=1 应判健康');
        } finally {
            EnvConfig::resetForTesting();
        }
    }

    public function testQueueMaxEnvZeroFallsBackToMinimumOne(): void
    {
        EnvConfig::setForTesting(['HEALTH_PENDING_QUEUE_MAX' => '0']);
        try {
            $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith(['queue' => ['pending' => 1, 'failed' => 0]])));
            self::assertTrue($result['payload']['checks']['queue'], '阈值下限 1：pending=1 应判健康');
        } finally {
            EnvConfig::resetForTesting();
        }
    }

    public function testQueueMaxEnvOne(): void
    {
        EnvConfig::setForTesting(['HEALTH_PENDING_QUEUE_MAX' => '1']);
        try {
            $result = HealthCheck::buildPayload(true, RuntimeHealthSnapshot::capture(self::collectorWith(['queue' => ['pending' => 2, 'failed' => 0]])));
            self::assertFalse($result['payload']['checks']['queue'], 'pending=2 超过 max=1 应判不健康');
        } finally {
            EnvConfig::resetForTesting();
        }
    }
}

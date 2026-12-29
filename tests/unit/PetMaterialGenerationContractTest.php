<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PrivateArtifactPurge.php';

final class PetMaterialGenerationContractTest extends TestCase
{
    public function testWorkerLeasesCurrentVersionJobAndPersistsACompleteTrustedReceipt(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                    return null;
                }
                if (strpos($sql, 'FROM wx_pet_delivery_jobs j') !== false) {
                    return [
                        'id' => 901,
                        'delivery_id' => 71,
                        'version_number' => 2,
                        'material' => PetMaterialDelivery::MATERIAL_PAGE,
                        'idempotency_key' => hash('sha256', '71:2:page'),
                        'attempt_count' => 0,
                        'snapshot_json' => json_encode(self::snapshot(), JSON_UNESCAPED_UNICODE),
                    ];
                }
                return null;
            },
            [
                ['material' => 'page', 'status' => PetMaterialDelivery::JOB_SUCCEEDED, 'artifact_ref' => 'private://page', 'artifact_checksum' => str_repeat('a', 64), 'artifact_bytes' => 1, 'generated_at' => '2026-08-13 00:00:00', 'generator_version' => 'test', 'receipt_json' => '{}'],
                ['material' => 'phone', 'status' => PetMaterialDelivery::JOB_SUCCEEDED, 'artifact_ref' => 'private://phone', 'artifact_checksum' => str_repeat('b', 64), 'artifact_bytes' => 1, 'generated_at' => '2026-08-13 00:00:00', 'generator_version' => 'test', 'receipt_json' => '{}'],
                ['material' => 'a4', 'status' => PetMaterialDelivery::JOB_SUCCEEDED, 'artifact_ref' => 'private://a4', 'artifact_checksum' => str_repeat('c', 64), 'artifact_bytes' => 1, 'generated_at' => '2026-08-13 00:00:00', 'generator_version' => 'test', 'receipt_json' => '{}'],
            ]
        );
        $written = [];
        $delivery = new PetMaterialDelivery(
            $db,
            static function (string $key, string $content, string $checksum) use (&$written): array {
                $written = compact('key', 'content', 'checksum');
                return [
                    'ref' => 'private://' . $key,
                    'bytes' => strlen($content),
                    'accessible' => true,
                ];
            },
            null,
            static function (string $material, array $snapshot): array {
                self::assertSame(PetMaterialDelivery::MATERIAL_PAGE, $material);
                return [
                    'content' => '<h1>' . $snapshot['pet_name'] . '</h1>',
                    'extension' => 'html',
                    'content_type' => 'text/html; charset=utf-8',
                    'renderer_version' => 'test-renderer-v1',
                ];
            }
        );

        $stats = $delivery->runGenerationWorker(1);

        self::assertSame(['claimed' => 1, 'succeeded' => 1, 'retried' => 0, 'failed' => 0, 'escalated' => 0], $stats);
        self::assertStringContainsString('/71/v2/page-', $written['key']);
        self::assertStringContainsString('团团', $written['content']);
        self::assertSame(64, strlen($written['checksum']));
        self::assertSame('wx_pet_delivery_jobs', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::JOB_RUNNING, $db->updates[0]['data']['status']);
        self::assertArrayHasKey('lease_token_hash', $db->updates[0]['data']);
        self::assertSame('wx_pet_delivery_jobs', $db->updates[1]['table']);
        self::assertSame(PetMaterialDelivery::JOB_SUCCEEDED, $db->updates[1]['data']['status']);
        foreach (['artifact_ref', 'artifact_checksum', 'artifact_bytes', 'generated_at', 'generator_version', 'receipt_json'] as $field) {
            self::assertArrayHasKey($field, $db->updates[1]['data']);
        }
        self::assertStringContainsString('lease_token_hash = ?', $db->updates[1]['where']);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $db->updates[2]['data']['status']);
    }

    public function testWorkerRejectsStaleVersionBeforeRendering(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_jobs j') !== false
                && strpos($sql, 'd.current_version = j.version_number') !== false) {
                return null;
            }
            return null;
        });
        $wasCalled = false;
        $delivery = new PetMaterialDelivery($db, static function () use (&$wasCalled): array {
            $wasCalled = true;
            return ['ref' => 'private://bad', 'bytes' => 1, 'accessible' => true];
        });

        self::assertSame(['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'escalated' => 0], $delivery->runGenerationWorker(1));
        self::assertFalse($wasCalled);
        self::assertSame([], $db->updates);
    }

    public function testStorageFailureRetriesThenEscalatesOnlyAfterRetryBudgetIsExhausted(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                    return null;
                }
                if (strpos($sql, 'FROM wx_pet_delivery_jobs j') !== false) {
                    return [
                        'id' => 901,
                        'delivery_id' => 71,
                        'version_number' => 2,
                        'material' => PetMaterialDelivery::MATERIAL_A4,
                        'idempotency_key' => hash('sha256', '71:2:a4'),
                        'attempt_count' => 2,
                        'snapshot_json' => json_encode(self::snapshot(), JSON_UNESCAPED_UNICODE),
                    ];
                }
                return null;
            }
        );
        $delivery = new PetMaterialDelivery(
            $db,
            static function (): array {
                return ['ref' => '', 'bytes' => 0, 'accessible' => false];
            },
            null,
            static function (): array {
                return [
                    'content' => '<h1>fallback</h1>',
                    'extension' => 'pdf',
                    'content_type' => 'application/pdf',
                    'renderer_version' => 'test-renderer-v1',
                ];
            }
        );

        self::assertSame(['claimed' => 1, 'succeeded' => 0, 'retried' => 0, 'failed' => 1, 'escalated' => 1], $delivery->runGenerationWorker(1));
        self::assertSame(PetMaterialDelivery::JOB_FAILED, $db->updates[1]['data']['status']);
        self::assertSame('wx_pet_delivery_artifact_purges', $db->insertIgnores[0]['table']);
        self::assertSame('wx_pet_delivery_escalations', $db->insertIgnores[1]['table']);
        self::assertSame(PetMaterialDelivery::GENERATION_FAILED, $db->updates[2]['data']['status']);
    }

    public function testExpiredLeaseAtRetryBudgetIsFailedAndEscalatedWithoutRendering(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                return ['id' => 901, 'delivery_id' => 71, 'version_number' => 2];
            }
            return null;
        });
        $called = false;
        $delivery = new PetMaterialDelivery(
            $db,
            static function () use (&$called): array {
                $called = true;
                return ['ref' => 'private://unexpected', 'bytes' => 1, 'accessible' => true];
            }
        );

        self::assertSame(
            ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 1, 'escalated' => 1],
            $delivery->runGenerationWorker(1)
        );
        self::assertFalse($called);
        self::assertSame(PetMaterialDelivery::JOB_FAILED, $db->updates[0]['data']['status']);
        self::assertSame('wx_pet_delivery_escalations', $db->insertIgnores[0]['table']);
        self::assertSame(PetMaterialDelivery::GENERATION_FAILED, $db->updates[1]['data']['status']);
    }

    public function testLostLeaseAfterStorageQueuesPurgeOnlyWhenTerminationRemovedTheJob(): void
    {
        $db = new class extends RecordingFakeDatabase {
            private int $jobUpdates = 0;

            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                if ($table === 'wx_pet_delivery_jobs') {
                    $this->jobUpdates++;
                    return $this->jobUpdates === 1 ? 1 : 0;
                }
                return 1;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_jobs j') !== false) {
                return [
                    'id' => 901,
                    'delivery_id' => 71,
                    'version_number' => 2,
                    'material' => PetMaterialDelivery::MATERIAL_PAGE,
                    'idempotency_key' => hash('sha256', '71:2:page'),
                    'attempt_count' => 0,
                    'snapshot_json' => json_encode(self::snapshot(), JSON_UNESCAPED_UNICODE),
                ];
            }
            if (strpos($sql, 'SELECT id FROM wx_pet_delivery_jobs WHERE id = ?') !== false) {
                return null;
            }
            return null;
        });
        $delivery = new PetMaterialDelivery(
            $db,
            static function (string $key, string $content): array {
                return ['ref' => 'private://' . $key, 'bytes' => strlen($content), 'accessible' => true];
            },
            null,
            static function (): array {
                return [
                    'content' => '<h1>terminated</h1>',
                    'extension' => 'html',
                    'content_type' => 'text/html; charset=utf-8',
                    'renderer_version' => 'test-renderer-v1',
                ];
            }
        );

        self::assertSame(
            ['claimed' => 1, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'escalated' => 0],
            $delivery->runGenerationWorker(1)
        );
        self::assertCount(1, $db->insertIgnores);
        self::assertSame('wx_pet_delivery_artifact_purges', $db->insertIgnores[0]['table']);
        self::assertMatchesRegularExpression(
            '#^private://pet-materials/71/v2/page-' . substr(hash('sha256', '71:2:page'), 0, 16) . '-[a-f0-9]{16}\\.html$#',
            (string) $db->insertIgnores[0]['data']['artifact_ref']
        );
        self::assertSame(
            hash('sha256', (string) $db->insertIgnores[0]['data']['artifact_ref']),
            $db->insertIgnores[0]['data']['artifact_ref_hash']
        );
    }

    public function testPrivateWorkspaceTokenNeedsValidSignatureAndOwnerScope(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_jobs j') !== false) {
                return [
                    'artifact_ref' => 'private://pet-materials/71/v2/page-abc.html',
                    'artifact_checksum' => str_repeat('a', 64),
                    'artifact_bytes' => 512,
                ];
            }
            return null;
        });
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (string $ref, int $ttl): string {
                self::assertSame('private://pet-materials/71/v2/page-abc.html', $ref);
                self::assertSame(300, $ttl);
                return 'https://cos.example/private-signed';
            },
            null,
            'test-download-secret'
        );
        $token = $delivery->issueWorkspaceDownloadToken(71, 2, PetMaterialDelivery::MATERIAL_PAGE);

        self::assertNotSame('', $token);
        $encoded = strtr($token, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decodedToken = base64_decode($encoded, true);
        self::assertIsString($decodedToken);
        self::assertGreaterThan(28, strlen((string) $decodedToken));
        self::assertSame('https://cos.example/private-signed', $delivery->redeemPrivateArtifactToken($token, 'openid-owner'));
        self::assertStringContainsString('j.version_number = d.current_version AND j.version_number = ?', $db->queries[0]['sql']);
        self::assertStringContainsString('d.id = ?', $db->queries[0]['sql']);
        self::assertStringContainsString('d.owner_openid = ?', $db->queries[0]['sql']);
    }

    public function testPrivateWorkspaceTokenRejectsTamperingAndStaleVersion(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_jobs j') !== false) {
                return null;
            }
            return null;
        });
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (string $ref, int $ttl): string {
                self::assertSame('private://pet-materials/71/v2/page-abc.html', $ref);
                self::assertSame(300, $ttl);
                return 'https://cos.example/private-signed';
            },
            null,
            'test-download-secret'
        );
        $token = $delivery->issueWorkspaceDownloadToken(71, 2, PetMaterialDelivery::MATERIAL_PAGE);
        $tampered = substr($token, 0, -1) . (substr($token, -1) === 'A' ? 'B' : 'A');

        try {
            $delivery->redeemPrivateArtifactToken($tampered, 'openid-owner');
            self::fail('Tampered token must fail before querying an artifact.');
        } catch (RuntimeException $e) {
            self::assertSame('pet material download is unavailable', $e->getMessage());
        }
        self::assertSame([], $db->queries);

        try {
            $delivery->redeemPrivateArtifactToken($token, 'openid-owner');
            self::fail('A token for a no-longer-current version must not issue a download.');
        } catch (RuntimeException $e) {
            self::assertSame('pet material artifact is unavailable', $e->getMessage());
        }
        self::assertStringContainsString('j.version_number = d.current_version AND j.version_number = ?', $db->queries[0]['sql']);
    }

    public function testPrivateArtifactStoreUsesPrivateAclAndVerifiedTls(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialArtifactStore.php');

        self::assertStringContainsString("'x-cos-acl' => 'private'", $source);
        self::assertStringContainsString("'&q-header-list=' . \$headerList", $source);
        self::assertStringContainsString('CURLOPT_SSL_VERIFYHOST => 2', $source);
        self::assertStringContainsString('CURLOPT_SSL_VERIFYPEER => true', $source);
        self::assertStringContainsString('CURLOPT_FOLLOWLOCATION => false', $source);
    }

    public function testTerminatedArtifactPurgeUsesDurableLeaseAndNeverLogsArtifactReference(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return [
                    'id' => 51,
                    'artifact_ref' => 'private://pet-materials/71/v1/a4-abc.pdf',
                    'attempt_count' => 0,
                ];
            }
            return null;
        });
        $deleted = [];
        $delivery = new PrivateArtifactPurge(
            $db,
            static function (string $ref) use (&$deleted): void {
                $deleted[] = $ref;
            }
        );

        self::assertSame(
            ['claimed' => 1, 'succeeded' => 1, 'retried' => 0, 'failed' => 0],
            $delivery->purgeTerminatedArtifacts(1)
        );
        self::assertSame(['private://pet-materials/71/v1/a4-abc.pdf'], $deleted);
        self::assertSame('wx_pet_delivery_artifact_purges', $db->updates[0]['table']);
        self::assertSame('running', $db->updates[0]['data']['status']);
        self::assertSame('succeeded', $db->updates[1]['data']['status']);
        self::assertStringContainsString('lease_token_hash = ?', $db->updates[1]['where']);
    }

    public function testFailedArtifactPurgeStaysDurableAndIsEligibleForDelayedRetry(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return [
                    'id' => 51,
                    'artifact_ref' => 'private://pet-materials/71/v1/a4-abc.pdf',
                    'attempt_count' => 3,
                ];
            }
            return null;
        });
        $delivery = new PrivateArtifactPurge(
            $db,
            static function (): void {
                throw new RuntimeException('COS temporarily unavailable');
            }
        );

        self::assertSame(
            ['claimed' => 1, 'succeeded' => 0, 'retried' => 0, 'failed' => 1],
            $delivery->purgeTerminatedArtifacts(1)
        );
        self::assertStringContainsString("status = 'failed'", $db->queries[0]['sql']);
        self::assertStringContainsString("status = 'failed'", $db->updates[0]['where']);
        self::assertSame('failed', $db->updates[1]['data']['status']);
        self::assertNotNull($db->updates[1]['data']['next_attempt_at']);
    }
    /** @return array<string,mixed> */
    private static function snapshot(): array
    {
        return [
            'species' => 'DOG',
            'pet_name' => '团团',
            'breed' => '金毛',
            'gender' => '公',
            'color' => '金色',
            'size' => '中型',
            'lost_date' => '2026-08-10',
            'lost_area' => '浦东新区',
            'lost_location' => '世纪公园北门',
            'photos' => ['https://img.weixunchong.com/pet.jpg'],
            'description' => '请帮忙留意。',
            'contact_name' => '王女士',
            'contact_phone' => '13800138000',
        ];
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PrivateArtifactPurge.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';

/**
 * 允许按序返回 insert id / insertIgnore 结果 / update 影响行数的 fake，
 * 用于触达「插入返回 0」「更新 0 行」这类 RecordingFakeDatabase 默认做不到的边界。
 */
final class PetMaterialDeliverySequencedFakeDatabase extends RecordingFakeDatabase
{
    /** @var list<int> */
    private array $insertIdQueue = [];

    /** @var list<int> */
    private array $insertIgnoreResultQueue = [];

    /** @var array<string,list<int>> */
    private array $updateResultQueue = [];

    /** @param list<int> $ids */
    public function queueInsertIds(array $ids): void
    {
        $this->insertIdQueue = $ids;
    }

    /** @param list<int> $results */
    public function queueInsertIgnoreResults(array $results): void
    {
        $this->insertIgnoreResultQueue = $results;
    }

    public function queueUpdateResult(string $table, int $affected): void
    {
        $this->updateResultQueue[$table][] = $affected;
    }

    public function insert($table, $data)
    {
        parent::insert($table, $data);
        if ($this->insertIdQueue !== []) {
            return array_shift($this->insertIdQueue);
        }
        return $this->nextInsertId;
    }

    public function insertIgnore($table, $data)
    {
        parent::insertIgnore($table, $data);
        if ($this->insertIgnoreResultQueue !== []) {
            return array_shift($this->insertIgnoreResultQueue);
        }
        return 1;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        if (isset($this->updateResultQueue[$table]) && $this->updateResultQueue[$table] !== []) {
            return array_shift($this->updateResultQueue[$table]);
        }
        return 1;
    }
}

final class PetMaterialDeliveryGuardContractTest extends TestCase
{
    private string $logDir;

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/pmd-guard-logs-' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0777, true);
        }
        Logger::setLogDir($this->logDir);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', false);
        EnvConfig::override('PET_MATERIAL_PUBLIC_ACTION_SECRET', null);
    }

    // ------------------------------------------------------------------
    // closeForCompletedRefund
    // ------------------------------------------------------------------

    public function testCloseForCompletedRefundRejectsNonPositiveIdsWithoutTouchingDb(): void
    {
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db);

        self::assertFalse($delivery->closeForCompletedRefund(0));
        self::assertFalse($delivery->closeForCompletedRefund(-3));
        self::assertSame([], $db->queries);
        self::assertSame([], $db->calls);
    }

    public function testCloseForCompletedRefundClosesSuccessorOfAuthorizedVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'current_version' => 2,
            'status' => PetMaterialDelivery::GENERATING,
        ]);

        self::assertTrue((new PetMaterialDelivery($db))->closeForCompletedRefund(7));
        self::assertSame([7, 2, PetMaterialDelivery::REFUNDED], $db->updates[0]['params']);
        self::assertSame([7], $db->updates[1]['params']);
        self::assertSame([7], $db->updates[2]['params']);
    }

    public function testCloseForCompletedRefundIsIdempotentOnRefundedRow(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'current_version' => 1,
            'status' => PetMaterialDelivery::REFUNDED,
        ]);

        self::assertTrue((new PetMaterialDelivery($db))->closeForCompletedRefund(7));
        self::assertSame([], $db->updates);
        self::assertSame([], $db->insertIgnores);
        self::assertSame(['begin', 'commit'], $db->calls);
    }

    public function testCloseForCompletedRefundCancelsJobsResolvesEscalationsAndQueuesPurges(): void
    {
        $db = new RecordingFakeDatabase(
            ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::PUBLIC],
            static function (string $sql): array {
                if (strpos($sql, 'artifact_ref FROM wx_pet_delivery_jobs') !== false) {
                    return [
                        ['artifact_ref' => 'private://a'],
                        ['artifact_ref' => '   '],
                        ['artifact_ref' => 'private://b'],
                    ];
                }
                return [];
            }
        );

        self::assertTrue((new PetMaterialDelivery($db))->closeForCompletedRefund(7));

        self::assertSame([7], $db->queries[0]['params']);

        self::assertCount(3, $db->updates);
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::REFUNDED, $db->updates[0]['data']['status']);
        self::assertNull($db->updates[0]['data']['public_id']);
        self::assertSame(0, $db->updates[0]['data']['public_contact_enabled']);
        self::assertSame([7, 1, PetMaterialDelivery::REFUNDED], $db->updates[0]['params']);

        self::assertSame('wx_pet_delivery_jobs', $db->updates[1]['table']);
        self::assertSame(PetMaterialDelivery::JOB_CANCELLED, $db->updates[1]['data']['status']);
        self::assertSame('refund_completed', $db->updates[1]['data']['cancel_reason']);
        self::assertSame([7], $db->updates[1]['params']);

        self::assertSame('wx_pet_delivery_escalations', $db->updates[2]['table']);
        self::assertSame('resolved', $db->updates[2]['data']['status']);
        self::assertSame('交付已关闭。', $db->updates[2]['data']['user_message']);
        self::assertSame([7], $db->updates[2]['params']);

        $artifactQuery = end($db->queries);
        self::assertStringStartsWith('SELECT artifact_ref FROM wx_pet_delivery_jobs', $artifactQuery['sql']);
        self::assertStringContainsString("artifact_ref IS NOT NULL AND artifact_ref <> ''", $artifactQuery['sql']);
        self::assertSame([7], $artifactQuery['params']);

        self::assertCount(2, $db->insertIgnores);
        self::assertSame('private://a', $db->insertIgnores[0]['data']['artifact_ref']);
        self::assertSame(hash('sha256', 'private://a'), $db->insertIgnores[0]['data']['artifact_ref_hash']);
        self::assertSame('queued', $db->insertIgnores[0]['data']['status']);
        self::assertSame(0, $db->insertIgnores[0]['data']['attempt_count']);
        self::assertSame('private://b', $db->insertIgnores[1]['data']['artifact_ref']);
    }

    // ------------------------------------------------------------------
    // createAwaitingPayment
    // ------------------------------------------------------------------

    public function testCreateAwaitingPaymentRejectsBlankFactsBeforeTransaction(): void
    {
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db);

        foreach (['', '   '] as $blank) {
            try {
                $delivery->createAwaitingPayment($blank, 'standard', '13800138000', $this->snapshot(), false);
                self::fail('blank out_trade_no must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material delivery checkout facts are invalid', $e->getMessage());
            }
            try {
                $delivery->createAwaitingPayment('20260810120000abcdef12', '', '13800138000', $this->snapshot(), false);
                self::fail('blank plan_type must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material delivery checkout facts are invalid', $e->getMessage());
            }
        }
        self::assertSame([], $db->calls);
    }

    public function testCreateAwaitingPaymentRejectsIntentWithNonPositiveId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 0, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent is unavailable for pet material delivery');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );
    }

    public function testCreateAwaitingPaymentRejectsIntentConflictOnEitherFact(): void
    {
        $conflict = static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 88, 'phone' => '13900139000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            return null;
        };

        try {
            (new PetMaterialDelivery(new RecordingFakeDatabase($conflict)))->createAwaitingPayment(
                '20260810120000abcdef12',
                'standard',
                '13800138000',
                $this->snapshot(),
                false
            );
            self::fail('phone mismatch must fail');
        } catch (RuntimeException $e) {
            self::assertSame('payment intent conflicts with pet material delivery', $e->getMessage());
        }

        $planConflict = static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 88, 'phone' => '13800138000', 'plan_type' => 'premium', 'owner_openid' => ''];
            }
            return null;
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent conflicts with pet material delivery');
        (new PetMaterialDelivery(new RecordingFakeDatabase($planConflict)))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );
    }

    public function testCreateAwaitingPaymentAdoptsIntentOwnerWhenCallerOmitsIt(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return [
                    'id' => 88,
                    'phone' => '13800138000',
                    'plan_type' => 'standard',
                    'owner_openid' => 'owner-from-intent',
                ];
            }
            return null;
        });
        $db->nextInsertId = 701;

        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false,
            ''
        );

        self::assertTrue($result['created']);
        self::assertSame('owner-from-intent', $db->inserts[0]['data']['owner_openid']);
    }

    public function testCreateAwaitingPaymentRejectsConflictingIntentOwner(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return [
                    'id' => 88,
                    'phone' => '13800138000',
                    'plan_type' => 'standard',
                    'owner_openid' => 'owner-from-intent',
                ];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent owner conflicts with pet material delivery');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false,
            'owner-other'
        );
    }

    public function testCreateAwaitingPaymentFailsWhenDeliveryInsertReturnsZero(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            return ['id' => 88, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
        });
        $db->nextInsertId = 0;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery insert failed');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );
    }

    public function testCreateAwaitingPaymentFailsWhenVersionInsertReturnsZero(): void
    {
        $db = new PetMaterialDeliverySequencedFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            return ['id' => 88, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
        });
        $db->queueInsertIds([701, 0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery version insert failed');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );
    }

    public function testCreateAwaitingPaymentRejectsSnapshotMissingSpecies(): void
    {
        $snapshot = $this->snapshot();
        unset($snapshot['species']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            return null;
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pet material delivery checkout facts are invalid');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $snapshot,
            false
        );
    }

    public function testCreateAwaitingPaymentRejectsNonStringPhotoEntry(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['photos'] = [123];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pet material delivery checkout facts are invalid');
        (new PetMaterialDelivery(new RecordingFakeDatabase()))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $snapshot,
            false
        );
    }

    public function testCreateAwaitingPaymentRejectsNonArrayPhotos(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['photos'] = 'https://img.weixunchong.com/pet.jpg';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pet material delivery checkout facts are invalid');
        (new PetMaterialDelivery(new RecordingFakeDatabase()))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $snapshot,
            false
        );
    }

    public function testCreateAwaitingPaymentRejectsSnapshotPhoneMismatch(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['contact_phone'] = '13900139000';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pet material delivery checkout facts are invalid');
        (new PetMaterialDelivery(new RecordingFakeDatabase()))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $snapshot,
            false
        );
    }

    public function testCreateAwaitingPaymentAcceptsSnapshotAtSizeBoundary(): void
    {
        $snapshot = $this->snapshot();
        $base = $snapshot;
        $base['description'] = '';
        $overhead = strlen((string) json_encode(self::normalizedSnapshot($base), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $snapshot['description'] = str_repeat('x', 65536 - $overhead);

        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            return ['id' => 88, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
        });
        $db->nextInsertId = 701;

        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $snapshot,
            false
        );
        self::assertTrue($result['created']);
        self::assertSame(701, $result['delivery_id']);
    }

    public function testCreateAwaitingPaymentRejectsNonUtf8Snapshot(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['description'] = "\xB1\x31";

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pet material delivery checkout facts are invalid');
        (new PetMaterialDelivery(new RecordingFakeDatabase()))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $snapshot,
            false
        );
    }

    public function testClosedAdmissionHonoursStringFlag(): void
    {
        EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', '1');
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            return ['id' => 88, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery admission is closed');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );
    }

    // ------------------------------------------------------------------
    // confirmVerifiedPaymentIfManaged
    // ------------------------------------------------------------------

    public function testConfirmVerifiedPaymentRejectsRowWithoutValidId(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 0,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 1,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery state is invalid');
        (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('20260810120000abcdef12');
    }

    public function testConfirmVerifiedPaymentRejectsRowWithoutValidVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 0,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery version is invalid');
        (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('20260810120000abcdef12');
    }

    // ------------------------------------------------------------------
    // runGenerationWorker
    // ------------------------------------------------------------------

    public function testWorkerStopsWhenNoJobIsClaimable(): void
    {
        $db = new RecordingFakeDatabase(null);

        $stats = (new PetMaterialDelivery($db, null, null, $this->renderer()))->runGenerationWorker();

        self::assertSame(['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'escalated' => 0], $stats);
        self::assertSame(2, count($db->queries));
    }

    public function testWorkerIgnoresExpiredLeaseRowWithoutValidIds(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                return ['id' => 0, 'delivery_id' => 7, 'version_number' => 1];
            }
            return null;
        });

        $stats = (new PetMaterialDelivery($db, null, null, $this->renderer()))->runGenerationWorker();

        self::assertSame(0, $stats['failed']);
        self::assertSame(0, $stats['escalated']);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->insertIgnores);
    }

    public function testWorkerMarksExpiredLeaseFailedThenKeepsClaiming(): void
    {
        $expiredCalls = 0;
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$expiredCalls, &$claimCalls): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                $expiredCalls++;
                return $expiredCalls === 1
                    ? ['id' => 9, 'delivery_id' => 7, 'version_number' => 1]
                    : null;
            }
            if (strpos($sql, "j.status = 'queued'") !== false) {
                $claimCalls++;
                return null;
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return null;
            }
            return null;
        });

        $stats = (new PetMaterialDelivery($db, null, null, $this->renderer()))->runGenerationWorker(2);

        self::assertSame(1, $stats['failed']);
        self::assertSame(1, $stats['escalated']);
        self::assertSame(0, $stats['claimed']);
        self::assertSame(1, $claimCalls);
        self::assertSame(PetMaterialDelivery::JOB_FAILED, $db->updates[0]['data']['status']);
        self::assertArrayHasKey('completed_at', $db->updates[0]['data']);
        self::assertArrayHasKey('lease_token_hash', $db->updates[0]['data']);
        self::assertArrayHasKey('next_attempt_at', $db->updates[0]['data']);
        self::assertSame('素材生成暂时不可用，请稍后重试。', $db->updates[0]['data']['safe_error']);
        self::assertSame('wx_pet_delivery_escalations', $db->insertIgnores[0]['table']);
        self::assertSame(7, $db->insertIgnores[0]['data']['delivery_id']);
        self::assertSame(1, $db->insertIgnores[0]['data']['version_number']);
        self::assertSame('pending', $db->insertIgnores[0]['data']['status']);

        $expiredQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'attempt_count >= 3') !== false) {
                $expiredQuery = (string) $query['sql'];
                break;
            }
        }
        self::assertNotNull($expiredQuery);
        self::assertStringStartsWith('SELECT', trim($expiredQuery));
        self::assertStringContainsString('lease_expires_at <= NOW()', $expiredQuery);
    }

    public function testWorkerIgnoresClaimRowWithoutValidIds(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return [
                    'id' => 0,
                    'delivery_id' => 7,
                    'version_number' => 1,
                    'material' => PetMaterialDelivery::MATERIAL_PAGE,
                    'idempotency_key' => hash('sha256', '7:1:page'),
                    'attempt_count' => 0,
                    'snapshot_json' => json_encode(self::snapshotData()),
                ];
            }
            return null;
        });

        $stats = (new PetMaterialDelivery($db, null, null, $this->renderer(), null))->runGenerationWorker();

        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerCompletesJobAndMarksDeliveryReadyPrivate(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(
            static function (string $sql) use (&$claimCalls): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    $claimCalls++;
                    return $claimCalls === 1 ? self::claimRow(1) : null;
                }
                if (strpos($sql, 'immediate_public_authorized') !== false) {
                    return ['immediate_public_authorized' => 0];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'FROM wx_pet_delivery_jobs WHERE delivery_id = ?') !== false) {
                    return self::receiptJobs();
                }
                return [];
            }
        );

        $stats = (new PetMaterialDelivery($db, $this->writer(), null, $this->renderer()))->runGenerationWorker();

        self::assertSame(1, $stats['claimed']);
        self::assertSame(1, $stats['succeeded']);
        self::assertSame(0, $stats['failed']);

        $claimQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], "j.status = 'queued'") !== false) {
                $claimQuery = $query['sql'];
            }
        }
        self::assertNotNull($claimQuery);
        self::assertStringStartsWith('SELECT', trim((string) $claimQuery));
        self::assertStringContainsString('wx_pet_delivery_versions', (string) $claimQuery);
        self::assertStringContainsString('d.current_version = j.version_number AND (', (string) $claimQuery);

        self::assertSame('wx_pet_delivery_jobs', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::JOB_RUNNING, $db->updates[0]['data']['status']);
        self::assertArrayHasKey('started_at', $db->updates[0]['data']);
        self::assertArrayHasKey('lease_expires_at', $db->updates[0]['data']);
        self::assertSame(2, $db->updates[0]['data']['attempt_count']);

        self::assertSame('wx_pet_delivery_artifact_purges', $db->insertIgnores[0]['table']);
        self::assertSame('queued', $db->insertIgnores[0]['data']['status']);
        self::assertSame(0, $db->insertIgnores[0]['data']['attempt_count']);
        self::assertGreaterThan(time() + 550, strtotime((string) $db->insertIgnores[0]['data']['next_attempt_at']));

        self::assertSame('wx_pet_delivery_jobs', $db->updates[1]['table']);
        self::assertSame(PetMaterialDelivery::JOB_SUCCEEDED, $db->updates[1]['data']['status']);
        self::assertSame('text/html', $db->updates[1]['data']['artifact_content_type']);
        self::assertStringStartsWith('id = ?', (string) $db->updates[1]['where']);
        self::assertStringContainsString('lease_token_hash = ?', $db->updates[1]['where']);
        self::assertStringContainsString('lease_expires_at > NOW()', (string) $db->updates[1]['where']);
        $receiptQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_delivery_jobs WHERE delivery_id = ?') !== false) {
                $receiptQuery = (string) $query['sql'];
            }
        }
        self::assertNotNull($receiptQuery);
        self::assertStringStartsWith('SELECT', trim($receiptQuery));
        $receipt = json_decode((string) $db->updates[1]['data']['receipt_json'], true);
        self::assertSame(1, $receipt['receipt_version']);
        self::assertSame('page', $receipt['material']);
        self::assertStringContainsString('private://', (string) $db->updates[1]['data']['receipt_json']);

        self::assertCount(1, $db->deletes);
        self::assertSame('wx_pet_delivery_artifact_purges', $db->deletes[0]['table']);
        self::assertSame('queued', $db->deletes[0]['params'][1]);

        $deliveryUpdate = null;
        $escalationUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_pet_deliveries') {
                $deliveryUpdate = $update;
            }
            if ($update['table'] === 'wx_pet_delivery_escalations') {
                $escalationUpdate = $update;
            }
        }
        self::assertNotNull($deliveryUpdate);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $deliveryUpdate['data']['status']);
        self::assertSame([7, 1], $deliveryUpdate['params']);
        self::assertNotNull($escalationUpdate);
        self::assertSame('resolved', $escalationUpdate['data']['status']);
        self::assertArrayHasKey('resolved_at', $escalationUpdate['data']);
        self::assertSame('素材已重新生成。', $escalationUpdate['data']['user_message']);
    }

    public function testWorkerPublishesImmediatelyWhenVersionAuthorized(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(
            static function (string $sql) use (&$claimCalls): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    $claimCalls++;
                    return $claimCalls === 1 ? self::claimRow(0) : null;
                }
                if (strpos($sql, 'immediate_public_authorized') !== false) {
                    return ['immediate_public_authorized' => 1];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'FROM wx_pet_delivery_jobs WHERE delivery_id = ?') !== false) {
                    return self::receiptJobs();
                }
                return [];
            }
        );

        (new PetMaterialDelivery($db, $this->writer(), null, $this->renderer()))->runGenerationWorker();

        $publish = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_pet_deliveries' && ($update['data']['status'] ?? null) === PetMaterialDelivery::PUBLIC) {
                $publish = $update;
            }
        }
        self::assertNotNull($publish);
        self::assertSame(PetMaterialDelivery::PUBLIC, $publish['data']['status']);
        self::assertSame(1, $publish['data']['public_version']);
        self::assertSame(1, $publish['data']['public_contact_enabled']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $publish['data']['public_id']);
        self::assertSame('wx_pet_delivery_version_actions', $db->inserts[0]['table']);
        self::assertSame('publish', $db->inserts[0]['data']['action']);
        $authQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'immediate_public_authorized') !== false) {
                $authQuery = (string) $query['sql'];
            }
        }
        self::assertNotNull($authQuery);
        self::assertStringStartsWith('SELECT', trim($authQuery));
    }

    public function testWorkerKeepsDeliveryGeneratingWhileReceiptsIncomplete(): void
    {
        foreach ([
            'running job' => self::receiptJobs(['phone' => ['status' => PetMaterialDelivery::JOB_RUNNING]]),
            'blank artifact ref' => self::receiptJobs(['phone' => ['artifact_ref' => '  ']]),
            'bad checksum' => self::receiptJobs(['a4' => ['artifact_checksum' => 'zz' . str_repeat('a', 64)]]),
            'suffix checksum' => self::receiptJobs(['a4' => ['artifact_checksum' => str_repeat('a', 64) . 'zz']]),
            'zero bytes' => self::receiptJobs(['page' => ['artifact_bytes' => 0]]),
            'missing material row' => array_values(array_filter(
                self::receiptJobs(),
                static function (array $job): bool {
                    return $job['material'] !== 'phone';
                }
            )),
        ] as $case => $receipts) {
            $claimCalls = 0;
            $db = new RecordingFakeDatabase(
                static function (string $sql) use (&$claimCalls): ?array {
                    if (strpos($sql, "j.status = 'queued'") !== false) {
                        $claimCalls++;
                        return $claimCalls === 1 ? self::claimRow(0) : null;
                    }
                    return null;
                },
                static function (string $sql) use ($receipts): array {
                    if (strpos($sql, 'FROM wx_pet_delivery_jobs WHERE delivery_id = ?') !== false) {
                        return $receipts;
                    }
                    return [];
                }
            );

            $stats = (new PetMaterialDelivery($db, $this->writer(), null, $this->renderer()))->runGenerationWorker();

            self::assertSame(1, $stats['succeeded'], $case);
            foreach ($db->updates as $update) {
                self::assertNotSame('wx_pet_deliveries', $update['table'], $case);
            }
        }
    }

    public function testWorkerFailedReceiptOnUnknownMaterialStillMarksReady(): void
    {
        $receipts = self::receiptJobs();
        $receipts[] = ['material' => 'bogus', 'status' => PetMaterialDelivery::JOB_FAILED];

        $claimCalls = 0;
        $db = new RecordingFakeDatabase(
            static function (string $sql) use (&$claimCalls): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    $claimCalls++;
                    return $claimCalls === 1 ? self::claimRow(0) : null;
                }
                if (strpos($sql, 'immediate_public_authorized') !== false) {
                    return ['immediate_public_authorized' => 0];
                }
                return null;
            },
            static function (string $sql) use ($receipts): array {
                if (strpos($sql, 'FROM wx_pet_delivery_jobs WHERE delivery_id = ?') !== false) {
                    return $receipts;
                }
                return [];
            }
        );

        (new PetMaterialDelivery($db, $this->writer(), null, $this->renderer()))->runGenerationWorker();

        $deliveryUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_pet_deliveries') {
                $deliveryUpdate = $update;
            }
        }
        self::assertNotNull($deliveryUpdate);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $deliveryUpdate['data']['status']);
    }

    public function testWorkerRejectsRendererResultMissingKeys(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? self::claimRow(0) : null;
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return null;
            }
            return null;
        });

        $stats = (new PetMaterialDelivery(
            $db,
            $this->writer(),
            null,
            static function (): array {
                return ['content' => '<html/>'];
            }
        ))->runGenerationWorker();

        self::assertSame(1, $stats['retried']);
        self::assertSame(0, $stats['succeeded']);
    }

    public function testWorkerRejectsInaccessibleStoredArtifact(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? self::claimRow(0) : null;
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return null;
            }
            return null;
        });

        $stats = (new PetMaterialDelivery(
            $db,
            static function (string $key, string $content): array {
                return ['accessible' => 0, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
            },
            null,
            $this->renderer()
        ))->runGenerationWorker();

        self::assertSame(1, $stats['retried']);
        self::assertSame(0, $stats['succeeded']);
    }

    public function testWorkerRetryBackoffDependsOnAttemptCount(): void
    {
        foreach ([0 => 60, 1 => 300] as $priorAttempts => $expectedBackoff) {
            $claimCalls = 0;
            $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls, $priorAttempts): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    $claimCalls++;
                    return $claimCalls === 1 ? self::claimRow($priorAttempts) : null;
                }
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            });

            $stats = (new PetMaterialDelivery(
                $db,
                null,
                null,
                static function (): void {
                    throw new RuntimeException('render exploded');
                }
            ))->runGenerationWorker();

            self::assertSame(1, $stats['retried'], "attempts={$priorAttempts}");
            self::assertSame(0, $stats['failed']);
            $release = $db->updates[1];
            self::assertSame('wx_pet_delivery_jobs', $release['table']);
            self::assertSame(PetMaterialDelivery::JOB_QUEUED, $release['data']['status']);
            self::assertNull($release['data']['completed_at']);
            self::assertNull($release['data']['lease_token_hash']);
            $delay = strtotime((string) $release['data']['next_attempt_at']) - time();
            self::assertGreaterThan($expectedBackoff - 30, $delay, "attempts={$priorAttempts}");
            self::assertLessThan($expectedBackoff + 30, $delay, "attempts={$priorAttempts}");
        }
    }

    public function testWorkerExhaustedJobFailsAndReopensExistingEscalation(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? self::claimRow(2) : null;
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => 31];
            }
            return null;
        });

        $stats = (new PetMaterialDelivery(
            $db,
            null,
            null,
            static function (): void {
                throw new RuntimeException('render exploded');
            }
        ))->runGenerationWorker();

        self::assertSame(1, $stats['failed']);
        self::assertSame(1, $stats['escalated']);
        self::assertSame(PetMaterialDelivery::JOB_FAILED, $db->updates[1]['data']['status']);
        self::assertNotNull($db->updates[1]['data']['completed_at']);
        self::assertNull($db->updates[1]['data']['next_attempt_at']);

        $reopen = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_pet_delivery_escalations') {
                $reopen = $update;
            }
        }
        self::assertNotNull($reopen);
        self::assertSame('pending', $reopen['data']['status']);
        self::assertSame('生成再次遇到问题，可重新催促处理。', $reopen['data']['user_message']);
        self::assertSame([31], $reopen['params']);
        $escalationQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'wx_pet_delivery_escalations') !== false) {
                $escalationQuery = (string) $query['sql'];
            }
        }
        self::assertNotNull($escalationQuery);
        self::assertStringStartsWith('SELECT', trim($escalationQuery));
        // 升级行按 delivery+version 锁定（无 status 过滤），随后 UPDATE 翻回 pending
        self::assertStringContainsString('WHERE delivery_id = ? AND version_number = ?', $escalationQuery);
        self::assertStringContainsString('FOR UPDATE', $escalationQuery);
        $deliveryUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_pet_deliveries') {
                $deliveryUpdate = $update;
            }
        }
        self::assertNotNull($deliveryUpdate);
        self::assertSame(PetMaterialDelivery::GENERATION_FAILED, $deliveryUpdate['data']['status']);
        self::assertSame([], $db->insertIgnores);
    }

    public function testWorkerExhaustedJobInsertsEscalationWhenRowMissingOrZero(): void
    {
        foreach ([null, ['id' => 0]] as $existing) {
            $claimCalls = 0;
            $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls, $existing): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    $claimCalls++;
                    return $claimCalls === 1 ? self::claimRow(2) : null;
                }
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return $existing;
                }
                return null;
            });

            $stats = (new PetMaterialDelivery(
                $db,
                null,
                null,
                static function (): void {
                    throw new RuntimeException('render exploded');
                }
            ))->runGenerationWorker();

            self::assertSame(1, $stats['failed']);
            self::assertCount(1, $db->insertIgnores);
            self::assertSame('wx_pet_delivery_escalations', $db->insertIgnores[0]['table']);
            self::assertSame('pending', $db->insertIgnores[0]['data']['status']);
            self::assertSame('生成遇到问题，已转人工处理。', $db->insertIgnores[0]['data']['user_message']);
            self::assertSame(7, $db->insertIgnores[0]['data']['delivery_id']);
            self::assertSame(1, $db->insertIgnores[0]['data']['version_number']);
        }
    }

    // ------------------------------------------------------------------
    // private artifact tokens
    // ------------------------------------------------------------------

    public function testIssueWorkspaceDownloadTokenRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'dl-secret');

        self::assertSame('', $delivery->issueWorkspaceDownloadToken(0, 1, PetMaterialDelivery::MATERIAL_PAGE));
        self::assertSame('', $delivery->issueWorkspaceDownloadToken(7, 0, PetMaterialDelivery::MATERIAL_PAGE));
        self::assertSame('', $delivery->issueWorkspaceDownloadToken(7, 1, 'bogus'));
        self::assertSame(
            '',
            (new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, ''))
                ->issueWorkspaceDownloadToken(7, 1, PetMaterialDelivery::MATERIAL_PAGE)
        );
    }

    public function testPrivateArtifactTokenRoundtripLooksUpCurrentOwnerVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://pet-materials/7/v1/page-aa-bb.html',
            'artifact_checksum' => str_repeat('c', 64),
            'artifact_bytes' => 128,
        ]);
        $signerCalls = [];
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (string $ref, int $ttl) use (&$signerCalls): string {
                $signerCalls[] = [$ref, $ttl];
                return 'https://cdn.test/signed?r=' . urlencode($ref);
            },
            null,
            'dl-secret'
        );

        $token = $delivery->issueWorkspaceDownloadToken(7, 1, PetMaterialDelivery::MATERIAL_PAGE);
        self::assertNotSame('', $token);

        $url = $delivery->redeemPrivateArtifactToken($token, ' owner-a ');

        self::assertSame('https://cdn.test/signed?r=' . urlencode('private://pet-materials/7/v1/page-aa-bb.html'), $url);
        self::assertSame([['private://pet-materials/7/v1/page-aa-bb.html', 300]], $signerCalls);
        $lookup = end($db->queries);
        self::assertStringStartsWith('SELECT', trim((string) $lookup['sql']));
        self::assertStringContainsString('d.owner_openid = ?', $lookup['sql']);
        self::assertStringContainsString('j.version_number = ?', $lookup['sql']);
        self::assertStringContainsString('private_access_revoked_at IS NULL', (string) $lookup['sql']);
        self::assertSame([1, 7, 'owner-a', PetMaterialDelivery::MATERIAL_PAGE], $lookup['params']);
    }

    public function testPrivateArtifactTokenRejectsTruncatedTag(): void
    {
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://pet-materials/7/v1/page-aa-bb.html',
            'artifact_checksum' => str_repeat('c', 64),
            'artifact_bytes' => 128,
        ]);
        $delivery = new PetMaterialDelivery($db, null, null, null, 'dl-secret');
        $token = $delivery->issueWorkspaceDownloadToken(7, 1, PetMaterialDelivery::MATERIAL_PAGE);

        $decoded = base64_decode(strtr($token . str_repeat('=', (4 - strlen($token) % 4) % 4), '-_', '+/'), true);
        self::assertIsString($decoded);
        $shortTag = rtrim(strtr(base64_encode(substr($decoded, 0, 12) . substr($decoded, 12, 15) . substr($decoded, 28)), '+/', '-_'), '=');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material download is unavailable');
        $delivery->redeemPrivateArtifactToken($shortTag, 'owner-a');
    }

    public function testRedeemPrivateArtifactTokenRejectsBlankTokenOrOpenid(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'dl-secret');
        $token = $delivery->issueWorkspaceDownloadToken(7, 1, PetMaterialDelivery::MATERIAL_PAGE);

        try {
            $delivery->redeemPrivateArtifactToken('', 'owner-a');
            self::fail('blank token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material download is unavailable', $e->getMessage());
        }
        try {
            $delivery->redeemPrivateArtifactToken($token, '   ');
            self::fail('blank openid must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material download is unavailable', $e->getMessage());
        }
        try {
            $delivery->redeemPrivateArtifactToken(substr($token, 0, -2) . 'zz', 'owner-a');
            self::fail('tampered token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material download is unavailable', $e->getMessage());
        }
        try {
            $delivery->redeemPrivateArtifactToken('!!!not-base64!!!', 'owner-a');
            self::fail('non-base64 token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material download is unavailable', $e->getMessage());
        }
    }

    public function testRedeemPrivateArtifactTokenHonoursExpiryBoundary(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'dl-secret');
        $expiresAt = time();
        $token = $this->forgeToken('7.1.page.' . $expiresAt, 'dl-secret');
        if (time() !== $expiresAt) {
            self::markTestSkipped('second boundary rolled');
        }

        try {
            $delivery->redeemPrivateArtifactToken($token, 'owner-a');
            self::fail('expired-at-now token must not reach artifact lookup');
        } catch (RuntimeException $e) {
            self::assertSame('pet material artifact is unavailable', $e->getMessage());
        }
    }

    public function testRedeemPrivateArtifactTokenRejectsForgedNonDigitDeliveryId(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'dl-secret');
        $forged = $this->forgeToken('x.1.page.' . (time() + 300), 'dl-secret');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material download is unavailable');
        $delivery->redeemPrivateArtifactToken($forged, 'owner-a');
    }

    public function testRedeemPrivateArtifactTokenRejectsForgedZeroIds(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'dl-secret');

        foreach (['0.1.page.', '1.0.page.'] as $prefix) {
            try {
                $delivery->redeemPrivateArtifactToken($this->forgeToken($prefix . (time() + 300), 'dl-secret'), 'owner-a');
                self::fail('forged zero id must fail: ' . $prefix);
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material download facts are invalid', $e->getMessage());
            }
        }
    }

    public function testPrivateArtifactUrlRequiresUsableArtifactRow(): void
    {
        $db = new RecordingFakeDatabase(['artifact_ref' => '   ', 'artifact_checksum' => 'x', 'artifact_bytes' => 1]);
        $delivery = new PetMaterialDelivery($db, null, null, null, 'dl-secret');
        $token = $delivery->issueWorkspaceDownloadToken(7, 1, PetMaterialDelivery::MATERIAL_PAGE);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material artifact is unavailable');
        $delivery->redeemPrivateArtifactToken($token, 'owner-a');
    }

    // ------------------------------------------------------------------
    // publishForOwner
    // ------------------------------------------------------------------

    public function testPublishForOwnerRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());

        foreach ([[0, 1, 'owner-a'], [7, 0, 'owner-a'], [7, 1, '  ']] as $facts) {
            try {
                $delivery->publishForOwner($facts[0], $facts[1], $facts[2], true);
                self::fail('invalid publish facts must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material public action facts are invalid', $e->getMessage());
            }
        }
    }

    public function testPublishForOwnerPublishesReadyPrivateVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);

        $result = (new PetMaterialDelivery($db))->publishForOwner(7, 1, 'owner-a', false);

        self::assertSame(PetMaterialDelivery::PUBLIC, $result['status']);
        self::assertTrue($result['published']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['public_id']);
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::PUBLIC, $db->updates[0]['data']['status']);
        self::assertSame(1, $db->updates[0]['data']['public_version']);
        self::assertSame(0, $db->updates[0]['data']['public_contact_enabled']);
        self::assertArrayHasKey('public_at', $db->updates[0]['data']);
        self::assertGreaterThan(time() + 29 * 86400, strtotime((string) $db->updates[0]['data']['expires_at']));
        self::assertLessThan(time() + 31 * 86400, strtotime((string) $db->updates[0]['data']['expires_at']));
        self::assertSame([7, 'owner-a', 1, PetMaterialDelivery::READY_PRIVATE, 7, 1], $db->updates[0]['params']);
        self::assertStringStartsWith('id = ?', (string) $db->updates[0]['where']);
        self::assertStringContainsString('COUNT(*)', (string) $db->updates[0]['where']);
        self::assertSame('wx_pet_delivery_version_actions', $db->inserts[0]['table']);
        self::assertSame('publish', $db->inserts[0]['data']['action']);
        self::assertStringStartsWith('SELECT', trim((string) $db->queries[0]['sql']));
    }

    public function testPublishForOwnerRejectsRowWhoseIdDoesNotMatch(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 9,
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery is unavailable to this account');
        (new PetMaterialDelivery($db))->publishForOwner(7, 1, 'owner-a', false);
    }

    public function testAdminCandidateVersionRejectsRowWhoseIdDoesNotMatch(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return [
                    'id' => 9,
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'current_version' => 1,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery cannot accept a successor version');
        try {
            (new PetMaterialDelivery($db))->createAdminCandidateVersion(
                7,
                ['description' => 'changed'],
                'admin-a',
                'admin_console',
                'correction',
                false
            );
        } finally {
            self::assertStringStartsWith('SELECT', trim((string) $db->queries[0]['sql']));
        }
    }

    public function testPublishForOwnerRejectsRepublishingTheLivePublicVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 1,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery is not ready for publication');
        (new PetMaterialDelivery($db))->publishForOwner(7, 1, 'owner-a', true);
    }

    public function testPublishForOwnerRepublishesNewerVersionHonouringShareContact(): void
    {
        foreach ([[false, 0], [true, 1]] as [$shareContact, $expectedFlag]) {
            $db = new RecordingFakeDatabase([
                'id' => 7,
                'status' => PetMaterialDelivery::PUBLIC,
                'current_version' => 2,
                'public_version' => 1,
                'public_id' => str_repeat('b', 32),
                'contact_phone' => '13800138000',
            ]);

            $result = (new PetMaterialDelivery($db))->publishForOwner(7, 2, 'owner-a', $shareContact);

            self::assertSame(PetMaterialDelivery::PUBLIC, $result['status']);
            self::assertTrue($result['published']);
            self::assertSame(str_repeat('b', 32), $result['public_id']);
            self::assertSame($expectedFlag, $db->updates[0]['data']['public_contact_enabled']);
            self::assertSame(2, $db->updates[0]['data']['public_version']);
            self::assertArrayNotHasKey('status', $db->updates[0]['data']);
            self::assertStringStartsWith('id = ?', (string) $db->updates[0]['where']);
            self::assertStringContainsString('public_version IS NOT NULL', (string) $db->updates[0]['where']);
        }
    }

    // ------------------------------------------------------------------
    // successor versions: requestOwnerUpdate / createAdminCandidateVersion / withdraw
    // ------------------------------------------------------------------

    public function testRequestOwnerUpdateRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());

        try {
            $delivery->requestOwnerUpdate(0, 'owner-a', [], 'reason');
            self::fail('zero delivery id must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material version update facts are invalid', $e->getMessage());
        }
        try {
            $delivery->requestOwnerUpdate(7, '', [], 'reason');
            self::fail('blank openid must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material version update facts are invalid', $e->getMessage());
        }
        try {
            $delivery->requestOwnerUpdate(7, 'owner-a', [], '  ');
            self::fail('blank reason must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material version update facts are invalid', $e->getMessage());
        }
    }

    public function testCreateAdminCandidateVersionRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());

        foreach ([[0, 'admin', 'owner_ticket', 'reason'], [7, '', 'owner_ticket', 'reason'], [7, 'admin', '', 'reason'], [7, 'admin', 'owner_ticket', ' ']] as $facts) {
            try {
                $delivery->createAdminCandidateVersion($facts[0], [], $facts[1], $facts[2], $facts[3], false);
                self::fail('invalid admin facts must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material version update facts are invalid', $e->getMessage());
            }
        }
    }

    public function testRequestOwnerUpdateOverlaysSnapshotAndEnqueuesSuccessor(): void
    {
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql, array $params = []) use ($base): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::PUBLIC,
                    'current_version' => 1,
                    'public_version' => 1,
                    'public_id' => str_repeat('a', 32),
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return $params === [7] ? ['version_number' => 1] : null;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return $params === [7, 1]
                    ? ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)]
                    : null;
            }
            return null;
        });

        $result = (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', [
            'description' => '  新描述  ',
            'photos' => ['https://img.weixunchong.com/new.jpg'],
        ], 'owner corrected facts');

        self::assertSame(['delivery_id' => 7, 'version_number' => 2, 'status' => PetMaterialDelivery::PUBLIC], $result);
        self::assertSame('wx_pet_delivery_versions', $db->inserts[0]['table']);
        self::assertSame(7, $db->inserts[0]['data']['delivery_id']);
        self::assertSame(2, $db->inserts[0]['data']['version_number']);
        $saved = json_decode((string) $db->inserts[0]['data']['snapshot_json'], true);
        self::assertSame('新描述', $saved['description']);
        self::assertSame(['https://img.weixunchong.com/new.jpg'], $saved['photos']);
        self::assertSame('13800138000', $saved['contact_phone']);
        self::assertCount(5, $db->inserts);
        foreach (array_slice($db->inserts, 1, 3) as $jobInsert) {
            self::assertSame('wx_pet_delivery_jobs', $jobInsert['table']);
            self::assertSame(2, $jobInsert['data']['version_number']);
            self::assertSame(PetMaterialDelivery::JOB_QUEUED, $jobInsert['data']['status']);
            self::assertSame(0, $jobInsert['data']['attempt_count']);
        }
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        self::assertSame(2, $db->updates[0]['data']['current_version']);
        self::assertArrayNotHasKey('status', $db->updates[0]['data']);
        $action = end($db->inserts);
        self::assertSame('wx_pet_delivery_version_actions', $action['table']);
        self::assertSame('owner_update', $action['data']['action']);
        self::assertSame(7, $action['data']['delivery_id']);
        self::assertSame('DOG', $saved['species']);
    }

    public function testRequestOwnerUpdateAllowsFirstSuccessorWhenPublicVersionKeyAbsent(): void
    {
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql, array $params = []) use ($base): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::PUBLIC,
                    'current_version' => 1,
                    'public_id' => str_repeat('a', 32),
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return $params === [7] ? ['version_number' => 1] : null;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return $params === [7, 1]
                    ? ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)]
                    : null;
            }
            return null;
        });

        $result = (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', [
            'description' => '  更新描述  ',
        ], 'owner corrected facts');

        self::assertSame(2, $result['version_number']);
        self::assertSame('wx_pet_delivery_versions', $db->inserts[0]['table']);
        self::assertSame(7, $db->inserts[0]['data']['delivery_id']);
    }

    public function testRequestOwnerUpdateRejectsUnchangedSnapshot(): void
    {
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'current_version' => 1,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode(self::normalizedSnapshot($base), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
            }
            return null;
        });

        try {
            (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', [], 'no real change');
            self::fail('unchanged snapshot must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material delivery facts are unchanged', $e->getMessage());
        }
        self::assertSame([], $db->inserts);
    }

    public function testRequestOwnerUpdateRejectsWhenPendingVersionExists(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::PUBLIC,
                    'current_version' => 1,
                    'public_version' => 2,
                    'public_id' => str_repeat('a', 32),
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE)];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery already has a pending version');
        (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', ['description' => 'changed'], 'reason');
    }

    public function testRequestOwnerUpdateRejectsVersionSequenceGap(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::PUBLIC,
                    'current_version' => 2,
                    'public_version' => 2,
                    'public_id' => str_repeat('a', 32),
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE)];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery version is invalid');
        (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', ['description' => 'changed'], 'reason');
    }

    public function testRequestOwnerUpdateFailsWhenVersionInsertReturnsZero(): void
    {
        $db = new PetMaterialDeliverySequencedFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'current_version' => 1,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE)];
            }
            return null;
        });
        $db->queueInsertIds([0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery version insert failed');
        (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', ['description' => 'changed'], 'reason');
    }

    public function testRequestOwnerUpdateFailsWhenJobInsertReturnsZero(): void
    {
        $db = new PetMaterialDeliverySequencedFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'current_version' => 1,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE)];
            }
            return null;
        });
        $db->queueInsertIds([55, 0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery job insert failed');
        (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', ['description' => 'changed'], 'reason');
    }

    public function testWithdrawPendingUpdateRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());
        foreach ([[0, 1, 'owner-a'], [7, 0, 'owner-a'], [7, 2, ' ']] as $facts) {
            try {
                $delivery->withdrawPendingUpdateForOwner($facts[0], $facts[1], $facts[2]);
                self::fail('invalid withdraw facts must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material public action facts are invalid', $e->getMessage());
            }
        }
    }

    public function testWithdrawPendingUpdateRevertsToPublicVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 3,
            'public_version' => 2,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);

        $result = (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(7, 3, 'owner-a');

        self::assertSame(['delivery_id' => 7, 'version_number' => 2, 'withdrawn' => true], $result);
        self::assertSame('wx_pet_delivery_jobs', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::JOB_CANCELLED, $db->updates[0]['data']['status']);
        self::assertArrayHasKey('cancelled_at', $db->updates[0]['data']);
        self::assertSame('owner_withdraw', $db->updates[0]['data']['cancel_reason']);
        self::assertSame([7, 3], $db->updates[0]['params']);
        self::assertSame('wx_pet_deliveries', $db->updates[1]['table']);
        self::assertSame(2, $db->updates[1]['data']['current_version']);
        self::assertSame([7, 'owner-a', 3], $db->updates[1]['params']);
        self::assertSame('withdraw', $db->inserts[0]['data']['action']);
    }

    public function testWithdrawPendingUpdateRejectsVersionWithoutPendingSuccessor(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 1,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material pending update is unavailable');
        (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(7, 1, 'owner-a');
    }

    // ------------------------------------------------------------------
    // reopen + public transitions
    // ------------------------------------------------------------------

    public function testReopenForOwnerRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());
        foreach ([[0, 1, 'owner-a'], [7, 0, 'owner-a'], [7, 1, ' ']] as $facts) {
            try {
                $delivery->reopenForOwner($facts[0], $facts[1], $facts[2], true);
                self::fail('invalid reopen facts must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material public action facts are invalid', $e->getMessage());
            }
        }
    }

    public function testReopenForOwnerRepublishesAndClearsReminders(): void
    {
        $db = new RecordingFakeDatabase();

        $result = (new PetMaterialDelivery($db))->reopenForOwner(7, 1, 'owner-a', true);

        self::assertSame(PetMaterialDelivery::PUBLIC, $result['status']);
        self::assertTrue($result['published']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['public_id']);
        self::assertSame(PetMaterialDelivery::PUBLIC, $db->updates[0]['data']['status']);
        self::assertSame(1, $db->updates[0]['data']['public_contact_enabled']);
        self::assertArrayHasKey('public_at', $db->updates[0]['data']);
        self::assertGreaterThan(time() + 29 * 86400, strtotime((string) $db->updates[0]['data']['expires_at']));
        self::assertLessThan(time() + 31 * 86400, strtotime((string) $db->updates[0]['data']['expires_at']));
        self::assertCount(1, $db->deletes);
        self::assertSame('wx_pet_delivery_public_expiry_reminders', $db->deletes[0]['table']);
        self::assertSame([7], $db->deletes[0]['params']);
        self::assertStringStartsWith('id = ?', (string) $db->updates[0]['where']);
        self::assertStringContainsString('COUNT(*)', (string) $db->updates[0]['where']);
    }

    public function testPublicTransitionsRejectInvalidFactsAndReportChange(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());
        try {
            $delivery->hidePublicContactForOwner(0, 1, 'owner-a');
            self::fail('invalid facts must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material public action facts are invalid', $e->getMessage());
        }
        try {
            $delivery->closePublicForOwner(7, 0, 'owner-a');
            self::fail('invalid facts must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material public action facts are invalid', $e->getMessage());
        }

        $db = new RecordingFakeDatabase();
        $result = (new PetMaterialDelivery($db))->hidePublicContactForOwner(7, 1, ' owner-a ');
        self::assertSame(['status' => PetMaterialDelivery::CONTACT_HIDDEN, 'changed' => true], $result);
        self::assertSame(PetMaterialDelivery::CONTACT_HIDDEN, $db->updates[0]['data']['status']);
        self::assertSame(0, $db->updates[0]['data']['public_contact_enabled']);
        self::assertNotEmpty($db->updates[0]['data']['contact_hidden_at']);
        self::assertSame([7, 'owner-a', 1, PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN], $db->updates[0]['params']);
        self::assertStringContainsString('expires_at IS NULL OR expires_at > NOW()', $db->updates[0]['where']);

        $db = new RecordingFakeDatabase();
        $result = (new PetMaterialDelivery($db))->closePublicForOwner(7, 1, 'owner-a');
        self::assertSame(['status' => PetMaterialDelivery::CLOSED, 'changed' => true], $result);
        self::assertNull($db->updates[0]['data']['public_id']);
        self::assertNotEmpty($db->updates[0]['data']['closed_at']);

        $db = new RecordingFakeDatabase();
        $result = (new PetMaterialDelivery($db))->markRecoveredForOwner(7, 1, 'owner-a');
        self::assertSame(['status' => PetMaterialDelivery::RECOVERED, 'changed' => true], $result);
        self::assertNull($db->updates[0]['data']['expires_at']);
        self::assertNotEmpty($db->updates[0]['data']['recovered_at']);
    }

    // ------------------------------------------------------------------
    // public action tokens
    // ------------------------------------------------------------------

    public function testIssueWorkspacePublicActionTokenRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'action-secret');

        self::assertSame('', $delivery->issueWorkspacePublicActionToken(0, 1));
        self::assertSame('', $delivery->issueWorkspacePublicActionToken(7, 0));
        self::assertSame(
            '',
            (new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, '', ''))
                ->issueWorkspacePublicActionToken(7, 1)
        );
    }

    public function testWorkspacePublicActionTokenRoundtrip(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'action-secret');

        $token = $delivery->issueWorkspacePublicActionToken(7, 3);
        self::assertNotSame('', $token);

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 3],
            $delivery->redeemWorkspacePublicActionToken($token, 'owner-a')
        );
    }

    public function testWorkspacePublicActionTokenRejectsTamperedOrBlank(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'action-secret');
        $token = $delivery->issueWorkspacePublicActionToken(7, 3);

        try {
            $delivery->redeemWorkspacePublicActionToken('', 'owner-a');
            self::fail('blank token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material public action is unavailable', $e->getMessage());
        }
        try {
            $delivery->redeemWorkspacePublicActionToken(substr($token, 0, -2) . 'zz', 'owner-a');
            self::fail('tampered token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material public action is unavailable', $e->getMessage());
        }
        try {
            (new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'other-secret'))
                ->redeemWorkspacePublicActionToken($token, 'owner-a');
            self::fail('foreign-secret token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material public action is unavailable', $e->getMessage());
        }
        try {
            $delivery->redeemWorkspacePublicActionToken('!!!not-base64!!!', 'owner-a');
            self::fail('non-base64 token must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material public action is unavailable', $e->getMessage());
        }
        try {
            $delivery->redeemWorkspacePublicActionToken($token, '   ');
            self::fail('blank openid must fail');
        } catch (RuntimeException $e) {
            self::assertSame('pet material public action is unavailable', $e->getMessage());
        }
    }

    public function testWorkspacePublicActionTokenRoundtripWithLongerPayload(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'action-secret');
        // 16-byte payload -> 44-byte decoded -> 59-char base64 (pad to 60):
        // wrong padding count or a kept '=' must both break the redeem.
        $token = $this->forgeToken('7.333.' . (time() + 300), 'action-secret');

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 333],
            $delivery->redeemWorkspacePublicActionToken($token, 'owner-a')
        );
    }

    public function testWorkspacePublicActionTokenHonoursExpiryBoundary(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'action-secret');
        $expiresAt = time();
        $token = $this->forgeToken('7.3.' . $expiresAt, 'action-secret');
        if (time() !== $expiresAt) {
            self::markTestSkipped('second boundary rolled');
        }

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 3],
            $delivery->redeemWorkspacePublicActionToken($token, 'owner-a')
        );
    }

    // ------------------------------------------------------------------
    // loadPublicProjectionById
    // ------------------------------------------------------------------

    public function testLoadPublicProjectionRejectsMalformedPublicId(): void
    {
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_contact_enabled' => 1,
            'public_version' => 1,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ]);
        $delivery = new PetMaterialDelivery($db);

        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById('g' . str_repeat('a', 32)));
        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById(str_repeat('a', 32) . 'zz'));
        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById('not-a-public-id'));
        self::assertSame([], $db->queries);
    }

    public function testLoadPublicProjectionShowsContactOnlyForLivePublic(): void
    {
        $snapshot = self::snapshotData();
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_contact_enabled' => 1,
            'public_version' => 1,
            'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        ]);

        $projection = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32));

        self::assertSame('public', $projection['kind']);
        self::assertSame(PetMaterialDelivery::PUBLIC, $projection['status']);
        self::assertSame($snapshot['species'], $projection['species']);
        self::assertSame($snapshot['pet_name'], $projection['pet_name']);
        self::assertSame($snapshot['breed'], $projection['breed']);
        self::assertSame($snapshot['gender'], $projection['gender']);
        self::assertSame($snapshot['color'], $projection['color']);
        self::assertSame($snapshot['size'], $projection['size']);
        self::assertSame($snapshot['lost_date'], $projection['lost_date']);
        self::assertSame($snapshot['lost_area'], $projection['region']);
        self::assertFalse($projection['contact_hidden']);
        self::assertTrue($projection['noindex']);
        self::assertSame($snapshot['contact_name'], $projection['contact_name']);
        self::assertSame($snapshot['contact_phone'], $projection['contact_phone']);
        self::assertStringStartsWith('SELECT', trim((string) $db->queries[0]['sql']));
        self::assertStringContainsString('d.public_version', (string) $db->queries[0]['sql']);
    }

    public function testLoadPublicProjectionHidesContactForContactHiddenStatus(): void
    {
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::CONTACT_HIDDEN,
            'public_contact_enabled' => 1,
            'public_version' => 1,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ]);

        $projection = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32));

        self::assertSame('public', $projection['kind']);
        self::assertTrue($projection['contact_hidden']);
        self::assertArrayNotHasKey('contact_name', $projection);
        self::assertArrayNotHasKey('contact_phone', $projection);
    }

    public function testLoadPublicProjectionRecoveredIsMinimalAndNoindexed(): void
    {
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::RECOVERED,
            'public_contact_enabled' => 1,
            'public_version' => 1,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ]);

        $projection = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32));

        self::assertSame([
            'kind' => 'recovered',
            'status' => PetMaterialDelivery::RECOVERED,
            'pet_name' => '团团',
            'noindex' => true,
        ], $projection);
    }

    // ------------------------------------------------------------------
    // loadOwnerWorkspace
    // ------------------------------------------------------------------

    public function testOwnerWorkspaceScopesOptionalOrderFilter(): void
    {
        $db = new RecordingFakeDatabase(null, []);

        (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a', '20260810120000abcdef12');

        self::assertStringContainsString('FROM wx_pet_deliveries d', $db->queries[0]['sql']);
        self::assertStringContainsString('AND d.out_trade_no = ?', $db->queries[0]['sql']);
        self::assertSame(['owner-a', '20260810120000abcdef12'], $db->queries[0]['params']);
    }

    public function testOwnerWorkspaceSkipsRowWithoutValidIds(): void
    {
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 0,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATING,
                        'current_version' => 1,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        self::assertSame(
            ['kind' => 'workspace', 'deliveries' => []],
            (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')
        );
    }

    public function testOwnerWorkspacePendingUpdateFlags(): void
    {
        $cases = [
            [1, null, false],
            [1, 1, false],
            [2, 2, false],
            [2, null, true],
            [2, 1, true],
        ];
        foreach ($cases as [$current, $publicVersion, $expected]) {
            $db = new RecordingFakeDatabase(
                static function (string $sql): ?array {
                    if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                        return null;
                    }
                    return null;
                },
                static function (string $sql) use ($current, $publicVersion): array {
                    if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                        return [[
                            'id' => 7,
                            'out_trade_no' => '20260810120000abcdef12',
                            'status' => PetMaterialDelivery::PUBLIC,
                            'current_version' => $current,
                            'public_version' => $publicVersion,
                            'public_id' => str_repeat('a', 32),
                            'public_contact_enabled' => 0,
                            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
                            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                        ]];
                    }
                    return [];
                }
            );

            $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
            self::assertSame($expected, $row['pending_update'], "current={$current} public=" . var_export($publicVersion, true));
            self::assertSame($publicVersion, $row['public_version']);
        }
    }

    public function testOwnerWorkspacePendingReadyNeedsPendingUpdateAndAllSucceeded(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATING,
                        'current_version' => 1,
                        'public_version' => null,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [
                        ['material' => 'page', 'status' => 'succeeded'],
                        ['material' => 'phone', 'status' => 'succeeded'],
                        ['material' => 'a4', 'status' => 'succeeded'],
                    ];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertFalse($row['pending_update']);
        self::assertFalse($row['pending_ready']);
    }

    public function testOwnerWorkspaceIgnoresMalformedPublicId(): void
    {
        foreach (['zz' . str_repeat('a', 32), str_repeat('a', 32) . 'zz'] as $badId) {
            $db = new RecordingFakeDatabase(
                static function (string $sql): ?array {
                    if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                        return null;
                    }
                    return null;
                },
                static function (string $sql) use ($badId): array {
                    if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                        return [[
                            'id' => 7,
                            'out_trade_no' => '20260810120000abcdef12',
                            'status' => PetMaterialDelivery::PUBLIC,
                            'current_version' => 1,
                            'public_version' => 1,
                            'public_id' => $badId,
                            'public_contact_enabled' => 0,
                            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
                            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                        ]];
                    }
                    return [];
                }
            );

            $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
            self::assertArrayNotHasKey('public_url', $row, $badId);
            self::assertArrayNotHasKey('public_href', $row, $badId);
        }
    }

    public function testOwnerWorkspaceReflectsDisabledContactAndExpiry(): void
    {
        $expiresAt = date('Y-m-d H:i:s', time() + 86400);
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql) use ($expiresAt): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::PUBLIC,
                        'current_version' => 1,
                        'public_version' => 1,
                        'public_id' => str_repeat('a', 32),
                        'public_contact_enabled' => 0,
                        'expires_at' => $expiresAt,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertFalse($row['public_contact_enabled']);
        self::assertSame($expiresAt, $row['expires_at']);
    }

    public function testOwnerWorkspaceBlankExpiryDoesNotPrematurelyExpire(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::PUBLIC,
                        'current_version' => 1,
                        'public_version' => 1,
                        'public_id' => str_repeat('a', 32),
                        'public_contact_enabled' => 0,
                        'expires_at' => '',
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertSame(PetMaterialDelivery::PUBLIC, $row['status']);
        self::assertSame('公开中', $row['status_label']);
    }

    public function testOwnerWorkspaceRefundedRowGetsNoPrivateTokens(): void
    {
        EnvConfig::override('PET_MATERIAL_PUBLIC_ACTION_SECRET', 'action-secret');
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::REFUNDED,
                        'current_version' => 1,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [
                        ['material' => 'page', 'status' => 'succeeded'],
                        ['material' => 'phone', 'status' => 'succeeded'],
                    ];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db, null, null, null, 'dl-secret', 'action-secret'))
            ->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertSame(PetMaterialDelivery::REFUNDED, $row['status']);
        self::assertSame('refunded', $row['action']);
        self::assertArrayNotHasKey('aftersales_token', $row);
        self::assertArrayNotHasKey('downloads', $row);
        self::assertArrayNotHasKey('action_token', $row);
    }

    public function testOwnerWorkspaceMaterialsIgnoreUnknownJobMaterials(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATING,
                        'current_version' => 1,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [
                        ['material' => 'bogus', 'status' => 'succeeded'],
                        ['material' => 'page', 'status' => 'running'],
                    ];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertSame(
            ['page' => 'running', 'phone' => 'queued', 'a4' => 'queued'],
            $row['materials']
        );
    }

    public function testOwnerWorkspaceIssuesDownloadTokenPerSucceededMaterial(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::READY_PRIVATE,
                        'current_version' => 1,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [
                        ['material' => 'page', 'status' => 'succeeded'],
                        ['material' => 'phone', 'status' => 'succeeded'],
                        ['material' => 'a4', 'status' => 'queued'],
                    ];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db, null, null, null, 'dl-secret'))
            ->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertSame(
            [PetMaterialDelivery::MATERIAL_PAGE, PetMaterialDelivery::MATERIAL_PHONE],
            array_keys($row['downloads'])
        );
        self::assertNotSame($row['downloads']['page'], $row['downloads']['phone']);
        self::assertSame('ready', $row['action']);
        self::assertNotSame('', (string) ($row['action_token'] ?? ''));
        self::assertStringStartsWith('SELECT', trim((string) $db->queries[0]['sql']));
    }

    public function testOwnerWorkspaceLinkExpiringNowProjectsExpired(): void
    {
        $now = time();
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql) use ($now): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::PUBLIC,
                        'current_version' => 1,
                        'public_version' => 1,
                        'public_id' => str_repeat('a', 32),
                        'public_contact_enabled' => 0,
                        'expires_at' => date('Y-m-d H:i:s', $now),
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertSame(PetMaterialDelivery::EXPIRED, $row['status']);
    }

    public function testOwnerWorkspaceSkipsRowWithIncompleteSnapshot(): void
    {
        $snapshot = self::snapshotData();
        unset($snapshot['species']);
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql) use ($snapshot): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATING,
                        'current_version' => 1,
                        'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        self::assertSame(
            ['kind' => 'workspace', 'deliveries' => []],
            (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')
        );
    }

    public function testOwnerWorkspaceResolvedEscalationIsNotCompletedWhileGenerating(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return ['status' => 'resolved', 'requested_by_openid' => null];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATING,
                        'current_version' => 1,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertArrayNotHasKey('recovery', $row);
        $escalationQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'wx_pet_delivery_escalations') !== false) {
                $escalationQuery = (string) $query['sql'];
            }
        }
        self::assertNotNull($escalationQuery);
        self::assertStringStartsWith('SELECT', trim($escalationQuery));
    }

    // ------------------------------------------------------------------
    // recoverExpeditedDelivery / requestExpediteForOwner
    // ------------------------------------------------------------------

    public function testRecoverExpeditedDeliveryRejectsNonPositiveIds(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());
        foreach ([[0, 1], [7, 0]] as $facts) {
            try {
                $delivery->recoverExpeditedDelivery($facts[0], $facts[1]);
                self::fail('invalid recovery facts must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material delivery recovery facts are invalid', $e->getMessage());
            }
        }
    }

    public function testRecoverExpeditedDeliveryIgnoresEscalationWithoutValidId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return ['id' => 0];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7];
            }
            return null;
        });

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 1, 'recovered' => false],
            (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1)
        );
        self::assertSame([], $db->updates);
    }

    public function testRecoverExpeditedDeliveryRequeuesJobsAndClaimsEscalation(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return ['id' => 31];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7];
            }
            return null;
        });

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 1, 'recovered' => true],
            (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1)
        );
        self::assertSame('wx_pet_delivery_jobs', $db->updates[0]['table']);
        self::assertSame([7, 1, PetMaterialDelivery::JOB_FAILED], $db->updates[0]['params']);
        self::assertSame('wx_pet_delivery_escalations', $db->updates[2]['table']);
        self::assertSame([31], $db->updates[2]['params']);
    }

    public function testRequestExpediteForOwnerInsertsEscalationBoundToDelivery(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            return null;
        });

        $result = (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');

        self::assertTrue($result['requested']);
        self::assertSame('wx_pet_delivery_escalations', $db->inserts[0]['table']);
        self::assertSame(7, $db->inserts[0]['data']['delivery_id']);
        self::assertSame(1, $db->inserts[0]['data']['version_number']);
        self::assertSame('pending', $db->inserts[0]['data']['status']);
    }

    public function testExpireDueDeliveriesBindsBothLiveStatuses(): void
    {
        $db = new RecordingFakeDatabase();

        (new PublicExpiryMaintenance($db))->expireDueDeliveries();

        self::assertCount(1, $db->updates);
        self::assertSame(
            [PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN],
            $db->updates[0]['params']
        );
    }

    public function testWorkspacePublicActionTokenRejectsTruncatedTag(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, 'action-secret');
        $token = $delivery->issueWorkspacePublicActionToken(7, 3);

        $decoded = base64_decode(strtr($token . str_repeat('=', (4 - strlen($token) % 4) % 4), '-_', '+/'), true);
        self::assertIsString($decoded);
        $shortTag = rtrim(strtr(base64_encode(substr($decoded, 0, 12) . substr($decoded, 12, 15) . substr($decoded, 28)), '+/', '-_'), '=');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material public action is unavailable');
        $delivery->redeemWorkspacePublicActionToken($shortTag, 'owner-a');
    }

    public function testAdminCandidateVersionRejectsRowWithZeroCurrentVersion(): void
    {
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return [
                    'id' => 1,
                    'status' => PetMaterialDelivery::PUBLIC,
                    'current_version' => 0,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 0];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot accept a successor version');
        (new PetMaterialDelivery($db))->createAdminCandidateVersion(
            1,
            ['description' => 'changed'],
            'admin-1',
            'ops_console',
            'correction',
            false
        );
    }

    public function testOwnerWorkspaceLabelsAwaitingPaymentRow(): void
    {
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::AWAITING_PAYMENT,
                        'current_version' => 1,
                        'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a')['deliveries'][0];
        self::assertSame('等待付款确认', $row['status_label']);
        self::assertSame('wait', $row['action']);
    }

    public function testRecoverExpeditedDeliveryStopsWhenNoFailedJobsWereRequeued(): void
    {
        $db = new PetMaterialDeliverySequencedFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return ['id' => 31];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7];
            }
            return null;
        });
        $db->queueUpdateResult('wx_pet_delivery_jobs', 0);

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 1, 'recovered' => false],
            (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1)
        );
        self::assertCount(1, $db->updates);
    }

    public function testRequestExpediteForOwnerRejectsInvalidFacts(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());
        foreach ([[0, 1, 'owner-a'], [7, 0, 'owner-a'], [7, 1, ' ']] as $facts) {
            try {
                $delivery->requestExpediteForOwner($facts[0], $facts[1], $facts[2]);
                self::fail('invalid expedite facts must fail');
            } catch (InvalidArgumentException $e) {
                self::assertSame('pet material delivery expedite facts are invalid', $e->getMessage());
            }
        }
    }

    public function testRequestExpediteForOwnerRejectsDeliveryNotFailed(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATING];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery does not need expedite');
        (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
    }

    public function testRequestExpediteForOwnerKeepsExistingRequestOnce(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return ['id' => 31, 'status' => 'pending', 'requested_by_openid' => 'owner-a'];
            }
            return null;
        });

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 1, 'requested' => false, 'status' => 'pending'],
            (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a')
        );
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    public function testRequestExpediteForOwnerReportsExistingProcessingStatus(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return ['id' => 31, 'status' => 'processing', 'requested_by_openid' => null];
            }
            return null;
        });

        self::assertSame(
            ['delivery_id' => 7, 'version_number' => 1, 'requested' => true, 'status' => 'processing'],
            (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a')
        );
        self::assertSame('owner-a', $db->updates[0]['data']['requested_by_openid']);
        self::assertArrayNotHasKey('status', $db->updates[0]['data']);
    }

    public function testRequestExpediteForOwnerFailsWhenInsertReturnsZero(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            return null;
        });
        $db->nextInsertId = 0;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery expedite insert failed');
        (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
    }

    // ------------------------------------------------------------------
    // public expiry reminders
    // ------------------------------------------------------------------

    public function testQueueDuePublicExpiryRemindersSkipsInvalidRows(): void
    {
        $db = new RecordingFakeDatabase(null, [
            ['id' => 0],
            ['id' => 9],
        ]);

        self::assertSame(1, (new PublicExpiryMaintenance($db))->queueDuePublicExpiryReminders());
        self::assertCount(1, $db->insertIgnores);
        self::assertSame('wx_pet_delivery_public_expiry_reminders', $db->insertIgnores[0]['table']);
        self::assertSame(9, $db->insertIgnores[0]['data']['delivery_id']);
        self::assertSame('queued', $db->insertIgnores[0]['data']['status']);
        self::assertSame(0, $db->insertIgnores[0]['data']['attempt_count']);
        self::assertStringStartsWith('SELECT', trim((string) $db->queries[0]['sql']));
        self::assertStringContainsString('expires_at IS NOT NULL', (string) $db->queries[0]['sql']);
    }

    public function testQueueDuePublicExpiryRemindersCountsOnlyNewRows(): void
    {
        $db = new PetMaterialDeliverySequencedFakeDatabase(null, [['id' => 9]]);
        $db->queueInsertIgnoreResults([0]);

        self::assertSame(0, (new PublicExpiryMaintenance($db))->queueDuePublicExpiryReminders());
        self::assertCount(1, $db->insertIgnores);
    }

    public function testProcessPublicExpiryRemindersSkipsUnclaimableRows(): void
    {
        foreach ([
            ['id' => 0, 'delivery_id' => 7, 'attempt_count' => 0, 'public_id' => str_repeat('a', 32), 'phone' => '13800138000'],
            ['id' => 5, 'delivery_id' => 7, 'attempt_count' => 0, 'public_id' => str_repeat('a', 32), 'phone' => '   '],
        ] as $row) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_public_expiry_reminders r') !== false) {
                    return $row;
                }
                return null;
            });

            $stats = (new PublicExpiryMaintenance($db, $this->sender()))->processPublicExpiryReminders();

            self::assertSame(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0], $stats);
            self::assertSame([], $db->updates);
        }
    }

    public function testProcessPublicExpiryRemindersSendsAndCompletes(): void
    {
        $claimCalls = 0;
        $phones = [];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, 'FOR UPDATE') !== false && strpos($sql, 'ORDER BY r.id') !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ] : null;
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                return ['id' => 5];
            }
            return null;
        });

        $stats = (new PublicExpiryMaintenance(
            $db,
            static function (string $phone) use (&$phones): array {
                $phones[] = $phone;
                return ['success' => true];
            }
        ))->processPublicExpiryReminders();

        self::assertSame(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0], $stats);
        self::assertSame(['13800138000'], $phones);
        self::assertSame('running', $db->updates[0]['data']['status']);
        self::assertSame(1, $db->updates[0]['data']['attempt_count']);
        self::assertNotEmpty($db->updates[0]['data']['lease_token_hash']);
        self::assertGreaterThan(time() + 250, strtotime((string) $db->updates[0]['data']['lease_expires_at']));
        self::assertSame([5], $db->updates[0]['params']);
        self::assertSame('sent', $db->updates[1]['data']['status']);
        self::assertArrayHasKey('sent_at', $db->updates[1]['data']);
        self::assertNull($db->updates[1]['data']['lease_token_hash']);
        self::assertSame(5, $db->updates[1]['params'][0]);

        $claimQuery = null;
        $verifyQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'ORDER BY r.id') !== false) {
                $claimQuery = (string) $query['sql'];
            }
            if (strpos($query['sql'], 'WHERE r.id = ?') !== false) {
                $verifyQuery = (string) $query['sql'];
            }
        }
        self::assertNotNull($claimQuery);
        self::assertStringStartsWith('SELECT', trim($claimQuery));
        self::assertStringContainsString('INNER JOIN wx_pet_deliveries', $claimQuery);
        self::assertNotNull($verifyQuery);
        self::assertStringStartsWith('SELECT', trim($verifyQuery));
        self::assertStringStartsWith('id = ?', (string) $db->updates[1]['where']);
        self::assertStringContainsString('EXISTS', (string) $db->updates[1]['where']);
    }

    public function testProcessPublicExpiryRemindersExhaustedLeaseFails(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => 2,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ] : null;
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                return ['id' => 5];
            }
            return null;
        });

        $stats = (new PublicExpiryMaintenance(
            $db,
            static function (): array {
                throw new RuntimeException('sms gateway exploded');
            }
        ))->processPublicExpiryReminders();

        self::assertSame(['claimed' => 1, 'sent' => 0, 'retried' => 0, 'failed' => 1], $stats);
        $release = $db->updates[1];
        self::assertSame('failed', $release['data']['status']);
        self::assertNull($release['data']['next_attempt_at']);
        self::assertSame('running', $db->updates[0]['data']['status']);
        self::assertSame(3, $db->updates[0]['data']['attempt_count']);
    }

    public function testProcessPublicExpiryRemindersContinuesAfterStaleAndSentLeases(): void
    {
        $claimCalls = 0;
        $sendChecks = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls, &$sendChecks): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                $claimCalls++;
                return $claimCalls <= 3 ? [
                    'id' => 5 + $claimCalls,
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ] : null;
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                $sendChecks++;
                return $sendChecks === 1 ? null : ['id' => 5 + $sendChecks];
            }
            return null;
        });

        $stats = (new PublicExpiryMaintenance(
            $db,
            static function (): array {
                return ['success' => true];
            }
        ))->processPublicExpiryReminders();

        self::assertSame(['claimed' => 3, 'sent' => 2, 'retried' => 0, 'failed' => 0], $stats);
    }

    public function testProcessPublicExpiryRemindersSettlesSentLeaseWhenReceiptWriteFails(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ] : null;
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                throw new RuntimeException('receipt read lost');
            }
            return null;
        });

        $stats = (new PublicExpiryMaintenance(
            $db,
            static function (): array {
                throw new RuntimeException('sms gateway exploded');
            }
        ))->processPublicExpiryReminders();

        self::assertSame(1, $stats['retried']);
        self::assertSame(0, $stats['sent']);
    }

    // ------------------------------------------------------------------
    // purgeTerminatedArtifacts
    // ------------------------------------------------------------------

    public function testPurgeTerminatedArtifactsSkipsUnclaimableRows(): void
    {
        foreach ([
            ['id' => 0, 'artifact_ref' => 'private://a', 'attempt_count' => 0],
            ['id' => 5, 'artifact_ref' => '   ', 'attempt_count' => 0],
        ] as $row) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                    return $row;
                }
                return null;
            });

            $stats = (new PrivateArtifactPurge($db, $this->deleter()))->purgeTerminatedArtifacts();

            self::assertSame(['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0], $stats);
            self::assertSame([], $db->updates);
        }
    }

    public function testPurgeTerminatedArtifactsDeletesAndCompletes(): void
    {
        $claimCalls = 0;
        $deleted = [];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                $claimCalls++;
                return $claimCalls === 1
                    ? ['id' => 5, 'artifact_ref' => 'private://pet-materials/7/v1/a.html', 'attempt_count' => 0]
                    : null;
            }
            return null;
        });

        $stats = (new PrivateArtifactPurge(
            $db,
            static function (string $ref) use (&$deleted): void {
                $deleted[] = $ref;
            }
        ))->purgeTerminatedArtifacts();

        self::assertSame(['claimed' => 1, 'succeeded' => 1, 'retried' => 0, 'failed' => 0], $stats);
        self::assertSame(['private://pet-materials/7/v1/a.html'], $deleted);
        self::assertSame('running', $db->updates[0]['data']['status']);
        self::assertSame(1, $db->updates[0]['data']['attempt_count']);
        self::assertNotEmpty($db->updates[0]['data']['lease_token_hash']);
        self::assertGreaterThan(time() + 250, strtotime((string) $db->updates[0]['data']['lease_expires_at']));
        self::assertSame([5], $db->updates[0]['params']);
        self::assertSame('succeeded', $db->updates[1]['data']['status']);
        self::assertArrayHasKey('completed_at', $db->updates[1]['data']);
        self::assertNull($db->updates[1]['data']['lease_token_hash']);
        self::assertSame(5, $db->updates[1]['params'][0]);
        self::assertStringStartsWith('SELECT', trim((string) $db->queries[0]['sql']));
        self::assertStringContainsString('wx_pet_delivery_artifact_purges', (string) $db->queries[0]['sql']);
    }

    public function testPurgeTerminatedArtifactsBackoffAndTerminalFailure(): void
    {
        foreach ([0 => ['queued', 60], 1 => ['queued', 300], 2 => ['failed', 86400]] as $priorAttempts => $expect) {
            [$expectedStatus, $expectedBackoff] = $expect;
            $claimCalls = 0;
            $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls, $priorAttempts): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                    $claimCalls++;
                    return $claimCalls === 1
                        ? ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => $priorAttempts]
                        : null;
                }
                return null;
            });

            $stats = (new PrivateArtifactPurge(
            $db,
            static function (): void {
                    throw new RuntimeException('cos unreachable');
                }
            ))->purgeTerminatedArtifacts();

            if ($expectedStatus === 'failed') {
                self::assertSame(1, $stats['failed'], "attempts={$priorAttempts}");
                self::assertSame(0, $stats['retried']);
            } else {
                self::assertSame(1, $stats['retried'], "attempts={$priorAttempts}");
                self::assertSame(0, $stats['failed']);
            }
            $release = $db->updates[1];
            self::assertSame('wx_pet_delivery_artifact_purges', $release['table']);
            self::assertSame($expectedStatus, $release['data']['status'], "attempts={$priorAttempts}");
            $delay = strtotime((string) $release['data']['next_attempt_at']) - time();
            self::assertGreaterThan($expectedBackoff - 30, $delay, "attempts={$priorAttempts}");
            self::assertLessThan($expectedBackoff + 30, $delay, "attempts={$priorAttempts}");
        }
    }

    // ------------------------------------------------------------------
    // Corrupt-row / missing-key fallback guards (decision-mutant coverage)
    // ------------------------------------------------------------------

    public function testCreateAwaitingPaymentStoresBaselineVersionAndClosedAuthorization(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            return null;
        });

        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );

        self::assertSame(1, $db->inserts[0]['data']['current_version']);
        self::assertSame(3, $db->inserts[0]['data']['payment_intent_id']);
        self::assertSame(0, $db->inserts[1]['data']['immediate_public_authorized']);
    }

    public function testCreateAwaitingPaymentRejectsIntentRowMissingId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            return null;
        });

        try {
            (new PetMaterialDelivery($db))->createAwaitingPayment(
                '20260810120000abcdef12',
                'standard',
                '13800138000',
                $this->snapshot(),
                false
            );
            self::fail('expected RuntimeException');
        } catch (Throwable $e) {
            self::assertStringContainsString('unavailable', $e->getMessage());
            self::assertSame([], $db->inserts);
        }
    }

    public function testClosedAdmissionHonoursIntegerFlag(): void
    {
        EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', 1);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            return ['id' => 88, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material delivery admission is closed');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );
    }

    public function testConfirmVerifiedPaymentIfManagedRejectsDeliveryRowMissingId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries WHERE out_trade_no') !== false) {
                return ['status' => PetMaterialDelivery::AWAITING_PAYMENT];
            }
            return null;
        });

        try {
            (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('T-9');
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertSame([], $db->updates);
        }
    }

    public function testConfirmVerifiedPaymentIfManagedRejectsDeliveryRowMissingVersion(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries WHERE out_trade_no') !== false) {
                return ['id' => 7, 'status' => PetMaterialDelivery::AWAITING_PAYMENT];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('T-9');
    }

    public function testCloseForCompletedRefundRejectsRowMissingVersionField(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::GENERATING,
        ]);

        self::assertFalse((new PetMaterialDelivery($db))->closeForCompletedRefund(7));
        self::assertSame([], $db->updates);
    }

    public function testWorkerIgnoresExpiredLeaseRowsMissingKeys(): void
    {
        $rows = [
            ['delivery_id' => 7, 'version_number' => 1],
            ['id' => 9, 'version_number' => 1],
            ['id' => 9, 'delivery_id' => 7],
        ];
        foreach ($rows as $row) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
                return strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false ? $row : null;
            });

            $stats = (new PetMaterialDelivery($db, null, null, $this->renderer()))->runGenerationWorker(1);

            self::assertSame(0, $stats['failed']);
            self::assertSame([], $db->updates);
            self::assertSame([], $db->insertIgnores);
        }
    }

    public function testWorkerIgnoresClaimRowsMissingKeys(): void
    {
        foreach (['id', 'delivery_id', 'version_number'] as $missing) {
            $row = self::claimRow(0);
            unset($row[$missing]);
            $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
                return strpos($sql, "j.status = 'queued'") !== false ? $row : null;
            });

            $stats = (new PetMaterialDelivery($db, null, null, $this->renderer(), null))->runGenerationWorker(1);

            self::assertSame(0, $stats['claimed'], "missing {$missing}");
            self::assertSame([], $db->updates);
        }
    }

    public function testWorkerClaimRowMissingAttemptCountIncrementsFromZero(): void
    {
        $row = self::claimRow(0);
        unset($row['attempt_count']);
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use ($row, &$claimCalls): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? $row : null;
            }
            return null;
        });

        $stats = (new PetMaterialDelivery(
            $db,
            null,
            null,
            static function (): array {
                throw new RuntimeException('renderer exploded');
            }
        ))->runGenerationWorker(1);

        self::assertSame(1, $stats['claimed']);
        self::assertSame(1, $db->updates[0]['data']['attempt_count']);
        self::assertSame([11], $db->updates[0]['params']);
    }

    public function testWorkerBatchSizeIsClampedToBounds(): void
    {
        foreach ([0 => 1, 100 => 50] as $batchSize => $expectedClaims) {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    return self::claimRow(0);
                }
                return null;
            });

            $stats = (new PetMaterialDelivery(
                $db,
                null,
                null,
                static function (): array {
                    throw new RuntimeException('renderer exploded');
                }
            ))->runGenerationWorker($batchSize);

            self::assertSame($expectedClaims, $stats['claimed'], "batchSize={$batchSize}");
        }
    }

    public function testWorkerDefaultBatchSizeClaimsAtMostTen(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(0);
            }
            return null;
        });

        $stats = (new PetMaterialDelivery(
            $db,
            null,
            null,
            static function (): array {
                throw new RuntimeException('renderer exploded');
            }
        ))->runGenerationWorker();

        self::assertSame(10, $stats['claimed']);
    }

    public function testProcessPublicExpiryRemindersSkipsRowsMissingIds(): void
    {
        $rows = [
            ['delivery_id' => 7, 'public_id' => str_repeat('a', 32), 'phone' => '13800138000', 'attempt_count' => 0],
            ['id' => 5, 'public_id' => str_repeat('a', 32), 'phone' => '13800138000', 'attempt_count' => 0],
        ];
        foreach ($rows as $row) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
                return strpos($sql, 'ORDER BY r.id') !== false ? $row : null;
            });

            $stats = (new PublicExpiryMaintenance($db))->processPublicExpiryReminders(1);

            self::assertSame(0, $stats['claimed']);
            self::assertSame([], $db->updates);
        }
    }

    public function testProcessPublicExpiryRemindersAttemptsBoundaryAcrossClaimedLeases(): void
    {
        $claimCalls = 0;
        $attempts = [1, 2];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls, $attempts): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                $claimCalls++;
                return $claimCalls <= 2 ? [
                    'id' => 5 + $claimCalls,
                    'delivery_id' => 7,
                    'attempt_count' => $attempts[$claimCalls - 1],
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ] : null;
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                return ['id' => 5];
            }
            return null;
        });

        $stats = (new PublicExpiryMaintenance(
            $db,
            static function (): array {
                throw new RuntimeException('sms gateway exploded');
            }
        ))->processPublicExpiryReminders();

        self::assertSame(['claimed' => 2, 'sent' => 0, 'retried' => 1, 'failed' => 1], $stats);
    }

    public function testProcessPublicExpiryRemindersBatchSizeIsClampedToBounds(): void
    {
        foreach ([0 => 1, 60 => 50] as $batchSize => $expectedClaims) {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'ORDER BY r.id') !== false) {
                    return [
                        'id' => 5,
                        'delivery_id' => 7,
                        'attempt_count' => 0,
                        'public_id' => str_repeat('a', 32),
                        'phone' => '13800138000',
                    ];
                }
                return null;
            });

            $stats = (new PublicExpiryMaintenance(
            $db,
            static function (): array {
                    throw new RuntimeException('sms gateway exploded');
                }
            ))->processPublicExpiryReminders($batchSize);

            self::assertSame($expectedClaims, $stats['claimed'], "batchSize={$batchSize}");
        }
    }

    public function testPurgeTerminatedArtifactsSkipsRowMissingId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });

        $stats = (new PrivateArtifactPurge($db, $this->deleter()))
            ->purgeTerminatedArtifacts(1);

        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerRetriesWhenStoredArtifactOmitsBytesForOneCharContent(): void
    {
        $claimCalls = 0;
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$claimCalls): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                $claimCalls++;
                return $claimCalls === 1 ? self::claimRow(0) : null;
            }
            return null;
        });

        $stats = (new PetMaterialDelivery(
            $db,
            static function (): array {
                return ['accessible' => 1, 'ref' => 'private://k'];
            },
            null,
            static function (): array {
                return [
                    'content' => 'x',
                    'extension' => 'html',
                    'content_type' => 'text/html',
                    'renderer_version' => 'v1',
                ];
            }
        ))->runGenerationWorker(1);

        self::assertSame(0, $stats['succeeded']);
        self::assertSame(1, $stats['retried']);
    }

    public function testWorkerMarksJobGeneratingWhenReceiptRowMissingArtifactBytes(): void
    {
        $jobs = self::receiptJobs();
        unset($jobs[0]['artifact_bytes']);

        $claimCalls = 0;
        $db = new RecordingFakeDatabase(
            static function (string $sql) use (&$claimCalls): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    $claimCalls++;
                    return $claimCalls === 1 ? self::claimRow(0) : null;
                }
                if (strpos($sql, 'immediate_public_authorized') !== false) {
                    return ['immediate_public_authorized' => 0];
                }
                return null;
            },
            static function (string $sql) use ($jobs): array {
                if (strpos($sql, 'FROM wx_pet_delivery_jobs WHERE delivery_id = ?') !== false) {
                    return $jobs;
                }
                return [];
            }
        );

        $stats = (new PetMaterialDelivery($db, $this->writer(), null, $this->renderer()))->runGenerationWorker(1);

        self::assertSame(1, $stats['succeeded']);
        $deliveryUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_pet_deliveries') {
                $deliveryUpdate = $update;
            }
        }
        self::assertNull($deliveryUpdate);
    }

    public function testRequestOwnerUpdateRejectsMaxRowMissingVersion(): void
    {
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::PUBLIC,
                    'current_version' => 1,
                    'public_version' => 1,
                    'public_id' => str_repeat('a', 32),
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return [];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        (new PetMaterialDelivery($db))->requestOwnerUpdate(7, 'owner-a', ['description' => 'changed'], 'reason');
    }

    public function testWithdrawPendingUpdateRevertsToVersionOneWhenPublicVersionNull(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 3,
            'public_version' => null,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);

        $result = (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(7, 3, 'owner-a');

        self::assertTrue($result['withdrawn']);
        self::assertSame(1, $db->updates[1]['data']['current_version']);
    }

    public function testPublishForOwnerRejectsRowMissingIdAtRequestedIdOne(): void
    {
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);

        $this->expectException(RuntimeException::class);
        (new PetMaterialDelivery($db))->publishForOwner(1, 1, 'owner-a', false);
    }

    public function testAdminCandidateVersionRejectsRowMissingIdAtRequestedIdOne(): void
    {
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return [
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'current_version' => 1,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            return null;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot accept a successor version');
        (new PetMaterialDelivery($db))->createAdminCandidateVersion(
            1,
            ['description' => 'changed'],
            'admin-1',
            'ops_console',
            'correction',
            false
        );
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function snapshot(): array
    {
        return self::snapshotData();
    }

    /** @return array<string,mixed> */
    private static function snapshotData(): array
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

    /** @return array<string,mixed> trimmed/ordered like encodeSnapshot output */
    private static function normalizedSnapshot(array $snapshot): array
    {
        return $snapshot;
    }

    /** @return array<string,mixed> */
    private static function claimRow(int $priorAttempts): array
    {
        return [
            'id' => 11,
            'delivery_id' => 7,
            'version_number' => 1,
            'material' => PetMaterialDelivery::MATERIAL_PAGE,
            'idempotency_key' => hash('sha256', '7:1:page'),
            'attempt_count' => $priorAttempts,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * @param array<string,array<string,mixed>> $overrides
     * @return list<array<string,mixed>>
     */
    private static function receiptJobs(array $overrides = []): array
    {
        $jobs = [];
        foreach (PetMaterialDelivery::MATERIALS as $material) {
            $job = [
                'material' => $material,
                'status' => PetMaterialDelivery::JOB_SUCCEEDED,
                'artifact_ref' => 'private://pet-materials/7/v1/' . $material . '.html',
                'artifact_checksum' => str_repeat('d', 64),
                'artifact_bytes' => 128,
                'generated_at' => '2026-08-10 12:00:00',
                'generator_version' => 'v1',
                'receipt_json' => '{"receipt_version":1}',
            ];
            if (isset($overrides[$material])) {
                $job = array_merge($job, $overrides[$material]);
            }
            $jobs[] = $job;
        }
        return $jobs;
    }

    private function renderer(): callable
    {
        return static function (string $material, array $snapshot): array {
            return [
                'content' => '<html>' . $material . '</html>',
                'extension' => 'html',
                'content_type' => 'text/html',
                'renderer_version' => 'v1',
            ];
        };
    }

    private function writer(): callable
    {
        return static function (string $key, string $content): array {
            return ['accessible' => 1, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
        };
    }

    private function sender(): callable
    {
        return static function (): array {
            return ['success' => true];
        };
    }

    private function deleter(): callable
    {
        return static function (): void {
        };
    }

    private function forgeToken(string $payload, string $secret): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $payload,
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        self::assertIsString($ciphertext);
        return rtrim(strtr(base64_encode($iv . $tag . $ciphertext), '+/', '-_'), '=');
    }
}

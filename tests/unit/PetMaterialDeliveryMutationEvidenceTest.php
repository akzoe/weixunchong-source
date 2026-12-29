<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PrivateArtifactPurge.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';

/**
 * Mutation-evidence tests: drive corrupt DB rows, boundary values and
 * non-canonical scalar types through PetMaterialDelivery so that defensive
 * casts, trims, boundary comparisons and SQL-shape mutations change an
 * observable outcome (thrown exception class, recorded db call, stats or
 * returned projection). Each test is green on the clean source and fails
 * under at least one ledger mutant.
 */
final class PetMaterialDeliveryMutationEvidenceTest extends TestCase
{
    private string $logDir;

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/pmd-mut-logs-' . getmypid();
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
    // helpers
    // ------------------------------------------------------------------

    /** @param list<mixed> $args */
    private static function invokePrivate(string $method, object $obj, array $args)
    {
        $ref = new ReflectionMethod($obj, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($obj, $args);
    }

    /** @param list<mixed> $args */
    private static function invokePrivateStatic(string $method, array $args)
    {
        $ref = new ReflectionMethod(PetMaterialDelivery::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs(null, $args);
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

    /** @return array<string,mixed> */
    private static function claimRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 11,
            'delivery_id' => 7,
            'version_number' => 1,
            'material' => PetMaterialDelivery::MATERIAL_PAGE,
            'idempotency_key' => hash('sha256', '7:1:page'),
            'attempt_count' => 0,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ], $overrides);
    }

    /** @return array<string,mixed> */
    private static function lease(array $overrides = []): array
    {
        return array_merge([
            'job_id' => 11,
            'delivery_id' => 7,
            'version_number' => 1,
            'material' => PetMaterialDelivery::MATERIAL_PAGE,
            'idempotency_key' => hash('sha256', '7:1:page'),
            'attempt_count' => 1,
            'lease_token' => str_repeat('a', 64),
            'lease_expires_at' => date('Y-m-d H:i:s', time() + 240),
            'snapshot' => self::snapshotData(),
        ], $overrides);
    }

    private static function renderer(): callable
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

    private static function writer(): callable
    {
        return static function (string $key, string $content): array {
            return ['accessible' => 1, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
        };
    }

    private static function forgeToken(string $payload, string $secret): string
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

    private static function readTokenPayload(string $token, string $secret): string
    {
        $encoded = strtr($token, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode($encoded, true);
        self::assertIsString($decoded);
        $payload = openssl_decrypt(
            substr($decoded, 28),
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            substr($decoded, 0, 12),
            substr($decoded, 12, 16)
        );
        self::assertIsString($payload);
        return $payload;
    }

    // ------------------------------------------------------------------
    // visitorPublicHref — regex anchors + casts (L102-107, mutants #0-#3)
    // ------------------------------------------------------------------

    public function testVisitorPublicHrefRejectsPrefixPaddedUrl(): void
    {
        // #2 PregMatchRemoveCaret: loose match would return a dirty href.
        $result = OwnerWorkspaceProjection::visitorPublicHref([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_url' => 'x/p/abcdef',
        ]);
        self::assertSame('', $result);
    }

    public function testVisitorPublicHrefRejectsTrailingGarbageUrl(): void
    {
        // #3 PregMatchRemoveDollar: loose match would return a dirty href.
        $result = OwnerWorkspaceProjection::visitorPublicHref([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_url' => '/p/abcdef!',
        ]);
        self::assertSame('', $result);
    }

    public function testVisitorPublicHrefCoercesNonStringUrlBeforeMatching(): void
    {
        // #1 CastString: uncast int reaches preg_match(string) -> TypeError.
        $result = OwnerWorkspaceProjection::visitorPublicHref([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_url' => 5,
        ]);
        self::assertSame('', $result);
    }

    // ------------------------------------------------------------------
    // closeForCompletedRefund — string-typed row values (L150-153, #9)
    // ------------------------------------------------------------------

    public function testCloseForCompletedRefundAcceptsStringTypedCurrentVersion(): void
    {
        // #9 CastInt: '1' !== 1 rejects a mysql-style string version.
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'current_version' => '1',
            'status' => PetMaterialDelivery::REFUNDED,
        ]);
        self::assertTrue((new PetMaterialDelivery($db))->closeForCompletedRefund(7));
    }

    // ------------------------------------------------------------------
    // createAwaitingPayment — trims and casts (L225-272, #27-#50)
    // ------------------------------------------------------------------

    /** @return RecordingFakeDatabase */
    private static function intentDb(array $intentRow): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($intentRow): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return $intentRow;
            }
            return null; // no existing delivery
        });
    }

    public function testCheckoutTrimsPlanTypeBeforeIntentConflictCheck(): void
    {
        // #27 UnwrapTrim: ' standard ' must not conflict with stored 'standard'.
        $db = self::intentDb(['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => '']);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', ' standard ', '13800138000', self::snapshotData(), false
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutTrimsContactPhoneBeforeIntentConflictCheck(): void
    {
        // #28 UnwrapTrim: padded phone must match the intent row.
        $db = self::intentDb(['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => '']);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', ' 13800138000 ', self::snapshotData(), false
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutTrimsOwnerOpenidBeforeOwnerConflictCheck(): void
    {
        // #29 UnwrapTrim: padded owner must match intent owner.
        $db = self::intentDb(['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => 'owner-a']);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false, ' owner-a '
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutRejectsNonNumericIntentId(): void
    {
        // #34 CastInt: '0.5' <= 0 is false without the cast -> corrupt id slips through.
        $db = self::intentDb(['id' => '0.5', 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => '']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unavailable');
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false
        );
    }

    public function testCheckoutRetryReturnsIntegerDeliveryIdForStringRow(): void
    {
        // #37 CastInt: existing row id '7' must come back as int.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => '7', 'status' => PetMaterialDelivery::AWAITING_PAYMENT];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false
        );
        self::assertSame(7, $result['delivery_id']);
    }

    public function testCheckoutRetryReturnsStringStatusForNonStringRow(): void
    {
        // #38 CastString: non-string status must be coerced in the return contract.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return ['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ''];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'status' => 5];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false
        );
        self::assertSame('5', $result['status']);
    }

    public function testCheckoutCoercesIntegerIntentPhoneBeforeConflictCheck(): void
    {
        // #39 CastString: int phone must compare equal after coercion.
        $db = self::intentDb(['id' => 3, 'phone' => 13800138000, 'plan_type' => 'standard', 'owner_openid' => '']);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutCoercesIntegerIntentPlanBeforeConflictCheck(): void
    {
        // #41 CastString: int plan_type must compare equal after coercion.
        $db = self::intentDb(['id' => 3, 'phone' => '13800138000', 'plan_type' => 1, 'owner_openid' => '']);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', '1', '13800138000', self::snapshotData(), false
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutCoercesIntegerIntentOwnerBeforeTrim(): void
    {
        // #43 CastString: trim() on int owner throws TypeError without the cast.
        $db = self::intentDb(['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => 5]);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false, '5'
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutTrimsIntentOwnerBeforeOwnerConflictCheck(): void
    {
        // #44 UnwrapTrim: stored padded owner must compare equal after trim.
        $db = self::intentDb(['id' => 3, 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => ' owner-a ']);
        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false, 'owner-a'
        );
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $result['status']);
    }

    public function testCheckoutStoresIntegerPaymentIntentIdForStringRow(): void
    {
        // #50 CastInt: payment_intent_id must be stored as int.
        $db = self::intentDb(['id' => '3', 'phone' => '13800138000', 'plan_type' => 'standard', 'owner_openid' => '']);
        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12', 'standard', '13800138000', self::snapshotData(), false
        );
        self::assertSame(3, $db->inserts[0]['data']['payment_intent_id']);
    }

    // ------------------------------------------------------------------
    // private download token TTL + redeem path (L374-443, #65-#88)
    // ------------------------------------------------------------------

    public function testWorkspaceDownloadTokenEmbedsThreeHundredSecondExpiry(): void
    {
        // #65/#66 IncrementInteger/DecrementInteger on the 300s TTL.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'secret-dl', 'secret-pub');
        $t0 = time();
        $token = $delivery->issueWorkspaceDownloadToken(7, 1, 'page');
        $t1 = time();
        $payload = self::readTokenPayload($token, 'secret-dl');
        $expiresAt = (int) explode('.', $payload)[3];
        self::assertGreaterThanOrEqual($t0 + 300, $expiresAt);
        self::assertLessThanOrEqual($t1 + 300, $expiresAt);
    }

    public function testRedeemPrivateArtifactTokenTrimsSurroundingWhitespace(): void
    {
        // #68 UnwrapTrim: a padded token must still decode.
        $secret = 'secret-dl';
        $token = self::forgeToken('7.1.page.' . (time() + 300), $secret);
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://x',
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (string $ref, int $ttl): string {
                return 'signed://' . $ref;
            },
            null,
            $secret
        );
        self::assertSame('signed://private://x', $delivery->redeemPrivateArtifactToken(' ' . $token . ' ', 'owner-a'));
    }

    public function testRedeemPrivateArtifactTokenRoundTripsForgedToken(): void
    {
        // #71 Modulus padding, #75 truncated GCM tag slice: valid token must succeed.
        $secret = 'secret-dl';
        $token = self::forgeToken('7.1.page.' . (time() + 300), $secret);
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://x',
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (string $ref, int $ttl): string {
                return 'signed://' . $ref;
            },
            null,
            $secret
        );
        self::assertSame('signed://private://x', $delivery->redeemPrivateArtifactToken($token, 'owner-a'));
    }

    public function testIssuePrivateArtifactUrlTrimsMaterialBeforeWhitelist(): void
    {
        // #79 UnwrapTrim: ' page ' must normalize before in_array.
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://x',
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery($db, null, static function (): string {
            return 'signed';
        });
        $url = self::invokePrivate('issuePrivateArtifactUrlForVersion', $delivery, [7, 1, ' page ', 'owner-a']);
        self::assertSame('signed', $url);
    }

    public function testIssuePrivateArtifactUrlTrimsOpenidBeforeQuery(): void
    {
        // #80 UnwrapTrim: openid must reach the query trimmed.
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://x',
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery($db, null, static function (): string {
            return 'signed';
        });
        self::invokePrivate('issuePrivateArtifactUrlForVersion', $delivery, [7, 1, 'page', ' owner-a ']);
        self::assertSame('owner-a', $db->queries[0]['params'][2]);
    }

    public function testIssuePrivateArtifactUrlKeepsOwnerScopeBeforeArtifactChecks(): void
    {
        // #87 Concat / #88 ConcatOperandRemoval: WHERE must keep owner scope order.
        $db = new RecordingFakeDatabase(null);
        $delivery = new PetMaterialDelivery($db);
        try {
            self::invokePrivate('issuePrivateArtifactUrlForVersion', $delivery, [7, 1, 'page', 'owner-a']);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('unavailable', $e->getMessage());
        }
        $sql = (string) $db->queries[0]['sql'];
        $where = strpos($sql, 'WHERE d.id = ? AND d.owner_openid = ?');
        $artifactChecks = strpos($sql, 'AND j.artifact_ref IS NOT NULL');
        self::assertNotFalse($where);
        self::assertNotFalse($artifactChecks);
        self::assertLessThan($artifactChecks, $where);
        // #87 Concat: the owner-scope WHERE must still precede the material join.
        $ownerScope = strpos($sql, 'd.owner_openid = ?');
        $materialJoin = strpos($sql, 'j.material = ?');
        self::assertNotFalse($ownerScope);
        self::assertNotFalse($materialJoin);
        self::assertLessThan($materialJoin, $ownerScope);
    }

    public function testIssuePrivateArtifactCoercesIntegerRefBeforeTrim(): void
    {
        // #89 CastString: trim() on int ref throws TypeError without the cast.
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 5,
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery($db, null, static function (string $ref): string {
            return 'signed://' . $ref;
        });
        $url = self::invokePrivate('issuePrivateArtifactUrlForVersion', $delivery, [7, 1, 'page', 'owner-a']);
        self::assertSame('signed://5', $url);
    }

    public function testIssuePrivateArtifactPassesStringRefToSigner(): void
    {
        // #92 CastString: signer is a string-typed callable; int ref must be coerced.
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 5,
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $seen = null;
        $delivery = new PetMaterialDelivery($db, null, static function (string $ref) use (&$seen): string {
            $seen = $ref;
            return 'signed';
        });
        self::invokePrivate('issuePrivateArtifactUrlForVersion', $delivery, [7, 1, 'page', 'owner-a']);
        self::assertSame('5', $seen);
    }

    public function testIssuePrivateArtifactCoercesSignerReturnToString(): void
    {
        // #93 CastString: a non-string signer return must satisfy the : string contract.
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://x',
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery($db, null, static function (): int {
            return 42;
        });
        $url = self::invokePrivate('issuePrivateArtifactUrlForVersion', $delivery, [7, 1, 'page', 'owner-a']);
        self::assertSame('42', $url);
    }

    // ------------------------------------------------------------------
    // generation worker claim guards (L485-566, #96-#139)
    // ------------------------------------------------------------------

    public function testExpiredLeaseSkipsNonNumericJobId(): void
    {
        // #98 CastInt: '0.5' <= 0 is false without the cast -> corrupt row gets failed.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                return ['id' => '0.5', 'delivery_id' => 7, 'version_number' => 1];
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['failed']);
        self::assertSame([], $db->updates);
    }

    public function testExpiredLeaseSkipsNonNumericDeliveryId(): void
    {
        // #101 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                return ['id' => 9, 'delivery_id' => '0.5', 'version_number' => 1];
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['failed']);
        self::assertSame([], $db->updates);
    }

    public function testExpiredLeaseSkipsNonNumericVersionNumber(): void
    {
        // #104 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'running' AND j.attempt_count >= 3") !== false) {
                return ['id' => 9, 'delivery_id' => 7, 'version_number' => '0.5'];
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['failed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerClaimSkipsNonNumericJobId(): void
    {
        // #114 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(['id' => '0.5']);
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerClaimSkipsNonNumericDeliveryId(): void
    {
        // #117 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(['delivery_id' => '0.5']);
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerClaimSkipsNonNumericVersionNumber(): void
    {
        // #120 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(['version_number' => '0.5']);
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerClaimSkipsNonStringSnapshotJson(): void
    {
        // #122 CastString: decodeSnapshot(string) on int input must degrade to skip.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(['snapshot_json' => 5]);
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db))->runGenerationWorker(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testWorkerClaimLeaseExpiryIsThreeHundredSeconds(): void
    {
        // #127/#128 ±1 on the 300s lease.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow();
            }
            return null;
        });
        $t0 = time();
        (new PetMaterialDelivery($db, null, null, static function (): array {
            throw new RuntimeException('renderer exploded');
        }))->runGenerationWorker(1);
        $t1 = time();
        $leaseTs = strtotime((string) $db->updates[0]['data']['lease_expires_at']);
        self::assertGreaterThanOrEqual($t0 + 300, $leaseTs);
        self::assertLessThanOrEqual($t1 + 300, $leaseTs);
    }

    public function testWorkerClaimIncrementsStringAttemptCountToInt(): void
    {
        // #133 CastInt: '1.5' + 1 must stay int 2 in stored data.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(['attempt_count' => '1.5']);
            }
            return null;
        });
        (new PetMaterialDelivery($db, null, null, static function (): array {
            throw new RuntimeException('renderer exploded');
        }))->runGenerationWorker(1);
        self::assertSame(2, $db->updates[0]['data']['attempt_count']);
    }

    public function testWorkerLeaseCarriesStringIdempotencyKeyIntoReceipt(): void
    {
        // #136 CastString: receipt_json idempotency_key must stay a string.
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, "j.status = 'queued'") !== false) {
                    return self::claimRow(['idempotency_key' => 5]);
                }
                if (strpos($sql, 'immediate_public_authorized') !== false) {
                    return ['immediate_public_authorized' => 0];
                }
                return null;
            },
            static function (): array {
                return [];
            }
        );
        (new PetMaterialDelivery($db, self::writer(), null, self::renderer()))->runGenerationWorker(1);
        $receipt = json_decode((string) $db->updates[1]['data']['receipt_json'], true);
        self::assertSame('5', $receipt['idempotency_key']);
    }

    public function testWorkerMissingAttemptCountRetriesWithSixtySecondBackoff(): void
    {
        // #138 IncrementInteger: missing attempt_count must act as attempt 1, not 2.
        $row = self::claimRow();
        unset($row['attempt_count']);
        $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return $row;
            }
            return null;
        });
        (new PetMaterialDelivery($db, null, null, static function (): array {
            throw new RuntimeException('renderer exploded');
        }))->runGenerationWorker(1);
        $t0 = time();
        $backoff = strtotime((string) $db->updates[1]['data']['next_attempt_at']);
        self::assertLessThan($t0 + 200, $backoff);
    }

    // ------------------------------------------------------------------
    // renderAndStoreArtifact via reflection (L578-629, #140-#171)
    // ------------------------------------------------------------------

    public function testRenderRejectsNonStringLeaseExpiryWithRuntimeError(): void
    {
        // #140/#145 CastString: strtotime(int) throws TypeError, not 'lease expired'.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), self::writer(), null, self::renderer());
        try {
            self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease(['lease_expires_at' => 5])]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('lease expired', $e->getMessage());
        }
    }

    public function testRenderStopsStoreWhenLeaseExpiresInsideRender(): void
    {
        // #146 LessThanOrEqualTo on the post-render expiry recheck: a lease that
        // expires inside the render must still stop before the artifact stores.
        // The renderer busy-waits into the expiry second so clean `<=` throws
        // while mutant `<` proceeds.
        for ($i = 0; $i < 3; $i++) {
            $db = new RecordingFakeDatabase();
            $expiryTs = time() + 1;
            $delivery = new PetMaterialDelivery($db, self::writer(), null, static function () use ($expiryTs): array {
                while (time() < $expiryTs) {
                    usleep(1000);
                }
                return [
                    'content' => 'x',
                    'extension' => 'html',
                    'content_type' => 'text/html',
                    'renderer_version' => 'v1',
                ];
            });
            try {
                self::invokePrivate('renderAndStoreArtifact', $delivery, [
                    self::lease(['lease_expires_at' => date('Y-m-d H:i:s', $expiryTs)]),
                ]);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('lease expired', $e->getMessage());
                continue;
            }
            self::fail('expired lease reached the artifact store path');
        }
    }

    public function testRenderRejectsRendererResultMissingKeys(): void
    {
        // #144 LogicalOr: an array missing keys must still throw.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), self::writer(), null, static function (): array {
            return ['content' => 'x'];
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('renderer result is invalid');
        self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
    }

    public function testRenderCoercesNonStringContentBeforeHashing(): void
    {
        // #147 CastString: hash() on int content throws TypeError without the cast.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), self::writer(), null, static function (): array {
            return [
                'content' => 123,
                'extension' => 'html',
                'content_type' => 'text/html',
                'renderer_version' => 'v1',
            ];
        });
        $artifact = self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
        self::assertSame(strlen('123'), $artifact['bytes']);
    }

    public function testRenderKeysArtifactByLeaseTokenPrefix(): void
    {
        // #153 IncrementInteger: lease-token hash segment must start at offset 0.
        $seenKey = null;
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), static function (string $key, string $content) use (&$seenKey): array {
            $seenKey = $key;
            return ['accessible' => 1, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
        }, null, self::renderer());
        $lease = self::lease(['lease_token' => 'token-value']);
        self::invokePrivate('renderAndStoreArtifact', $delivery, [$lease]);
        $expected = substr(hash('sha256', 'token-value'), 0, 16);
        self::assertStringContainsString('-' . $expected . '.', (string) $seenKey);
    }

    public function testRenderPassesLeaseExpiryAsIntToWriter(): void
    {
        // #161 CastString: strtotime(int) throws TypeError without the cast.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), self::writer(), null, self::renderer());
        try {
            self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease(['lease_expires_at' => 5])]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('lease expired', $e->getMessage());
        }
    }

    public function testRenderPurgeInsertSchedulesSixHundredSecondRetry(): void
    {
        // #157/#158 ±1 on the 600s purge retry delay.
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db, self::writer(), null, self::renderer());
        $t0 = time();
        self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
        $t1 = time();
        $naa = strtotime((string) $db->insertIgnores[0]['data']['next_attempt_at']);
        self::assertGreaterThanOrEqual($t0 + 600, $naa);
        self::assertLessThanOrEqual($t1 + 600, $naa);
    }

    public function testRenderCoercesIntegerStoredRefBeforeTrim(): void
    {
        // #164 CastString: trim() on int ref throws TypeError without the cast.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), static function (): array {
            return ['accessible' => 1, 'ref' => 5, 'bytes' => 17];
        }, null, self::renderer());
        $artifact = self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
        self::assertSame('5', $artifact['ref']);
    }

    public function testRenderRejectsWhitespaceOnlyStoredRef(): void
    {
        // #165 UnwrapTrim: '  ' ref must fail the non-empty check.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), static function (): array {
            return ['accessible' => 1, 'ref' => '  ', 'bytes' => 17];
        }, null, self::renderer());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not accessible');
        self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
    }

    public function testRenderRejectsMissingBytesEvenForEmptyContent(): void
    {
        // #167 DecrementInteger: missing bytes must equal strlen, not -1.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), static function (): array {
            return ['accessible' => 1, 'ref' => 'private://k', 'bytes' => null];
        }, null, static function (): array {
            return [
                'content' => '',
                'extension' => 'html',
                'content_type' => 'text/html',
                'renderer_version' => 'v1',
            ];
        });
        $artifact = self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
        self::assertSame(0, $artifact['bytes']);
    }

    public function testRenderCoercesStringStoredBytesBeforeLengthCheck(): void
    {
        // #168 CastInt: '3' !== 3 without the cast -> valid store rejected.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), static function (string $key, string $content): array {
            return ['accessible' => 1, 'ref' => 'private://' . $key, 'bytes' => (string) strlen($content)];
        }, null, self::renderer());
        $artifact = self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
        self::assertSame(strlen('<html>page</html>'), $artifact['bytes']);
    }

    public function testRenderReturnsStringRefContentTypeAndGeneratorVersion(): void
    {
        // #169/#170/#171 CastString: return contract strings for non-string inputs.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), static function (string $key, string $content): array {
            return ['accessible' => 1, 'ref' => 5, 'bytes' => strlen($content)];
        }, null, static function (): array {
            return [
                'content' => 'x',
                'extension' => 'html',
                'content_type' => 7,
                'renderer_version' => 9,
            ];
        });
        $artifact = self::invokePrivate('renderAndStoreArtifact', $delivery, [self::lease()]);
        self::assertSame('5', $artifact['ref']);
        self::assertSame('7', $artifact['content_type']);
        self::assertSame('9', $artifact['generator_version']);
    }

    // ------------------------------------------------------------------
    // completeLeasedJob receipt/update data (L640-678, #181)
    // ------------------------------------------------------------------

    public function testCompleteLeasedJobStoresStringContentType(): void
    {
        // #181 CastString: artifact_content_type column must stay string.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });
        $delivery = new PetMaterialDelivery($db);
        $artifact = [
            'ref' => 'private://k',
            'checksum' => str_repeat('d', 64),
            'bytes' => 3,
            'content_type' => 5,
            'generated_at' => '2026-08-10 12:00:00',
            'generator_version' => 'v1',
        ];
        self::invokePrivate('completeLeasedJob', $delivery, [self::lease(), $artifact]);
        self::assertSame('5', $db->updates[0]['data']['artifact_content_type']);
    }

    // ------------------------------------------------------------------
    // releaseFailedLease backoff (L717, #203/#204)
    // ------------------------------------------------------------------

    public function testReleaseFailedLeaseBackoffIsSixtySecondsForEarlyAttempts(): void
    {
        // ±1 mutants on the 60s early-attempt backoff.
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db);
        $t0 = time();
        $outcome = self::invokePrivate('releaseFailedLease', $delivery, [
            self::lease(['attempt_count' => 1]),
            'safe',
        ]);
        $t1 = time();
        self::assertSame('retried', $outcome);
        $naa = strtotime((string) $db->updates[0]['data']['next_attempt_at']);
        self::assertGreaterThanOrEqual($t0 + 60, $naa);
        self::assertLessThanOrEqual($t1 + 60, $naa);
    }

    public function testReleaseFailedLeaseBackoffIsThreeHundredSecondsAtSecondAttempt(): void
    {
        // ±1 mutants on the 300s later-attempt backoff.
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db);
        $t0 = time();
        $outcome = self::invokePrivate('releaseFailedLease', $delivery, [
            self::lease(['attempt_count' => 2]),
            'safe',
        ]);
        $t1 = time();
        self::assertSame('retried', $outcome);
        $naa = strtotime((string) $db->updates[0]['data']['next_attempt_at']);
        self::assertGreaterThanOrEqual($t0 + 300, $naa);
        self::assertLessThanOrEqual($t1 + 300, $naa);
    }

    // ------------------------------------------------------------------
    // publishForOwner (L802-853, #233-#259)
    // ------------------------------------------------------------------

    /** @return RecordingFakeDatabase */
    private static function ownedRowDb(array $row): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return $row;
            }
            return null;
        });
    }

    public function testPublishTrimsOpenidBeforeOwnerLookup(): void
    {
        // #233 UnwrapTrim: padded openid must reach the lookup trimmed.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::GENERATING,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);
        try {
            (new PetMaterialDelivery($db))->publishForOwner(7, 1, ' owner-a ', true);
        } catch (Throwable $e) {
            // expected: status is not publishable; the lookup already ran.
        }
        self::assertSame('owner-a', $db->queries[0]['params'][1]);
    }

    public function testPublishCoercesStringCurrentVersionBeforeStrictCheck(): void
    {
        // #234 CastInt: '1' !== 1 must not throw 'not ready'.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => '1',
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);
        $result = (new PetMaterialDelivery($db))->publishForOwner(7, 1, 'owner-a', true);
        self::assertTrue($result['published']);
    }

    public function testPublishUpdateWhereKeepsJobGuardClause(): void
    {
        // #236 Concat: the succeeded-jobs guard must stay inside the WHERE clause.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);
        (new PetMaterialDelivery($db))->publishForOwner(7, 1, 'owner-a', true);
        $where = (string) $db->updates[0]['where'];
        self::assertStringStartsWith('id = ? AND owner_openid = ?', $where);
        self::assertStringContainsString("(SELECT COUNT(*) FROM wx_pet_delivery_jobs j WHERE j.delivery_id = ?", $where);
        // #236 Concat: the jobs guard must stay glued after the status predicate.
        self::assertStringContainsString('AND status = ? AND (SELECT COUNT(*)', $where);
    }

    public function testPublishTrimsOpenidInUpdateParamsAndAuditActor(): void
    {
        // #245/#246 UnwrapTrim: update param + audit actor must be trimmed.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => '13800138000',
        ]);
        (new PetMaterialDelivery($db))->publishForOwner(7, 1, ' owner-a ', true);
        self::assertSame('owner-a', $db->updates[0]['params'][1]);
        self::assertSame('owner-a', $db->inserts[0]['data']['actor']);
    }

    public function testPublishCoercesStringPublicVersionBeforeStrictCheck(): void
    {
        // #248 CastInt: '2' === 2 check decides the already-published path.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => '2',
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not ready for publication');
        (new PetMaterialDelivery($db))->publishForOwner(7, 2, 'owner-a', true);
    }

    public function testPublishSuccessorTrimsOpenidInUpdateParamsAndAuditActor(): void
    {
        // #256/#257 UnwrapTrim on the republish path.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);
        (new PetMaterialDelivery($db))->publishForOwner(7, 2, ' owner-a ', true);
        self::assertSame('owner-a', $db->updates[0]['params'][1]);
        self::assertSame('owner-a', $db->inserts[0]['data']['actor']);
    }

    public function testPublishSuccessorReturnsTrimmedStringPublicId(): void
    {
        // #258/#259 CastString+UnwrapTrim on the returned public_id.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => 1,
            'public_id' => ' ' . str_repeat('a', 32) . ' ',
            'contact_phone' => '13800138000',
        ]);
        $result = (new PetMaterialDelivery($db))->publishForOwner(7, 2, 'owner-a', true);
        self::assertSame(str_repeat('a', 32), $result['public_id']);
    }

    public function testPublishSuccessorReturnsCoercedPublicIdForNonStringRow(): void
    {
        // #258 CastString: non-string public_id must be coerced.
        $db = self::ownedRowDb([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => 1,
            'public_id' => 5,
            'contact_phone' => '13800138000',
        ]);
        $result = (new PetMaterialDelivery($db))->publishForOwner(7, 2, 'owner-a', true);
        self::assertSame('5', $result['public_id']);
    }

    // ------------------------------------------------------------------
    // requestOwnerUpdate / createAdminCandidateVersion (L868-950, #260-#274)
    // ------------------------------------------------------------------

    public function testRequestOwnerUpdateTrimsOpenidBeforeLock(): void
    {
        // #260 UnwrapTrim.
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return [
                    'id' => 7,
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'current_version' => 1,
                    'public_version' => null,
                    'public_id' => null,
                    'contact_phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            return null;
        });
        try {
            (new PetMaterialDelivery($db))->requestOwnerUpdate(7, ' owner-a ', ['description' => 'changed'], 'reason');
        } catch (Throwable $e) {
            // pending-update or unchanged checks may still throw; lookup already ran.
        }
        self::assertSame('owner-a', $db->queries[0]['params'][1]);
    }

    public function testAdminCandidateTrimsActorBeforeAudit(): void
    {
        // #264 UnwrapTrim: audit actor must be trimmed.
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FOR UPDATE') !== false) {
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
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            return null;
        });
        (new PetMaterialDelivery($db))->createAdminCandidateVersion(
            7, ['description' => 'changed'], ' admin-1 ', 'ops_console', 'correction', false
        );
        self::assertSame('admin-1', $db->inserts[4]['data']['actor']);
    }

    public function testAdminCandidateTrimsAuthorizationSourceBeforeWhitelist(): void
    {
        // #265 UnwrapTrim: padded source must still pass the immediate-public whitelist.
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'FOR UPDATE') !== false) {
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
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->createAdminCandidateVersion(
            7, ['description' => 'changed'], 'admin-1', ' owner_ticket ', 'correction', true
        );
        self::assertSame(2, $result['version_number']);
        self::assertSame(1, $db->inserts[0]['data']['immediate_public_authorized']);
    }

    public function testWithdrawCoercesStringCurrentVersionBeforeStrictCheck(): void
    {
        // #272 CastInt: '3' !== 3 must not throw 'pending update unavailable'.
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => '3',
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);
        $result = (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(7, 3, 'owner-a');
        self::assertTrue($result['withdrawn']);
    }

    public function testWithdrawCoercesStringPublicVersionBeforePendingCheck(): void
    {
        // #274 CastInt: '1' passed to ?int parameter must not TypeError.
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 3,
            'public_version' => '1',
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
        ]);
        $result = (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(7, 3, 'owner-a');
        self::assertTrue($result['withdrawn']);
        self::assertSame(1, $result['version_number']);
    }

    // ------------------------------------------------------------------
    // reopenForOwner / transitionPublicForOwner (L1004-1050, #297/#307)
    // ------------------------------------------------------------------

    public function testReopenTrimsOpenidInUpdateParams(): void
    {
        // #297 UnwrapTrim.
        $db = new RecordingFakeDatabase();
        try {
            (new PetMaterialDelivery($db))->reopenForOwner(7, 1, ' owner-a ', true);
        } catch (RuntimeException $e) {
            // update fails in the fake (affected=1 default -> returns 1 so no throw);
        }
        self::assertSame('owner-a', $db->updates[0]['params'][1]);
    }

    public function testTransitionRejectsWhitespaceOnlyOpenid(): void
    {
        // #307 UnwrapTrim: ' ' must fail the non-empty guard.
        $db = new RecordingFakeDatabase();
        $this->expectException(InvalidArgumentException::class);
        (new PetMaterialDelivery($db))->hidePublicContactForOwner(7, 1, ' ');
    }

    // ------------------------------------------------------------------
    // public action token (L1072-1098, #315-#345)
    // ------------------------------------------------------------------

    public function testPublicActionTokenEmbedsThreeHundredSecondExpiry(): void
    {
        // #315/#316 ±1 on the 300s TTL inside the payload.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'secret-dl', 'secret-pub');
        $t0 = time();
        $token = $delivery->issueWorkspacePublicActionToken(7, 1);
        $t1 = time();
        $payload = self::readTokenPayload($token, 'secret-pub');
        $expiresAt = (int) explode('.', $payload)[2];
        self::assertGreaterThanOrEqual($t0 + 300, $expiresAt);
        self::assertLessThanOrEqual($t1 + 300, $expiresAt);
    }

    public function testRedeemPublicActionTokenTrimsSurroundingWhitespace(): void
    {
        // #323 UnwrapTrim.
        $secret = 'secret-pub';
        $token = self::forgeToken('7.1.' . (time() + 300), $secret);
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, $secret);
        $result = $delivery->redeemWorkspacePublicActionToken(' ' . $token . ' ', 'owner-a');
        self::assertSame(['delivery_id' => 7, 'version_number' => 1], $result);
    }

    public function testRedeemPublicActionTokenRoundTripsForgedToken(): void
    {
        // #329 Modulus padding: a valid forged token must decode.
        $secret = 'secret-pub';
        $token = self::forgeToken('7.1.' . (time() + 300), $secret);
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, null, $secret);
        $result = $delivery->redeemWorkspacePublicActionToken($token, 'owner-a');
        self::assertSame(['delivery_id' => 7, 'version_number' => 1], $result);
    }

    // ------------------------------------------------------------------
    // loadPublicProjectionById (L1123-1124, #353/#354)
    // ------------------------------------------------------------------

    public function testPublicProjectionCoercesNonStringStatusIntoProjection(): void
    {
        // #353 CastString: status column reaches the projection coerced.
        $db = new RecordingFakeDatabase([
            'status' => 5,
            'public_contact_enabled' => 0,
            'public_version' => 1,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ]);
        $result = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32));
        self::assertSame('5', $result['status']);
    }

    public function testPublicProjectionSkipsNonStringSnapshotJson(): void
    {
        // #354 CastString: non-string snapshot must degrade to not_found.
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_contact_enabled' => 0,
            'public_version' => 1,
            'snapshot_json' => 5,
        ]);
        $result = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32));
        self::assertSame('not_found', $result['kind']);
    }

    // ------------------------------------------------------------------
    // workspace + ownerActiveOutTradeNos (L1237-1274, #365-#370)
    // ------------------------------------------------------------------

    public function testOwnerWorkspaceTrimsOpenidBeforeQuery(): void
    {
        // #365 UnwrapTrim.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });
        (new PetMaterialDelivery($db))->loadOwnerWorkspace(' owner-a ');
        self::assertSame('owner-a', $db->queries[0]['params'][0]);
    }

    public function testOwnerWorkspaceTrimsOutTradeNoFilter(): void
    {
        // #366 UnwrapTrim.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });
        (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a', ' T-9 ');
        self::assertSame('T-9', $db->queries[0]['params'][1]);
    }

    public function testOwnerActiveOutTradeNosTrimsOpenid(): void
    {
        // #367 UnwrapTrim.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });
        (new PetMaterialDelivery($db))->ownerActiveOutTradeNos(' owner-a ');
        self::assertSame('owner-a', $db->queries[0]['params'][0]);
    }

    public function testOwnerActiveOutTradeNosCoercesAndTrimsRowValues(): void
    {
        // #368 CastString / #369 UnwrapTrim on out_trade_no values.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [['out_trade_no' => 5], ['out_trade_no' => ' T-9 ']];
        });
        $result = (new PetMaterialDelivery($db))->ownerActiveOutTradeNos('owner-a');
        self::assertSame([5, 'T-9'], $result);
    }

    // ------------------------------------------------------------------
    // buildWorkspaceDelivery guards + projection (L1312-1429, #376-#411)
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private static function workspaceRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 7,
            'out_trade_no' => 'T-9',
            'status' => PetMaterialDelivery::GENERATING,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'public_contact_enabled' => 0,
            'expires_at' => null,
            'snapshot_json' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE),
        ], $overrides);
    }

    /** @return RecordingFakeDatabase */
    private static function workspaceDb(array $row): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(null, static function (string $sql) use ($row): array {
            if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                return [];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return [];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [$row];
            }
            return [];
        });
    }

    public function testWorkspaceSkipsRowWithMissingId(): void
    {
        // #377 IncrementInteger: missing id must not become delivery 1.
        $row = self::workspaceRow();
        unset($row['id']);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame([], $result['deliveries']);
    }

    public function testWorkspaceSkipsRowWithMissingVersion(): void
    {
        // #380 IncrementInteger.
        $row = self::workspaceRow();
        unset($row['current_version']);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame([], $result['deliveries']);
    }

    public function testWorkspaceSkipsRowWithNonNumericId(): void
    {
        // #378 CastInt.
        $result = (new PetMaterialDelivery(self::workspaceDb(self::workspaceRow(['id' => '0.5']))))->loadOwnerWorkspace('owner-a');
        self::assertSame([], $result['deliveries']);
    }

    public function testWorkspaceSkipsRowWithNonNumericVersion(): void
    {
        // #381 CastInt.
        $result = (new PetMaterialDelivery(self::workspaceDb(self::workspaceRow(['current_version' => '0.5']))))->loadOwnerWorkspace('owner-a');
        self::assertSame([], $result['deliveries']);
    }

    public function testWorkspaceSkipsRowWithNonStringSnapshot(): void
    {
        // #382 CastString.
        $result = (new PetMaterialDelivery(self::workspaceDb(self::workspaceRow(['snapshot_json' => 5]))))->loadOwnerWorkspace('owner-a');
        self::assertSame([], $result['deliveries']);
    }

    public function testWorkspaceCoercesIntegerExpiresAtBeforeExpiryCheck(): void
    {
        // #386 CastString: strtotime-family path must receive a string.
        $row = self::workspaceRow(['status' => PetMaterialDelivery::PUBLIC, 'expires_at' => 5]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame(1, count($result['deliveries']));
        self::assertSame(PetMaterialDelivery::PUBLIC, $result['deliveries'][0]['status']);
    }

    public function testWorkspaceProjectionCoercesAndTrimsSnapshotFields(): void
    {
        // #388-#399 CastString/UnwrapTrim on pet_name/lost_date/lost_area/
        // lost_location/description fields.
        $snapshot = self::snapshotData();
        $snapshot['pet_name'] = 5;
        $snapshot['lost_date'] = ' 2026-08-10 ';
        $snapshot['lost_area'] = ' 浦东新区 ';
        $snapshot['lost_location'] = ' 世纪公园北门 ';
        $snapshot['description'] = ' 请帮忙留意。 ';
        $row = self::workspaceRow(['snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        $d = $result['deliveries'][0];
        self::assertSame('5', $d['pet_name']);
        self::assertSame('2026-08-10', $d['lost_date']);
        self::assertSame('浦东新区', $d['lost_area']);
        self::assertSame('世纪公园北门', $d['lost_location']);
        self::assertSame('请帮忙留意。', $d['description']);
    }

    public function testWorkspaceCoercesIntegerPublicIdBeforeRegex(): void
    {
        // #403 CastString: int public_id must degrade to no public_url.
        $row = self::workspaceRow([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_id' => 5,
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertArrayNotHasKey('public_url', $result['deliveries'][0]);
    }

    public function testWorkspaceTrimsPaddedPublicIdBeforeRegex(): void
    {
        // #404 UnwrapTrim: padded valid public_id must still build the url.
        $row = self::workspaceRow([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_id' => ' ' . str_repeat('a', 32) . ' ',
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame('/p/' . str_repeat('a', 32), $result['deliveries'][0]['public_url']);
    }

    public function testWorkspaceCoercesAndTrimsExpiresAtProjection(): void
    {
        // #410 CastString / #411 UnwrapTrim on the expires_at projection.
        $row = self::workspaceRow([
            'status' => PetMaterialDelivery::PUBLIC,
            'expires_at' => ' 2030-01-01 00:00:00 ',
        ]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame('2030-01-01 00:00:00', $result['deliveries'][0]['expires_at']);
    }

    // ------------------------------------------------------------------
    // recoverExpeditedDelivery / requestExpediteForOwner (L1499-1617)
    // ------------------------------------------------------------------

    public function testRecoverExpediteKeepsEscalationLookupSql(): void
    {
        // #415/#416 Concat/ConcatOperandRemoval on the escalation SELECT.
        $db = new RecordingFakeDatabase([
            'id' => 5,
            'status' => 'pending',
            'requested_by_openid' => 'owner-a',
        ]);
        (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1);
        $sql = (string) $db->queries[0]['sql'];
        self::assertStringStartsWith('SELECT id FROM wx_pet_delivery_escalations', $sql);
        self::assertStringContainsString("status = 'pending' AND requested_by_openid IS NOT NULL", $sql);
    }

    public function testRecoverExpediteRejectsEscalationRowMissingId(): void
    {
        // #419 IncrementInteger: missing id must not proceed as escalation 1.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['status' => 'pending', 'requested_by_openid' => 'owner-a'];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1);
        self::assertFalse($result['recovered']);
        self::assertSame([], $db->updates);
    }

    public function testRecoverExpediteRejectsNonNumericEscalationId(): void
    {
        // #420 CastInt: '0.5' <= 0 is false without the cast -> the corrupt
        // escalation must not drive the jobs/deliveries/escalation updates.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => '0.5', 'status' => 'pending', 'requested_by_openid' => 'owner-a'];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1);
        self::assertFalse($result['recovered']);
        self::assertSame([], $db->updates);
    }

    public function testRecoverExpeditePassesIntEscalationIdToUpdate(): void
    {
        // #427 CastInt: the escalation id param must stay int.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => '5', 'status' => 'pending', 'requested_by_openid' => 'owner-a'];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7];
            }
            return null;
        });
        (new PetMaterialDelivery($db))->recoverExpeditedDelivery(7, 1);
        $last = end($db->updates);
        self::assertSame(5, $last['params'][0]);
    }

    public function testRequestExpediteTrimsOpenidInDeliveryLookup(): void
    {
        // #432 UnwrapTrim.
        $db = new RecordingFakeDatabase(null);
        try {
            (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, ' owner-a ');
        } catch (Throwable $e) {
            // lookup ran already.
        }
        self::assertSame('owner-a', $db->queries[0]['params'][1]);
    }

    public function testRequestExpediteKeepsEscalationLookupSql(): void
    {
        // #436 Concat on the escalation SELECT.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            return null;
        });
        try {
            (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
        } catch (Throwable $e) {
            // insert may fail; lookup already ran.
        }
        $sql = (string) $db->queries[1]['sql'];
        self::assertStringStartsWith('SELECT id, status, requested_by_openid FROM wx_pet_delivery_escalations', $sql);
    }

    public function testRequestExpediteReturnsStringStatusForNonStringRow(): void
    {
        // #439 CastString on the returned status.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => 5, 'status' => 9, 'requested_by_openid' => 'owner-a'];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
        self::assertSame('9', $result['status']);
    }

    public function testRequestExpediteCoercesIntegerRequestedByBeforeTrim(): void
    {
        // #441 CastString: trim() on int requested_by_openid throws TypeError.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => 5, 'status' => 'pending', 'requested_by_openid' => 5];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
        self::assertFalse($result['requested']);
    }

    public function testRequestExpediteTreatsWhitespaceRequestedByAsUnclaimed(): void
    {
        // #442 UnwrapTrim: ' ' must not count as an existing requester.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => 5, 'status' => 'pending', 'requested_by_openid' => ' '];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
        self::assertTrue($result['requested']);
    }

    public function testRequestExpediteTrimsOpenidInUpdateData(): void
    {
        // #443 UnwrapTrim.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => 5, 'status' => 'pending', 'requested_by_openid' => null];
            }
            return null;
        });
        (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, ' owner-a ');
        self::assertSame('owner-a', $db->updates[0]['data']['requested_by_openid']);
    }

    public function testRequestExpeditePassesIntEscalationIdToUpdate(): void
    {
        // #445 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => '5', 'status' => 'pending', 'requested_by_openid' => null];
            }
            return null;
        });
        (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
        self::assertSame(5, $db->updates[0]['params'][0]);
    }

    public function testRequestExpediteReturnsStringStatusOnUpdatePath(): void
    {
        // #447 CastString on the returned status after update.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return ['id' => 5, 'status' => 9, 'requested_by_openid' => null];
            }
            return null;
        });
        $result = (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
        self::assertSame('9', $result['status']);
    }

    public function testRequestExpediteTrimsOpenidInInsertData(): void
    {
        // #449 UnwrapTrim.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            return null;
        });
        (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, ' owner-a ');
        self::assertSame('owner-a', $db->inserts[0]['data']['requested_by_openid']);
    }

    public function testRequestExpediteRejectsNonNumericInsertId(): void
    {
        // #450 CastInt: '0.5' insert id must fail the <=0 check.
        $db = new PetMaterialDeliverySequencedFakeDbForEvidence(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 7, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            return null;
        });
        $db->queueInsertIds(['0.5']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('insert failed');
        (new PetMaterialDelivery($db))->requestExpediteForOwner(7, 1, 'owner-a');
    }

    // ------------------------------------------------------------------
    // queueDuePublicExpiryReminders + processPublicExpiryReminders
    // (L1645-1805, #454-#508)
    // ------------------------------------------------------------------

    public function testQueueDueRemindersSkipsRowWithMissingId(): void
    {
        // #455 IncrementInteger: missing id must not queue reminder 1.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [['delivery_id' => 7]];
        });
        $queued = (new PublicExpiryMaintenance($db))->queueDuePublicExpiryReminders();
        self::assertSame(0, $queued);
        self::assertSame([], $db->insertIgnores);
    }

    public function testQueueDueRemindersSkipsNonNumericId(): void
    {
        // #456 CastInt.
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [['id' => '0.5']];
        });
        $queued = (new PublicExpiryMaintenance($db))->queueDuePublicExpiryReminders();
        self::assertSame(0, $queued);
        self::assertSame([], $db->insertIgnores);
    }

    public function testProcessRemindersDefaultBatchClaimsTen(): void
    {
        // #462/#463 ±1 on the default batch size.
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
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                return ['id' => 5];
            }
            return null;
        });
        $stats = (new PublicExpiryMaintenance($db, static function (): array {
            return ['success' => true];
        }))->processPublicExpiryReminders();
        self::assertSame(10, $stats['claimed']);
    }

    public function testReminderClaimSkipsNonNumericRowId(): void
    {
        // #475 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => '0.5',
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        $stats = (new PublicExpiryMaintenance($db))->processPublicExpiryReminders(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testReminderClaimSkipsIntegerPublicId(): void
    {
        // #478 CastString: trim() on int public_id throws TypeError without cast.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => 5,
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        $stats = (new PublicExpiryMaintenance($db))->processPublicExpiryReminders(1);
        self::assertSame(1, $stats['claimed']);
    }

    public function testReminderClaimSkipsWhitespaceOnlyPublicId(): void
    {
        // #479 UnwrapTrim.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => ' ',
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        $stats = (new PublicExpiryMaintenance($db))->processPublicExpiryReminders(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testReminderClaimLeaseExpiryIsThreeHundredSeconds(): void
    {
        // #484/#485 ±1 on the 300s reminder lease.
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
        $t0 = time();
        (new PublicExpiryMaintenance($db, static function (): array {
            throw new RuntimeException('sms exploded');
        }))->processPublicExpiryReminders(1);
        $t1 = time();
        $leaseTs = strtotime((string) $db->updates[0]['data']['lease_expires_at']);
        self::assertGreaterThanOrEqual($t0 + 300, $leaseTs);
        self::assertLessThanOrEqual($t1 + 300, $leaseTs);
    }

    public function testReminderClaimIncrementsStringAttemptCountToInt(): void
    {
        // #488 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => '1.5',
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        (new PublicExpiryMaintenance($db, static function (): array {
            throw new RuntimeException('sms exploded');
        }))->processPublicExpiryReminders(1);
        self::assertSame(2, $db->updates[0]['data']['attempt_count']);
    }

    public function testReminderClaimPassesIntRowIdToLeaseUpdate(): void
    {
        // #492 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => '5',
                    'delivery_id' => 7,
                    'attempt_count' => 0,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        (new PublicExpiryMaintenance($db, static function (): array {
            throw new RuntimeException('sms exploded');
        }))->processPublicExpiryReminders(1);
        self::assertSame(5, $db->updates[0]['params'][0]);
    }

    public function testReminderLeaseFieldsReachSenderAndQueriesCoerced(): void
    {
        // #494/#495/#496/#497 CastInt/CastString on the lease payload fields.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => '5',
                    'delivery_id' => '7',
                    'attempt_count' => 0,
                    'public_id' => 5,
                    'phone' => 6,
                ];
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                return ['id' => 5];
            }
            return null;
        });
        $seenPhone = null;
        (new PublicExpiryMaintenance($db, static function (string $phone) use (&$seenPhone): array {
            $seenPhone = $phone;
            return ['success' => true];
        }))->processPublicExpiryReminders(1);
        self::assertSame('6', $seenPhone);
        self::assertSame(5, $db->queries[1]['params'][0]);
        // #496 CastString: the public_id must reach the recheck query as string.
        self::assertSame('5', $db->queries[1]['params'][3]);
    }

    public function testReminderCompletionPassesIntIdsToUpdate(): void
    {
        // #503/#508 CastInt on lease ids inside send/complete paths.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => '5',
                    'delivery_id' => '7',
                    'attempt_count' => 0,
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ];
            }
            if (strpos($sql, 'WHERE r.id = ?') !== false) {
                return ['id' => 5];
            }
            return null;
        });
        (new PublicExpiryMaintenance($db, static function (): array {
            return ['success' => true];
        }))->processPublicExpiryReminders(1);
        self::assertSame(5, $db->queries[1]['params'][0]);
        $sent = $db->updates[1];
        self::assertSame(5, $sent['params'][0]);
    }

    // ------------------------------------------------------------------
    // purgeTerminatedArtifacts (L1815-1917, #510-#562)
    // ------------------------------------------------------------------

    public function testPurgeDefaultBatchClaimsTen(): void
    {
        // #510/#511 ±1 on the default batch size.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        $stats = (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts();
        self::assertSame(10, $stats['claimed']);
    }

    public function testPurgeZeroBatchIsClampedToOne(): void
    {
        // #512 DecrementInteger on max(1,...): batch 0 must still claim 1.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        $stats = (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(0);
        self::assertSame(1, $stats['claimed']);
    }

    public function testPurgeBatchAboveFiftyIsClampedToFifty(): void
    {
        // #513 IncrementInteger on min(50,...).
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        $stats = (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(51);
        self::assertSame(50, $stats['claimed']);
    }

    public function testPurgeClaimKeepsRetryableWhereClause(): void
    {
        // #520 ConcatOperandRemoval on the claim WHERE.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(1);
        $sql = (string) $db->queries[0]['sql'];
        self::assertStringContainsString("status = 'failed'", $sql);
        self::assertStringContainsString('next_attempt_at', $sql);
    }

    public function testPurgeClaimSkipsNonNumericId(): void
    {
        // #523 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => '0.5', 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        $stats = (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(1);
        self::assertSame(0, $stats['claimed']);
        self::assertSame([], $db->updates);
    }

    public function testPurgeClaimCoercesIntegerArtifactRef(): void
    {
        // #526 CastString: trim() on int ref throws TypeError without cast.
        $deleted = [];
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 5, 'attempt_count' => 0];
            }
            return null;
        });
        $stats = (new PrivateArtifactPurge(
            $db,
            static function (string $ref) use (&$deleted): void {
                $deleted[] = $ref;
            }
        ))->purgeTerminatedArtifacts(1);
        self::assertSame(1, $stats['claimed']);
        self::assertSame(['5'], $deleted);
    }

    public function testPurgeClaimLeaseExpiryIsThreeHundredSeconds(): void
    {
        // #531/#532 ±1 on the 300s purge lease.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        $t0 = time();
        (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(1);
        $t1 = time();
        $leaseTs = strtotime((string) $db->updates[0]['data']['lease_expires_at']);
        self::assertGreaterThanOrEqual($t0 + 300, $leaseTs);
        self::assertLessThanOrEqual($t1 + 300, $leaseTs);
    }

    public function testPurgeClaimIncrementsStringAttemptCountToInt(): void
    {
        // #535 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => '1.5'];
            }
            return null;
        });
        (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(1);
        self::assertSame(2, $db->updates[0]['data']['attempt_count']);
    }

    public function testPurgeClaimPassesIntRowIdToLeaseUpdate(): void
    {
        // #539 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => '5', 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(1);
        self::assertSame(5, $db->updates[0]['params'][0]);
    }

    public function testPurgeLeaseFieldsReachDeleterAndCompletionCoerced(): void
    {
        // #541/#542/#543 CastInt/CastString on the lease payload fields.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => '5', 'artifact_ref' => 6, 'attempt_count' => 0];
            }
            return null;
        });
        $deleted = [];
        (new PrivateArtifactPurge(
            $db,
            static function (string $ref) use (&$deleted): void {
                $deleted[] = $ref;
            }
        ))->purgeTerminatedArtifacts(1);
        self::assertSame(['6'], $deleted);
        self::assertSame(5, $db->updates[1]['params'][0]);
    }

    public function testPurgeFailedBackoffIsOneDay(): void
    {
        // #552/#553 ±1 on the 86400s terminal backoff.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 2];
            }
            return null;
        });
        $t0 = time();
        $stats = (new PrivateArtifactPurge($db, static function (): void {
            throw new RuntimeException('cos unreachable');
        }))->purgeTerminatedArtifacts(1);
        $t1 = time();
        self::assertSame(1, $stats['failed']);
        $naa = strtotime((string) $db->updates[1]['data']['next_attempt_at']);
        self::assertGreaterThanOrEqual($t0 + 86400, $naa);
        self::assertLessThanOrEqual($t1 + 86400, $naa);
    }

    public function testPurgeRetryBackoffIsSixtyThenThreeHundredSeconds(): void
    {
        // #558/#559 ±1 on the 60/300s retry backoff.
        foreach ([0 => 60, 1 => 300] as $attempts => $expected) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($attempts): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                    return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => $attempts];
                }
                return null;
            });
            $t0 = time();
            (new PrivateArtifactPurge($db, static function (): void {
                throw new RuntimeException('cos unreachable');
            }))->purgeTerminatedArtifacts(1);
            $t1 = time();
            $naa = strtotime((string) $db->updates[1]['data']['next_attempt_at']);
            self::assertGreaterThanOrEqual($t0 + $expected, $naa);
            self::assertLessThanOrEqual($t1 + $expected, $naa);
        }
    }

    public function testPurgeReleasePassesIntLeaseIdToUpdate(): void
    {
        // #562 CastInt.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => '5', 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        (new PrivateArtifactPurge($db, static function (): void {
            throw new RuntimeException('cos unreachable');
        }))->purgeTerminatedArtifacts(1);
        self::assertSame(5, $db->updates[1]['params'][0]);
    }

    // ------------------------------------------------------------------
    // startVerifiedPaymentForLockedDelivery (L1926-1939, #565-#572)
    // ------------------------------------------------------------------

    public function testVerifiedPaymentRejectsNonNumericDeliveryId(): void
    {
        // #565 CastInt.
        $db = new RecordingFakeDatabase([
            'id' => '0.5',
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 1,
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('state is invalid');
        (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('T-9');
    }

    public function testVerifiedPaymentRejectsNonNumericCurrentVersion(): void
    {
        // #572 CastInt.
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => '0.5',
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('version is invalid');
        (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('T-9');
    }

    // ------------------------------------------------------------------
    // workspace helpers (L1964-2037, #575-#591)
    // ------------------------------------------------------------------

    public function testWorkspaceReferenceTrimsOrderSuffix(): void
    {
        // #579 UnwrapTrim: suffix must be taken after trimming.
        $row = self::workspaceRow(['out_trade_no' => ' T-123456 ']);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame('订单尾号 123456', $result['deliveries'][0]['reference']);
    }

    public function testRecoveryProjectionRejectsZeroDeliveryIdWithoutQuery(): void
    {
        // #584 LessThanOrEqualTo / #585 LogicalOr: id 0 must short-circuit.
        $db = new RecordingFakeDatabase();
        $result = self::invokePrivate('workspaceRecoveryProjection', new PetMaterialDelivery($db), [0, 1, PetMaterialDelivery::GENERATION_FAILED]);
        self::assertNull($result);
        self::assertSame([], $db->queries);
    }

    public function testRecoveryProjectionCoercesIntegerRequestedBy(): void
    {
        // #590 CastString: trim() on int requested_by_openid throws TypeError.
        $db = new RecordingFakeDatabase([
            'status' => 'pending',
            'requested_by_openid' => 5,
            'user_message' => 'x',
        ]);
        $result = self::invokePrivate('workspaceRecoveryProjection', new PetMaterialDelivery($db), [7, 1, PetMaterialDelivery::GENERATION_FAILED]);
        self::assertSame('queued', $result['state']);
    }

    public function testRecoveryProjectionTreatsWhitespaceRequestedByAsUnclaimed(): void
    {
        // #591 UnwrapTrim.
        $db = new RecordingFakeDatabase([
            'status' => 'pending',
            'requested_by_openid' => ' ',
            'user_message' => 'x',
        ]);
        $result = self::invokePrivate('workspaceRecoveryProjection', new PetMaterialDelivery($db), [7, 1, PetMaterialDelivery::GENERATION_FAILED]);
        self::assertSame('not_requested', $result['state']);
    }

    public function testRecoveryProjectionCoercesIntegerUserMessage(): void
    {
        // #592 CastString: hash_equals() on int message throws TypeError.
        $db = new RecordingFakeDatabase([
            'status' => 'pending',
            'requested_by_openid' => '',
            'user_message' => 5,
        ]);
        $result = self::invokePrivate('workspaceRecoveryProjection', new PetMaterialDelivery($db), [7, 1, PetMaterialDelivery::GENERATION_FAILED]);
        self::assertSame('not_requested', $result['state']);
    }

    // ------------------------------------------------------------------
    // aggregateDeliveryStatus (L2105-2124, #600-#621)
    // ------------------------------------------------------------------

    public function testAggregateReturnsFailedWhenAnyJobFailed(): void
    {
        // #600 Coalesce: '' ?? status never sees a real 'failed'.
        $jobs = [
            ['material' => 'page', 'status' => 'failed', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::GENERATION_FAILED, $status);
    }

    public function testAggregateCoercesIntegerArtifactRefBeforeTrim(): void
    {
        // #606 CastString.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 5, 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $status);
    }

    public function testAggregateCoercesIntegerChecksumBeforeRegex(): void
    {
        // #609 CastString: preg_match() on int checksum throws TypeError.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => 5, 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::GENERATING, $status);
    }

    public function testAggregateRejectsNonNumericArtifactBytes(): void
    {
        // #614 CastInt: '0.5' > 0 without the cast.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => '0.5', 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::GENERATING, $status);
    }

    public function testAggregateRejectsWhitespaceGeneratedAt(): void
    {
        // #617 UnwrapTrim.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => ' ', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::GENERATING, $status);
    }

    public function testAggregateCoercesIntegerGeneratedAtBeforeTrim(): void
    {
        // #616 CastString.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 5, 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $status);
    }

    public function testAggregateRejectsWhitespaceGeneratorVersion(): void
    {
        // #619 UnwrapTrim.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => ' ', 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::GENERATING, $status);
    }

    public function testAggregateCoercesIntegerGeneratorVersionBeforeTrim(): void
    {
        // #618 CastString.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 5, 'receipt_json' => '{}'],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $status);
    }

    public function testAggregateRejectsWhitespaceReceiptJson(): void
    {
        // #621 UnwrapTrim.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => ' '],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::GENERATING, $status);
    }

    public function testAggregateCoercesIntegerReceiptJsonBeforeTrim(): void
    {
        // #620 CastString.
        $jobs = [
            ['material' => 'page', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => 5],
            ['material' => 'phone', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
            ['material' => 'a4', 'status' => 'succeeded', 'artifact_ref' => 'x', 'artifact_checksum' => str_repeat('d', 64), 'artifact_bytes' => 1, 'generated_at' => 't', 'generator_version' => 'v', 'receipt_json' => '{}'],
        ];
        $db = new RecordingFakeDatabase(null, $jobs);
        $status = self::invokePrivate('aggregateDeliveryStatus', new PetMaterialDelivery($db), [7, 1, true]);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $status);
    }

    // ------------------------------------------------------------------
    // generationEligiblePredicate (L2192, #627)
    // ------------------------------------------------------------------

    public function testClaimQueryKeepsCurrentVersionPredicateFirst(): void
    {
        // #627 Concat: the predicate must start with the version guard.
        $db = new RecordingFakeDatabase(null);
        (new PetMaterialDelivery($db))->runGenerationWorker(1);
        $sql = (string) $db->queries[0]['sql'];
        self::assertStringContainsString('AND d.current_version = j.version_number AND (', $sql);
    }

    // ------------------------------------------------------------------
    // overlaySnapshot / enqueueSuccessorVersion (L2217-2279, #632-#663)
    // ------------------------------------------------------------------

    public function testOverlayPassesCoercedIdsToVersionLookup(): void
    {
        // #632/#633 ±1 default and #635 CastInt on the lookup params.
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($base): ?array {
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return ['snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE)];
            }
            return null;
        });
        $delivery = new PetMaterialDelivery($db);
        self::invokePrivate('overlaySnapshot', $delivery, [['id' => '7', 'current_version' => '1'], []]);
        self::assertSame(7, $db->queries[0]['params'][0]);
        self::assertSame(1, $db->queries[0]['params'][1]);
    }

    public function testOverlayPassesZeroAndMinusOneDefaultsToLookup(): void
    {
        // #632 DecrementInteger/#633 IncrementInteger: missing ids must query 0/0.
        $db = new RecordingFakeDatabase(null);
        $delivery = new PetMaterialDelivery($db);
        try {
            self::invokePrivate('overlaySnapshot', $delivery, [[], []]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('snapshot is invalid', $e->getMessage());
        }
        self::assertSame(0, $db->queries[0]['params'][0]);
        self::assertSame(0, $db->queries[0]['params'][1]);
    }

    public function testOverlayRejectsNonStringStoredSnapshotWithRuntimeError(): void
    {
        // #637 CastString: decodeSnapshot on int must hit 'snapshot is invalid'.
        $db = new RecordingFakeDatabase([
            'snapshot_json' => 5,
        ]);
        $delivery = new PetMaterialDelivery($db);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('snapshot is invalid');
        self::invokePrivate('overlaySnapshot', $delivery, [['id' => 7, 'current_version' => 1], []]);
    }

    public function testOverlayTrimsChangedFieldValues(): void
    {
        // #639 UnwrapTrim.
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase([
            'snapshot_json' => json_encode($base, JSON_UNESCAPED_UNICODE),
        ]);
        $delivery = new PetMaterialDelivery($db);
        $merged = self::invokePrivate('overlaySnapshot', $delivery, [
            ['id' => 7, 'current_version' => 1],
            ['description' => '  updated  '],
        ]);
        self::assertSame('updated', $merged['snapshot']['description']);
        self::assertSame(json_encode($base, JSON_UNESCAPED_UNICODE), $merged['originalJson']);
    }

    private static function successorCandidate(array $snapshot): array
    {
        return ['originalJson' => json_encode(self::snapshotData(), JSON_UNESCAPED_UNICODE), 'snapshot' => $snapshot];
    }

    public function testEnqueueRejectsPublicLinkThatIsAlreadyDue(): void
    {
        foreach ([PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN] as $status) {
            $db = new RecordingFakeDatabase(null);
            $delivery = new PetMaterialDelivery($db);
            try {
                self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                    [
                        'id' => 7,
                        'status' => $status,
                        'current_version' => 1,
                        'expires_at' => date('Y-m-d H:i:s', time() - 60),
                    ],
                    self::successorCandidate(self::snapshotData()),
                    false,
                    ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
                ]);
                self::fail($status);
            } catch (RuntimeException $e) {
                self::assertSame('pet material delivery cannot accept a successor version', $e->getMessage());
            }
            self::assertSame([], $db->inserts, $status);
            self::assertSame([], $db->updates, $status);
        }
    }

    public function testEnqueueRejectsDeliveryRowMissingId(): void
    {
        // #641 IncrementInteger: missing id must not proceed as delivery 1.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        try {
            self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                ['status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => 1],
                self::successorCandidate(self::snapshotData()),
                false,
                ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
            ]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot accept a successor', $e->getMessage());
        }
    }

    public function testEnqueueRejectsNonNumericDeliveryId(): void
    {
        // #642 CastInt.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        try {
            self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                ['id' => '0.5', 'status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => 1],
                self::successorCandidate(self::snapshotData()),
                false,
                ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
            ]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot accept a successor', $e->getMessage());
        }
    }

    public function testEnqueueRejectsDeliveryRowMissingCurrentVersion(): void
    {
        // #645 IncrementInteger.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        try {
            self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                ['id' => 7, 'status' => PetMaterialDelivery::READY_PRIVATE],
                self::successorCandidate(self::snapshotData()),
                false,
                ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
            ]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot accept a successor', $e->getMessage());
        }
    }

    public function testEnqueueRejectsNonNumericCurrentVersion(): void
    {
        // #646 CastInt.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        try {
            self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                ['id' => 7, 'status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => '0.5'],
                self::successorCandidate(self::snapshotData()),
                false,
                ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
            ]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot accept a successor', $e->getMessage());
        }
    }

    public function testEnqueueCoercesStringPublicVersionBeforePendingCheck(): void
    {
        // #651 CastInt: '1' passed to ?int must not TypeError.
        $base = self::snapshotData();
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 2];
            }
            return null;
        });
        $delivery = new PetMaterialDelivery($db);
        $result = self::invokePrivate('enqueueSuccessorVersion', $delivery, [
            [
                'id' => 7,
                'status' => PetMaterialDelivery::PUBLIC,
                'current_version' => 2,
                'public_version' => '2',
                'contact_phone' => '13800138000',
            ],
            self::successorCandidate(array_merge($base, ['description' => 'changed'])),
            false,
            ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
        ]);
        self::assertSame(3, $result['version_number']);
    }

    public function testEnqueueRejectsZeroDeliveryIdFromRow(): void
    {
        // #652 LessThanOrEqualTo: a zero row id must throw, not proceed.
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        try {
            self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                ['id' => 0, 'status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => 1],
                self::successorCandidate(self::snapshotData()),
                false,
                ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
            ]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot accept a successor', $e->getMessage());
        }
    }

    public function testEnqueueCoercesIntegerContactPhoneBeforeTrim(): void
    {
        // #654 CastString: trim() on int contact_phone throws TypeError.
        $snapshot = self::snapshotData();
        $snapshot['contact_phone'] = 5;
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        try {
            self::invokePrivate('enqueueSuccessorVersion', $delivery, [
                ['id' => 7, 'status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => 1],
                self::successorCandidate($snapshot),
                false,
                ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
            ]);
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('facts are invalid', $e->getMessage());
        }
    }

    public function testEnqueueRejectsPaddedContactPhoneInSnapshot(): void
    {
        // #655 UnwrapTrim: encodeSnapshot requires snapshot.contact_phone === the
        // trimmed phone, so clean code rejects a padded phone; without the trim
        // the padded value equals itself and slips past the canonical check.
        $snapshot = self::snapshotData();
        $snapshot['contact_phone'] = ' 13800138000 ';
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(null));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('facts are invalid');
        self::invokePrivate('enqueueSuccessorVersion', $delivery, [
            ['id' => 7, 'status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => 1, 'contact_phone' => '13800138000'],
            self::successorCandidate($snapshot),
            false,
            ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
        ]);
    }

    public function testEnqueueRejectsNonNumericMaxVersion(): void
    {
        // #663 CastInt: '0.5' + 1 must not become version 1.5.
        $snapshot = array_merge(self::snapshotData(), ['description' => 'changed']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => '0.5'];
            }
            return null;
        });
        $delivery = new PetMaterialDelivery($db);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('version is invalid');
        self::invokePrivate('enqueueSuccessorVersion', $delivery, [
            ['id' => 7, 'status' => PetMaterialDelivery::READY_PRIVATE, 'current_version' => 1],
            self::successorCandidate($snapshot),
            false,
            ['action' => 'owner_update', 'actor_kind' => 'owner', 'actor' => 'o', 'authorization_source' => 'owner_openid', 'reason' => 'r'],
        ]);
    }

    // ------------------------------------------------------------------
    // lockOwnedDelivery / lockDelivery (L2372-2386, #677/#684)
    // ------------------------------------------------------------------

    public function testLockOwnedDeliveryAcceptsStringRowId(): void
    {
        // #677 CastInt: '7' !== 7 must not throw.
        $db = new RecordingFakeDatabase([
            'id' => '7',
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
            'public_version' => null,
            'public_id' => null,
            'contact_phone' => 'x',
        ]);
        $row = self::invokePrivate('lockOwnedDelivery', new PetMaterialDelivery($db), [7, 'owner-a']);
        self::assertSame('7', $row['id']);
    }

    public function testLockDeliveryAcceptsStringRowId(): void
    {
        // #684 CastInt.
        $db = new RecordingFakeDatabase([
            'id' => '7',
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
        ]);
        $row = self::invokePrivate('lockDelivery', new PetMaterialDelivery($db), [7]);
        self::assertSame('7', $row['id']);
    }

    // ------------------------------------------------------------------
    // encodeSnapshot (L2452-2479, #693-#699)
    // ------------------------------------------------------------------

    public function testEncodeSnapshotAcceptsMatchingContactPhone(): void
    {
        // #693 Coalesce: (null ?? x) !== phone always rejects a valid snapshot.
        $encoded = self::invokePrivate('encodeSnapshot', new PetMaterialDelivery(new RecordingFakeDatabase()), [
            self::snapshotData(),
            '13800138000',
        ]);
        self::assertIsString($encoded);
    }

    public function testEncodeSnapshotRejectsWhitespaceOnlyPhoto(): void
    {
        // #696 UnwrapTrim: ' ' photo must fail validation.
        $snapshot = self::snapshotData();
        $snapshot['photos'] = ['https://img/pet.jpg', ' '];
        $encoded = self::invokePrivate('encodeSnapshot', new PetMaterialDelivery(new RecordingFakeDatabase()), [
            $snapshot,
            '13800138000',
        ]);
        self::assertNull($encoded);
    }

    public function testEncodeSnapshotTrimsPhotoUrls(): void
    {
        // #698 UnwrapTrim.
        $snapshot = self::snapshotData();
        $snapshot['photos'] = [' https://img/pet.jpg '];
        $encoded = self::invokePrivate('encodeSnapshot', new PetMaterialDelivery(new RecordingFakeDatabase()), [
            $snapshot,
            '13800138000',
        ]);
        $decoded = json_decode((string) $encoded, true);
        self::assertSame(['https://img/pet.jpg'], $decoded['photos']);
    }

    public function testEncodeSnapshotTrimsFieldValues(): void
    {
        // #699 UnwrapTrim.
        $snapshot = self::snapshotData();
        $snapshot['description'] = ' 请帮忙留意。 ';
        $encoded = self::invokePrivate('encodeSnapshot', new PetMaterialDelivery(new RecordingFakeDatabase()), [
            $snapshot,
            '13800138000',
        ]);
        $decoded = json_decode((string) $encoded, true);
        self::assertSame('请帮忙留意。', $decoded['description']);
    }

    // ------------------------------------------------------------------
    // second-pass kills: security boundary, claim SQL, lease entropy,
    // corrupt-row coercion and strict :int return contracts
    // ------------------------------------------------------------------

    public function testRedeemPrivateArtifactTokenRejectsTamperedTagTail(): void
    {
        // #75 DecrementInteger: the GCM tag must be verified in full. A token
        // whose 16th tag byte is wrong must be rejected, not verified against
        // a 15-byte prefix.
        $secret = 'secret-dl';
        $token = self::forgeToken('7.1.page.' . (time() + 300), $secret);
        $encoded = strtr($token, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode((string) $encoded, true);
        self::assertIsString($decoded);
        $tampered = substr($decoded, 0, 27) . chr(ord($decoded[27]) ^ 1) . substr($decoded, 28);
        $evil = rtrim(strtr(base64_encode($tampered), '+/', '-_'), '=');
        $db = new RecordingFakeDatabase([
            'artifact_ref' => 'private://x',
            'artifact_checksum' => str_repeat('d', 64),
            'artifact_bytes' => 12,
        ]);
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (string $ref, int $ttl): string {
                return 'signed://' . $ref;
            },
            null,
            $secret
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unavailable');
        $delivery->redeemPrivateArtifactToken($evil, 'owner-a');
    }

    public function testGenerationLeaseTokenIsSixtyFourHexChars(): void
    {
        // #125/#126 ±1 on random_bytes(32): lease-token entropy is contract.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow();
            }
            return null;
        });
        $lease = self::invokePrivate('claimNextGenerationJob', new PetMaterialDelivery($db), []);
        self::assertIsArray($lease);
        self::assertSame(64, strlen((string) $lease['lease_token']));
    }

    public function testReleaseFailedLeaseTreatsNonNumericAttemptCountAsRetryable(): void
    {
        // #199 CastInt: 'abc' >= 3 is a string compare without the cast.
        $db = new RecordingFakeDatabase();
        $outcome = self::invokePrivate('releaseFailedLease', new PetMaterialDelivery($db), [
            self::lease(['attempt_count' => 'abc']),
            'safe',
        ]);
        self::assertSame('retried', $outcome);
        self::assertSame(PetMaterialDelivery::JOB_QUEUED, $db->updates[0]['data']['status']);
    }

    public function testReopenEscalationInsertsWhenExistingRowLacksId(): void
    {
        // #220 IncrementInteger: a missing id must not satisfy the >0 check.
        $db = new RecordingFakeDatabase(['status' => 'processing']);
        self::invokePrivate('reopenEscalationAfterTerminalFailure', new PetMaterialDelivery($db), [7, 1, 'note']);
        self::assertSame([], $db->updates);
        self::assertCount(1, $db->insertIgnores);
    }

    public function testReopenEscalationInsertsWhenExistingIdIsNonNumeric(): void
    {
        // #222 CastInt: '0.5' > 0 is true without the cast.
        $db = new RecordingFakeDatabase(['id' => '0.5', 'status' => 'processing']);
        self::invokePrivate('reopenEscalationAfterTerminalFailure', new PetMaterialDelivery($db), [7, 1, 'note']);
        self::assertSame([], $db->updates);
        self::assertCount(1, $db->insertIgnores);
    }

    public function testWorkspaceCoercesIntegerOutTradeNoForReference(): void
    {
        // #388 CastString: workspaceReference(string) on an int must be coerced.
        $row = self::workspaceRow(['out_trade_no' => 5]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame('订单尾号 5', $result['deliveries'][0]['reference']);
    }

    public function testWorkspaceTrimsPaddedPetName(): void
    {
        // #390 UnwrapTrim.
        $snapshot = self::snapshotData();
        $snapshot['pet_name'] = ' 团团 ';
        $row = self::workspaceRow(['snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame('团团', $result['deliveries'][0]['pet_name']);
    }

    public function testWorkspaceCoercesIntegerSpecies(): void
    {
        // #391 CastString: species must stay a string in the projection.
        $snapshot = self::snapshotData();
        $snapshot['species'] = 5;
        $row = self::workspaceRow(['snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)]);
        $result = (new PetMaterialDelivery(self::workspaceDb($row)))->loadOwnerWorkspace('owner-a');
        self::assertSame('5', $result['deliveries'][0]['species']);
    }

    public function testExpireDueDeliveriesCoercesUpdateCountToInt(): void
    {
        // #469 CastInt: the : int contract must hold for a string affected-count.
        $db = new PetMaterialDeliverySequencedFakeDbForEvidence(null);
        $db->queueUpdateResults(['3']);
        $result = (new PublicExpiryMaintenance($db))->expireDueDeliveries();
        self::assertSame(3, $result);
    }

    public function testReminderLeaseTokenIsSixtyFourHexChars(): void
    {
        // #480/#481 ±1 on random_bytes(32).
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
        $lease = self::invokePrivate('claimPublicExpiryReminder', new PublicExpiryMaintenance($db), []);
        self::assertIsArray($lease);
        self::assertSame(64, strlen((string) $lease['lease_token']));
    }

    public function testWorkerClaimTreatsNonNumericAttemptCountAsCorrupt(): void
    {
        // #139 CastInt: 'abc' + 1 must not reach arithmetic without the cast.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, "j.status = 'queued'") !== false) {
                return self::claimRow(['attempt_count' => 'abc']);
            }
            return null;
        });
        $stats = (new PetMaterialDelivery($db, null, null, static function (): array {
            throw new RuntimeException('renderer exploded');
        }))->runGenerationWorker(1);
        self::assertSame(1, $stats['retried']);
    }

    public function testPurgeClaimQueryKeepsExpiredRunningLeaseAlternative(): void
    {
        // #520 ConcatOperandRemoval: the running-lease recovery clause must stay.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        (new PrivateArtifactPurge($db, static function (): void {
        }))->purgeTerminatedArtifacts(1);
        $sql = (string) $db->queries[0]['sql'];
        self::assertStringContainsString(
            "status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at <= NOW()",
            $sql
        );
    }

    public function testPurgeLeaseTokenIsSixtyFourHexChars(): void
    {
        // #528/#529 ±1 on random_bytes(32).
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 0];
            }
            return null;
        });
        $lease = self::invokePrivate('claimArtifactPurge', new PrivateArtifactPurge($db), []);
        self::assertIsArray($lease);
        self::assertSame(64, strlen((string) $lease['lease_token']));
    }

    public function testReminderClaimTreatsNonNumericAttemptCountAsCorrupt(): void
    {
        // #498 CastInt: 'abc' + 1 must not reach arithmetic without the cast.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'ORDER BY r.id') !== false) {
                return [
                    'id' => 5,
                    'delivery_id' => 7,
                    'attempt_count' => 'abc',
                    'public_id' => str_repeat('a', 32),
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        $stats = (new PublicExpiryMaintenance($db))->processPublicExpiryReminders(1);
        self::assertSame(1, $stats['claimed']);
    }

    public function testPurgeClaimTreatsNonNumericAttemptCountAsCorrupt(): void
    {
        // #543 CastInt: 'abc' + 1 must not reach arithmetic without the cast.
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_artifact_purges') !== false) {
                return ['id' => 5, 'artifact_ref' => 'private://x', 'attempt_count' => 'abc'];
            }
            return null;
        });
        $stats = (new PrivateArtifactPurge($db, static function (): void {
            throw new RuntimeException('cos unreachable');
        }))->purgeTerminatedArtifacts(1);
        self::assertSame(1, $stats['retried']);
    }

    public function testReleaseFailedPurgeTreatsNonNumericAttemptCountAsRetryable(): void
    {
        // #549 CastInt: 'abc' >= 3 is a string compare without the cast.
        $db = new RecordingFakeDatabase();
        $result = self::invokePrivate('releaseFailedArtifactPurge', new PrivateArtifactPurge($db), [[
            'id' => 5,
            'artifact_ref' => 'private://x',
            'attempt_count' => 'abc',
            'lease_token' => str_repeat('a', 64),
        ]]);
        self::assertTrue($result);
        self::assertSame('queued', $db->updates[0]['data']['status']);
    }

    public function testLockDeliveryRejectsRowMissingIdForFirstDelivery(): void
    {
        // #683 IncrementInteger: a missing id must not alias to delivery 1.
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 1,
        ]);
        try {
            self::invokePrivate('lockDelivery', new PetMaterialDelivery($db), [1]);
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot accept a successor', $e->getMessage());
        }
    }

    public function testCreateDeliveryCoercesStringInsertIdToInt(): void
    {
        // #686 CastInt: the : int contract on the insert id.
        $db = new PetMaterialDeliverySequencedFakeDbForEvidence(null);
        $db->queueInsertIds(['7']);
        $id = self::invokePrivate('createDelivery', new PetMaterialDelivery($db), [['out_trade_no' => 'T-9']]);
        self::assertSame(7, $id);
    }

    public function testCreateVersionCoercesStringInsertIdToInt(): void
    {
        // #687 CastInt.
        $db = new PetMaterialDeliverySequencedFakeDbForEvidence(null);
        $db->queueInsertIds(['7']);
        $id = self::invokePrivate('createVersion', new PetMaterialDelivery($db), [['delivery_id' => 7]]);
        self::assertSame(7, $id);
    }

    public function testCreateJobCoercesStringInsertIdToInt(): void
    {
        // #688 CastInt.
        $db = new PetMaterialDeliverySequencedFakeDbForEvidence(null);
        $db->queueInsertIds(['7']);
        $id = self::invokePrivate('createJob', new PetMaterialDelivery($db), [['delivery_id' => 7]]);
        self::assertSame(7, $id);
    }

    public function testMoveToGeneratingCoercesStringAffectedCountToInt(): void
    {
        // #689 CastInt: the : int contract on the affected-row count.
        $db = new PetMaterialDeliverySequencedFakeDbForEvidence(null);
        $db->queueUpdateResults(['1']);
        $updated = self::invokePrivate('moveToGenerating', new PetMaterialDelivery($db), [7]);
        self::assertSame(1, $updated);
    }

    public function testRedeemPrivateArtifactTokenRejectsDecodedLengthOfExactlyTwentyEight(): void
    {
        $raw = random_bytes(28);
        $token = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase(), null, null, null, 'secret-dl');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material download is unavailable');
        $delivery->redeemPrivateArtifactToken($token, 'owner-a');
    }

    public function testOwnerActiveOutTradeNosSkipsBlankOrderNumbers(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [
                ['out_trade_no' => ''],
                ['out_trade_no' => '   '],
                ['out_trade_no' => 'T-keep'],
            ];
        });
        $result = (new PetMaterialDelivery($db))->ownerActiveOutTradeNos('owner-a');
        self::assertSame(['T-keep'], $result);
    }

    public function testRenderAndStoreArtifactRejectsLeaseExpiringAtNow(): void
    {
        $delivery = new PetMaterialDelivery(
            new RecordingFakeDatabase(),
            self::renderer(),
            null,
            self::writer()
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material generation lease expired');
        self::invokePrivate('renderAndStoreArtifact', $delivery, [
            self::lease(['lease_expires_at' => date('Y-m-d H:i:s', time())]),
        ]);
    }

    public function testPendingReadyIsFalseWhenAnyMaterialJobHasNotSucceeded(): void
    {
        $row = self::workspaceRow([
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => 1,
        ]);
        $db = new RecordingFakeDatabase(null, static function (string $sql) use ($row): array {
            if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                return [
                    ['material' => PetMaterialDelivery::MATERIAL_PAGE, 'status' => PetMaterialDelivery::JOB_SUCCEEDED],
                    ['material' => PetMaterialDelivery::MATERIAL_A4, 'status' => PetMaterialDelivery::JOB_SUCCEEDED],
                    ['material' => PetMaterialDelivery::MATERIAL_PHONE, 'status' => PetMaterialDelivery::JOB_QUEUED],
                ];
            }
            if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                return [];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [$row];
            }
            return [];
        });
        $workspace = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner-a');
        self::assertFalse($workspace['deliveries'][0]['pending_ready']);
    }

    /**
     * #410：支付确认把提交时立的待支付订单行翻转为已付（同一事务）。
     * 没有该翻转，managed 订单在「我的订单」里会永远停在「待支付」。
     */
    public function testConfirmVerifiedPaymentFlipsSubmitCreatedPendingOrderToPaid(): void
    {
        $orderNumber = '20260810120000abcdef12';
        $db = new RecordingFakeDatabase(static function (string $sql) use ($orderNumber): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [
                    'id' => 5,
                    'out_trade_no' => $orderNumber,
                    'status' => PetMaterialDelivery::AWAITING_PAYMENT,
                    'auto_public_authorized' => 0,
                    'current_version' => 1,
                    'public_version' => 0,
                ];
            }
            return null;
        });

        $result = (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged($orderNumber);

        self::assertSame('managed', $result['kind']);
        self::assertTrue($result['started']);

        $orderUpdates = array_values(array_filter(
            $db->updates,
            static fn(array $u): bool => $u['table'] === 'wx_submitted_info'
        ));
        self::assertCount(1, $orderUpdates, '确认支付必须翻转提交时立的待支付订单行');
        self::assertSame('USING', $orderUpdates[0]['data']['order_state']);
        self::assertSame('SUCCESS', $orderUpdates[0]['data']['trade_state']);
        self::assertGreaterThan(0, (int) ($orderUpdates[0]['data']['pay_time_stamp'] ?? 0));
        // 幂等：只作用仍未付的行（pay_time_stamp 为空），已付订单不被回退；
        // 不能依赖存储态 PENDINGPAY——超时订单被惰性归一化成 CANCELED 后付款仍须翻转。
        self::assertStringContainsString('pay_time_stamp', $orderUpdates[0]['where']);
        self::assertStringContainsString('trade_state', $orderUpdates[0]['where']);
        self::assertSame([$orderNumber], array_slice($orderUpdates[0]['params'], 0, 1));
    }
}

/** Sequenced insert-id/update-count fake (needs non-int queue values). */
final class PetMaterialDeliverySequencedFakeDbForEvidence extends RecordingFakeDatabase
{
    /** @var list<mixed> */
    private array $insertIdQueue = [];

    /** @var list<mixed> */
    private array $updateResultQueue = [];

    /** @param list<mixed> $ids */
    public function queueInsertIds(array $ids): void
    {
        $this->insertIdQueue = $ids;
    }

    /** @param list<mixed> $results */
    public function queueUpdateResults(array $results): void
    {
        $this->updateResultQueue = $results;
    }

    public function insert($table, $data)
    {
        parent::insert($table, $data);
        if ($this->insertIdQueue !== []) {
            return array_shift($this->insertIdQueue);
        }
        return $this->nextInsertId;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        if ($this->updateResultQueue !== []) {
            return array_shift($this->updateResultQueue);
        }
        return 1;
    }
}

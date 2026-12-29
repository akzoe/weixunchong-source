<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';

final class PetMaterialPublicLifecycleContractTest extends TestCase
{
    public function testOwnerPublicationCreatesOpaqueIdentifierAndVersionBoundExpiry(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 71,
            'status' => PetMaterialDelivery::READY_PRIVATE,
            'current_version' => 2,
            'public_version' => null,
        ]);
        $delivery = new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret');

        $result = $delivery->publishForOwner(71, 2, 'openid-owner', true);

        self::assertSame(PetMaterialDelivery::PUBLIC, $result['status']);
        self::assertTrue($result['published']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['public_id']);
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::PUBLIC, $db->updates[0]['data']['status']);
        self::assertSame(2, $db->updates[0]['data']['public_version']);
        self::assertSame(1, $db->updates[0]['data']['public_contact_enabled']);
        self::assertArrayHasKey('expires_at', $db->updates[0]['data']);
        self::assertStringContainsString('owner_openid = ?', $db->updates[0]['where']);
        self::assertStringContainsString('current_version = ?', $db->updates[0]['where']);
        self::assertStringContainsString('COUNT(*) FROM wx_pet_delivery_jobs', $db->updates[0]['where']);
        self::assertSame([71, 'openid-owner', 2, PetMaterialDelivery::READY_PRIVATE, 71, 2], $db->updates[0]['params']);
    }

    public function testPublicProjectionFindsOnlyLiveOpaqueIdAndDoesNotExposeContactWithoutChoice(): void
    {
        $snapshot = json_encode([
            'species' => 'DOG',
            'pet_name' => '团团',
            'breed' => '金毛',
            'gender' => '公',
            'color' => '金色',
            'size' => '中型',
            'lost_date' => '2026-08-10',
            'lost_area' => '上海市 浦东新区',
            'lost_location' => '世纪公园北门',
            'photos' => ['https://img.weixunchong.com/pet.jpg'],
            'description' => '请帮忙留意。',
            'contact_name' => '王女士',
            'contact_phone' => '13800138000',
        ], JSON_UNESCAPED_UNICODE);
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::PUBLIC,
            'public_contact_enabled' => 0,
            'public_version' => 1,
            'snapshot_json' => $snapshot,
        ]);

        $projection = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32));

        self::assertSame('public', $projection['kind']);
        self::assertSame('上海市 浦东新区', $projection['region']);
        self::assertArrayNotHasKey('contact_name', $projection);
        self::assertArrayNotHasKey('contact_phone', $projection);
        self::assertArrayNotHasKey('lost_location', $projection);
        self::assertStringContainsString('d.public_id = ?', $db->queries[0]['sql']);
        self::assertStringContainsString("d.status IN ('public', 'contact_hidden', 'recovered')", $db->queries[0]['sql']);
        foreach (['out_trade_no', 'owner_openid', 'contact_phone', 'payment_intent_id'] as $private) {
            self::assertStringNotContainsString($private, explode(' FROM ', $db->queries[0]['sql'], 2)[0]);
            self::assertArrayNotHasKey($private, $projection);
        }
    }

    public function testOwnerCanHideCloseOrMarkRecoveredButOnlyReopenExplicitly(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 71,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
        ]);
        $delivery = new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret');

        self::assertSame(PetMaterialDelivery::CONTACT_HIDDEN, $delivery->hidePublicContactForOwner(71, 2, 'openid-owner')['status']);
        self::assertSame(PetMaterialDelivery::CLOSED, $delivery->closePublicForOwner(71, 2, 'openid-owner')['status']);
        self::assertSame(PetMaterialDelivery::RECOVERED, $delivery->markRecoveredForOwner(71, 2, 'openid-owner')['status']);
        self::assertSame(PetMaterialDelivery::CONTACT_HIDDEN, $db->updates[0]['data']['status']);
        self::assertSame(PetMaterialDelivery::CLOSED, $db->updates[1]['data']['status']);
        self::assertSame(PetMaterialDelivery::RECOVERED, $db->updates[2]['data']['status']);
        self::assertSame(0, $db->updates[1]['data']['public_contact_enabled']);
        self::assertSame(0, $db->updates[2]['data']['public_contact_enabled']);
        self::assertNull($db->updates[2]['data']['expires_at']);
        self::assertNull($db->updates[1]['data']['public_id']);
    }

    public function testOpaqueOwnerActionTokenCannotCarryOrderOrRecoverAStaleVersion(): void
    {
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret');
        $token = $delivery->issueWorkspacePublicActionToken(71, 2);

        self::assertNotSame('', $token);
        self::assertStringNotContainsString('20260810120000abcdef12', $token);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $token);

        $tampered = substr($token, 0, -1) . (substr($token, -1) === 'A' ? 'B' : 'A');
        $this->expectException(RuntimeException::class);
        $delivery->redeemWorkspacePublicActionToken($tampered, 'openid-owner');
    }

    public function testReopenRequiresAnExplicitOwnerActionAndCreatesANewOpaqueId(): void
    {
        $db = new RecordingFakeDatabase();
        $result = (new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret'))
            ->reopenForOwner(71, 2, 'openid-owner', false);

        self::assertSame(PetMaterialDelivery::PUBLIC, $result['status']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['public_id']);
        self::assertSame(0, $db->updates[0]['data']['public_contact_enabled']);
        self::assertStringContainsString("status IN ('closed', 'recovered', 'expired')", $db->updates[0]['where']);
        self::assertStringContainsString('COUNT(*) FROM wx_pet_delivery_jobs', $db->updates[0]['where']);
        self::assertSame([71, 'openid-owner', 2, 71, 2], $db->updates[0]['params']);
        self::assertCount(1, $db->deletes);
        self::assertSame('wx_pet_delivery_public_expiry_reminders', $db->deletes[0]['table']);
        self::assertSame('delivery_id = ?', $db->deletes[0]['where']);
        self::assertSame([71], $db->deletes[0]['params']);
    }

    public function testFailedReopenDoesNotDeleteExistingReminder(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return 0;
            }
        };
        $delivery = new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret');

        try {
            $delivery->reopenForOwner(71, 2, 'openid-owner', false);
            self::fail('reopen must reject a lost owner transition');
        } catch (RuntimeException $e) {
            self::assertSame('pet material delivery cannot be republished', $e->getMessage());
        }
        self::assertSame([], $db->deletes);
    }

    public function testRecoveredProjectionContainsOnlyResultMessageFacts(): void
    {
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::RECOVERED,
            'public_contact_enabled' => 0,
            'public_version' => 1,
            'snapshot_json' => json_encode([
                'species' => 'DOG', 'pet_name' => '团团', 'photos' => [], 'description' => 'private',
                'contact_name' => '王女士', 'contact_phone' => '13800138000',
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $projection = (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('b', 32));

        self::assertSame('recovered', $projection['kind']);
        self::assertSame('团团', $projection['pet_name']);
        foreach (['contact_name', 'contact_phone', 'photos', 'description', 'region'] as $private) {
            self::assertArrayNotHasKey($private, $projection);
        }
    }

    public function testClosedAndExpiredRecordsHaveNoPublicProjectionOrSitemapCandidate(): void
    {
        foreach ([PetMaterialDelivery::CLOSED, PetMaterialDelivery::EXPIRED] as $status) {
            $db = new RecordingFakeDatabase(['status' => $status]);
            self::assertSame(['kind' => 'not_found'], (new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a', 32)));
        }
    }

    public function testExpiryClosesARepeatedlyMissedReminderWindowWithoutWaitingForNotification(): void
    {
        $db = new RecordingFakeDatabase();

        self::assertSame(1, (new PublicExpiryMaintenance($db))->expireDueDeliveries());
        self::assertSame(PetMaterialDelivery::EXPIRED, $db->updates[0]['data']['status']);
        self::assertNull($db->updates[0]['data']['public_id']);
        self::assertStringNotContainsString('wx_pet_delivery_public_expiry_reminders', $db->updates[0]['where']);
    }

    public function testReminderChecksItsOriginalPublicCycleBeforeSending(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'SELECT r.id FROM wx_pet_delivery_public_expiry_reminders r') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_public_expiry_reminders r') !== false) {
                return [
                    'id' => 81,
                    'delivery_id' => 71,
                    'public_id' => str_repeat('a', 32),
                    'attempt_count' => 0,
                    'phone' => '13800138000',
                ];
            }
            return null;
        });
        $sent = false;
        $delivery = new PublicExpiryMaintenance(
            $db,
            static function () use (&$sent): array {
                $sent = true;
                return ['success' => true];
            }
        );

        self::assertSame(['claimed' => 1, 'sent' => 0, 'retried' => 0, 'failed' => 0], $delivery->processPublicExpiryReminders(1));
        self::assertFalse($sent);
        self::assertStringContainsString('d.public_id = ?', $db->queries[1]['sql']);
        self::assertStringContainsString('FOR UPDATE', $db->queries[1]['sql']);
        self::assertSame([], array_slice($db->updates, 1));
    }
    public function testExpiryClosesPublicPageAfterReminderAttemptWithoutDependingOnItsOutcome(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_public_expiry_reminders r') !== false) {
                    return [
                        'id' => 81,
                        'delivery_id' => 71,
                        'public_id' => str_repeat('a', 32),
                        'attempt_count' => 0,
                        'phone' => '13800138000',
                    ];
                }
                if (strpos($sql, 'FROM wx_pet_delivery_public_expiry_reminders WHERE id = ?') !== false) {
                    return ['id' => 81];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'FROM wx_pet_deliveries d') !== false) {
                    return [['id' => 71]];
                }
                return [];
            }
        );
        $sent = [];
        $delivery = new PublicExpiryMaintenance(
            $db,
            static function (string $phone) use (&$sent): array {
                $sent[] = $phone;
                return ['success' => true];
            }
        );

        self::assertSame(1, $delivery->queueDuePublicExpiryReminders());
        self::assertSame(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0], $delivery->processPublicExpiryReminders(1));
        self::assertSame(1, $delivery->expireDueDeliveries());
        self::assertSame(['13800138000'], $sent);
        self::assertSame('wx_pet_delivery_public_expiry_reminders', $db->insertIgnores[0]['table']);
        self::assertSame('sent', $db->updates[1]['data']['status']);
        self::assertSame(PetMaterialDelivery::EXPIRED, $db->updates[2]['data']['status']);
        self::assertStringNotContainsString('wx_pet_delivery_public_expiry_reminders', $db->updates[2]['where']);
    }
}

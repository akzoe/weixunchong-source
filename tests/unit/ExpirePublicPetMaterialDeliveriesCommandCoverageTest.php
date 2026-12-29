<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * ExpirePublicPetMaterialDeliveriesCommandCoverageTest — delivery:expire-public 刻画。
 *
 * 契约：
 *   - 锁被占 → `[SKIP] Another instance is running.`，exit 0；
 *   - 正常 → `[DONE] reminders_queued=N reminders_sent=N expired=N clue_contacts_cleared=N`；
 *     串联四个步骤：到期提醒入队 → 提醒发送 → 到期关闭 → 线索联系人匿名化；
 *   - 任一步异常 → `[ERROR] public delivery expiry unavailable`，exit 1。
 *
 * RecordingFakeDatabase::update 默认返回 1 → expireDueDeliveries 报 1 行关闭。
 */
final class ExpirePublicPetMaterialDeliveriesCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackCommandLock('pet_material_public_expiry');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    public function testLockContentionSkipsCleanly(): void
    {
        $this->blockCommandLock('pet_material_public_expiry');
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString('[SKIP] Another instance is running.', $display);
        self::assertSame([], $db->queries);
    }

    public function testEmptyQueuesRunAllFourSteps(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString(
            '[DONE] reminders_queued=0 reminders_sent=0 expired=1 clue_contacts_cleared=0',
            $display
        );

        // 四步契约的关键 DB 指纹：提醒队列入队查询 + 到期关闭 update + 线索匿名化查询
        $sql = implode("\n", array_map(static function (array $q): string {
            return $q['sql'];
        }, $db->queries));
        self::assertStringContainsString('wx_pet_delivery_public_expiry_reminders', $sql, '必须查提醒队列');
        self::assertStringContainsString('wx_pet_delivery_clues', $sql, '必须扫描待匿名化线索');

        $expiryUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_pet_deliveries';
        }));
        self::assertCount(1, $expiryUpdates, '到期交付必须被关闭');
        self::assertSame('expired', $expiryUpdates[0]['data']['status']);
        self::assertNull($expiryUpdates[0]['data']['public_id'], '关闭必须吊销 public_id');
        self::assertSame(0, $expiryUpdates[0]['data']['public_contact_enabled']);
    }

    public function testReminderQueueingIsCounted(): void
    {
        // 一笔到期 24h 内的公开交付 → insertIgnore 入队 → queued=1
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'FROM wx_pet_deliveries d') !== false
                && strpos($sql, 'public_expiry_reminders') !== false) {
                return [['id' => 42]];
            }
            return [];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString('reminders_queued=1', $display);
        $reminderInserts = array_values(array_filter($db->insertIgnores, static function (array $i): bool {
            return $i['table'] === 'wx_pet_delivery_public_expiry_reminders';
        }));
        self::assertCount(1, $reminderInserts);
        self::assertSame(42, $reminderInserts[0]['data']['delivery_id']);
        self::assertSame('queued', $reminderInserts[0]['data']['status']);
    }

    public function testReminderQueryFailureStillRevokesLinksAndClearsContacts(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'public_expiry_reminders') !== false) {
                throw new RuntimeException('private reminder detail');
            }
            return [['id' => 42]];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(1, $code);
        self::assertSame(['wx_pet_deliveries', 'wx_pet_delivery_clues'], array_column($db->updates, 'table'));
        self::assertNull($db->updates[0]['data']['public_id']);
        self::assertSame(['contact_phone' => null], $db->updates[1]['data']);
        self::assertStringContainsString('failed_steps=reminders', $display);
        self::assertStringContainsString('expired=1 clue_contacts_cleared=1', $display);
        self::assertStringNotContainsString('private reminder detail', $display);
    }

    public function testExpiryFailureStillClearsContactsAndReportsReminderCounts(): void
    {
        $db = new class(null, [['id' => 42]]) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                if ($table === 'wx_pet_deliveries') {
                    throw new RuntimeException('private expiry detail');
                }
                return parent::update($table, $data, $where, $whereParams);
            }
        };
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(1, $code);
        self::assertSame(['wx_pet_delivery_clues'], array_column($db->updates, 'table'));
        self::assertStringContainsString('failed_steps=expiry', $display);
        self::assertStringContainsString('reminders_queued=1 reminders_sent=0 expired=unknown clue_contacts_cleared=1', $display);
        self::assertStringNotContainsString('private expiry detail', $display);
    }

    public function testFailedAndRetriedRemindersAreVisibleAlongsideCleanupCounts(): void
    {
        EnvConfig::override('SMS_PROVIDER', '');
        $attempts = [0, 2];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$attempts): ?array {
            if (strpos($sql, 'SELECT r.id FROM') !== false) {
                return ['id' => 1];
            }
            if (!$attempts) {
                return null;
            }
            return ['id' => 1, 'delivery_id' => 42, 'public_id' => 'test', 'phone' => 'invalid',
                'attempt_count' => array_shift($attempts)];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(1, $code);
        self::assertStringContainsString('reminders_retried=1 reminders_failed=1', $display);
        self::assertStringContainsString('expired=1 clue_contacts_cleared=0', $display);
        self::assertStringContainsString('failed_steps=reminders', $display);
    }

    public function testFailureReturnsGenericErrorAndFailureCode(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            throw new RuntimeException('sensitive cluster detail');
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ExpirePublicPetMaterialDeliveriesCommand());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] public delivery expiry unavailable', $display);
        self::assertStringContainsString('failed_steps=reminders,contacts', $display);
        self::assertStringContainsString('expired=1 clue_contacts_cleared=unknown', $display);
        self::assertStringNotContainsString('sensitive cluster detail', $display);
    }
}

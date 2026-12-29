<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

final class PetMaterialVersionUpdateContractTest extends TestCase
{
    public function testOwnerFactChangeCreatesSuccessorVersionWithoutMovingPublicVersion(): void
    {
        $v1 = json_encode($this->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = $this->database([
            'id' => 71,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 1,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
            'snapshot_json' => $v1,
            'version_number' => 1,
        ]);
        $next = $this->snapshot();
        $next['lost_location'] = '世纪公园南门';

        $result = (new PetMaterialDelivery($db))->requestOwnerUpdate(71, 'openid-owner', $next, '地点变更');

        self::assertSame([[71, 'openid-owner'], [71, 1], [71]], array_column($db->queries, 'params'));
        self::assertSame(['delivery_id' => 71, 'version_number' => 2, 'status' => PetMaterialDelivery::PUBLIC], $result);
        self::assertSame('wx_pet_delivery_versions', $db->inserts[0]['table']);
        self::assertSame(2, $db->inserts[0]['data']['version_number']);
        self::assertSame(0, $db->inserts[0]['data']['immediate_public_authorized']);
        self::assertStringContainsString('世纪公园南门', $db->inserts[0]['data']['snapshot_json']);
        self::assertSame(
            ['page', 'phone', 'a4'],
            array_map(static function (array $row): string {
                return (string) $row['data']['material'];
            }, array_slice($db->inserts, 1, 3))
        );
        self::assertSame(2, $db->updates[0]['data']['current_version']);
        self::assertArrayNotHasKey('status', $db->updates[0]['data']);
        self::assertArrayNotHasKey('public_version', $db->updates[0]['data']);
        $audit = $db->inserts[4];
        self::assertSame('wx_pet_delivery_version_actions', $audit['table']);
        self::assertSame('owner_update', $audit['data']['action']);
        self::assertSame('owner_openid', $audit['data']['authorization_source']);
        self::assertSame(2, $audit['data']['target_version']);
        self::assertArrayNotHasKey('snapshot_json', $audit['data']);
        self::assertStringContainsString('d.public_version IS NOT NULL', (string) file_get_contents(
            APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php'
        ));
    }

    public function testAdminCandidateCannotAutoPublishWithoutOwnerAuthorizationSource(): void
    {
        $delivery = new PetMaterialDelivery(new RecordingFakeDatabase());
        $this->expectException(InvalidArgumentException::class);
        $delivery->createAdminCandidateVersion(
            71,
            $this->snapshot(),
            'admin-a',
            'ops_guess',
            '替换素材',
            true
        );
    }

    public function testAdminCandidateRecordsActorAndLeavesImmediateFlagOnTheVersion(): void
    {
        $v1 = json_encode($this->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = $this->database([
            'id' => 71,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 1,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
            'snapshot_json' => $v1,
            'version_number' => 1,
        ]);
        $next = $this->snapshot();
        $next['description'] = '人工替代后的寻宠说明。';

        $result = (new PetMaterialDelivery($db))->createAdminCandidateVersion(
            71,
            $next,
            'admin-a',
            'owner_ticket',
            '工单授权替换',
            true
        );

        self::assertSame([[71], [71, 1], [71]], array_column($db->queries, 'params'));
        self::assertSame(2, $result['version_number']);
        self::assertSame(1, $db->inserts[0]['data']['immediate_public_authorized']);
        self::assertSame('admin_candidate', $db->inserts[4]['data']['action']);
        self::assertSame('admin', $db->inserts[4]['data']['actor_kind']);
        self::assertSame('admin-a', $db->inserts[4]['data']['actor']);
        self::assertSame('owner_ticket', $db->inserts[4]['data']['authorization_source']);
        self::assertArrayNotHasKey('status', $db->updates[0]['data']);
    }

    public function storedSnapshots(): iterable
    {
        $json = json_encode($this->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['owner', 'admin'] as $actor) {
            yield "$actor same facts, different bytes" => [$actor, ['snapshot_json' => "\n" . $json], null];
            yield "$actor identical bytes" => [$actor, ['snapshot_json' => $json], 'pet material delivery facts are unchanged'];
            yield "$actor missing" => [$actor, null, 'pet material delivery snapshot is invalid'];
            yield "$actor malformed" => [$actor, ['snapshot_json' => '{'], 'pet material delivery snapshot is invalid'];
            yield "$actor read failure" => [$actor, new RuntimeException('snapshot read failed'), 'snapshot read failed'];
        }
    }

    /**
     * @dataProvider storedSnapshots
     * @param array|null|RuntimeException $stored
     */
    public function testSuccessorReadsCurrentSnapshotOnceAndComparesStoredBytes(string $actor, $stored, ?string $error): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                throw new LogicException('successor reads must be strict');
            }

            public function getRowStrict($sql, $params = [])
            {
                if (!$this->inTransaction()) {
                    throw new LogicException('successor read outside transaction');
                }
                return parent::getRow($sql, $params);
            }
        };
        $db->setRowProvider(static function (string $sql) use ($stored): ?array {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return ['id' => 71, 'status' => PetMaterialDelivery::PUBLIC, 'current_version' => 2, 'public_version' => 2];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 4]; // Withdrawn versions still reserve their numbers.
            }
            self::assertStringContainsString('SELECT snapshot_json FROM wx_pet_delivery_versions', $sql);
            if ($stored instanceof RuntimeException) {
                throw $stored;
            }
            return $stored;
        });
        $delivery = new PetMaterialDelivery($db);
        $overlay = ['description' => '请帮忙留意。'];
        $reads = [$actor === 'owner' ? [71, 'openid-owner'] : [71], [71, 2]];
        try {
            $result = $actor === 'owner'
                ? $delivery->requestOwnerUpdate(71, 'openid-owner', $overlay, '更正')
                : $delivery->createAdminCandidateVersion(71, $overlay, 'admin-a', 'owner_ticket', '更正', true);
            self::assertNull($error);
            self::assertSame(5, $result['version_number']);
            self::assertSame(json_encode($this->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $db->inserts[0]['data']['snapshot_json']);
            $reads[] = [71];
        } catch (RuntimeException $e) {
            self::assertSame($error, $e->getMessage());
            self::assertSame(['begin', 'rollback'], $db->calls);
        }
        self::assertSame($reads, array_column($db->queries, 'params'));
    }

    public function testOwnerOverlayKeepsPhotosAndContactWhileChangingLocation(): void
    {
        $v1 = json_encode($this->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = $this->database([
            'id' => 71,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 1,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
            'contact_phone' => '13800138000',
            'snapshot_json' => $v1,
            'version_number' => 1,
        ]);

        $result = (new PetMaterialDelivery($db))->requestOwnerUpdate(71, 'openid-owner', [
            'lost_location' => '世纪公园南门',
        ], '地点变更');

        self::assertSame(2, $result['version_number']);
        $encoded = json_decode((string) $db->inserts[0]['data']['snapshot_json'], true);
        self::assertIsArray($encoded);
        self::assertSame('世纪公园南门', $encoded['lost_location']);
        self::assertSame('13800138000', $encoded['contact_phone']);
        self::assertSame(['https://img.weixunchong.com/pet.jpg'], $encoded['photos']);
        self::assertSame('请帮忙留意。', $encoded['description']);
    }

    public function testOwnerCanWithdrawUnpublishedSuccessorAndKeepLivePublicVersion(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 71,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => 1,
            'public_id' => str_repeat('a', 32),
        ]);

        $result = (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(71, 2, 'openid-owner');

        self::assertSame(['delivery_id' => 71, 'version_number' => 1, 'withdrawn' => true], $result);
        self::assertSame(PetMaterialDelivery::JOB_CANCELLED, $db->updates[0]['data']['status']);
        self::assertSame('owner_withdraw', $db->updates[0]['data']['cancel_reason']);
        self::assertSame(1, $db->updates[1]['data']['current_version']);
        self::assertSame('withdraw', $db->inserts[0]['data']['action']);
        self::assertArrayNotHasKey('snapshot_json', $db->inserts[0]['data']);
    }

    public function testOwnerPublishOfReadySuccessorSwapsPublicVersionWithoutNewPublicId(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 71,
            'status' => PetMaterialDelivery::PUBLIC,
            'current_version' => 2,
            'public_version' => 1,
            'public_id' => str_repeat('c', 32),
        ]);

        $result = (new PetMaterialDelivery($db))->publishForOwner(71, 2, 'openid-owner', false);

        self::assertSame(PetMaterialDelivery::PUBLIC, $result['status']);
        self::assertTrue($result['published']);
        self::assertSame(str_repeat('c', 32), $result['public_id']);
        self::assertSame(2, $db->updates[0]['data']['public_version']);
        self::assertArrayNotHasKey('public_id', $db->updates[0]['data']);
        self::assertArrayNotHasKey('status', $db->updates[0]['data']);
        self::assertStringContainsString('public_version <> ?', $db->updates[0]['where']);
        self::assertSame('publish', $db->inserts[0]['data']['action']);
    }

    public function testMaterialsViewExposesWithdrawWithoutRevivingVoucherPublish(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');

        self::assertStringContainsString("action\" value=\"withdraw_update\"", $view);
        self::assertStringContainsString('撤回未发布更新', $view);
        self::assertStringContainsString("pending_ready", $view);
        self::assertStringContainsString('withdrawPendingUpdateForOwner', $controller);
        self::assertStringContainsString("post('/user/materials/update', 'Account@requestMaterialUpdate'", (string) file_get_contents(APP_ROOT . '/config/routes/account.php'));
        self::assertStringContainsString('requestOwnerUpdate(', $controller);
        self::assertStringContainsString('data-material-update-form', $view);
        self::assertStringContainsString('更正走失资料', $view);
        self::assertStringContainsString('name="update_reason"', $view);
        self::assertStringNotContainsString('/app/publish', $view);
        self::assertStringNotContainsString('voucher/redeem', $controller);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function database(array $row): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ?') !== false) {
                return $row;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ?') !== false) {
                return ['snapshot_json' => (string) $row['snapshot_json']];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => (int) $row['version_number']];
            }
            return $row;
        });
    }

    /** @return array<string,mixed> */
    private function snapshot(): array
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

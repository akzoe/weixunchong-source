<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

final class PetMaterialDeliveryOwnershipContractTest extends TestCase
{
    public function testOwnerWorkspaceContainsOnlySafeCurrentOwnerFacts(): void
    {
        foreach (['PET_MATERIAL_AFTERSALES_SECRET', 'PET_MATERIAL_PUBLIC_ACTION_SECRET', 'PET_MATERIAL_DOWNLOAD_SECRET'] as $key) {
            EnvConfig::override($key, '');
        }
        $snapshot = json_encode([
            'species' => 'CAT',
            'pet_name' => '豆包',
            'breed' => '狸花猫',
            'gender' => '未知',
            'color' => '灰色',
            'size' => '中等',
            'lost_date' => '2026-08-01',
            'lost_area' => '深圳',
            'lost_location' => '南山',
            'photos' => ['/private/pet.jpg'],
            'description' => '走失了',
            'contact_name' => '王女士',
            'contact_phone' => '13800138000',
        ], JSON_UNESCAPED_UNICODE);
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql, array $params) use ($snapshot): array {
                unset($params);
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATING,
                        'current_version' => 1,
                        'snapshot_json' => $snapshot,
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [
                        ['material' => 'page', 'status' => 'succeeded'],
                        ['material' => 'phone', 'status' => 'running'],
                        ['material' => 'a4', 'status' => 'queued'],
                    ];
                }
                return [];
            }
        );

        $workspace = (new PetMaterialDelivery($db, null, null, null, '', ''))->loadOwnerWorkspace('owner-a');

        self::assertSame('workspace', $workspace['kind']);
        self::assertSame(1, count($workspace['deliveries']));
        self::assertSame(7, $workspace['deliveries'][0]['delivery_id']);
        self::assertSame(1, $workspace['deliveries'][0]['version_number']);
        self::assertSame([
            'reference' => '订单尾号 cdef12',
            'plan_type' => '',
            'paid_amount' => null,
            'pet_name' => '豆包',
            'species' => 'CAT',
            'lost_date' => '2026-08-01',
            'lost_area' => '深圳',
            'lost_location' => '南山',
            'description' => '走失了',
            'status' => PetMaterialDelivery::GENERATING,
            'status_label' => '正在生成',
            'materials' => [
                'page' => 'succeeded',
                'phone' => 'running',
                'a4' => 'queued',
            ],
            'action' => 'wait',
        ], array_diff_key($workspace['deliveries'][0], [
            'delivery_id' => true,
            'version_number' => true,
            'public_version' => true,
            'pending_update' => true,
            'pending_ready' => true,
        ]));

        $encoded = json_encode($workspace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['13800138000', '王女士', '/private/pet.jpg', 'abcdef12'] as $privateFact) {
            self::assertStringNotContainsString($privateFact, (string) $encoded);
        }
        self::assertStringContainsString(
            'd.owner_openid = ?',
            (string) file_get_contents(APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php')
        );
    }

    public function testOwnerWorkspaceScopesOptionalOrderToTheSameOwner(): void
    {
        $db = new RecordingFakeDatabase(null, []);

        $workspace = (new PetMaterialDelivery($db))->loadOwnerWorkspace(
            'owner-a',
            '20260810120000abcdef12'
        );

        self::assertSame(['kind' => 'workspace', 'deliveries' => []], $workspace);
        self::assertStringContainsString(
            "AND d.out_trade_no = ?",
            (string) file_get_contents(APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php')
        );
    }

    public function testOwnerWorkspaceUsesOpaqueTokensOnlyForSucceededMaterials(): void
    {
        $snapshot = json_encode([
            'species' => 'DOG',
            'pet_name' => '团团',
            'breed' => '金毛',
            'gender' => '公',
            'color' => '金色',
            'size' => '中型',
            'lost_date' => '2026-08-01',
            'lost_area' => '上海',
            'lost_location' => '浦东',
            'photos' => ['/private/pet.jpg'],
            'description' => '走失了',
            'contact_name' => '王女士',
            'contact_phone' => '13800138000',
        ], JSON_UNESCAPED_UNICODE);
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql) use ($snapshot): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::READY_PRIVATE,
                        'current_version' => 1,
                        'snapshot_json' => $snapshot,
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [
                        ['material' => 'page', 'status' => PetMaterialDelivery::JOB_SUCCEEDED],
                        ['material' => 'phone', 'status' => PetMaterialDelivery::JOB_RUNNING],
                        ['material' => 'a4', 'status' => PetMaterialDelivery::JOB_FAILED],
                    ];
                }
                return [];
            }
        );

        $workspace = (new PetMaterialDelivery($db, null, null, null, 'test-download-secret'))->loadOwnerWorkspace('owner-a');
        $downloads = $workspace['deliveries'][0]['downloads'] ?? [];

        self::assertSame([PetMaterialDelivery::MATERIAL_PAGE], array_keys($downloads));
        self::assertStringNotContainsString('20260810120000abcdef12', $downloads[PetMaterialDelivery::MATERIAL_PAGE]);
        self::assertStringNotContainsString('13800138000', $downloads[PetMaterialDelivery::MATERIAL_PAGE]);
        self::assertGreaterThan(40, strlen($downloads[PetMaterialDelivery::MATERIAL_PAGE]));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $downloads[PetMaterialDelivery::MATERIAL_PAGE]);
    }

    public function testFailedWorkspaceExposesOnlyOpaqueExpediteActionToken(): void
    {
        $snapshot = json_encode([
            'species' => 'DOG', 'pet_name' => '团团', 'breed' => '金毛', 'gender' => '公',
            'color' => '金色', 'size' => '中型', 'lost_date' => '2026-08-01', 'lost_area' => '上海',
            'lost_location' => '浦东', 'photos' => ['/private/pet.jpg'], 'description' => '走失了',
            'contact_name' => '王女士', 'contact_phone' => '13800138000',
        ], JSON_UNESCAPED_UNICODE);
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql) use ($snapshot): array {
                if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return [[
                        'id' => 7, 'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::GENERATION_FAILED, 'current_version' => 1,
                        'snapshot_json' => $snapshot,
                    ]];
                }
                if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                    return [];
                }
                return [];
            }
        );

        $workspace = (new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret'))->loadOwnerWorkspace('owner-a');
        $row = $workspace['deliveries'][0];
        self::assertSame('expedite', $row['action']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', (string) $row['action_token']);
        self::assertStringNotContainsString('20260810120000abcdef12', (string) $row['action_token']);
        self::assertStringNotContainsString('13800138000', (string) $row['action_token']);
    }

    public function testOwnerWorkspaceProjectsSafeRecoveryStates(): void
    {
        $snapshot = json_encode([
            'species' => 'DOG', 'pet_name' => '团团', 'breed' => '金毛', 'gender' => '公',
            'color' => '金色', 'size' => '中型', 'lost_date' => '2026-08-01', 'lost_area' => '上海',
            'lost_location' => '浦东', 'photos' => ['/private/pet.jpg'], 'description' => '走失了',
            'contact_name' => '王女士', 'contact_phone' => '13800138000',
        ], JSON_UNESCAPED_UNICODE);
        $cases = [
            [PetMaterialDelivery::GENERATION_FAILED, null, [
                'state' => 'not_requested', 'label' => '未催促',
                'message' => '素材生成暂时失败。可催促加急处理。', 'can_request' => true,
            ]],
            [PetMaterialDelivery::GENERATION_FAILED, ['status' => 'pending', 'requested_by_openid' => 'owner-a'], [
                'state' => 'queued', 'label' => '已排队',
                'message' => '已收到催促，正在安排重新生成。', 'can_request' => false,
            ]],
            [PetMaterialDelivery::GENERATING, ['status' => 'processing', 'requested_by_openid' => null], [
                'state' => 'processing', 'label' => '处理中',
                'message' => '正在重新生成素材，请稍后刷新查看。', 'can_request' => false,
            ]],
            [PetMaterialDelivery::READY_PRIVATE, ['status' => 'resolved', 'requested_by_openid' => null], [
                'state' => 'completed', 'label' => '完成',
                'message' => '加急处理已完成，素材可以下载。', 'can_request' => false,
            ]],
            [PetMaterialDelivery::GENERATION_FAILED, [
                'status' => 'pending',
                'requested_by_openid' => null,
                'user_message' => '生成遇到问题，已转人工处理。',
            ], [
                'state' => 'not_requested', 'label' => '未催促',
                'message' => '素材生成暂时失败。可催促加急处理。', 'can_request' => true,
            ]],
            [PetMaterialDelivery::GENERATION_FAILED, [
                'status' => 'pending',
                'requested_by_openid' => null,
                'user_message' => '生成再次遇到问题，可重新催促处理。',
            ], [
                'state' => 'failed_again', 'label' => '再次失败',
                'message' => '重新生成仍未完成。可再次催促加急处理。', 'can_request' => true,
            ]],
        ];

        foreach ($cases as [$status, $escalation, $expected]) {
            $db = new RecordingFakeDatabase(
                static function (string $sql) use ($escalation): ?array {
                    if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                        return $escalation;
                    }
                    return null;
                },
                static function (string $sql) use ($snapshot, $status): array {
                    if (strpos($sql, 'wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                        return [[
                            'id' => 7, 'out_trade_no' => '20260810120000abcdef12',
                            'status' => $status, 'current_version' => 1, 'snapshot_json' => $snapshot,
                        ]];
                    }
                    if (strpos($sql, 'wx_pet_delivery_jobs') !== false) {
                        return [];
                    }
                    return [];
                }
            );

            $delivery = (new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret'))
                ->loadOwnerWorkspace('owner-a')['deliveries'][0];
            self::assertSame($expected, $delivery['recovery']);
            self::assertArrayNotHasKey('requested_by_openid', $delivery['recovery']);
            self::assertArrayNotHasKey('user_message', $delivery['recovery']);
        }
    }

    public function testOwnedDeliveryStatusLabelsAreOwnerBoundAndUseWorkspaceWording(): void
    {
        // #476：订单列表次级状态复用工作区状态文案，属主绑定进 SQL。
        $db = new RecordingFakeDatabase(null, [
            ['out_trade_no' => '20260810120000abcdef12', 'status' => PetMaterialDelivery::GENERATION_FAILED, 'expires_at' => ''],
            ['out_trade_no' => '20260810120000abcdef13', 'status' => PetMaterialDelivery::PUBLIC, 'expires_at' => '2000-01-01 00:00:00'],
            ['out_trade_no' => '20260810120000abcdef14', 'status' => 'bogus', 'expires_at' => ''],
        ]);
        $delivery = new PetMaterialDelivery($db);

        $labels = $delivery->ownedDeliveryStatusLabels('owner-a', [
            '20260810120000abcdef12',
            '20260810120000abcdef13',
            '20260810120000abcdef14',
            'not-returned-by-db',
        ]);

        self::assertSame([
            '20260810120000abcdef12' => '生成遇到问题',
            '20260810120000abcdef13' => '公开已到期',
        ], $labels);
        self::assertCount(1, $db->queries);
        self::assertStringContainsString('owner_openid = ?', $db->queries[0]['sql']);
        self::assertSame('owner-a', $db->queries[0]['params'][0]);
        self::assertSame([], $delivery->ownedDeliveryStatusLabels('', ['x']));
        self::assertSame([], $delivery->ownedDeliveryStatusLabels('owner-a', []));
        self::assertCount(1, $db->queries, '空 openid 或空集合不得触发查询');
    }

    public function testDownloadFailureContextResolvesOnlyAuthenticOwnerBoundTokens(): void
    {
        // #477：验签成立 + 属主可解析才返回订单上下文；篡改、空主体一律为空。
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries WHERE id = ? AND owner_openid = ?') !== false) {
                return ['out_trade_no' => '20260810120000abcdef12'];
            }
            return null;
        });
        $delivery = new PetMaterialDelivery($db, null, null, null, 'test-download-secret');
        $token = $delivery->issueWorkspaceDownloadToken(71, 2, PetMaterialDelivery::MATERIAL_PAGE);
        self::assertNotSame('', $token);

        self::assertSame('20260810120000abcdef12', $delivery->ownedOutTradeNoForDownloadToken($token, 'owner-a'));
        self::assertSame('20260810120000abcdef12', $delivery->ownedOutTradeNoForDownloadToken(' ' . $token . ' ', 'owner-a'));
        self::assertSame('owner-a', $db->queries[0]['params'][1]);
        self::assertStringContainsString('owner_openid = ?', $db->queries[0]['sql']);

        $tampered = substr($token, 0, -1) . (substr($token, -1) === 'A' ? 'B' : 'A');
        self::assertSame('', $delivery->ownedOutTradeNoForDownloadToken($tampered, 'owner-a'));
        self::assertSame('', $delivery->ownedOutTradeNoForDownloadToken('not-a-token', 'owner-a'));
        self::assertSame('', $delivery->ownedOutTradeNoForDownloadToken($token, ''));

        // 属主不匹配（DB 查无此行）同样为空，订单号永远来自属主绑定查询而非用户输入。
        $empty = new RecordingFakeDatabase(null);
        self::assertSame(
            '',
            (new PetMaterialDelivery($empty, null, null, null, 'test-download-secret'))
                ->ownedOutTradeNoForDownloadToken($token, 'owner-b')
        );
    }

    public function testOwnerWorkspaceTreatsMissingIdentityAsAnEmptyWorkspace(): void
    {
        $db = new RecordingFakeDatabase();

        self::assertSame(
            ['kind' => 'workspace', 'deliveries' => []],
            (new PetMaterialDelivery($db))->loadOwnerWorkspace('')
        );
        self::assertSame([], $db->queries);
    }
}

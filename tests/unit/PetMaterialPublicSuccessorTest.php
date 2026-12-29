<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class PetMaterialPublicSuccessorTest extends TestCase
{
    public function testOwnerSeesLiveLinkAndFailedSuccessorActionsTogether(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        foreach (['public', 'contact_hidden'] as $status) {
            $service = new PetMaterialDelivery($this->fixture($status), null, null, null, '', 'test-action-secret');
            $workspace = $service->loadOwnerWorkspace('owner');
            $row = $workspace['deliveries'][0];
            self::assertSame($status, $row['status']);
            self::assertSame('generation_failed', $row['pending_status'] ?? null);
            self::assertTrue($row['recovery']['can_request']);
            self::assertSame(['delivery_id' => 7, 'version_number' => 2],
                $service->redeemWorkspacePublicActionToken($row['action_token'], 'owner'));
            $html = View::renderPartial('pages/account/materials', ['workspace' => $workspace, 'downloadFeedback' => '']);
            self::assertStringContainsString('href="/p/' . str_repeat('a', 32) . '"', $html);
            self::assertStringContainsString('新版生成失败', $html);
            self::assertStringContainsString('data-material-expedite-form', $html);
            self::assertStringContainsString('<button form="material-expedite-7"', $html);
            self::assertStringContainsString('撤回未发布更新', $html);
            self::assertStringNotContainsString('公开此版本', $html);
        }
    }

    public function testQueueAndCompletionStaySeparateFromThePublicPage(): void
    {
        foreach ([
            ['failed', 'pending', 'generation_failed', 'queued'],
            ['running', 'processing', 'generating', 'processing'],
            ['succeeded', 'resolved', 'ready_private', 'completed'],
        ] as [$job, $escalation, $pendingStatus, $recovery]) {
            $db = $this->fixture('public', $job);
            $db->setRowProvider(['status' => $escalation, 'requested_by_openid' => $escalation === 'pending' ? 'owner' : null]);
            $row = (new PetMaterialDelivery($db))->loadOwnerWorkspace('owner')['deliveries'][0];
            self::assertSame('public', $row['status']);
            self::assertSame($pendingStatus, $row['pending_status'] ?? null);
            self::assertSame($recovery, $row['recovery']['state']);
            self::assertFalse($row['recovery']['can_request']);
            self::assertSame($job === 'succeeded', $row['pending_ready']);
        }
    }

    public function testOwnerCanRetryOnlyFailedCurrentJobsWithoutChangingVisibility(): void
    {
        foreach (['public', 'contact_hidden'] as $status) {
            $db = $this->fixture($status);
            $service = new PetMaterialDelivery($db);
            self::assertTrue($service->requestExpediteForOwner(7, 2, 'owner')['requested']);
            self::assertSame([7, 'owner', 2], $db->queries[0]['params']);
            self::assertSame('owner', $db->updates[0]['data']['requested_by_openid']);
            self::assertSame(['claimed' => 1, 'recovered' => 1], $service->recoverPendingExpedites(1));
            $candidate = $db->queries[3]['sql'];
            self::assertStringContainsString('e.requested_by_openid = d.owner_openid', $candidate);
            self::assertStringContainsString('d.current_version = e.version_number', $candidate);
            self::assertStringContainsString("d.status IN ('public', 'contact_hidden')", $candidate);
            self::assertStringContainsString("j.version_number = e.version_number AND j.status = 'failed'", $candidate);
            $locked = $db->queries[5];
            self::assertSame([7, 2, 9], $locked['params']);
            self::assertStringContainsString('owner_openid = (SELECT requested_by_openid', $locked['sql']);
            self::assertStringContainsString('public_version < current_version', $locked['sql']);
            self::assertStringContainsString('expires_at > NOW()', $locked['sql']);
            self::assertSame(['wx_pet_delivery_escalations', 'wx_pet_delivery_jobs', 'wx_pet_delivery_escalations'],
                array_column($db->updates, 'table'));
            self::assertSame([7, 2, 'failed'], $db->updates[1]['params']);
            self::assertSame('queued', $db->updates[1]['data']['status']);
            self::assertSame('processing', $db->updates[2]['data']['status']);
        }
    }

    public function testNoExpediteForFinishedOrInactiveVersions(): void
    {
        foreach ([
            ['public', 'succeeded', 1], ['public', 'running', 1], ['public', 'failed', 2],
            ['closed', 'failed', 1], ['expired', 'failed', 1], ['recovered', 'failed', 1], ['refunded', 'failed', 1],
        ] as [$status, $job, $publicVersion]) {
            $db = $this->fixture($status, $job, $publicVersion);
            $service = new PetMaterialDelivery($db);
            $row = $service->loadOwnerWorkspace('owner')['deliveries'][0];
            self::assertFalse($row['recovery']['can_request'] ?? false);
            try {
                $service->requestExpediteForOwner(7, 2, 'owner');
                self::fail('ineligible expedite accepted');
            } catch (RuntimeException $e) {
                self::assertSame('pet material delivery does not need expedite', $e->getMessage());
            }
            self::assertSame([], $db->updates);
        }
    }

    public function testExpiredBeforeMaintenanceStillAllowsWithdrawalButNotRetryOrReopen(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $db = $this->fixture('public', 'failed', 1, -60);
        $service = new PetMaterialDelivery($db, null, null, null, '', 'test-action-secret');
        $workspace = $service->loadOwnerWorkspace('owner');
        self::assertSame('expired', $workspace['deliveries'][0]['status']);
        $html = View::renderPartial('pages/account/materials', ['workspace' => $workspace, 'downloadFeedback' => '']);
        self::assertStringContainsString('新版生成失败', $html);
        self::assertStringContainsString('撤回未发布更新', $html);
        self::assertStringNotContainsString('重新公开', $html);
        self::assertStringNotContainsString('申请加急', $html);
        $this->expectExceptionMessage('pet material delivery does not need expedite');
        $service->requestExpediteForOwner(7, 2, 'owner');
    }

    public function testWithdrawalRetiresTheSuccessorRequestOnly(): void
    {
        $db = $this->fixture('contact_hidden');
        (new PetMaterialDelivery($db))->withdrawPendingUpdateForOwner(7, 2, 'owner');
        self::assertSame(['current_version' => 1], $db->updates[1]['data']);
        self::assertSame('wx_pet_delivery_escalations', $db->updates[2]['table'] ?? null);
        self::assertSame([7, 2], $db->updates[2]['params']);
        self::assertSame('resolved', $db->updates[2]['data']['status']);
        self::assertNull($db->updates[2]['data']['requested_by_openid']);
    }

    private function fixture(string $status, string $job = 'failed', int $publicVersion = 1, int $ttl = 3600): RecordingFakeDatabase
    {
        $delivery = [
            'id' => 7, 'current_version' => 2, 'public_version' => $publicVersion, 'status' => $status,
            'public_id' => str_repeat('a', 32), 'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
            'snapshot_json' => json_encode(['species' => 'CAT', 'pet_name' => '豆豆', 'description' => '更正',
                'contact_name' => '主人', 'contact_phone' => '13800138000', 'photos' => []]),
        ];
        return new RecordingFakeDatabase(
            static function (string $sql) use ($delivery): array {
                if (strpos($sql, 'SELECT e.delivery_id') === 0) {
                    return ['delivery_id' => 7, 'version_number' => 2];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return $delivery;
                }
                return ['id' => 9, 'status' => 'pending', 'requested_by_openid' => null];
            },
            static function (string $sql, array $params) use ($delivery, $job): array {
                if (strpos($sql, 'wx_pet_delivery_jobs') === false) {
                    return [$delivery];
                }
                self::assertSame([7, 2], $params);
                return [
                    ['material' => 'page', 'status' => 'succeeded'],
                    ['material' => 'phone', 'status' => $job],
                    ['material' => 'a4', 'status' => 'succeeded'],
                ];
            }
        );
    }
}

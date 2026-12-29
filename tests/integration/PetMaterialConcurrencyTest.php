<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/AccountTermination/AccountTerminationLifecycle.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PrivateArtifactPurge.php';

/** Concurrent public-root calls through two independent PHP/MySQL connections. */
final class PetMaterialConcurrencyTest extends IntegrationTestCase
{
    private string $owner;
    private string $order;
    private int $deliveryId = 0;
    private string $phone = '13800138000';
    private string $otp = '';
    private ?string $legacyPhotoOrder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = 'oMATERIAL_RACE_' . bin2hex(random_bytes(6));
        $this->order = date('YmdHis') . bin2hex(random_bytes(4));
        $this->db->insert('wx_users', ['openid' => $this->owner, 'username' => 'Concurrency Fixture']);
        $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $this->order, 'channel' => 'wechat_pay', 'amount' => '138.00',
            'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
            'provider_transaction_id' => 'WX_' . $this->order, 'payment_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $service = new PetMaterialDelivery($this->db, null, null, null, 'integration-download-secret');
        $row = $service->createAwaitingPayment($this->order, 'standard', $this->phone, [
            'species' => 'CAT', 'pet_name' => '团团', 'description' => '并发验证',
            'contact_name' => '测试用户', 'contact_phone' => $this->phone,
            'photos' => ['https://example.invalid/pet.png'],
        ], false);
        $this->deliveryId = $row['delivery_id'];
        $service->confirmVerifiedPaymentIfManaged($this->order);
    }

    protected function tearDown(): void
    {
        if ($this->legacyPhotoOrder !== null) {
            $this->db->delete('wx_submitted_info', 'order_number = ? AND openid = ?', [$this->legacyPhotoOrder, $this->owner]);
        }
        foreach (['wx_pet_delivery_refunds', 'wx_pet_delivery_aftersales', 'wx_pet_delivery_binding_candidates',
            'wx_pet_delivery_version_actions', 'wx_pet_delivery_escalations', 'wx_pet_delivery_jobs',
            'wx_pet_delivery_versions'] as $table) {
            $this->db->delete($table, 'delivery_id = ?', [$this->deliveryId]);
        }
        $this->db->delete('wx_submitted_info', 'order_number = ?', [$this->order]);
        $this->db->delete('wx_pet_deliveries', 'id = ?', [$this->deliveryId]);
        $this->db->delete('wx_pet_delivery_artifact_purges', 'artifact_ref LIKE ?', ['private://pet-materials/' . $this->deliveryId . '/%']);
        $this->db->delete('wx_payment_intents', 'out_trade_no = ?', [$this->order]);
        $this->db->delete('wx_users', 'openid = ?', [$this->owner]);
        // Limits contain hashes only, isolate this fixture's generated ten-minute buckets.
        foreach (['delivery:' . $this->deliveryId, 'openid:' . $this->owner, 'ip:127.0.0.1'] as $scope) {
            $this->db->delete('wx_pet_delivery_claim_limits', 'scope_hash = ?', [hash_hmac('sha256', $scope, 'integration-claim-secret')]);
        }
        parent::tearDown();
    }

    public function testAnotherConnectionRevokesLegacyPhotoBeforeBytesAreReleased(): void
    {
        $this->legacyPhotoOrder = (string) random_int(1000000000, 1999999999);
        $this->db->insert('wx_submitted_info', [
            'order_number' => $this->legacyPhotoOrder, 'openid' => $this->owner,
            'trade_state' => 'SUCCESS', 'order_state' => 'USING', 'pay_species' => 'CAT',
            'pay_petname' => '合成历史宠物', 'pay_content' => '用于撤销交错验证',
            'pay_photos' => '["/app/assets/img/logo.png"]',
        ]);
        $committed = false;
        $poster = new PublicPoster(null, function (string $source) use (&$committed): array {
            self::assertSame('/app/assets/img/logo.png', $source);
            $config = EnvConfig::all();
            if (preg_match('/_test$/', (string) $config['DB_NAME']) !== 1) {
                throw new LogicException('Independent connection requires a test database');
            }
            $connection = mysqli_init();
            $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
            if (!$connection->real_connect($config['DB_HOST'], $config['DB_USERNAME'] ?? $config['DB_USER'],
                $config['DB_PASSWORD'] ?? $config['DB_PASS'], $config['DB_NAME'], (int) $config['DB_PORT'])) {
                throw new RuntimeException('Independent test connection unavailable');
            }
            try {
                $statement = $connection->prepare("UPDATE wx_submitted_info SET order_state = 'DONE' WHERE order_number = ? AND openid = ?");
                $statement->bind_param('ss', $this->legacyPhotoOrder, $this->owner);
                self::assertTrue($statement->execute());
                self::assertSame(1, $statement->affected_rows);
                $statement->close();
                $committed = true;
            } finally { $connection->close(); }
            return ['content' => file_get_contents(APP_ROOT . '/assets/img/logo.png'), 'content_type' => 'image/png'];
        });
        $data = $poster->load($this->legacyPhotoOrder);
        self::assertIsArray($data);
        parse_str((string) parse_url($data['photos'][0], PHP_URL_QUERY), $query);
        self::assertSame(['kind' => 'not_found'], $poster->loadPhoto($this->legacyPhotoOrder, 0, $query['v']));
        self::assertTrue($committed);
        self::assertSame('DONE', $this->db->getRowStrict('SELECT order_state FROM wx_submitted_info WHERE order_number = ?', [$this->legacyPhotoOrder])['order_state']);
    }

    public function testConcurrentOtpConsumptionHasExactlyOneWinner(): void
    {
        $claim = new PetMaterialClaim($this->db, function (string $phone, string $otp): array {
            $this->otp = $otp;
            return ['success' => true];
        }, 'integration-claim-secret');
        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtp(
            $this->order, $this->phone, $this->owner, 'race-session', '127.0.0.1'
        ));
        $facts = ['action' => 'claim', 'order' => $this->order, 'phone' => $this->phone,
            'owner' => $this->owner, 'otp' => $this->otp];
        $results = $this->race([$facts, $facts]);
        $kinds = array_column($results, 'kind');
        sort($kinds);
        self::assertSame(['claimed', 'unavailable'], $kinds);
        self::assertSame($this->owner, $this->db->getRowStrict(
            'SELECT owner_openid FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]
        )['owner_openid']);
        self::assertSame(1, (int) $this->db->getRowStrict(
            'SELECT COUNT(*) AS n FROM wx_pet_delivery_binding_candidates WHERE delivery_id = ? AND consumed_at IS NOT NULL', [$this->deliveryId]
        )['n']);
    }

    public function testR2RefundDecisionSurvivesSuccessorAndRemainsApprovable(): void
    {
        $delivery = $this->publishedDelivery();
        $caseId = $this->authorizeRefundCase();
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '决定后的更新'], '更正');
        $refunds = $this->localRefunds();

        $orders = (new OrderListProjection())->pageForOpenid($this->owner, 'aftersales', '')['orders'];
        self::assertSame([$this->order], array_column($orders, 'order_number'));
        self::assertSame(1, AccountActionProjection::buildForOpenid($this->owner)['counts']['aftersales']);
        self::assertContains($caseId, array_column($refunds->listForAdmin('pending_approval')['cases'], 'case_id'));
        $metrics = HealthCheck::databaseCollector($this->db, 1000)->managedDeliveryOperations();
        self::assertSame($refunds->listForAdmin('pending_approval')['pagination']['total'], $metrics['managed_refund_pending']);
        self::assertSame('accepted', $refunds->approveAuthorizedCase($caseId, 'admin-approver')['kind']);
        self::assertSame(1, (int) $this->db->getRowStrict('SELECT version_number FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId])['version_number']);
    }

    public function testWechatRefundTimeoutIsVisibleBeforeWorkerRuns(): void
    {
        $this->publishedDelivery();
        $refunds = $this->localRefunds();
        $refunds->approveAuthorizedCase($this->authorizeRefundCase(), 'admin-approver');
        $collector = HealthCheck::databaseCollector($this->db, 1000);
        $this->db->update('wx_pet_delivery_refunds', [
            'status' => 'refunding', 'dispatch_started_at' => date('Y-m-d H:i:s'),
        ], 'delivery_id = ?', [$this->deliveryId]);
        $before = $collector->managedDeliveryOperations()['managed_refunds_attention'];
        $this->db->update('wx_pet_delivery_refunds', [
            'dispatch_started_at' => date('Y-m-d H:i:s', time() - 660),
        ], 'delivery_id = ?', [$this->deliveryId]);
        self::assertSame($before + 1, $collector->managedDeliveryOperations()['managed_refunds_attention']);
        $cases = $refunds->listForAdmin('attention')['cases'];
        self::assertTrue($cases[0]['can_verify']);
        self::assertFalse($cases[0]['can_approve']);
        self::assertSame('refunding', $this->db->getRowStrict(
            'SELECT status FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId]
        )['status']);
    }

    public function testR3VerifiedRefundCallbackSurvivesSuccessorAndClosesAllVersions(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php';
        $delivery = $this->publishedDelivery();
        $refunds = $this->localRefunds();
        $refund = $refunds->approveAuthorizedCase($this->authorizeRefundCase(), 'admin-approver');
        $this->db->update('wx_pet_delivery_refunds', ['status' => 'refunding'], 'delivery_id = ?', [$this->deliveryId]);
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '回调前更新'], '更正');
        $payload = [
            'out_refund_no' => $refund['refund_no'], 'out_trade_no' => $this->order,
            'transaction_id' => 'WX_' . $this->order, 'refund_fee' => 13800,
            'refund_status' => 'SUCCESS', 'refund_id' => 'WX_REFUND_' . $this->order,
        ];
        $settlement = new RefundNotifySettlement();
        self::assertFalse($settlement->settle('wechat', array_merge($payload, ['refund_fee' => 1]))->shouldAcknowledge());
        self::assertTrue($settlement->settle('wechat', $payload)->shouldAcknowledge());
        self::assertSame('refunded', $this->db->getRowStrict('SELECT status FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId])['status']);
        self::assertSame('completed', $this->db->getRowStrict('SELECT status FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId])['status']);
        self::assertSame('REFUNDED', $refunds->ownerProjection($this->deliveryId, 2, $this->owner)['state'] ?? null);
        self::assertSame(['kind' => 'none'], $refunds->ownerProjection($this->deliveryId, 2, 'other-owner'));
        self::assertSame(0, $delivery->runGenerationWorker(3)['claimed']);
        self::assertTrue($settlement->settle('wechat', $payload)->shouldAcknowledge());
        $this->assertManagedAuditClean();
    }

    public function testR7TerminationBlocksUnsettledManagedRefundObligation(): void
    {
        $this->publishedDelivery();
        $this->authorizeRefundCase();

        $result = (new AccountTerminationLifecycle($this->db))->terminate($this->owner);

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user/materials', $result->fixUrl());
        self::assertSame('Concurrency Fixture', $this->db->getRowStrict(
            'SELECT username FROM wx_users WHERE openid = ?', [$this->owner]
        )['username']);
        self::assertSame(1, (int) $this->db->getRowStrict(
            'SELECT COUNT(*) AS n FROM wx_pet_delivery_aftersales WHERE delivery_id = ?', [$this->deliveryId]
        )['n']);
        self::assertSame($this->owner, $this->db->getRowStrict(
            'SELECT owner_openid FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]
        )['owner_openid']);
    }

    public function testR7TerminationBlocksInFlightManagedRefund(): void
    {
        $this->publishedDelivery();
        $caseId = $this->authorizeRefundCase();
        self::assertSame('accepted', $this->localRefunds()->approveAuthorizedCase($caseId, 'admin-one')['kind']);
        $this->db->update('wx_pet_delivery_refunds', ['status' => 'refunding'], 'aftersales_case_id = ?', [$caseId]);

        $result = (new AccountTerminationLifecycle($this->db))->terminate($this->owner);

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user/materials', $result->fixUrl());
        self::assertSame('refunding', $this->db->getRowStrict(
            'SELECT status FROM wx_pet_delivery_refunds WHERE aftersales_case_id = ?', [$caseId]
        )['status']);
    }

    public function testOneRefundSettlesBothVersionDecisionsForTheSamePayment(): void
    {
        $delivery = $this->publishedDelivery();
        $this->db->insert('wx_submitted_info', [
            'order_number' => $this->order, 'openid' => $this->owner,
            'trade_state' => 'SUCCESS', 'order_state' => 'USING', 'pay_plan' => '138.00',
        ]);
        $this->db->update('wx_payment_intents', ['owner_openid' => $this->owner], 'out_trade_no = ?', [$this->order]);
        $first = $this->authorizeRefundCase();
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '更正资料'], '更正');
        $sales = new PetMaterialAfterSales($this->db, 'integration-after-sales-secret');
        self::assertSame('accepted', $sales->submitForOwner($this->deliveryId, 2, $this->owner, '新版本仍无法交付')['kind']);
        $second = (int) $this->db->getRowStrict(
            'SELECT id FROM wx_pet_delivery_aftersales WHERE delivery_id = ? AND version_number = 2', [$this->deliveryId]
        )['id'];
        self::assertSame('accepted', $sales->claimForAdmin($second, 'admin-one')['kind']);
        self::assertSame('accepted', $sales->authorizeUnavailableForAdmin($second, '无法完成交付', '已核实作业终态', 'admin-one')['kind']);
        $refunds = $this->localRefunds();
        self::assertSame('accepted', $refunds->approveAuthorizedCase($first, 'admin-one')['kind']);
        $queue = $refunds->listForAdmin('pending_approval');
        self::assertNotContains($second, array_column($queue['cases'], 'case_id'));
        self::assertSame($queue['pagination']['total'], HealthCheck::databaseCollector($this->db, 1000)->managedDeliveryOperations()['managed_refund_pending']);
        $termination = new AccountTerminationLifecycle($this->db);
        self::assertSame('blocked', $termination->preflight($this->owner)->state());
        $rows = $this->db->getAllStrict('SELECT id, refund_no, aftersales_case_id FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId]);
        self::assertCount(1, $rows);
        self::assertSame($first, (int) $rows[0]['aftersales_case_id']);
        $execution = new ManagedRefundExecution($this->db, []);
        self::assertSame('REFUNDED', $execution->settleFromNotify($rows[0], $rows[0]['refund_no'], true, 'wx-success')['state']);
        self::assertTrue($termination->terminate($this->owner)->isTerminated());
        $this->assertManagedAuditClean();
    }

    public function testR7TerminationPreservesCompletedRefundEvidenceAndAuditStaysClean(): void
    {
        $delivery = $this->publishedDelivery();
        $caseId = $this->authorizeRefundCase();
        self::assertSame('accepted', $this->localRefunds()->approveAuthorizedCase($caseId, 'admin-one')['kind']);
        $this->db->update('wx_pet_delivery_refunds', [
            'status' => 'completed',
            'provider_succeeded_at' => date('Y-m-d H:i:s'),
            'refund_time' => date('Y-m-d H:i:s'),
        ], 'aftersales_case_id = ?', [$caseId]);
        self::assertTrue($delivery->closeForCompletedRefund($this->deliveryId));

        $result = (new AccountTerminationLifecycle($this->db))->terminate($this->owner);

        self::assertTrue($result->isTerminated(), $result->message());
        $case = $this->db->getRowStrict(
            'SELECT status, resolution_code, decision_by, decision_at, request_message, user_message, admin_note, decision_note '
            . 'FROM wx_pet_delivery_aftersales WHERE id = ?', [$caseId]
        );
        self::assertSame('resolved', $case['status']);
        self::assertSame('unable_to_deliver', $case['resolution_code']);
        self::assertSame('admin-one', $case['decision_by']);
        self::assertSame('', (string) $case['request_message']);
        self::assertSame('', (string) ($case['user_message'] ?? ''));
        self::assertSame('', (string) ($case['admin_note'] ?? ''));
        self::assertSame('', (string) ($case['decision_note'] ?? ''));
        self::assertSame('completed', $this->db->getRowStrict(
            'SELECT status FROM wx_pet_delivery_refunds WHERE aftersales_case_id = ?', [$caseId]
        )['status']);
        $erased = $this->db->getRowStrict(
            'SELECT status, owner_openid, contact_phone, public_id FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]
        );
        self::assertSame('closed', $erased['status']);
        self::assertNull($erased['owner_openid']);
        self::assertSame('', (string) $erased['contact_phone']);
        self::assertNull($erased['public_id']);
        $this->assertManagedAuditClean();
    }

    public function testTerminationErasesOlderHandledCaseMessagesAfterCompletedRefund(): void
    {
        $delivery = $this->publishedDelivery();
        $sales = new PetMaterialAfterSales($this->db, 'integration-after-sales-secret');
        self::assertSame('accepted', $sales->submitForOwner($this->deliveryId, 1, $this->owner, '旧案联系方式 13800138000')['kind']);
        $oldCaseId = (int) $this->db->getRowStrict(
            'SELECT id FROM wx_pet_delivery_aftersales WHERE delivery_id = ? AND version_number = 1', [$this->deliveryId]
        )['id'];
        self::assertSame('accepted', $sales->claimForAdmin($oldCaseId, 'admin-one')['kind']);
        self::assertSame('accepted', $sales->completeForAdmin($oldCaseId, '旧案用户描述', '旧案内部描述', 'admin-one')['kind']);
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '更新后的资料'], '更正');
        self::assertSame('accepted', $sales->submitForOwner($this->deliveryId, 2, $this->owner, '新版本仍无法交付')['kind']);
        $caseId = (int) $this->db->getRowStrict(
            'SELECT id FROM wx_pet_delivery_aftersales WHERE delivery_id = ? AND version_number = 2', [$this->deliveryId]
        )['id'];
        self::assertSame('accepted', $sales->claimForAdmin($caseId, 'admin-one')['kind']);
        self::assertSame('accepted', $sales->authorizeUnavailableForAdmin($caseId, '无法完成交付', '已核实作业终态', 'admin-one')['kind']);
        self::assertSame('accepted', $this->localRefunds()->approveAuthorizedCase($caseId, 'admin-one')['kind']);
        $this->db->update('wx_pet_delivery_refunds', [
            'status' => 'completed', 'provider_succeeded_at' => date('Y-m-d H:i:s'), 'refund_time' => date('Y-m-d H:i:s'),
        ], 'aftersales_case_id = ?', [$caseId]);
        self::assertTrue($delivery->closeForCompletedRefund($this->deliveryId));

        self::assertTrue((new AccountTerminationLifecycle($this->db))->terminate($this->owner)->isTerminated());

        $cases = $this->db->getAllStrict(
            'SELECT id, request_message, user_message, admin_note, decision_note FROM wx_pet_delivery_aftersales WHERE delivery_id = ?',
            [$this->deliveryId]
        );
        self::assertContains($caseId, array_map('intval', array_column($cases, 'id')));
        foreach ($cases as $case) {
            foreach (['request_message', 'user_message', 'admin_note', 'decision_note'] as $field) {
                self::assertSame('', (string) ($case[$field] ?? ''), '注销后售后案仍残留个人文本：' . $field);
            }
        }
        $this->assertManagedAuditClean();
    }

    private function publishedDelivery(): PetMaterialDelivery
    {
        $delivery = new PetMaterialDelivery($this->db,
            static function (string $key, string $content): array {
                return ['accessible' => true, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
            }, null, static function (string $material): array {
                return ['content' => $material, 'extension' => 'txt', 'content_type' => 'text/plain', 'renderer_version' => 'regression-v1'];
            });
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        self::assertSame(3, $delivery->runGenerationWorker(3)['succeeded']);
        $delivery->publishForOwner($this->deliveryId, 1, $this->owner, false);
        return $delivery;
    }

    private function localRefunds(): PetMaterialRefund
    {
        return new PetMaterialRefund($this->db, null, static function (int $id, string $number): array {
            return ['kind' => 'accepted', 'refund_no' => $number];
        });
    }

    public function testTwoAdminsApproveOnlyOneFullRefundLedger(): void
    {
        $caseId = $this->authorizeRefundCase();
        $results = $this->race([
            ['action' => 'refund', 'case_id' => $caseId, 'admin' => 'admin-one'],
            ['action' => 'refund', 'case_id' => $caseId, 'admin' => 'admin-two'],
        ]);
        self::assertSame(['accepted', 'accepted'], array_column($results, 'kind'));
        $rows = $this->db->getAllStrict('SELECT refund_no, refund_amount FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId]);
        self::assertCount(1, $rows);
        self::assertSame('138.00', $rows[0]['refund_amount']);
        self::assertSame($rows[0]['refund_no'], $results[0]['refund_no']);
        self::assertSame($rows[0]['refund_no'], $results[1]['refund_no']);
    }

    public function testVerifiedProviderReplayRacingAuthorizedRefundRetainsOneLedgerAndPaymentFacts(): void
    {
        $caseId = $this->authorizeRefundCase();
        $transactionId = 'WX_' . $this->order;
        // Two separate PHP processes/MySQL connections. Both operations refer to
        // the same intent and delivery; neither reaches a real refund provider.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $results = $this->race([
                ['action' => 'callback_replay', 'order' => $this->order, 'provider_transaction_id' => $transactionId],
                ['action' => 'refund', 'case_id' => $caseId, 'admin' => 'integration-admin'],
            ]);
            self::assertSame('managed', $results[0]['kind'], 'Verified callback replay must finish');
            self::assertFalse($results[0]['started'], 'Replay must not enqueue a new generation batch');
            self::assertSame('accepted', $results[1]['kind'], 'Refund approval must not deadlock');
            self::assertSame($transactionId, $this->db->getRowStrict(
                'SELECT provider_transaction_id FROM wx_payment_intents WHERE out_trade_no = ?', [$this->order]
            )['provider_transaction_id']);
            self::assertSame('matched', $this->db->getRowStrict(
                'SELECT status FROM wx_payment_intents WHERE out_trade_no = ?', [$this->order]
            )['status']);
            self::assertSame(1, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId]
            )['n']);
            self::assertSame(3, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$this->deliveryId]
            )['n']);
        }
    }

    public function testWorkerKilledAfterPrivateWriteRecoversLeaseAndPurgesOrphan(): void
    {
        $artifactPath = tempnam(APP_ROOT . '/tmp', 'wxc-lease-');
        self::assertIsString($artifactPath);
        $pipes = [];
        $process = null;
        try {
            $process = proc_open([PHP_BINARY, APP_ROOT . '/tests/fixtures/managed-lifecycle-race.php'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
            self::assertIsResource($process);
            stream_set_timeout($pipes[1], 15);
            fwrite($pipes[0], json_encode([
                'action' => 'generation_stop_after_store', 'artifact_path' => $artifactPath,
            ]) . "\n");
            fflush($pipes[0]);
            self::assertSame("READY\n", fgets($pipes[1]));
            fwrite($pipes[0], "GO\n");
            fflush($pipes[0]);
            self::assertSame("STORED\n", fgets($pipes[1]), 'Worker did not reach external-write boundary');
            self::assertSame('interrupted-page', file_get_contents($artifactPath));
            self::assertTrue(proc_terminate($process, 9), 'Expected to terminate worker before SQL receipt');
        } finally {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if ($status['running']) { proc_terminate($process, 9); }
                foreach ($pipes as $pipe) { fclose($pipe); }
                proc_close($process);
            }
        }
        try {
            $job = $this->db->getRowStrict(
                'SELECT id, status, attempt_count, receipt_json FROM wx_pet_delivery_jobs '
                . 'WHERE delivery_id = ? AND material = ? AND version_number = 1',
                [$this->deliveryId, 'page']
            );
            self::assertSame('running', $job['status']);
            self::assertSame(1, (int) $job['attempt_count']);
            self::assertNull($job['receipt_json']);

            $purge = $this->db->getRowStrict(
                'SELECT id, artifact_ref, status FROM wx_pet_delivery_artifact_purges '
                . 'WHERE artifact_ref LIKE ? LIMIT 1',
                ['private://pet-materials/' . $this->deliveryId . '/v1/page-%']
            );
            self::assertIsArray($purge, 'Private artifact write must have a prior durable purge reservation');
            self::assertSame('queued', $purge['status']);
            $this->db->update('wx_pet_delivery_jobs',
                ['lease_expires_at' => date('Y-m-d H:i:s', time() - 10)],
                'id = ?', [(int) $job['id']]);

            $worker = new PetMaterialDelivery($this->db,
                static function (string $key, string $content): array {
                    return ['accessible' => true, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
                },
                null,
                static function (string $material): array {
                    return ['content' => 'recovered-' . $material, 'extension' => 'txt',
                        'content_type' => 'text/plain', 'renderer_version' => 'recover-v1'];
                }
            );
            self::assertSame(1, $worker->runGenerationWorker(1)['succeeded']);
            $recovered = $this->db->getRowStrict(
                'SELECT status, attempt_count, artifact_ref, receipt_json FROM wx_pet_delivery_jobs WHERE id = ?',
                [(int) $job['id']]
            );
            self::assertSame('succeeded', $recovered['status']);
            self::assertSame(2, (int) $recovered['attempt_count']);
            self::assertNotEmpty($recovered['receipt_json']);
            self::assertNotSame($purge['artifact_ref'], $recovered['artifact_ref']);
            self::assertSame('queued', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_delivery_artifact_purges WHERE id = ?', [(int) $purge['id']]
            )['status']);
            $this->db->update('wx_pet_delivery_artifact_purges',
                ['next_attempt_at' => date('Y-m-d H:i:s', time() - 10)],
                'id = ?', [(int) $purge['id']]);
            $deleted = [];
            $purger = new PrivateArtifactPurge($this->db,
                static function (string $ref) use (&$deleted, $artifactPath): void {
                    $deleted[] = $ref;
                    if (!unlink($artifactPath)) { throw new RuntimeException('Test artifact delete failed'); }
                }
            );
            self::assertSame(1, $purger->purgeTerminatedArtifacts(1)['succeeded']);
            self::assertSame([$purge['artifact_ref']], $deleted);
            self::assertFileDoesNotExist($artifactPath);
            self::assertSame('succeeded', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_delivery_artifact_purges WHERE id = ?', [(int) $purge['id']]
            )['status']);
        } finally {
            if (is_file($artifactPath)) { unlink($artifactPath); }
        }
    }

    public function testRefundAfterSuccessorCreationRevokesEveryVersionAndCompletes(): void
    {
        $delivery = new PetMaterialDelivery($this->db,
            static function (string $key, string $content): array {
                return ['accessible' => true, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
            }, static function (): string { return 'https://example.invalid/download'; },
            static function (string $material): array {
                return ['content' => $material, 'extension' => 'txt', 'content_type' => 'text/plain', 'renderer_version' => 'race-v1'];
            }, 'integration-download-secret');
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        self::assertSame(3, $delivery->runGenerationWorker(3)['succeeded']);
        $publicId = $delivery->publishForOwner($this->deliveryId, 1, $this->owner, false)['public_id'];
        $token = $delivery->issueWorkspaceDownloadToken($this->deliveryId, 1, 'page');
        $caseId = $this->authorizeRefundCase();
        $refunds = new PetMaterialRefund($this->db, null, static function (int $id, string $number): array {
            return ['kind' => 'accepted', 'refund_no' => $number];
        });
        self::assertSame('accepted', $refunds->approveAuthorizedCase($caseId, 'admin-one')['kind']);
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '退款回执到达前的更新'], '更新');
        $row = $this->db->getRowStrict('SELECT id, refund_no FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId]);
        $execution = new ManagedRefundExecution($this->db, []);
        $result = $execution->settleFromNotify($row, $row['refund_no'], true, 'integration-provider-success');
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame('completed', $this->db->getRowStrict('SELECT status FROM wx_pet_delivery_refunds WHERE id = ?', [$row['id']])['status']);
        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById($publicId));
        self::assertSame(['kind'=>'not_found'],$delivery->loadPublicPhotoById($publicId,0,1));
        self::assertSame(0, (int) $this->db->getRowStrict(
            "SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ? AND status IN ('queued','running')", [$this->deliveryId]
        )['n']);
        self::assertSame(0, $delivery->runGenerationWorker(3)['claimed']);
        self::assertSame('REFUNDED', $execution->settleFromNotify($row, $row['refund_no'], true, 'integration-provider-success')['state']);
        $this->assertManagedAuditClean();
        $this->expectException(RuntimeException::class);
        $delivery->redeemPrivateArtifactToken($token, $this->owner);
    }

    public function testTrustedRefundSuccessSurvivesClosureFailureWithoutSecondProviderDispatch(): void
    {
        $caseId = $this->authorizeRefundCase();
        $approval = new PetMaterialRefund($this->db, null, static function (int $id, string $number): array {
            return ['kind' => 'accepted', 'refund_no' => $number];
        });
        self::assertSame('accepted', $approval->approveAuthorizedCase($caseId, 'admin-refund')['kind']);
        $row = $this->db->getRowStrict(
            'SELECT id, refund_no FROM wx_pet_delivery_refunds WHERE delivery_id = ?', [$this->deliveryId]
        );
        self::assertIsArray($row);

        $config = EnvConfig::all();
        if (!preg_match('/_test$/', (string) $config['DB_NAME'])) {
            throw new LogicException('Test-only trigger requires an isolated database');
        }
        $trigger = 'wx_test_refund_close_' . bin2hex(random_bytes(5));
        $connection = mysqli_init();
        $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
        self::assertTrue($connection->real_connect(
            $config['DB_HOST'], $config['DB_USERNAME'] ?? $config['DB_USER'],
            $config['DB_PASSWORD'] ?? $config['DB_PASS'], $config['DB_NAME'], (int) $config['DB_PORT']
        ));
        try {
            // Scoped MySQL failure: the gateway success is durable, but local
            // delivery closure fails before the refund ledger can be completed.
            self::assertTrue($connection->query(
                "CREATE TRIGGER `$trigger` BEFORE UPDATE ON wx_pet_deliveries FOR EACH ROW "
                . "BEGIN IF NEW.id = {$this->deliveryId} AND NEW.status = 'refunded' "
                . "THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic delivery close failure'; "
                . 'END IF; END'
            ));
            $first = (new ManagedRefundExecution($this->db, []))->settleFromNotify(
                $row, (string) $row['refund_no'], true, 'fake-provider-success'
            );
            self::assertSame('REFUND_RECONCILING', $first['state']);
            $stalled = $this->db->getRowStrict(
                'SELECT status, provider_refund_id, provider_succeeded_at FROM wx_pet_delivery_refunds WHERE id = ?',
                [(int) $row['id']]
            );
            self::assertSame('reconciliation_required', $stalled['status']);
            self::assertSame('fake-provider-success', $stalled['provider_refund_id']);
            self::assertNotEmpty($stalled['provider_succeeded_at']);
            $conflictingReplay = (new ManagedRefundExecution($this->db, []))->settleFromNotify(
                $row, (string) $row['refund_no'], true, 'other-provider-refund'
            );
            self::assertSame('REFUND_RECONCILING', $conflictingReplay['state']);
            self::assertSame('fake-provider-success', $this->db->getRowStrict(
                'SELECT provider_refund_id FROM wx_pet_delivery_refunds WHERE id = ?', [(int) $row['id']]
            )['provider_refund_id'], 'Conflicting replay must not replace durable refund evidence');
            self::assertNotSame('refunded', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]
            )['status']);
        } finally {
            $connection->query("DROP TRIGGER IF EXISTS `$trigger`");
            $connection->close();
        }
        // Recovery may only perform local closure; calling the gateway again
        // would be an unintended second refund for a confirmed external success.
        $gateway = new class implements RefundGateway {
            public int $calls = 0;
            public function refund(RefundIntent $intent): array
            {
                $this->calls++;
                throw new LogicException('Gateway must not be called again after success');
            }
        };
        $this->db->update('wx_pet_delivery_refunds',
            ['next_retry_at' => date('Y-m-d H:i:s', time() - 10)],
            'id = ?', [(int) $row['id']]);
        $stats = (new ManagedRefundExecution($this->db, ['wechat' => $gateway, 'alipay' => $gateway]))->retryDue(1);
        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['reconciled']);
        self::assertSame(0, $gateway->calls);
        self::assertSame('completed', $this->db->getRowStrict(
            'SELECT status FROM wx_pet_delivery_refunds WHERE id = ?', [(int) $row['id']]
        )['status']);
        self::assertSame('refunded', $this->db->getRowStrict(
            'SELECT status FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]
        )['status']);
        self::assertSame(0, (int) $this->db->getRowStrict(
            "SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ? AND status IN ('queued','running')",
            [$this->deliveryId]
        )['n']);
    }

    private function assertManagedAuditClean(): void
    {
        $tester = new Symfony\Component\Console\Tester\CommandTester(new AuditInvariantsCommand());
        $tester->execute([]);
        self::assertStringNotContainsString('[ERROR]', $tester->getDisplay());
        self::assertStringNotContainsString('[VIOLATION] managed_', $tester->getDisplay());
    }

    private function authorizeRefundCase(): int
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $sales = new PetMaterialAfterSales($this->db, 'integration-after-sales-secret');
        self::assertSame('accepted', $sales->submitForOwner($this->deliveryId, 1, $this->owner, '请人工核实无法交付')['kind']);
        $caseId = (int) $this->db->getRowStrict('SELECT id FROM wx_pet_delivery_aftersales WHERE delivery_id = ?', [$this->deliveryId])['id'];
        self::assertSame('accepted', $sales->claimForAdmin($caseId, 'admin-one')['kind']);
        self::assertSame('accepted', $sales->authorizeUnavailableForAdmin($caseId, '无法完成交付', '已核实作业终态', 'admin-one')['kind']);
        return $caseId;
    }

    /** @param array<int,array<string,mixed>> $facts @return array<int,array<string,mixed>> */
    private function race(array $facts): array
    {
        $workers = [];
        try {
            foreach ($facts as $payload) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, APP_ROOT . '/tests/fixtures/managed-lifecycle-race.php'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
                self::assertIsResource($process);
                $workers[] = ['process' => $process, 'pipes' => $pipes];
                stream_set_timeout($pipes[1], 15);
                fwrite($pipes[0], json_encode($payload) . "\n");
                fflush($pipes[0]);
                self::assertSame("READY\n", fgets($pipes[1]), 'Independent worker did not become ready');
            }
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "GO\n");
                fflush($worker['pipes'][0]);
            }
            $results = [];
            foreach ($workers as $worker) {
                $result = json_decode((string) fgets($worker['pipes'][1]), true);
                self::assertIsArray($result, 'Worker returned no bounded result');
                $results[] = $result;
            }
            return $results;
        } finally {
            foreach ($workers as $worker) {
                $status = proc_get_status($worker['process']);
                if ($status['running']) {
                    proc_terminate($worker['process']);
                }
                foreach ($worker['pipes'] as $pipe) { fclose($pipe); }
                proc_close($worker['process']);
            }
        }
    }
}

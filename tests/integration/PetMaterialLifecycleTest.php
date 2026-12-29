<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PetMaterialClaim/PetMaterialClaim.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';
require_once APP_ROOT . '/core/cli/commands/AuditInvariantsCommand.php';
require_once APP_ROOT . '/controllers/AccountController.php';
require_once APP_ROOT . '/controllers/OrderController.php';
require_once APP_ROOT . '/controllers/PosterController.php';
require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';

use Symfony\Component\Console\Tester\CommandTester;

/** Real MySQL lifecycle contracts; deterministic renderer/SMS/storage replace external I/O. */
final class PetMaterialLifecycleTest extends IntegrationTestCase
{
    private string $owner;
    private string $order;
    private string $phone = '13800138000';
    private int $deliveryId;
    private int $intentId;
    private string $otp = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        $this->beginTransaction();
        $this->owner = 'oMATERIAL_' . bin2hex(random_bytes(6));
        $this->order = date('YmdHis') . bin2hex(random_bytes(4));
        $this->db->insert('wx_users', ['openid' => $this->owner, 'username' => 'Integration Material']);
        $this->intentId = (int) $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $this->order, 'channel' => 'wechat_pay', 'amount' => '138.00',
            'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
            'provider_transaction_id' => 'WX_' . $this->order,
            'payment_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $created = $this->delivery()->createAwaitingPayment(
            $this->order, 'standard', $this->phone, $this->snapshot(), false
        );
        $this->deliveryId = $created['delivery_id'];
        $this->delivery()->confirmVerifiedPaymentIfManaged($this->order);
    }

    protected function tearDown(): void
    {
        $this->rollbackTransaction();
        parent::tearDown();
    }

    public function testReviewQueuesCanBeReadWithoutChangingDeliveryOrPayment(): void
    {
        $state = $this->deliveryState();
        foreach (['queue_pending', 'queue_failed', 'generation_failed', 'escalations_pending', 'legacy_contact', 'legacy_expiry'] as $key) {
            self::assertNotNull(AdminHealthInterface::reviewQueue($this->db, $key, 99999), $key);
        }
        self::assertSame($state, $this->deliveryState());
    }

    public function testPaidPurchaseMetricSeparatesBusinessLinesAndConfirmationDates(): void
    {
        $base = AdminHealthInterface::todayPaidGmv($this->db);
        $voucherId = $this->db->insert('wx_voucher', [
            'voucher_code' => 'XC' . strtoupper(bin2hex(random_bytes(4))),
            'user_openid' => $this->owner, 'plan_type' => 'standard', 'price' => 138,
            'out_trade_no' => $this->order, 'status' => 'pending', 'source' => 'buy',
            'purchase_time' => date('Y-m-d H:i:s'),
        ]);
        self::assertSame($base, AdminHealthInterface::todayPaidGmv($this->db), 'Managed overlap must not double-count');
        $this->db->update('wx_voucher', ['out_trade_no' => 'LEGACY_' . $this->order, 'price' => 20], 'id = ?', [$voucherId]);
        self::assertSame($base + 20, AdminHealthInterface::todayPaidGmv($this->db));
        $this->db->update('wx_voucher', ['status' => 'refunded'], 'id = ?', [$voucherId]);
        self::assertSame($base + 20, AdminHealthInterface::todayPaidGmv($this->db), 'Gross amount does not deduct refunds');
        $this->db->update('wx_payment_intents', ['payment_confirmed_at' => date('Y-m-d H:i:s', time() - 86400)], 'id = ?', [$this->intentId]);
        self::assertSame($base + 20 - 138, AdminHealthInterface::todayPaidGmv($this->db), 'Recent updated_at is not a payment date');
        $this->db->update('wx_payment_intents', ['payment_confirmed_at' => date('Y-m-d H:i:s'), 'provider_transaction_id' => null], 'id = ?', [$this->intentId]);
        self::assertSame($base + 20 - 138, AdminHealthInterface::todayPaidGmv($this->db), 'Missing provider evidence cannot contribute managed GMV');
    }

    public function testOperationalMetricsTrackAuthorizedRefundAndUncertainPaymentsWithoutWriting(): void
    {
        $collector = HealthCheck::databaseCollector($this->db, 1000);
        $base = $collector->managedDeliveryOperations();
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $caseId = $this->db->insert('wx_pet_delivery_aftersales', [
            'delivery_id' => $this->deliveryId, 'version_number' => 1, 'status' => 'pending',
            'request_message' => '请核实无法交付',
        ]);
        self::assertSame($base['managed_refund_pending'], $collector->managedDeliveryOperations()['managed_refund_pending']);
        $this->db->update('wx_pet_delivery_aftersales', [
            'status' => 'resolved', 'resolution_code' => 'unable_to_deliver', 'decision_by' => 'admin-one',
            'decision_at' => date('Y-m-d H:i:s'), 'decision_note' => '已核实作业终态',
        ], 'id = ?', [$caseId]);
        self::assertSame($base['managed_refund_pending'] + 1, $collector->managedDeliveryOperations()['managed_refund_pending']);
        $queue = (new PetMaterialRefund($this->db))->listForAdmin('pending_approval');
        self::assertSame($queue['pagination']['total'], $collector->managedDeliveryOperations()['managed_refund_pending']);
        $this->db->update('wx_payment_intents', ['status' => 'mismatched'], 'id = ?', [$this->intentId]);
        self::assertSame($base['managed_refund_pending'], $collector->managedDeliveryOperations()['managed_refund_pending']);
        self::assertSame($queue['pagination']['total'] - 1, (new PetMaterialRefund($this->db))->listForAdmin('pending_approval')['pagination']['total']);
        $this->db->update('wx_payment_intents', ['status' => 'matched'], 'id = ?', [$this->intentId]);
        $this->db->insert('wx_pet_delivery_refunds', [
            'aftersales_case_id' => $caseId, 'delivery_id' => $this->deliveryId, 'version_number' => 1,
            'payment_intent_id' => $this->intentId, 'out_trade_no' => $this->order,
            'payment_channel' => 'wechat_pay', 'provider_transaction_id' => 'WX_' . $this->order,
            'refund_amount' => '138.00', 'refund_no' => 'REFUND_' . $this->order,
            'status' => 'approved', 'approved_by' => 'admin-one', 'approved_at' => date('Y-m-d H:i:s'),
        ]);
        foreach (['reconciliation_required', 'failed_review'] as $status) {
            $this->db->update('wx_pet_delivery_refunds', ['status' => $status], 'delivery_id = ?', [$this->deliveryId]);
            $counts = $collector->managedDeliveryOperations();
            self::assertSame($base['managed_refund_pending'], $counts['managed_refund_pending']);
            self::assertSame($base['managed_refunds_attention'] + 1, $counts['managed_refunds_attention']);
        }
        $this->db->update('wx_payment_intents', ['status' => 'mismatched'], 'id = ?', [$this->intentId]);
        self::assertSame($base['payments_attention'] + 1, $collector->managedDeliveryOperations()['payments_attention']);
        $this->db->update('wx_payment_intents', ['status' => 'created', 'created_at' => date('Y-m-d H:i:s', time() - 3660)], 'id = ?', [$this->intentId]);
        self::assertSame($base['payments_attention'] + 1, $collector->managedDeliveryOperations()['payments_attention']);
        $this->db->update('wx_payment_intents', ['created_at' => date('Y-m-d H:i:s')], 'id = ?', [$this->intentId]);
        self::assertSame($base['payments_attention'], $collector->managedDeliveryOperations()['payments_attention']);
        self::assertSame('created', $this->db->getRowStrict('SELECT status FROM wx_payment_intents WHERE id = ?', [$this->intentId])['status']);
        $snapshot = RuntimeHealthSnapshot::capture($collector);
        self::assertTrue($snapshot->managedDeliveryOperations()->isAvailable(), 'Attention counts are available facts, not unavailable probes');
    }

    public function testManagedPaymentNeverBecomesHistoricalPublicPosterOrSearchCandidate(): void
    {
        $this->db->insert('wx_submitted_info', [
            'order_number' => $this->order, 'openid' => $this->owner,
            'trade_state' => 'SUCCESS', 'order_state' => 'USING',
            'pay_plan' => '138.00', 'pay_time_stamp' => time(),
            'pay_species' => 'CAT', 'pay_number' => $this->phone,
            'pay_petname' => 'Private managed pet', 'pay_photos' => '[]',
        ]);
        self::assertNull((new PublicPoster())->load($this->order), 'Managed payment must not authorize a legacy public poster');
        self::assertNotContains($this->order, (new OrderRepository($this->db))->findDueForSearchSubmit(200));
        foreach (['page', 'a4', 'phone'] as $method) {
            $response = (new PosterController(new Request()))->$method(['order' => $this->order]);
            $property = new ReflectionProperty(Response::class, 'statusCode');
            $property->setAccessible(true);
            self::assertSame(404, $property->getValue($response));
        }
        $legacy = date('YmdHis') . bin2hex(random_bytes(4));
        $this->db->insert('wx_submitted_info', [
            'order_number'=>$legacy, 'openid'=>$this->owner, 'trade_state'=>'SUCCESS', 'order_state'=>'USING',
            'pay_plan'=>'138.00', 'pay_time_stamp'=>time(), 'pay_species'=>'CAT',
            'pay_number'=>$this->phone, 'pay_photos'=>'[]',
        ]);
        self::assertNotNull((new PublicPoster())->load($legacy), 'A legitimate legacy record remains readable');
        self::assertContains($legacy, (new OrderRepository($this->db))->findDueForSearchSubmit(200));
    }

    public function testSentOtpBindsOwnerAndConsumesCandidateExactlyOnce(): void
    {
        $claim = $this->claimService();
        self::assertSame(['kind' => 'otp_sent'], $this->requestOtp($claim));
        $candidate = $this->db->getRowStrict(
            'SELECT sent_at, otp_hash FROM wx_pet_delivery_binding_candidates WHERE delivery_id = ?', [$this->deliveryId]
        );
        self::assertNotEmpty($candidate['sent_at']);
        self::assertNotSame($this->otp, $candidate['otp_hash']);
        self::assertSame(['kind' => 'claimed'], $this->consumeOtp($claim));
        self::assertSame(['kind' => 'unavailable'], $this->consumeOtp($claim));
        $row = $this->db->getRowStrict('SELECT owner_openid FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]);
        self::assertSame($this->owner, $row['owner_openid']);
        $row = $this->db->getRowStrict(
            'SELECT consumed_at, consumed_openid FROM wx_pet_delivery_binding_candidates WHERE delivery_id = ?', [$this->deliveryId]
        );
        self::assertNotEmpty($row['consumed_at']);
        self::assertSame($this->owner, $row['consumed_openid']);
    }

    public function testUnsentOrExpiredOtpCannotBindOwner(): void
    {
        $claim = $this->claimService();
        self::assertSame(['kind' => 'otp_sent'], $this->requestOtp($claim));
        $this->db->update('wx_pet_delivery_binding_candidates', ['sent_at' => null], 'delivery_id = ?', [$this->deliveryId]);
        self::assertSame(['kind' => 'unavailable'], $this->consumeOtp($claim));
        $this->db->update('wx_pet_delivery_binding_candidates', [
            'sent_at' => date('Y-m-d H:i:s'), 'expires_at' => date('Y-m-d H:i:s', time() - 1),
        ], 'delivery_id = ?', [$this->deliveryId]);
        self::assertSame(['kind' => 'unavailable'], $this->consumeOtp($claim));
        self::assertNull($this->db->getRowStrict('SELECT owner_openid FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId])['owner_openid']);
    }

    public function testWrongSessionCannotConsumeAValidOtp(): void
    {
        $claim = $this->claimService();
        self::assertSame(['kind' => 'otp_sent'], $this->requestOtp($claim));
        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $this->order, $this->phone, $this->otp, $this->owner, 'wrong-session', '127.0.0.1'
        ));
        self::assertSame(['kind' => 'claimed'], $this->consumeOtp($claim));
    }

    public function testClaimedAnonymousDeliveryIsReachableWithoutHistoricalOrder(): void
    {
        $claim = $this->claimService();
        $this->requestOtp($claim);
        self::assertSame(['kind' => 'claimed'], $this->consumeOtp($claim));
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $_SESSION['OPENID'] = $this->owner;
        $_GET = ['workspace' => '1'];
        $response = (new AccountController(new Request()))->materials();
        $status = new ReflectionProperty(Response::class, 'statusCode'); $status->setAccessible(true);
        $body = new ReflectionProperty(Response::class, 'content'); $body->setAccessible(true);
        self::assertSame(302, $status->getValue($response));
        $headers = new ReflectionProperty(Response::class, 'headers'); $headers->setAccessible(true);
        self::assertSame('/app/order?n=' . $this->order, $headers->getValue($response)['Location']);
        $_GET = ['n' => $this->order];
        $response = (new OrderController(new Request()))->detail();
        self::assertSame(200, $status->getValue($response));
        self::assertStringContainsString('团团', $body->getValue($response));
        self::assertStringContainsString('标准版', $body->getValue($response));
        self::assertStringContainsString('实付 ¥138.00', $body->getValue($response));
        self::assertStringContainsString('/app/public/ebook/FindMyCat.pdf', $body->getValue($response));
        self::assertStringNotContainsString('FindMyDog.pdf', $body->getValue($response));
        self::assertStringNotContainsString('/page/' . $this->order, $body->getValue($response));
    }

    public function testManagedOrderStaysInDetailAndSyncDoesNotApplyHistoricalClock(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $this->db->insert('wx_submitted_info', [
            'order_number' => $this->order, 'openid' => $this->owner, 'pay_number' => $this->phone,
            'pay_species' => 'CAT', 'pay_plan' => '138.00', 'vip_days' => 3,
            'order_state' => 'USING', 'order_msg' => '生效中', 'trade_state' => 'SUCCESS',
            'pay_time_stamp' => time() - 20 * 86400, 'submit_time' => date('Y-m-d H:i:s'),
        ]);
        $_SESSION['OPENID'] = $this->owner;
        $_GET = ['n' => $this->order];
        $response = (new OrderController(new Request()))->detail();
        $headers = new ReflectionProperty(Response::class, 'headers'); $headers->setAccessible(true);
        self::assertArrayNotHasKey('Location', $headers->getValue($response));
        $body = new ReflectionProperty(Response::class, 'content'); $body->setAccessible(true);
        self::assertStringContainsString('>订单详情</h1>', $body->getValue($response));
        $before = $this->db->getRowStrict('SELECT * FROM wx_submitted_info WHERE order_number = ?', [$this->order]);
        self::assertTrue(OrderBenefitService::syncOrderStatus($this->order, $this->owner)['success']);
        self::assertSame($before, $this->db->getRowStrict('SELECT * FROM wx_submitted_info WHERE order_number = ?', [$this->order]));
        self::assertNull($this->db->getRowStrict('SELECT order_number FROM wx_order_status WHERE order_number = ?', [$this->order]));
    }

    public function testClaimedOrderListUsesPaymentEvidenceAndNeverCreatesHistoricalRows(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $page = (new OrderListProjection(null, $this->delivery()))->pageForOpenid($this->owner, 'in_use', '');
        self::assertCount(1, $page['orders']);
        self::assertSame($this->order, $page['orders'][0]['order_number']);
        self::assertSame('material', $page['orders'][0]['source_type']);
        self::assertSame('正在生成', $page['orders'][0]['delivery_status_label']);
        self::assertSame([], (new OrderListProjection())->pageForOpenid('different-owner', 'all', '')['orders']);
        self::assertNull($this->db->getRowStrict('SELECT id FROM wx_submitted_info WHERE order_number = ?', [$this->order]));
        $this->db->update('wx_payment_intents', ['provider_transaction_id' => null], 'id = ?', [$this->intentId]);
        self::assertSame([], (new OrderListProjection())->pageForOpenid($this->owner, 'all', '')['orders']);
    }

    public function testPaidOrderTasksFollowTheOwnerAcrossClaimAndHistoricalOverlap(): void
    {
        $delivery = $this->publishedDelivery();
        $list = new OrderListProjection(new OrderRepository($this->db), $delivery);
        $case = $this->db->insert('wx_pet_delivery_aftersales', [
            'delivery_id' => $this->deliveryId, 'version_number' => 1, 'status' => 'pending',
            'request_message' => '请协助处理',
        ]);
        $account = AccountActionProjection::buildForOpenid($this->owner);
        self::assertSame('/app/orders?status=aftersales', $account['primary_action']['url']);
        self::assertSame(['APPLIED'], array_column($list->pageForOpenid($this->owner, 'aftersales', '')['orders'], 'aftersales_state'));
        $this->db->insert('wx_submitted_info', [
            'order_number' => $this->order, 'openid' => $this->owner, 'pay_number' => $this->phone,
            'pay_species' => 'CAT', 'pay_plan' => '138.00', 'vip_days' => 3, 'trade_state' => 'SUCCESS',
            'order_state' => 'FINISHED', 'pay_time_stamp' => time() - 20 * 86400, 'submit_time' => date('Y-m-d H:i:s'),
        ]);
        $active = $list->pageForOpenid($this->owner, 'in_use', '')['orders'];
        self::assertSame([$this->order], array_column($active, 'order_number'));
        self::assertSame('公开中', $active[0]['delivery_status_label']);
        self::assertSame([], $list->pageForOpenid($this->owner, 'finished', '')['orders']);
        $this->db->insert('wx_pet_delivery_clues', [
            'delivery_id' => $this->deliveryId, 'public_id' => $this->db->getRowStrict(
                'SELECT public_id FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]
            )['public_id'], 'visitor_hash' => str_repeat('a', 64), 'body' => '看到小猫', 'status' => 'new',
        ]);
        $account = AccountActionProjection::buildForOpenid($this->owner);
        self::assertSame(1, $account['summary']['orders_total']);
        self::assertSame(1, $account['summary']['todo_total']);
        self::assertSame('/app/orders?status=todo', $account['primary_action']['url']);
        $this->db->update('wx_pet_delivery_aftersales', ['status' => 'resolved', 'resolution_code' => 'handled'], 'id = ?', [$case]);
        self::assertSame([$this->order], array_column($list->pageForOpenid($this->owner, 'todo', '')['orders'], 'order_number'));
        $this->db->update('wx_pet_delivery_clues', ['status' => 'archived'], 'delivery_id = ?', [$this->deliveryId]);
        self::assertSame([], $list->pageForOpenid($this->owner, 'todo', '')['orders']);
        self::assertSame(['COMPLETED'], array_column($list->pageForOpenid($this->owner, 'aftersales', '')['orders'], 'aftersales_state'));

        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '新版启事'], '更正');
        $this->db->update('wx_pet_delivery_jobs', ['status' => 'failed'], 'delivery_id = ? AND version_number = ?', [$this->deliveryId, 2]);
        self::assertSame([$this->order], array_column($list->pageForOpenid($this->owner, 'todo', '')['orders'], 'order_number'));
        self::assertSame([], $list->pageForOpenid($this->owner, 'aftersales', '')['orders']);
        self::assertStringContainsString('生成失败', AccountActionProjection::buildForOpenid($this->owner)['primary_action']['label']);
        $this->db->update('wx_payment_intents', ['provider_transaction_id' => null], 'id = ?', [$this->intentId]);
        self::assertSame([], $list->pageForOpenid($this->owner, 'all', '')['orders']);
        self::assertSame(0, AccountActionProjection::buildForOpenid($this->owner)['summary']['orders_total']);
    }

    public function testRefundedCluesRemainReadableWithoutAnActionableTask(): void
    {
        $this->publishedDelivery();
        $this->db->insert('wx_pet_delivery_clues', [
            'delivery_id' => $this->deliveryId, 'public_id' => str_repeat('a', 32),
            'visitor_hash' => str_repeat('b', 64), 'body' => '看到小猫', 'status' => 'new',
        ]);
        self::assertSame('view_clues', AccountActionProjection::buildForOpenid($this->owner)['primary_action']['key']);
        $this->db->update('wx_pet_deliveries', ['status' => 'refunded', 'public_id' => null], 'id = ?', [$this->deliveryId]);
        self::assertSame(0, AccountActionProjection::buildForOpenid($this->owner)['summary']['todo_total']);
        self::assertSame([], (new OrderListProjection())->pageForOpenid($this->owner, 'todo', '')['orders']);
        self::assertCount(1, (new PetMaterialClues($this->db))->listForOwner($this->deliveryId, 1, $this->owner)['items']);
    }

    public function testFailedSuccessorCountsOnceUntilWithdrawal(): void
    {
        $delivery = $this->publishedDelivery();
        $collector = HealthCheck::databaseCollector($this->db, 1000);
        $base = $collector->managedDeliveryOperations()['generation_failed'];
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '新版启事'], '更正');
        $this->db->update('wx_pet_delivery_jobs', ['status' => 'failed'], 'delivery_id = ? AND version_number = ?', [$this->deliveryId, 2]);
        $queue = function (): array {
            return array_column(AdminHealthInterface::reviewQueue($this->db, 'generation_failed', 0)['items'], 'id');
        };
        self::assertSame($base + 1, $collector->managedDeliveryOperations()['generation_failed']);
        self::assertContains($this->deliveryId, $queue());
        $delivery->withdrawPendingUpdateForOwner($this->deliveryId, 2, $this->owner);
        self::assertSame($base, $collector->managedDeliveryOperations()['generation_failed']);
        self::assertNotContains($this->deliveryId, $queue());
    }

    public function testCrossOwnerCannotReadClaimedOrderDetails(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $other = 'oAUDIT_' . bin2hex(random_bytes(6));
        $this->db->insert('wx_users', ['openid' => $other, 'username' => 'Other owner']);
        $_SESSION['OPENID'] = $other;
        $_GET = ['n' => $this->order];
        $response = (new OrderController(new Request()))->detail();
        $headers = new ReflectionProperty(Response::class, 'headers'); $headers->setAccessible(true);
        $body = new ReflectionProperty(Response::class, 'content'); $body->setAccessible(true);
        self::assertSame('/app/public/404-cant-visit-others.html', $headers->getValue($response)['Location']);
        self::assertStringNotContainsString('团团', $body->getValue($response));
        self::assertStringNotContainsString($this->phone, $body->getValue($response));
    }

    public function testDuplicateConfirmationCreatesOnlyThreeJobsAndOneDelivery(): void
    {
        $result = $this->delivery()->confirmVerifiedPaymentIfManaged($this->order);
        self::assertFalse($result['started']);
        self::assertSame(3, (int) $this->db->getRowStrict(
            'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$this->deliveryId]
        )['n']);
        $this->expectException(Exception::class);
        $this->db->insert('wx_pet_deliveries', [
            'payment_intent_id' => $this->intentId, 'out_trade_no' => $this->order,
            'contact_phone' => $this->phone, 'plan_type' => 'standard',
        ]);
    }

    public function testMatchedAwaitingPaymentNeedsEvidenceAfterGraceAcrossAllReviewSurfaces(): void
    {
        $collector = HealthCheck::databaseCollector($this->db, 1000);
        $base = $collector->managedDeliveryOperations()['payments_attention'];
        $this->db->executeTestSql("UPDATE wx_pet_deliveries SET status = 'awaiting_payment', updated_at = NOW() - INTERVAL 1 HOUR WHERE id = ?", [$this->deliveryId]);
        $this->db->update('wx_payment_intents', ['provider_transaction_id' => null], 'id = ?', [$this->intentId]);
        self::assertSame($base, $collector->managedDeliveryOperations()['payments_attention']);
        self::assertStringNotContainsString('managed_delivery_payment_unconfirmed', $this->audit());

        foreach ([[null, true], ['', true], ['WX_' . $this->order, false], ['WX_' . $this->order, true]] as [$transaction, $confirmed]) {
            $this->db->executeTestSql(
                'UPDATE wx_payment_intents SET provider_transaction_id = ?, payment_confirmed_at = ?, updated_at = NOW() - INTERVAL 16 MINUTE WHERE id = ?',
                [$transaction, $confirmed ? date('Y-m-d H:i:s', time() - 960) : null, $this->intentId]
            );
            $missing = !$confirmed || !$transaction;
            self::assertSame($base + (int) $missing, $collector->managedDeliveryOperations()['payments_attention']);
            $details = AdminHealthInterface::paymentAttention($this->db);
            self::assertNotNull($details);
            self::assertSame($missing, in_array($this->intentId, array_column($details['items'], 'id'), true));
            self::assertStringNotContainsString($this->order, (string) json_encode($details));
            self::assertSame($missing, strpos($this->audit(), 'managed_delivery_payment_unconfirmed') !== false);
        }
        self::assertSame('awaiting_payment', $this->db->getRowStrict('SELECT status FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId])['status']);
    }

    public function testAuditDetectsMissingPaymentEvidenceWithoutFlaggingQueuedJobs(): void
    {
        self::assertStringNotContainsString('managed_', $this->audit());
        $this->db->update('wx_payment_intents', ['provider_transaction_id' => null, 'payment_confirmed_at' => null], 'id = ?', [$this->intentId]);
        // Fresh confirmation is an allowed independent-fact window.
        self::assertStringNotContainsString('managed_delivery_payment_unconfirmed', $this->audit());
        $this->db->executeTestSql('UPDATE wx_pet_deliveries SET updated_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$this->deliveryId]);
        $before = $this->db->getRowStrict('SELECT * FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]);
        $display = $this->audit();
        self::assertStringContainsString('managed_delivery_payment_unconfirmed', $display);
        self::assertSame($before, $this->db->getRowStrict('SELECT * FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]));
        self::assertStringNotContainsString($this->phone, $display);
        self::assertStringNotContainsString($this->order, $display);
    }

    public function testAuditDetectsForgedReadyStateAndMissingVersion(): void
    {
        $this->db->update('wx_pet_deliveries', ['status' => 'ready_private'], 'id = ?', [$this->deliveryId]);
        self::assertStringContainsString('managed_ready_receipts_missing', $this->audit());
        $this->db->delete('wx_pet_delivery_versions', 'delivery_id = ?', [$this->deliveryId]);
        self::assertStringContainsString('managed_delivery_current_version_missing', $this->audit());
        // Explicit account-erasure shape intentionally retains only the ledger.
        $this->db->update('wx_pet_deliveries', [
            'status' => 'closed', 'owner_openid' => null, 'contact_phone' => '', 'public_id' => null,
        ], 'id = ?', [$this->deliveryId]);
        self::assertStringNotContainsString('managed_delivery_current_version_missing', $this->audit());
    }

    public function testThreeReceiptsPublishHideCloseAndRotatePublicId(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $delivery = $this->generationService();
        self::assertSame(2, $delivery->runGenerationWorker(2)['succeeded']);
        self::assertSame('generating', $this->deliveryState());
        self::assertSame(1, $delivery->runGenerationWorker(1)['succeeded']);
        self::assertSame('ready_private', $this->deliveryState());
        $published = $delivery->publishForOwner($this->deliveryId, 1, $this->owner, true);
        $id = $published['public_id'];
        self::assertSame($this->phone, $delivery->loadPublicProjectionById($id)['contact_phone']);
        self::assertStringNotContainsString('managed_', $this->audit());
        $delivery->hidePublicContactForOwner($this->deliveryId, 1, $this->owner);
        self::assertArrayNotHasKey('contact_phone', $delivery->loadPublicProjectionById($id));
        $delivery->closePublicForOwner($this->deliveryId, 1, $this->owner);
        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById($id));
        $reopened = $delivery->reopenForOwner($this->deliveryId, 1, $this->owner, false);
        self::assertNotSame($id, $reopened['public_id']);
        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById($id));
        self::assertStringNotContainsString('managed_', $this->audit());
    }

    public function testPublicClueReachesOnlyOwnerAndClosedLinkAcceptsNoMoreWrites(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $delivery = $this->generationService();
        $delivery->runGenerationWorker(3);
        $id = $delivery->publishForOwner($this->deliveryId, 1, $this->owner, false)['public_id'];
        $clues = new PetMaterialClues($this->db);
        $visitor = hash('sha256', $id);
        self::assertFalse($clues->submitFromPublic($id, '猫', '', '', $visitor, '', true)['stored']);
        self::assertTrue($clues->submitFromPublic($id, '在南门看到它', '', '', $visitor, '', true)['stored']);
        $delivery->closePublicForOwner($this->deliveryId, 1, $this->owner);
        self::assertFalse($clues->submitFromPublic($id, '已关停', '', '', $visitor, '', true)['stored']);
        self::assertSame([], $clues->listForOwner($this->deliveryId, 1, 'different')['items']);
        $workspace = $clues->listForOwner($this->deliveryId, 1, $this->owner);
        self::assertSame(['在南门看到它'], array_column($workspace['items'], 'body'));
        self::assertTrue($this->db->inTransaction());
    }

    public function testPendingSuccessorKeepsOldPublicVersionAndAuditAcceptsIt(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $delivery = $this->generationService();
        $delivery->runGenerationWorker(3);
        $published = $delivery->publishForOwner($this->deliveryId, 1, $this->owner, false);
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '更新后的正文'], '资料更新');
        self::assertSame('请帮忙留意。', $delivery->loadPublicProjectionById($published['public_id'])['description']);
        self::assertStringNotContainsString('managed_', $this->audit());
        $delivery->runGenerationWorker(3);
        self::assertSame('请帮忙留意。', $delivery->loadPublicProjectionById($published['public_id'])['description']);
        $delivery->publishForOwner($this->deliveryId, 2, $this->owner, false);
        self::assertSame('更新后的正文', $delivery->loadPublicProjectionById($published['public_id'])['description']);
        self::assertStringNotContainsString('managed_', $this->audit());
        $this->db->delete('wx_pet_delivery_version_actions', 'delivery_id = ? AND target_version = ?', [$this->deliveryId, 2]);
        self::assertStringContainsString('managed_public_authorization_missing', $this->audit());
    }

    public function testExpiredLinkCannotPublishSuccessorBeforeCronRuns(): void
    {
        $delivery = $this->publishedDelivery();
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '新版启事'], '更正');
        self::assertSame(3, $delivery->runGenerationWorker(3)['succeeded']);
        $this->db->update('wx_pet_deliveries', ['expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [$this->deliveryId]);
        try {
            $delivery->publishForOwner($this->deliveryId, 2, $this->owner, false);
            self::fail('Cannot publish on an expired link');
        } catch (RuntimeException $error) {
            self::assertSame('pet material delivery is not ready for publication', $error->getMessage());
        }
        $old = $this->db->getRowStrict('SELECT public_id, public_version FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId]);
        self::assertSame(1, (int) $old['public_version']);
        $reopened = $delivery->reopenForOwner($this->deliveryId, 2, $this->owner, false);
        self::assertNotSame($old['public_id'], $reopened['public_id']);
        self::assertSame('新版启事', $delivery->loadPublicProjectionById($reopened['public_id'])['description']);
    }

    public function testExpiredLinkCannotAutomaticallyPublishSuccessorBeforeCronRuns(): void
    {
        $delivery = $this->publishedDelivery();
        $delivery->createAdminCandidateVersion($this->deliveryId, ['description' => '新版'], 'admin-test', 'owner_ticket', '更正', true);
        $this->db->update('wx_pet_deliveries', ['expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [$this->deliveryId]);
        self::assertSame(3, $delivery->runGenerationWorker(3)['succeeded']);
        self::assertSame(1, (int) $this->db->getRowStrict('SELECT public_version FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId])['public_version']);
    }

    public function testExpiryBlocksReadBeforeCronRuns(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $delivery = $this->generationService();
        $delivery->runGenerationWorker(3);
        $published = $delivery->publishForOwner($this->deliveryId, 1, $this->owner, true);
        $this->db->update('wx_pet_deliveries', ['expires_at' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$this->deliveryId]);
        self::assertSame('public', $this->deliveryState());
        self::assertSame(['kind' => 'not_found'], $delivery->loadPublicProjectionById($published['public_id']));
        self::assertSame(['kind'=>'not_found'],$delivery->loadPublicPhotoById($published['public_id'],0,1));
        self::assertSame(1, (new PublicExpiryMaintenance($this->db))->expireDueDeliveries());
        self::assertSame('expired', $this->deliveryState());
    }

    public function testLateWorkerCannotReplaceNewLeaseOrPublish(): void
    {
        $delivery = $this->generationService(function (string $key, string $content): array {
            $this->db->update('wx_pet_delivery_jobs', ['lease_token_hash' => str_repeat('b', 64)],
                "delivery_id = ? AND status = 'running'", [$this->deliveryId]);
            return ['accessible' => true, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
        });
        self::assertSame(0, $delivery->runGenerationWorker(1)['succeeded']);
        self::assertSame('generating', $this->deliveryState());
        $row = $this->db->getRowStrict("SELECT receipt_json, lease_token_hash FROM wx_pet_delivery_jobs WHERE delivery_id = ? AND status = 'running'", [$this->deliveryId]);
        self::assertNull($row['receipt_json']);
        self::assertSame(str_repeat('b', 64), $row['lease_token_hash']);
    }

    public function testPublicPhotographsAreOpaqueAndRecheckedAfterConcurrentClose(): void
    {
        $this->db->update('wx_pet_deliveries',['owner_openid'=>$this->owner],'id = ?',[$this->deliveryId]);
        $delivery=$this->generationService();
        $delivery->runGenerationWorker(3);
        $source='https://img.weixunchong.com/uploads/private-owner-openid/pet.png';
        $delivery->requestOwnerUpdate($this->deliveryId,$this->owner,['photos'=>[$source]],'验证公开照片');
        $delivery->runGenerationWorker(3);
        $id=$delivery->publishForOwner($this->deliveryId,2,$this->owner,true)['public_id'];
        $projection=$delivery->loadPublicProjectionById($id);
        self::assertSame(['/p/'.$id.'?photo=0&v=2'],$projection['photos']);
        self::assertStringNotContainsString('private-owner-openid',json_encode($projection));
        $reads=0;
        $reader=function (string $url) use ($source,&$reads): array {
            self::assertSame($source,$url); $reads++;
            return (new PetMaterialSourceImage())->read('/app/assets/img/banner-cat.png');
        };
        $photos=new PetMaterialDelivery($this->db,null,null,null,null,null,$reader);
        self::assertSame(['kind'=>'not_found'],$photos->loadPublicPhotoById($id,0,1));
        self::assertSame(0,$reads);
        self::assertSame('photo',$photos->loadPublicPhotoById($id,0,2)['kind']);
        self::assertSame(1,$reads);
        $closing=new PetMaterialDelivery($this->db,null,null,null,null,null,function (string $url) use ($delivery,$reader): array {
            $delivery->closePublicForOwner($this->deliveryId,2,$this->owner);
            return $reader($url);
        });
        self::assertSame(['kind'=>'not_found'],$closing->loadPublicPhotoById($id,0,2));
        self::assertSame('closed',$this->deliveryState());
        self::assertSame(['kind'=>'not_found'],$photos->loadPublicPhotoById($id,0,2));
    }

    public function testPublicReadsRequireDurableAuthorizationAndConfirmedPaymentFacts(): void
    {
        $this->db->update('wx_pet_deliveries',['owner_openid'=>$this->owner],'id = ?',[$this->deliveryId]);
        $delivery=$this->generationService(); $delivery->runGenerationWorker(3);
        $id=$delivery->publishForOwner($this->deliveryId,1,$this->owner,true)['public_id'];
        self::assertSame('public',$delivery->loadPublicProjectionById($id)['kind']);
        $this->db->update('wx_payment_intents',['payment_confirmed_at'=>null],'id = ?',[$this->intentId]);
        self::assertSame(['kind'=>'not_found'],$delivery->loadPublicProjectionById($id));
        self::assertSame(['kind'=>'not_found'],$delivery->loadPublicPhotoById($id,0,1));
        $this->db->update('wx_payment_intents',['payment_confirmed_at'=>date('Y-m-d H:i:s')],'id = ?',[$this->intentId]);
        self::assertSame('public',$delivery->loadPublicProjectionById($id)['kind']);
        $this->db->delete('wx_pet_delivery_version_actions','delivery_id = ?',[$this->deliveryId]);
        self::assertSame(['kind'=>'not_found'],$delivery->loadPublicProjectionById($id));
        self::assertSame(['kind'=>'not_found'],$delivery->loadPublicPhotoById($id,0,1));
    }

    /** @dataProvider endedPublicCycles */
    public function testR1EndedPublicCycleDoesNotFreezeSuccessorJobs(string $status, bool $immediate): void
    {
        $delivery = $this->publishedDelivery();
        $delivery->createAdminCandidateVersion($this->deliveryId, ['description' => '后继版本'], 'admin-test', 'owner_ticket', '替代', $immediate);
        $this->endPublicCycle($delivery, $status);

        self::assertSame(3, $delivery->runGenerationWorker(3)['succeeded']);
        self::assertSame($status, $this->deliveryState(), '生成完成不能撤销主人的关闭或到期决定');
        self::assertSame(1, (int) $this->db->getRowStrict('SELECT public_version FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId])['public_version']);
        self::assertTrue($delivery->reopenForOwner($this->deliveryId, 2, $this->owner, false)['published']);
    }

    public function endedPublicCycles(): array
    {
        return [
            'closed' => ['closed', false], 'recovered' => ['recovered', false], 'expired' => ['expired', false],
            'closed-immediate' => ['closed', true], 'recovered-immediate' => ['recovered', true], 'expired-immediate' => ['expired', true],
        ];
    }

    /** @dataProvider rawPublicStates */
    public function testDuePublicLinkRejectsOwnerWritesAndPollsExpiredBeforeCron(string $status): void
    {
        $delivery = $this->publishedDelivery();
        if ($status === PetMaterialDelivery::CONTACT_HIDDEN) {
            $delivery->hidePublicContactForOwner($this->deliveryId, 1, $this->owner);
        }
        $before = $this->db->getRowStrict(
            'SELECT public_id FROM wx_pet_deliveries WHERE id = ?',
            [$this->deliveryId]
        );
        $this->db->update(
            'wx_pet_deliveries',
            ['expires_at' => date('Y-m-d H:i:s', time() - 60)],
            'id = ?',
            [$this->deliveryId]
        );

        $poll = $delivery->pollPaymentStatus($this->order);
        self::assertTrue($poll['payment_confirmed']);
        self::assertSame(PetMaterialDelivery::EXPIRED, $poll['status']);
        self::assertSame('付款已确认，公开已到期，素材仍可在私有区查看', $poll['msg']);

        foreach (['markRecoveredForOwner', 'closePublicForOwner', 'hidePublicContactForOwner'] as $method) {
            try {
                $delivery->{$method}($this->deliveryId, 1, $this->owner);
                self::fail($method);
            } catch (RuntimeException $error) {
                self::assertSame('pet material public transition lost', $error->getMessage(), $method);
            }
        }
        try {
            $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '不应入队'], '到期后修改');
            self::fail('owner update');
        } catch (RuntimeException $error) {
            self::assertSame('pet material delivery cannot accept a successor version', $error->getMessage());
        }
        try {
            $delivery->createAdminCandidateVersion(
                $this->deliveryId,
                ['description' => '后台也不应入队'],
                'admin-test',
                'owner_ticket',
                '到期后修改',
                false
            );
            self::fail('admin candidate');
        } catch (RuntimeException $error) {
            self::assertSame('pet material delivery cannot accept a successor version', $error->getMessage());
        }

        $after = $this->db->getRowStrict(
            'SELECT status, current_version, public_id, expires_at FROM wx_pet_deliveries WHERE id = ?',
            [$this->deliveryId]
        );
        self::assertSame($status, $after['status']);
        self::assertSame(1, (int) $after['current_version']);
        self::assertSame($before['public_id'], $after['public_id']);
        self::assertLessThanOrEqual(time() - 30, strtotime((string) $after['expires_at']));
        self::assertSame(3, (int) $this->db->getRowStrict(
            'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?',
            [$this->deliveryId]
        )['n']);
        self::assertSame(1, (int) $this->db->getRowStrict(
            'SELECT COUNT(*) AS n FROM wx_pet_delivery_versions WHERE delivery_id = ?',
            [$this->deliveryId]
        )['n']);
        self::assertSame('expired', $delivery->loadOwnerWorkspace($this->owner)['deliveries'][0]['status']);
    }

    /** @dataProvider rawPublicStates */
    public function testR4ExpiredProjectionCanReopenBeforeCron(string $status): void
    {
        $delivery = $this->publishedDelivery();
        $this->db->update('wx_pet_deliveries', ['status' => $status, 'expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [$this->deliveryId]);
        self::assertSame('expired', $delivery->loadOwnerWorkspace($this->owner)['deliveries'][0]['status']);
        $reopened = false;
        try {
            $reopened = $delivery->reopenForOwner($this->deliveryId, 1, $this->owner, false)['published'];
        } catch (RuntimeException $error) {
        }
        self::assertTrue($reopened, '页面显示到期时，重新公开不应等待 cron');
        self::assertSame('public', $this->deliveryState());
    }

    public function rawPublicStates(): array
    {
        return [['public'], ['contact_hidden']];
    }

    public function testR5WithdrawRestoresReceiptStateAndIsAvailableInPrivateWorkspace(): void
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $delivery = $this->generationService();
        $delivery->runGenerationWorker(3);
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '失败更新'], '更正');
        $this->db->update('wx_pet_delivery_jobs', ['status' => 'failed'], 'delivery_id = ? AND version_number = ?', [$this->deliveryId, 2]);
        $this->db->update('wx_pet_deliveries', ['status' => 'generation_failed'], 'id = ?', [$this->deliveryId]);
        $delivery->withdrawPendingUpdateForOwner($this->deliveryId, 2, $this->owner);
        self::assertSame('ready_private', $this->deliveryState());
        self::assertTrue($delivery->publishForOwner($this->deliveryId, 1, $this->owner, false)['published']);
    }

    /** @dataProvider rawPublicStates */
    public function testR5WithdrawDoesNotChangePublicVisibility(string $status): void
    {
        $delivery = $this->publishedDelivery();
        $this->db->update('wx_pet_deliveries', ['status' => $status], 'id = ?', [$this->deliveryId]);
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '待撤回'], '更正');
        $delivery->withdrawPendingUpdateForOwner($this->deliveryId, 2, $this->owner);
        self::assertSame($status, $this->deliveryState());
    }

    public function testR6ReopenRecordsOwnerConsentForNeverPublishedSuccessor(): void
    {
        $delivery = $this->publishedDelivery();
        $delivery->requestOwnerUpdate($this->deliveryId, $this->owner, ['description' => '首次公开的后继版本'], '更正');
        $delivery->runGenerationWorker(3);
        $delivery->closePublicForOwner($this->deliveryId, 2, $this->owner);
        $reopened = $delivery->reopenForOwner($this->deliveryId, 2, $this->owner, false);
        self::assertSame('public', $delivery->loadPublicProjectionById($reopened['public_id'])['kind']);
        $action = $this->db->getRowStrict("SELECT actor_kind, actor FROM wx_pet_delivery_version_actions WHERE delivery_id = ? AND target_version = 2 AND action = 'publish'", [$this->deliveryId]);
        self::assertSame(['actor_kind' => 'owner', 'actor' => $this->owner], $action);
        self::assertStringNotContainsString('managed_', $this->audit());
    }

    private function publishedDelivery(): PetMaterialDelivery
    {
        $this->db->update('wx_pet_deliveries', ['owner_openid' => $this->owner], 'id = ?', [$this->deliveryId]);
        $delivery = $this->generationService();
        self::assertSame(3, $delivery->runGenerationWorker(3)['succeeded']);
        $delivery->publishForOwner($this->deliveryId, 1, $this->owner, false);
        return $delivery;
    }

    private function endPublicCycle(PetMaterialDelivery $delivery, string $status): void
    {
        if ($status === 'closed') {
            $delivery->closePublicForOwner($this->deliveryId, 2, $this->owner);
        } elseif ($status === 'recovered') {
            $delivery->markRecoveredForOwner($this->deliveryId, 2, $this->owner);
        } else {
            $this->db->update('wx_pet_deliveries', ['expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [$this->deliveryId]);
            (new PublicExpiryMaintenance($this->db))->expireDueDeliveries();
        }
    }

    private function generationService(?callable $writer = null): PetMaterialDelivery
    {
        return new PetMaterialDelivery($this->db,
            $writer ?? static function (string $key, string $content): array {
                return ['accessible' => true, 'ref' => 'private://' . $key, 'bytes' => strlen($content)];
            },
            static function (): string { return 'https://example.invalid/private-download'; },
            static function (string $material, array $snapshot): array {
                return ['content' => $material . json_encode($snapshot), 'extension' => 'txt',
                    'content_type' => 'text/plain', 'renderer_version' => 'integration-v1'];
            }, 'integration-download-secret');
    }

    private function deliveryState(): string
    {
        return $this->db->getRowStrict('SELECT status FROM wx_pet_deliveries WHERE id = ?', [$this->deliveryId])['status'];
    }

    private function audit(): string
    {
        $tester = new CommandTester(new AuditInvariantsCommand());
        $tester->execute([]);
        self::assertStringNotContainsString('[ERROR]', $tester->getDisplay());
        return $tester->getDisplay();
    }

    private function claimService(): PetMaterialClaim
    {
        return new PetMaterialClaim($this->db, function (string $phone, string $otp): array {
            $this->otp = $otp;
            return ['success' => true];
        }, 'integration-claim-secret');
    }

    private function requestOtp(PetMaterialClaim $claim): array
    {
        return $claim->requestOtp($this->order, $this->phone, $this->owner, 'material-session', '127.0.0.1');
    }

    private function consumeOtp(PetMaterialClaim $claim): array
    {
        return $claim->claim($this->order, $this->phone, $this->otp, $this->owner, 'material-session', '127.0.0.1');
    }

    private function delivery(): PetMaterialDelivery
    {
        return new PetMaterialDelivery($this->db, null, null, null, 'integration-download-secret');
    }

    private function snapshot(): array
    {
        return [
            'species' => 'CAT', 'pet_name' => '团团', 'description' => '请帮忙留意。',
            'contact_name' => '测试用户', 'contact_phone' => $this->phone,
            'photos' => ['https://example.invalid/pet.png'],
        ];
    }
}

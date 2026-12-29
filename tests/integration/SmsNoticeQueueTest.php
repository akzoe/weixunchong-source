<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/SmsDelivery/SmsDelivery.php';

final class SmsNoticeQueueTest extends IntegrationTestCase
{
    private array $previousEnv;
    private string $owner;
    private string $order;
    private string $phone;
    private int $delivery;
    private int $intent;
    private PetMaterialDelivery $materials;
    private SmsNoticeQueue $worker;
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::override('SMS_PROVIDER', 'tencent');
        EnvConfig::override('SMS_SERVICE_NOTICES_ENABLED', true);
        EnvConfig::override('SMS_TENCENT_SDK_APP_ID', '1401240538');
        $this->owner = 'sms_' . bin2hex(random_bytes(8));
        $this->order = 'SMS' . bin2hex(random_bytes(8));
        $this->phone = '138' . random_int(10000000, 99999999);
        $this->db->insert('wx_users', ['openid' => $this->owner, 'username' => '通知测试']);
        $this->intent = (int) $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $this->order, 'channel' => 'wechat_pay', 'amount' => '138.00',
            'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
            'provider_transaction_id' => 'WX' . $this->order, 'payment_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->materials = new PetMaterialDelivery($this->db);
        $this->delivery = $this->materials->createAwaitingPayment($this->order, 'standard', $this->phone, [
            'species' => 'CAT', 'pet_name' => '团团', 'description' => '请帮忙留意。',
            'contact_name' => '测试用户', 'contact_phone' => $this->phone, 'photos' => ['https://example.invalid/pet.png'],
        ], false, $this->owner)['delivery_id'];
        $this->worker = new SmsNoticeQueue($this->db, function (string $phone, string $template): array {
            $this->sent[] = [$phone, $template];
            return ['success' => true];
        });
    }

    protected function tearDown(): void
    {
        $this->rollbackTransaction();
        EnvConfig::setForTesting($this->previousEnv);
        foreach (['wx_pet_delivery_clues', 'wx_pet_delivery_aftersales', 'wx_pet_delivery_refunds',
            'wx_pet_delivery_jobs', 'wx_pet_delivery_versions'] as $table) {
            $this->db->delete($table, 'delivery_id = ?', [$this->delivery]);
        }
        $this->db->delete('wx_pet_deliveries', 'id = ?', [$this->delivery]);
        $this->db->delete('wx_payment_intents', 'id = ?', [$this->intent]);
        $this->db->delete('wx_refund_requests', 'user_openid = ?', [$this->owner]);
        $this->db->delete('wx_voucher', 'user_openid = ?', [$this->owner]);
        $this->db->delete('wx_users', 'openid = ?', [$this->owner]);
        $this->truncate('wx_sms_notices');
        parent::tearDown();
    }

    public function testOuterRollbackDropsNoticeAndReplayedPaymentSendsOnlyOnce(): void
    {
        $this->beginTransaction();
        $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        self::assertSame([], $this->db->getAllStrict('SELECT id FROM wx_sms_notices'));
        $this->db->rollback();
        $this->db->runInTransaction(static function (): void {});
        self::assertSame([], $this->db->getAllStrict('SELECT id FROM wx_sms_notices'));
        $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::SUBMITTED, $this->delivery);
        self::assertSame(1, $this->worker->process(10)['accepted']);
        self::assertSame(0, $this->worker->process(10)['accepted']);
        self::assertSame([[$this->phone, 'delivery_submitted']], $this->sent);
    }

    public function testNewClueNeverUsesVisitorPhoneAndCloseInvalidatesQueuedClues(): void
    {
        $public = bin2hex(random_bytes(16));
        $this->db->update('wx_pet_deliveries', ['status' => 'public', 'public_id' => $public, 'public_version' => 1],
            'id = ?', [$this->delivery]);
        $clues = new PetMaterialClues($this->db);
        $submit = static function (bool $challenge) use ($clues, $public): bool {
            return $clues->submitFromPublic($public, '附近见到相似的小猫', '13900000111', '', hash('sha256', $public), '', $challenge)['stored'];
        };
        self::assertFalse($submit(false));
        self::assertTrue($submit(true));
        self::assertTrue($submit(true));
        $stats = $this->worker->process(10);
        self::assertSame(1, $stats['accepted']);
        self::assertSame(1, $stats['skipped']);
        self::assertTrue($submit(true));
        $this->materials->closePublicForOwner($this->delivery, 1, $this->owner);
        self::assertSame(1, $this->worker->process(10)['skipped']);
        self::assertSame([[$this->phone, 'delivery_new_clue'], [$this->phone, 'delivery_closed']], $this->sent);
    }

    public function testChangedContactAndMissingPaymentEvidenceSuppressNotices(): void
    {
        $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        $this->db->update('wx_pet_deliveries', ['contact_phone' => '13900000111'], 'id = ?', [$this->delivery]);
        self::assertSame(1, $this->worker->process(10)['skipped']);
        $this->db->update('wx_pet_deliveries', ['contact_phone' => $this->phone, 'status' => 'public'], 'id = ?', [$this->delivery]);
        $this->materials->closePublicForOwner($this->delivery, 1, $this->owner);
        $this->db->update('wx_payment_intents', ['status' => 'mismatched'], 'id = ?', [$this->intent]);
        self::assertSame(1, $this->worker->process(10)['skipped']);
        self::assertSame([], $this->sent);
    }

    public function testResolvedCaseAndManagedRefundNeedDistinctFinalFacts(): void
    {
        $this->db->update('wx_pet_deliveries', ['status' => 'generation_failed'], 'id = ?', [$this->delivery]);
        $case = (int) $this->db->insert('wx_pet_delivery_aftersales', [
            'delivery_id' => $this->delivery, 'version_number' => 1, 'status' => 'processing', 'request_message' => '尚未完成',
        ]);
        $sales = new PetMaterialAfterSales($this->db);
        self::assertSame('accepted', $sales->authorizeUnavailableForAdmin($case, '无法交付', '审核记录', 'admin')['kind']);
        self::assertSame(1, $this->worker->process(10)['accepted']);
        $number = 'RF' . $this->order;
        $id = (int) $this->db->insert('wx_pet_delivery_refunds', [
            'aftersales_case_id' => $case, 'delivery_id' => $this->delivery, 'version_number' => 1,
            'payment_intent_id' => $this->intent, 'out_trade_no' => $this->order, 'payment_channel' => 'wechat',
            'provider_transaction_id' => 'WX' . $this->order, 'refund_amount' => '138.00', 'refund_no' => $number,
            'status' => 'refunding', 'approved_by' => 'admin', 'approved_at' => date('Y-m-d H:i:s'),
        ]);
        self::assertSame(0, $this->worker->process(10)['accepted']);
        $refund = new ManagedRefundExecution($this->db, []);
        $result = $refund->settleFromNotify(['id' => $id, 'status' => 'refunding'], $number, true, 'verified');
        self::assertSame('REFUNDED', $result['state']);
        $refund->settleFromNotify(['id' => $id, 'status' => 'completed'], $number, true, 'verified');
        self::assertSame(1, $this->worker->process(10)['accepted']);
        self::assertSame([[$this->phone, 'aftersales_result'], [$this->phone, 'refund_succeeded']], $this->sent);
    }

    public function testUsedVoucherPartialRefundSeparatesIntakeFromCompletion(): void
    {
        $code = 'XC' . bin2hex(random_bytes(5));
        $voucher = (int) $this->db->insert('wx_voucher', [
            'voucher_code' => $code, 'user_openid' => $this->owner, 'user_phone' => $this->phone,
            'price' => 138, 'plan_type' => 'standard', 'out_trade_no' => 'V' . $this->order, 'status' => 'used',
            'purchase_time' => date('Y-m-d H:i:s'), 'expire_time' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $request = (new RefundRequestRepository($this->db))->insertPending($voucher, $code, $this->owner, $this->phone, '部分退款', 20);
        self::assertSame(1, $this->worker->process(10)['accepted']);
        $this->db->update('wx_refund_requests', ['status' => 'refunding', 'refund_no' => 'R' . $this->order], 'id = ?', [$request]);
        $intent = new RefundIntent(RefundIntent::NOTIFY_COMPLETE, $request, ['id' => $voucher], 'R' . $this->order, 20);
        $refunds = new RefundExecutionService($this->db, []);
        $refunds->completeFromNotify($intent, true, '');
        $refunds->completeFromNotify($intent, true, '');
        self::assertSame(1, $this->worker->process(10)['accepted']);
        self::assertSame([[$this->phone, 'refund_received'], [$this->phone, 'refund_succeeded']], $this->sent);
    }

    public function testInactiveAccountAndOldNoticeDoNotSend(): void
    {
        $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        $this->db->update('wx_users', ['username' => '已注销'], 'openid = ?', [$this->owner]);
        self::assertSame(1, $this->worker->process(10)['skipped']);
        $this->db->update('wx_users', ['username' => '通知测试'], 'openid = ?', [$this->owner]);
        $this->db->update('wx_sms_notices', ['created_at' => date('Y-m-d H:i:s', time() - 3700), 'status' => 'queued'],
            'event_type = ? AND source_id = ?', [SmsDelivery::SUBMITTED, $this->delivery]);
        self::assertSame(1, $this->worker->process(10)['skipped']);
        self::assertSame([], $this->sent);
    }

    public function testHookFailureAfterCommitDoesNotFailPurchaseOrDiscardOtherHooks(): void
    {
        $this->db->runInTransaction(function (): void {
            $this->db->afterCommit(static function (): void { throw new RuntimeException('test hook failure'); });
            $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        });
        self::assertSame(1, $this->worker->process(10)['accepted']);
        self::assertFalse($this->db->inTransaction());
    }

    public function testLocalRateLimitDefersButUncertainSendNeverRepeats(): void
    {
        $this->materials->confirmVerifiedPaymentIfManaged($this->order);
        $calls = 0;
        $worker = new SmsNoticeQueue($this->db, static function () use (&$calls): array {
            return ['reason' => ++$calls === 1 ? 'rate_limited' : 'curl_or_http_error'];
        });
        self::assertSame(1, $worker->process(10)['deferred']);
        self::assertSame(0, $worker->process(10)['unknown']);
        $this->db->update('wx_sms_notices', ['available_at' => date('Y-m-d H:i:s', time() - 1)], 'status = ?', ['queued']);
        self::assertSame(1, $worker->process(10)['unknown']);
        self::assertSame(0, $worker->process(10)['unknown']);
        self::assertSame(2, $calls);
    }
}

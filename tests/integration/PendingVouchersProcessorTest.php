<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/PendingVouchersProcessor.php';

/**
 * PendingVouchersProcessor 集成测试
 *
 * 覆盖：
 *  - 成功补发：pending → processed，并在 wx_voucher 中新增卡券
 *  - 幂等补发：同 transaction_id 已存在卡券 → is_reprint，仍标记 processed
 *  - 失败重试：金额非法 → retry_count+1、next_retry_at 设置、status 仍 pending
 *  - 重试耗尽：retry_count 达 MAX_RETRIES → status=failed，exhausted 计数
 *  - 批量过滤：future next_retry_at 不被本批取出
 */
final class PendingVouchersProcessorTest extends IntegrationTestCase
{
    private string $openid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openid = 'oPV_' . bin2hex(random_bytes(6));
        // 隔离：只清空本次测试相关数据
        $this->db->executeTestSql("DELETE FROM wx_pending_vouchers WHERE transaction_id LIKE 'TEST_PV_%'");
        $this->db->executeTestSql("DELETE FROM wx_voucher WHERE wx_transaction_id LIKE 'TEST_PV_%'");
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '补偿队列测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
    }

    protected function tearDown(): void
    {
        $this->db->executeTestSql("DELETE FROM wx_pending_vouchers WHERE transaction_id LIKE 'TEST_PV_%'");
        $this->db->executeTestSql("DELETE FROM wx_voucher WHERE wx_transaction_id LIKE 'TEST_PV_%'");
        $this->db->executeTestSql('DELETE FROM wx_drafts WHERE user_openid = ?', [$this->openid]);
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
        parent::tearDown();
    }

    /** 插入 wx_pending_vouchers 一行并返回 id */
    private function insertPending(array $overrides = []): int
    {
        $row = array_merge([
            'transaction_id' => 'TEST_PV_' . bin2hex(random_bytes(8)),
            'out_trade_no' => date('YmdHis') . bin2hex(random_bytes(4)),
            'openid' => $this->openid,
            'amount' => 138.00,
            'source' => 'wechat_pay',
            'callback_data' => '{}',
            'retry_count' => 0,
            'status' => 'pending',
            'next_retry_at' => null,
        ], $overrides);
        return (int) $this->db->insert('wx_pending_vouchers', $row);
    }

    private function insertActiveDraft(): int
    {
        return (int) $this->db->insert('wx_drafts', [
            'user_openid' => $this->openid,
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => '{}',
            'preview_image' => null,
            'status' => 'active',
        ]);
    }

    public function testSuccessfulReplay(): void
    {
        $id = $this->insertPending(['amount' => 138.00]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['processed']);
        self::assertGreaterThanOrEqual(1, $stats['success']);

        $row = $this->db->getRow('SELECT status, processed_at FROM wx_pending_vouchers WHERE id = ?', [$id]);
        self::assertSame('processed', $row['status']);
        self::assertNotNull($row['processed_at']);

        $txn = $this->db->getRow('SELECT transaction_id FROM wx_pending_vouchers WHERE id = ?', [$id])['transaction_id'];
        $voucher = $this->db->getRow('SELECT voucher_code FROM wx_voucher WHERE wx_transaction_id = ?', [$txn]);
        self::assertNotNull($voucher, '应在 wx_voucher 中创建卡券');
        self::assertMatchesRegularExpression('/^XC[A-Z0-9]{8}$/', $voucher['voucher_code']);
    }

    public function testWechatReplayKeepsAttachFields(): void
    {
        $txn = 'TEST_PV_' . bin2hex(random_bytes(8));
        $draftId = $this->insertActiveDraft();
        $id = $this->insertPending([
            'transaction_id' => $txn,
            'amount' => 198.00,
            'callback_data' => json_encode([
                'attach' => 'p=13800138000&au=1&sp=cat&d=' . $draftId,
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['success']);
        $pending = $this->db->getRow('SELECT status FROM wx_pending_vouchers WHERE id = ?', [$id]);
        self::assertSame('processed', $pending['status']);

        $voucher = $this->db->getRow(
            'SELECT user_phone, auto_use, auto_use_species, draft_id FROM wx_voucher WHERE wx_transaction_id = ?',
            [$txn]
        );
        self::assertSame('13800138000', $voucher['user_phone']);
        self::assertSame(1, (int) $voucher['auto_use']);
        self::assertSame('CAT', $voucher['auto_use_species']);
        self::assertSame($draftId, (int) $voucher['draft_id']);
    }

    public function testAlipayReplayKeepsPassbackFields(): void
    {
        $txn = 'TEST_PV_' . bin2hex(random_bytes(8));
        $draftId = $this->insertActiveDraft();
        $id = $this->insertPending([
            'transaction_id' => $txn,
            'openid' => '',
            'source' => 'alipay',
            'amount' => 198.00,
            'callback_data' => json_encode([
                'passback_params' => urlencode('p=13900139000&au=1&sp=dog&d=' . $draftId),
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['success']);
        $pending = $this->db->getRow('SELECT status FROM wx_pending_vouchers WHERE id = ?', [$id]);
        self::assertSame('processed', $pending['status']);

        $voucher = $this->db->getRow(
            'SELECT user_openid, user_phone, auto_use, auto_use_species, draft_id, payment_channel FROM wx_voucher WHERE wx_transaction_id = ?',
            [$txn]
        );
        self::assertSame($this->openid, $voucher['user_openid']);
        self::assertSame('13900139000', $voucher['user_phone']);
        self::assertSame(1, (int) $voucher['auto_use']);
        self::assertSame('DOG', $voucher['auto_use_species']);
        self::assertSame($draftId, (int) $voucher['draft_id']);
        self::assertSame('alipay', $voucher['payment_channel']);
    }

    public function testReplayKeepsTopLevelCallbackPhone(): void
    {
        $txn = 'TEST_PV_' . bin2hex(random_bytes(8));
        $id = $this->insertPending([
            'transaction_id' => $txn,
            'openid' => '',
            'source' => 'alipay',
            'amount' => 198.00,
            'callback_data' => json_encode([
                'phone' => '13700137000',
                'auto_use' => 1,
                'species' => 'dog',
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['success']);
        $pending = $this->db->getRow('SELECT status FROM wx_pending_vouchers WHERE id = ?', [$id]);
        self::assertSame('processed', $pending['status']);

        $voucher = $this->db->getRow(
            'SELECT user_phone, auto_use, auto_use_species FROM wx_voucher WHERE wx_transaction_id = ?',
            [$txn]
        );
        self::assertSame('13700137000', $voucher['user_phone']);
        self::assertSame(1, (int) $voucher['auto_use']);
        self::assertSame('DOG', $voucher['auto_use_species']);
    }

    public function testIdempotentReprintMarksProcessed(): void
    {
        // 先直接创建一个卡券
        $txn = 'TEST_PV_' . bin2hex(random_bytes(8));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $first = VoucherService::createVoucher($this->openid, 138.0, $txn, 'wechat_pay', $order, '127.0.0.1');
        self::assertTrue($first['success']);

        // 再在补偿队列中插入同 transaction_id → 处理时应识别为已存在（is_reprint）
        $id = $this->insertPending(['transaction_id' => $txn, 'out_trade_no' => $order]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['success']);
        $row = $this->db->getRow('SELECT status FROM wx_pending_vouchers WHERE id = ?', [$id]);
        self::assertSame('processed', $row['status'], '幂等补发也应标记 processed');
    }

    public function testFailureIncrementsRetryAndSchedulesNext(): void
    {
        // amount=99 非法套餐金额 → createVoucher 成功返回但 validatePaymentAmount 失败
        // 实际上 amount=99 不在套餐白名单，getPlanTypeByPrice 返回 null，attemptCreateVoucher 抛异常
        // attemptCreateVoucher rollback 返回 ['success'=>false]，processOne 进入失败分支
        $id = $this->insertPending(['amount' => 99.00, 'retry_count' => 0]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['failed']);
        $row = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at, last_error FROM wx_pending_vouchers WHERE id = ?',
            [$id]
        );
        self::assertSame('pending', $row['status']);
        self::assertSame(1, (int) $row['retry_count']);
        self::assertNotNull($row['next_retry_at']);
        self::assertNotEmpty($row['last_error']);
    }

    public function testRetryExhaustedMarksFailed(): void
    {
        // retry_count=4 + 失败一次 = 5 (MAX_RETRIES) → exhausted
        $id = $this->insertPending(['amount' => 99.00, 'retry_count' => 4]);

        $stats = PendingVouchersProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['exhausted']);
        $row = $this->db->getRow(
            'SELECT status, retry_count FROM wx_pending_vouchers WHERE id = ?',
            [$id]
        );
        self::assertSame('failed', $row['status']);
        self::assertSame(5, (int) $row['retry_count']);
    }

    public function testFutureNextRetryIsSkipped(): void
    {
        // next_retry_at 设置在未来 → 不应被本批次取出
        $future = date('Y-m-d H:i:s', time() + 3600);
        $id = $this->insertPending([
            'amount' => 138.00,
            'next_retry_at' => $future,
        ]);

        PendingVouchersProcessor::run(10);

        $row = $this->db->getRow(
            'SELECT status, retry_count FROM wx_pending_vouchers WHERE id = ?',
            [$id]
        );
        self::assertSame('pending', $row['status'], 'future next_retry_at 应保持 pending');
        self::assertSame(0, (int) $row['retry_count']);
    }
}

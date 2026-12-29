<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/Submission/SubmissionService.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/core/Request.php';

/**
 * SubmissionService 集成测试
 *
 * 覆盖：
 *  - 正常核销：pending 卡券 → 创建订单 + 卡券状态 used
 *  - 未指定 code 且无可用卡券 → 抛异常"未找到可用卡券"
 *  - 指定不存在 code → 抛异常"卡券不存在或不属于您"
 *  - 指定已使用 code → VoucherService::assertPending 抛异常
 *  - 多张 pending 卡券未指定 code → 抛异常 MULTIPLE_PENDING_VOUCHERS:... (M6)
 */
final class SubmissionServiceTest extends IntegrationTestCase
{
    private string $openid;
    private array $draftIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openid = 'oSUB_' . bin2hex(random_bytes(6));
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '核销测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        // 清理可能残留的 $_POST / $_GET
        $_POST = [];
        $_GET = [];
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->draftIds as $draftId) {
                $this->db->executeTestSql('DELETE FROM wx_drafts WHERE id = ? AND user_openid = ?', [(int) $draftId, $this->openid]);
            }
            $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
        }
        $this->draftIds = [];
        $_POST = [];
        $_GET = [];
        parent::tearDown();
    }

    /** 创建一张 pending 卡券并返回 voucher_code */
    private function makePendingVoucher(float $amount = 138.0): string
    {
        $txn = 'TEST_SUB_' . bin2hex(random_bytes(8));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $result = VoucherService::createVoucher($this->openid, $amount, $txn, 'wechat_pay', $order, '127.0.0.1');
        self::assertTrue($result['success'], '前置：卡券应创建成功');
        return $result['voucher_code'];
    }

    private function createActiveDraft(): int
    {
        $draftId = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $this->openid,
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => json_encode(['name' => '小白'], JSON_UNESCAPED_UNICODE),
            'status' => 'active',
        ]);
        $this->draftIds[] = $draftId;
        return $draftId;
    }

    /** 填充合法的核销表单 $_POST */
    private function fillValidForm(string $code): void
    {
        $_POST = [
            'voucher_code' => $code,
            'species' => 'cat',
            'phone' => '13800138000',
            'contact_phone' => '13800138000',
            'lost_area' => '上海市浦东新区',
            'lost_location' => '陆家嘴中心绿地',
            'lost_time' => date('Y-m-d'),
            'pet_name' => '小白',
            'breed' => '中华田园',
            'gender' => '公',
            'size' => '小型',
            'color' => '白色',
            'name' => '张三',
            'pet_feature' => '左耳有黑点',
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ];
    }

    public function testSuccessfulRedeem(): void
    {
        $code = $this->makePendingVoucher(138.0);
        $this->fillValidForm($code);

        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        self::assertTrue($result['success']);
        self::assertNotEmpty($result['order_number']);
        self::assertMatchesRegularExpression('/^\d{14}[0-9a-f]{16}$/', $result['order_number']);
        // Batch D (2026-04-24)：progress 页已合并到 detail；SubmissionService 直接跳 detail
        self::assertStringContainsString('/app/order', $result['redirect']);
        self::assertStringContainsString('n=' . $result['order_number'], $result['redirect']);

        // 卡券应标记 used
        $v = $this->db->getRow('SELECT status, order_id FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertSame('used', $v['status']);
        self::assertNotEmpty($v['order_id']);

        // 订单应创建
        $order = $this->db->getRow('SELECT order_state FROM wx_submitted_info WHERE order_number = ?', [$result['order_number']]);
        self::assertSame('USING', $order['order_state']);
    }

    /**
     * #410：提交已立待支付订单时，卡券核销复用同一订单行而不是另立新单。
     * 卡券的 out_trade_no 即提交时的订单号。
     */
    public function testRedeemReusesPendingOrderCreatedAtSubmit(): void
    {
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $this->db->insert('wx_submitted_info', [
            'order_number' => $orderNumber,
            'openid' => $this->openid,
            'pay_number' => '13800138000',
            'pay_plan' => 138.0,
            'vip_days' => 3,
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s'),
            'order_state' => 'PENDINGPAY',
            'order_msg' => '待付款',
            'pay_petname' => '旧表单值',
            'trade_state' => 'PENDING',
        ]);

        $txn = 'TEST_SUB_' . bin2hex(random_bytes(8));
        $voucher = VoucherService::createVoucher($this->openid, 138.0, $txn, 'wechat_pay', $orderNumber, '127.0.0.1');
        self::assertTrue($voucher['success'], '前置：卡券创建成功');
        $this->fillValidForm($voucher['voucher_code']);

        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        self::assertTrue($result['success']);
        self::assertSame($orderNumber, $result['order_number'], '核销必须复用提交订单号，不得另立订单');

        $rows = $this->db->getAll(
            'SELECT order_number FROM wx_submitted_info WHERE openid = ?',
            [$this->openid]
        );
        self::assertSame([$orderNumber], array_column($rows, 'order_number'), '同一笔购买不得出现两条订单');

        $order = $this->db->getRow(
            'SELECT id, order_state, pay_petname, trade_state, pay_time_stamp FROM wx_submitted_info WHERE order_number = ?',
            [$orderNumber]
        );
        self::assertSame('USING', $order['order_state']);
        self::assertSame('SUCCESS', $order['trade_state']);
        self::assertGreaterThan(0, (int) $order['pay_time_stamp']);
        self::assertSame('小白', $order['pay_petname'], '核销表单数据应覆盖待支付占位行');

        $v = $this->db->getRow('SELECT status, order_id FROM wx_voucher WHERE voucher_code = ?', [$voucher['voucher_code']]);
        self::assertSame('used', $v['status']);
        self::assertSame((int) $order['id'], (int) $v['order_id'], '卡券必须绑定到复用的订单行');

        $this->db->executeTestSql('DELETE FROM wx_voucher WHERE voucher_code = ?', [$voucher['voucher_code']]);
        $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
    }

    public function testRedeemVoucherMarksLinkedActiveDraftConverted(): void
    {
        $draftId = $this->createActiveDraft();
        $txn = 'TEST_SUB_' . bin2hex(random_bytes(8));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $voucher = VoucherService::createVoucher(
            $this->openid,
            138.0,
            $txn,
            'wechat_pay',
            $order,
            '127.0.0.1',
            '',
            ['draft_id' => $draftId]
        );
        self::assertTrue($voucher['success'], '前置：关联草稿卡券应创建成功');
        $this->fillValidForm($voucher['voucher_code']);

        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        self::assertTrue($result['success']);
        $draft = $this->db->getRow('SELECT status FROM wx_drafts WHERE id = ?', [$draftId]);
        self::assertSame('converted', $draft['status']);
    }

    /** 新字段：contact_name 优先写入 pay_name，兼容旧 name 字段 */
    public function testRedeemWithContactNameField(): void
    {
        $code = $this->makePendingVoucher(138.0);
        $this->fillValidForm($code);
        // 同时提供 contact_name 和 name，contact_name 应优先
        $_POST['contact_name'] = '张先生';
        $_POST['name'] = '李四';

        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        self::assertTrue($result['success']);
        $row = $this->db->getRow('SELECT pay_name FROM wx_submitted_info WHERE order_number = ?', [$result['order_number']]);
        self::assertSame('张先生', $row['pay_name']);
    }

    /** 旧字段兼容：仅提供 name 时仍能写入 pay_name */
    public function testRedeemLegacyNameFieldFallback(): void
    {
        $code = $this->makePendingVoucher(138.0);
        $this->fillValidForm($code);
        unset($_POST['contact_name']);
        $_POST['name'] = '王先生';

        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        $row = $this->db->getRow('SELECT pay_name FROM wx_submitted_info WHERE order_number = ?', [$result['order_number']]);
        self::assertSame('王先生', $row['pay_name']);
    }

    /** 称呼可选：为空也应核销成功，pay_name 为空字符串 */
    public function testRedeemContactNameOptional(): void
    {
        $code = $this->makePendingVoucher(138.0);
        $this->fillValidForm($code);
        unset($_POST['name']);
        // 不设 contact_name

        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        self::assertTrue($result['success']);
        $row = $this->db->getRow('SELECT pay_name FROM wx_submitted_info WHERE order_number = ?', [$result['order_number']]);
        self::assertSame('', (string)$row['pay_name']);
    }

    public function testRedeemWithoutAnyVoucherThrows(): void
    {
        $_POST = ['species' => 'cat']; // 无 voucher_code 也无 pending 卡券

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('未找到可用卡券');

        SubmissionService::redeemVoucher($this->openid, new Request());
    }

    public function testRedeemWithNonexistentCodeThrows(): void
    {
        $this->fillValidForm('XCZZZZZZZZ'); // 不存在的 code

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(SubmissionService::FAILURE_VOUCHER_UNAVAILABLE);

        SubmissionService::redeemVoucher($this->openid, new Request());
    }

    public function testRedeemAlreadyUsedVoucherThrows(): void
    {
        $code = $this->makePendingVoucher(138.0);
        // 手动标记为 used
        $this->db->update(
            'wx_voucher',
            ['status' => 'used', 'use_time' => date('Y-m-d H:i:s')],
            'voucher_code = ?',
            [$code]
        );
        $this->fillValidForm($code);

        $this->expectException(Exception::class);

        SubmissionService::redeemVoucher($this->openid, new Request());
    }

    public function testMultiplePendingWithoutCodeThrows(): void
    {
        $this->makePendingVoucher(138.0);
        $this->makePendingVoucher(198.0);

        // 不指定 voucher_code
        $_POST = ['species' => 'cat'];

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('MULTIPLE_PENDING_VOUCHERS');

        SubmissionService::redeemVoucher($this->openid, new Request());
    }
}

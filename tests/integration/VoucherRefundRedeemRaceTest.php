<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/Submission/SubmissionService.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php';
require_once APP_ROOT . '/core/Request.php';

/**
 * 退款申请与核销竞态集成测试
 *
 * 覆盖：
 *  - 用户提交退款后卡券进入 refunding，核销被阻断
 *  - 管理员拒绝退款后卡券恢复 pending，可正常核销
 */
final class VoucherRefundRedeemRaceTest extends IntegrationTestCase
{
    private const SEC_PASSWORD_PLAIN = 'test_sec_pass';
    private const CODE_PREFIX = 'TEST_RR_';

    private string $openid;
    private AdminRefundReview $refundReview;

    protected function setUp(): void
    {
        parent::setUp();

        putenv('DASHBOARD_CONFIG_PATH=' . __DIR__ . '/fixtures/dashboard_config_test.php');
        DashboardConfig::reload();

        $this->openid = 'oRR_' . bin2hex(random_bytes(6));
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '退款竞态测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $this->seedAdminSession('test_admin_refund_redeem_race');
        $_SESSION['admin_username'] = 'test_admin';
        $_POST = [];

        $this->refundReview = new AdminRefundReview($this->db);

        $this->db->executeTestSql('DELETE FROM wx_refund_requests WHERE voucher_code LIKE ?', [self::CODE_PREFIX . '%']);
        $this->db->executeTestSql('DELETE FROM wx_voucher WHERE voucher_code LIKE ?', [self::CODE_PREFIX . '%']);
        $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number LIKE ?', ['ORD_RR_%']);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeTestSql('DELETE FROM wx_refund_requests WHERE voucher_code LIKE ?', [self::CODE_PREFIX . '%']);
            $this->db->executeTestSql('DELETE FROM wx_voucher WHERE voucher_code LIKE ?', [self::CODE_PREFIX . '%']);
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number LIKE ?', ['ORD_RR_%']);
            if (isset($this->openid)) {
                $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
            }
            $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', ['test_admin_refund_redeem_race']);
        }
        $_POST = [];
        $_GET = [];
        $_SESSION = [];
        putenv('DASHBOARD_CONFIG_PATH');
        parent::tearDown();
    }

    /** @return array{code:string,voucher_id:int,request_id:int} */
    private function seedVoucherWithRefundRequest(): array
    {
        $txn = 'TEST_RR_' . bin2hex(random_bytes(8));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $result = VoucherService::createVoucher($this->openid, 138.0, $txn, 'wechat_pay', $order, '127.0.0.1');
        self::assertTrue($result['success'], '前置：卡券应创建成功');

        $code = (string) $result['voucher_code'];
        $voucher = $this->db->getRow('SELECT id FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertNotEmpty($voucher);
        $voucherId = (int) $voucher['id'];

        $this->db->beginTransaction();
        try {
            $refundRepo = new RefundRequestRepository($this->db);
            $voucherRepo = new VoucherRepository($this->db);

            $requestId = $refundRepo->insertPending(
                $voucherId,
                $code,
                $this->openid,
                '13800138000',
                '[全额退款] 测试退款原因足够长',
                138.0
            );
            self::assertGreaterThan(0, $requestId);

            $affected = $voucherRepo->transitionStatus(
                $voucherId,
                VoucherStatus::PENDING,
                VoucherStatus::REFUNDING
            );
            self::assertSame(1, $affected);

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }

        return ['code' => $code, 'voucher_id' => $voucherId, 'request_id' => $requestId];
    }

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

    public function testRedeemBlockedWhileRefundPending(): void
    {
        $seed = $this->seedVoucherWithRefundRequest();
        $this->fillValidForm($seed['code']);

        $voucherRow = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$seed['voucher_id']]);
        self::assertSame(VoucherStatus::REFUNDING, $voucherRow['status']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(SubmissionService::FAILURE_VOUCHER_REFUNDING);

        SubmissionService::redeemVoucher($this->openid, new Request());
    }

    public function testRedeemSucceedsAfterRefundRejected(): void
    {
        $seed = $this->seedVoucherWithRefundRequest();
        $rejectResult = $this->refundReview->review(
            $seed['request_id'],
            'reject',
            '测试拒绝恢复核销',
            'test_admin',
            self::SEC_PASSWORD_PLAIN
        );
        self::assertTrue($rejectResult['success'], $rejectResult['message'] ?? '');

        $voucherRow = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$seed['voucher_id']]);
        self::assertSame(VoucherStatus::PENDING, $voucherRow['status']);

        $requestRow = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$seed['request_id']]);
        self::assertSame('rejected', $requestRow['status']);

        $this->fillValidForm($seed['code']);
        $result = SubmissionService::redeemVoucher($this->openid, new Request());

        self::assertTrue($result['success']);
        self::assertNotEmpty($result['order_number']);

        $afterRedeem = $this->db->getRow('SELECT status, order_id FROM wx_voucher WHERE id = ?', [$seed['voucher_id']]);
        self::assertSame(VoucherStatus::USED, $afterRedeem['status']);
        self::assertNotEmpty($afterRedeem['order_id']);
    }
}

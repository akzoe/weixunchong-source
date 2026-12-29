<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../support/IntegrationFixtureCatalog.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php';

final class AdminRefundReviewTest extends IntegrationTestCase
{
    private IntegrationFixtureCatalog $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('DASHBOARD_CONFIG_PATH=' . __DIR__ . '/fixtures/dashboard_config_test.php');
        DashboardConfig::reload();

        $this->fixtures = new IntegrationFixtureCatalog($this->db, 'TEST_ADMIN_REVIEW');
        $this->fixtures->cleanup();
        $this->fixtures->adminSession([
            'openid' => 'test_admin_refund_review',
            'admin_username' => 'test_admin',
        ]);
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        $_SESSION = [];
        putenv('DASHBOARD_CONFIG_PATH');
        parent::tearDown();
    }

    public function testRejectJourneyIsVisibleThroughTheRootInterface(): void
    {
        $fixture = $this->pendingRefund('reject');

        $result = (new AdminRefundReview($this->db))->review(
            $fixture['request_id'],
            'reject',
            '资料不符合退款条件',
            'test_admin',
            'test_sec_pass'
        );

        self::assertTrue($result['success']);
        self::assertSame('completed', $result['outcome']);
        self::assertSame('rejected', $result['next_state']);
        self::assertSame('未发起退款，资金未变化', $result['funds_effect']);
        self::assertSame(
            'rejected',
            $this->db->getRowStrict(
                'SELECT status FROM wx_refund_requests WHERE id = ?',
                [$fixture['request_id']]
            )['status']
        );
    }

    public function testInvalidSecondaryPasswordLeavesRefundPending(): void
    {
        $fixture = $this->pendingRefund('bad-password');

        $result = (new AdminRefundReview($this->db))->review(
            $fixture['request_id'],
            'reject',
            '资料不符合退款条件',
            'test_admin',
            'wrong-password'
        );

        self::assertFalse($result['success']);
        self::assertSame('二级密码不正确，请重新输入', $result['message']);
        self::assertSame(
            'pending',
            $this->db->getRowStrict(
                'SELECT status FROM wx_refund_requests WHERE id = ?',
                [$fixture['request_id']]
            )['status']
        );
    }

    /** @return array<string,int> */
    private function pendingRefund(string $suffix): array
    {
        return $this->fixtures->pendingRefund([
            'suffix' => $suffix,
            'voucher_code' => 'TEST_AR_' . substr(md5($suffix), 0, 8),
            'openid' => 'oAdminReview_' . $suffix,
            'order_number' => 'ADMIN_REVIEW_' . $suffix,
            'voucher' => [
                'price' => 138.00,
                'wx_transaction_id' => 'WX_ADMIN_REVIEW_' . $suffix,
                'source' => '',
            ],
            'refund' => [
                'refund_reason' => '测试退款',
                'refund_amount' => 138.00,
            ],
        ]);
    }
}

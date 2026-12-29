<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../support/IntegrationFixtureCatalog.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/AdminVoucherVerification.php';

final class AdminVoucherVerificationTest extends IntegrationTestCase
{
    private IntegrationFixtureCatalog $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->db !== null) {
            $this->fixtures = new IntegrationFixtureCatalog($this->db, 'ADM_VERIFY');
            $this->fixtures->cleanup();
        }
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->fixtures->cleanup();
        }
        parent::tearDown();
    }

    public function testVerifyTransitionsPendingVoucherAndReturnsReceipt(): void
    {
        $fixture = $this->fixtures->refundableVoucher([
            'suffix' => 'SUCCESS',
            'voucher' => ['status' => VoucherStatus::PENDING],
        ]);

        $result = (new AdminVoucherVerification($this->db))->verify($fixture['voucher_id'], 'fixture_admin');

        self::assertSame([
            'success' => true,
            'message' => '订单已核验',
            'outcome' => 'completed',
            'next_state' => 'used',
            'audit_ref' => 'voucher:' . $fixture['voucher_id'],
            'funds_effect' => '未发生资金变化',
            'recommended_next_action' => '继续处理当前筛选中的下一条订单',
        ], $result);
        $voucher = $this->db->getRow('SELECT status, use_time FROM wx_voucher WHERE id = ?', [$fixture['voucher_id']]);
        self::assertSame(VoucherStatus::USED, $voucher['status']);
        self::assertNotEmpty($voucher['use_time']);
    }

    public function testVerifyRejectsBlockingRefundBeforeChangingVoucherState(): void
    {
        $fixture = $this->fixtures->pendingRefund([
            'suffix' => 'BLOCKED',
            'voucher' => ['status' => VoucherStatus::PENDING],
            'refund' => ['status' => 'approved', 'refund_no' => 'RF_ADM_VERIFY_BLOCKED'],
        ]);

        $result = (new AdminVoucherVerification($this->db))->verify($fixture['voucher_id'], 'fixture_admin');

        self::assertSame([
            'success' => false,
            'message' => '订单已有生效退款请求，请先在退款审核中完成核对',
        ], $result);
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$fixture['voucher_id']]);
        self::assertSame(VoucherStatus::PENDING, $voucher['status']);
        self::assertFalse($this->db->inTransaction());
    }

    public function testVerifyRejectsMissingOrNonPendingVoucher(): void
    {
        $verification = new AdminVoucherVerification($this->db);
        self::assertSame([
            'success' => false,
            'message' => '订单不存在或已删除，请刷新列表后重新选择',
        ], $verification->verify(PHP_INT_MAX, 'fixture_admin'));

        $fixture = $this->fixtures->refundableVoucher([
            'suffix' => 'USED',
            'voucher' => ['status' => VoucherStatus::USED],
        ]);
        self::assertSame([
            'success' => false,
            'message' => '订单已不在待核验状态，请刷新列表核对最新状态',
        ], $verification->verify($fixture['voucher_id'], 'fixture_admin'));
        self::assertFalse($this->db->inTransaction());
    }
}

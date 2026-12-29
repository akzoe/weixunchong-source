<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionResult.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundIntent.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AdminRefundReview 审核结果契约：success 装饰（outcome/audit_ref/funds_effect/
 * refund_no）、reject CAS 回滚、dispatch 持有权守卫、AdminOpService 审计行。
 */
final class AdminRefundReviewOutcomeTest extends TestCase
{
    private const REQUEST_ID = 7;
    private const SECONDARY = 'sec-ok-secondary';

    private $previousDatabaseInstance = null;
    private $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnv, [
            'DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH' => password_hash(self::SECONDARY, PASSWORD_BCRYPT),
        ]));
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        EnvConfig::setForTesting($this->previousEnv);
        parent::tearDown();
    }

    private function requestRow(array $overrides = []): array
    {
        return array_merge([
            'id' => self::REQUEST_ID,
            'voucher_id' => 21,
            'voucher_code' => 'VC-REVIEW',
            'user_openid' => 'oREVIEW',
            'user_phone' => '13800138000',
            'refund_reason' => 'ops',
            'refund_amount' => 50.0,
            'status' => 'pending',
            'admin_note' => '',
            'refund_no' => '',
            'retry_count' => 0,
            'next_retry_at' => null,
            'last_error' => null,
            'dispatch_token' => '',
        ], $overrides);
    }

    private function voucherRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 21,
            'voucher_code' => 'VC-REVIEW',
            'user_openid' => 'oREVIEW',
            'price' => 138.0,
            'status' => 'pending',
            'wx_transaction_id' => 'WX-TX-1',
            'wx_refund_id' => '',
            'user_phone' => '13800138000',
            'payment_channel' => 'wechat',
            'out_trade_no' => 'WXC-REVIEW-1',
        ], $overrides);
    }

    private function auditLogTail(int $offset): string
    {
        $file = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        if (!is_file($file)) {
            return '';
        }
        $size = filesize($file);
        if ($size === false || $size <= $offset) {
            return '';
        }
        return (string) file_get_contents($file, false, null, $offset);
    }

    private function auditLogSize(): int
    {
        $file = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $size = is_file($file) ? filesize($file) : 0;
        return $size === false ? 0 : $size;
    }

    public function testRejectSuccessReturnsFullOutcomeDecoration(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow();
        $db->voucher = $this->voucherRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $result = (new AdminRefundReview($db))->review(
            self::REQUEST_ID,
            'reject',
            '原因充分',
            'admin-op',
            self::SECONDARY
        );

        self::assertTrue($result['success']);
        self::assertSame('completed', $result['outcome']);
        self::assertSame('rejected', $result['next_state']);
        self::assertSame('refund-request:' . self::REQUEST_ID, $result['audit_ref']);
        self::assertSame('未发起退款，资金未变化', $result['funds_effect']);
        self::assertSame('rejected', $db->updates[0]['data']['status'] ?? null);
        self::assertSame('wx_refund_requests', $db->updates[0]['table'] ?? null);
    }

    public function testRejectRollsBackWhenVoucherTransitionLosesCas(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow();
        $db->voucher = $this->voucherRow(['status' => 'refunding']);
        $db->voucherUpdateResult = 0;
        wxc_test_database_instance_property()->setValue(null, $db);

        $result = (new AdminRefundReview($db))->review(
            self::REQUEST_ID,
            'reject',
            '原因充分',
            'admin-op',
            self::SECONDARY
        );

        self::assertFalse($result['success']);
        self::assertStringContainsString('卡券退款状态同步失败', (string) $result['message']);
        self::assertContains('rollback', $db->calls, 'CAS 0 affected must roll back the reject transaction');
        self::assertNotContains('commit', $db->calls);
    }

    public function testFailedReviewIsNotDecoratedWithSuccessFields(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $result = (new AdminRefundReview($db))->review(
            self::REQUEST_ID,
            'approve',
            '',
            'admin-op',
            'wrong-secondary'
        );

        self::assertFalse($result['success']);
        self::assertArrayNotHasKey('outcome', $result);
        self::assertArrayNotHasKey('audit_ref', $result);
        self::assertArrayNotHasKey('funds_effect', $result);
        self::assertArrayNotHasKey('next_state', $result);
    }

    public function testApproveTerminalGatewayReturnsRefundNoAndCompletedOutcome(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow(['refund_no' => 'RF-TERMINAL']);
        $db->voucher = $this->voucherRow(['payment_channel' => 'alipay']);
        wxc_test_database_instance_property()->setValue(null, $db);

        $execution = new AdminRefundReviewExecutionStub($db);
        $execution->result = new RefundExecutionResult(
            true,
            'refund done',
            'gateway_success_synced',
            'RF-TERMINAL',
            false,
            true
        );

        $result = (new AdminRefundReview($db, $execution))->review(
            self::REQUEST_ID,
            'approve',
            '',
            'admin-op',
            self::SECONDARY
        );

        self::assertTrue($result['success']);
        self::assertSame('completed', $result['outcome']);
        self::assertSame('completed', $result['next_state']);
        self::assertSame('RF-TERMINAL', $result['refund_no'] ?? null);
        self::assertSame('refund-request:' . self::REQUEST_ID, $result['audit_ref']);
        // 阶段 A 必须已把 refund_no + approved 状态落库并推迟 cron 接管。
        $approveUpdate = $db->updates[0];
        self::assertSame('approved', $approveUpdate['data']['status'] ?? null);
        self::assertNotEmpty($approveUpdate['data']['refund_no'] ?? null);
        self::assertNotEmpty($approveUpdate['data']['next_retry_at'] ?? null);
        self::assertSame('alipay', $execution->intent->voucher()['payment_channel'] ?? null);
    }

    public function testManualReviewRequiredReturnsManualFundsEffect(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow();
        $db->voucher = $this->voucherRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $execution = new AdminRefundReviewExecutionStub($db);
        $execution->result = new RefundExecutionResult(
            false,
            'manual review gate',
            'manual_review_required',
            'RF-MANUAL'
        );
        $db->request = $this->requestRow(['refund_no' => 'RF-MANUAL']);

        $result = (new AdminRefundReview($db, $execution))->review(
            self::REQUEST_ID,
            'approve',
            '',
            'admin-op',
            self::SECONDARY
        );

        self::assertTrue($result['success']);
        self::assertSame('manual-review', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('未发起退款，资金未变化', $result['funds_effect']);
        self::assertSame('RF-MANUAL', $result['refund_no'] ?? null);
    }

    public function testPreflightDeferredKeepsExplicitFundsEffect(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow();
        $db->voucher = $this->voucherRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $execution = new AdminRefundReviewExecutionStub($db);
        $execution->result = new RefundExecutionResult(
            false,
            'preflight deferred',
            'gateway_preflight_deferred',
            'RF-PRE'
        );

        $result = (new AdminRefundReview($db, $execution))->review(
            self::REQUEST_ID,
            'approve',
            '',
            'admin-op',
            self::SECONDARY
        );

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertSame('retry', $result['next_state']);
        self::assertSame('未调用退款渠道，资金未变化', $result['funds_effect']);
    }

    public function testGatewayFailureDeferredWritesAuditEntry(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow(['refund_no' => 'RF-DEFER']);
        $db->voucher = $this->voucherRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $execution = new AdminRefundReviewExecutionStub($db);
        $execution->result = new RefundExecutionResult(
            false,
            'gateway unconfirmed',
            'gateway_failure_deferred',
            'RF-DEFER'
        );

        $offset = $this->auditLogSize();
        $result = (new AdminRefundReview($db, $execution))->review(
            self::REQUEST_ID,
            'approve',
            '',
            'admin-op',
            self::SECONDARY
        );

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        $tail = $this->auditLogTail($offset);
        self::assertStringContainsString('refund_approve_deferred', $tail);
        self::assertStringContainsString('REQ_ID:' . self::REQUEST_ID, $tail);
        self::assertStringContainsString('REFUND_NO:RF-DEFER', $tail);
    }

    public function testPendingDispatchOwnershipStopsRedispatchAndAudits(): void
    {
        $db = new AdminRefundReviewDbStub();
        $db->request = $this->requestRow([
            'status' => 'refunding',
            'refund_no' => 'RF-HELD',
            'dispatch_token' => 'dispatch-token-9',
        ]);
        wxc_test_database_instance_property()->setValue(null, $db);

        $offset = $this->auditLogSize();
        $result = (new AdminRefundReview($db))->review(
            self::REQUEST_ID,
            'approve',
            '',
            'admin-op',
            self::SECONDARY
        );

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('RF-HELD', $result['refund_no'] ?? null);
        self::assertSame('refund-request:' . self::REQUEST_ID, $result['audit_ref']);
        $tail = $this->auditLogTail($offset);
        self::assertStringContainsString('refund_approve_manual_reconciliation', $tail);
        self::assertStringContainsString(
            'REQ_ID:' . self::REQUEST_ID . ' REFUND_NO:RF-HELD',
            $tail,
            'audit target must label REQ_ID before the request id'
        );
    }
}

final class AdminRefundReviewDbStub extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    public $request = null;

    /** @var array<string,mixed>|null */
    public $voucher = null;

    public int $voucherUpdateResult = 1;

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if (strpos($sql, 'FROM wx_refund_requests') !== false) {
            return $this->request;
        }
        if (strpos($sql, 'FROM wx_voucher') !== false) {
            return $this->voucher;
        }
        return null;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        if ($table === 'wx_voucher') {
            return $this->voucherUpdateResult;
        }
        return 1;
    }
}

final class AdminRefundReviewExecutionStub extends RefundExecutionService
{
    /** @var RefundExecutionResult|null */
    public $result = null;

    /** @var RefundIntent|null */
    public $intent = null;

    public function execute(RefundIntent $intent): RefundExecutionResult
    {
        $this->intent = $intent;
        if ($this->result === null) {
            throw new RuntimeException('stub result not configured');
        }
        return $this->result;
    }
}

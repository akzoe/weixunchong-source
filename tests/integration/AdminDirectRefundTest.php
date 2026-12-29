<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';
require_once __DIR__ . '/../support/IntegrationFixtureCatalog.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AdminDirectRefund.php';

/**
 * Root-interface harness with fake provider adapters.
 */
final class TestableAdminDirectRefundHarness
{
    /** @var array<string,mixed> 网关返回桩；测试可在调用前覆写。 */
    public array $gatewayResult = ['success' => true, 'message' => 'ok'];
    public int $gatewayCalls = 0;
    /** @var RefundExecutionResult|null */
    public ?array $gatewayObservation = null;
    /** @var array<string,mixed>|null */
    public ?RefundExecutionResult $executionResult = null;
    public bool $useVoucherBeforeExecution = false;
    private Database $db;
    private AdminDirectRefund $refund;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $owner = $this;
        $gateway = new class($owner) implements RefundGateway {
            private object $owner;
            public function __construct(object $owner) { $this->owner = $owner; }
            public function refund(RefundIntent $intent): array
            {
                $this->owner->gatewayCalls++;
                $this->owner->captureGatewayObservation($intent->requestId());
                return $this->owner->gatewayResult + [
                    'completion' => (string) ($intent->voucher()['payment_channel'] ?? '') === 'alipay' ? 'completed' : 'submitted',
                ];
            }
        };
        $execution = new class($this->db, ['alipay' => $gateway, 'wechat' => $gateway], $owner) extends RefundExecutionService {
            private object $owner;
            public function __construct(Database $db, array $gateways, object $owner)
            {
                parent::__construct($db, $gateways);
                $this->owner = $owner;
            }
            public function execute(RefundIntent $intent): RefundExecutionResult
            {
                if ($this->owner->executionResult !== null) return $this->owner->executionResult;
                if ($this->owner->useVoucherBeforeExecution) {
                    Database::getInstance()->update('wx_voucher', ['status' => 'used'], 'id = ?', [$intent->voucherId()]);
                }
                return parent::execute($intent);
            }
        };
        $this->refund = new AdminDirectRefund($this->db, $execution);
    }

    public function refund(int $voucherId): array
    {
        return $this->refund->refund($voucherId, 'fixture_admin');
    }

    public function captureGatewayObservation(int $requestId): void
    {
        $this->gatewayObservation = [
            'in_transaction' => $this->db->inTransaction(),
            'request' => $this->db->getRow(
                'SELECT status, refund_no, dispatch_token, dispatch_started_at FROM wx_refund_requests WHERE id = ?',
                [$requestId]
            ),
        ];
    }

}

/**
 * AdminDirectRefund::refund 退款核心逻辑守护测试。
 *
 * 锁定「软锁建退款单 + 网关派发」的行为契约：成功同步、已有退款单跳过、
 * 失败退款单引导、订单缺失/状态非法/金额非法的拒绝路径。
 */
final class AdminDirectRefundTest extends IntegrationTestCase
{
    private IntegrationFixtureCatalog $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->db !== null) {
            $this->fixtures = new IntegrationFixtureCatalog($this->db, 'ADM_RF');
            $this->fixtures->cleanup();
            $this->fixtures->adminSession(['openid' => 'test_admin_order_refund']);
            EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', false);
            EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', false);
        }
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->fixtures->cleanup();
            EnvConfig::reload();
        }
        parent::tearDown();
    }

    public function testDirectRefundCreatesRequestAndSyncsOnGatewaySuccess(): void
    {
        $voucherId = $this->seedVoucher('OK', 'pending');
        $controller = new TestableAdminDirectRefundHarness();
        $controller->gatewayResult = ['success' => true, 'message' => '退款成功'];

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        self::assertNotEmpty($result['refund_no']);
        self::assertSame('processing', $result['outcome']);
        self::assertSame('refunding', $result['next_state']);

        $request = $this->db->getRow('SELECT refund_no, status FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        self::assertNotNull($request, '应创建退款单');
        self::assertSame($result['refund_no'], $request['refund_no']);

        $voucher = $this->db->getRow('SELECT wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame($result['refund_no'], $voucher['wx_refund_id'], '退款号应回写到卡券');
    }

    public function testDirectRefundPersistsEmptyOpenidForAnonymousVoucher(): void
    {
        $voucherId = $this->seedVoucher('ANON', 'pending', null, 'wechat', 138.00, [
            'user_openid' => null,
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        $request = $this->db->getRow(
            'SELECT user_openid, status FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame('', $request['user_openid']);
        self::assertSame('refunding', $request['status']);
    }

    public function testDirectRefundGatewayCallSeesCommittedReservationAndDispatchOwnership(): void
    {
        $voucherId = $this->seedVoucher('COMMIT_BEFORE_GATEWAY', 'pending', null, 'alipay');
        $controller = new TestableAdminDirectRefundHarness();
        $controller->gatewayResult = ['success' => true, 'message' => '退款成功'];

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        self::assertNotNull($controller->gatewayObservation);
        self::assertFalse($controller->gatewayObservation['in_transaction']);
        $request = $controller->gatewayObservation['request'];
        self::assertSame('approved', $request['status']);
        self::assertSame($result['refund_no'], $request['refund_no']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertNotEmpty($request['dispatch_started_at']);
    }

    public function testDirectRefundReportsManualReviewWithoutCompletingOrCallingGateway(): void
    {
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', true);
        $voucherId = $this->seedVoucher('MANUAL', 'pending', null, 'alipay');
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        self::assertSame('manual-review', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame(0, $controller->gatewayCalls);
    }

    public function testDirectRefundReportsGatewayFailureAsDeferred(): void
    {
        $voucherId = $this->seedVoucher('DEFERRED', 'pending', null, 'alipay');
        $controller = new TestableAdminDirectRefundHarness();
        $controller->gatewayResult = [
            'success' => false,
            'message' => 'gateway refused',
            'failure_type' => 'business_rejected',
        ];

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertSame('retry', $result['next_state']);
        self::assertStringContainsString('不要重复', $result['recommended_next_action']);
    }

    public function testDirectRefundPreGatewayInvariantReturnsAutomaticRetryReceipt(): void
    {
        $voucherId = $this->seedVoucher('PRECONDITION_RECEIPT', 'pending', null, 'wechat');
        $controller = new TestableAdminDirectRefundHarness();
        $controller->executionResult = new RefundExecutionResult(
            false,
            '退款前置校验失败，已拒绝执行',
            'invariant_precondition_unavailable',
            '',
            false,
            true
        );

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertSame('retry', $result['next_state']);
        self::assertSame('voucher:' . $voucherId, $result['audit_ref']);
        self::assertSame('未调用退款渠道，资金未变化', $result['funds_effect']);
        self::assertSame('退款前置校验未通过，后台将自动重试', $result['message']);
        self::assertStringContainsString('不要在支付平台手工退款', $result['recommended_next_action']);

        $request = $this->db->getRow(
            'SELECT status, refund_no, next_retry_at, dispatch_token FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame('approved', $request['status']);
        self::assertNotEmpty($request['refund_no']);
        self::assertNotNull($request['next_retry_at']);
        self::assertTrue($request['dispatch_token'] === null || $request['dispatch_token'] === '');
    }

    public function testDirectRefundExistingExternalSuccessEvidenceIsBlockedWithoutGatewayCall(): void
    {
        $voucherId = $this->seedVoucher('EXTERNAL_SUCCESS_RECEIPT', 'pending', null, 'wechat');
        $refundNo = 'RF_ADM_EXTERNAL_SUCCESS';
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=' . $refundNo
            . ' channel=wechat completion=submitted';
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'ADM_RF_EXTERNAL_SUCCESS_RECEIPT',
            'user_openid' => 'oAdminRefund_EXTERNAL_SUCCESS_RECEIPT',
            'refund_amount' => 138.00,
            'status' => 'approved',
            'refund_no' => $refundNo,
            'last_error' => $marker,
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame($refundNo, $result['refund_no']);
        self::assertSame('渠道已受理退款，资金结果处理中，本地状态待后台同步', $result['funds_effect']);
        self::assertSame('已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入', $result['recommended_next_action']);
        self::assertSame(0, $controller->gatewayCalls);
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        self::assertSame(1, (int) $count['c'], '已有外部成功证据时不得新建退款单');
    }

    public function testDirectRefundExternalSuccessWithoutMarkerDetailsUsesNeutralReceipt(): void
    {
        $voucherId = $this->seedVoucher('EXTERNAL_SUCCESS_NEUTRAL', 'pending', null, 'wechat');
        $controller = new TestableAdminDirectRefundHarness();
        $controller->executionResult = new RefundExecutionResult(
            false,
            '退款已有外部成功证据，不能再次发起退款，等待本地同步',
            'external_success_evidence_locked',
            'RF_ADM_EXTERNAL_NEUTRAL',
            false,
            true
        );

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('退款已有外部成功证据，本地状态待后台同步', $result['funds_effect']);
        self::assertSame('已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入', $result['recommended_next_action']);
    }

    public function testDirectRefundVerifiedExternalSuccessEvidenceWinsOverPendingDispatchOwnership(): void
    {
        $voucherId = $this->seedVoucher('EXTERNAL_SUCCESS_AND_PENDING_DISPATCH', 'pending', null, 'alipay');
        $refundNo = 'RF_ADM_EXTERNAL_SUCCESS_AND_PENDING';
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=' . $refundNo
            . ' channel=alipay completion=completed';
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'ADM_RF_EXTERNAL_SUCCESS_AND_PENDING_DISPATCH',
            'user_openid' => 'oAdminRefund_EXTERNAL_SUCCESS_AND_PENDING_DISPATCH',
            'refund_amount' => 138.00,
            'status' => 'approved',
            'refund_no' => $refundNo,
            'dispatch_token' => 'dispatch-in-flight',
            'last_error' => $marker,
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('退款已获支付平台成功证据，不能再次发起退款，等待后台收尾', $result['message']);
        self::assertSame('支付平台退款成功，本地状态待后台收尾', $result['funds_effect']);
        self::assertSame(0, $controller->gatewayCalls);
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        self::assertSame(1, (int) $count['c']);
    }

    public function testDirectRefundExistingPendingDispatchOwnershipIsBlockedWithoutGatewayCall(): void
    {
        $voucherId = $this->seedVoucher('PENDING_DISPATCH', 'pending', null, 'wechat');
        $refundNo = 'RF_ADM_PENDING_DISPATCH';
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'ADM_RF_PENDING_DISPATCH',
            'user_openid' => 'oAdminRefund_PENDING_DISPATCH',
            'refund_amount' => 138.00,
            'status' => 'approved',
            'refund_no' => $refundNo,
            'dispatch_token' => 'dispatch-in-flight',
            'last_error' => RefundExecutionService::DISPATCH_PENDING_MARKER . ' refund_no=' . $refundNo,
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame($refundNo, $result['refund_no']);
        self::assertSame('退款渠道结果未知，资金状态待人工核对', $result['funds_effect']);
        self::assertSame(0, $controller->gatewayCalls);
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        self::assertSame(1, (int) $count['c']);
    }

    public function testDirectRefundExternalSuccessMarkerWithMismatchedRefundNumberUsesNeutralReceipt(): void
    {
        $voucherId = $this->seedVoucher('EXTERNAL_MARKER_MISMATCH', 'pending', null, 'alipay');
        $refundNo = 'RF_ADM_EXPECTED';
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=RF_ADM_OTHER channel=alipay completion=completed';
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'ADM_RF_EXTERNAL_MARKER_MISMATCH',
            'user_openid' => 'oAdminRefund_EXTERNAL_MARKER_MISMATCH',
            'refund_amount' => 138.00,
            'status' => 'approved',
            'refund_no' => $refundNo,
            'last_error' => $marker,
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('退款外部状态无法确认，已停止重派，请人工核对', $result['message']);
        self::assertSame('退款结果未知，资金状态待人工核对', $result['funds_effect']);
        self::assertStringContainsString('按退款号人工核对', $result['recommended_next_action']);
        self::assertSame(0, $controller->gatewayCalls);
    }

    public function testDirectRefundTimeoutReturnsManualFundsReviewReceipt(): void
    {
        $voucherId = $this->seedVoucher('TIMEOUT_RECEIPT', 'pending', null, 'wechat');
        $controller = new TestableAdminDirectRefundHarness();
        $controller->gatewayResult = [
            'success' => false,
            'message' => 'refund timeout',
            'failure_type' => 'timeout',
        ];

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('voucher:' . $voucherId, $result['audit_ref']);
        self::assertSame('退款渠道结果未知，资金状态待人工核对', $result['funds_effect']);
        self::assertSame('已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果', $result['recommended_next_action']);
        self::assertNotEmpty($result['refund_no']);

        $request = $this->db->getRow(
            'SELECT status, refund_no, dispatch_token, dispatch_started_at, next_retry_at FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame('approved', $request['status']);
        self::assertSame($result['refund_no'], $request['refund_no']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertNotEmpty($request['dispatch_started_at']);
        self::assertNull($request['next_retry_at']);
    }

    public function testDirectRefundSkipsWhenActiveRequestExists(): void
    {
        $voucherId = $this->seedVoucher('ACTIVE', 'expired');
        $this->db->insert('wx_refund_requests', [
            'voucher_id'    => $voucherId,
            'voucher_code'  => 'ADM_RF_ACTIVE',
            'user_openid'   => 'oAdminRefund_ACTIVE',
            'refund_amount' => 138.00,
            'status'        => 'approved',
            'refund_no'     => 'RF_ADM_ACTIVE',
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);

        self::assertTrue($result['success']);
        self::assertStringContainsString('退款请求已存在', $result['message']);
        self::assertSame(1, (int) $count['c'], '不应重复建退款单');
    }

    public function testDirectRefundReturnsGuidanceWhenFailedRequestExists(): void
    {
        $voucherId = $this->seedVoucher('FAILED', 'expired', 'RF_ADM_FAILED');
        $this->db->insert('wx_refund_requests', [
            'voucher_id'    => $voucherId,
            'voucher_code'  => 'ADM_RF_FAILED',
            'user_openid'   => 'oAdminRefund_FAILED',
            'refund_amount' => 138.00,
            'status'        => 'failed',
            'refund_no'     => 'RF_ADM_FAILED',
            'last_error'    => 'gateway down',
        ]);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertStringContainsString('失败退款单', $result['message']);
    }

    public function testDirectRefundRejectsMissingOrder(): void
    {
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund(999999999);

        self::assertFalse($result['success']);
        self::assertSame('订单不存在或已删除，请刷新列表后重新选择', $result['message']);
    }

    public function testDirectRefundRejectsNonRefundableStatus(): void
    {
        $voucherId = $this->seedVoucher('USED', 'used');
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('当前状态不能直接退款，请刷新列表并前往退款审核核对', $result['message']);
    }

    public function testDirectRefundRejectsUnsupportedChannelBeforeCreatingRequest(): void
    {
        $voucherId = $this->seedVoucher('UNSUPPORTED_CHANNEL', 'pending', null, 'unionpay');
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('不支持的退款支付渠道，请人工核对', $result['message']);
        self::assertSame(0, $controller->gatewayCalls);
        $requestCount = $this->db->getRow('SELECT COUNT(*) AS count FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        $voucher = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(0, (int) $requestCount['count']);
        self::assertSame('pending', $voucher['status']);
        self::assertNull($voucher['wx_refund_id']);
    }

    public function testDirectRefundRejectsInvalidAmount(): void
    {
        $voucherId = $this->seedVoucher('ZERO', 'pending', null, 'wechat', 0.00);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('退款金额无效，请核对订单金额后再处理', $result['message']);
    }

    public function testDirectRefundRejectsMissingWechatTransactionId(): void
    {
        $voucherId = $this->seedVoucher('NOTX', 'pending', null, 'wechat', 138.00, ['wx_transaction_id' => '']);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('缺少微信支付交易号，不能退款；请先核对支付记录', $result['message']);
    }

    public function testDirectRefundRejectsAlipayMissingOutTradeNo(): void
    {
        $voucherId = $this->seedVoucher('NOOUT', 'pending', null, 'alipay', 138.00, ['out_trade_no' => '']);
        $controller = new TestableAdminDirectRefundHarness();

        $result = $controller->refund($voucherId);

        self::assertFalse($result['success']);
        self::assertSame('缺少支付宝商户订单号，不能退款；请先核对支付记录', $result['message']);
    }

    public function testDirectRefundAllowsAlipayWithoutTransactionId(): void
    {
        // 支付宝探针：wx_transaction_id 为空但 payment_channel=alipay 且 out_trade_no 存在 → 应放行建单，不被「缺交易号」拒绝。
        $voucherId = $this->seedVoucher('ALIPROBE', 'pending', null, 'alipay', 138.00, ['wx_transaction_id' => '']);
        $controller = new TestableAdminDirectRefundHarness();
        $controller->gatewayResult = ['success' => true, 'message' => '退款成功'];

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success'], '支付宝缺交易号应放行（探针）而非拒绝');
        self::assertNotEmpty($result['refund_no']);
    }

    public function testGatewayPreconditionRejectsVoucherUsedAfterDirectRefundReservation(): void
    {
        $voucherId = $this->seedVoucher('GATEWAY_USED', 'pending');
        $controller = new TestableAdminDirectRefundHarness($this->db);
        $controller->gatewayResult = ['success' => true, 'message' => '退款成功'];
        $controller->useVoucherBeforeExecution = true;

        $result = $controller->refund($voucherId);

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertSame('retry', $result['next_state']);
        self::assertSame('未调用退款渠道，资金未变化', $result['funds_effect']);
        self::assertStringContainsString('不要在支付平台手工退款', $result['recommended_next_action']);
        self::assertSame(0, $controller->gatewayCalls, '权益状态在网关调用前飘移时不得触达退款渠道');
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame('used', $voucher['status']);
    }

    /** @param array<string,mixed> $overrides 覆盖默认列值（如清空 wx_transaction_id / out_trade_no 验 guard）。 */
    private function seedVoucher(string $suffix, string $status, ?string $refundNo = null, string $paymentChannel = 'wechat', float $price = 138.00, array $overrides = []): int
    {
        $openid = array_key_exists('user_openid', $overrides) && $overrides['user_openid'] === null
            ? ''
            : 'oAdminRefund_' . $suffix;
        $fixture = $this->fixtures->refundableVoucher([
            'suffix' => $suffix,
            'voucher_code' => 'ADM_RF_' . $suffix,
            'openid' => $openid,
            'order_number' => 'OUT_ADM_RF_' . $suffix,
            'voucher' => array_merge([
                'status' => $status,
                'price' => $price,
                'payment_channel' => $paymentChannel,
                'wx_transaction_id' => 'WX_ADM_RF_' . $suffix,
                'wx_refund_id' => $refundNo,
                'purchase_time' => date('Y-m-d H:i:s', strtotime('-31 days')),
                'expire_time' => date('Y-m-d H:i:s', strtotime('-1 day')),
            ], $overrides),
        ]);

        return $fixture['voucher_id'];
    }

}

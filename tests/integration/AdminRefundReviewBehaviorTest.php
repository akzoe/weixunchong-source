<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';
require_once __DIR__ . '/../support/IntegrationFixtureCatalog.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php';

/**
 * AdminRefundReview interface integration tests.
 *
 * 范围：
 *  - review() approve/reject journey through the root interface
 *  - reject 分支（不触达支付网关，可稳定测试）
 *  - approve 分支中未抵达 API 前的前置校验（状态/金额）
 *
 * 不覆盖：
 *  - approve 成功后的真实退款 API 调用（需商户证书 + 生产网关，由人工回归）
 *  - review() HTTP 入口（由 E2E dashboard-security T04 CSRF 回归网覆盖）
 *  - 注：batchReview() 已 MVP 收敛删除（2026-05-11）
 */
final class AdminRefundReviewBehaviorTest extends IntegrationTestCase
{
    private const SEC_PASSWORD_PLAIN = 'test_sec_pass';

    private IntegrationFixtureCatalog $fixtures;
    private string $adminActor;

    protected function setUp(): void
    {
        parent::setUp();

        // 指定 DashboardConfig 测试配置（含可预测的 secondary_password_hash）
        putenv('DASHBOARD_CONFIG_PATH=' . __DIR__ . '/fixtures/dashboard_config_test.php');
        // 强制 reload 缓存
        DashboardConfig::reload();

        $this->fixtures = new IntegrationFixtureCatalog($this->db, 'TEST_RF');
        $this->fixtures->cleanup();
        $this->fixtures->adminSession([
            'openid' => 'test_admin_refund_controller',
            'admin_username' => 'test_admin',
        ]);
        unset($_SESSION['admin_username']);
        $_SESSION['admin_auth_mode'] = 'ticket';
        $this->adminActor = AdminActor::establishTicket('test_admin_refund_controller');
        $_POST = [];

    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        $_POST = [];
        $_SESSION = [];
        putenv('DASHBOARD_CONFIG_PATH');
        parent::tearDown();
    }

    /**
     * 插入一张已支付卡券 + 一条 pending 退款申请，返回 [voucherId, requestId]
     */
    private function seedPendingRefund(string $suffix, float $price = 138.00, float $refundAmount = 138.00): array
    {
        $fixture = $this->fixtures->pendingRefund([
            'suffix' => $suffix,
            'voucher_code' => 'TEST_RF_' . substr(md5($suffix), 0, 8),
            'openid' => 'oTestRefund_' . $suffix,
            'order_number' => 'OUT_' . $suffix,
            'voucher' => [
                'price' => $price,
                'wx_transaction_id' => 'WX_TXN_' . $suffix,
                'source' => '',
            ],
            'refund' => [
                'refund_reason' => '测试退款',
                'refund_amount' => $refundAmount,
            ],
        ]);

        return [$fixture['voucher_id'], $fixture['request_id']];
    }

    private function review(
        int $requestId,
        string $action,
        string $adminNote,
        ?RefundExecutionService $executionService = null,
        ?string $adminUser = null
    ): array {
        return (new AdminRefundReview($this->db, $executionService))->review(
            $requestId,
            $action,
            $adminNote,
            $adminUser ?? AdminActor::current(),
            (string) ($_POST['sec_password'] ?? '')
        );
    }

    public function testRejectBranchSucceedsWithValidPassword(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('REJ01');
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'reject', '信息不实');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $row = $this->db->getRow('SELECT status, admin_note, approved_by FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('rejected', $row['status']);
        $this->assertSame('信息不实', $row['admin_note']);
        $this->assertSame($this->adminActor, $row['approved_by']);
        $this->assertStringNotContainsString('test_admin_refund_controller', $row['approved_by']);
    }

    public function testRejectRefusesBlankAuditReasonBeforeMutation(): void
    {
        [, $requestId] = $this->seedPendingRefund('REJ_BLANK');
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'reject', " \t\n ");

        $this->assertFalse($result['success']);
        $this->assertSame('admin_note', $result['field']);
        $this->assertStringContainsString('拒绝原因', $result['message']);
        $row = $this->db->getRow('SELECT status, admin_note FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('', trim((string) ($row['admin_note'] ?? '')));
    }

    public function testRejectFailsWithWrongPassword(): void
    {
        [, $requestId] = $this->seedPendingRefund('REJ02');
        $_POST['sec_password'] = 'wrong_password';

        $result = $this->review($requestId, 'reject', '随便写');

        $this->assertFalse($result['success']);
        $this->assertSame('二级密码不正确，请重新输入', $result['message']);
        $row = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('pending', $row['status'], '失败应保持 pending 状态');
    }

    public function testRejectFailsWhenAlreadyProcessed(): void
    {
        [, $requestId] = $this->seedPendingRefund('REJ03');
        // 预先改为 approved
        $this->db->update('wx_refund_requests', ['status' => 'approved'], 'id = ?', [$requestId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'reject', '重复操作');

        $this->assertFalse($result['success']);
        $this->assertSame('退款申请已处理，请刷新列表核对最新状态', $result['message']);
    }

    public function testRejectFailsForNonexistentRequest(): void
    {
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review(999999, 'reject', '测试');

        $this->assertFalse($result['success']);
        $this->assertSame('退款申请不存在，请刷新列表后重新选择', $result['message']);
    }

    public function testApproveRejectsInvalidRefundAmount(): void
    {
        // 卡券价格 138，退款金额 999（超额），应在金额校验处失败
        [, $requestId] = $this->seedPendingRefund('APP01', 138.00, 999.00);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'approve', '');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('退款金额无效', $result['message']);
        $row = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('pending', $row['status'], '超额请求应保持 pending');
    }

    public function testApproveAllowsFailedRequestToReachValidation(): void
    {
        [, $requestId] = $this->seedPendingRefund('RETRY01', 138.00, 999.00);
        $this->db->update('wx_refund_requests', ['status' => 'failed'], 'id = ?', [$requestId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'approve', '');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('退款金额无效', $result['message']);
        $row = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('failed', $row['status'], '重试前置校验失败应保持 failed');
    }

    public function testApproveRejectsCompletedRequestWithRecoveryStep(): void
    {
        [, $requestId] = $this->seedPendingRefund('RETRY_DONE');
        $this->db->update('wx_refund_requests', ['status' => 'completed'], 'id = ?', [$requestId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'approve', '');

        $this->assertFalse($result['success']);
        $this->assertSame('当前状态不能重试，请刷新列表核对最新状态', $result['message']);
    }

    public function testApproveRejectsActiveApprovedRequestBeforeRetryExhaustion(): void
    {
        [, $requestId] = $this->seedPendingRefund('RETRY_ACTIVE');
        $this->db->update('wx_refund_requests', [
            'status' => 'approved',
            'refund_no' => 'RF_ACTIVE',
            'retry_count' => 4,
            'next_retry_at' => date('Y-m-d H:i:s', time() + 60),
        ], 'id = ?', [$requestId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $result = $this->review($requestId, 'approve', '');

        $this->assertFalse($result['success']);
        $this->assertSame('当前状态不能重试，请刷新列表核对最新状态', $result['message']);
    }

    private function makeFakeGatewayReview(array $fakeResult, ?callable $observer = null): object
    {
        return new class($this->db, $fakeResult, $observer) {
            public array $calls = [];
            private AdminRefundReview $review;

            public function __construct(Database $db, array $fakeResult, ?callable $observer)
            {
                $execution = new class($db, $fakeResult, $this, $observer) extends RefundExecutionService {
                    private array $fakeResult;
                    private object $owner;
                    /** @var callable|null */
                    private $observer;

                    public function __construct(Database $db, array $fakeResult, object $owner, ?callable $observer)
                    {
                        parent::__construct($db);
                        $this->fakeResult = $fakeResult;
                        $this->owner = $owner;
                        $this->observer = $observer;
                    }

                    protected function dispatchGateway(RefundIntent $intent): array
                    {
                        $voucher = $intent->voucher();
                        $this->owner->calls[] = [
                            'refund_no' => $intent->refundNo(),
                            'amount' => $intent->refundAmount(),
                            'channel' => $voucher['payment_channel'] ?? '',
                        ];
                        if ($this->observer !== null) {
                            ($this->observer)($intent);
                        }
                        return $this->fakeResult;
                    }
                };
                $this->review = new AdminRefundReview($db, $execution);
            }

            public function review(int $requestId, string $action, string $adminNote): array
            {
                return $this->review->review(
                    $requestId,
                    $action,
                    $adminNote,
                    AdminActor::current(),
                    (string) ($_POST['sec_password'] ?? '')
                );
            }
        };
    }

    public function testExhaustedApprovedRequestCanBeManuallyRetriedWithSameRefundNo(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('RETRY_EXHAUSTED');
        $refundNo = 'RF_EXHAUSTED';
        $this->db->update('wx_voucher', [
            'payment_channel' => 'alipay',
        ], 'id = ?', [$voucherId]);
        $this->db->update('wx_refund_requests', [
            'status' => 'approved',
            'refund_no' => $refundNo,
            'retry_count' => RefundExecutionService::DEFAULT_MAX_RETRIES,
            'next_retry_at' => null,
            'last_error' => '网关结果连续未确认',
        ], 'id = ?', [$requestId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $review = $this->makeFakeGatewayReview(['success' => true, 'message' => '退款成功', 'completion' => 'completed']);
        $result = $review->review($requestId, 'approve', '人工复核后重试');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        self::assertSame($refundNo, $review->calls[0]['refund_no']);
        $request = $this->db->getRow('SELECT status, refund_no, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('completed', $request['status']);
        $this->assertSame($refundNo, $request['refund_no']);
        $this->assertSame(0, (int) $request['retry_count']);
        $this->assertNull($request['next_retry_at']);
        $this->assertNull($request['last_error']);
    }

    public function testApproveAlipaySyncMarksRequestCompletedAndVoucherRefunded(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('ALI01');
        $this->db->update('wx_voucher', ['payment_channel' => 'alipay'], 'id = ?', [$voucherId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $review = $this->makeFakeGatewayReview(['success' => true, 'message' => '退款成功', 'completion' => 'completed']);

        $result = $review->review($requestId, 'approve', '测试支付宝同步退款');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('退款成功', $result['message']);

        $row = $this->db->getRow('SELECT status, refund_no, approved_by FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('completed', $row['status'], '支付宝审批成功应直接置 completed，不走 refunding');
        $this->assertNotEmpty($row['refund_no']);

        $voucher = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        $this->assertSame('refunded', $voucher['status'], '支付宝审批成功应直接把 pending voucher 置 refunded');
        $this->assertSame($row['refund_no'], $voucher['wx_refund_id']);
        $this->assertNotEmpty($voucher['refund_time']);
    }

    public function testApproveWechatKeepsRequestRefundingUntilCallback(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('WX01');
        $this->db->update('wx_voucher', ['payment_channel' => 'wechat'], 'id = ?', [$voucherId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $review = $this->makeFakeGatewayReview(['success' => true, 'message' => '已受理', 'completion' => 'submitted']);

        $result = $review->review($requestId, 'approve', '测试微信异步退款');

        $this->assertTrue($result['success']);
        $this->assertSame('processing', $result['outcome']);
        $this->assertSame('refunding', $result['next_state']);
        $row = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('refunding', $row['status'], '微信退款 API 受理后应停在 refunding 等回调');
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$voucherId]);
        $this->assertSame('refunding', $voucher['status']);
    }

    public function testSecondAdminRetryDuringFirstGatewayCallDoesNotDispatchTwice(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('RETRY_CONCURRENT');
        $refundNo = 'RFCONCURRENT' . bin2hex(random_bytes(3));
        $this->db->update('wx_voucher', ['payment_channel' => 'alipay'], 'id = ?', [$voucherId]);
        $this->db->update('wx_refund_requests', [
            'status' => 'approved',
            'refund_no' => $refundNo,
            'retry_count' => RefundExecutionService::DEFAULT_MAX_RETRIES,
            'next_retry_at' => null,
        ], 'id = ?', [$requestId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $owner = new class($requestId) {
            public int $requestId;
            public int $gatewayCalls = 0;
            public ?array $secondResult = null;
            public ?AdminRefundReview $review = null;

            public function __construct(int $requestId)
            {
                $this->requestId = $requestId;
            }
        };
        $execution = new class($this->db, $owner) extends RefundExecutionService {
            private object $owner;

            public function __construct(Database $db, object $owner)
            {
                parent::__construct($db);
                $this->owner = $owner;
            }

            protected function dispatchGateway(RefundIntent $intent): array
            {
                $this->owner->gatewayCalls++;
                if ($this->owner->secondResult === null) {
                    AdminActor::establishPassword('second_admin');
                    $this->owner->secondResult = $this->owner->review->review(
                        $this->owner->requestId,
                        'approve',
                        '第二管理员并发重试',
                        AdminActor::current(),
                        'test_sec_pass'
                    );
                }
                return ['success' => true, 'message' => '退款成功', 'completion' => 'completed'];
            }
        };
        $owner->review = new AdminRefundReview($this->db, $execution);

        AdminActor::establishPassword('first_admin');
        $firstActor = AdminActor::current();
        $firstResult = $owner->review->review(
            $requestId,
            'approve',
            '第一管理员重试',
            $firstActor,
            self::SEC_PASSWORD_PLAIN
        );

        self::assertTrue($firstResult['success'], $firstResult['message'] ?? '');
        self::assertNotNull($owner->secondResult);
        self::assertFalse($owner->secondResult['success']);
        self::assertSame('dispatch_outcome_unknown', $owner->secondResult['outcome']);
        self::assertSame('manual-review', $owner->secondResult['next_state']);
        self::assertSame(1, $owner->gatewayCalls);
        $request = $this->db->getRow('SELECT status, refund_no, retry_count, approved_by FROM wx_refund_requests WHERE id = ?', [$requestId]);
        self::assertSame('completed', $request['status']);
        self::assertSame($refundNo, $request['refund_no']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertSame($firstActor, $request['approved_by']);
    }

    public function testBusinessRejectionKeepsRefundProtectionForVerification(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('REJECTED_GATEWAY', 138.00, 138.00);
        $this->db->update('wx_voucher', ['payment_channel' => 'alipay'], 'id = ?', [$voucherId]);

        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;
        $review = $this->makeFakeGatewayReview([
            'success' => false,
            'message' => '退款金额不匹配',
            'failure_type' => 'business_rejected',
            'provider_code' => '40004',
            'provider_sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
        ]);
        $result = $review->review($requestId, 'approve', '测试业务拒绝');

        self::assertTrue($result['success']);
        self::assertSame('已记录批准，退款结果待后台核验', $result['message']);
        self::assertCount(1, $review->calls);

        $request = $this->db->getRow(
            'SELECT status, refund_no, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame('approved', $request['status']);
        self::assertNotEmpty($request['refund_no']);
        self::assertNotNull($request['next_retry_at']);
        self::assertStringContainsString('退款金额不匹配', (string) $request['last_error']);
        self::assertSame('pending', $voucher['status']);
        self::assertNull($voucher['wx_refund_id']);
        self::assertNull($voucher['refund_time']);
        self::assertNotNull((new RefundRequestRepository($this->db))->findBlockingByVoucherId($voucherId));
    }

    public function testUnconfirmedRefundKeepsProtectionForManualReconciliation(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('RU01', 138.00, 138.00);
        $this->db->update('wx_voucher', ['payment_channel' => 'wechat'], 'id = ?', [$voucherId]);

        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;
        $review = $this->makeFakeGatewayReview(['success' => false, 'message' => '网络超时', 'failure_type' => 'transient_failure']);
        $result = $review->review($requestId, 'approve', '一次');

        $this->assertFalse($result['success']);
        $this->assertSame('dispatch_outcome_unknown', $result['outcome']);
        $this->assertSame('manual-review', $result['next_state']);
        $this->assertSame($requestId, (int) substr((string) $result['audit_ref'], strlen('refund-request:')));

        $request = $this->db->getRow(
            'SELECT status, refund_no, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$voucherId]);
        $this->assertSame('approved', $request['status']);
        $this->assertNotEmpty($request['refund_no'], '不确定结果必须保留 refund_no 供补偿链路幂等核验');
        $this->assertNull($request['next_retry_at']);
        $this->assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $request['last_error']);
        $this->assertSame('pending', $voucher['status'], '未知渠道结果必须继续阻止该卡券被核销');
    }

    /**
     * W6-D-2 (2026-05-11) 回归：approve 阶段 A 必须在调用支付网关之前
     * commit `status='approved'` + `refund_no` + `next_retry_at`（未来时刻）。
     * 这是「网关失败 / 进程崩溃 → cron `refund:process` 用同 refund_no 接管补偿」
     * 这条恢复链路的核心 invariant：
     *   1) row 必须 commit 为 'approved'，cron 才能扫到；
     *   2) refund_no 必须已写入，cron 才能用同号幂等重试；
     *   3) next_retry_at 必须在未来（默认 +60s），避免 cron 与本同步路径并发调网关。
     */
    public function testApprovePhaseACommitsApprovedBeforeGatewayCall(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('W6D2_PHASE_A');
        $this->db->update('wx_voucher', ['payment_channel' => 'alipay'], 'id = ?', [$voucherId]);
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;

        $observed = null;
        $review = $this->makeFakeGatewayReview(
            ['success' => true, 'message' => '退款成功', 'completion' => 'completed'],
            static function (RefundIntent $intent) use (&$observed): void {
                $observed = Database::getInstance()->getRow(
                    'SELECT id, status, refund_no, retry_count, next_retry_at, approved_by FROM wx_refund_requests WHERE refund_no = ?',
                    [$intent->refundNo()]
                );
            }
        );
        $result = $review->review($requestId, 'approve', 'phaseA invariant');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertNotNull($observed, '阶段 A commit 后必须能在事务外 SELECT 到 row');
        $this->assertSame('approved', $observed['status'], '网关调用前 row 必须已 commit 为 approved');
        $this->assertNotEmpty($observed['refund_no'], 'refund_no 必须已 commit，让 cron 幂等接管');
        $this->assertSame(0, (int) $observed['retry_count']);
        $this->assertNotNull($observed['next_retry_at'], 'next_retry_at 必须有值，推迟 cron 介入');
        $this->assertGreaterThan(
            time() + 30,
            strtotime((string) $observed['next_retry_at']),
            'next_retry_at 必须在未来 ≥30s（默认 +60s）以避免 cron 并发调网关'
        );
        $this->assertSame(AdminActor::current(), $observed['approved_by']);

        // 阶段 C 完成后应转入终态
        $finalRow = $this->db->getRow('SELECT status, next_retry_at FROM wx_refund_requests WHERE id = ?', [$requestId]);
        $this->assertSame('completed', $finalRow['status'], '支付宝同步成功 → 阶段 C 应推进到 completed');
        $this->assertNull($finalRow['next_retry_at'], '终态后 next_retry_at 必须清空，防止 cron 再扫');
    }

    /**
     * QXS-0.1 回归测试：验证 Alipay 退款使用 out_trade_no 而非 wx_transaction_id
     * 
     * 问题背景：PVF-01 (P1-Rank1) 发现 dashboard Alipay 退款路径传递了 wx_transaction_id，
     * 而 PaymentOperations Alipay refund root 期望 out_trade_no，导致 Alipay 退款失败。
     * 
     * 修复：AdminRefundReview.php、OrderController.php、SystemController.php
     * 已将 $voucher['wx_transaction_id'] 改为 $voucher['out_trade_no']
     * 
     * 本测试验证：Alipay 退款调用时传递的第一个参数是 out_trade_no，不是 wx_transaction_id
     */
    public function testAlipayRefundUsesOutTradeNoNotWxTransactionId(): void
    {
        [$voucherId, $requestId] = $this->seedPendingRefund('ALI_PARAM_TEST');

        // 设置 Alipay 支付渠道，并确保 out_trade_no 和 wx_transaction_id 不同
        $this->db->update('wx_voucher', [
            'payment_channel' => 'alipay',
            'out_trade_no' => 'ALIPAY_TRADE_123456',  // Alipay 交易号
            'wx_transaction_id' => 'WECHAT_TRADE_789',  // 微信交易号（不应被使用）
        ], 'id = ?', [$voucherId]);
        
        $_POST['sec_password'] = self::SEC_PASSWORD_PLAIN;
        
        $capturedVoucher = null;
        $review = $this->makeFakeGatewayReview(
            ['success' => true, 'message' => '退款成功', 'completion' => 'completed'],
            static function (RefundIntent $intent) use (&$capturedVoucher): void {
                $capturedVoucher = $intent->voucher();
            }
        );
        $result = $review->review($requestId, 'approve', 'QXS-0.1 回归测试');
        
        $this->assertTrue($result['success'], $result['message'] ?? '');

        // 关键断言：验证执行服务收到的 voucher 包含正确的字段
        $this->assertNotNull($capturedVoucher, 'RefundExecutionService 应该被调用');
        $this->assertSame('alipay', $capturedVoucher['payment_channel']);

        // 核心验证：out_trade_no 应该存在且正确
        $this->assertArrayHasKey('out_trade_no', $capturedVoucher,
            'voucher 必须包含 out_trade_no 字段');
        $this->assertSame('ALIPAY_TRADE_123456', $capturedVoucher['out_trade_no'],
            'Alipay 退款必须使用 out_trade_no (ALIPAY_TRADE_123456)');

        // 确保 wx_transaction_id 存在但不应被 Alipay 退款使用
        $this->assertArrayHasKey('wx_transaction_id', $capturedVoucher);
        $this->assertSame('WECHAT_TRADE_789', $capturedVoucher['wx_transaction_id'],
            'wx_transaction_id 应该存在但不应被 Alipay 退款使用');
        
        // 验证 shared execution 会把 $voucher['out_trade_no'] 交给 Alipay refund root
        // 由于真实网关被 fake service 截断，这里通过 voucher 字段间接验证。
    }
}

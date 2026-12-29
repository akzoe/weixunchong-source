<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundsRetryProcessor.php';
require_once APP_ROOT . '/core/modules/ProviderCircuit/CircuitBreaker.php';

class RefundsRetryProcessorFakeGateway extends RefundsRetryProcessor
{
    public static array $calls = [];
    /** @var list<int>|null */
    public static ?array $eligibleRequestIds = null;
    /** @var array<string,mixed>|null */
    public static ?array $wechatGatewayResult = null;

    protected static function loadEligibleRows(Database $db, array $where, array $params, int $batchSize): array
    {
        if (self::$eligibleRequestIds === null) {
            return parent::loadEligibleRows($db, $where, $params, $batchSize);
        }

        if (self::$eligibleRequestIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count(self::$eligibleRequestIds), '?'));
        return $db->getAllStrict(
            "SELECT r.id, r.voucher_id, r.refund_no, r.refund_amount, r.retry_count, r.last_error,
                    v.voucher_code, v.wx_transaction_id, v.out_trade_no, v.price,
                    v.source, v.payment_channel, v.status AS voucher_status, v.wx_refund_id,
                    v.id AS voucher_row_id
               FROM wx_refund_requests r
          INNER JOIN wx_voucher v ON v.id = r.voucher_id
              WHERE r.id IN ({$placeholders})
              ORDER BY r.created_at ASC
              LIMIT ?",
            array_merge(self::$eligibleRequestIds, [$batchSize])
        );
    }

    protected static function makeRefundExecutionService(Database $db): RefundExecutionService
    {
        $alipayGateway = new class implements RefundGateway {
            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorFakeGateway::$calls[] = [
                    'channel' => 'alipay',
                    'refund_no' => $intent->refundNo(),
                    'voucher_id' => (int) $intent->voucher()['voucher_id'],
                ];
                return [
                    'success' => true,
                    'refund_id' => '',
                    'completion' => 'completed',
                ];
            }
        };
        $wechatGateway = new class implements RefundGateway {
            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorFakeGateway::$calls[] = [
                    'channel' => 'wechat',
                    'refund_no' => $intent->refundNo(),
                    'voucher_id' => (int) $intent->voucher()['voucher_id'],
                ];
                return RefundsRetryProcessorFakeGateway::$wechatGatewayResult ?? [
                    'success' => true,
                    'refund_id' => 'WXREF_' . $intent->refundNo(),
                    'completion' => 'submitted',
                ];
            }
        };

        return new RefundExecutionService($db, [
            'alipay' => $alipayGateway,
            'wechat' => $wechatGateway,
        ]);
    }
}

/**
 * RefundsRetryProcessor 集成测试
 *
 * 覆盖状态机分支（不实际调用外部网关，靠数据缺失触发各 success/failed 路径）：
 *  - retry exhaustion: retry_count=4 + 网关结果不确定 → 停止自动重试并保留权益保护
 *  - retry backoff: 失败一次 → retry_count++, next_retry_at 设置
 *  - amount invalid: refund_amount > price → 永久 failed（不进网关调用）
 *  - refund_no missing: approved 但 refund_no 空 → 永久 failed
 *  - future next_retry_at: 不被本批次取出
 *  - INNER JOIN 缺 voucher: 该 refund_request 不被处理
 */
final class RefundsRetryProcessorTest extends IntegrationTestCase
{
    public static int $executionGatewayCalls = 0;
    private string $voucherCodePrefix;

    protected function tearDown(): void
    {
        EnvConfig::reload();
        $metricDir = APP_ROOT . '/tmp/metrics/refund_retry_processor';
        foreach (glob($metricDir . '/*.json') ?: [] as $metricFile) {
            @unlink($metricFile);
        }
        @rmdir($metricDir);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', false);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', false);
        $this->voucherCodePrefix = 'XCRT' . substr(bin2hex(random_bytes(2)), 0, 4);
        RefundsRetryProcessorFakeGateway::$calls = [];
        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = null;
        RefundsRetryProcessorFakeGateway::$wechatGatewayResult = null;
        self::$executionGatewayCalls = 0;
        CircuitBreaker::reset('wechat_refund');
        CircuitBreaker::reset('alipay_refund');
        // 处理器按全局 created_at 排队；清理整个本测试命名空间，避免旧随机前缀残留抢占 batch。
        $this->db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code LIKE 'XCRT%'");
        $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code LIKE 'XCRT%'");
    }

    /** 创建 wx_voucher 并返回 id；不带 wx_transaction_id 时，退款调用会立即失败 */
    private function insertVoucher(array $overrides = []): int
    {
        $code = $this->voucherCodePrefix . substr(bin2hex(random_bytes(3)), 0, 6);
        $row = array_merge([
            'voucher_code' => $code,
            'user_openid' => 'oTEST_' . bin2hex(random_bytes(4)),
            'plan_type' => '39',
            'price' => 39.00,
            'status' => 'pending',
            // 唯一非空：避免 DB uk_wx_transaction_id 重复；测试通过 root gateway seam 控制结果，绝不触达真实网关。
            'wx_transaction_id' => 'TEST_RR_' . bin2hex(random_bytes(8)),
            'out_trade_no' => 'OUT' . bin2hex(random_bytes(6)),
            'source' => 'buy',
            'payment_channel' => 'wechat',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 30 * 86400),
        ], $overrides);
        return (int) $this->db->insert('wx_voucher', $row);
    }

    /** 创建 wx_refund_requests 并返回 id */
    private function insertRefundRequest(int $voucherId, array $overrides = []): int
    {
        $voucher = $this->db->getRow('SELECT voucher_code FROM wx_voucher WHERE id = ?', [$voucherId]);
        $row = array_merge([
            'voucher_id' => $voucherId,
            'voucher_code' => $voucher['voucher_code'] ?? ($this->voucherCodePrefix . 'X'),
            'refund_amount' => 39.00,
            'status' => 'approved',
            'refund_no' => 'RF' . bin2hex(random_bytes(8)),
            'retry_count' => 0,
        ], $overrides);
        return (int) $this->db->insert('wx_refund_requests', $row);
    }

    public function testGatewayFailureIncrementsRetryAndSchedulesNext(): void
    {
        // 这里是渠道返回的明确业务拒绝；未知结果（timeout/exception/unknown）另行隔离。
        $vid = $this->insertVoucher();
        $rid = $this->insertRefundRequest($vid, ['retry_count' => 0]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$rid];
        RefundsRetryProcessorFakeGateway::$wechatGatewayResult = [
            'success' => false,
            'message' => 'provider rejected refund',
            'failure_type' => 'business_rejected',
        ];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertGreaterThanOrEqual(1, $stats['processed']);
        self::assertGreaterThanOrEqual(1, $stats['retried']);

        $row = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$rid]
        );
        self::assertSame('approved', $row['status'], '失败一次 → 仍 approved 等下次重试');
        self::assertSame(1, (int) $row['retry_count']);
        self::assertNotNull($row['next_retry_at']);
        self::assertNotEmpty($row['last_error']);
    }

    public function testGatewayTimeoutPastConfiguredBoundarySchedulesRetryWithoutFundsMutation(): void
    {
        $vid = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'pending',
        ]);
        $refundNo = 'RFTIMEOUT' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, [
            'refund_no' => $refundNo,
            'retry_count' => 0,
            'next_retry_at' => date('Y-m-d H:i:s', time() - 1),
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);

        $result = $this->fakeExecutionService('slow_timeout')->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $rid,
            $voucher,
            $refundNo,
            39.00,
            [
                'voucher_id' => $vid,
                'retry_count' => 0,
                'max_retries' => 5,
            ]
        ));

        self::assertFalse($result->success());
        self::assertTrue($result->terminal(), '未知渠道结果必须进入人工隔离');
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertSame('退款渠道结果尚未确认，已停止重复发起，请人工核对', $result->message());
        self::assertSame(1, self::$executionGatewayCalls, 'one timeout event must produce one gateway attempt');

        $request = $this->db->getRow(
            'SELECT status, refund_no, retry_count, dispatch_token, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$rid]
        );
        $voucherAfter = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('approved', $request['status']);
        self::assertSame($refundNo, $request['refund_no']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertNull($request['next_retry_at']);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $request['last_error']);
        self::assertSame('pending', $voucherAfter['status']);
        self::assertNull($voucherAfter['wx_refund_id']);
        self::assertNull($voucherAfter['refund_time']);
    }

    public function testRetryExhaustedKeepsRefundProtectionForManualVerification(): void
    {
        // retry_count=4 + 一次明确业务拒绝 = 5 (MAX_RETRIES)
        $vid = $this->insertVoucher(['status' => 'refunding']);
        $refundNo = 'RFEXHAUST' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, ['refund_no' => $refundNo, 'retry_count' => 4]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$rid];
        RefundsRetryProcessorFakeGateway::$wechatGatewayResult = [
            'success' => false,
            'message' => 'provider rejected refund',
            'failure_type' => 'business_rejected',
        ];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertGreaterThanOrEqual(1, $stats['exhausted']);
        $row = $this->db->getRow(
            'SELECT status, refund_no, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$rid]
        );
        $voucher = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('approved', $row['status']);
        self::assertSame($refundNo, $row['refund_no']);
        self::assertSame(5, (int) $row['retry_count']);
        self::assertNull($row['next_retry_at'], '达到上限后停止自动调用，转人工核验');
        self::assertNotEmpty($row['last_error']);
        self::assertSame('refunding', $voucher['status'], '结果不确定时不得恢复权益');
        self::assertNull($voucher['refund_time']);
    }

    public function testAmountInvalidMarksFailedImmediatelyAndRestoresVoucher(): void
    {
        // refund_amount > price → 永久 failed，不重试
        $vid = $this->insertVoucher(['price' => 39.00, 'status' => 'refunding']);
        $rid = $this->insertRefundRequest($vid, ['refund_amount' => 99.00, 'retry_count' => 0]);

        $stats = RefundsRetryProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['exhausted']);
        $row = $this->db->getRow('SELECT status, refund_no, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('failed', $row['status']);
        self::assertNull($row['refund_no'], '确定性本地失败恢复权益时必须同时解除退款阻塞标记');
        self::assertStringContainsString('amount', (string) $row['last_error']);
        self::assertSame('pending', $voucher['status']);
        self::assertNull((new RefundRequestRepository($this->db))->findBlockingByVoucherId($vid));
    }

    public function testRefundNoMissingMarksFailedImmediatelyAndRestoresVoucher(): void
    {
        $vid = $this->insertVoucher(['status' => 'refunding']);
        $rid = $this->insertRefundRequest($vid, ['refund_no' => '', 'retry_count' => 0]);

        $stats = RefundsRetryProcessor::run(10);

        self::assertGreaterThanOrEqual(1, $stats['exhausted']);
        $row = $this->db->getRow('SELECT status, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('failed', $row['status']);
        self::assertStringContainsString('refund_no missing', (string) $row['last_error']);
        self::assertSame('pending', $voucher['status']);
    }

    public function testFutureNextRetryIsSkipped(): void
    {
        // next_retry_at 设在未来 1 小时 → 不应被本批次取出
        $vid = $this->insertVoucher();
        $rid = $this->insertRefundRequest($vid, [
            'next_retry_at' => date('Y-m-d H:i:s', time() + 3600),
            'retry_count' => 0,
        ]);

        RefundsRetryProcessor::run(10);

        $row = $this->db->getRow(
            'SELECT status, retry_count FROM wx_refund_requests WHERE id = ?',
            [$rid]
        );
        self::assertSame('approved', $row['status'], 'future next_retry_at 不应被处理');
        self::assertSame(0, (int) $row['retry_count']);
    }

    public function testNonApprovedStatusIsSkipped(): void
    {
        // status=pending（admin 还没批准）→ 不应被处理
        $vid = $this->insertVoucher();
        $rid = $this->insertRefundRequest($vid, ['status' => 'pending']);

        RefundsRetryProcessor::run(10);

        $row = $this->db->getRow('SELECT status, retry_count FROM wx_refund_requests WHERE id = ?', [$rid]);
        self::assertSame('pending', $row['status'], 'pending 状态不应进入扫描批次');
        self::assertSame(0, (int) $row['retry_count']);
    }

    public function testRetryUsesPaymentChannelForAlipayEvenWhenSourceIsBuy(): void
    {
        $vid = $this->insertVoucher([
            'source' => 'buy',
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $rid = $this->insertRefundRequest($vid, ['refund_no' => 'RFALI' . bin2hex(random_bytes(4))]);

        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertGreaterThanOrEqual(1, $stats['initiated']);
        self::assertSame('alipay', RefundsRetryProcessorFakeGateway::$calls[0]['channel'] ?? null);
        $request = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('completed', $request['status']);
        self::assertSame('refunded', $voucher['status']);
    }

    public function testSuccessfulAlipayAfterSalesKeepsUsedVoucherStatus(): void
    {
        $vid = $this->insertVoucher([
            'source' => 'buy',
            'payment_channel' => 'alipay',
            'status' => 'used',
        ]);
        $refundNo = 'RFUSEDALI' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, ['refund_no' => $refundNo]);

        RefundsRetryProcessorFakeGateway::run(10);

        $request = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('completed', $request['status']);
        self::assertSame('used', $voucher['status']);
        self::assertSame($refundNo, $voucher['wx_refund_id']);
    }

    public function testSuccessfulWechatAfterSalesKeepsUsedVoucherStatus(): void
    {
        $vid = $this->insertVoucher([
            'source' => 'buy',
            'payment_channel' => 'wechat',
            'status' => 'used',
        ]);
        $refundNo = 'RFUSEDWX' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, ['refund_no' => $refundNo]);

        RefundsRetryProcessorFakeGateway::run(10);

        $request = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('refunding', $request['status']);
        self::assertSame('used', $voucher['status']);
        self::assertSame('wechat', RefundsRetryProcessorFakeGateway::$calls[0]['channel'] ?? null);
    }

    public function testSuccessfulExpiredVoucherTransitionsForRetry(): void
    {
        $vid = $this->insertVoucher([
            'source' => 'buy',
            'payment_channel' => 'alipay',
            'status' => 'expired',
        ]);
        $rid = $this->insertRefundRequest($vid, ['refund_no' => 'RFEXP' . bin2hex(random_bytes(4))]);

        RefundsRetryProcessorFakeGateway::run(10);

        $request = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('completed', $request['status']);
        self::assertSame('refunded', $voucher['status']);
    }

    public function testAlipayVoucherDriftIsRejectedBeforeGatewayCall(): void
    {
        $vid = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $refundNo = 'RFCOMPALI' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, ['refund_no' => $refundNo]);
        $snapshot = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
        $this->db->update('wx_voucher', ['status' => 'used'], 'id = ?', [$vid]);

        $result = $this->fakeExecutionService('success')->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            $rid,
            $snapshot,
            $refundNo,
            39.00,
            ['voucher_id' => $vid]
        ));

        self::assertFalse($result->success());
        self::assertSame('invariant_precondition_mismatch', $result->outcome());
        self::assertSame(0, self::$executionGatewayCalls, '权益状态漂移时不得触达支付宝退款渠道');
        $request = $this->db->getRow('SELECT status, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('approved', $request['status']);
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertSame('used', $voucher['status']);
        self::assertNull($voucher['wx_refund_id']);
    }

    public function testWechatVoucherDriftIsRejectedBeforeGatewayCall(): void
    {
        $vid = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'pending',
        ]);
        $refundNo = 'RFCOMPWX' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, ['refund_no' => $refundNo]);
        $snapshot = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
        $this->db->update('wx_voucher', ['status' => 'used'], 'id = ?', [$vid]);

        $result = $this->fakeExecutionService('success')->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            $rid,
            $snapshot,
            $refundNo,
            39.00,
            ['voucher_id' => $vid]
        ));

        self::assertFalse($result->success());
        self::assertSame('invariant_precondition_mismatch', $result->outcome());
        self::assertSame(0, self::$executionGatewayCalls, '权益状态漂移时不得触达微信退款渠道');
        $request = $this->db->getRow('SELECT status, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucher = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('approved', $request['status']);
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertSame('used', $voucher['status']);
        self::assertNull($voucher['wx_refund_id']);
    }

    public function testRefundExecutionPolicyMatrixForGatewayAndTerminalFailures(): void
    {
        $cases = [
            'review gateway exception is quarantined after dispatch claim' => [
                'intent' => RefundIntent::REVIEW_APPROVE,
                'mode' => 'exception',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'refund_dispatch_pending',
                'success' => false,
                'outcome' => 'dispatch_outcome_unknown',
            ],
            'direct gateway exception is quarantined after dispatch claim' => [
                'intent' => RefundIntent::DIRECT_REFUND,
                'mode' => 'exception',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'refund_dispatch_pending',
                'success' => false,
                'outcome' => 'dispatch_outcome_unknown',
            ],
            'cron gateway exception is quarantined after dispatch claim' => [
                'intent' => RefundIntent::CRON_RETRY,
                'mode' => 'exception',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'refund_dispatch_pending',
                'success' => false,
                'outcome' => 'dispatch_outcome_unknown',
            ],
            'review gateway failure remains unconfirmed' => [
                'intent' => RefundIntent::REVIEW_APPROVE,
                'mode' => 'hard_failure',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'gateway rejected',
                'success' => true,
                'outcome' => 'gateway_failure_deferred',
            ],
            'direct gateway hard failure defers to cron' => [
                'intent' => RefundIntent::DIRECT_REFUND,
                'mode' => 'hard_failure',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'gateway rejected',
                'success' => true,
                'outcome' => 'gateway_failure_deferred',
            ],
            'cron gateway hard failure schedules retry' => [
                'intent' => RefundIntent::CRON_RETRY,
                'mode' => 'hard_failure',
                'request_status' => 'approved',
                'retry_count' => 1,
                'last_error_contains' => 'gateway rejected',
                'success' => false,
                'outcome' => 'cron_retry_scheduled',
            ],
            'review business rejection remains protected for verification' => [
                'intent' => RefundIntent::REVIEW_APPROVE,
                'mode' => 'business_rejected',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'gateway rejected',
                'success' => true,
                'outcome' => 'gateway_failure_deferred',
            ],
            'cron business rejection schedules verification retry' => [
                'intent' => RefundIntent::CRON_RETRY,
                'mode' => 'business_rejected',
                'request_status' => 'approved',
                'retry_count' => 1,
                'last_error_contains' => 'gateway rejected',
                'success' => false,
                'outcome' => 'cron_retry_scheduled',
            ],
            'review terminal sync failure defers to cron' => [
                'intent' => RefundIntent::REVIEW_APPROVE,
                'mode' => 'terminal_failure',
                'request_status' => 'approved',
                'retry_count' => 0,
                'last_error_contains' => 'external_success_pending_local_sync',
                'success' => true,
                'outcome' => 'terminal_sync_deferred',
            ],
            'direct terminal sync failure records last_error' => [
                'intent' => RefundIntent::DIRECT_REFUND,
                'mode' => 'terminal_failure',
                'request_status' => 'refunding',
                'retry_count' => 0,
                'last_error_contains' => 'external_success_pending_local_sync',
                'success' => true,
                'outcome' => 'terminal_sync_deferred',
            ],
            'cron terminal sync failure defers without retry increment' => [
                'intent' => RefundIntent::CRON_RETRY,
                'mode' => 'terminal_failure',
                'request_status' => 'refunding',
                'retry_count' => 0,
                'last_error_contains' => 'external_success_pending_local_sync',
                'success' => false,
                'outcome' => 'cron_terminal_sync_deferred',
            ],
        ];

        foreach ($cases as $label => $case) {
            $voucherStatus = (string) ($case['voucher_status'] ?? 'pending');
            $vid = $this->insertVoucher([
                'voucher_code' => $this->voucherCodePrefix . 'POL' . substr(md5($label), 0, 6),
                'payment_channel' => 'alipay',
                'status' => 'pending',
            ]);
            if (($case['voucher_status'] ?? '') !== '') {
                $this->db->update('wx_voucher', ['status' => $case['voucher_status']], 'id = ?', [$vid]);
            }
            $refundNo = 'RFPOL' . substr(md5($label), 0, 12);
            $rid = $this->insertRefundRequest($vid, [
                'refund_no' => $refundNo,
                'retry_count' => 0,
                'next_retry_at' => date('Y-m-d H:i:s', time() - 10),
            ]);
            if ($case['intent'] === RefundIntent::DIRECT_REFUND) {
                $this->db->update('wx_voucher', ['wx_refund_id' => $refundNo], 'id = ?', [$vid]);
            }
            $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
            $service = $this->fakeExecutionService($case['mode']);

            $result = $service->execute(new RefundIntent(
                $case['intent'],
                $rid,
                $voucher,
                (string) $this->db->getRow('SELECT refund_no FROM wx_refund_requests WHERE id = ?', [$rid])['refund_no'],
                39.00,
                [
                    'voucher_id' => $vid,
                    'voucher_status' => $voucherStatus,
                    'admin_note' => 'matrix',
                    'retry_count' => 0,
                    'max_retries' => 5,
                ]
            ));
            $request = $this->db->getRow('SELECT status, retry_count, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
            $voucherAfter = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);

            self::assertSame($case['success'], $result->success(), $label);
            self::assertSame($case['outcome'], $result->outcome(), $label);
            self::assertSame($case['request_status'], $request['status'], $label);
            self::assertSame($case['retry_count'], (int) $request['retry_count'], $label);
            if ($case['mode'] === 'hard_failure' && $case['intent'] === RefundIntent::REVIEW_APPROVE) {
                self::assertSame('pending', $voucherAfter['status'], $label);
            }
            if ($case['mode'] === 'business_rejected') {
                self::assertTrue($result->deferred(), $label);
                self::assertFalse($result->terminal(), $label);
                self::assertSame('pending', $voucherAfter['status'], $label);
                $requestAfter = $this->db->getRow('SELECT refund_no FROM wx_refund_requests WHERE id = ?', [$rid]);
                self::assertNotEmpty($requestAfter['refund_no'], $label);
            }
            if (($case['last_error_empty'] ?? false) === true) {
                self::assertTrue($request['last_error'] === null || $request['last_error'] === '', $label);
            }
            if (isset($case['last_error_contains'])) {
                self::assertStringContainsString($case['last_error_contains'], (string) $request['last_error'], $label);
            }
        }
    }

    public function testGatewayTimeoutKeepsDispatchOwnershipAndStopsAutomaticRedispatch(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $refundNo = 'RFTIMEOUTLOCK' . bin2hex(random_bytes(3));
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'next_retry_at' => date('Y-m-d H:i:s', time() - 10),
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);

        $result = $this->fakeExecutionService('timeout_failure')->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $requestId,
            $voucher,
            $refundNo,
            39.00,
            [
                'voucher_id' => $voucherId,
                'voucher_status' => 'pending',
                'retry_count' => 0,
                'max_retries' => 5,
            ]
        ));

        self::assertFalse($result->success());
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertSame(1, self::$executionGatewayCalls);
        $request = $this->db->getRow(
            'SELECT status, refund_no, retry_count, dispatch_token, dispatch_started_at, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        self::assertSame('approved', $request['status']);
        self::assertSame($refundNo, $request['refund_no']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertNotEmpty($request['dispatch_started_at']);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $request['last_error']);
        self::assertNull($request['next_retry_at']);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(1);
        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['blocked']);
        self::assertSame(1, self::$executionGatewayCalls, '未知渠道结果不得自动二次退款');
    }

    public function testExternalSuccessEvidenceWriteFailureKeepsClaimAndBlocksRedispatch(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $refundNo = 'RFEVIDENCELOCK' . bin2hex(random_bytes(3));
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'next_retry_at' => null,
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $config = EnvConfig::all();
        $locker = new mysqli(
            (string) ($config['DB_HOST'] ?? 'localhost'),
            (string) ($config['DB_USERNAME'] ?? ($config['DB_USER'] ?? 'root')),
            (string) ($config['DB_PASSWORD'] ?? ($config['DB_PASS'] ?? '')),
            (string) ($config['DB_NAME'] ?? ''),
            (int) ($config['DB_PORT'] ?? 3306)
        );
        $locker->set_charset((string) ($config['DB_CHARSET'] ?? 'utf8mb4'));
        $locker->begin_transaction();
        $gateway = new class($locker) implements RefundGateway {
            private mysqli $locker;

            public function __construct(mysqli $locker)
            {
                $this->locker = $locker;
            }

            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorTest::$executionGatewayCalls++;
                $statement = $this->locker->prepare('SELECT id FROM wx_refund_requests WHERE id = ? FOR UPDATE');
                $requestId = $intent->requestId();
                $statement->bind_param('i', $requestId);
                $statement->execute();
                $statement->store_result();
                $statement->close();

                return ['success' => true, 'completion' => 'completed'];
            }
        };
        $service = new RefundExecutionService($this->db, [
            'alipay' => $gateway,
            'wechat' => $gateway,
        ]);
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $result = $service->execute(new RefundIntent(
                RefundIntent::REVIEW_APPROVE,
                $requestId,
                $voucher,
                $refundNo,
                39.00,
                ['voucher_id' => $voucherId, 'voucher_status' => 'pending']
            ));
        } finally {
            $locker->rollback();
            $locker->close();
            $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        }

        self::assertFalse($result->success());
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertSame(1, self::$executionGatewayCalls);
        $request = $this->db->getRow(
            'SELECT status, dispatch_token, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        self::assertSame('approved', $request['status']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $request['last_error']);
        self::assertNull($request['next_retry_at']);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(1);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['blocked']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        self::assertSame(1, self::$executionGatewayCalls, '外部成功证据写入失败后不得再次调用渠道');
    }

    public function testCallbackCompletionAfterDispatchClaimCannotBeOverwrittenByStaleExecution(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'pending',
        ]);
        $refundNo = 'RFCALLBACKRACE' . bin2hex(random_bytes(3));
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'next_retry_at' => null,
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);

        $gateway = new class($this->db) implements RefundGateway {
            private Database $db;

            public function __construct(Database $db)
            {
                $this->db = $db;
            }

            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorTest::$executionGatewayCalls++;
                $callback = new RefundExecutionService($this->db);
                $callback->completeFromNotify(new RefundIntent(
                    RefundIntent::NOTIFY_COMPLETE,
                    $intent->requestId(),
                    $intent->voucher(),
                    $intent->refundNo(),
                    $intent->refundAmount()
                ), true, '');

                return [
                    'success' => true,
                    'completion' => 'submitted',
                ];
            }
        };
        $service = new RefundExecutionService($this->db, [
            'alipay' => $gateway,
            'wechat' => $gateway,
        ]);

        $result = $service->execute(new RefundIntent(
            RefundIntent::REVIEW_APPROVE,
            $requestId,
            $voucher,
            $refundNo,
            39.00,
            ['voucher_id' => $voucherId, 'voucher_status' => 'pending']
        ));

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertTrue($result->terminal());
        self::assertSame(1, self::$executionGatewayCalls);
        $request = $this->db->getRow(
            'SELECT status, dispatch_token, dispatch_started_at, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucherAfter = $this->db->getRow(
            'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
            [$voucherId]
        );
        self::assertSame('completed', $request['status']);
        self::assertNull($request['dispatch_token']);
        self::assertNull($request['dispatch_started_at']);
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertNull($request['next_retry_at']);
        self::assertSame('refunded', $voucherAfter['status']);
        self::assertSame($refundNo, $voucherAfter['wx_refund_id']);
        self::assertNotEmpty($voucherAfter['refund_time']);
    }

    public function testPendingDispatchOwnershipSurvivesLaterCronAmountDriftWithoutRedispatch(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $refundNo = 'RFOWNERSHIPDRIFT' . bin2hex(random_bytes(3));
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'next_retry_at' => date('Y-m-d H:i:s', time() - 10),
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);

        $first = $this->fakeExecutionService('timeout_failure')->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $requestId,
            $voucher,
            $refundNo,
            39.00,
            ['voucher_id' => $voucherId, 'voucher_status' => 'pending', 'retry_count' => 0, 'max_retries' => 5]
        ));

        self::assertSame('dispatch_outcome_unknown', $first->outcome());
        self::assertSame(1, self::$executionGatewayCalls);
        $this->db->update('wx_voucher', ['price' => 1.00], 'id = ?', [$voucherId]);
        $driftedVoucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);

        $second = $this->fakeExecutionService('success')->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $requestId,
            $driftedVoucher,
            $refundNo,
            39.00,
            ['voucher_id' => $voucherId, 'voucher_status' => 'pending', 'retry_count' => 0, 'max_retries' => 5]
        ));

        self::assertFalse($second->success());
        self::assertSame('dispatch_outcome_unknown', $second->outcome());
        self::assertSame(1, self::$executionGatewayCalls, '已有派发所有权时，金额漂移不得触达渠道');
        $request = $this->db->getRow(
            'SELECT status, refund_no, dispatch_token, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucherAfter = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame('approved', $request['status']);
        self::assertSame($refundNo, $request['refund_no']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $request['last_error']);
        self::assertNull($request['next_retry_at']);
        self::assertSame('pending', $voucherAfter['status']);
        self::assertNull($voucherAfter['wx_refund_id']);
    }

    public function testPreflightRejectionReleasesDispatchOwnershipAndSchedulesRetry(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'pending',
        ]);
        $refundNo = 'RFPREFLIGHT' . bin2hex(random_bytes(3));
        $requestId = $this->insertRefundRequest($voucherId, ['refund_no' => $refundNo]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $gateway = new class implements RefundGateway {
            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorTest::$executionGatewayCalls++;
                return [
                    'success' => false,
                    'message' => 'local certificate missing',
                    'failure_type' => 'preflight_rejected',
                ];
            }
        };
        $service = new RefundExecutionService($this->db, ['alipay' => $gateway, 'wechat' => $gateway]);

        $result = $service->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $requestId,
            $voucher,
            $refundNo,
            39.00,
            ['voucher_id' => $voucherId, 'voucher_status' => 'pending', 'retry_count' => 0, 'max_retries' => 5]
        ));

        self::assertFalse($result->success());
        self::assertSame('cron_retry_scheduled', $result->outcome());
        self::assertSame(1, self::$executionGatewayCalls);
        $request = $this->db->getRow(
            'SELECT status, refund_no, retry_count, dispatch_token, dispatch_started_at, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        self::assertSame('approved', $request['status']);
        self::assertSame($refundNo, $request['refund_no']);
        self::assertSame(1, (int) $request['retry_count']);
        self::assertTrue($request['dispatch_token'] === null || $request['dispatch_token'] === '');
        self::assertNull($request['dispatch_started_at']);
        self::assertNotNull($request['next_retry_at']);
        self::assertSame('local certificate missing', $request['last_error']);
    }

    public function testTerminalFailureRollsBackVoucherRestoreWhenRequestUpdateFails(): void
    {
        $vid = $this->insertVoucher(['payment_channel' => 'alipay', 'status' => 'refunding']);
        $rid = $this->insertRefundRequest($vid, ['refund_no' => 'RFROLLBACK' . bin2hex(random_bytes(3))]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
        $config = EnvConfig::all();
        $locker = new mysqli(
            (string) ($config['DB_HOST'] ?? 'localhost'),
            (string) ($config['DB_USERNAME'] ?? ($config['DB_USER'] ?? 'root')),
            (string) ($config['DB_PASSWORD'] ?? ($config['DB_PASS'] ?? '')),
            (string) ($config['DB_NAME'] ?? ''),
            (int) ($config['DB_PORT'] ?? 3306)
        );
        $locker->set_charset((string) ($config['DB_CHARSET'] ?? 'utf8mb4'));
        $locker->begin_transaction();
        $statement = $locker->prepare('SELECT id FROM wx_refund_requests WHERE id = ? FOR UPDATE');
        $statement->bind_param('i', $rid);
        $statement->execute();
        $statement->store_result();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $result = $this->fakeExecutionService('hard_failure')->execute(new RefundIntent(
                RefundIntent::REVIEW_APPROVE,
                $rid,
                $voucher,
                (string) $this->db->getRow('SELECT refund_no FROM wx_refund_requests WHERE id = ?', [$rid])['refund_no'],
                39.00,
                [
                    'voucher_id' => $vid,
                    'admin_note' => 'rollback-test',
                ]
            ));
        } finally {
            $locker->rollback();
            $statement->close();
            $locker->close();
            $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        }

        self::assertSame('invariant_precondition_unavailable', $result->outcome());
        $request = $this->db->getRow('SELECT status, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
        $voucherAfter = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('approved', $request['status'], '请求更新失败时不得提交 failed');
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertSame('refunding', $voucherAfter['status'], '同一事务中的卡券恢复必须回滚');
    }

    public function testGatewaySuccessDefersLocalSyncAndCronConvergesWithoutSecondGatewayCall(): void
    {
        $vid = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $refundNo = 'RFEXTSYNC' . bin2hex(random_bytes(3));
        $rid = $this->insertRefundRequest($vid, [
            'refund_no' => $refundNo,
            'next_retry_at' => date('Y-m-d H:i:s', time() - 10),
        ]);
        $gateway = new class implements RefundGateway {
            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorTest::$executionGatewayCalls++;

                return [
                    'success' => true,
                    'message' => 'ok',
                    'completion' => 'completed',
                ];
            }
        };
        $service = new class($this->db, ['alipay' => $gateway, 'wechat' => $gateway]) extends RefundExecutionService {
            protected function syncVoucherAfterGatewaySuccess(
                RefundIntent $intent,
                array $gatewayResult,
                bool $completed,
                string $now
            ): void {
                throw new RuntimeException('local voucher sync unavailable');
            }
        };
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);

        $first = $service->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $rid,
            $voucher,
            $refundNo,
            39.00,
            [
                'voucher_id' => $vid,
                'voucher_status' => 'pending',
                'retry_count' => 0,
                'max_retries' => 5,
            ]
        ));

        self::assertFalse($first->success());
        self::assertSame('cron_terminal_sync_deferred', $first->outcome());
        self::assertSame(1, self::$executionGatewayCalls, '首次外部成功只调用一次渠道');
        $requestAfterFailure = $this->db->getRow(
            'SELECT status, retry_count, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$rid]
        );
        self::assertSame('refunding', $requestAfterFailure['status']);
        self::assertSame(0, (int) $requestAfterFailure['retry_count']);
        self::assertStringContainsString(RefundExecutionService::EXTERNAL_SUCCESS_MARKER, (string) $requestAfterFailure['last_error']);
        self::assertNotNull($requestAfterFailure['next_retry_at']);
        $voucherAfterFailure = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('pending', $voucherAfterFailure['status']);

        $this->db->update('wx_refund_requests', [
            'next_retry_at' => date('Y-m-d H:i:s', time() - 1),
        ], 'id = ?', [$rid]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$rid];
        $stats = RefundsRetryProcessorFakeGateway::run(1);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['reconciled']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls, '外部成功证据只能本地收尾，禁止第二次渠道调用');
        self::assertSame(1, self::$executionGatewayCalls, '初次渠道成功后 cron 不得重发退款');
        $requestAfterSuccess = $this->db->getRow(
            'SELECT status, retry_count, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$rid]
        );
        self::assertSame('completed', $requestAfterSuccess['status']);
        self::assertSame(0, (int) $requestAfterSuccess['retry_count']);
        self::assertTrue($requestAfterSuccess['last_error'] === null || $requestAfterSuccess['last_error'] === '');
        self::assertNull($requestAfterSuccess['next_retry_at']);
        $voucherAfterSuccess = $this->db->getRow('SELECT status FROM wx_voucher WHERE id = ?', [$vid]);
        self::assertSame('refunded', $voucherAfterSuccess['status']);
    }

    public function testExternalSuccessLocalReconciliationBypassesGatewayRetryLimit(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $refundNo = 'RFMAXLOCAL' . bin2hex(random_bytes(3));
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=' . $refundNo
            . ' channel=alipay completion=completed';
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'status' => 'refunding',
            'retry_count' => 5,
            'last_error' => $marker,
            'next_retry_at' => date('Y-m-d H:i:s', time() - 10),
        ]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(1);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['reconciled']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls, '外部成功证据只允许本地收尾');
        $request = $this->db->getRow(
            'SELECT status, retry_count, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame('completed', $request['status']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertNull($request['next_retry_at']);
        self::assertSame('refunded', $voucher['status']);
        self::assertSame($refundNo, $voucher['wx_refund_id']);
    }

    public function testCronRetrySkipsWhenWechatManualReviewValveIsOn(): void
    {
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', true);

        $vid = $this->insertVoucher([
            'status' => 'pending',
        ]);
        $rid = $this->insertRefundRequest($vid, [
            'refund_no' => 'RFMANUALWX' . bin2hex(random_bytes(4)),
            'next_retry_at' => date('Y-m-d H:i:s', time() + 60),
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
        $service = $this->fakeExecutionService('success');

        $result = $service->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $rid,
            $voucher,
            (string) $this->db->getRow('SELECT refund_no FROM wx_refund_requests WHERE id = ?', [$rid])['refund_no'],
            39.00,
            [
                'voucher_id' => $vid,
                'retry_count' => 0,
                'max_retries' => 5,
            ]
        ));

        self::assertFalse($result->success());
        self::assertSame('manual_review_required', $result->outcome());
        self::assertStringContainsString('微信退款人工审核阀门', $result->message());

        $request = $this->db->getRow('SELECT status, retry_count, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?', [$rid]);
        self::assertSame('approved', $request['status']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertStringContainsString('微信退款人工审核阀门', (string) $request['last_error']);
        self::assertNull($request['next_retry_at']);
    }

    public function testCronRetrySkipsWhenAlipayManualReviewValveIsOn(): void
    {
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', true);

        $vid = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'expired',
        ]);
        $rid = $this->insertRefundRequest($vid, [
            'refund_no' => 'RFMANUALALI' . bin2hex(random_bytes(4)),
            'next_retry_at' => date('Y-m-d H:i:s', time() + 60),
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
        $service = $this->fakeExecutionService('success');

        $result = $service->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            $rid,
            $voucher,
            (string) $this->db->getRow('SELECT refund_no FROM wx_refund_requests WHERE id = ?', [$rid])['refund_no'],
            39.00,
            [
                'voucher_id' => $vid,
                'retry_count' => 0,
                'max_retries' => 5,
            ]
        ));

        self::assertFalse($result->success());
        self::assertSame('manual_review_required', $result->outcome());
        self::assertStringContainsString('支付宝退款人工审核阀门', $result->message());

        $request = $this->db->getRow('SELECT status, retry_count, last_error FROM wx_refund_requests WHERE id = ?', [$rid]);
        self::assertSame('approved', $request['status']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertStringContainsString('支付宝退款人工审核阀门', (string) $request['last_error']);
    }

    public function testRunFiltersWechatQueueWhenWechatManualReviewValveIsOn(): void
    {
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', true);

        $wechatVoucherId = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'pending',
        ]);
        $wechatRequestId = $this->insertRefundRequest($wechatVoucherId, [
            'refund_no' => 'RFWXVALVE' . bin2hex(random_bytes(3)),
            'next_retry_at' => null,
        ]);

        $alipayVoucherId = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'pending',
        ]);
        $alipayRequestId = $this->insertRefundRequest($alipayVoucherId, [
            'refund_no' => 'RFALIOK' . bin2hex(random_bytes(3)),
            'next_retry_at' => null,
        ]);

        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertGreaterThanOrEqual(1, $stats['processed']);
        self::assertGreaterThanOrEqual(1, $stats['initiated']);
        self::assertContains('alipay', array_column(RefundsRetryProcessorFakeGateway::$calls, 'channel'));
        self::assertNotContains('wechat', array_column(RefundsRetryProcessorFakeGateway::$calls, 'channel'));

        $wechat = $this->db->getRow('SELECT status, retry_count FROM wx_refund_requests WHERE id = ?', [$wechatRequestId]);
        $alipay = $this->db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [$alipayRequestId]);
        self::assertSame('approved', $wechat['status']);
        self::assertSame(0, (int) $wechat['retry_count']);
        self::assertSame('completed', $alipay['status']);
    }

    public function testExternalSuccessMarkerChannelDriftRequiresManualReconciliationWithoutGatewayCall(): void
    {
        $refundNo = 'RFDRIFT' . bin2hex(random_bytes(3));
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'refunding',
            'wx_refund_id' => $refundNo,
        ]);
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=' . $refundNo
            . ' channel=wechat completion=submitted refund_id=REMOTE_DRIFT';
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'status' => 'refunding',
            'last_error' => $marker,
            'next_retry_at' => null,
        ]);
        $this->db->update('wx_voucher', ['payment_channel' => 'alipay'], 'id = ?', [$voucherId]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $request = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow(
            'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
            [$voucherId]
        );
        self::assertSame('refunding', $request['status']);
        self::assertSame(5, (int) $request['retry_count']);
        self::assertNull($request['next_retry_at']);
        self::assertSame($marker, $request['last_error']);
        self::assertSame('refunding', $voucher['status']);
        self::assertSame($refundNo, $voucher['wx_refund_id']);
        self::assertNull($voucher['refund_time']);
    }

    public function testMismatchedExternalSuccessMarkerRefundNumberRequiresManualReconciliation(): void
    {
        $refundNo = 'RFREQUEST' . bin2hex(random_bytes(3));
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'alipay',
            'status' => 'refunding',
            'wx_refund_id' => $refundNo,
        ]);
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=RFMARKER' . bin2hex(random_bytes(3))
            . ' channel=alipay completion=completed refund_id=REMOTE_MISMATCH';
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'status' => 'refunding',
            'last_error' => $marker,
            'next_retry_at' => null,
        ]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $request = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame('refunding', $request['status']);
        self::assertSame(5, (int) $request['retry_count']);
        self::assertNull($request['next_retry_at']);
        self::assertSame($marker, $request['last_error']);
        self::assertSame('refunding', $voucher['status']);
        self::assertSame($refundNo, $voucher['wx_refund_id']);
        self::assertNull($voucher['refund_time']);
    }

    public function testUnsupportedExternalSuccessMarkerRequiresManualReconciliationWithoutGatewayCall(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'WeChat',
            'status' => 'refunding',
            'wx_refund_id' => 'RFMARKER' . bin2hex(random_bytes(3)),
        ]);
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            . ' refund_no=RFMARKER channel=WeChat refund_id=REMOTE_MARKER';
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => 'RFMARKER' . bin2hex(random_bytes(3)),
            'status' => 'refunding',
            'last_error' => $marker,
            'next_retry_at' => null,
        ]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $request = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow(
            'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
            [$voucherId]
        );
        self::assertSame('refunding', $request['status']);
        self::assertSame(5, (int) $request['retry_count']);
        self::assertNull($request['next_retry_at']);
        self::assertSame($marker, $request['last_error']);
        self::assertSame('refunding', $voucher['status']);
        self::assertNotEmpty($voucher['wx_refund_id']);
        self::assertNull($voucher['refund_time']);
    }

    public function testRunClassifiesAlreadyOpenCircuitBreakerAsBlockedWithoutRecordingNewTrip(): void
    {
        $refundNo = 'RFCIRCUIT' . bin2hex(random_bytes(3));
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'refunding',
            'wx_refund_id' => $refundNo,
        ]);
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'next_retry_at' => null,
        ]);
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure('wechat_refund');
        }

        $metricDir = APP_ROOT . '/tmp/metrics/refund_retry_processor';
        foreach (glob($metricDir . '/*.json') ?: [] as $metricFile) {
            unlink($metricFile);
        }

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(1);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['blocked']);
        self::assertSame(0, $stats['initiated']);
        self::assertSame(0, $stats['retried']);
        self::assertSame(0, $stats['exhausted']);
        self::assertSame(0, $stats['quarantined']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $request = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        self::assertSame('approved', $request['status']);
        self::assertSame(0, (int) $request['retry_count']);
        self::assertNotNull($request['next_retry_at']);
        self::assertGreaterThan(time(), strtotime((string) $request['next_retry_at']));

        $metrics = MetricsCollector::aggregate('refund_retry_processor');
        self::assertSame(0.0, $metrics['success_rate']);
        self::assertSame(0, $metrics['circuit_breaker_trips']);
    }

    public function testCircuitBreakerTripMetricRecordsEveryRealTransition(): void
    {
        $svc = 'refund_retry_processor_multi_trip_' . bin2hex(random_bytes(4));

        MetricsCollector::recordCircuitBreakerTrip($svc, 2);

        $metrics = MetricsCollector::aggregate($svc);
        self::assertSame(2, $metrics['circuit_breaker_trips']);

        $metricDir = APP_ROOT . '/tmp/metrics/' . $svc;
        foreach (glob($metricDir . '/*.json') ?: [] as $metricFile) {
            @unlink($metricFile);
        }
        @rmdir($metricDir);
    }

    public function testRunRecordsTripWhenGatewayFailureOpensCircuitBreaker(): void
    {
        $refundNo = 'RFTRIP' . bin2hex(random_bytes(3));
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'wechat',
            'status' => 'refunding',
            'wx_refund_id' => $refundNo,
        ]);
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => $refundNo,
            'next_retry_at' => null,
        ]);
        for ($i = 0; $i < 4; $i++) {
            CircuitBreaker::recordFailure('wechat_refund');
        }

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        RefundsRetryProcessorFakeGateway::$wechatGatewayResult = [
            'success' => false,
            'message' => 'gateway unavailable',
            'failure_type' => 'business_rejected',
        ];
        $stats = RefundsRetryProcessorFakeGateway::run(1);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['retried']);
        self::assertSame(0, $stats['blocked']);
        self::assertSame(1, $stats['circuit_breaker_trips']);
        $metrics = MetricsCollector::aggregate('refund_retry_processor');
        self::assertSame(1, $metrics['circuit_breaker_trips']);
    }

    public function testOpenCircuitBlocksRetryWithoutRecordingANewTrip(): void
    {
        $requestIds = [];
        for ($i = 0; $i < 2; $i++) {
            $refundNo = 'RFCIRCUITBATCH' . $i . bin2hex(random_bytes(3));
            $voucherId = $this->insertVoucher([
                'payment_channel' => 'wechat',
                'status' => 'refunding',
                'wx_refund_id' => $refundNo,
            ]);
            $requestId = $this->insertRefundRequest($voucherId, [
                'refund_no' => $refundNo,
                'next_retry_at' => null,
            ]);
            $requestIds[] = $requestId;
            $this->db->update(
                'wx_refund_requests',
                ['created_at' => '1000-01-01 00:00:0' . $i],
                'id = ?',
                [$requestId]
            );
        }
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure('wechat_refund');
        }

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = $requestIds;
        $stats = RefundsRetryProcessorFakeGateway::run(2);

        self::assertSame(2, $stats['processed']);
        self::assertSame(2, $stats['blocked']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $metrics = MetricsCollector::aggregate('refund_retry_processor');
        self::assertSame(0, $metrics['circuit_breaker_trips'], '已打开熔断器的逐行 fast-fail 不是新的 trip');
    }

    public function testRunClassifiesUnsupportedChannelQuarantineSeparately(): void
    {
        $voucherId = $this->insertVoucher([
            'payment_channel' => 'unionpay',
            'status' => 'pending',
        ]);
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => 'RFQUARANTINE' . bin2hex(random_bytes(3)),
            'next_retry_at' => null,
        ]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(0, $stats['retried']);
        self::assertSame(0, $stats['exhausted']);
        self::assertSame(1, $stats['quarantined']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $request = $this->db->getRow('SELECT retry_count, next_retry_at FROM wx_refund_requests WHERE id = ?', [$requestId]);
        self::assertSame(5, (int) $request['retry_count']);
        self::assertNull($request['next_retry_at']);

        $metrics = MetricsCollector::aggregate('refund_retry_processor');
        self::assertSame(0, $metrics['retry']['max'], '未知渠道隔离不是退款重试或重试耗尽');
    }

    public function testRunQuarantinesUnsupportedChannelEvenWhenBothManualReviewValvesAreOn(): void
    {
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', true);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', true);

        $voucherId = $this->insertVoucher([
            'payment_channel' => 'unionpay',
            'status' => 'pending',
        ]);
        $requestId = $this->insertRefundRequest($voucherId, [
            'refund_no' => 'RFUNKNOWN' . bin2hex(random_bytes(3)),
            'next_retry_at' => null,
        ]);

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = [$requestId];
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['quarantined']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        $request = $this->db->getRow(
            'SELECT status, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
            [$requestId]
        );
        $voucher = $this->db->getRow(
            'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
            [$voucherId]
        );
        self::assertSame('approved', $request['status']);
        self::assertSame(5, (int) $request['retry_count']);
        self::assertNull($request['next_retry_at']);
        self::assertStringContainsString('不支持的退款支付渠道', (string) $request['last_error']);
        self::assertSame('pending', $voucher['status']);
        self::assertNull($voucher['wx_refund_id']);
        self::assertNull($voucher['refund_time']);
    }

    public function testRunQuarantinesChannelVariantsWhenBothManualReviewValvesAreOn(): void
    {
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', true);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', true);

        $requestIds = [];
        foreach (['WeChat', 'wechat ', 'ALIPAY'] as $index => $channel) {
            $voucherId = $this->insertVoucher([
                'payment_channel' => $channel,
                'status' => 'pending',
            ]);
            $requestIds[] = $this->insertRefundRequest($voucherId, [
                'refund_no' => 'RFVARIANT' . $index . bin2hex(random_bytes(3)),
                'next_retry_at' => null,
            ]);
        }

        RefundsRetryProcessorFakeGateway::$eligibleRequestIds = $requestIds;
        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(3, $stats['processed']);
        self::assertSame(3, $stats['quarantined']);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);
        foreach ($requestIds as $requestId) {
            $request = $this->db->getRow(
                'SELECT status, retry_count, next_retry_at, last_error FROM wx_refund_requests WHERE id = ?',
                [$requestId]
            );
            self::assertSame('approved', $request['status']);
            self::assertSame(5, (int) $request['retry_count']);
            self::assertNull($request['next_retry_at']);
            self::assertStringContainsString('不支持的退款支付渠道', (string) $request['last_error']);
        }
    }

    public function testRunPausesWhenBothManualReviewValvesAreOn(): void
    {
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', true);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', true);

        $wechatVoucherId = $this->insertVoucher(['payment_channel' => 'wechat']);
        $alipayVoucherId = $this->insertVoucher(['payment_channel' => 'alipay']);
        $wechatRequestId = $this->insertRefundRequest($wechatVoucherId, [
            'refund_no' => 'RFBOTHWX' . bin2hex(random_bytes(3)),
            'next_retry_at' => null,
        ]);
        $alipayRequestId = $this->insertRefundRequest($alipayVoucherId, [
            'refund_no' => 'RFBOTHALI' . bin2hex(random_bytes(3)),
            'next_retry_at' => null,
        ]);

        $stats = RefundsRetryProcessorFakeGateway::run(10);

        self::assertSame(0, $stats['processed']);
        self::assertSame('manual review valves enabled', $stats['skipped'] ?? null);
        self::assertSame([], RefundsRetryProcessorFakeGateway::$calls);

        $wechat = $this->db->getRow('SELECT status, retry_count FROM wx_refund_requests WHERE id = ?', [$wechatRequestId]);
        $alipay = $this->db->getRow('SELECT status, retry_count FROM wx_refund_requests WHERE id = ?', [$alipayRequestId]);
        self::assertSame('approved', $wechat['status']);
        self::assertSame(0, (int) $wechat['retry_count']);
        self::assertSame('approved', $alipay['status']);
        self::assertSame(0, (int) $alipay['retry_count']);
    }

    public function testConcurrentInstanceReturnsSkipped(): void
    {
        // 模拟另一个实例已持有锁：手动持锁后再调 run()
        $lockDir = APP_ROOT . '/tmp';
        if (!is_dir($lockDir)) { @mkdir($lockDir, 0755, true); }
        $lockFile = $lockDir . '/refunds_retry_processor.lock';
        $heldFp = fopen($lockFile, 'c');
        self::assertNotFalse($heldFp);
        self::assertTrue(flock($heldFp, LOCK_EX | LOCK_NB));

        try {
            $stats = RefundsRetryProcessor::run(10);
            self::assertArrayHasKey('skipped', $stats);
            self::assertSame('another instance running', $stats['skipped']);
        } finally {
            flock($heldFp, LOCK_UN);
            fclose($heldFp);
        }
    }

    private function fakeExecutionService(string $mode): RefundExecutionService
    {
        $gateway = new class($mode) implements RefundGateway {
            private string $mode;

            public function __construct(string $mode)
            {
                $this->mode = $mode;
            }

            public function refund(RefundIntent $intent): array
            {
                RefundsRetryProcessorTest::$executionGatewayCalls++;
                if ($this->mode === 'exception') {
                    throw new RuntimeException('gateway timeout');
                }
                if ($this->mode === 'slow_timeout') {
                    throw new RuntimeException('gateway timeout: configured=15000ms elapsed=15001ms');
                }
                if ($this->mode === 'timeout_failure') {
                    return [
                        'success' => false,
                        'message' => 'provider response timed out',
                        'failure_type' => 'timeout',
                        'completion' => 'none',
                    ];
                }
                if ($this->mode === 'hard_failure') {
                    return [
                        'success' => false,
                        'message' => 'gateway rejected',
                        'failure_type' => 'business_rejected',
                        'completion' => 'none',
                    ];
                }
                if ($this->mode === 'business_rejected') {
                    return [
                        'success' => false,
                        'message' => 'gateway rejected',
                        'failure_type' => 'business_rejected',
                        'completion' => 'none',
                    ];
                }
                if ($this->mode === 'blocked') {
                    throw new RuntimeException('gateway should not be called when manual review valve is on');
                }

                return [
                    'success' => true,
                    'message' => 'ok',
                    'completion' => (string) ($intent->voucher()['payment_channel'] ?? '') === 'alipay'
                        ? 'completed'
                        : 'submitted',
                ];
            }
        };

        return new class($this->db, ['alipay' => $gateway, 'wechat' => $gateway], $mode) extends RefundExecutionService {
            private string $mode;

            public function __construct(Database $db, array $gateways, string $mode)
            {
                parent::__construct($db, $gateways);
                $this->mode = $mode;
            }

            protected function syncVoucherAfterGatewaySuccess(
                RefundIntent $intent,
                array $gatewayResult,
                bool $completed,
                string $now
            ): void {
                if ($this->mode === 'terminal_failure') {
                    throw new RuntimeException('local voucher sync unavailable');
                }

                parent::syncVoucherAfterGatewaySuccess($intent, $gatewayResult, $completed, $now);
            }
        };
    }
}

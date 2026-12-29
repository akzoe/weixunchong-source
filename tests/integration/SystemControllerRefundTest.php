<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';
require_once APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php';

final class TestableSystemRefundHarness
{
    /** @var array<int,array<string,mixed>> */
    public array $gatewayRows = [];
    /** @var array<string,mixed> */
    public array $gatewayResult = ['success' => true, 'message' => 'ok'];
    /** @var array<int,array<string,mixed>> */
    public array $gatewayResults = [];
    public ?RefundExecutionResult $executionResult = null;
    public bool $throwExecution = false;
    private Database $db;
    private AdminCompensationRefunds $refunds;

    public function __construct(Database $db)
    {
        $this->db = $db;
        $owner = $this;
        $gateway = new class($owner) implements RefundGateway {
            private object $owner;

            public function __construct(object $owner) { $this->owner = $owner; }

            public function refund(RefundIntent $intent): array
            {
                $voucher = $intent->voucher();
                $this->owner->gatewayRows[] = [
                    'refund_no' => $intent->refundNo(),
                    'row' => $this->owner->readVoucherFromNewConnection((int) $voucher['id']),
                ];
                $result = $this->owner->gatewayResults !== []
                    ? array_shift($this->owner->gatewayResults)
                    : $this->owner->gatewayResult;

                return $result + [
                    'completion' => (string) ($voucher['payment_channel'] ?? '') === 'alipay'
                        ? 'completed'
                        : 'submitted',
                ];
            }
        };
        $execution = new class($db, ['alipay' => $gateway, 'wechat' => $gateway], $owner) extends RefundExecutionService {
            private object $owner;

            public function __construct(Database $db, array $gateways, object $owner)
            {
                parent::__construct($db, $gateways);
                $this->owner = $owner;
            }

            public function execute(RefundIntent $intent): RefundExecutionResult
            {
                if ($this->owner->throwExecution) {
                    throw new RuntimeException('execution service unavailable');
                }
                if ($this->owner->executionResult !== null) {
                    return $this->owner->executionResult;
                }
                return parent::execute($intent);
            }
        };
        $this->refunds = new AdminCompensationRefunds($db, $execution);
    }

    /** @return array<int,array<string,mixed>> */
    public function plan(): array
    {
        return $this->refunds->plan([])['candidates'];
    }

    public function execute(array $vouchers): array
    {
        $method = wxc_test_accessible(new ReflectionMethod(AdminCompensationRefunds::class, 'execute'));
        return $method->invoke($this->refunds, $vouchers, 'test_admin_system_refund');
    }

    public function readVoucherFromNewConnection(int $voucherId): array
    {
        $host = EnvConfig::get('DB_HOST', 'localhost');
        $user = EnvConfig::get('DB_USERNAME') ?: EnvConfig::get('DB_USER', 'root');
        $pass = EnvConfig::get('DB_PASSWORD') ?: EnvConfig::get('DB_PASS', '');
        $name = EnvConfig::get('DB_NAME', '');
        $port = (int)(EnvConfig::get('DB_PORT') ?: ini_get('mysqli.default_port') ?: 3306);
        $charset = EnvConfig::get('DB_CHARSET', 'utf8mb4');

        $conn = new mysqli($host, $user, $pass, $name, $port);
        if ($conn->connect_error) {
            throw new RuntimeException($conn->connect_error);
        }
        $conn->set_charset($charset);
        $stmt = $conn->prepare('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?');
        if ($stmt === false) {
            throw new RuntimeException($conn->error);
        }
        $stmt->bind_param('i', $voucherId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        $conn->close();

        return $row;
    }
}
final class SystemControllerRefundTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->db !== null) {
            $this->db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code LIKE 'SYS_RF_%'");
            $this->db->executeTestSql(
                "DELETE quarantine FROM wx_refund_channel_quarantines quarantine "
                . "INNER JOIN wx_voucher voucher ON voucher.id = quarantine.voucher_id "
                . "WHERE voucher.voucher_code LIKE 'SYS_RF_%'"
            );
            $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code LIKE 'SYS_RF_%'");
            $this->seedAdminSession('test_admin_system_refund');
        }
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code LIKE 'SYS_RF_%'");
            $this->db->executeTestSql(
                "DELETE quarantine FROM wx_refund_channel_quarantines quarantine "
                . "INNER JOIN wx_voucher voucher ON voucher.id = quarantine.voucher_id "
                . "WHERE voucher.voucher_code LIKE 'SYS_RF_%'"
            );
            $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code LIKE 'SYS_RF_%'");
            $this->db->executeTestSql("DELETE FROM wx_users WHERE openid = 'test_admin_system_refund'");
        }
        parent::tearDown();
    }

    public function testRefundRowIsCommittedBeforeGatewayCall(): void
    {
        $voucherId = $this->seedVoucher('COMMIT', 'pending');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['success']);
        self::assertCount(1, $controller->gatewayRows);
        self::assertSame('expired', $controller->gatewayRows[0]['row']['status']);
        self::assertSame($controller->gatewayRows[0]['refund_no'], $controller->gatewayRows[0]['row']['wx_refund_id']);
        self::assertNotSame('', $controller->gatewayRows[0]['refund_no']);

        $voucherRow = $this->db->getRow('SELECT status, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        $requestRow = $this->db->getRow('SELECT status, refund_time FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        self::assertSame(VoucherStatus::REFUNDING, $voucherRow['status']);
        self::assertNull($voucherRow['refund_time']);
        self::assertSame(VoucherStatus::REFUNDING, $requestRow['status']);
        self::assertNull($requestRow['refund_time']);
    }

    public function testAlipaySystemRefundCompletesSynchronously(): void
    {
        $voucherId = $this->seedVoucher('ALIPAY', 'pending', null, 'alipay');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);

        $voucherRow = $this->db->getRow('SELECT status, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        $requestRow = $this->db->getRow('SELECT status, refund_time FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);

        self::assertSame(1, $result['success']);
        self::assertSame(VoucherStatus::REFUNDED, $voucherRow['status']);
        self::assertNotEmpty($voucherRow['refund_time']);
        self::assertSame('completed', $requestRow['status']);
        self::assertNotEmpty($requestRow['refund_time']);
    }

    public function testWechatGatewayAcceptanceReturnsProcessingReceipt(): void
    {
        $voucherId = $this->seedVoucher('PROCESSING_RECEIPT', 'pending');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['success']);
        self::assertSame('processing', $result['details'][0]['status']);
        self::assertNotEmpty($result['details'][0]['refund_no']);
        self::assertStringContainsString('后台继续处理', $result['details'][0]['next_step']);
    }

    public function testRefundCandidateQuerySurfacesUnknownChannelsForVisibleQuarantine(): void
    {
        $wechatVoucherId = $this->seedVoucher('CAND_WX', 'expired', null, 'wechat');
        $alipayVoucherId = $this->seedVoucher('CAND_ALI', 'expired', null, 'alipay');
        $unionpayVoucherId = $this->seedVoucher('CAND_UNION', 'expired', null, 'unionpay');
        $variantVoucherId = $this->seedVoucher('CAND_VARIANT', 'expired', null, 'WeChat');
        $nullVoucherId = $this->seedVoucher('CAND_NULL', 'expired', null, 'wechat');
        $this->db->update('wx_voucher', ['payment_channel' => null], 'id = ?', [$nullVoucherId]);

        $candidates = (new TestableSystemRefundHarness($this->db))->plan();
        $candidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $candidates);

        self::assertContains($wechatVoucherId, $candidateIds);
        self::assertContains($alipayVoucherId, $candidateIds);
        self::assertCount(
            1,
            array_intersect([$unionpayVoucherId, $variantVoucherId, $nullVoucherId], $candidateIds),
            '未知渠道每轮仅保留一个人工可见槽位'
        );
    }

    public function testUnknownCandidatesRemainVisibleWhenCanonicalRowsAreAlreadyActive(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $voucherId = $this->seedVoucher('AC' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'expired', 'RF_ACTIVE_' . $i, 'wechat');
            $this->db->insert('wx_refund_requests', [
                'voucher_id' => $voucherId,
                'voucher_code' => 'SYS_RF_AC' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'user_openid' => 'oSystemRefundActive' . $i,
                'refund_amount' => 138.00,
                'status' => 'approved',
                'refund_no' => 'RF_ACTIVE_' . $i,
            ]);
        }
        $unknownVoucherId = $this->seedVoucher('UNKA', 'expired', null, 'unionpay');

        $candidates = (new TestableSystemRefundHarness($this->db))->plan();
        $candidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $candidates);

        self::assertContains($unknownVoucherId, $candidateIds);
    }

    public function testEarlierUnknownCandidateRemainsVisibleWhenCanonicalBatchIsFull(): void
    {
        $unknownVoucherId = $this->seedVoucher('UNKNOWN_EARLY', 'expired', null, 'unionpay');
        $this->db->update(
            'wx_voucher',
            ['expire_time' => date('Y-m-d H:i:s', strtotime('-30 days'))],
            'id = ?',
            [$unknownVoucherId]
        );
        for ($i = 0; $i < 10; $i++) {
            $canonicalVoucherId = $this->seedVoucher('CAN' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'expired', null, 'wechat');
            $this->db->update(
                'wx_voucher',
                ['expire_time' => date('Y-m-d H:i:s', strtotime('-' . (10 + $i) . ' days'))],
                'id = ?',
                [$canonicalVoucherId]
            );
        }

        $candidates = (new TestableSystemRefundHarness($this->db))->plan();
        $candidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $candidates);

        self::assertContains($unknownVoucherId, $candidateIds);
    }

    public function testUnknownChannelWithoutPaymentIdentifiersReturnsVisibleFailure(): void
    {
        $voucherId = $this->seedVoucher('UNSUPPORTED_EMPTY_IDENTIFIERS', 'expired', null, 'unionpay');
        $this->db->update('wx_voucher', [
            'wx_transaction_id' => null,
            'out_trade_no' => null,
        ], 'id = ?', [$voucherId]);

        $candidates = (new TestableSystemRefundHarness($this->db))->plan();
        $candidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $candidates);
        self::assertContains($voucherId, $candidateIds);

        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $result = (new TestableSystemRefundHarness($this->db))->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertStringContainsString('不支持的退款支付渠道', $result['details'][0]['message']);
    }

    public function testUnknownCandidatesCannotStarveCanonicalRefunds(): void
    {
        $unknownVoucherIds = [];
        for ($i = 0; $i < 10; $i++) {
            $unknownVoucherId = $this->seedVoucher('ST' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'expired', null, 'unionpay');
            $unknownVoucherIds[] = $unknownVoucherId;
            $this->db->update(
                'wx_voucher',
                ['expire_time' => date('Y-m-d H:i:s', strtotime('-' . (30 + $i) . ' days'))],
                'id = ?',
                [$unknownVoucherId]
            );
        }
        $wechatVoucherId = $this->seedVoucher('STWX', 'expired', null, 'wechat');
        $alipayVoucherId = $this->seedVoucher('STAL', 'expired', null, 'alipay');

        $candidates = (new TestableSystemRefundHarness($this->db))->plan();
        $candidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $candidates);

        self::assertContains($wechatVoucherId, $candidateIds);
        self::assertContains($alipayVoucherId, $candidateIds);
        self::assertCount(1, array_intersect($unknownVoucherIds, $candidateIds));
    }

    public function testUnknownChannelQuarantineFairlyRotatesCandidatesAndPersistsEvidence(): void
    {
        $firstUnknownId = $this->seedVoucher('Q0', 'expired', null, 'unionpay');
        $secondUnknownId = $this->seedVoucher('Q1', 'expired', null, 'WeChat');
        $canonicalIds = [];
        for ($i = 0; $i < 9; $i++) {
            $canonicalIds[] = $this->seedVoucher('QC' . $i, 'expired', null, 'wechat');
        }

        $controller = new TestableSystemRefundHarness($this->db);
        $firstCandidates = $controller->plan();
        $firstCandidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $firstCandidates);

        self::assertCount(10, $firstCandidateIds);
        self::assertContains($firstUnknownId, $firstCandidateIds);
        self::assertNotContains($secondUnknownId, $firstCandidateIds);
        foreach ($canonicalIds as $canonicalId) {
            self::assertContains($canonicalId, $firstCandidateIds);
        }

        $firstVoucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$firstUnknownId]);
        $result = $controller->execute([$firstVoucher]);
        self::assertSame(1, $result['failed']);
        self::assertSame([], $controller->gatewayRows);

        $quarantine = $this->db->getRow(
            'SELECT voucher_id, detected_channel, reason, seen_count, review_status FROM wx_refund_channel_quarantines WHERE voucher_id = ?',
            [$firstUnknownId]
        );
        self::assertSame($firstUnknownId, (int) $quarantine['voucher_id']);
        self::assertSame('unionpay', $quarantine['detected_channel']);
        self::assertSame('unsupported_refund_channel', $quarantine['reason']);
        self::assertSame(1, (int) $quarantine['seen_count']);
        self::assertSame('pending', $quarantine['review_status']);

        $requestCount = $this->db->getRow('SELECT COUNT(*) AS count FROM wx_refund_requests WHERE voucher_id = ?', [$firstUnknownId]);
        $voucherAfter = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$firstUnknownId]);
        self::assertSame(0, (int) $requestCount['count']);
        self::assertSame('expired', $voucherAfter['status']);
        self::assertNull($voucherAfter['wx_refund_id']);

        $secondCandidates = $controller->plan();
        $secondCandidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $secondCandidates);
        self::assertContains($secondUnknownId, $secondCandidateIds, 'U0 已持久隔离后，U1 必须获得人工可见槽位');
        self::assertNotContains($firstUnknownId, $secondCandidateIds);
        foreach ($canonicalIds as $canonicalId) {
            self::assertContains($canonicalId, $secondCandidateIds);
        }

        $controller->execute([$firstVoucher]);
        $reselected = $this->db->getRow(
            'SELECT seen_count FROM wx_refund_channel_quarantines WHERE voucher_id = ?',
            [$firstUnknownId]
        );
        self::assertSame(2, (int) $reselected['seen_count']);
    }

    public function testUnsupportedChannelDoesNotCreateBatchRefundReservation(): void
    {
        $voucherId = $this->seedVoucher('UNSUPPORTED_CHANNEL', 'expired', null, 'unionpay');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('error', $result['details'][0]['status']);
        self::assertStringContainsString('不支持的退款支付渠道', $result['details'][0]['message']);
        self::assertSame([], $controller->gatewayRows);
        $requestCount = $this->db->getRow('SELECT COUNT(*) AS count FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        $voucherAfter = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(0, (int) $requestCount['count']);
        self::assertSame('expired', $voucherAfter['status']);
        self::assertNull($voucherAfter['wx_refund_id']);
    }

    public function testPendingRefundRowsDoNotStarveLaterSystemRefundCandidates(): void
    {
        $pendingVoucherIds = [];
        for ($i = 0; $i < 10; $i++) {
            $suffix = 'PD' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $voucherId = $this->seedVoucher($suffix, 'expired', null, 'wechat');
            $pendingVoucherIds[] = $voucherId;
            $this->db->insert('wx_refund_requests', [
                'voucher_id' => $voucherId,
                'voucher_code' => 'SYS_RF_' . $suffix,
                'user_openid' => 'oSystemRefundPending' . $i,
                'refund_amount' => 138.00,
                'status' => 'pending',
                'refund_no' => 'RF_PENDING_' . $i,
            ]);
        }
        $nextVoucherId = $this->seedVoucher('PDNEXT', 'expired', null, 'alipay');

        $candidates = (new TestableSystemRefundHarness($this->db))->plan();
        $candidateIds = array_map(static function (array $candidate): int {
            return (int) $candidate['id'];
        }, $candidates);

        self::assertContains($nextVoucherId, $candidateIds);
        foreach ($pendingVoucherIds as $voucherId) {
            self::assertNotContains($voucherId, $candidateIds);
        }
    }

    public function testActiveRefundRowIsNotDuplicated(): void
    {
        $voucherId = $this->seedVoucher('ACTIVE', 'expired');
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'SYS_RF_ACTIVE',
            'user_openid' => 'oSystemRefund_ACTIVE',
            'refund_amount' => 138.00,
            'status' => 'approved',
            'refund_no' => 'RF_SYS_ACTIVE',
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);

        self::assertSame(0, $result['success']);
        self::assertSame('skipped', $result['details'][0]['status']);
        self::assertSame('RF_SYS_ACTIVE', $result['details'][0]['refund_no']);
        self::assertStringContainsString('后台继续处理', $result['details'][0]['next_step']);
        self::assertSame(1, (int) $count['c']);
        self::assertCount(0, $controller->gatewayRows);
    }

    public function testFailedRefundRowIsReusedForSystemRetry(): void
    {
        $voucherId = $this->seedVoucher('FAILED_REUSE', 'expired', 'RF_SYS_FAILED_REUSE');
        $failedId = (int) $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'SYS_RF_FAILED_REUSE',
            'user_openid' => 'oSystemRefund_FAILED_REUSE',
            'refund_amount' => 138.00,
            'status' => 'failed',
            'refund_no' => 'RF_SYS_FAILED_REUSE',
            'last_error' => 'old failure',
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $controller->execute([$voucher]);
        $row = $this->db->getRow('SELECT id, status, last_error FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?', [$voucherId]);

        self::assertSame($failedId, (int) $row['id']);
        self::assertSame(VoucherStatus::REFUNDING, $row['status']);
        self::assertNull($row['last_error']);
        self::assertSame(1, (int) $count['c']);
    }

    public function testFailedRetryKeepsExistingRefundNumber(): void
    {
        $voucherId = $this->seedVoucher('REUSE', 'expired', 'RF_EXISTING_SYS_REUSE');
        $this->db->update('wx_voucher', ['refund_time' => date('Y-m-d H:i:s')], 'id = ?', [$voucherId]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->gatewayResult = [
            'success' => false,
            'message' => 'gateway failed',
            'failure_type' => 'business_rejected',
        ];

        $result = $controller->execute([$voucher]);
        $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);

        self::assertSame(0, $result['success']);
        self::assertSame(1, $result['failed']);
        self::assertSame('RF_EXISTING_SYS_REUSE', $controller->gatewayRows[0]['refund_no']);
        self::assertSame('expired', $row['status']);
        self::assertSame('RF_EXISTING_SYS_REUSE', $row['wx_refund_id']);
        self::assertNull($row['refund_time']);
    }

    public function testDeferredGatewayFailureReturnsReviewableReceipt(): void
    {
        $voucherId = $this->seedVoucher('DEFERRED_RECEIPT', 'expired', 'RF_SYS_DEFERRED_RECEIPT');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->gatewayResult = [
            'success' => false,
            'message' => '退款金额不匹配',
            'failure_type' => 'business_rejected',
            'provider_code' => 'AMOUNT_MISMATCH',
        ];

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('deferred', $result['details'][0]['status']);
        self::assertSame('RF_SYS_DEFERRED_RECEIPT', $result['details'][0]['refund_no']);
        self::assertStringContainsString('退款金额不匹配', $result['details'][0]['message']);
        self::assertStringContainsString('后台继续处理', $result['details'][0]['next_step']);
    }

    public function testRefundRejectsNonPositivePriceBeforeGatewayCall(): void
    {
        $voucherId = $this->seedVoucher('HARD_FAILURE_RECEIPT', 'expired');
        $this->db->update('wx_voucher', ['price' => 0], 'id = ?', [$voucherId]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('error', $result['details'][0]['status']);
        self::assertStringContainsString('退款金额无效', $result['details'][0]['message']);
        self::assertArrayNotHasKey('refund_no', $result['details'][0]);
        self::assertStringContainsString('确认状态后再重试', $result['details'][0]['next_step']);
        self::assertCount(0, $controller->gatewayRows);
    }

    public function testRefundRejectsAmountAboveSingleLimitBeforeGatewayCall(): void
    {
        $voucherId = $this->seedVoucher('ABOVE_SINGLE_LIMIT', 'expired');
        $this->db->update('wx_voucher', ['price' => 198.01], 'id = ?', [$voucherId]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('退款金额超过单笔上限', $result['details'][0]['message']);
        self::assertCount(0, $controller->gatewayRows);
    }

    public function testRefundRejectsAmountAboveBatchLimitBeforeRejectedGatewayCall(): void
    {
        $vouchers = [];
        for ($i = 0; $i < 10; $i++) {
            $voucherId = $this->seedVoucher('BM' . $i, 'expired', null, 'alipay');
            $this->db->update('wx_voucher', ['price' => 198.00], 'id = ?', [$voucherId]);
            $vouchers[] = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        }
        $overflowId = $this->seedVoucher('BMO', 'expired', null, 'alipay');
        $this->db->update('wx_voucher', ['price' => 0.01], 'id = ?', [$overflowId]);
        $vouchers[] = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$overflowId]);
        $controller = new TestableSystemRefundHarness($this->db);

        $result = $controller->execute($vouchers);

        self::assertSame(10, $result['success']);
        self::assertSame(1, $result['failed']);
        self::assertSame('退款金额超过批量上限', $result['details'][10]['message']);
        self::assertCount(10, $controller->gatewayRows);
    }

    public function testPostReservationExceptionReturnsDeferredReceipt(): void
    {
        $voucherId = $this->seedVoucher('POST_RESERVE_EXCEPTION', 'expired', 'RF_SYS_POST_RESERVE_EXCEPTION');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);

        $controller = new TestableSystemRefundHarness($this->db);
        $controller->throwExecution = true;
        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('deferred', $result['details'][0]['status']);
        self::assertSame('RF_SYS_POST_RESERVE_EXCEPTION', $result['details'][0]['refund_no']);
        self::assertStringContainsString('后台继续处理', $result['details'][0]['next_step']);
    }

    public function testManualReviewSkipReturnsRefundNumberAndNextStep(): void
    {
        EnvConfig::setForTesting(['ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true]);
        try {
            $voucherId = $this->seedVoucher('MANUAL_REVIEW_RECEIPT', 'expired', null, 'alipay');
            $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);

            $result = (new TestableSystemRefundHarness($this->db))->execute([$voucher]);

            self::assertSame(1, $result['skipped']);
            self::assertSame('skipped', $result['details'][0]['status']);
            self::assertNotEmpty($result['details'][0]['refund_no']);
            self::assertStringContainsString('人工处理', $result['details'][0]['next_step']);
        } finally {
            EnvConfig::reload();
        }
    }

    public function testPartialSuccessKeepsEveryVoucherReceiptReviewable(): void
    {
        $firstId = $this->seedVoucher('PARTIAL_OK', 'expired', 'RF_SYS_PARTIAL_OK');
        $secondId = $this->seedVoucher('PARTIAL_DEFERRED', 'expired', 'RF_SYS_PARTIAL_DEFERRED');
        $vouchers = [
            $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$firstId]),
            $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$secondId]),
        ];
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->gatewayResults = [
            ['success' => true, 'message' => 'accepted'],
            ['success' => false, 'message' => '退款金额不匹配', 'failure_type' => 'business_rejected', 'provider_code' => 'AMOUNT_MISMATCH'],
        ];

        $result = $controller->execute($vouchers);

        self::assertSame(2, $result['total']);
        self::assertSame(1, $result['success']);
        self::assertSame(1, $result['failed']);
        self::assertSame(0, $result['skipped']);
        self::assertSame(['processing', 'deferred'], array_column($result['details'], 'status'));
        self::assertSame(['RF_SYS_PARTIAL_OK', 'RF_SYS_PARTIAL_DEFERRED'], array_column($result['details'], 'refund_no'));
        foreach ($result['details'] as $detail) {
            self::assertNotEmpty($detail['voucher_code']);
            self::assertNotEmpty($detail['next_step']);
        }
    }

    public function testAnyDeferredExecutionOutcomeReturnsBackgroundReceipt(): void
    {
        $voucherId = $this->seedVoucher('SYNC_DEFERRED', 'expired', 'RF_SYS_SYNC_DEFERRED');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->executionResult = new RefundExecutionResult(
            false,
            'terminal sync deferred',
            'terminal_sync_deferred',
            'RF_SYS_SYNC_DEFERRED',
            true,
            false
        );

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('deferred', $result['details'][0]['status']);
        self::assertSame('RF_SYS_SYNC_DEFERRED', $result['details'][0]['refund_no']);
        self::assertStringContainsString('后台继续处理', $result['details'][0]['next_step']);
    }

    public function testPreGatewayInvariantReturnsAutomaticRetryReceipt(): void
    {
        $voucherId = $this->seedVoucher('PRECONDITION_RECEIPT', 'expired', 'RF_SYS_PRECONDITION');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->executionResult = new RefundExecutionResult(
            false,
            '退款前置校验不一致，已拒绝执行',
            'invariant_precondition_mismatch',
            'RF_SYS_PRECONDITION',
            false,
            true
        );

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('deferred', $result['details'][0]['status']);
        self::assertSame('RF_SYS_PRECONDITION', $result['details'][0]['refund_no']);
        self::assertSame('未调用退款渠道，资金未变化', $result['details'][0]['funds_effect']);
        self::assertSame('退款前置校验未通过，后台将自动重试', $result['details'][0]['message']);
        self::assertStringContainsString('不要在支付平台手工退款', $result['details'][0]['next_step']);

        $request = $this->db->getRow(
            'SELECT status, refund_no, next_retry_at, dispatch_token FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame('approved', $request['status']);
        self::assertSame('RF_SYS_PRECONDITION', $request['refund_no']);
        self::assertNotNull($request['next_retry_at']);
        self::assertTrue($request['dispatch_token'] === null || $request['dispatch_token'] === '');
    }

    public function testGatewayTimeoutReturnsManualFundsReviewReceipt(): void
    {
        $voucherId = $this->seedVoucher('TIMEOUT_RECEIPT', 'expired', 'RF_SYS_TIMEOUT_RECEIPT');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->gatewayResult = [
            'success' => false,
            'message' => 'refund timeout',
            'failure_type' => 'timeout',
        ];

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('manual-review', $result['details'][0]['status']);
        self::assertSame('RF_SYS_TIMEOUT_RECEIPT', $result['details'][0]['refund_no']);
        self::assertSame('退款渠道结果未知，资金状态待人工核对', $result['details'][0]['funds_effect']);
        self::assertSame('已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果', $result['details'][0]['next_step']);

        $request = $this->db->getRow(
            'SELECT status, refund_no, dispatch_token, dispatch_started_at, next_retry_at FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame('approved', $request['status']);
        self::assertNotEmpty($request['dispatch_token']);
        self::assertNotEmpty($request['dispatch_started_at']);
        self::assertNull($request['next_retry_at']);
    }

    public function testTerminalExecutionFailureKeepsRefundNumberForManualReview(): void
    {
        $voucherId = $this->seedVoucher('TERMINAL_FAILURE', 'expired', 'RF_SYS_TERMINAL_FAILURE');
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$voucherId]);
        $controller = new TestableSystemRefundHarness($this->db);
        $controller->executionResult = new RefundExecutionResult(
            false,
            'invariant rejected',
            'invariant_not_approved',
            'RF_SYS_TERMINAL_FAILURE',
            false,
            true
        );

        $result = $controller->execute([$voucher]);

        self::assertSame(1, $result['failed']);
        self::assertSame('error', $result['details'][0]['status']);
        self::assertSame('RF_SYS_TERMINAL_FAILURE', $result['details'][0]['refund_no']);
        self::assertStringContainsString('确认状态后再重试', $result['details'][0]['next_step']);
    }

    private function seedVoucher(string $suffix, string $status, ?string $refundNo = null, string $paymentChannel = 'wechat'): int
    {
        return (int)$this->db->insert('wx_voucher', [
            'voucher_code'      => 'SYS_RF_' . $suffix,
            'user_openid'       => 'oSystemRefund_' . $suffix,
            'user_phone'        => '13900139000',
            'plan_type'         => 'standard',
            'price'             => 138.00,
            'status'            => $status,
            'payment_channel'   => $paymentChannel,
            'wx_transaction_id' => 'WX_SYS_RF_' . $suffix,
            'out_trade_no'      => 'OUT_SYS_RF_' . $suffix,
            'wx_refund_id'      => $refundNo,
            'purchase_time'     => date('Y-m-d H:i:s', strtotime('-31 days')),
            'expire_time'       => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
    }

}

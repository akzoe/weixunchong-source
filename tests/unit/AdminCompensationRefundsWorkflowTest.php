<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

final class AdminCompensationRefundsWorkflowTest extends TestCase
{
    /** @var string|false */
    private $previousConfigPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . APP_ROOT . '/tests/integration/fixtures/dashboard_config_test.php');
        // AdminCompensationRefunds 默认构造真实 RefundExecutionService（支付宝/微信网关），
        // 网关构造期读 EnvConfig：测试环境无 .env.php 时 EnvConfig::all() 为空会直接抛错，
        // 注入最小配置让构造走真实路径但不做任何网络调用。
        EnvConfig::setForTesting([
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
            'ALIPAY_NOTIFY_URL' => 'https://example.test/notify/alipay',
            'ALIPAY_RETURN_URL' => 'https://example.test/return/alipay',
        ]);
        $_SESSION = [
            'admin_username' => 'workflow-admin',
            'admin_openid' => 'oWORKFLOW_ADMIN',
            'admin_role' => 'admin',
        ];
    }

    protected function tearDown(): void
    {
        EnvConfig::resetForTesting();
        if ($this->previousConfigPath === false) {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        }
        DashboardConfig::reload();
        $_SESSION = [];
        parent::tearDown();
    }

    public function testReviewReturnsStatsAndConfirmableExecutionScope(): void
    {
        $db = $this->workflowDb([
            ['id' => 71, 'voucher_code' => 'SYS_SCOPE_A', 'price' => 138.00, 'status' => 'expired'],
            ['id' => 72, 'voucher_code' => 'SYS_SCOPE_B', 'price' => 69.00, 'status' => 'expired'],
        ]);

        $result = (new AdminCompensationRefunds($db))->review([
            'pending_count' => '0', 'pending_amount' => '0.00',
            'expired_count' => '12', 'expired_amount' => '1656.00',
            'today_count' => '1', 'today_amount' => '138.00',
        ]);

        self::assertSame(200, $result['status']);
        self::assertTrue($result['payload']['success']);
        self::assertSame(['count' => 12, 'amount' => 1656.0], $result['payload']['stats']['expired_retry']);
        self::assertSame(2, $result['payload']['execution_scope']['selected_count']);
        self::assertSame(207.0, $result['payload']['execution_scope']['selected_amount']);
        self::assertNotEmpty($result['payload']['execution_scope']['scope_token']);
        self::assertNotEmpty($result['payload']['execution_scope']['authorization_proof']);
    }

    public function testConfirmedExecutionRejectsScopeDriftBeforeAnyFundsWrite(): void
    {
        $db = $this->workflowDb([
            ['id' => 71, 'voucher_code' => 'SYS_SCOPE_A', 'price' => 138.00, 'status' => 'expired'],
        ]);
        $workflow = new AdminCompensationRefunds($db);
        $review = $workflow->review(['expired_count' => 1, 'expired_amount' => 138.00]);
        $token = (string) $review['payload']['execution_scope']['scope_token'];

        $db->candidateRows = [
            ['id' => 71, 'voucher_code' => 'SYS_SCOPE_A', 'price' => 139.00, 'status' => 'expired'],
        ];
        $auditFile = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $auditBefore = is_file($auditFile) ? (string) file_get_contents($auditFile) : '';

        $result = $workflow->executeConfirmed($token, 'workflow-admin');

        self::assertSame(409, $result['status']);
        self::assertFalse($result['payload']['success']);
        self::assertSame('scope_drift', $result['payload']['outcome']);
        self::assertSame('未调用退款渠道，资金未变化', $result['payload']['funds_effect']);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);

        // 范围漂移拒绝必须落审计日志，TARGET 带 REASON:<reason> 前缀供排查
        $auditTail = substr((string) file_get_contents($auditFile), strlen($auditBefore));
        self::assertStringContainsString('ACTION:compensation_scope_rejected', $auditTail);
        self::assertMatchesRegularExpression('/TARGET:REASON:[a-z_]+/', $auditTail);
    }

    public function testEmptyConfirmedScopeIsSuccessfulNoOp(): void
    {
        $db = $this->workflowDb([]);
        $workflow = new AdminCompensationRefunds($db);
        $review = $workflow->review([]);

        $result = $workflow->executeConfirmed(
            (string) $review['payload']['execution_scope']['scope_token'],
            'workflow-admin'
        );

        self::assertSame(200, $result['status']);
        self::assertTrue($result['payload']['success']);
        self::assertSame('completed', $result['payload']['outcome']);
        self::assertSame('empty', $result['payload']['next_state']);
        self::assertSame('未发生资金变化', $result['payload']['funds_effect']);
        self::assertSame(0, $result['payload']['stats']['total']);
        self::assertSame(0, $result['payload']['stats']['success']);
        self::assertSame(0, $result['payload']['stats']['failed']);
        self::assertSame(0, $result['payload']['stats']['skipped']);
        self::assertSame([], $db->updates);
    }

    /** @param array<int,array<string,mixed>> $candidateRows */
    private function workflowDb(array $candidateRows): RecordingFakeDatabase
    {
        return new class($candidateRows) extends RecordingFakeDatabase {
            /** @var array<int,array<string,mixed>> */
            public array $candidateRows;

            /** @param array<int,array<string,mixed>> $candidateRows */
            public function __construct(array $candidateRows)
            {
                parent::__construct(null);
                $this->candidateRows = $candidateRows;
            }

            public function getAll($sql, $params = [])
            {
                $sql = (string) $sql;
                if (strpos($sql, 'BINARY payment_channel IN') !== false
                    && strpos($sql, 'OFFSET 0') !== false) {
                    return $this->candidateRows;
                }
                return [];
            }

            public function getRow($sql, $params = [])
            {
                // 模拟 loadAggregate 返回默认值
                return [
                    'pending_count' => '0',
                    'pending_amount' => '0.00',
                    'expired_count' => count($this->candidateRows),
                    'expired_amount' => array_sum(array_column($this->candidateRows, 'price')),
                    'today_count' => '0',
                    'today_amount' => '0.00',
                ];
            }
        };
    }

    /**
     * loadAggregate 的资金安全口径：聚合 SQL 必须以 SELECT 开头、对每个统计桶
     * 都套用完整 REFUNDABLE_PAYMENT_CONDITION（拼接错位会让 SQL 非法或漏统计）。
     */
    public function testReviewLoadsAggregateWithCanonicalRefundablePaymentCondition(): void
    {
        $db = new RecordingFakeDatabase(static function () {
            return [
                'pending_count' => '2', 'pending_amount' => '10.00',
                'expired_count' => '3', 'expired_amount' => '20.00',
                'today_count' => '1', 'today_amount' => '5.00',
            ];
        });

        $result = (new AdminCompensationRefunds($db))->review();

        self::assertSame(200, $result['status']);
        self::assertNotEmpty($db->queries);
        $sql = (string) $db->queries[0]['sql'];
        self::assertStringStartsWith('SELECT', $sql);
        self::assertStringContainsString('FROM wx_voucher', $sql);
        self::assertSame(4, substr_count($sql, "payment_channel = 'alipay'"));
        self::assertSame(4, substr_count($sql, "payment_channel = 'wechat'"));
        self::assertSame(4, substr_count($sql, 'payment_channel IS NULL'));
        self::assertSame(4, substr_count($sql, "payment_channel NOT IN ('alipay', 'wechat')"));
    }

    public function testFloatingPointPrecisionInScopeAmount(): void
    {
        // 测试退款范围计算中的浮点数精度
        $db = $this->workflowDb([
            ['id' => 71, 'voucher_code' => 'FLOAT_A', 'price' => 0.10, 'status' => 'expired'],
            ['id' => 72, 'voucher_code' => 'FLOAT_B', 'price' => 0.10, 'status' => 'expired'],
            ['id' => 73, 'voucher_code' => 'FLOAT_C', 'price' => 0.10, 'status' => 'expired'],
        ]);

        $result = (new AdminCompensationRefunds($db))->review([]);

        // 0.10 * 3 = 0.30，不应该出现浮点误差
        self::assertSame(0.30, $result['payload']['execution_scope']['selected_amount']);
    }

    public function testVeryLargeAmountInAggregate(): void
    {
        // 测试聚合数据中的大金额
        $db = $this->workflowDb([]);

        $result = (new AdminCompensationRefunds($db))->review([
            'expired_count' => '1000',
            'expired_amount' => '999999.99',
        ]);

        self::assertSame(1000, $result['payload']['stats']['expired_retry']['count']);
        self::assertSame(999999.99, $result['payload']['stats']['expired_retry']['amount']);
    }

    public function testNegativeAmountInAggregate(): void
    {
        // 测试聚合数据中的负数金额（不应该发生，但测试边界）
        $db = $this->workflowDb([]);

        $result = (new AdminCompensationRefunds($db))->review([
            'expired_count' => '1',
            'expired_amount' => '-10.00',
        ]);

        // 负数应该被转为 float，不会抛异常
        self::assertSame(-10.0, $result['payload']['stats']['expired_retry']['amount']);
    }

    public function testBatchLimitBoundary(): void
    {
        // 测试批次大小限制边界（REFUND_BATCH_MAX_SIZE = 10）
        $db = $this->workflowDb([
            ['id' => 71, 'voucher_code' => 'LIMIT_A', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 72, 'voucher_code' => 'LIMIT_B', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 73, 'voucher_code' => 'LIMIT_C', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 74, 'voucher_code' => 'LIMIT_D', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 75, 'voucher_code' => 'LIMIT_E', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 76, 'voucher_code' => 'LIMIT_F', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 77, 'voucher_code' => 'LIMIT_G', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 78, 'voucher_code' => 'LIMIT_H', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 79, 'voucher_code' => 'LIMIT_I', 'price' => 10.00, 'status' => 'expired'],
            ['id' => 80, 'voucher_code' => 'LIMIT_J', 'price' => 10.00, 'status' => 'expired'],
        ]);

        $result = (new AdminCompensationRefunds($db))->review([]);

        // 应该限制在批次大小内
        self::assertLessThanOrEqual(10, $result['payload']['execution_scope']['selected_count']);
    }

    public function testSpecialCharactersInVoucherCode(): void
    {
        // 测试包含特殊字符的 voucher_code
        $db = $this->workflowDb([
            ['id' => 71, 'voucher_code' => 'TEST-001_测试@#$', 'price' => 10.00, 'status' => 'expired'],
        ]);

        $result = (new AdminCompensationRefunds($db))->review([]);

        self::assertContains('TEST-001_测试@#$', $result['payload']['execution_scope']['voucher_codes']);
    }

    public function testVeryLongVoucherCode(): void
    {
        // 测试很长的 voucher_code
        $longCode = str_repeat('A', 1000);
        $db = $this->workflowDb([
            ['id' => 71, 'voucher_code' => $longCode, 'price' => 10.00, 'status' => 'expired'],
        ]);

        $result = (new AdminCompensationRefunds($db))->review([]);

        self::assertContains($longCode, $result['payload']['execution_scope']['voucher_codes']);
    }

    public function testEmptyAggregate(): void
    {
        // 测试空聚合数据
        $db = $this->workflowDb([]);

        $result = (new AdminCompensationRefunds($db))->review([]);

        // 应该返回默认值
        self::assertSame(0, $result['payload']['stats']['expired_retry']['count']);
        self::assertSame(0.0, $result['payload']['stats']['expired_retry']['amount']);
    }

    public function testStringNumericValuesInAggregate(): void
    {
        // 测试聚合数据中的字符串数字值
        $db = $this->workflowDb([]);

        $result = (new AdminCompensationRefunds($db))->review([
            'expired_count' => '5',
            'expired_amount' => '100.50',
        ]);

        // 字符串应该被正确转换
        self::assertSame(5, $result['payload']['stats']['expired_retry']['count']);
        self::assertSame(100.50, $result['payload']['stats']['expired_retry']['amount']);
    }
}

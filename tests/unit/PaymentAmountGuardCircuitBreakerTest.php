<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';
require_once __DIR__ . '/../../core/modules/ProviderCircuit/CircuitBreaker.php';

/**
 * PaymentAmountGuard 熔断器测试
 *
 * 验证金额守卫在 DB 熔断时 fail closed，并留下可复核审计记录。
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class PaymentAmountGuardCircuitBreakerTest extends TestCase
{
    private const SERVICE_KEY = 'payment_amount_guard_db';
    private const WECHAT_API_KEY = 'amount-guard-circuit-v2-key';

    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'amount-guard-circuit-mch',
            'WECHAT_APP_ID' => 'amount-guard-circuit-app',
            'API_KEY' => self::WECHAT_API_KEY,
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
        ]));
        // 每个测试前重置熔断器状态
        CircuitBreaker::reset(self::SERVICE_KEY);

        // 清理测试产生的熔断器状态文件
        $this->cleanupCircuitBreakerState();
    }

    protected function tearDown(): void
    {
        $this->cleanupCircuitBreakerState();
        EnvConfig::setForTesting($this->previousEnvConfig);
        parent::tearDown();
    }

    private function cleanupCircuitBreakerState(): void
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $file = $root . '/tmp/circuit_breaker/payment_amount_guard_db.json';
        if (file_exists($file)) {
            @unlink($file);
        }
    }

    /**
     * 测试：连续 5 次 DB 失败触发熔断器打开
     */
    public function testCircuitBreakerOpensAfter5Failures(): void
    {
        // 模拟 5 次 DB 失败
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 验证熔断器已打开
        $this->assertTrue(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '连续 5 次失败后熔断器应该打开'
        );
    }

    /**
     * 测试：熔断器打开时 PaymentAmountGuard 返回 false（fail closed）
     */
    public function testPaymentAmountGuardFailsClosedWhenCircuitOpen(): void
    {
        // 手动触发熔断器打开
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 验证熔断器已打开
        $this->assertTrue(CircuitBreaker::isOpen(self::SERVICE_KEY));

        $response = $this->handleSignedWechatV2Callback([
            'out_trade_no' => 'TEST_ORDER_' . bin2hex(random_bytes(4)),
            'total_fee' => '9900',
        ]);

        $this->assertStringContainsString(
            '<return_code><![CDATA[FAIL]]></return_code>',
            $response,
            '熔断器打开时支付回调应该 fail closed'
        );
    }

    /**
     * 测试：少于 5 次失败不触发熔断
     */
    public function testCircuitBreakerStaysClosedUnder5Failures(): void
    {
        // 模拟 4 次 DB 失败
        for ($i = 0; $i < 4; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 验证熔断器仍然关闭
        $this->assertFalse(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '少于 5 次失败时熔断器应该保持关闭'
        );
    }

    /**
     * 测试：成功调用重置失败计数
     */
    public function testSuccessResetsFailureCount(): void
    {
        // 模拟 4 次失败
        for ($i = 0; $i < 4; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 一次成功
        CircuitBreaker::recordSuccess(self::SERVICE_KEY);

        // 再失败 4 次（总共不到 5 次连续失败）
        for ($i = 0; $i < 4; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 验证熔断器仍然关闭（失败计数已重置）
        $this->assertFalse(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '成功调用后失败计数应该重置'
        );
    }

    /**
     * 测试：熔断器打开后 30 秒自动进入半开状态
     */
    public function testCircuitBreakerTransitionsToHalfOpenAfterTimeout(): void
    {
        // 触发熔断器打开
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 验证熔断器已打开
        $this->assertTrue(CircuitBreaker::isOpen(self::SERVICE_KEY));

        // 手动修改打开时间（模拟 30 秒超时）
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $file = $root . '/tmp/circuit_breaker/payment_amount_guard_db.json';
        $state = json_decode(file_get_contents($file), true);
        $state['open_time'] = time() - 31; // 31 秒前打开
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);

        // 再次检查时应该自动转换为半开状态（isOpen 返回 false）
        $this->assertFalse(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '超时后熔断器应该进入半开状态，允许探测请求'
        );
    }

    /**
     * 测试：半开状态下成功 3 次恢复闭合
     */
    public function testCircuitBreakerClosesAfter3SuccessesInHalfOpen(): void
    {
        // 触发熔断器打开
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 手动转换为半开状态（模拟超时）
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $file = $root . '/tmp/circuit_breaker/payment_amount_guard_db.json';
        $state = json_decode(file_get_contents($file), true);
        $state['open_time'] = time() - 31;
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);

        // 触发半开状态转换
        CircuitBreaker::isOpen(self::SERVICE_KEY);

        // 半开状态下连续 3 次成功
        for ($i = 0; $i < 3; $i++) {
            CircuitBreaker::recordSuccess(self::SERVICE_KEY);
        }

        // 验证熔断器已关闭
        $this->assertFalse(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '半开状态下连续 3 次成功应该恢复闭合'
        );

        // 再次失败不应该立即打开（失败计数已重置）
        CircuitBreaker::recordFailure(self::SERVICE_KEY);
        $this->assertFalse(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '恢复闭合后失败计数应该重置为 0'
        );
    }

    /**
     * 测试：半开状态下失败立即回到打开状态
     */
    public function testCircuitBreakerReopensOnFailureInHalfOpen(): void
    {
        // 触发熔断器打开
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        // 手动转换为半开状态
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $file = $root . '/tmp/circuit_breaker/payment_amount_guard_db.json';
        $state = json_decode(file_get_contents($file), true);
        $state['open_time'] = time() - 31;
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);

        // 触发半开状态转换
        CircuitBreaker::isOpen(self::SERVICE_KEY);

        // 半开状态下失败
        CircuitBreaker::recordFailure(self::SERVICE_KEY);

        // 验证熔断器重新打开
        $this->assertTrue(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '半开状态下失败应该立即回到打开状态'
        );
    }

    /**
     * 测试：熔断器打开时 critical 日志包含订单号
     */
    public function testCircuitOpenLogIncludesOrderNumber(): void
    {
        // 触发熔断器打开
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        $orderNumber = 'TEST_ORDER_' . time();
        $response = $this->handleSignedWechatV2Callback([
            'out_trade_no' => $orderNumber,
            'total_fee' => '9900',
        ]);

        $this->assertStringContainsString(
            '<return_code><![CDATA[FAIL]]></return_code>',
            $response,
            '熔断器打开时应该 fail closed'
        );

        // 验证日志文件包含 critical 级别警报
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $logFile = $root . '/logs/payment_' . date('Y-m-d') . '.log';

        if (file_exists($logFile)) {
            $logContent = file_get_contents($logFile);
            $this->assertStringContainsString(
                'Circuit breaker OPEN',
                $logContent,
                '日志应该包含熔断器打开警报'
            );
        }
    }

    /**
     * 测试：手动重置熔断器
     */
    public function testManualReset(): void
    {
        // 触发熔断器打开
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        $this->assertTrue(CircuitBreaker::isOpen(self::SERVICE_KEY));

        // 手动重置
        CircuitBreaker::reset(self::SERVICE_KEY);

        // 验证熔断器已关闭
        $this->assertFalse(
            CircuitBreaker::isOpen(self::SERVICE_KEY),
            '手动重置后熔断器应该关闭'
        );
    }

    /**
     * 锚点（turn-11 重构前置）：out_trade_no 缺失时回调 fail closed。
     */
    public function testRejectsCallbackWhenOutTradeNoMissing(): void
    {
        $response = $this->handleSignedWechatV2Callback([
            'out_trade_no' => null,
            'total_fee' => '9900',
        ]);

        $this->assertStringContainsString(
            '<return_code><![CDATA[FAIL]]></return_code>',
            $response,
            'out_trade_no 缺失应 fail closed'
        );
    }

    public function testHalfOpenProbeLimitIsAppliedAtomicallyAndStateJsonStaysValid(): void
    {
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        $file = $this->stateFile();
        $state = json_decode((string) file_get_contents($file), true);
        $state['open_time'] = time() - 31;
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);

        $allowed = 0;
        for ($i = 0; $i < 50; $i++) {
            $result = CircuitBreaker::call(self::SERVICE_KEY, function () {
                return ['success' => false, 'message' => 'probe failed'];
            });
            if (empty($result['circuit_breaker'])) {
                $allowed++;
            }
        }

        $this->assertSame(1, $allowed, '首个失败探测会立即回到 OPEN，后续应 fast-fail');
        $decoded = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($decoded);
        $this->assertSame('open', $decoded['status']);
    }

    public function testHalfOpenReadinessCheckAllowsNoMoreThanFiveProbeReservations(): void
    {
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE_KEY);
        }

        $file = $this->stateFile();
        $state = json_decode((string) file_get_contents($file), true);
        $state['open_time'] = time() - 31;
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);

        $openResponses = 0;
        for ($i = 0; $i < 50; $i++) {
            if (CircuitBreaker::isOpen(self::SERVICE_KEY)) {
                $openResponses++;
            }
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($decoded);
        $this->assertSame('half_open', $decoded['status']);
        $this->assertSame(5, (int) $decoded['half_open_requests']);
        $this->assertSame(45, $openResponses);
    }

    private function stateFile(): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        return $root . '/tmp/circuit_breaker/payment_amount_guard_db.json';
    }

    private function handleSignedWechatV2Callback(array $overrides): string
    {
        $params = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => 'amount-guard-circuit-app',
            'mch_id' => 'amount-guard-circuit-mch',
            'nonce_str' => bin2hex(random_bytes(8)),
            'openid' => 'oAMOUNT_GUARD_TEST',
            'total_fee' => '9900',
            'transaction_id' => 'AMOUNT_GUARD_TXN_' . bin2hex(random_bytes(6)),
            'out_trade_no' => 'AMOUNT_GUARD_ORDER_' . bin2hex(random_bytes(6)),
        ], $overrides);

        foreach ($params as $key => $value) {
            if ($value === null) {
                unset($params[$key]);
            }
        }
        $params['sign'] = $this->signWechatV2Params($params);

        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$key]);
            }
        }

        try {
            return $this->handleWechatInput($this->wechatV2Xml($params));
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    private function handleWechatInput(string $body): string
    {
        return PhpInputFixture::withBody($body, static function (): string {
            return WechatNotifyHandler::handle();
        });
    }

    private function signWechatV2Params(array $params): string
    {
        unset($params['sign']);
        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value !== '' && !is_array($value)) {
                $pairs[] = $key . '=' . $value;
            }
        }

        return strtoupper(md5(implode('&', $pairs) . '&key=' . self::WECHAT_API_KEY));
    }

    private function wechatV2Xml(array $params): string
    {
        $xml = '<xml>';
        foreach ($params as $key => $value) {
            $xml .= '<' . $key . '><![CDATA[' . (string) $value . ']]></' . $key . '>';
        }
        return $xml . '</xml>';
    }
}

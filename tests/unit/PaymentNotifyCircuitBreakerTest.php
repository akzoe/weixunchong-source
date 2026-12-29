<?php

use PHPUnit\Framework\TestCase;

/**
 * W7-2 PAY-B01 守护：PaymentNotifyController catch 块熔断 off-by-one 回归保护。
 *
 * 修复前的缺陷模式（重构前）：
 *   if (isTemporary && !shouldCircuit) {
 *       recordTemporaryError();         // count: 9 → 10（跨阈值）
 *       return FAIL;                    // ⚠ 已开熔断，仍告诉支付方"请重试"
 *   }
 *
 * 正确模式：先 record，再统一调用 shouldBreak() 判定，跨阈值后必须 SUCCESS 阻止重试。
 *
 * 当前状态（重构后）：熔断逻辑由 core/stability/NotifyCircuitBreaker 统一管理，
 * PaymentNotifyController 通过 circuitBreaker() 工厂方法懒加载注入，
 * 不再内联任何熔断方法。
 */
final class PaymentNotifyCircuitBreakerTest extends TestCase
{
    /** @var string */
    private static $source = '';

    public static function setUpBeforeClass(): void
    {
        $path = __DIR__ . '/../../controllers/PaymentNotifyController.php';
        $content = file_get_contents($path);
        self::assertNotFalse($content, 'PaymentNotifyController.php must exist');
        self::$source = $content;
    }

    public function testCatchBlocksDoNotRecordAndReturnFailInOneBranch(): void
    {
        // 抓取每个 catch (\Throwable $e) { ... } 块，验证里面不存在
        // 「recordTemporaryError() 紧跟着同一 if 内 return FAIL/fail」的旧模式
        $offset = 0;
        $matched = 0;
        while (($pos = strpos(self::$source, 'catch (\\Throwable $e) {', $offset)) !== false) {
            $matched++;
            $blockStart = $pos;
            // 简单括号匹配抽取 catch 块体
            $depth = 0;
            $i = $blockStart;
            $bodyStart = strpos(self::$source, '{', $blockStart);
            $i = $bodyStart;
            $depth = 1;
            $i++;
            while ($i < strlen(self::$source) && $depth > 0) {
                $ch = self::$source[$i];
                if ($ch === '{') { $depth++; }
                elseif ($ch === '}') { $depth--; }
                $i++;
            }
            $body = substr(self::$source, $bodyStart, $i - $bodyStart);
            $offset = $i;

            // 旧 buggy 模式：record 与 return FAIL 落在**同一 if 分支体**内。
            // 新结构（重构后）：$this->circuitBreaker()->recordTemporaryError(...);
            // 检测方式：record 调用后，下一个非空行若为 return FAIL/fail 即触发回归。
            if (preg_match_all('/\\\$this->circuitBreaker\(\)->recordTemporaryError\([^)]+\);\s*\n([^\n]*\n)/', $body, $mm)) {
                foreach ($mm[1] as $nextLine) {
                    $trim = trim($nextLine);
                    $hasBuggy = (bool) preg_match("/^return[^;]*(?:'FAIL'|\"FAIL\"|'fail'|\"fail\")/", $trim);
                    $this->assertFalse(
                        $hasBuggy,
                        "Catch block at offset {$blockStart} 仍然在 record 后立即 return FAIL；" .
                        '熔断 off-by-one 回归。修复方式：先 record，再统一调用 shouldBreak() 判定。'
                    );
                }
            }
        }

        $this->assertGreaterThanOrEqual(
            4,
            $matched,
            '应至少匹配 4 个 catch 块（notifyWechat / notifyAlipay / notifyWechatRefund / notifyAlipayRefund）'
        );
    }

    public function testAlipayRefundNotifyHasTerminalIdempotencyGuard(): void
    {
        $service = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php');
        $method = $this->extractMethodSource('completeFromNotify', $service);

        $this->assertMatchesRegularExpression(
            '/lockStatusById\s*\(\$intent->requestId\(\)\)/',
            $method,
            '共享通知执行路径应通过 Repository 锁定退款单'
        );
        $this->assertMatchesRegularExpression(
            "/in_array\s*\([^;]+\['completed', 'failed'\]/s",
            $method,
            '共享通知执行路径应在 completed/failed 终态上幂等跳过'
        );
        $this->assertMatchesRegularExpression(
            "/markNotifySuccessPendingLocalSync\s*\(/",
            $method,
            '退款成功通知应先写本地同步标记'
        );
        $this->assertMatchesRegularExpression(
            "/markFailed\s*\(/",
            $method,
            '退款失败通知应持久化 failed 终态'
        );
    }

    public function testAlipayRefundNotifyCarriesRefundNoIntoStateSync(): void
    {
        $settlement = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php');
        $method = $this->extractMethodSource('completeRefund', $settlement);

        $this->assertMatchesRegularExpression(
            '/new RefundIntent\(\s*RefundIntent::NOTIFY_COMPLETE,\s*\(int\) \$refund\[\'id\'\],\s*\$refund,\s*\$refundNo,/s',
            $method,
            '共享结算必须把 provider refund no 传入 RefundIntent'
        );
    }

    public function testCircuitBreakerIsIntegrated(): void
    {
        $settlement = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php');
        // 重构后：PaymentNotifyController require_once NotifyCircuitBreaker
        $this->assertMatchesRegularExpression(
            '/require_once.*modules\/NotifyCircuit\/NotifyCircuitBreaker\.php/',
            self::$source,
            'PaymentNotifyController 必须引入 NotifyCircuit 根接口'
        );
        // 支付 scope 留在 controller；退款 scope 由 settlement 按 provider 唯一构造。
        $this->assertMatchesRegularExpression(
            '/SCOPE_WECHAT_PAY\s*=\s*.*wechat_pay/',
            self::$source,
            'SCOPE_WECHAT_PAY 常量必须存在'
        );
        $this->assertMatchesRegularExpression(
            '/SCOPE_ALIPAY_PAY\s*=\s*.*alipay_pay/',
            self::$source,
            'SCOPE_ALIPAY_PAY 常量必须存在'
        );
        $this->assertStringContainsString('$scope = $provider . \'_refund\'', $settlement);
        $this->assertStringContainsString('recordTemporaryFailure($scope)', $settlement);
        $this->assertStringContainsString('shouldBreak($scope)', $settlement);
        // circuitBreaker() 工厂方法存在
        $this->assertMatchesRegularExpression(
            '/private function circuitBreaker\(\): NotifyCircuitBreaker/',
            self::$source,
            'circuitBreaker() 工厂方法必须存在并声明返回 NotifyCircuitBreaker 类型'
        );
        // 旧的内联熔断方法已删除（不得出现 private function shouldCircuitBreak 等）
        $this->assertDoesNotMatchRegularExpression(
            '/private function shouldCircuitBreak/',
            self::$source,
            '旧的内联 shouldCircuitBreak() 不得存在'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/private function recordTemporaryError/',
            self::$source,
            '旧的内联 recordTemporaryError() 不得存在'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/private function readCircuitState/',
            self::$source,
            '旧的内联 readCircuitState() 不得存在'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/private function circuitFile/',
            self::$source,
            '旧的内联 circuitFile() 不得存在'
        );
    }

    private function extractMethodSource(string $methodName, ?string $source = null): string
    {
        $source = $source ?? self::$source;
        $needle = 'function ' . $methodName;
        $methodPos = strpos($source, $needle);
        $this->assertNotFalse($methodPos, "{$methodName} method must exist");

        $bodyStart = strpos($source, '{', (int) $methodPos);
        $this->assertNotFalse($bodyStart, "{$methodName} body must start with brace");

        $depth = 1;
        $i = ((int) $bodyStart) + 1;
        while ($i < strlen($source) && $depth > 0) {
            $ch = $source[$i];
            if ($ch === '{') { $depth++; }
            elseif ($ch === '}') { $depth--; }
            $i++;
        }

        return substr($source, (int) $bodyStart, $i - (int) $bodyStart);
    }
}

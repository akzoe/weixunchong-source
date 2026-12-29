<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RefundNotifyArchitectureContractTest extends TestCase
{
    private string $controllerSource;

    protected function setUp(): void
    {
        $this->controllerSource = (string) file_get_contents(
            APP_ROOT . '/controllers/PaymentNotifyController.php'
        );
    }

    public function testRefundProviderAdaptersAreThinAndDelegateSettlement(): void
    {
        foreach (['notifyWechatRefund', 'notifyAlipayRefund'] as $methodName) {
            $method = $this->extractMethod($methodName);
            $lineCount = substr_count(rtrim($method), "\n") + 1;

            self::assertLessThanOrEqual(35, $lineCount, $methodName . ' must remain a thin provider adapter');
            self::assertStringContainsString('refundNotifySettlement', $method, $methodName);
            foreach ([
                'Database::',
                'RefundExecutionService',
                'validateRefundNotifyContext',
                'circuitBreaker(',
                'recordStopRetryAudit(',
            ] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $method, $methodName);
            }
        }
    }

    public function testControllerLoadsTheSharedSettlementModule(): void
    {
        self::assertStringContainsString(
            "require_once __DIR__ . '/../core/modules/PaymentOperations/RefundNotifySettlement.php';",
            $this->controllerSource
        );
        self::assertMatchesRegularExpression(
            '/protected function refundNotifySettlement\(\): RefundNotifySettlement/',
            $this->controllerSource
        );
    }

    private function extractMethod(string $methodName): string
    {
        $start = strpos($this->controllerSource, 'function ' . $methodName);
        self::assertNotFalse($start, $methodName . ' must exist');
        $bodyStart = strpos($this->controllerSource, '{', (int) $start);
        self::assertNotFalse($bodyStart, $methodName . ' body must exist');

        $depth = 1;
        $cursor = ((int) $bodyStart) + 1;
        while ($cursor < strlen($this->controllerSource) && $depth > 0) {
            if ($this->controllerSource[$cursor] === '{') {
                $depth++;
            } elseif ($this->controllerSource[$cursor] === '}') {
                $depth--;
            }
            $cursor++;
        }

        return substr($this->controllerSource, (int) $start, $cursor - (int) $start);
    }
}

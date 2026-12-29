<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PaymentNotifyControllerRepositoryBoundaryTest extends TestCase
{
    public function testPaymentNotifyControllerDoesNotQueryRefundRequestsDirectly(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/PaymentNotifyController.php');

        self::assertStringContainsString('new RefundNotifySettlement()', $source);
        self::assertStringNotContainsString('RefundRequestRepository', $source);
        self::assertDoesNotMatchRegularExpression('/FROM\s+wx_refund_requests\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/UPDATE\s+wx_refund_requests\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/update\s*\(\s*[\'\"]wx_refund_requests/i', $source);
    }
}

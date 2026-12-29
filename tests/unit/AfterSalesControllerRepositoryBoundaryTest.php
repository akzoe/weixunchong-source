<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AfterSalesControllerRepositoryBoundaryTest extends TestCase
{
    public function testAfterSalesControllerDoesNotQueryOrderVoucherOrRefundTablesDirectly(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/AfterSalesController.php');

        self::assertStringContainsString('new AfterSalesIntake(Database::getInstance())', $source);
        self::assertStringNotContainsString('new OrderRepository(', $source);
        self::assertStringNotContainsString('new VoucherRepository(', $source);
        self::assertStringNotContainsString('new RefundRequestRepository(', $source);
        self::assertDoesNotMatchRegularExpression('/FROM\s+wx_(submitted_info|voucher|refund_requests)\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/UPDATE\s+wx_submitted_info\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/insert\s*\(\s*[\'\"]wx_refund_requests/i', $source);
    }
}

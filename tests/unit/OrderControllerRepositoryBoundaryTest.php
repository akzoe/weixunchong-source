<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class OrderControllerRepositoryBoundaryTest extends TestCase
{
    public function testOrderControllerDoesNotQueryOrderTablesDirectly(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/OrderController.php');

        self::assertStringContainsString('new OrderRepository()', $source);
        self::assertDoesNotMatchRegularExpression('/FROM\s+wx_(submitted_info|voucher)\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/UPDATE\s+wx_submitted_info\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/insert\s*\(\s*[\'\"]wx_(submitted_info|voucher)/i', $source);
        self::assertDoesNotMatchRegularExpression('/update\s*\(\s*[\'\"]wx_submitted_info/i', $source);
    }

    public function testDetailCrossSubjectRedirectUsesRelativeCantVisitPage(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/OrderController.php');

        self::assertStringContainsString("redirect('/app/public/404-cant-visit-others.html')", $source);
        self::assertStringNotContainsString('weixunchong.com', $source);
    }
}

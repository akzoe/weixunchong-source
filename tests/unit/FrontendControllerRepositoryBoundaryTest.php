<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class FrontendControllerRepositoryBoundaryTest extends TestCase
{
    /** @return array<string, array{0:string}> */
    public static function userScopedControllersProvider(): array
    {
        return [
            'account' => ['controllers/AccountController.php'],
            'voucher use' => ['controllers/VoucherUseController.php'],
            'payment notify' => ['controllers/PaymentNotifyController.php'],
        ];
    }

    /** @dataProvider userScopedControllersProvider */
    public function testUserScopedControllersDoNotQueryCoreOrderVoucherRefundTablesDirectly(string $path): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/' . $path);

        self::assertDoesNotMatchRegularExpression('/FROM\s+wx_(submitted_info|voucher|refund_requests)\b/i', $source, $path);
        self::assertDoesNotMatchRegularExpression('/UPDATE\s+wx_(submitted_info|voucher|refund_requests)\b/i', $source, $path);
        self::assertDoesNotMatchRegularExpression('/insert\s*\(\s*[\'\"]wx_(submitted_info|voucher|refund_requests)/i', $source, $path);
        self::assertDoesNotMatchRegularExpression('/update\s*\(\s*[\'\"]wx_(submitted_info|voucher|refund_requests)/i', $source, $path);
    }
}

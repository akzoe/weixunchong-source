<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class VoucherRefundControllerRepositoryBoundaryTest extends TestCase
{
    public function testVoucherRefundControllerDoesNotQueryRefundTablesDirectly(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/VoucherRefundController.php');

        self::assertStringContainsString('new VoucherRepository(', $source);
        self::assertStringContainsString('new RefundRequestRepository(', $source);
        self::assertStringContainsString('VoucherRefundIntake', $source);
        self::assertDoesNotMatchRegularExpression('/FROM\s+wx_(voucher|refund_requests)\b/i', $source);
        self::assertDoesNotMatchRegularExpression('/insert\s*\(\s*[\'\"]wx_refund_requests/i', $source);
        self::assertDoesNotMatchRegularExpression('/update\s*\(\s*[\'\"]wx_refund_requests/i', $source);
        self::assertStringNotContainsString('AccountSubjectWriteGuard', $source);
    }

    public function testBlockingRefundRecordIsAlsoTheUserFacingRecord(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/VoucherRefundController.php');

        self::assertStringContainsString('$blockingRefund = $refundRepo->findBlockingByVoucherId', $source);
        self::assertStringContainsString('if ($blockingRefund !== null) {', $source);
        self::assertStringContainsString('$refundRequest = $blockingRefund;', $source);
        $blockingOffset = strpos($source, '$blockingRefund = $refundRepo->findBlockingByVoucherId');
        $presentedOffset = strpos($source, '$refundRequest = $blockingRefund;');
        self::assertIsInt($blockingOffset);
        self::assertIsInt($presentedOffset);
        self::assertGreaterThan($blockingOffset, $presentedOffset, '阻塞记录读出后必须成为用户可见记录');
    }

    public function testVoucherRefundIntakeLocksAccountBeforeVoucherForUpdate(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/VoucherRefundIntake/VoucherRefundIntake.php');
        self::assertStringContainsString('AccountSubjectWriteGuard', $source);

        $lockPos = strpos($source, 'lockActiveAccount($openid)');
        $voucherPos = strpos($source, 'findByCodeForRefundSubject($voucherCode');
        self::assertIsInt($lockPos, 'submitFullRefund must call lockActiveAccount');
        self::assertIsInt($voucherPos, 'submitFullRefund must load voucher with FOR UPDATE');
        self::assertLessThan($voucherPos, $lockPos, 'account lock must precede voucher FOR UPDATE');
    }
}

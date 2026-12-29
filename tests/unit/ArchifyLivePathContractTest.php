<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * archify HTML/JSON 是本地探索图，不入库；本契约只钉地图对应的 LIVE 接缝在已提交源码里。
 */
final class ArchifyLivePathContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    public function testCheckoutLivePathHasBuyPaymentAndPublicDeliverySeams(): void
    {
        $buyRoutes = (string) file_get_contents(self::ROOT . '/config/routes/buy.php');
        self::assertStringContainsString('/buy', $buyRoutes);

        self::assertFileExists(self::ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php');
        self::assertFileExists(self::ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        self::assertFileExists(self::ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php');

        $delivery = (string) file_get_contents(self::ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php');
        self::assertStringContainsString('function createAwaitingPayment', $delivery);
        self::assertStringContainsString('function confirmVerifiedPaymentIfManaged', $delivery);

        $flow = (string) file_get_contents(self::ROOT . '/docs/flow-business.mmd');
        self::assertStringContainsString('/p/{public_id}', $flow);
        self::assertStringNotContainsString('CheckoutGuard', $flow);
        self::assertStringNotContainsString('CheckoutHandoff', $flow);
        self::assertFileExists(self::ROOT . '/views/pages/delivery/public.php');
        self::assertFileExists(self::ROOT . '/views/pages/delivery/recovered.php');
    }

    public function testRefundLivePathHasIntakeExecutionAndAuditSeams(): void
    {
        self::assertFileExists(self::ROOT . '/core/modules/VoucherRefundIntake/VoucherRefundIntake.php');
        self::assertFileExists(self::ROOT . '/core/modules/AfterSalesIntake/AfterSalesIntake.php');
        self::assertFileExists(self::ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php');
        self::assertFileExists(self::ROOT . '/core/cli/commands/AuditInvariantsCommand.php');

        $audit = (string) file_get_contents(self::ROOT . '/core/cli/commands/AuditInvariantsCommand.php');
        self::assertStringContainsString("protected static \$defaultName = 'audit:invariants'", $audit);

        $flow = (string) file_get_contents(self::ROOT . '/docs/flow-business.mmd');
        self::assertStringContainsString('单笔退款执行', $flow);
        $graph = $this->renderedGraph($flow);
        self::assertStringNotContainsString('AfterSalesIntake', $graph);
        self::assertStringNotContainsString('RefundExecutionService', $graph);
        self::assertStringNotContainsString('audit:invariants', $graph);
    }

    public function testRenderedGraphKeepsCommentRegistrationButRejectsAuditCliNode(): void
    {
        self::assertStringNotContainsString('audit:invariants', $this->renderedGraph('%% 盲区2 AuditInvariantsCommand（audit:invariants）'));
        self::assertStringContainsString('audit:invariants', $this->renderedGraph('        audit["audit:invariants"]'));
    }

    private function renderedGraph(string $flow): string
    {
        return (string) preg_replace('/^[ \t]*%%[^\r\n]*/m', '', $flow);
    }

    public function testHistoricalVoucherPathStaysLabeledUnmanaged(): void
    {
        self::assertFileExists(self::ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php');
        self::assertFileExists(self::ROOT . '/core/modules/Submission/SubmissionService.php');
        self::assertFileExists(self::ROOT . '/core/modules/PublicPoster/PublicPoster.php');
        self::assertFileExists(self::ROOT . '/views/pages/poster/page.php');

        $flow = (string) file_get_contents(self::ROOT . '/docs/flow-business.mmd');
        self::assertStringContainsString('无交付行', $flow);
        self::assertStringContainsString('/page', $flow);
        self::assertStringContainsString('未托管/历史', $flow);
    }

    public function testRuntimeEntrypointsExistForFrontAdminCliAndModules(): void
    {
        self::assertFileExists(self::ROOT . '/index.php');
        self::assertFileExists(self::ROOT . '/admin/index.php');
        self::assertFileExists(self::ROOT . '/bin/console');
        self::assertFileExists(self::ROOT . '/config/routes.php');
        self::assertDirectoryExists(self::ROOT . '/core/modules');
        self::assertDirectoryExists(self::ROOT . '/views');
        self::assertFileExists(self::ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php');
        self::assertFileExists(self::ROOT . '/core/modules/PaymentOperations/AlipayNotifyHandler.php');
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ManagedAfterSalesHttpContractTest extends TestCase
{
    public function testOwnerRouteUsesOnlyOpaqueWorkspaceLocatorAndSubjectBoundModule(): void
    {
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/delivery.php');
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/ManagedAfterSalesController.php');

        self::assertStringContainsString("get('/delivery/aftersales', 'ManagedAfterSales@apply'", $routes);
        self::assertStringContainsString("post('/delivery/aftersales', 'ManagedAfterSales@apply'", $routes);
        self::assertStringContainsString("requireAuthRedirect('/app/user/materials')", $controller);
        self::assertStringContainsString("query('t', '')", $controller);
        self::assertStringContainsString('redeemWorkspaceToken', $controller);
        self::assertStringContainsString('ownerProjection($deliveryId, $versionNumber, (string) $openid)', $controller);
        self::assertStringContainsString('submitForOwner($deliveryId, $versionNumber, (string) $openid, $formValue)', $controller);
        // #479：渲染前属主复核的身份（宠物名+订单尾号+回本单入口）
        self::assertStringContainsString('ownerSubject($deliveryId, $versionNumber, $openid)', $controller);
        self::assertStringContainsString("'subject' => \$subject", $controller);
        self::assertStringContainsString("\$this->pageUrl(\$deliveryId, \$versionNumber) . '&submitted=1'", $controller);
        self::assertStringNotContainsString("query('d',", $controller);
        self::assertStringNotContainsString("query('v',", $controller);
    }

    public function testOwnerPostHasCsrfAndBothTransportAndSubjectRateLimits(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/ManagedAfterSalesController.php');

        self::assertStringContainsString("CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试'", $controller);
        self::assertStringContainsString("rateLimit('managed_aftersales_apply', 5, 3600)", $controller);
        self::assertStringContainsString("RateLimiter::check('managed_aftersales_apply_' . md5((string) \$openid), 5, 3600)", $controller);
        self::assertStringContainsString('return $this->unavailableResponse();', $controller);
        self::assertStringContainsString("return \$this->viewBare('error/404'", $controller);
    }

    public function testOwnerPageCarriesCsrfAndNeverDisplaysOperatorOrPaymentFacts(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/managed-after-sales/apply.php');

        self::assertStringContainsString('CsrfProtection::getHiddenField()', $view);
        self::assertStringNotContainsString('<?= ', $view);
        self::assertStringContainsString('name="request_message"', $view);
        self::assertStringContainsString('data-counter-max="500" data-counter-cap', $view);
        self::assertStringNotContainsString('maxlength="500"', $view);
        self::assertStringContainsString('此操作不会发起退款。', $view);
        self::assertStringContainsString('justSubmitted', $view);
        self::assertStringContainsString('请勿重复提交', $view);
        // #479：属主复核后展示宠物名+订单尾号；返回入口回本单素材而非进行中订单列表
        self::assertStringContainsString('订单尾号', $view);
        self::assertStringContainsString("'backAriaLabel' => '返回本单详情'", $view, '返回入口须回本单素材而非进行中订单列表');
        self::assertStringContainsString("\$subject['pet_name']", $view);
        self::assertStringContainsString("\$subject['order_tail']", $view);
        self::assertStringContainsString("\$subject['order_url']", $view);
        self::assertStringNotContainsString('/app/orders?status=in_use', $view);
        foreach (['admin_note', 'handled_by', 'openid', 'phone', 'payment_intent', 'refund_no', 'download'] as $secret) {
            self::assertStringNotContainsString($secret, $view);
        }
    }

    public function testOwnerAdapterNeverUsesLegacyVoucherOrRefundPaths(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/ManagedAfterSalesController.php');

        foreach (['VoucherRepository', 'RefundRequestRepository', 'AfterSalesIntake', 'PaymentGateway', 'wx_voucher', 'wx_refund_requests'] as $legacy) {
            self::assertStringNotContainsString($legacy, $controller);
        }
    }
}

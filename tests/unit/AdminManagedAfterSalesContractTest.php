<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminManagedAfterSalesContractTest extends TestCase
{
    public function testAdminPageDefinitionExposesOnlySingleCasePostActions(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';

        $page = AdminPageDefinition::resolve('aftersales');
        self::assertSame('素材售后', $page['title']);
        self::assertSame('AdminManagedAfterSalesController', $page['controller']);
        self::assertSame('js/pages/managed-aftersales.js', $page['page_script']);
        self::assertSame([
            ['page' => 'aftersales', 'action_query' => 'claim', 'method' => 'claim', 'require_post' => true],
            ['page' => 'aftersales', 'action_query' => 'complete', 'method' => 'complete', 'require_post' => true],
            ['page' => 'aftersales', 'action_query' => 'unavailable', 'method' => 'unavailable', 'require_post' => true],
            ['page' => 'aftersales', 'action_query' => 'candidate', 'method' => 'candidate', 'require_post' => true],
        ], $page['ajax_actions']);
    }

    public function testAdminActionsUseExistingSecurePostGateAndNoBulkPath(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/AdminManagedAfterSalesController.php');

        self::assertSame(0, substr_count($controller, "validateSecurePost('sec_password')"));
        self::assertSame(0, substr_count($controller, 'RateLimiter::check('));
        self::assertSame(1, substr_count($controller, "guardAdminWriteAction('admin_managed_aftersales_', 20)"));
        self::assertSame(4, substr_count($controller, '$this->guardAction()'));

        $base = (string) file_get_contents(APP_ROOT . '/admin/DashboardController.php');
        self::assertStringContainsString("validateSecurePost('sec_password')", $base);
        self::assertStringContainsString('RateLimiter::check($rateKeyPrefix . $this->adminUsername()', $base);
        self::assertStringContainsString('claimForAdmin((int) ($_POST[\'case_id\'] ?? 0)', $controller);
        self::assertStringContainsString('completeForAdmin(', $controller);
        self::assertStringContainsString('authorizeUnavailableForAdmin(', $controller);
        self::assertStringContainsString('createAdminCandidateVersion(', $controller);
        self::assertStringNotContainsString('bulk', strtolower($controller));
        self::assertStringNotContainsString('VoucherRepository', $controller);
        self::assertStringNotContainsString('RefundRequestRepository', $controller);
        self::assertStringContainsString("'funds_effect' => '未发生退款或支付渠道调用'", $controller);
        self::assertStringContainsString("filter_var(\$_GET['p'] ?? 1, FILTER_VALIDATE_INT", $controller);
        self::assertStringContainsString("listForAdmin(\$status, (int) \$page)", $controller);
    }

    public function testAdminPageSeparatesUserReplyFromPrivateNoteAndOmitsSensitiveFields(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/managed-aftersales/index.php');
        $script = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/managed-aftersales.js');

        self::assertStringContainsString('给用户的回复', $view);
        self::assertStringContainsString('内部备注（可选）', $view);
        self::assertStringContainsString('data-managed-aftersales-action="claim"', $view);
        self::assertStringContainsString('data-managed-aftersales-action="complete"', $view);
        self::assertStringContainsString('data-managed-aftersales-action="candidate"', $view);
        self::assertStringContainsString('data-delivery-id', $view);
        self::assertStringContainsString('安排生成替代版本', $view);
        foreach (['handled_by', 'openid', 'phone', 'payment_intent', 'refund_no'] as $secret) {
            self::assertStringNotContainsString($secret, $view);
        }
        self::assertStringContainsString("pending.action === 'unavailable'", $script);
        self::assertStringContainsString("classList.toggle('weui-btn_warn', unavailable)", $script);
        self::assertStringContainsString("classList.toggle('weui-btn_primary', !unavailable)", $script);
        self::assertStringContainsString("pending.action === 'candidate'", $script);
        self::assertStringContainsString('replacement_note', $script);
        self::assertStringContainsString("!reply.trim()", $script);
        self::assertStringContainsString("completionPolicy: 'reload-fallback'", $script);
        self::assertStringContainsString('aria-describedby="managedAfterSalesModalDesc managedAfterSalesError"', $view);
        self::assertStringContainsString('id="managedAfterSalesError"', $view);
        self::assertStringContainsString(' hidden inert', $view);
        self::assertStringNotContainsString('id="managedAfterSalesError" class="admin-alert admin-alert--danger" role="alert" hidden', $view);
        self::assertStringContainsString("removeAttribute('role')", $script);
        self::assertStringContainsString("include __DIR__ . '/../components/pagination.php'", $view);
    }
}

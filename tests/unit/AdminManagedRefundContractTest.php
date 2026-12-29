<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminManagedRefundContractTest extends TestCase
{
    public function testManagedRefundWorkbenchOnlyOffersSecureSingleRefundActions(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';
        $page = AdminPageDefinition::resolve('managed-refunds');
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/ManagedRefundController.php');
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/managed-refunds/index.php');
        $script = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/managed-refunds.js');

        self::assertSame('素材退款', $page['title']);
        self::assertSame([
            ['page' => 'managed-refunds', 'action_query' => 'approve', 'method' => 'approve', 'require_post' => true],
            ['page' => 'managed-refunds', 'action_query' => 'verify', 'method' => 'verify', 'require_post' => true],
            ['page' => 'managed-refunds', 'action_query' => 'retry_closure', 'method' => 'retryClosure', 'require_post' => true],
        ], $page['ajax_actions']);
        self::assertSame(0, substr_count($controller, "validateSecurePost('sec_password')"));
        self::assertStringContainsString("guardAdminWriteAction('admin_managed_refunds_', 10)", $controller);

        $base = (string) file_get_contents(APP_ROOT . '/admin/DashboardController.php');
        self::assertStringContainsString("validateSecurePost('sec_password')", $base);
        self::assertStringContainsString('RateLimiter::check($rateKeyPrefix . $this->adminUsername()', $base);
        self::assertStringContainsString('approveAuthorizedCase((int) ($_POST[\'case_id\'] ?? 0)', $controller);
        self::assertStringNotContainsString('amount', strtolower($controller));
        self::assertStringNotContainsString('bulk', strtolower($controller));
        self::assertStringContainsString("(string) (\$_GET['status'] ?? 'pending_approval')", $controller);
        self::assertStringContainsString("'pending_approval' => '待审核'", $view);
        self::assertStringContainsString("'approved' => '已批准待提交'", $view);
        self::assertStringContainsString("'retry_pending' => '等待自动重试'", $view);
        self::assertStringContainsString('退款处理中', $view);
        self::assertStringContainsString("'reconciliation_required' => '渠道结果待核对'", $view);
        self::assertStringContainsString("'failed_review' => '待人工复核'", $view);
        self::assertStringContainsString("!empty(\$refund['can_approve'])", $view);
        self::assertStringContainsString('data-managed-refund-id', $view);
        self::assertStringContainsString("body.append('refund_id', pending.refundId)", $script);
        self::assertStringContainsString('仅补关闭素材', $view);
        self::assertStringContainsString('查证微信退款', $view);
        self::assertStringContainsString('<dialog id="managedRefundModal"', $view);
        self::assertStringContainsString('确认并提交全额退款', $view);
        self::assertStringContainsString('停止自动重试，等待人工核对', $view);
        self::assertStringContainsString('id="managedRefundReviewSummary"', $view);
        self::assertStringContainsString('id="managedRefundAmount"', $view);
        self::assertStringContainsString('data-order-tail', $view);
        self::assertStringContainsString('if (submitting || !pending || !pending.identityReady) return;', $script);
        self::assertStringContainsString("managedRefundConfirm').disabled = !identityReady", $script);
        self::assertStringNotContainsString('provider_transaction_id', $view);
        self::assertStringNotContainsString('decision_note', $view);
    }
}

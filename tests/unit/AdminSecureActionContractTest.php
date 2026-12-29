<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminSecureActionContractTest extends TestCase
{
    public function testDeepInteractionInterfaceHasProductionAndTestAdapters(): void
    {
        $module = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        self::assertStringContainsString('class ProductionFetchAdapter', $module);
        self::assertStringContainsString('class ControlledTestAdapter', $module);
        self::assertStringContainsString('class SecureAdminAction', $module);
        foreach (['csrf', 'ticket', 'aria-busy', 'disabled', 'parseJsonOrFallback', 'shouldRefreshAuth', 'restoreFocus', 'refresh', 'DEFAULT_TIMEOUT_MS', 'AbortController', 'timed-out', 'refresh-required', 'fundsOutcomeRequiresStateRefresh', 'runRecoveryHook', 'onSensitiveClear', 'onAuthError', 'onFieldError'] as $capability) {
            self::assertStringContainsString($capability, $module, $capability);
        }
        self::assertStringContainsString('window.AdminSecureActions', $module);
    }

    public function testAllRiskPagesUseSecureActionInterfaceInsteadOfFetch(): void
    {
        foreach (['orders.js', 'refund.js', 'system.js'] as $file) {
            $source = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/' . $file);
            self::assertStringContainsString('AdminSecureActions', $source, $file);
            self::assertDoesNotMatchRegularExpression('/\bfetch\s*\(/', $source, $file);
            self::assertStringNotContainsString('withDashboardTicket', $source, $file);
            self::assertStringNotContainsString('parseJsonOrFallback', $source, $file);
            self::assertStringNotContainsString('shouldRefreshAuth', $source, $file);
        }
    }

    public function testConfirmationOutcomeAndCompletionPoliciesAreOneDeepInterface(): void
    {
        $module = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        foreach (['AdminActionConfirmation', 'AdminActionOutcome', 'update-row', 'remove-from-queue', 'advance-next', 'refresh-summary', 'reload-fallback'] as $contract) {
            self::assertStringContainsString($contract, $module, $contract);
        }
        foreach (['outcome', 'next_state', 'audit_ref', 'recommended_next_action'] as $receipt) {
            self::assertStringContainsString($receipt, $module, $receipt);
        }
        self::assertStringContainsString('renderPersistentReceipt', $module);
        self::assertStringContainsString("getElementById('adminActionReceipt')", $module);
    }

    public function testOrderAndRefundPagesOwnPersistentActionReceipts(): void
    {
        foreach (['orders', 'refund'] as $page) {
            $view = (string) file_get_contents(APP_ROOT . '/admin/views/' . $page . '/index.php');
            self::assertStringContainsString('id="adminActionReceipt"', $view, $page);
            self::assertStringContainsString('aria-live="polite"', $view, $page);
        }
        $orders = (string) file_get_contents(APP_ROOT . '/admin/views/orders/index.php');
        $refunds = (string) file_get_contents(APP_ROOT . '/admin/views/refund/index.php');
        self::assertStringContainsString('id="orderActionReceipt"', $orders);
        self::assertStringContainsString('id="reviewActionReceipt"', $refunds);
    }

    public function testRiskPageAdaptersDeclareActionsInsteadOfOwningReloadPolicy(): void
    {
        foreach (['orders.js', 'refund.js', 'system.js'] as $file) {
            $source = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/' . $file);
            self::assertStringContainsString('completionPolicy', $source, $file);
            self::assertStringNotContainsString('setTimeout(() => location.reload()', $source, $file);
        }
    }

    public function testDirectRefundRemovesOnlyTrueTerminalRows(): void
    {
        $orders = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/orders.js');
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/orders/index.php');
        $guidance = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/RefundOutcomeGuidance.php');

        self::assertStringContainsString("result.outcome === 'completed' && result.next_state === terminalState", $orders);
        self::assertStringContainsString("? 'advance-next'", $orders);
        self::assertStringContainsString('advanceNext: () => removeOrderPresentations(id)', $orders);
        self::assertStringContainsString(": '';", $orders);
        self::assertStringNotContainsString(": 'reload-fallback'", $orders);
        self::assertStringNotContainsString("type === 'refund' ? 'update-row'", $orders);
        self::assertStringContainsString("\$terminal ? 'completed' : 'processing'", $guidance);
        foreach (['deferred', 'manual-review'] as $outcome) {
            self::assertStringContainsString("'outcome' => '{$outcome}'", $guidance, $outcome);
        }
        self::assertStringContainsString('document.contains(this.previousFocus)', $orders);
        self::assertStringContainsString("document.getElementById('ordersResultSummary')", $orders);
        self::assertStringContainsString('id="ordersResultSummary" role="status" tabindex="-1"', $view);
    }

    public function testRiskControllersReturnDomainSpecificOutcomeReceipts(): void
    {
        $sources = [
            'OrderController.php' => APP_ROOT . '/core/modules/PaymentOperations/AdminDirectRefund.php',
            'RefundController.php' => APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php',
            'SystemController.php' => APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php',
        ];
        foreach ($sources as $file => $path) {
            $source = (string) file_get_contents($path);
            foreach (['outcome', 'next_state', 'audit_ref', 'funds_effect', 'recommended_next_action'] as $field) {
                self::assertStringContainsString("'{$field}'", $source, $file . ':' . $field);
            }
        }
    }

    public function testPersistentReceiptUsesExplicitFundsEffectForEveryRiskAction(): void
    {
        $module = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        $refunds = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php');

        self::assertStringContainsString('this.funds_effect = data.funds_effect', $module);
        self::assertStringContainsString('data.funds_effect = outcome.funds_effect', $module);
        self::assertStringContainsString('var moneyState = displayFundsEffect(data.funds_effect) ||', $module);
        self::assertStringContainsString('withReviewOutcome', $refunds);
        self::assertStringContainsString("'funds_effect'", $refunds);
    }

    public function testRiskEntryValidationErrorsExplainHowToRecover(): void
    {
        $orders = (string) file_get_contents(APP_ROOT . '/admin/controllers/OrderController.php');
        $refunds = (string) file_get_contents(APP_ROOT . '/admin/controllers/RefundController.php');

        self::assertGreaterThanOrEqual(2, substr_count($orders, '缺少订单编号，请返回订单列表后重试'));
        self::assertStringNotContainsString("'message' => 'Missing parameters'", $orders);
        self::assertStringContainsString('请求缺少退款单或操作类型，请刷新列表后重新选择', $refunds);
        self::assertStringNotContainsString("'message' => '参数错误'", $refunds);
    }

    public function testLayoutLoadsSecureModuleBeforePageAdapters(): void
    {
        $footer = (string) file_get_contents(APP_ROOT . '/admin/views/layout/footer.php');
        self::assertStringContainsString('admin/assets/js/secure-actions.js', $footer);
        self::assertLessThan(strpos($footer, 'foreach (($pageJs'), strpos($footer, 'secure-actions.js'));
    }
}

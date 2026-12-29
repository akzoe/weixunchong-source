<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCollection/AdminCollectionWorkbench.php';
require_once APP_ROOT . '/tests/unit/support/AdminCollectionWorkbenchFakeDatabase.php';

final class AdminWeuiIssueRegressionTest extends TestCase
{
    public function testLoginExplainsTicketFailureAndAssociatesPersistentErrors(): void
    {
        $entry = (string) file_get_contents(APP_ROOT . '/admin/index.php');
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/auth/notice.php');
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/login.js');

        self::assertStringContainsString("\$_SESSION['admin_login_error']", $entry);
        self::assertStringContainsString('后台登录票据无效或已失效', $entry);
        self::assertStringContainsString('id="adminLoginError"', $view);
        self::assertStringContainsString('id="adminLoginErrorTitle"', $view);
        self::assertStringContainsString('<h2 id="adminLoginErrorTitle">登录未完成</h2>', $view);
        self::assertStringContainsString('aria-live="assertive"', $view);
        self::assertStringContainsString('aria-atomic="true"', $view);
        self::assertStringContainsString('role="alert"', $view);
        self::assertStringContainsString('aria-describedby="adminLoginError"', $view);
        self::assertStringContainsString('aria-invalid="true"', $view);
        self::assertStringContainsString('/app/admin/assets/js/login.js', $view);
        self::assertStringContainsString("setAttribute('aria-busy', 'true')", $js);
        self::assertStringContainsString("getAttribute('aria-busy') === 'true'", $js);
        self::assertStringContainsString('event.preventDefault()', $js);
        self::assertStringContainsString('button.disabled = true', $js);
    }

    public function testOrderAndRefundStatusFiltersUseConstrainedSelectsInsteadOfOversizedTabBars(): void
    {
        $orders = (string) file_get_contents(APP_ROOT . '/admin/views/orders/index.php');
        $refund = (string) file_get_contents(APP_ROOT . '/admin/views/refund/index.php');

        foreach ([$orders, $refund] as $view) {
            self::assertStringNotContainsString('weui-navbar', $view);
            self::assertStringContainsString('name="status"', $view);
            self::assertStringContainsString('weui-select', $view);
            self::assertStringNotContainsString("weui-cell_select<?= \$filterErrors !== [] ? ' weui-cell_warn' : '' ?>", $view);
            self::assertStringNotContainsString("weui-cell<?= \$filterErrors !== [] ? ' weui-cell_warn' : '' ?>", $view);
        }
    }

    public function testCollectionValidationMovesFocusToTheFirstInvalidField(): void
    {
        $orders = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/orders.js');
        $refund = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/refund.js');

        foreach ([$orders, $refund] as $js) {
            self::assertStringContainsString("querySelector('[aria-invalid=\"true\"]')", $js);
            self::assertStringContainsString("focus({ preventScroll: true })", $js);
            self::assertStringContainsString("scrollIntoView({ block: 'center' })", $js);
        }
    }

    public function testLoginAndEntryErrorExplainARecoveryPath(): void
    {
        $notice = (string) file_get_contents(APP_ROOT . '/admin/views/auth/notice.php');
        $error = (string) file_get_contents(APP_ROOT . '/admin/views/auth/error.php');

        self::assertStringContainsString('请核对账号，再输入密码', $notice);
        self::assertStringContainsString('<?php if ($loginInvalidCredentials): ?>', $notice);
        self::assertStringContainsString('重新进入后台', $error);
    }

    public function testRefundDialogKeepsErrorsInsideTheModalAndExposesOnlyTheCurrentDecision(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/refund/index.php');
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/refund.js');

        self::assertStringContainsString('id="reviewError"', $view);
        self::assertStringContainsString('aria-describedby="reviewError"', $view);
        self::assertStringNotContainsString('id="rejectNextBtn"', $view);
        self::assertStringNotContainsString('id="approveNextBtn"', $view);
        self::assertStringContainsString("id = 'reviewNextBtn'", $js);
        self::assertStringContainsString('showReviewError', $js);
        self::assertStringContainsString('syncFocusedNavigation', $js);
        self::assertStringContainsString('focusFocusedRecord(selectedIndex >= 0 ? selectedIndex : 0, false', $js);
        self::assertStringContainsString("const fundsSensitive = mode === 'approve' || mode === 'retry'", $js);
        self::assertStringContainsString("confirmBtn.classList.toggle('weui-btn_warn', fundsSensitive)", $js);
        self::assertStringContainsString("nextBtn.className = fundsSensitive", $js);
    }

    public function testNativeAdminDialogUnhidesWeuiDialogShell(): void
    {
        $css = (string) file_get_contents(APP_ROOT . '/assets/css/common.css');

        self::assertMatchesRegularExpression(
            '/\\.admin-page dialog \\.weui-dialog\\{[^}]*opacity:1;[^}]*visibility:visible;/',
            $css,
            'weuix .weui-dialog 默认 opacity:0/visibility:hidden，HTML5 dialog 打开时必须在 common.css 解开'
        );
        self::assertMatchesRegularExpression(
            '/\\.admin-page dialog \\.weui-dialog__btn_primary\\{color:var\\(--common-FG-BRAND\\);\\}/',
            $css,
            'dialog 确认钮须使用可读深绿字，避免白底白字或浅绿字'
        );
    }

    public function testContradictoryRefundRangesAreValidationErrorsInsteadOfEmptyResults(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->refunds([
            'date_from' => '2026-07-23',
            'date_to' => '2026-07-01',
            'amount_min' => '200',
            'amount_max' => '100',
        ], 25);
        $model = $collection['filter'];

        self::assertSame('invalid', $collection['state']);
        self::assertArrayHasKey('date_range', $model['errors']);
        self::assertArrayHasKey('amount_range', $model['errors']);
        self::assertStringContainsString('筛选条件有误', $model['context_label']);
        self::assertSame([], $db->reads);
    }

    public function testOrdersRejectContradictoryRangesAndExposePersistentActionErrors(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'date_from' => '2026-07-23',
            'date_to' => '2026-07-01',
            'amount_min' => '200',
            'amount_max' => '100',
        ], 20);
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/orders/index.php');
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/orders.js');

        self::assertSame('invalid', $collection['state']);
        self::assertArrayHasKey('date_range', $collection['filter']['errors']);
        self::assertArrayHasKey('amount_range', $collection['filter']['errors']);
        self::assertSame([], $db->reads);
        self::assertStringContainsString('id="ordersFilterErrors"', $view);
        self::assertStringContainsString('aria-label="<?= htmlspecialchars($action[\'label\'] . \'：\' . $payload[\'code\']', $view);
        self::assertStringContainsString('id="orderActionError"', $view);
        self::assertStringContainsString('aria-describedby="orderActionError"', $view);
        self::assertStringContainsString("setOrderActionError('请输入二级密码后再继续。')", $js);
        self::assertStringContainsString("secInput.setAttribute('aria-invalid', 'true')", $js);
    }

    public function testSystemWorkspaceKeepsResultsVisibleAndActionsBoundToTheirRequests(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/system.js');
        $css = (string) file_get_contents(APP_ROOT . '/assets/css/common.css');

        self::assertStringContainsString('id="compensationDetails"', $view);
        self::assertStringNotContainsString('id="compensationDetails" class="admin-table-wrap"', $view);
        self::assertStringContainsString('admin-filter--system', $view);
        self::assertStringContainsString('.admin-filter--system.weui-navbar{grid-template-columns:repeat(4,minmax(0,1fr))}', $css);
        self::assertStringContainsString('.admin-compensation-grids.weui-grids', $css);
        self::assertStringContainsString('统计尚未加载。', $view);
        self::assertStringContainsString('尚未执行资金动作。', $view);
        self::assertStringContainsString('aria-live="assertive" aria-atomic="true"', $view);
        self::assertStringContainsString('请检查网络后重新刷新退款统计', $js);
        self::assertStringContainsString('请检查网络后重新刷新日志', $js);
        self::assertStringContainsString("list.className = 'admin-list'", $js);
        self::assertStringContainsString('createResultCards', $js);
        self::assertStringContainsString('renderLogResults', $js);
        self::assertStringNotContainsString('createMobileResultList', $js);
        self::assertStringNotContainsString("wrap.className = 'admin-table-wrap'", $js);
        self::assertStringContainsString("trigger: trigger", $js);
        self::assertStringContainsString("error.setAttribute('role', 'alert')", $js);
        self::assertStringContainsString("input.setAttribute('aria-describedby', errorId)", $js);
        self::assertStringContainsString("container.setAttribute('aria-busy', 'true')", $js);
        self::assertStringContainsString("scopeContainer.textContent = '正在刷新资金补偿范围…'", $js);
        self::assertStringContainsString("statsFeedback.textContent = '正在刷新退款统计…'", $js);
        self::assertStringContainsString("scopeContainer.setAttribute('aria-busy', 'false')", $js);
        self::assertStringContainsString('latestCompensationScope', $js);
        self::assertStringContainsString('本批次将处理', $js);
        self::assertStringContainsString('索引检查失败', $view);
        self::assertSame(2, substr_count($js, "notify('已取消安全确认', 'info')"));
        self::assertStringNotContainsString("setResult(logsFeedback, false, '已取消安全确认')", $js);
    }

    public function testHomeActionsAndShortcutHelpMatchReachableOutcomes(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';

        $home = (string) file_get_contents(APP_ROOT . '/admin/views/home/index.php');
        $health = (string) file_get_contents(APP_ROOT . '/admin/views/components/health-signals.php');
        $interactions = (string) file_get_contents(APP_ROOT . '/admin/assets/js/interactions.js');

        self::assertStringContainsString('>查找订单</a>', $home);
        self::assertStringContainsString('href="?page=orders', $home);
        self::assertStringContainsString("\$signal['severity'] === 'normal'", $health);
        self::assertStringContainsString('showCancel: false', $interactions);
        self::assertStringNotContainsString('聚焦搜索框', AdminPageDefinition::shortcutHelpJson('home'));
        self::assertStringContainsString('聚焦搜索框', AdminPageDefinition::shortcutHelpJson('orders'));
    }

    public function testNormalHealthSignalsRenderAsTextWhileActionableSignalsRemainLinks(): void
    {
        $healthSignals = [
            'healthy' => [
                'name' => '正常信号',
                'severity' => 'normal',
                'value' => '0 条',
                'updated_at' => '2026-07-23 10:00:00',
                'next_step' => '无需处理',
                'route' => '?page=system&task=healthy',
            ],
            'warning' => [
                'name' => '告警信号',
                'severity' => 'warning',
                'value' => '2 条',
                'updated_at' => '2026-07-23 10:00:00',
                'next_step' => '立即检查',
                'route' => '?page=system&task=warning',
            ],
            'danger' => [
                'name' => '危险信号',
                'severity' => 'danger',
                'value' => '51 条',
                'updated_at' => '2026-07-23 10:00:00',
                'next_step' => '立即处置',
                'route' => '?page=system&task=danger',
            ],
            'unknown' => [
                'name' => '采集信号',
                'severity' => 'unknown',
                'value' => '未采集',
                'updated_at' => '未采集',
                'next_step' => '检查采集',
                'route' => '?page=system&task=unknown',
            ],
        ];

        ob_start();
        try {
            require APP_ROOT . '/admin/views/components/health-signals.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('<span>无需处理</span>', $html);
        self::assertStringContainsString('admin-badge--success">正常</span>', $html);
        self::assertStringContainsString('admin-badge--warning">警告</span>', $html);
        self::assertStringContainsString('admin-badge--danger">危险</span>', $html);
        self::assertStringContainsString('admin-badge--info">未采集</span>', $html);
        foreach (['normal', 'warning', 'danger', 'unknown'] as $rawSeverity) {
            self::assertStringNotContainsString('>' . $rawSeverity . '</span>', $html);
        }
        self::assertStringNotContainsString('href="?page=system&amp;task=healthy"', $html);
        self::assertStringContainsString('<a class="admin-health-action" href="?page=system&amp;task=warning">立即检查</a>', $html);
    }

    public function testAdminDetailsAndHealthActionsExposeAccessibleStateAndTouchTargets(): void
    {
        $css = (string) file_get_contents(APP_ROOT . '/assets/css/common.css');
        $login = (string) file_get_contents(APP_ROOT . '/admin/views/auth/notice.php');

        self::assertStringContainsString('summary::after{content:"›"', $css);
        self::assertStringContainsString('.admin-more-filters[open] summary::after,.admin-health-details[open] summary::after{transform:rotate(90deg)}', $css);
        self::assertStringContainsString('.admin-health-action{display:inline-flex;min-width:44px;min-height:44px;', $css);
        self::assertStringContainsString('.admin-health-action:focus-visible{outline:2px solid var(--weui-INFO);outline-offset:2px;}', $css);
        self::assertStringContainsString('.admin-login .admin-field--stack.weui-cell{display:block;padding:12px 0;}', $css);
        self::assertStringContainsString('.admin-login .admin-field--stack+.admin-field--stack{margin-top:12px;}', $css);
        self::assertStringContainsString('class="admin-field admin-field--stack weui-cell', $login);
    }
}

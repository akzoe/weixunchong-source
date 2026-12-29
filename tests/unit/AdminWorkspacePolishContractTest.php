<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminWorkspacePolishContractTest extends TestCase
{
    public function testShellExposesStableTaskContext(): void
    {
        $header = (string) file_get_contents(APP_ROOT . '/admin/views/layout/header.php');
        self::assertStringContainsString('id="adminTaskContext"', $header);
        self::assertStringContainsString("task_context", $header);
    }

    public function testHomeRendersOneTaskQueueWithoutDuplicateKpiOrTodoInterfaces(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/home/index.php');
        self::assertStringContainsString('aria-labelledby="todayWorkTitle"', $view);
        self::assertStringContainsString("\$viewData['tasks']", $view);
        self::assertStringContainsString('data-primary-task', $view);
        self::assertStringNotContainsString('aria-label="今日核心指标"', $view);
        self::assertStringNotContainsString('aria-label="待办"', $view);
        self::assertStringContainsString('核心健康信号', $view);
        self::assertStringContainsString("\$viewData['health_signals']", $view);
        self::assertStringContainsString("components/health-signals.php", $view);
        self::assertSame(1, substr_count($view, '今日确认购买额（未扣退款）'));
    }

    public function testHomeKeepsTechnicalHealthOutsideThePrimaryWorkQueue(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/home/index.php');
        $primaryStart = strpos($view, '<section class="admin-panel weui-panel" aria-labelledby="todayWorkTitle">');
        self::assertNotFalse($primaryStart);
        $primaryEnd = strpos($view, '</section>', (int) $primaryStart);
        self::assertNotFalse($primaryEnd);
        $primary = substr($view, (int) $primaryStart, (int) $primaryEnd - (int) $primaryStart);

        self::assertStringNotContainsString('核心健康信号', $primary);
        self::assertStringNotContainsString('components/health-signals.php', $primary);
        self::assertStringContainsString('<details class="admin-health-details">', $view);
        self::assertStringContainsString('<summary>运行健康</summary>', $view);
        self::assertGreaterThan((int) $primaryEnd, strpos($view, 'components/health-signals.php'));
    }

    public function testCollectionAdaptersHaveSemanticLabelsAndRecoveryPaths(): void
    {
        $cases = [
            'orders' => ['返回全部订单', 'ordersStatus', '订单状态'],
            'refund' => ['查看全部退款', 'refundStatus', '退款状态'],
        ];
        foreach ($cases as $page => [$recovery, $statusId, $statusLabel]) {
            $view = (string) file_get_contents(APP_ROOT . '/admin/views/' . $page . '/index.php');
            self::assertStringContainsString($recovery, $view);
            self::assertStringContainsString('role="status"', $view);
            self::assertStringContainsString('for="' . $statusId . '">' . $statusLabel, $view);
            self::assertStringContainsString('id="' . $statusId . '" class="admin-input weui-select" name="status"', $view);
            self::assertStringContainsString('class="admin-list"', $view);
            self::assertStringContainsString('weui-form-preview decision-inspector', $view);
            self::assertStringNotContainsString('admin-table-wrap', $view);
        }
    }

    public function testOrdersLeadWithSearchAndCurrentTaskWithoutDuplicateSummaryCards(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/orders/index.php');
        $search = strpos($view, 'role="search"');
        $currentTask = strpos($view, '<?= htmlspecialchars($currentTask) ?>');
        $statusFilter = strpos($view, 'id="ordersStatus"');

        self::assertNotFalse($search);
        self::assertNotFalse($currentTask);
        self::assertNotFalse($statusFilter);
        self::assertLessThan($currentTask, $search);
        self::assertLessThan($currentTask, $statusFilter);
        self::assertStringNotContainsString('aria-label="订单摘要"', $view);
        self::assertStringNotContainsString('class="admin-metrics"', $view);
    }

    public function testRefundsLeadWithSearchAndCurrentTaskWithoutDuplicateSummaryCards(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/refund/index.php');
        $search = strpos($view, 'role="search"');
        $currentTask = strpos($view, '<?= htmlspecialchars($currentTask) ?>');
        $statusFilter = strpos($view, 'id="refundStatus"');

        self::assertNotFalse($search);
        self::assertNotFalse($currentTask);
        self::assertNotFalse($statusFilter);
        self::assertLessThan($currentTask, $search);
        self::assertLessThan($currentTask, $statusFilter);
        self::assertStringNotContainsString('aria-label="退款摘要"', $view);
        self::assertStringNotContainsString('class="admin-metrics"', $view);
    }

    public function testPageIdentityUsesTaskLanguageWithoutFrontHero(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';
        $pages = AdminPageDefinition::all();
        self::assertSame(['今日工作', '订单', '退款审核', '素材售后', '素材退款', '运维'], array_column($pages, 'title'));
        self::assertSame(['今日工作', '订单', '退款审核', '素材售后', '素材退款', '运维'], array_column($pages, 'nav_label'));

        $views = implode("\n", array_map(static function (string $path): string {
            return (string) file_get_contents($path);
        }, glob(APP_ROOT . '/admin/views/*/*.php') ?: []));
        self::assertStringNotContainsString('home-hero', $views);
        self::assertStringNotContainsString('hero-card', $views);
    }

    public function testLoginAndCollectionsKeepOneConciseTaskMessage(): void
    {
        $login = (string) file_get_contents(APP_ROOT . '/admin/views/auth/notice.php');
        $loginJs = (string) file_get_contents(APP_ROOT . '/admin/assets/js/login.js');
        self::assertStringContainsString("\$pageTitle = '微寻宠后台';", $login);
        self::assertStringContainsString("\$pageSubtitle = '管理员登录';", $login);
        self::assertStringContainsString('>登录后台</button>', $login);
        self::assertStringContainsString("button.appendChild(document.createTextNode(' 正在进入…'))", $loginJs);

        foreach (['orders', 'refund'] as $page) {
            $view = (string) file_get_contents(APP_ROOT . '/admin/views/' . $page . '/index.php');
            self::assertSame(1, substr_count($view, 'admin-task-bar'));
            self::assertSame(1, substr_count($view, '<?= htmlspecialchars($currentTask) ?>'));
            self::assertStringNotContainsString('当前任务：', $view);
        }
    }

    public function testOperationsOverviewUsesOnlyActionableSummary(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');
        self::assertStringContainsString("AdminHealthInterface::collect(\$this->db)->summary()", $controller);
        self::assertStringContainsString('当前没有需要处理的运行异常', $view);
        self::assertStringContainsString('返回异常概览', $view);
        self::assertStringNotContainsString('返回运维总览', $view);
    }

    public function testSelectedAdminCandidatesUseOneSharedTaskAndStatusModel(): void
    {
        $home = (string) file_get_contents(APP_ROOT . '/admin/views/home/index.php');
        self::assertStringContainsString('<h2 id="todayWorkTitle">今日工作</h2>', $home);
        self::assertStringContainsString('id="todayWorkStatus" class="admin-muted admin-task-bar" role="status"', $home);
        self::assertSame(1, substr_count($home, 'data-primary-task'));
        self::assertStringNotContainsString('admin-alert', $home);

        $system = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');
        $systemController = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        self::assertStringContainsString('id="operationsTasks"', $system);
        self::assertStringContainsString('data-primary-task data-action="load-refund-stats"', $system);
        self::assertStringContainsString('data-primary-task data-action="load-logs"', $system);
        self::assertStringContainsString("\$primaryHealthKey = array_key_first(\$healthSignals);", $system);
        self::assertStringNotContainsString('<div data-primary-task>', $system);
        self::assertStringNotContainsString('<dl class="admin-dl" data-primary-task>', $system);
        self::assertStringContainsString("\$task === 'runtime' ? ' data-primary-task' : ''", $system);

        $healthSignals = (string) file_get_contents(APP_ROOT . '/admin/views/components/health-signals.php');
        self::assertStringContainsString("\$signalKey === \$primaryHealthKey ? ' data-primary-task' : ''", $healthSignals);
        self::assertStringContainsString('id="operationsStatus" class="admin-muted admin-task-bar" role="status"', $system);
        self::assertStringContainsString('先刷新统计，确认资金补偿范围。', $systemController);
        self::assertStringContainsString('输入二级密码后查看脱敏日志。', $systemController);
    }

    public function testGovernedCssKeepsFocusTouchResponsiveAndNoDarkMode(): void
    {
        $css = (string) file_get_contents(APP_ROOT . '/assets/css/common.css');
        self::assertStringContainsString(':focus-visible', $css);
        self::assertStringContainsString('min-height:44px', str_replace(' ', '', $css));
        self::assertStringContainsString('@media(max-width:', str_replace(' ', '', $css));
        self::assertStringNotContainsString('prefers-color-scheme: dark', $css);
        self::assertLessThanOrEqual(500, substr_count($css, "\n") + 1);
    }

    public function testNoTemplateSlopOrForbiddenRuntimePatterns(): void
    {
        $views = implode("\n", array_map(static function (string $path): string { return (string) file_get_contents($path); }, [
            APP_ROOT . '/admin/views/orders/index.php', APP_ROOT . '/admin/views/refund/index.php', APP_ROOT . '/admin/views/system/index.php',
        ]));
        self::assertDoesNotMatchRegularExpression('/[🚀✨🎉🔥]/u', $views);
        self::assertStringNotContainsString('gradient', strtolower($views));
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=|<style\b|<script(?![^>]*\bsrc=)/i', $views);
    }
}

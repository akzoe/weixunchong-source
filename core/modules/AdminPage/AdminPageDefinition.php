<?php

/**
 * Admin 页面定义 module：页面身份、装配、导航与快捷键的唯一权威 interface。
 * 领域业务规则仍留在各 controller implementation。
 */
final class AdminPageDefinition
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        return [
            'home' => self::page('home', '今日工作', '先处理待办，再查看运行健康', 10, 'h', 'DashboardHomeController', 'HomeController.php', 'request', null, false, []),
            'orders' => self::page('orders', '订单', '查找订单、核验交付或处理单笔退款', 20, 'o', 'AdminOrderController', 'OrderController.php', 'none', 'js/pages/orders.js', true, [
                ['page' => 'orders', 'action_query' => 'refund', 'method' => 'refund', 'require_post' => true],
                ['page' => 'orders', 'action_query' => 'verify', 'method' => 'verify', 'require_post' => true],
            ]),
            'refund' => self::page('refund', '退款审核', '逐条核对证据，批准、拒绝或重试退款', 30, 'r', 'RefundController', 'RefundController.php', 'none', 'js/pages/refund.js', true, [
                ['page' => 'refund_review', 'action_query' => null, 'method' => 'review', 'require_post' => true],
            ]),
            'aftersales' => self::page('aftersales', '素材售后', '逐条接单、回复并完成用户人工诉求', 35, 'a', 'AdminManagedAfterSalesController', 'AdminManagedAfterSalesController.php', 'none', 'js/pages/managed-aftersales.js', true, [
                ['page' => 'aftersales', 'action_query' => 'claim', 'method' => 'claim', 'require_post' => true],
                ['page' => 'aftersales', 'action_query' => 'complete', 'method' => 'complete', 'require_post' => true],
                ['page' => 'aftersales', 'action_query' => 'unavailable', 'method' => 'unavailable', 'require_post' => true],
                ['page' => 'aftersales', 'action_query' => 'candidate', 'method' => 'candidate', 'require_post' => true],
            ]),
            'managed-refunds' => self::page('managed-refunds', '素材退款', '逐条审批无法交付的素材退款', 36, 'm', 'ManagedRefundController', 'ManagedRefundController.php', 'none', 'js/pages/managed-refunds.js', true, [
                ['page' => 'managed-refunds', 'action_query' => 'approve', 'method' => 'approve', 'require_post' => true],
                ['page' => 'managed-refunds', 'action_query' => 'verify', 'method' => 'verify', 'require_post' => true],
                ['page' => 'managed-refunds', 'action_query' => 'retry_closure', 'method' => 'retryClosure', 'require_post' => true],
            ]),
            'system' => self::page('system', '运维', '查看异常、资金补偿、审计和运行诊断', 40, 's', 'SystemController', 'SystemController.php', 'config', 'js/pages/system.js', false, [], [
                'executeRefund' => ['method' => 'executeRefund', 'require_post' => true],
                'getRefundStats' => ['method' => 'getRefundStats', 'require_post' => true],
                'viewLogs' => ['method' => 'viewLogs', 'require_post' => true],
            ]),
        ];
    }

    public static function defaultKey(): string
    {
        return 'home';
    }

    /** @return array<string,mixed> */
    public static function resolve(string $key): array
    {
        $pages = self::all();
        return $pages[$key] ?? $pages[self::defaultKey()];
    }

    /** @return array<int,array<string,mixed>> */
    public static function navigation(): array
    {
        $pages = array_values(self::all());
        usort($pages, static function (array $left, array $right): int {
            return $left['nav_order'] <=> $right['nav_order'];
        });
        return $pages;
    }

    public static function shortcutHelpJson(string $pageKey): string
    {
        $help = [];
        foreach (self::navigation() as $page) {
            $help[] = ['g ' . $page['shortcut'], $page['title']];
        }
        if (!empty(self::resolve($pageKey)['supports_search'])) {
            $help[] = ['/', '聚焦搜索框'];
        }
        $help[] = ['Esc', '关闭对话框'];
        $help[] = ['?', '显示此帮助'];
        return (string) json_encode($help, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> */
    public static function routerConfig(): array
    {
        $layout = [];
        $ajax = [];
        $systemActions = [];
        foreach (self::all() as $key => $page) {
            $layout[$key] = [
                'controller' => $page['controller'],
                'controller_file' => $page['controller_file'],
                'method' => $page['method'],
                'controller_type' => $page['constructor'],
                'page_script' => $page['page_script'],
            ];
            foreach ($page['ajax_actions'] as $action) {
                $ajax[] = array_merge($action, [
                    'controller' => $page['controller'],
                    'controller_file' => $page['controller_file'],
                    'controller_type' => $page['constructor'],
                ]);
            }
            if (!empty($page['system_actions'])) {
                $systemActions = $page['system_actions'];
            }
        }
        return [
            'ajax' => $ajax,
            'system_actions' => $systemActions,
            'layout' => $layout,
            'default_layout' => self::defaultKey(),
        ];
    }

    /** @return array<string,mixed> */
    private static function page(
        string $key,
        string $title,
        string $taskContext,
        int $navOrder,
        string $shortcut,
        string $controller,
        string $controllerFile,
        string $constructor,
        ?string $pageScript,
        bool $supportsSearch,
        array $ajaxActions,
        array $systemActions = []
    ): array {
        return [
            'key' => $key,
            'title' => $title,
            'nav_label' => $title,
            'task_context' => $taskContext,
            'nav_order' => $navOrder,
            'shortcut' => $shortcut,
            'controller' => $controller,
            'controller_file' => $controllerFile,
            'method' => 'index',
            'constructor' => $constructor,
            'view' => 'views/' . $key . '/index.php',
            'page_script' => $pageScript,
            'supports_search' => $supportsSearch,
            'ajax_actions' => $ajaxActions,
            'system_actions' => $systemActions,
        ];
    }
}

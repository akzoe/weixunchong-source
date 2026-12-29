<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminPageDefinitionContractTest extends TestCase
{
    public function testOneInterfaceOwnsPageAssemblyAndNavigationFacts(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';

        $pages = AdminPageDefinition::all();
        self::assertSame(['home', 'orders', 'refund', 'aftersales', 'managed-refunds', 'system'], array_keys($pages));

        foreach ($pages as $key => $page) {
            foreach (['key', 'title', 'nav_label', 'task_context', 'nav_order', 'shortcut', 'controller', 'controller_file', 'method', 'constructor', 'page_script', 'ajax_actions'] as $field) {
                self::assertArrayHasKey($field, $page, $key . ' missing ' . $field);
            }
            self::assertSame($key, $page['key']);
            self::assertFileExists(APP_ROOT . '/admin/controllers/' . $page['controller_file']);
            if ($page['page_script'] !== null) {
                self::assertFileExists(APP_ROOT . '/admin/assets/' . $page['page_script']);
            }
        }

        self::assertSame('home', AdminPageDefinition::defaultKey());
        self::assertSame($pages['orders'], AdminPageDefinition::resolve('orders'));
        self::assertSame($pages['home'], AdminPageDefinition::resolve('unknown'));
    }

    /** navigation() 是 sidebar 直接消费的公共 API：顺序与内容都必须稳定。 */
    public function testNavigationIsSortedByNavOrderAsOnePageList(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';

        $nav = AdminPageDefinition::navigation();
        self::assertSame(
            ['home', 'orders', 'refund', 'aftersales', 'managed-refunds', 'system'],
            array_column($nav, 'key'),
            '导航必须按 nav_order 升序返回全部页面'
        );
        self::assertSame([10, 20, 30, 35, 36, 40], array_column($nav, 'nav_order'));
    }

    /** shortcutHelpJson 是快捷键帮助浮层的 JSON 数据源：每项必须是 [键位, 文案]。 */
    public function testShortcutHelpJsonPairsShortcutWithTitle(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';

        self::assertSame(
            [
                ['g h', '今日工作'],
                ['g o', '订单'],
                ['g r', '退款审核'],
                ['g a', '素材售后'],
                ['g m', '素材退款'],
                ['g s', '运维'],
                ['/', '聚焦搜索框'],
                ['Esc', '关闭对话框'],
                ['?', '显示此帮助'],
            ],
            json_decode(AdminPageDefinition::shortcutHelpJson('orders'), true),
            '可搜索页面必须包含 6 个 g 键跳转 + / + Esc + ?'
        );

        self::assertSame(
            [
                ['g h', '今日工作'],
                ['g o', '订单'],
                ['g r', '退款审核'],
                ['g a', '素材售后'],
                ['g m', '素材退款'],
                ['g s', '运维'],
                ['Esc', '关闭对话框'],
                ['?', '显示此帮助'],
            ],
            json_decode(AdminPageDefinition::shortcutHelpJson('home'), true),
            '不支持搜索的页面不得包含 / 键项'
        );
    }

    public function testRouterLayoutAndAjaxAdaptersAreDerivedFromDefinitions(): void
    {
        require_once APP_ROOT . '/core/modules/AdminPage/AdminPageDefinition.php';

        $router = AdminPageDefinition::routerConfig();
        self::assertSame(AdminPageDefinition::defaultKey(), $router['default_layout']);
        self::assertSame('AdminOrderController', $router['layout']['orders']['controller']);
        self::assertSame('OrderController.php', $router['layout']['orders']['controller_file']);

        $actions = array_column($router['ajax'], 'action_query');
        self::assertContains('refund', $actions);
        self::assertContains('verify', $actions);
        self::assertContains(null, $actions);
        self::assertTrue($router['system_actions']['executeRefund']['require_post']);
    }

    public function testConsumersDoNotMaintainParallelPageMaps(): void
    {
        $header = (string) file_get_contents(APP_ROOT . '/admin/views/layout/header.php');
        $sidebar = (string) file_get_contents(APP_ROOT . '/admin/views/layout/sidebar.php');
        $router = (string) file_get_contents(APP_ROOT . '/admin/AdminRouter.php');
        $interactions = (string) file_get_contents(APP_ROOT . '/admin/assets/js/interactions.js');
        $harness = (string) file_get_contents(APP_ROOT . '/tests/unit/InteractionValidityContractTest.php');

        self::assertStringContainsString('AdminPageDefinition::resolve', $header);
        self::assertStringContainsString('AdminPageDefinition::navigation', $sidebar);
        self::assertStringNotContainsString('$dashboardPageTitleMap', $header);
        self::assertStringNotContainsString(chr(36) . 'navItems = [', $sidebar);
        self::assertStringNotContainsString('static $fileMap', $router);
        self::assertStringNotContainsString("var map = { h: 'home'", $interactions);
        self::assertStringNotContainsString('$fileMap = [', $harness);
    }
}

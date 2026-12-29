<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 用户中心原生 WeUI 结构契约。
 *
 * 账户页原生 WeUI panel/media-box + 投影驱动下一步、订单详情素材 timeline + 总进度条，
 * 复用冻结 weui.css / weuix.css 组件，并禁止在 common.css 保留账户专属设计定义。
 */
final class AccountCenterDesignContractTest extends TestCase
{
    protected function setUp(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
    }

    private static function view(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    private static function compactCss(): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css');
        return preg_replace('/\s+/', '', $css) ?? $css;
    }

    /**
     * @param array<string,mixed> $projection
     * @param array<string,mixed>|null $deletion
     * @param array<string,string> $identity
     */
    private static function renderAccount(
        array $projection,
        bool $projectionUnavailable = false,
        ?array $deletion = null,
        array $identity = [],
        ?array $menus = null
    ): string
    {
        $primaryAction = $projection['primary_action'];
        $hasPendingTask = $projectionUnavailable || (int) ($projection['summary']['todo_total'] ?? 0) > 0;

        $page = [
            'identity' => array_merge(['username' => '测试用户', 'avatar_url' => '', 'description' => '当前登录的微信账号'], $identity),
            'csrf_token' => 'test-csrf-token',
            'projection_unavailable' => $projectionUnavailable,
            'has_pending_task' => $hasPendingTask,
            'primary_action_class' => $hasPendingTask
                ? 'flow-primary-action weui-btn weui-btn_primary'
                : 'flow-primary-action weui-btn weui-btn_default',
            'primary_action' => [
                'label' => $primaryAction['label'],
                'url' => $primaryAction['url'],
                'description' => $primaryAction['description'],
            ],
            'order_grids_title' => '我的订单',
            'order_grids' => [
                ['id' => 'account-orders-all', 'href' => '/app/orders?status=all', 'title' => '全部', 'icon' => 'icon icon-81 f-black'],
                ['id' => 'account-orders-todo', 'href' => '/app/orders?status=todo', 'title' => '待处理', 'icon' => 'icon icon-51 f-black'],
                ['id' => 'account-orders-in-use', 'href' => '/app/orders?status=in_use', 'title' => '进行中', 'icon' => 'icon icon-21 f-black'],
                ['id' => 'account-orders-finished', 'href' => '/app/orders?status=finished', 'title' => '已完成', 'icon' => 'icon icon-71 f-black'],
            ],
            'menus' => $menus ?? [
                [
                    'id' => 'account-menu-records',
                    'title' => '服务',
                    'collapsed' => false,
                    'summary' => '',
                    'description' => '',
                    'meta' => '',
                    'items' => [
                        [
                            'kind' => 'link',
                            'id' => 'account-materials-entry',
                            'href' => '/app/user/materials',
                            'title' => '素材',
                            'description' => '',
                            'meta' => '',
                        ],
                    ],
                ],
                [
                    'id' => 'account-menu-support',
                    'title' => '帮助与支持',
                    'collapsed' => false,
                    'summary' => '',
                    'description' => '',
                    'meta' => '',
                    'items' => [
                        [
                            'kind' => 'disclosure',
                            'id' => 'account-contact-us',
                            'title' => '联系我们',
                            'description' => '',
                            'meta' => '',
                            'items' => [
                                [
                                    'kind' => 'copy',
                                    'id' => '',
                                    'value' => 'wxc_support_2026',
                                    'title' => '客服微信',
                                    'description' => '',
                                    'meta' => '',
                                ],
                                [
                                    'kind' => 'link',
                                    'id' => '',
                                    'href' => 'mailto:support@example.invalid',
                                    'title' => '客服邮箱',
                                    'description' => '',
                                    'meta' => '',
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'account-menu-information',
                    'title' => '协议与合规',
                    'collapsed' => true,
                    'summary' => '',
                    'description' => '',
                    'meta' => '',
                    'items' => [
                        ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/agreement.html', 'title' => '用户服务协议', 'description' => '', 'meta' => ''],
                        ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/privacy.html', 'title' => '隐私政策', 'description' => '', 'meta' => ''],
                        ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/value-added-service-agreement.html', 'title' => '寻+服务协议', 'description' => '', 'meta' => ''],
                        ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/collection-list.html', 'title' => '个人信息收集与保护', 'description' => '', 'meta' => ''],
                    ],
                ],
            ],
            'admin_dashboard_url' => '',
            'tracking_pixel_url' => '/app/track.php?page=account-settings&t=1',
        ];
        if ($deletion !== null) {
            $page['deletion'] = $deletion;
        }

        return View::renderPartial('pages/account/settings', [
            'adminDashboardUrl' => '',
            'accountProjectionPage' => $page,
        ]);
    }

    public function testAccountSettingsLeavesPresentationDecisionsToAccountPageRoot(): void
    {
        $view = self::view('views/pages/account/settings.php');
        $controller = self::view('controllers/AccountController.php');
        $projection = self::view('core/modules/AccountPage/AccountPageProjection.php');

        foreach (['filter_var(', 'strpos(', '$defaultPrimaryAction', '$supportItems', '$entries', "['type']", 'CsrfProtection::getToken()', 'time()'] as $decision) {
            self::assertStringNotContainsString($decision, $view, '账户模板不得继续承担展示模型决策：' . $decision);
        }
        self::assertStringContainsString('$accountProjectionPage = AccountPageProjection::build(', $controller);
        self::assertStringNotContainsString('private function buildSettingsPage', $controller);
        self::assertStringContainsString("'menus' => self::buildAccountMenus()", $projection);
        self::assertStringContainsString("'order_grids' => self::buildOrderGrids()", $projection);
        self::assertStringContainsString("'items' => \$serviceItems", $projection);
        self::assertStringContainsString("'items' => \$supportItems", $projection);
        self::assertStringContainsString("'collapsed' => false", $projection);
        self::assertStringContainsString("'collapsed' => true", $projection);
    }

    public function testControllerPresentationRejectsExternalPrimaryActionUrl(): void
    {
        $page = AccountPageProjection::build(['username' => '', 'avatar_url' => ''], [
            'summary' => ['service_total' => 0],
            'primary_action' => [
                'label' => '',
                'url' => 'https://attacker.invalid/phish',
                'description' => '',
            ],
        ], false, '', [
            'state' => 'unavailable',
            'facts' => [],
            'message' => '测试环境暂不可用',
            'fix_url' => '/app/user',
            'fix_label' => '刷新账户状态',
        ], 1);

        self::assertSame('微寻宠用户', $page['identity']['username']);
        self::assertSame('制作寻宠启事', $page['primary_action']['label']);
        self::assertSame('/app/', $page['primary_action']['url']);
        self::assertSame('当前没有待处理的订单或凭证。', $page['primary_action']['description']);
        self::assertSame('account-menu-records', $page['menus'][0]['id']);
        self::assertSame('素材', $page['menus'][0]['items'][0]['title']);
        self::assertSame('/app/user/materials', $page['menus'][0]['items'][0]['href']);
        self::assertSame('我的订单', $page['order_grids_title']);
        self::assertCount(4, $page['order_grids']);
        self::assertSame('全部', $page['order_grids'][0]['title']);
        self::assertSame('/app/orders?status=all', $page['order_grids'][0]['href']);
        self::assertSame(['icon icon-81 f-black', 'icon icon-51 f-black', 'icon icon-21 f-black', 'icon icon-71 f-black'], array_column($page['order_grids'], 'icon'));
        self::assertFalse($page['has_pending_task']);
    }

    public function testAccountSettingsUsesTrackedRuntimeWeuiFamilies(): void
    {
        $view = self::view('views/pages/account/settings.php');
        $weui = self::view('assets/weui/css/weui.css');
        $weuix = self::view('assets/weui/css/weuix.css');

        foreach (['.weui-panel{', '.weui-cell_access{', '.weui-media-box_appmsg{', '.weui-cells_checkbox ', '.weui-btn_primary{'] as $runtimeSelector) {
            self::assertStringContainsString($runtimeSelector, $weui, 'tracked weui.css must define ' . $runtimeSelector);
        }
        foreach (['.bg-green{', '.f-white {', '.f-green {', '.bg-white{', '.weui-avatar-circle img{'] as $utilitySelector) {
            self::assertStringContainsString($utilitySelector, $weuix, 'tracked weuix.css must define ' . $utilitySelector);
        }
        self::assertStringContainsString('.weui-header {', $weuix, 'tracked weuix.css must define the base9 header family');
        // 2026-11-21 前端重构：顶栏收编为 page-header 组件，视图只声明参数。
        // 契约拆成两段：①视图委派组件且参数正确；②组件渲染出白顶栏 + 真实导航 + 深色标题。
        self::assertStringContainsString("View::component('page-header'", $view, '账户页顶栏须复用 page-header 组件');
        self::assertStringContainsString("'class' => 'account-header'", $view, '账户页须使用 account-header 变体');
        self::assertStringContainsString("'backAriaLabel' => '返回首页'", $view, 'base9 header 须提供真实页面导航语义');
        self::assertStringContainsString("'title' => '我的'", $view, '账户标题须为「我的」');
        $accountHeader = View::component('page-header', [
            'class' => 'account-header',
            'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
            'title' => '我的',
        ]);
        self::assertStringContainsString('class="weui-header bg-white account-header"', $accountHeader, '账户页须使用白顶栏');
        self::assertStringContainsString('<nav class="weui-header-left" aria-label="页面导航"><a class="f-black" href="/app/" aria-label="返回首页">首页</a></nav>', $accountHeader, 'base9 header 须提供真实页面导航语义');
        self::assertStringContainsString('<h1 class="weui-header-title f-black">我的</h1>', $accountHeader, '账户标题须在白顶栏使用深色字');
        self::assertStringContainsString('data-od-id="account-section-identity" class="weui-cells"', $view, '身份区须与下方列表同为 cells 分组');
        self::assertStringContainsString('class="weui-avatar-circle"', $view, '身份头像须使用 WeUI 圆形头像');
        self::assertStringContainsString('class="weui-grids"', $view, '我的订单须拆成 WeUI 金刚');
        self::assertStringContainsString('class="weui-grid__icon"', $view, '金刚须带图标容器');
        self::assertStringContainsString('<span class="<?= View::e($grid[\'icon\']) ?>"></span>', $view, '金刚须用 WeUI+ icon icon-N');
        self::assertStringNotContainsString('weui-grid__icon" aria-hidden="true"><span class="flow-icon">', $view, '金刚不得用字母方块顶 WeUI 图标');
        self::assertStringNotContainsString('weui-grid__icon" aria-hidden="true"><i class=', $view, '金刚图标须用 base10 span.icon，不用 weui-icon_* msg 字');
        self::assertStringContainsString('class="weui-grid__label"', $view, '金刚须带文字标签');
        self::assertStringContainsString("<?php if (!empty(\$accountProjectionPage['has_pending_task'])): ?>", $view, '待办区块须按投影条件渲染');
        self::assertStringContainsString('class="weui-msg account-task-panel"', $view, 'WeUI msg demo 须承载唯一主任务');
        self::assertStringContainsString('class="weui-msg__text-area"', $view, 'WeUI msg 文本区须承载任务说明');
        self::assertStringContainsString('class="weui-msg__opr-area"', $view, 'WeUI msg 操作区须承载唯一主行动');
        self::assertStringContainsString('class="weui-btn-area"', $view, 'WeUI button area 须承载唯一主行动');
        self::assertStringContainsString('class="<?= View::e($accountProjectionPage[\'primary_action_class\']) ?>"', $view, '控制器须按待办真实性决定主次按钮');
        self::assertStringContainsString('weui-media-box weui-media-box_appmsg', $view, 'base14 appmsg 须承载身份');
        self::assertStringContainsString('class="weui-cell weui-cell_access account-menu-item"', $view, 'base14 access cell 须承载服务与信息入口');
        self::assertStringContainsString('weui-cells weui-cells_checkbox account-delete-confirm', $view, 'form1 checkbox 须承载注销知情确认');
        self::assertStringContainsString('weui-cells weui-cells_form', $view, 'form2 form/warn cell 须承载投影错误与注销预检状态');
        self::assertStringContainsString('class="weui-media-box__thumb"', $view);
        self::assertStringContainsString('class="weui-avatar-circle bg-green f-white"', $view);
    }

    /** @return array<string,array{string,string,string}> */
    public static function primaryActionProvider(): array
    {
        return [
            'pending pay' => ['继续支付', '/app/orders?status=todo', '有订单等待付款，完成支付后继续寻宠服务。'],
            'pending use' => ['填写寻宠凭证', '/app/orders?status=pending_use', '有凭证等待填写，补全信息后生成寻宠素材。'],
            'aftersales' => ['查看售后与退款', '/app/orders?status=aftersales', '售后或退款有新进展，请先查看处理状态。'],
            'empty' => ['制作寻宠启事', '/app/', '当前没有待处理的订单或凭证。'],
        ];
    }

    /** @dataProvider primaryActionProvider */
    public function testAccountSettingsUsesProjectionPrimaryAction(string $label, string $url, string $description): void
    {
        $html = self::renderAccount([
            'primary_action' => [
                'label' => $label,
                'url' => $url,
                'description' => $description,
                'priority' => 10,
            ],
            'summary' => [
                'orders_total' => 1,
                'pending_vouchers' => 0,
                'refund_total' => 0,
                'todo_total' => $label === '制作寻宠启事' ? 0 : 1,
                'service_total' => 1,
            ],
        ]);

        if ($label === '制作寻宠启事') {
            self::assertSame(0, substr_count($html, 'data-od-id="account-primary-action"'), '无待办时不渲染主行动');
            self::assertStringNotContainsString('account-next-action-title', $html, '无待办时不渲染待办标题');
            self::assertStringNotContainsString('当前没有待处理事项', $html, '无待办时不渲染空状态大块');
            return;
        }

        self::assertSame(1, substr_count($html, 'data-od-id="account-primary-action"'), '首屏只能有一个正文主行动');
        self::assertStringContainsString('<h2 id="account-next-action-title" class="weui-msg__title">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</h2>', $html);
        self::assertStringContainsString('<div class="weui-msg__opr-area">', $html);
        self::assertStringContainsString('data-od-id="account-primary-action" class="flow-primary-action weui-btn weui-btn_primary" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"><span class="account-action-title">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span></a>', $html);
        self::assertStringContainsString(htmlspecialchars($description, ENT_QUOTES, 'UTF-8'), $html);
        self::assertStringNotContainsString('weui-badge', $html, '主任务不应使用制造焦虑的待办徽标');
    }

    public function testUnavailableProjectionUsesRefreshAsTheOnlyPrimaryRecovery(): void
    {
        $html = self::renderAccount([
            'primary_action' => [
                'label' => '刷新账户记录',
                'url' => '/app/user',
                'description' => '账户记录暂时无法加载，请刷新后重试。',
                'priority' => 100,
            ],
            'summary' => [],
        ], true);

        self::assertSame(1, substr_count($html, 'data-od-id="account-primary-action"'));
        self::assertStringContainsString('href="/app/user"', $html);
        self::assertStringContainsString('<h2 id="account-next-action-title" class="weui-msg__title">刷新账户记录</h2>', $html);
        self::assertStringContainsString('<p class="weui-msg__desc account-action-description" role="alert">账户记录暂时无法加载，请刷新后重试。</p>', $html);
        self::assertStringContainsString('<span class="account-action-title">刷新账户记录</span>', $html);
        self::assertStringNotContainsString('或进入“订单与凭证”核对', $html, '投影失败不得给出第二条竞争恢复建议');
        self::assertStringNotContainsString('>制作寻宠启事</a>', $html);
    }

    public function testDeletionRetentionFactIsDisclosedOnceWithoutFooterDuplication(): void
    {
        $fact = '交易记录会依法保留用于核对';
        $html = self::renderAccount([
            'primary_action' => [
                'label' => '制作寻宠启事',
                'url' => '/app/',
                'description' => '购买工具包，填写信息并生成寻宠素材。',
            ],
            'summary' => [],
        ], false, [
            'state' => 'ready',
            'facts' => [$fact],
            'message' => '',
            'fix_url' => '',
            'fix_label' => '',
        ]);
        $view = self::view('views/pages/account/settings.php');

        self::assertSame(1, substr_count($html, $fact), '控制器证实的保留事实只披露一次');
        self::assertStringNotContainsString($fact, $view, '模板不得硬编码或推断数据保留事实');
        self::assertStringNotContainsString('历史订单、凭证与售后记录会保留', $view, '旧的未证实保留声明不得回潮');
    }

    public function testAccountSettingsCollapsesDuplicateOrderTodoEntrypoints(): void
    {
        $html = self::renderAccount([
            'primary_action' => [
                'label' => '继续支付',
                'url' => '/app/orders?status=todo',
                'description' => '有订单等待付款，完成支付后继续寻宠服务。',
                'priority' => 100,
            ],
            'summary' => [
                'orders_total' => 3,
                'pending_vouchers' => 1,
                'refund_total' => 1,
                'todo_total' => 2,
                'service_total' => 4,
            ],
        ]);

        self::assertStringContainsString('>服务</h2>', $html);
        self::assertStringNotContainsString('data-od-id="account-records-entry"', $html);
        self::assertStringNotContainsString('>订单</p>', $html);
        self::assertStringContainsString('>我的订单</h2>', $html);
        self::assertStringContainsString('class="weui-grids"', $html);
        self::assertStringContainsString('data-od-id="account-orders-all"', $html);
        self::assertStringContainsString('data-od-id="account-orders-todo"', $html);
        self::assertStringContainsString('data-od-id="account-orders-in-use"', $html);
        self::assertStringContainsString('data-od-id="account-orders-finished"', $html);
        self::assertStringContainsString('>素材</p>', $html);
        self::assertStringContainsString('>帮助与支持</h2>', $html);
        self::assertStringContainsString('>协议与合规</span>', $html);
        self::assertStringNotContainsString('<details class="account-disclosure">', $html, '收口须用原生 details，不用 account-disclosure 设计层');
        self::assertStringContainsString('data-od-id="account-contact-us"', $html);
        self::assertStringContainsString('>联系我们</span>', $html);
        $securityHaystack = substr($html, (int) strpos($html, 'data-od-id="account-security"'));
        self::assertStringContainsString('class="account-logout-form" action="/app/user/logout"', $securityHaystack, '退出登录须在账户与安全组内');
        self::assertStringContainsString('data-od-id="account-security" class="weui-cells" aria-labelledby="account-security-title"', $html);
        self::assertStringNotContainsString('class="u-danger-panel"', $html, '注销收起时应是白底红字行，不是粉条');
        self::assertStringContainsString('>账户与安全</h2>', $html);
        self::assertSame(1, substr_count($html, '>退出登录</button>'), '账户区只保留一个退出命令');
        self::assertStringContainsString('注销账户', $html);
        self::assertStringNotContainsString('退出登录只会结束当前登录', $html);
        self::assertStringNotContainsString('account-logout-help', $html);
        self::assertStringNotContainsString('weui-badge', $html, '数量使用安静的尾部文字，不使用视觉徽标');
        self::assertSame(4, substr_count($html, 'class="weui-grid"'), '我的订单须拆成四个金刚');
        self::assertStringContainsString('class="icon icon-81 f-black"', $html);
        self::assertStringContainsString('class="icon icon-51 f-black"', $html);
        self::assertStringContainsString('class="icon icon-21 f-black"', $html);
        self::assertStringContainsString('class="icon icon-71 f-black"', $html);
        self::assertStringNotContainsString('订单与凭证', $html);
        self::assertStringNotContainsString('我的订单与凭证', $html);
        self::assertStringNotContainsString('我的记录', $html);
        self::assertStringNotContainsString('账户状态摘要', $html);
        self::assertStringNotContainsString('flow-account-summary', $html);
        self::assertStringNotContainsString('flow-account-grid', $html);
        self::assertStringNotContainsString('处理待办事项', $html);
        self::assertSame(0, preg_match_all('/href="\/app\/orders"/', $html), '订单入口只走带 status 的金刚');
        self::assertSame(2, substr_count($html, 'href="/app/orders?status=todo"'), 'todo 来自主行动和待处理金刚');
    }

    public function testAccountSettingsKeepsMobileFirstTaskOrderAndSingleRecordsEntry(): void
    {
        $html = self::renderAccount([
            'primary_action' => [
                'label' => '填写寻宠凭证',
                'url' => '/app/orders?status=pending_use',
                'description' => '有凭证等待填写，补全信息后生成寻宠素材。',
            ],
            'summary' => ['service_total' => 108, 'todo_total' => 1],
        ], false, null, [
            'username' => '这是一位昵称很长但在三百九十像素视口仍应完整换行的测试用户',
            'avatar_url' => '',
        ]);

        $identity = strpos($html, 'data-od-id="account-section-identity"');
        $next = strpos($html, 'data-od-id="account-section-next"');
        $grids = strpos($html, 'data-od-id="account-order-grids"');
        $records = strpos($html, 'data-od-id="account-menu-records"');
        $support = strpos($html, 'data-od-id="account-menu-support"');
        $privacy = strpos($html, 'data-od-id="account-menu-information"');
        $security = strpos($html, 'data-od-id="account-security"');

        foreach ([$identity, $next, $grids, $records, $support, $privacy, $security] as $position) {
            self::assertIsInt($position);
        }
        self::assertTrue($identity < $next && $next < $grids && $grids < $records && $records < $support && $support < $privacy && $privacy < $security, '390px 单列 DOM 须遵循身份→待办→订单金刚→服务→支持→协议→账号/安全');
        self::assertSame(0, substr_count($html, 'data-od-id="account-records-entry"'), '订单不再是单行入口');
        self::assertStringContainsString('class="weui-media-box__title flow-wrap"><span class="wrap">这是一位昵称很长', $html, '长昵称须使用可换行共享原语');
        self::assertStringContainsString('class="weui-avatar-circle bg-green f-white"', $html, '无头像须稳定回退到圆形文字头像');
        self::assertSame(4, substr_count($html, 'class="weui-grid"'), '订单金刚须保持四个');
    }

    public function testStatusMenuItemIsHonestNonInteractiveContent(): void
    {
        $html = self::renderAccount([
            'primary_action' => [
                'label' => '制作寻宠启事',
                'url' => '/app/',
                'description' => '购买工具包，填写信息并生成寻宠素材。',
            ],
            'summary' => [],
        ], false, null, [], [[
            'id' => 'account-menu-support',
            'title' => '帮助与支持',
            'collapsed' => false,
            'summary' => '',
            'description' => '',
            'meta' => '',
            'items' => [[
                'kind' => 'status',
                'id' => 'account-support-unavailable',
                'title' => '客服暂不可用',
                'description' => '当前未配置客服联系方式，请稍后再试。',
                'meta' => '',
            ]],
        ]]);

        self::assertStringContainsString('data-od-id="account-support-unavailable" class="weui-cell account-menu-item" data-item-kind="status"', $html);
        self::assertStringContainsString('>客服暂不可用</p>', $html);
        self::assertStringContainsString('>当前未配置客服联系方式，请稍后再试。</p>', $html);
        self::assertStringNotContainsString('<a data-od-id="account-support-unavailable"', $html, '无客服配置状态不得伪装成导航');
    }

    public function testSupportCommandsExposeVisibleRecoveryWithoutNavigationSemantics(): void
    {
        $html = self::renderAccount([
            'primary_action' => [
                'label' => '制作寻宠启事',
                'url' => '/app/',
                'description' => '购买工具包，填写信息并生成寻宠素材。',
            ],
            'summary' => [],
        ]);

        self::assertStringContainsString('<button type="button" class="weui-btn weui-btn_mini weui-btn_plain-primary flow-top-action account-copy-action" data-action="copy-wechat" data-wechat="wxc_support_2026"><span data-busy-label>复制</span></button>', $html);
        self::assertStringContainsString('<p class="weui-media-box__desc flow-wrap" data-copy-value>wxc_support_2026</p>', $html, '复制失败后完整微信号仍须可见且可选择');
        self::assertStringNotContainsString('href="#account-menu-service-title" role="button"', $html, '复制命令不得伪装成导航链接');
        self::assertStringNotContainsString('weui-cell_access account-menu-item account-copy-action', $html, '复制命令不得带导航箭头语义');
        self::assertStringContainsString('href="mailto:support@example.invalid"', $html);
        self::assertStringContainsString('>客服邮箱</p>', $html);
    }

    public function testDeletionPresentationFailsClosedAcrossAllProjectionStates(): void
    {
        $projection = [
            'primary_action' => [
                'label' => '制作寻宠启事',
                'url' => '/app/',
                'description' => '购买工具包，填写信息并生成寻宠素材。',
            ],
            'summary' => [],
        ];
        $ready = self::renderAccount($projection, false, [
            'state' => 'ready',
            'facts' => ['头像和昵称会删除', '交易记录会保留用于核对'],
            'message' => '',
            'fix_url' => '',
            'fix_label' => '',
        ]);
        self::assertStringContainsString('id="delete-section-body" data-account-deletion-state="ready"', $ready);
        self::assertStringContainsString('id="account-deletion-facts"', $ready);
        self::assertStringContainsString('头像和昵称会删除', $ready);
        self::assertStringContainsString('id="delete-account-agree"', $ready);
        self::assertStringContainsString('id="submitDeleteBtn"', $ready);
        self::assertStringNotContainsString('id="delete-account-blocker"', $ready);

        $blocked = self::renderAccount($projection, false, [
            'state' => 'blocked',
            'facts' => ['已完成交易记录会保留用于核对'],
            'message' => '仍有待填写凭证，请先处理。',
            'fix_url' => '/app/orders?status=pending_use',
            'fix_label' => '处理待填写凭证',
        ]);
        self::assertStringContainsString('data-account-deletion-state="blocked"', $blocked);
        self::assertStringContainsString('id="delete-account-blocker" class="weui-cells weui-cells_form" role="status"', $blocked);
        self::assertSame(1, substr_count($blocked, 'data-action="resolve-delete-blocker"'), '阻断态必须只有一个修复入口');
        self::assertStringContainsString('href="/app/orders?status=pending_use"', $blocked);
        self::assertStringNotContainsString('id="delete-account-agree"', $blocked);
        self::assertStringNotContainsString('id="submitDeleteBtn"', $blocked);

        $unavailable = self::renderAccount($projection);
        self::assertStringContainsString('data-account-deletion-state="unavailable"', $unavailable, '缺失控制器契约时必须 fail closed');
        self::assertStringContainsString('暂时无法确认注销条件，请刷新账户状态后再试。', $unavailable);
        self::assertSame(1, substr_count($unavailable, 'data-action="resolve-delete-blocker"'));
        self::assertStringContainsString('href="/app/user"', $unavailable);
        self::assertStringNotContainsString('id="delete-account-agree"', $unavailable);
        self::assertStringNotContainsString('id="submitDeleteBtn"', $unavailable);
    }

    public function testAccountSettingsDangerSectionIsKeyboardDiscoverable(): void
    {
        $view = self::view('views/pages/account/settings.php');
        $script = self::view('assets/js/pages/account-settings.js');
        $compact = self::compactCss();

        self::assertStringNotContainsString('role="button" tabindex="0" aria-expanded=', $view, '原生 summary 自带键盘与展开语义，不得手工覆盖');
        self::assertStringContainsString('aria-controls="delete-section-body"', $view, '注销 summary 须明确关联展开正文');
        self::assertStringContainsString('id="delete-section-body"', $view, '注销正文须有稳定容器');
        self::assertStringContainsString('data-account-deletion-state="<?= View::e($deletionState) ?>"', $view, '注销正文须暴露预检状态');
        self::assertStringContainsString('id="account-deletion-facts"', $view, '注销事实须有稳定容器');
        self::assertStringContainsString('id="delete-account-blocker"', $view, '阻断与不可用态须有 status 容器');
        self::assertStringContainsString('data-action="resolve-delete-blocker"', $view, '阻断态须提供唯一修复动作');
        self::assertStringContainsString('id="delete-account-agree" class="weui-check" type="checkbox"', $view, '注销按钮启用前须有原生 checkbox 确认');
        self::assertStringContainsString('disabled aria-disabled="true">确认注销</button>', $view, '注销按钮默认须禁用');
        self::assertStringContainsString("deleteSection.addEventListener('toggle', syncDeleteSummary);", $script, 'details toggle 须在收起时撤销注销同意');
        self::assertStringNotContainsString('summary[aria-expanded]', $script, '原生 summary 的展开状态不得由脚本重复维护');
        self::assertStringContainsString("deleteAgree.addEventListener('change', syncDeleteConsent);", $script, 'checkbox 状态须同步注销按钮');
        self::assertStringContainsString('.u-danger-panel__hd:focus-visible{outline:2pxsolidvar(--weui-RED);outline-offset:2px;}', $compact, '注销 summary 键盘焦点须可见');
        self::assertStringContainsString('.app-confirm-mask{position:fixed;', $compact, '账户确认层须避免 WeUI javascript: 弹窗并保留遮罩');
        self::assertStringContainsString('.app-confirm-btn--danger{color:#c02626;font-weight:600;}', $compact, '注销确认动作须保持危险色语义');
        self::assertStringContainsString('.app-confirm-btn:focus-visible{outline:2pxsolidcurrentColor;outline-offset:-4px;}', $compact, '确认层按钮键盘焦点须可见');
        self::assertStringContainsString('.u-danger-panel__hd{display:flex;box-sizing:border-box;min-height:44px;', $compact, '通用危险操作 summary 触控目标须至少 44px 高');
    }

    public function testLivePresentationFoldsSupportLegalAndLogoutOnFirstPaint(): void
    {
        EnvConfig::setForTesting([
            'CUSTOMER_WECHAT_ID' => 'wxc_live_fold',
            'CUSTOMER_SUPPORT_EMAIL' => 'fold@example.invalid',
        ]);
        try {
            $page = AccountPageProjection::build([
                'username' => '折叠用户',
                'avatar_url' => '',
            ], [
                'summary' => ['service_total' => 1],
                'primary_action' => [
                    'label' => '制作寻宠启事',
                    'url' => '/app/',
                    'description' => '当前没有待处理的订单或凭证。',
                ],
            ], false, '', [
                'state' => 'unavailable',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ], 1);
        } finally {
            EnvConfig::resetForTesting();
        }

        $html = View::renderPartial('pages/account/settings', [
            'adminDashboardUrl' => '',
            'accountProjectionPage' => $page,
        ]);

        self::assertStringContainsString('>联系我们</span>', $html);
        self::assertStringContainsString('data-od-id="account-contact-us"', $html);
        self::assertStringContainsString('data-wechat="wxc_live_fold"', $html);
        self::assertStringContainsString('href="mailto:fold@example.invalid"', $html);
        self::assertStringContainsString('>支持公益寻宠</p>', $html);
        self::assertStringContainsString('>协议与合规</span>', $html);
        self::assertStringNotContainsString('>协议与合规</h2>', $html);
        foreach ([
            '/app/public/legal/agreement.html',
            '/app/public/legal/privacy.html',
            '/app/public/legal/value-added-service-agreement.html',
            '/app/public/legal/collection-list.html',
            '/app/public/legal/personal-information-protection-guidelines.html',
            '/app/public/legal/privacy/info-table.html',
            '/app/public/legal/privacy/ad-partner.html',
            '/app/public/legal/privacy/android-sdk.html',
        ] as $legalHref) {
            self::assertStringContainsString('href="' . $legalHref . '"', $html);
        }
        self::assertSame(4, substr_count($html, 'class="weui-grid"'));
        self::assertStringNotContainsString('weui-badge', $html);
        $securityHaystack = substr($html, (int) strpos($html, 'data-od-id="account-security"'));
        self::assertStringContainsString('class="account-logout-form" action="/app/user/logout"', $securityHaystack);
        self::assertSame(0, preg_match('/<details[^>]*\sopen/i', $html), '第一屏 details 不得带 open');
    }

    public function testAccountIdentityDescriptionConsumesControllerPresentation(): void
    {
        $view = self::view('views/pages/account/settings.php');

        self::assertStringContainsString("\$accountProjectionPage['identity']['description']", $view);
        self::assertStringContainsString('<?= View::e($identityDescription) ?>', $view);
        self::assertStringNotContainsString('<p class="weui-media-box__desc">当前登录账号</p>', $view);
    }

    public function testOrderDetailBenefitTimelineMapsStatusToTimelineStates(): void
    {
        $view = self::view('views/pages/order/detail.php');

        // weuix timeline 容器 + 状态三态映射（done=大圆勾 / active=绿点+recent / 其余=is-pending 灰点）
        self::assertStringContainsString('class="timeline flow-benefit-timeline"', $view);
        self::assertStringContainsString('timeline-item-color timeline-item-head-first', $view);
        self::assertStringContainsString('timeline-item-checked weui-icon-success-no-circle', $view);
        self::assertStringContainsString("\$bDone = \$bClass === 'status-done';", $view);
        self::assertStringContainsString("\$bActive = \$bClass === 'status-active';", $view);
        self::assertStringContainsString("' is-pending'", $view);
        self::assertStringContainsString('timeline-item-tail', $view);
        // P2-6 徽章 data-status 5 值语义保留
        self::assertStringContainsString('data-status="<?= View::e($bData) ?>"', $view);
    }

    public function testOrderDetailProgressBarUsesCssVarModeWithAccessibleValue(): void
    {
        $view = self::view('views/pages/order/detail.php');

        self::assertStringContainsString('role="progressbar"', $view);
        self::assertStringContainsString('aria-valuenow="<?= View::e((string)$percent) ?>"', $view);
        self::assertStringContainsString(
            'style="--progress: <?= View::e((string)$percent) ?>%"',
            $view,
            '进度宽度须走 CSS-var 豁免模式（宪法 L2：禁裸 inline style）'
        );
        self::assertStringContainsString('weui-progress__inner-bar flow-progress-fill', $view);
    }

    public function testOrderDetailIdentityAppearsOnceInNativePreview(): void
    {
        $view = self::view('views/pages/order/detail.php');

        // #407 基线：详情页标识统一为「订单号」。
        self::assertSame(1, substr_count($view, '>订单号</span>'));
        self::assertSame(1, substr_count($view, '>支付金额</span>'));
        self::assertStringContainsString('>寻宠对象</span>', $view);
        self::assertStringNotContainsString('class="flow-kicker"', $view);
    }

    public function testCommonCssLeavesAccountCenterDesignToNativeWeui(): void
    {
        $compact = self::compactCss();

        foreach (['.account-page{', '.account-header', '.account-content{', '.account-profile', '.account-avatar', '.account-task', '.account-action', '.account-menu', '.account-disclosure', '.account-security', '.account-delete', '.account-copy'] as $selector) {
            self::assertStringNotContainsString($selector, $compact, 'common.css 不得重新定义用户中心设计：' . $selector);
        }
        self::assertStringNotContainsString('.flow-hero{', $compact, '用户中心绿头原语已退役');
        self::assertStringNotContainsString('.flow-sheet{', $compact, '用户中心叠白卡原语已退役');
        self::assertStringNotContainsString('.flow-shortcuts', $compact, '用户中心四宫格原语已退役');
        self::assertStringContainsString('.flow-primary-action{box-sizing:border-box;width:100%;max-width:280px;min-height:50px;font-weight:600;}', $compact, '共享主行动 primitive 须保持可扫描宽度与触控高度');
        self::assertStringContainsString('.flow-benefit-timeline.timeline{padding:12px00;}', $compact, 'timeline 卡内 padding 归一丢失即双重内边距');
        self::assertStringContainsString('.flow-benefit-timeline.timeline-item.is-pending.timeline-item-head{background:rgba(0,0,0,0.12);}', $compact, 'pending 灰点丢失即全部节点误显绿色');
        self::assertStringContainsString('.flow-benefit-timelineli:last-child.timeline-item-tail{display:none;}', $compact, '末项尾线须隐藏');
        self::assertStringContainsString('.weui-progress__inner-bar.flow-progress-fill{width:var(--progress,0%)!important;}', $compact, '进度条覆盖须以更高优先级压过冻结 WeUI 的 width:0');
        // benefit desc 含完整 URL 与 <a>：断行 + 链接对比度（AA 蓝）缺一即溢出/低对比
        self::assertStringContainsString('.flow-benefit-timelinep{margin-top:2px;min-width:0;overflow-wrap:anywhere;word-break:break-word;}', $compact);
        self::assertStringContainsString('.flow-benefit-timelinepa{display:inline-flex;min-width:44px;min-height:44px;align-items:center;color:var(--weui-INFO);}', $compact);
    }
}

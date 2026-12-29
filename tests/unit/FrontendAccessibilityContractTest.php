<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 前端可访问性 / SEO 标记契约（2026-06-30 前端审查盲区补缺）。
 *
 * 既有 FrontendCssContractTest::testPublicHtmlHasSingleH1 仅覆盖静态 public/*.html；
 * 渲染型整页（尤其公开 SEO 页 /page/{order}.html = poster/page.php）无人守护 h1 唯一性。
 * 审查实测发现两处真缺陷：
 *   - poster/page.php 双 h1（topbar chrome「公开寻宠页」+ 内容「急寻 X」）→ SEO 主标题被稀释、a11y 违例；
 *   - payment/checkout.php 零 h1（无主标题）。
 * 本契约钉死：每个标准前台整页恰有一个 <h1>，且公开 SEO 页的 h1 是内容标题而非导航 chrome。
 *
 * 排除 a4/phone/wxpreview 三个 @intentional-inline 外部/打印 UI mock（自有标题语义）。
 */
final class FrontendAccessibilityContractTest extends TestCase
{
    private const PAGE_VIEWS = [
        'views/pages/home/index.php',
        'views/pages/order/list.php',
        'views/pages/order/detail.php',
        'views/pages/voucher/claim.php',
        'views/pages/voucher/refund.php',
        'views/pages/after-sales/apply.php',
        'views/pages/account/settings.php',
        'views/pages/buy/success.php',
        'views/pages/auth/wechat.php',
        'views/pages/poster/page.php',
        'views/pages/payment/checkout.php',
        'views/error/403.php',
        'views/error/404.php',
        'views/error/500.php',
    ];

    public function testEachFrontPageViewHasExactlyOneH1(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::PAGE_VIEWS as $rel) {
            $c = (string) file_get_contents($root . '/' . $rel);
            $count = self::countH1($c);
            self::assertSame(1, $count, $rel . ' 须恰有一个 <h1>（a11y/SEO 单一主标题），实测 ' . $count . ' 个');
        }
    }

    /**
     * 源级 <h1> 计数 + page-header 组件的默认标题（2026-11-21 前端重构）。
     *
     * 内页顶栏收编为 components/page-header.php 后，<h1> 由组件渲染、页面源码里不再出现字面量；
     * 组件默认 titleTag=h1，显式传 'titleTag' => 'p'/'h2' 时才是非主标题（如公开页 chrome、结算网关）。
     */
    private static function countH1(string $source): int
    {
        $count = (int) preg_match_all('/<h1\b/i', $source);
        if (preg_match_all("/View::component\('page-header',\s*\[(.*?)\]/s", $source, $matches) > 0) {
            foreach ($matches[1] as $args) {
                if (preg_match("/'titleTag'\s*=>\s*'(?:p|h2)'/", $args) !== 1) {
                    $count++;
                }
            }
        }
        return $count;
    }

    public function testFrontPageLayoutsExposeExactlyOneMainLandmark(): void
    {
        $root = dirname(__DIR__, 2);
        $payment = (string) file_get_contents($root . '/views/layouts/payment.php');
        View::init(['path' => $root . '/views']);
        foreach (['home-body', 'flow-body'] as $bodyClass) {
            $html = View::renderPartial('layouts/base', ['bodyClass' => $bodyClass, 'pageContent' => 'content']);
            $isHome = $bodyClass === 'home-body';
            self::assertSame($isHome ? 1 : 0, preg_match_all('/<main\b/i', $html), $bodyClass);
            self::assertSame($isHome ? 0 : 1, preg_match_all('/\brole=["\']main["\']/i', $html), $bodyClass);
            self::assertSame(1, substr_count($html, 'id="main-content"'), $bodyClass);
        }
        self::assertSame(1, preg_match_all('/<main\b/i', $payment), 'payment layout 须提供唯一 <main> 地标');
        self::assertSame(0, preg_match_all('/\brole=["\']main["\']/i', $payment), 'payment layout 不得在 <main> 外重复 role=main');

        $standalonePages = [
            'views/pages/poster/a4.php',
            'views/pages/poster/phone.php',
            'views/pages/wxpreview/show.php',
        ];
        $pageRoot = $root . '/views/pages';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($pageRoot, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            $relative = ltrim(str_replace($root, '', $path), '/');
            $source = (string) file_get_contents($path);
            $nativeMainCount = preg_match_all('/<main\b/i', $source);
            $roleMainCount = preg_match_all('/\brole=["\']main["\']/i', $source);
            if (in_array($relative, $standalonePages, true)) {
                self::assertSame(1, $nativeMainCount, $relative . ' 是独立文档，须自持唯一 <main>');
                self::assertSame(0, $roleMainCount, $relative . ' 不得在 <main> 外重复 role=main');
                continue;
            }
            self::assertSame(0, $nativeMainCount, $relative . ' 由 layout 提供 main，不得嵌套 <main>');
            self::assertSame(0, $roleMainCount, $relative . ' 由 layout 提供 main，不得嵌套 role=main');
        }
    }

    public function testAccountCenterExposesTaskHierarchyAndCommandSemantics(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $common = preg_replace('/\s+/', '', (string) file_get_contents($root . '/assets/css/common.css')) ?? '';

        // 2026-11-21 前端重构：顶栏返回路径由 page-header 组件渲染（默认 backHref=/app/、backLabel=首页）。
        self::assertStringContainsString("View::component('page-header'", $view, '账户页顶栏须复用 page-header 组件');
        self::assertStringContainsString("'backAriaLabel' => '返回首页'", $view, '首页文案必须与真实目标一致');
        self::assertStringContainsString('<div class="flow-content">', $view);
        self::assertStringNotContainsString('<main class="flow-content">', $view, 'base layout 已提供唯一 main 地标，账户页不得嵌套 main');
        self::assertStringContainsString('aria-labelledby="account-identity-title"', $view);
        self::assertStringContainsString("<?php if (!empty(\$accountProjectionPage['has_pending_task'])): ?>", $view, '待办区块须按投影条件渲染');
        self::assertStringContainsString('aria-labelledby="account-next-action-title"', $view);
        self::assertStringContainsString('id="account-next-action-title" class="weui-msg__title"><?= View::e($accountProjectionPage[\'primary_action\'][\'label\']) ?></h2>', $view);
        self::assertStringContainsString("class=\"<?= View::e(\$accountProjectionPage['primary_action_class']) ?>\"", $view, '待办才使用主按钮');
        self::assertStringContainsString('<h2 id="<?= View::e($menu[\'id\']) ?>-title" class="weui-cells__title">', $view, '服务、支持与协议分组必须是可导航标题');
        self::assertStringContainsString('<h2 id="account-security-title" class="weui-cells__title">账户与安全</h2>', $view);

        self::assertStringContainsString('<button type="button" class="weui-btn weui-btn_mini weui-btn_plain-primary flow-top-action account-copy-action" data-action="copy-wechat"', $view, '复制客服微信必须是原生命令按钮');
        self::assertStringContainsString('data-copy-value', $view, '复制失败后完整值必须持续可见');
        self::assertStringNotContainsString('role="button" class="weui-cell weui-cell_access account-menu-item account-copy-action"', $view, '复制命令不得伪装成跳转 cell');
        self::assertStringContainsString('role="status" aria-live="polite"', $view, '注销预检结果须向读屏持续播报');
        self::assertStringNotContainsString('account-logout-help', $view, '退出按钮旁不再叠一句说明');
        self::assertStringContainsString('id="accountSettingsStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden', $view, '账户异步反馈须在页面内持续可见且可播报');
        self::assertStringNotContainsString('id="accountSettingsStatus" class="u-offscreen"', $view, '可恢复失败不得只留在屏幕外 live region');

        self::assertStringContainsString('.flow-pagea:focus-visible,.flow-pagebutton:focus-visible,.flow-pagesummary:focus-visible{', $common, '键盘焦点须可见');
        self::assertStringContainsString('min-width:44px;min-height:44px;', $common, '页头与客服命令须具备 44px 触控目标');
        self::assertStringContainsString('@media(prefers-reduced-motion:reduce){', $common, '共享前台动画须保留 reduced-motion 门禁');
    }

    public function testAccountNotifyUsesPersistentLocalLiveRegions(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/account-settings.js');
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/account/settings.php');

        self::assertStringContainsString('id="accountCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden', $view);
        self::assertStringContainsString('id="accountLogoutStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden', $view);
        self::assertStringContainsString("updatePersistentStatus(message, !!isError, statusId);", $script);
        self::assertStringContainsString("!copied, 'accountCopyStatus');", $script);
        self::assertStringContainsString("true, 'accountCopyStatus');", $script);
        self::assertStringContainsString("notify(message, true, 'accountLogoutStatus');", $script);
        foreach ([
            "status.setAttribute('role', isError ? 'alert' : 'status')",
            "status.setAttribute('aria-live', isError ? 'assertive' : 'polite')",
            "status.setAttribute('aria-atomic', 'true')",
            "status.textContent = '';",
            'window.setTimeout(function () {',
            'status.textContent = message;',
        ] as $contract) {
            self::assertStringContainsString($contract, $script);
        }
    }

    public function testVoucherErrorsAndOrderFeedbackExposeRecoverableSemantics(): void
    {
        $root = dirname(__DIR__, 2);
        $claimError = (string) file_get_contents($root . '/views/pages/voucher/claim-error.php');
        $entryError = (string) file_get_contents($root . '/views/pages/voucher/entry-error.php');
        $order = (string) file_get_contents($root . '/views/pages/order/detail.php');
        $orderList = (string) file_get_contents($root . '/views/pages/order/list.php');
        $orderScript = (string) file_get_contents($root . '/assets/js/pages/order-detail.js');

        // 2026-11-21 前端重构：凭证错误页收编为 result-card 组件（视图声明参数，组件保障 alert 语义 + 警示图标）。
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $warnCard = View::component('result-card', [
            'class' => 'weui-msg',
            'attrs' => ' role="alert"',
            'icon' => 'warn',
            'titleId' => 'voucher-claim-error-title',
            'title' => '领取失败',
        ]);
        foreach ([$claimError, $entryError] as $errorView) {
            self::assertStringContainsString("View::component('result-card'", $errorView, '凭证错误页须复用 result-card 组件');
            self::assertStringContainsString("'icon' => 'warn'", $errorView, '凭证错误页须使用警示图标');
            self::assertStringContainsString("'attrs' => ' role=\"alert\"'", $errorView, '凭证错误页须以 alert 语义播报');
        }
        self::assertStringContainsString('class="weui-msg" role="alert" aria-labelledby=', $warnCard);
        self::assertStringContainsString('class="weui-msg__icon-area"><i class="weui-icon-warn weui-icon_msg" aria-hidden="true"></i>', $warnCard);
        self::assertStringContainsString('id="orderCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" tabindex="-1" hidden', $order);
        self::assertStringContainsString("status.setAttribute('role', failed ? 'alert' : 'status')", $orderScript);
        self::assertStringContainsString("if (!failed && window.WXCPageUI", $orderScript, '复制失败不得依赖短暂 toast 作为唯一反馈');
        self::assertStringContainsString("control.setAttribute('aria-busy', 'true')", $orderScript);
        self::assertStringContainsString("'aftersales' => ['title' => '退款与人工处理'", $orderList);
        self::assertStringContainsString('$activeStatus === \'aftersales\' ? \' aria-current="page"\' : \'\'', $orderList);
        self::assertStringContainsString('$rowAria = \'查看素材与进度：\' . $orderActionContext;', $orderList);
        self::assertStringNotContainsString('>查看最新状态</a>', $orderList);
        self::assertStringNotContainsString('>刷新进度</a>', $orderList);
        self::assertStringContainsString('正在查询最新素材状态', $orderScript);
        self::assertStringNotContainsString('正在同步最新素材状态', $orderScript);
    }

    public function testPublicPosterH1IsContentHeadlineNotChrome(): void
    {
        $root = dirname(__DIR__, 2);
        $poster = (string) file_get_contents($root . '/views/pages/poster/page.php');

        // 公开 SEO 页的 h1 须是宠物内容标题，而非导航 chrome（flow-title）
        self::assertStringContainsString('<h1 id="poster-page-title" class="weui-msg__title">急寻', $poster, 'poster 公开页 h1 须为内容标题「急寻…」');
        self::assertStringNotContainsString('<h1 class="flow-title"', $poster, 'poster topbar chrome 标题不得为 h1（避免与内容标题双 h1）');
    }

    /**
     * 分组表单控件（一组 radio / 一组 checkbox）须暴露组语义：role="radiogroup"/role="group" + 可访问组名。
     * 否则读屏只逐项播报、无法告知「这是一组、共几项、当前用途」。
     *
     * 2026-07-01 补缺：radio-group 组件已支持组语义，但审查发现 publish/form.php 的性别/体型两组
     * （共用一个「性别与体型」可视标题，读屏无法区分两组）与 payment/checkout.php 支付方式组
     * （仅 <section aria-label> 渲染为 region 地标而非 radiogroup）此前被漏改。本契约钉死全部分组控件。
     */
    public function testGroupedFormControlsExposeGroupSemantics(): void
    {
        $root = dirname(__DIR__, 2);

        // 通用 radio-group 组件须支持组语义参数
        $component = (string) file_get_contents($root . '/views/components/radio-group.php');
        self::assertStringContainsString('role="radiogroup"', $component, 'radio-group 组件须能渲染 role="radiogroup"');

        // payment：多支付方式时须以 radiogroup 播报；单支付方式静态展示时不强迫用户经历伪 radio 选择。
        $checkout = (string) file_get_contents($root . '/views/pages/payment/checkout.php');
        self::assertStringContainsString(
            '<?php echo $hasSingleMethod ? \'\' : \' role="radiogroup"\'; ?> aria-label="支付方式"',
            $checkout,
            '多支付方式组须 role="radiogroup" + 可访问组名'
        );
        self::assertStringContainsString('checkout-method--static', $checkout, '单支付方式须静态展示，避免伪选择');

        // 首页 toggle 组、售后分组已具组语义——防回归
        $home = (string) file_get_contents($root . '/views/pages/home/index.php');
        self::assertStringContainsString('data-toggle-group="species" role="radiogroup" aria-label="选择类型"', $home);
        self::assertStringContainsString('data-toggle-group="plan_type" role="radiogroup" aria-label="选择工具包"', $home);

        $afterSales = (string) file_get_contents($root . '/views/pages/after-sales/apply.php');
        self::assertStringContainsString('role="group" aria-labelledby="aftersalesIssueTypeTitle"', $afterSales);
        self::assertStringContainsString("'ariaLabelledby' => 'aftersalesRequestTypeTitle'", $afterSales);
    }

    public function testCheckoutTimeoutDialogFocusesRestartControl(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/payment/checkout.php');
        $script = (string) file_get_contents($root . '/assets/js/pages/payment-checkout.js');

        self::assertStringContainsString(
            'id="checkoutTimeoutPopup" class="weui-popup__container popup-bottom checkout-timeout-popup" hidden inert',
            $view
        );
        self::assertStringNotContainsString('role="dialog" aria-modal="true" aria-labelledby="checkoutTimeoutTitle"', $view);
        self::assertStringContainsString("setAttribute('role', 'dialog')", $script);
        self::assertStringContainsString("setAttribute('aria-modal', 'true')", $script);
        self::assertStringContainsString('timeoutPopup.inert = false', $script);
        self::assertSame(1, substr_count($view, 'id="checkoutRestartButton"'));
        self::assertStringContainsString("'重新打开收银台' : '返回首页'; ?></button>", $view);
        self::assertStringNotContainsString('订单已自动取消', $view);
        self::assertStringContainsString('restartButton.focus()', $script);
        self::assertStringNotContainsString('function confirmTimeoutStatus()', $script);
    }

    public function testHomePlanSheetUsesNativeWeuixPopupToolbar(): void
    {
        $home = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/home/index.php');

        self::assertStringContainsString('<div class="app-toolbar">', $home);
        self::assertStringContainsString('<div class="app-toolbar-inner">', $home);
        self::assertStringContainsString('<button type="button" class="app-picker-button close-popup app-link" aria-label="关闭">关闭</button>', $home);
        self::assertStringNotContainsString('href="javascript:;" class="app-picker-button close-popup app-link"', $home);
        self::assertStringContainsString('<div class="app-title" id="planSheetTitle">工具包说明</div>', $home);
    }

    /**
     * 对比度整改（2026-07-01 axe 实测：9 前台路由零 serious/critical）：改共享色 token/内容链接 = 改一处修一片。
     * 微信品牌绿主按钮(白字/#07c160=2.38)是平台原生 CTA，经产品确认按 WeChat-native 保留、登记为审计白名单例外；
     * 其余"我们自己的"过浅色一律压深到 WCAG AA(≥4.5)。axe e2e(bash tools/run-a11y-e2e.sh) 是运行时真值，
     * 本单测是 composer ci 内的低成本回归网，钉死根因修复防 CSS 回潮再度跌破对比度。
     */
    public function testContrastRemediationsStayInCommonCss(): void
    {
        $common = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css');
        $compact = preg_replace('/\s+/', '', $common) ?? $common;

        // 强调绿文字走自有 token --common-FG-BRAND(#0a6b30, AA≥4.5)；--weui-BRAND-80 保持 weui.css 值，不得再被 common.css 重定义
        self::assertStringNotContainsString('--weui-BRAND-80:', $compact, 'common.css 不得重定义 weui.css 已定义的 --weui-BRAND-80');
        self::assertStringContainsString('--common-FG-BRAND:#0a6b30;', $compact, '强调绿文字 token 必须登记为 AA 级深绿');
        self::assertStringContainsString('.order-detail-refresh{box-sizing:border-box;min-height:44px;color:var(--common-FG-BRAND)!important;}', $compact, '订单同步按钮须使用 AA 级深绿');
        self::assertStringContainsString('.flow-page.weui-msg__text-area>.u-link,.weui-cells__tips>.u-link:only-child{display:inline-flex;min-height:44px;', $compact, '结果页独立文字链接须保底 44px 触达（buy/success 恢复入口为直接子级）');
        self::assertStringContainsString('[class~="account-menu-description"].weui-media-box__desc{color:var(--common-FG-MUTED);}', $compact, '账户菜单说明文字须使用可读的次要文本颜色');
        // 内容链接（media-box 描述里的电话/网址）压深为可读蓝，覆盖 weuix.css 的 a{color:#10aeff}
        self::assertStringContainsString('.weui-media-box__desca{color:var(--weui-INFO);}', $compact, '内容链接须压深到 AA 蓝');
        // 危险面板标题红 / 页脚次要文本 / 橙图标底 各自达标
        self::assertMatchesRegularExpression('/\.u-danger-panel__hd\{[^}]*color:#c02626(?:;|})/', $compact, '危险面板标题红须达标');
        // 2026-07-02 收敛：padding/font-size 原生 weui.css 已有，common.css 仅保留对比度 color 覆盖
        self::assertStringContainsString('.weui-footer__text{color:rgba(0,0,0,0.6)}', $compact, '页脚次要文本须达标');
        self::assertStringContainsString('.flow-icon--orange{background:#b45309;color:#fff;}', $compact, '橙图标底须达标(白字)');
        foreach (['.checkout-pay-button,.payment-primary-action', '.checkout-pay-button:active,.payment-primary-action:active', '.checkout-restart-button', '.admin-btn--primary.weui-btn', '.flow-icon', '.faq-q-icon', '.status-banner__icon'] as $selector) {
            self::assertMatchesRegularExpression('/' . preg_quote($selector, '/') . '\\{[^}]*background:var\\(--common-FG-BRAND\\);/', $compact, $selector . ' 自定义配色须使用 AA 级深绿底');
        }
    }

    /**
     * 登录页协议门可访问性（2026-07-03 登录页页面组整改）。
     *
     * - 三份协议链接不得是死链：视图内 /app/public/legal/*.html 必须逐一对应仓库真实文件
     *   （协议文本是登录同意的法律前提，死链 = 同意无效 + 用户无法审阅）；
     * - 勾选框须有 for 关联 label（读屏可达 + 扩大触达面积）；
     * - 登录按钮软禁用须以 aria-disabled 暴露状态，且 JS 全程同步该状态机
     *   （视觉禁用类 weui-btn_disabled 对读屏不可见，缺 aria-disabled 即 a11y 盲区）。
     */
    public function testLoginAgreementLinksResolveAndButtonExposesDisabledState(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/auth/wechat.php');

        preg_match_all('#[\'"](/app/(public/legal/[^\'"]+\.html))[\'"]#', $view, $m);
        $legalPaths = array_unique($m[2]);
        self::assertCount(3, $legalPaths, '登录页须引用三份协议（用户服务/隐私/增值服务）');
        foreach ($legalPaths as $rel) {
            self::assertFileExists($root . '/' . $rel, "协议链接死链：/$rel 不存在");
        }

        self::assertStringContainsString('id="weuiAgree"', $view, '协议勾选框须有 id');
        self::assertStringContainsString('for="weuiAgree"', $view, '协议勾选框须有 for 关联 label');
        self::assertStringContainsString('class="weui-agree__checkbox"', $view, '协议勾选框须使用 WeUI 原生 agree 组件');
        self::assertStringContainsString('aria-invalid="false"', $view, '协议勾选框初始须暴露有效状态');
        self::assertStringContainsString('aria-describedby="weuiAgreeText weuiAgreeError"', $view, '协议勾选框须关联错误说明');
        self::assertStringContainsString('id="weuiAgreeError"', $view, '协议错误须有稳定关联 id');
        self::assertMatchesRegularExpression(
            '/id="authEnter"[^>]*aria-disabled="true"/',
            $view,
            '登录按钮初始（未勾选）须暴露 aria-disabled="true"'
        );

        $script = (string) file_get_contents($root . '/assets/js/pages/auth-wechat.js');
        self::assertMatchesRegularExpression(
            '/setAttribute\(\s*[\'"]aria-disabled[\'"]/',
            $script,
            '勾选状态机须同步 aria-disabled（视觉类对读屏不可见）'
        );
        self::assertStringContainsString('weui-btn_loading', $script, '跳转须有 loading 反馈');
    }

    /** 无 JavaScript 时，登录页仍由原生表单完成协议必填校验与安全 return 透传。 */
    public function testLoginAgreementHasProgressiveEnhancementWithoutOpenRedirect(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/auth/wechat.php');
        $script = (string) file_get_contents($root . '/assets/js/pages/auth-wechat.js');

        self::assertStringContainsString('<form id="wechatLoginForm" method="get" action="/app/login/start">', $view);
        self::assertStringContainsString('name="agreement" value="1" required', $view);
        self::assertStringContainsString('name="return" value="<?= View::e($loginReturnUrl) ?>"', $view);
        self::assertStringNotContainsString('$_GET', $view, '登录视图只能渲染 controller 提供的数据');
        self::assertStringContainsString('type="submit"', $view);
        self::assertStringContainsString("form.addEventListener('submit'", $script);
        self::assertStringNotContainsString('window.location.href = url', $script);
    }

    public function testAgreementLinksAreNotNestedInsideCheckboxLabels(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/auth/wechat.php');
        preg_match_all('/<label\b[^>]*>(.*?)<\/label>/is', $view, $labels);
        foreach ($labels[1] as $label) {
            self::assertStringNotContainsString('<a ', $label, 'views/pages/auth/wechat.php 协议链接不得位于 label 子树');
        }
    }

    public function testAgreementControlsExposeAVisibleIndicatorAndFullTouchTarget(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['views/pages/home/index.php', 'views/pages/auth/wechat.php'] as $relative) {
            $view = (string) file_get_contents($root . '/' . $relative);
            self::assertStringContainsString(
                $relative === 'views/pages/home/index.php' ? 'class="weui-agree__checkbox"' : 'class="weui-icon-radio agreement-radio"',
                $view,
                $relative . ' 未勾选、勾选与键盘焦点须共用可见 indicator'
            );
        }

        $common = preg_replace('/\s+/', '', (string) file_get_contents($root . '/assets/css/common.css')) ?? '';
        self::assertStringContainsString(
            '.home-page.agreement-fieldlabel{display:inline;align-items:flex-start;box-sizing:border-box;min-width:44px;',
            $common,
            '首页协议 label 须保留 44px 触控宽度，高度随内容'
        );
        self::assertStringContainsString(
            '.home-page.agreement-fieldlabel::before,.flow-page.agreement-fieldlabel::before{content:"";position:absolute;top:0;left:0;width:44px;height:44px;}',
            $common,
            '协议勾选的 44px 触控目标须落在 indicator 上，不得把整行撑高'
        );
        self::assertStringContainsString(
            '.flow-page.agreement-fieldlabel{display:inline-flex;align-items:flex-start;gap:6px;box-sizing:border-box;min-width:44px;min-height:44px;',
            $common,
            '协议代理 label 须提供完整 44px 触控目标'
        );
        self::assertStringContainsString(
            '.home-page.agreement-fielda,.flow-page.agreement-fielda,.weui-footer__link,',
            $common,
            '协议链接本身须提供完整 44px 触控目标'
        );
        self::assertStringContainsString(
            '.home-page.agreement-field.weui-agree__checkbox:focus-visible+.agreement-radio,.flow-page.agreement-field.weui-agree__checkbox:focus-visible+.agreement-radio{',
            $common,
            '隐藏 checkbox 的键盘焦点须显示在相邻 indicator 上'
        );
    }

    public function testTextareaCellsUseExplicitLabelsWithoutWrappingTheControl(): void
    {
        $root = dirname(__DIR__, 2);
        $cases = [
            'views/pages/voucher/refund.php' => 'refundReason',
            'views/pages/after-sales/apply.php' => 'aftersalesDescription',
        ];

        foreach ($cases as $relative => $id) {
            $view = (string) file_get_contents($root . '/' . $relative);
            self::assertStringNotContainsString(
                '<label class="weui-cell form-field" for="' . $id . '">',
                $view,
                $relative . ' textarea 不得位于整个 cell label 子树内'
            );
            self::assertMatchesRegularExpression(
                '/<div class="weui-cell form-field[^"]*"[^>]*>.*?<label class="flow-label" for="'
                    . preg_quote($id, '/') . '">.*?<\/label>\s*<div class="weui-cell__bd">.*?<textarea\b[^>]*\bid="'
                    . preg_quote($id, '/') . '"/s',
                $view,
                $relative . ' 须使用原生 WeUI cell + 显式 label[for] 结构'
            );
        }
    }

    /**
     * WCAG 2.4.7 Focus Visible：自定义单选/多选控件的原生 input 不可见，
     * home 卡片须显示卡片焦点环；checkout 仅在键盘聚焦时标出右侧勾选控件，
     * 避免把选中态误画成第二个整行信号。axe 不可靠检测焦点可见性，故以契约钉死。
     */
    public function testCustomChoiceCardsExposeVisibleKeyboardFocus(): void
    {
        $compact = preg_replace('/\s+/', '', (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css')) ?? '';
        self::assertStringContainsString(
            '.home-page.selector-card:focus-within,.home-page.plan-card:focus-within{outline:2pxsolidvar(--weui-BRAND);outline-offset:-2px;}',
            $compact,
            '首页选择卡须有 :focus-within 可见焦点环'
        );
        self::assertStringContainsString(
            '.checkout-method__input:focus-visible+.checkout-method__mark{outline:2pxsolidvar(--weui-BRAND);outline-offset:2px;}',
            $compact,
            '支付方式须把键盘焦点限制在勾选标记，不得描边整行'
        );
    }

    /**
     * #416 可点链接不得无名（WCAG 2.4.4 Link Purpose）。
     *
     * 走查记录订单详情/「我的」存在无可见名称外链（wf-simulator 20260929-140916 §C1）。
     * 复核确认被记录为无名的锚全部位于折叠 <details id="benefits-timeline"> 内，
     * 系走查工具对折叠子树取 innerText 得空串的测量伪影——锚点实有文本。
     * 契约钉死源码层不变量：视图内的字面量 <a> 必须有非空文本内容或 aria-label；
     * OrderBenefitService 权益时间轴的 trustedHtml 锚同样不得空文本。
     */
    public function testAnchorsAlwaysExposeAccessibleName(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::PAGE_VIEWS as $rel) {
            $src = (string) file_get_contents($root . '/' . $rel);
            // 字面量 <a ...>...</a>：文本为空白且标签无 aria-label/title 即违例
            preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/s', $src, $m, PREG_SET_ORDER);
            foreach ($m as $anchor) {
                $attrs = $anchor[1];
                $inner = trim(strip_tags($anchor[2]));
                // 含 PHP 动态段的锚展开后必有输出，视为有文本
                $hasDynamic = strpos($anchor[2], '<' . '?') !== false;
                if ($inner === '' && !$hasDynamic
                    && strpos($attrs, 'aria-label') === false && strpos($attrs, 'title=') === false) {
                    self::fail($rel . ' 存在无可见名称链接：' . $anchor[0]);
                }
            }
            // 自闭合/仅图标锚必须在标签上声明名称
            preg_match_all('/<a\b([^>]*)\/>/s', $src, $sm, PREG_SET_ORDER);
            foreach ($sm as $anchor) {
                if (strpos($anchor[1], 'aria-label') === false && strpos($anchor[1], 'title=') === false) {
                    self::fail($rel . ' 存在无名称自闭合链接：' . $anchor[0]);
                }
            }
        }

        $benefits = (string) file_get_contents($root . '/core/modules/OrderBenefits/OrderBenefitService.php');
        preg_match_all("/<a href='[^']*'[^>]*>(.*?)<\/a>/s", $benefits, $bm, PREG_SET_ORDER);
        self::assertNotEmpty($bm, '权益时间轴应包含外链锚（防误改文件导致测试失效）');
        foreach ($bm as $anchor) {
            $inner = trim(strip_tags($anchor[1]));
            self::assertNotSame('', $inner, '权益描述存在空文本外链：' . $anchor[0]);
        }
    }
}

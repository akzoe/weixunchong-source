<?php

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class FrontendCssContractTest extends TestCase
{
    private const INTENTIONAL_INLINE_STYLE_PATHS = [
        'views/pages/poster/a4.php',
        'views/pages/poster/phone.php',
        'views/pages/wxpreview/show.php',
    ];

    private static function compactCss(string $css): string
    {
        return preg_replace('/\s+/', '', $css) ?? $css;
    }

    public function testFrontendCssIsConvergedToWeuiAndCommonOnly(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertFileExists($root . '/assets/weui/css/weui.css');
        $this->assertFileExists($root . '/assets/css/common.css');
        $this->assertSame(
            [$root . '/assets/css/common.css'],
            glob($root . '/assets/css/*.css') ?: []
        );
        $this->assertDirectoryDoesNotExist($root . '/assets/css/pages');
        $this->assertDirectoryDoesNotExist($root . '/assets/css/components');
    }

    public function testFrontendViewsDoNotLoadSplitCssAssets(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = array_merge(
            glob($root . '/views/**/*.php') ?: [],
            glob($root . '/views/**/**/*.php') ?: [],
            glob($root . '/controllers/*.php') ?: [],
            glob($root . '/public/**/*.html') ?: [],
            glob($root . '/public/**/**/*.html') ?: []
        );
        $forbidden = [
            'assets/css/semantics.css',
            'assets/css/custom.css',
            'assets/css/pages/',
            'assets/css/components/',
            'css/pages/',
            'css/components/',
            'extraCss',
        ];

        foreach (array_unique($paths) as $path) {
            $relative = substr($path, strlen($root) + 1);
            $contents = (string) file_get_contents($path);
            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString($needle, $contents, $relative . ' must not reference split CSS asset ' . $needle);
            }
        }
    }

    public function testFrontendRuntimeCssLinksAreWeuiThenCommonOnly(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = [
            $root . '/views/layouts/base.php',
            $root . '/views/layouts/payment.php',
            $root . '/views/pages/wxpreview/show.php',
            $root . '/public/404.html',
            $root . '/public/404-cant-visit-others.html',
            $root . '/public/redirect/gongzhonghao.html',
            $root . '/public/redirect/gongyi.html',
            $root . '/public/legal/value-added-service-agreement.html',
            $root . '/public/legal/collection-list.html',
            $root . '/public/legal/agreement.html',
            $root . '/public/legal/personal-information-protection-guidelines.html',
            $root . '/public/legal/privacy.html',
            $root . '/public/legal/privacy/android-sdk.html',
            $root . '/public/legal/privacy/ad-partner.html',
            $root . '/public/legal/privacy/info-table.html',
            $root . '/sitemap.html',
        ];

        foreach ($paths as $path) {
            $relative = substr($path, strlen($root) + 1);
            $contents = (string) file_get_contents($path);
            if ($relative === 'views/layouts/base.php') {
                View::init(['path' => $root . '/views']);
                $home = View::renderPartial('layouts/base', ['bodyClass' => 'home-body', 'pageContent' => 'home']);
                preg_match_all('/<link rel="stylesheet" href="([^"?]+)/', $home, $styles);
                self::assertSame(['assets/home/dist/weui.css', 'assets/home/dist/weuix.css', 'assets/home/home.css'], $styles[1]);
                self::assertSame(1, substr_count($home, '<script defer src="assets/home/dist/weui.js?'));
                self::assertStringNotContainsString('zepto', $home);
                $contents = View::renderPartial('layouts/base', ['pageContent' => 'inner']);
                self::assertStringNotContainsString('assets/home/', $contents);
            }
            $this->assertCssLinks($contents, $relative);
        }

        View::init(['path' => $root . '/views']);
        foreach (['403', '404', '500'] as $code) {
            $this->assertCssLinks(View::renderPartial('error/' . $code, []), 'views/error/' . $code . '.php');
        }
    }

    private function assertCssLinks(string $contents, string $relative): void
    {
        preg_match_all('/<link\\s+[^>]*rel=["\']stylesheet["\'][^>]*href=["\']([^"\']+)["\']/i', $contents, $matches);
        $hrefs = array_map(
            static function (string $href): string {
                return preg_replace('/\\?v=.*$/', '', $href) ?: $href;
            },
            $matches[1]
        );

        $this->assertCount(3, $hrefs, $relative . ' must load exactly three frontend CSS assets: weui.css + weuix.css + common.css');
        $this->assertStringContainsString('weui/css/weui.css', $hrefs[0], $relative . ' must load weui.css first');
        $this->assertStringContainsString('weui/css/weuix.css', $hrefs[1], $relative . ' must load weuix.css second');
        $this->assertStringContainsString('css/common.css', $hrefs[2], $relative . ' must load common.css third');
    }

    public function testBaseLayoutAlwaysLoadsCommonCssWithoutDeadSwitch(): void
    {
        $layout = (string) file_get_contents(dirname(__DIR__, 2) . '/views/layouts/base.php');

        self::assertStringContainsString('weui/css/weui.css', $layout);
        self::assertStringContainsString('weui/css/weuix.css', $layout);
        self::assertStringContainsString('css/common.css', $layout);
        self::assertStringNotContainsString('weuiCssOnly', $layout);
    }

    public function testDesignAndSemanticTokensLiveInWeuiWhileCommonOnlyConsumesThem(): void
    {
        $root = dirname(__DIR__, 2);
        $weui = (string) file_get_contents($root . '/assets/weui/css/weui.css');
        $common = (string) file_get_contents($root . '/assets/css/common.css');

        // WeUI tokens that must exist in weui/css/weui.css (WeUI+ 6.11.01)
        // Check token name exists (CSS uses variable spacing)
        foreach ([
            '--weui-BRAND:',
            '--weui-RED:',
            '--weui-FG-0:',
            '--weui-FG-4:',
            '--weui-FG-5:',
            '--weui-BG-1:',
        ] as $tokenName) {
            self::assertStringContainsString($tokenName, $weui, $tokenName . ' must be defined in weui/css/weui.css');
            self::assertStringNotContainsString($tokenName, $common, $tokenName . ' must not be redefined in common.css');
        }

        // common.css must NOT contain deprecated v3 wechat-* token definitions
        self::assertStringNotContainsString('--wechat-green:', $common);
        self::assertStringNotContainsString('--wechat-red:', $common);
        self::assertStringNotContainsString('--ds-color-primary:', $common);

        self::assertStringContainsString('Design tokens + generic WeUI patches live in weui.css; flow/order/status primitives live here in common.css.', $common);
    }

    /**
     * 回归守护：前台 flow/order/status 设计层（无 weui.css 兜底）必须常驻 common.css。
     *
     * 2026-06-27 P0：这整套设计层一度从 3 个运行时 CSS 中消失，导致
     * 账户/订单/售后/凭证/登录/支付成功页静默降级（"我的订单"卡片裸文本）。
     * 这些类名一旦缺失，相关页面即裸奔；故钉死关键类的存在性。
     */
    public function testFrontFlowOrderDesignLayerPrimitivesStayDefinedInCommonCss(): void
    {
        $common = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css');

        foreach ([
            '.flow-page',
            '.flow-shell',
            '.flow-topbar',
            '.flow-card',
            '.flow-section',
            '.flow-status',
            '.flow-preview-value',
            '.status-banner__icon',
            '.u-danger-panel',
        ] as $selector) {
            self::assertStringContainsString(
                $selector,
                $common,
                'common.css 必须保留前台 flow/order 设计层关键类（无 weui 兜底，丢失即页面降级）: ' . $selector
            );
        }
    }

    /**
     * 回归守护：支付收银台（cashier）设计层必须常驻 common.css（与 flow/order 层同款保护）。
     *
     * 2026-06-30 审查发现：commit 930d432「slim common.css」删除了整套 payment cashier CSS（~72 行），
     * 但 checkout 支付半屏弹层 partials（gateway_wechat/alipay/jsapi）与网关页仍引用这些类，
     * 致弹层金额/状态/二维码/CTA 裸奔（默认浏览器样式）。按 500 行预算约束：金额复用
     * .checkout-amount、主 CTA 复用 .checkout-pay-button（分组选择器零重复），其余 cashier 小件紧凑补回。
     * 钉死防再次回潮（丢失即金钱路径裸奔）。
     */
    public function testPaymentCashierLayerStaysDefinedInCommonCss(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        // 金额 / 主按钮复用 checkout-* 既有声明（分组选择器，避免重复定义、不破预算）
        self::assertStringContainsString('.checkout-amount,.payment-gateway__amount{', $common, '收银台金额须复用 .checkout-amount 声明');
        self::assertStringContainsString('.checkout-pay-button,.payment-primary-action{', $common, '收银台主 CTA 须复用 .checkout-pay-button 声明');

        // 收银台小件原语补回（无 checkout-* 对应者），防 partials/网关页裸奔
        foreach ([
            '.payment-cashier{',
            '.payment-icon{',
            '.payment-icon.payment-brand-icon{',
            '.payment-gateway__provider{',
            '.payment-gateway__status{',
            '.payment-countdown{',
            '.payment-qr-panel{',
        ] as $selector) {
            self::assertStringContainsString($selector, $common, 'common.css 须定义收银台原语（丢失即支付弹层裸奔）: ' . $selector);
        }
        self::assertStringNotContainsString('.payment-icon-alipay', $common, '字母占位图标底色规则已删除');
        self::assertStringNotContainsString('.payment-icon-wechat', $common, '字母占位图标底色规则已删除');
        self::assertStringNotContainsString('.success-hero__icon', $common, '成功页改用 weui-icon-success 原生图标');
    }

    /**
     * 回归守护：flow 文本三原语在 common.css 自给自足，视图层去耦不再寄生 weui-msg 配套。
     *
     * 2026-06-30 设计系统收编：.flow-headline / .flow-desc / .flow-note 此前在 common.css
     * 无独立字号，必须搭配 weui-msg__title(22/500) / weui-msg__desc(17) 才有样式，漏配即裸奔
     * （publish/poster 实际踩坑）。现把三者收编为自给自足原语（headline/desc 值等价、note 归一
     * 为 muted 14），视图层去掉冗余 weui-msg 配套。本测试钉死：① common.css 三原语带字号；
     * ② 全部用户旅程页面直接采用原生 WeUI msg 标题/说明；账户页按指定 WeUI demo 使用 media-box 标题。
     * 注：flow-actions/flow-btn/flow-form-preview/flow-photo/flow-tab 是 WeUI 库组件钩子
     * （按钮区/上传/预览卡/导航），间距外观本就来自所配 weui 组件，不在文本原语收编范围。
     */
    public function testFlowTextPrimitivesAreSelfSufficientAndDecoupled(): void
    {
        $root = dirname(__DIR__, 2);
        $common = self::compactCss((string) file_get_contents($root . '/assets/css/common.css'));

        // ① common.css 三原语自给自足（自带字号），漏配 weui 也不裸奔
        self::assertMatchesRegularExpression('/\.flow-headline\{[^}]*font-size:22px/', $common, 'flow-headline 须自带字号原语(22px)');
        self::assertMatchesRegularExpression('/\.flow-desc\{[^}]*font-size:17px/', $common, 'flow-desc 须自带字号原语(17px)');
        self::assertMatchesRegularExpression('/\.flow-note\{[^}]*font-size:14px/', $common, 'flow-note 须自带字号原语(14px)');
        self::assertMatchesRegularExpression('/\.flow-note\{[^}]*color:var\(--common-FG-MUTED\)/', $common, 'flow-note 须归一为 muted 次要文本');

        // ② 用户旅程页使用原生 WeUI msg 标题/说明，避免重建自定义文本体系
        $views = [
            'views/pages/poster/page.php',
            'views/pages/voucher/refund.php',
            'views/pages/voucher/claim.php',
            'views/pages/order/list.php',
            'views/pages/buy/success.php',
            'views/pages/after-sales/apply.php',
            'views/pages/auth/wechat.php',
        ];
        // 2026-11-21 前端重构：页级结果区可经 result-card 组件渲染；组件本身仍须使用原生文本原语。
        $resultCardComponent = (string) file_get_contents($root . '/views/components/result-card.php');
        self::assertStringContainsString('class="weui-msg__title', $resultCardComponent, 'result-card 须渲染原生 weui-msg__title');
        self::assertStringContainsString('class="weui-msg__desc', $resultCardComponent, 'result-card 须渲染原生 weui-msg__desc');
        foreach ($views as $rel) {
            $c = (string) file_get_contents($root . '/' . $rel);
            if (strpos($c, "View::component('result-card'") !== false) {
                continue;
            }
            self::assertStringContainsString('class="weui-msg__title', $c, $rel . ' 标题须使用原生 weui-msg__title');
            self::assertStringContainsString('class="weui-msg__desc', $c, $rel . ' 说明须使用原生 weui-msg__desc');
        }

        $account = (string) file_get_contents($root . '/views/pages/account/settings.php');
        self::assertStringContainsString("View::component('page-header'", $account, '账户页顶栏须复用 page-header 组件');
        self::assertStringContainsString("'title' => '我的'", $account, '账户页须使用白顶栏深色标题');
        View::init(['path' => $root . '/views', 'layout' => 'layouts/base']);
        $accountHeader = View::component('page-header', [
            'class' => 'account-header',
            'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
            'title' => '我的',
        ]);
        self::assertStringContainsString('<h1 class="weui-header-title f-black">我的</h1>', $accountHeader, '账户页须使用白顶栏深色标题');
        self::assertStringContainsString('id="account-identity-title" class="weui-media-box__title flow-wrap"', $account, '账户身份须使用 base14 media-box 标题与共享换行原语');
        self::assertStringContainsString('<h2 id="account-next-action-title" class="weui-msg__title">', $account, '账户主任务须使用原生 WeUI msg 标题组件');
        self::assertStringContainsString('<p class="weui-msg__desc account-action-description"', $account, '账户主任务须使用原生 WeUI msg 说明组件');
        self::assertStringContainsString('class="weui-msg__opr-area"', $account, '账户主任务须使用原生 WeUI msg 操作区');
    }

    public function testCheckoutGatewayUsesProviderPageWithoutHalfScreenDialogShim(): void
    {
        $common = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css');

        self::assertStringNotContainsString('.checkout-gateway-mask', $common);
        self::assertStringNotContainsString('.checkout-gateway-sheet', $common);
        self::assertStringContainsString('.payment-gateway-page .flow-content', $common);
    }

    public function testA11yContrastOverridesStayInCommonCss(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));
        foreach ([
            '.home-page.weui-uploader__info,.flow-page.weui-uploader__info{color:var(--common-FG-MUTED);}',
            '.home-page.plan-card.weui-cell__bd.plan-card__flag{color:var(--weui-INFO,#576b95);}',
            '.home-page.plan-card__price{color:var(--common-FG-BRAND);}',
            '.home-page.form-section__tips>span{color:var(--common-FG-MUTED);}',
            '.checkout-order-list.weui-pay-u.title{color:var(--common-FG-MUTED);}',
            '.flow-status[data-status="cancelled"],.flow-status[data-status="refunded"]{background:rgba(250,81,81,0.12);color:#a32626;}',
            '.flow-benefit-timelineh4.recent{color:var(--common-FG-BRAND);}',
            '.flow-benefit-timelinepa{color:var(--weui-INFO);text-decoration:underline;text-underline-offset:2px;}',
        ] as $rule) {
            self::assertStringContainsString($rule, $common, $rule);
        }
    }

    /**
     * 回归守护（2026-07-02）：小屏压缩规则束曾在同步原型时丢失 @media(max-width:380px) 包裹，
     * 被拍平到全宽度生效——admin 指标卡任何宽度都单列、支付方式说明 meta 永久隐藏、
     * 结算行/倒计时条被压缩值覆盖。钉死其归属 380 断点，防止再次拍平。
     * 同时钉住 .weui-select 高度覆盖：冻结版 weui.css 残留 v1 的 height:45px（line-height 56px），
     * 与 .weui-cell 16px padding 基线（总高 56px）不齐，common.css 必须保留 56px 修正。
     */
    public function testSmallScreenCompactionRulesStayInsideNarrowMediaQuery(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        $mediaPos = strpos($common, '@media(max-width:380px){');
        self::assertIsInt($mediaPos, 'common.css 须保留 380px 小屏压缩断点');

        $beforeMedia = substr($common, 0, (int) $mediaPos);
        self::assertStringNotContainsString('.checkout-method__meta{display:none', $beforeMedia, '支付方式说明只允许在 ≤380px 隐藏，不得全宽度隐藏');
        self::assertStringNotContainsString('.admin-metrics{grid-template-columns:1fr', $beforeMedia, 'admin 指标卡单列仅限 ≤380px，桌面须保持 4 列基线');

        self::assertStringContainsString('.weui-select{height:56px;}', $common, '表单下拉 cell 高度须与 56px cell 基线归一（冻结 weui.css 只能在 common.css 覆盖）');
    }

    /**
     * 回归守护（2026-07-03 全站截图审查）：三处生产可复现的视觉破损。
     *
     * ① publish 上传区 flow-upload-grid/flow-photo/flow-upload 骑在 weui-uploader 上，但冻结版
     *    weui.css 的 uploader 是 float + background-image 方案：__files 无 clearfix（float 溢出
     *    flow-card，FAQ 区绕排到加号框旁）、__file 不支持 <img> 子元素、__file-clear 删除按钮
     *    零定义、__input-box 内嵌「添加照片」文字直接叠在伪元素十字上。common.css 必须 flex 化
     *    该网格并补 img/删除钮样式（第四起裸奔类事故，前科：wxp-*、half-screen-dialog、cashier）。
     * ② flow-label 设计为 textarea 全宽顶标签（见 testFlowFormFieldShellsFullyConvergedToWeuiFlat），
     *    但缺 flex-basis:100%，在 weui-cell flex 行内塌成并排——「全文描述/说明/退款原因」悬在
     *    placeholder 左侧粘连成一团（publish/after-sales/voucher-refund 三页同病）。
     * ③ 订单列表筛选 tab：weui-navbar 冻结基线自带 z-index:500，滚动时压过 flow-topbar(z-index:10)
     *    文字互相穿透，须在 common.css 降位到顶栏之下。
     * ④ 订单列表可点卡片是 a.weui-media-box；冻结 weui.css 不给 a 设 display:block，
     *    内联锚点包 h4/p 时 padding 与 :before 发丝线塌掉，卡片叠在一起。
     */
    public function testFlowUploaderTextareaLabelAndTabsLayerStayDefined(): void
    {
        $root = dirname(__DIR__, 2);
        $common = (string) file_get_contents($root . '/assets/css/common.css');
        $compact = self::compactCss($common);

        // ① 上传区：flex 化断 float 绕排 + img 填充 + 删除钮 + 内嵌文字视觉隐藏
        self::assertMatchesRegularExpression('/\.flow-upload-grid\{[^}]*display:flex/', $compact, 'flow-upload-grid 须 flex 化（weui uploader float 无 clearfix，溢出 flow-card 致 FAQ 绕排）');
        self::assertMatchesRegularExpression('/\.flow-photo img\{[^}]*object-fit:cover/', $common, 'flow-photo 内 <img> 须约束填充（weui uploader 原生为 background 方案，不管 img 子元素）');
        self::assertStringContainsString('.weui-uploader__file-clear', $common, '删除照片按钮在冻结 weui.css 零定义，common.css 须补样式');
        self::assertMatchesRegularExpression('/\.is-visually-hidden,/', $common, 'is-visually-hidden 须全局隐藏（公开页 honeypot / 登录协议标题不在 home-page 根上）');
        self::assertMatchesRegularExpression('/\.flow-page \.is-visually-hidden/', $common, 'is-visually-hidden 须同时服务 home/flow 两 scope');

        // ② textarea 全宽顶标签
        self::assertMatchesRegularExpression('/\.flow-label:not\(\.weui-cell__hd\)\{[^}]*flex-basis:100%/', $compact, 'flow-label 顶标签须全宽（否则与 textarea 并排粘连）');
        self::assertMatchesRegularExpression('/\.flow-page \.form-field\{[^}]*flex-wrap:wrap/', $common, 'flow 表单 cell 须允许换行以承载全宽顶标签');

        // ③ 订单列表筛选 tab 层级
        self::assertMatchesRegularExpression('/\.flow-page \.weui-navbar\{[^}]*z-index:1;/', $common, '筛选 tab 须降到 sticky 顶栏(z-index:10)之下（weui-navbar 冻结基线自带 500）');

        // ④ 订单列表可点卡片须成块，padding 与发丝线才生效；排除详情页 flow-row 交付行
        self::assertStringContainsString('.flow-pagea.weui-media-box:not(.flow-row){display:block;}', $compact, 'a.weui-media-box 须 display:block（冻结 weui 未设，内联锚点会塌掉 padding 与发丝线）');
    }

    /**
     * 回归守护（2026-09-28）：原生 <dialog> 经 showModal() 打开时，UA 样式
     * dialog:modal{max-width/max-height:calc(100% - 6px - 2em)} 会把 .weui-gallery
     * 截成比视口小一圈（右侧/底部露出页面，预览层非全屏）。common.css 的
     * dialog.weui-gallery[open] 必须重置 max-width/max-height 为 none，
     * 让 weui.css 的 fixed + inset:0 拉满视口；overflow:auto 同理须压成 hidden。
     * 可交付打磨：底部操作栏须吃 safe-area-inset-bottom（home 指示条不压删除钮）、
     * 按钮须有 :active/:focus-visible 态、缩略图 role=button 须有焦点可见性。
     * 预览层不放置可见关闭钮（点大图关闭，对齐 WeUI demo 的 hidden_abs 惯例）。
     */
    public function testPhotoGalleryDialogResetsModalMaxSize(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertMatchesRegularExpression('/dialog\.weui-gallery\[open\]\{[^}]*max-width:none/', $common, 'gallery dialog 须重置 UA modal max-width 才能全屏');
        self::assertMatchesRegularExpression('/dialog\.weui-gallery\[open\]\{[^}]*max-height:none/', $common, 'gallery dialog 须重置 UA modal max-height 才能全屏');
        self::assertMatchesRegularExpression('/dialog\.weui-gallery\[open\]\{[^}]*overflow:hidden/', $common, 'gallery dialog 须压掉 UA modal overflow:auto，防边缘露滚动条');
        self::assertMatchesRegularExpression('/\.weui-gallery__img\{[^}]*bottom:calc\(60px\+env\(safe-area-inset-bottom\)\)/', $common, '大图须避开底部操作栏 + home 指示条安全区');
        self::assertStringContainsString('.weui-gallery__opr{padding-bottom:env(safe-area-inset-bottom);}', $common, '操作栏须吃下底部安全区，删除钮不被 home 指示条压住');
        self::assertStringNotContainsString('.weui-gallery__close{', $common, 'common.css 不得再定义可见关闭钮样式');
        self::assertStringContainsString('.weui-gallery__del:active{background:rgba(255,255,255,.08);}', $common, '删除钮须有 :active 按压反馈');
        self::assertStringContainsString('.weui-gallery__del:focus-visible{outline:2pxsolid#fff;outline-offset:-2px;}', $common, '删除钮须有键盘焦点可见性');
        self::assertStringContainsString('.weui-uploader__file:focus-visible{outline:2pxsolidvar(--weui-BRAND)', $common, '缩略图 role=button 须有键盘焦点可见性');
        self::assertStringContainsString('.uploader-status.weui-loading', $common, '上传中状态条须承载 WeUI loading 动效');
    }

    public function testCommonCssStaysWithinLineBudget(): void
    {
        $root = dirname(__DIR__, 2);
        $common = (string) file_get_contents($root . '/assets/css/common.css');
        $lineCount = substr_count($common, "\n") + ($common === '' || substr($common, -1) === "\n" ? 0 : 1);

        self::assertLessThanOrEqual(500, $lineCount, 'assets/css/common.css must stay at or below 500 lines');
    }

    public function testRuntimeLongTextCanWrapOnMobile(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('.flow-page.flow-carda,.flow-page.flow-cardb,.flow-page.flow-sectiona,.flow-page.flow-sectionb,.flow-page.weui-media-box__desca{min-width:0;overflow-wrap:anywhere;word-break:break-word;}', $common);
        self::assertStringContainsString('body.app-static-page.weui-cell__ft{flex:01auto;max-width:54%;min-width:0;white-space:normal;overflow-wrap:anywhere;word-break:break-word;line-height:1.45;}', $common);
        self::assertStringContainsString('body.app-static-page.flow-contentsection>div,body.app-static-page.flow-contentcode{overflow-wrap:anywhere;word-break:break-word;white-space:normal;}', $common);
        self::assertStringContainsString('.visual-page.flow-row-main,.visual-page.weui-media-box__desc,.visual-page.weui-media-box__desca{min-width:0;overflow-wrap:anywhere;word-break:break-word;}', $common);
    }

    public function testMobileAdminSmallActionsKeepWechatTouchTarget(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('@media(max-width:768px){', $common);
        self::assertStringContainsString('.admin-btn--sm.weui-btn{min-height:44px;padding:10px12px;}', $common);
    }

    public function testSharedInteractiveTargetsKeepWechatTouchMinimum(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));
        foreach ([
            '.admin-nav__brand{display:flex;min-height:44px;',
            '.admin-filter__item.weui-navbar__item{box-sizing:border-box;min-width:0;min-height:44px;',
            '.admin-input.weui-input,.admin-textarea.weui-textarea,.admin-input.weui-select{box-sizing:border-box;width:100%;min-height:44px;',
            '.admin-btn.weui-btn{display:inline-flex;min-width:72px;min-height:44px;',
            '.admin-page.admin-btn:focus,.admin-page.admin-input:focus,.admin-login-page.admin-btn:focus,.admin-login-page.admin-input:focus{outline:2pxsolidvar(--weui-INFO);outline-offset:2px;}',
            '.admin-more-filterssummary,.admin-health-detailssummary{display:flex;min-height:44px;',
            '.home-page.home-form.form-input,.home-page.home-form.weui-select{box-sizing:border-box;height:44px;min-height:44px;line-height:24px;}',
            '.flow-page.form-input,.flow-page.form-select,.flow-page.weui-input:not([type=hidden]),.flow-page.weui-select{box-sizing:border-box;min-height:44px;}',
            '.home-page.selector-label,.home-page.plan-label,.checkout-method,.faq-question{min-height:44px;}',
            '.home-page.agreement-fielda,.flow-page.agreement-fielda,.weui-footer__link,.sitemap-toc-link,.sitemap-hero-link,.sitemap-introa,.admin-health-detailsa{display:inline-flex;min-height:44px;align-items:center;}',
            '.flow-page.weui-form-radio+label{display:inline-flex;box-sizing:border-box;min-height:44px;align-items:center;justify-content:center;}',
            '.flow-page.weui-form-radio:focus-visible+label{outline:2pxsolidvar(--weui-BRAND);outline-offset:2px;}',
            '.weui-footer__link{min-width:44px;justify-content:center;}',
            'button.picker-button{-webkit-appearance:none;appearance:none;margin:0;border:0;background:transparent;font:inherit;}',
        ] as $rule) {
            self::assertStringContainsString($rule, $common);
        }

        self::assertStringContainsString('.agreement-fielda,', $common);
    }

    public function testSharedAccountPrimitivesKeepLongContentFocusAndHeaderTouchTargets(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('.flow-wrap{display:block;min-width:0;overflow:visible;text-overflow:clip;white-space:normal;overflow-wrap:anywhere;word-break:break-word;-webkit-line-clamp:unset;}', $common, '长昵称、完整客服微信号与三位数记录数量必须可换行');
        self::assertStringContainsString('.flow-pagea:focus-visible,.flow-pagebutton:focus-visible,.flow-pagesummary:focus-visible{outline:2pxsolidvar(--weui-INFO);outline-offset:2px;}', $common, '账户链接、命令与 disclosure 须保留可见键盘焦点');
        self::assertStringContainsString('.weui-cells_checkbox.weui-check:focus-visible+.weui-icon-checked{outline:2pxsolidvar(--weui-BRAND);outline-offset:2px;}', $common, '隐藏 checkbox 的焦点须投射到可见 indicator');
        self::assertStringContainsString('.weui-header.weui-header-left,.weui-header.weui-header-right{top:1px}', $common);
        self::assertStringContainsString('min-width:44px;min-height:44px;align-items:center;justify-content:center;', $common, 'base9 header actions 须满足 44px 触控目标');
    }

    public function testWeuiToptipsFlushToViewportEdges(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('.weui-toptips{top:0;left:0;right:0;width:auto;margin:0;box-sizing:border-box;}', $common);
    }

    public function testHomeAgreementPanelKeepsReadableNativeLayout(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('.home-page.agreement-field{box-sizing:border-box;padding:8px4px;}', $common);
        self::assertStringNotContainsString('.home-page.agreement-field{box-sizing:border-box;padding:14px;background:', $common);
        self::assertStringContainsString('.home-page.agreement-field.weui-agree{display:block;box-sizing:border-box;width:100%;padding:0;font-size:14px;line-height:1.6;}', $common);
        self::assertStringNotContainsString('.home-page.agreement-field.weui-agree{display:flex;box-sizing:border-box;width:100%;padding:0;font-size:14px;}', $common);
        self::assertStringContainsString('.home-page.agreement-field.weui-agree+.weui-agree{margin-top:4px;}', $common);
        self::assertStringContainsString('.home-page.agreement-fieldlabel{display:inline;align-items:flex-start;box-sizing:border-box;min-width:44px;', $common);
        self::assertStringNotContainsString('.home-page.agreement-fieldlabel{display:flex;align-items:flex-start;gap:6px;box-sizing:border-box;min-width:44px;min-height:44px;', $common);
        self::assertStringContainsString('.flow-page.agreement-fieldlabel{display:inline-flex;align-items:flex-start;gap:6px;box-sizing:border-box;min-width:44px;min-height:44px;', $common);
        self::assertStringContainsString('.home-page.agreement-field.weui-agree>.weui-agree__text{display:inline;}', $common);
        self::assertStringContainsString('.home-page.agreement-field.weui-agree__text{min-width:0;max-width:72ch;', $common);
        self::assertStringContainsString('.home-page.agreement-field.weui-agree__texta,.flow-page.agreement-field.weui-agree__texta{color:var(--weui-INFO);text-decoration:underline;text-underline-offset:2px;}', $common);
    }

    public function testAllRuntimeLinksUseNormalFontWeight(): void
    {
        $root = dirname(__DIR__, 2);
        $common = self::compactCss((string) file_get_contents($root . '/assets/css/common.css'));
        $phonePoster = self::compactCss((string) file_get_contents($root . '/views/pages/poster/phone.php'));

        self::assertStringContainsString('a{font-weight:400;}', $common);
        self::assertStringNotContainsString('a,a*{font-weight:', $common, '普通链接规则不得压平组件后代的文字层级');
        self::assertStringNotContainsString('a{font-weight:400!important;}', $common, '组件级链接权重须能正常覆盖普通链接');
        self::assertMatchesRegularExpression('/\.ph-cta__phonea\{[^}]*font-weight:400;/', $phonePoster);
        self::assertDoesNotMatchRegularExpression('/\.ph-cta__phonea\{[^}]*font-weight:(?:bold|[5-9]00);/', $phonePoster);
    }

    public function testHomeFooterLegalLinksHaveNoSeparators(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('.home-page.home-footer.weui-footer__link::before{display:none}', $common);
    }

    public function testDesignLawFreezesWeuiCssAndRecordsFallbackOrder(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertSame('4457d2f3f0f05a96a4e90c64996fd0e3b48eddb14cf0232e33edeef0f3bf8985', hash_file('sha256', $root . '/assets/home/dist/weui.js'));
        $requiredFrozenVendorCss = [
            'assets/home/dist/weui.css' => 'c6a31c9e1d5934c4cab5b915585c3e990f0cbf89effd250157fcafc6650bbbef',
            'assets/home/dist/weuix.css' => '4eaa5b9b10118da96b23716646c5493ed2bde9883bb8930802ba330d1c3d4098',
            'assets/weui/css/weui.css' => '80e7775c8c3964f38121d79c107840ac607be6f6428e4f0ea23acbd0b02b1be0',
            'assets/weui/css/weuix.css' => '9f5fbeeef1d1188f4caf43c8d6373e76bdce17587168f2b46dce15f1ff7e7624',
        ];
        $knownVendorCss = $requiredFrozenVendorCss;
        $actualVendorCss = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/assets', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            if (strpos($file->getPathname(), '/src/') !== false) {
                continue;
            }
            if (!in_array($file->getFilename(), ['weui.css', 'weuix.css'], true)) {
                continue;
            }
            $actualVendorCss[] = substr($file->getPathname(), strlen($root) + 1);
        }
        sort($actualVendorCss);

        self::assertSame([], array_values(array_diff($actualVendorCss, array_keys($knownVendorCss))), 'Design Law only permits the known frozen weui.css / weuix.css files');
        foreach ($requiredFrozenVendorCss as $relative => $sha256) {
            self::assertSame($sha256, hash_file('sha256', $root . '/' . $relative), $relative . ' is frozen by Design Law');
        }
        foreach (['assets/weui-v2', 'assets/weui-v3', 'assets/weui-v4'] as $removedPackage) {
            self::assertDirectoryDoesNotExist($root . '/' . $removedPackage, $removedPackage . ' is a removed legacy package');
        }
    }

    public function testFrontendViewportsDoNotDisableZoom(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = array_merge(
            glob($root . '/views/**/*.php') ?: [],
            glob($root . '/views/**/**/*.php') ?: [],
            glob($root . '/public/**/*.html') ?: [],
            glob($root . '/public/**/**/*.html') ?: [],
            [$root . '/sitemap.html']
        );

        foreach (array_unique($paths) as $path) {
            $relative = substr($path, strlen($root) + 1);
            $contents = (string) file_get_contents($path);
            self::assertStringNotContainsString('user-scalable', $contents, $relative . ' must allow browser zoom');
            self::assertStringNotContainsString('maximum-scale=1', $contents, $relative . ' must allow browser zoom');
        }
    }

    public function testHomePageDoesNotInterceptIosZoomGestures(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/home.js');

        self::assertStringNotContainsString('gesturestart', $script);
        self::assertStringNotContainsString('gesturechange', $script);
        self::assertStringNotContainsString('gestureend', $script);
    }

    public function testA4PosterPhotoStripConsumesColumnVariable(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/poster/a4.php');

        self::assertStringContainsString('--strip-cols', $view);
        self::assertStringContainsString('grid-template-columns: repeat(var(--strip-cols), minmax(0, 1fr));', $view);
    }

    public function testIssueResolutionSharedTouchAndAdminViewportRules(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        self::assertStringContainsString('.publish-photo-remove{width:44px!important;height:44px!important;', $common);
        self::assertStringContainsString('.order-detail-refresh{box-sizing:border-box;min-height:44px;', $common);
        self::assertStringContainsString('.flow-benefit-timelinepa{display:inline-flex;min-width:44px;min-height:44px;', $common);
        self::assertStringContainsString('.admin-login{box-sizing:border-box;min-height:100dvh;', $common);
        self::assertStringContainsString('.admin-login__card{box-sizing:border-box;', $common);
        self::assertStringContainsString('.admin-filter--system.weui-navbar{grid-template-columns:repeat(4,minmax(0,1fr))}', $common);
        self::assertStringContainsString('.admin-nav__link.weui-cell{box-sizing:border-box;min-width:0;', $common);
        self::assertStringContainsString('output#adminFeedback.weui-toptips.weui-toptips_visible{display:block;}', $common);
        self::assertMatchesRegularExpression('/\.flow-title\{[^}]*min-width:0[^}]*overflow-wrap:anywhere;[^}]*\}/', $common);
        self::assertStringContainsString('.legal-table-scroll{max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;', $common);
        self::assertStringContainsString('.legal-table-scroll>.doc-table{min-width:560px;', $common);
        self::assertStringContainsString('.legal-table-scroll--wide>.doc-table{min-width:720px;', $common);
        self::assertStringContainsString('.legal-inline-link{display:inline-flex;min-height:44px;align-items:center;', $common);
        self::assertStringContainsString('.legal-footer-links{display:flex;flex-wrap:wrap;justify-content:center;', $common);
        self::assertStringContainsString('.legal-pageh2[id],.legal-pageh3[id],.legal-pageh4[id]{scroll-margin-top:12px;', $common);
        self::assertStringContainsString('.legal-page{background:var(--weui-BG-1,#f7f7f7);color:var(--weui-FG-0);}', $common);
        self::assertStringContainsString('.legal-page.flow-shell{max-width:40em;}', $common);
        self::assertStringContainsString('.legal-page.flow-content>.weui-article{margin:0;padding:16px;border-radius:var(--card-radius);background:var(--weui-BG-2,#fff);}', $common);
        self::assertStringContainsString('@mediaprint{.legal-page.weui-footer,.legal-page.weui-articleh1.flow-headline+p{display:none;}', $common);
        self::assertStringContainsString('.publish-city-confirm,.publish-photo-retry,[data-photo-retry],#retryPreviewImage,button.picker-button{box-sizing:border-box;min-width:44px;min-height:44px;', $common);
        self::assertStringContainsString('button.picker-button{-webkit-appearance:none;appearance:none;margin:0;border:0;background:transparent;font:inherit;}', $common);
        self::assertStringContainsString('.flow-page.weui-header{box-sizing:border-box;min-height:48px;', $common, '内页顶栏高度须对齐首页 nav 48px');
        self::assertStringContainsString('.flow-page.weui-header.weui-header-title,.flow-page.weui-headerh1{height:auto;min-height:44px;line-height:44px;color:var(--weui-FG-0);font-size:17px;font-weight:600}', $common, '内页顶栏标题须对齐首页 17/600 与 FG-0');
        self::assertStringContainsString('.flow-page.weui-cells,.flow-page.weui-panel,.flow-page.weui-form-preview,.flow-page.weui-grids,', $common, '内页分组须与首页同款 8px 白卡圆角');
    }

    public function testPublicPosterImagesAreConstrainedOnMobile(): void
    {
        $common = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));
        $weui = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/weui/css/weui.css'));
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/poster/page.php');

        self::assertStringContainsString('.visual-page.poster-photoimg{display:block;width:100%;height:100%;object-fit:contain;}', $common);
        self::assertStringNotContainsString('.visual-page.poster-photoimg{display:block;width:100%;height:100%;object-fit:contain;}', $weui);
        self::assertStringContainsString('$shareUrlHtml = str_replace', $view);
        self::assertStringContainsString('class="poster-share__url flow-preview-value"', $view);
        self::assertStringContainsString('View::trustedHtml($shareUrlHtml)', $view);
    }

    public function testPublicHtmlHasDoctypeLangAndNoEmptyIds(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = array_merge(
            glob($root . '/public/**/*.html') ?: [],
            glob($root . '/public/**/**/*.html') ?: []
        );

        foreach (array_unique($paths) as $path) {
            $relative = substr($path, strlen($root) + 1);
            $contents = ltrim((string) file_get_contents($path));
            self::assertStringStartsWith('<!doctype html>', strtolower(substr($contents, 0, 15)), $relative . ' must use standards mode');
            self::assertMatchesRegularExpression('/<html\s+[^>]*lang=["\']zh-CN["\']/i', $contents, $relative . ' must declare zh-CN language');
            self::assertStringNotContainsString('id=""', $contents, $relative . ' must not contain empty ids');
        }
    }

    public function testPrivateStaticErrorPagesAreNoindexed(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 2) . '/public/404-cant-visit-others.html');

        self::assertStringContainsString('<meta name="description"', $contents);
        self::assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $contents);
    }

    public function testRedirectStaticPagesAreNoindexed(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (glob($root . '/public/redirect/*.html') ?: [] as $path) {
            $relative = substr($path, strlen($root) + 1);
            $contents = (string) file_get_contents($path);
            self::assertStringContainsString('<meta name="description"', $contents, $relative);
            self::assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $contents, $relative);
        }
    }

    public function testPublicHtmlHasSingleH1(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = array_merge(
            glob($root . '/public/**/*.html') ?: [],
            glob($root . '/public/**/**/*.html') ?: []
        );

        foreach (array_unique($paths) as $path) {
            $relative = substr($path, strlen($root) + 1);
            $contents = (string) file_get_contents($path);
            preg_match_all('/<h1\b/i', $contents, $matches);
            self::assertCount(1, $matches[0], $relative . ' must have exactly one h1');
        }
    }

    public function testA4PosterHasResponsiveScreenPreview(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/poster/a4.php');

        self::assertStringContainsString('@media screen and (max-width: 840px)', $contents);
        self::assertStringContainsString('width: calc(100vw - 16px)', $contents);
        self::assertStringContainsString('@media print', $contents);
    }

    public function testViewsHaveNoStyleBlocksExceptIntentionalInline(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        foreach ($this->collectViewFiles($root) as $path) {
            $relative = substr($path, strlen($root) + 1);
            $allowed = in_array($relative, self::INTENTIONAL_INLINE_STYLE_PATHS, true);
            foreach ($this->templateDocument($path)->getElementsByTagName('style') as $style) {
                $location = $relative . ':' . $style->getLineNo();
                if (!$allowed) {
                    $violations[] = $location . ' 含禁止的 <style> 块；请使用 assets/css/common.css';
                } elseif (preg_match('~\A\s*/\*\s*@intentional-inline:\s*(?!\*/)\S(?:[^*]|\*(?!/))*\*/~', $style->textContent) !== 1) {
                    $violations[] = $location . ' 的 <style> 块缺少开头的 @intentional-inline 及原因';
                }
            }
        }

        self::assertSame([], $violations, "视图 <style> 块违例：\n" . implode("\n", $violations));
    }

    /**
     * 自包含 share-target 页（不加载 common.css）若渲染 PV 追踪像素，
     * 必须在自己的内联 <style> 里带 .is-tracking-pixel 视觉隐藏规则——
     * 否则 track.php 异常时长截图/打印底部会出现裸 broken-image 图标，污染分享主视觉。
     * （2026-07-03 手机海报整改 G14 钉入；base layout 页面由 common.css 统一隐藏。）
     */
    public function testSelfContainedShareTargetsHideTrackingPixelInline(): void
    {
        $root = dirname(__DIR__, 2);
        $common = (string) file_get_contents($root . '/assets/css/common.css');
        self::assertStringContainsString('.is-tracking-pixel{', $common, 'base-layout pages render PV pixels and common.css must hide them');

        $selfContainedShareTargets = [
            'views/pages/poster/phone.php',
        ];

        foreach ($selfContainedShareTargets as $relative) {
            $contents = (string) file_get_contents($root . '/' . $relative);
            if (strpos($contents, 'is-tracking-pixel') === false) {
                continue; // 页面不渲染追踪像素则无需隐藏规则
            }
            self::assertMatchesRegularExpression(
                '/\.is-tracking-pixel\s*\{[^}]*\}/s',
                $contents,
                $relative . ' 渲染追踪像素但内联 <style> 缺 .is-tracking-pixel 隐藏规则（自包含页不加载 common.css）'
            );
        }
    }

    public function testViewsHaveNoInlineStyleAttributesExceptCssVariable(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        foreach ($this->collectViewFiles($root) as $path) {
            $relative = substr($path, strlen($root) + 1);
            if (in_array($relative, self::INTENTIONAL_INLINE_STYLE_PATHS, true)) {
                continue;
            }

            $xpath = new DOMXPath($this->templateDocument($path));
            foreach ($xpath->query('//*[@style]') as $element) {
                $style = $element->getAttribute('style');
                if (!self::containsOnlyCssCustomProperties($style)) {
                    $violations[] = $relative . ':' . $element->getLineNo() . ' style="' . $style . '"';
                }
            }
        }

        self::assertSame([], $violations, "视图 style 属性只允许 CSS 自定义属性：\n" . implode("\n", $violations));
    }

    private function templateDocument(string $path): DOMDocument
    {
        $source = file_get_contents($path);
        self::assertNotFalse($source, $path . ' 无法读取');
        $markup = substr($path, -4) === '.php' ? self::literalPhpMarkup($source) : $source;
        return $this->parseTemplateMarkup($markup, $path);
    }

    private static function literalPhpMarkup(string $source): string
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $output = (new NodeFinder())->find($parser->parse($source) ?? [], static function (Node $node): bool {
            return $node instanceof InlineHTML || $node instanceof Echo_ || $node instanceof Print_;
        });

        $markup = '';
        $line = 1;
        foreach ($output as $node) {
            $outputLine = max($line, $node->getStartLine());
            $markup .= str_repeat("\n", $outputLine - $line);
            if ($node instanceof InlineHTML) {
                $fragment = $node->value;
            } elseif ($node instanceof Echo_) {
                $fragment = implode('', array_map([self::class, 'literalOutput'], $node->exprs));
            } else {
                $fragment = self::literalOutput($node->expr);
            }
            $markup .= $fragment;
            $line = $outputLine + substr_count($fragment, "\n");
        }

        return $markup;
    }

    private static function literalOutput(Expr $expression): string
    {
        if ($expression instanceof String_) {
            return $expression->value;
        }
        if ($expression instanceof Concat) {
            return self::literalOutput($expression->left) . self::literalOutput($expression->right);
        }
        return '';
    }

    private function parseTemplateMarkup(string $markup, string $path): DOMDocument
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<meta charset="utf-8">' . $markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), $path);
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//textarea|//title|//xmp|//iframe|//noembed|//noframes|//plaintext') as $textElement) {
            $textElement->textContent = '';
        }
        return $document;
    }

    public function testTemplateMarkupIncludesLiteralPhpOutputAndIgnoresText(): void
    {
        $source = <<<'PHP'
<?php
$unused = '<style>i{color:green}</style>';
echo '<style>i{color:red}</style>';
?>
<?= '<i style="color:blue"></i>' ?>
<textarea><style>i{color:green}</style><i style="color:green"></i></textarea>
PHP;
        $document = $this->parseTemplateMarkup(self::literalPhpMarkup($source), 'PHP template fixture');
        $xpath = new DOMXPath($document);
        self::assertCount(1, $document->getElementsByTagName('style'));
        self::assertCount(1, $xpath->query('//*[@style]'));
        self::assertSame('color:blue', $xpath->evaluate('string(//*[@style]/@style)'));
    }

    public function testCssCustomPropertiesCanContainNestedValuesAndComments(): void
    {
        $style = '--image: url("data:image/svg+xml;a;b"); --label: "a;b"; --escaped: a\;b; --list/**/: [a;b]; --map: {a:b;c:d}';
        self::assertTrue(self::containsOnlyCssCustomProperties($style));
        self::assertFalse(self::containsOnlyCssCustomProperties($style . '; color: red'));
        self::assertFalse(self::containsOnlyCssCustomProperties('--x:f(/*(*/);color:red;--y:0/*)*/'));
    }

    private static function containsOnlyCssCustomProperties(string $style): bool
    {
        $separator = <<<'PATTERN'
~
(?: (?&quoted) | (?&comment) | (?&block) | \\. ) (*SKIP)(*F) | ;
(?(DEFINE)
    (?<quoted> "(?: \\. | [^"\\] )*+" | '(?: \\. | [^'\\] )*+' )
    (?<comment> /\* (?: [^*] | \* (?!/) )*+ \*/ )
    (?<block> \( (?&value)*+ \) | \[ (?&value)*+ \] | \{ (?&value)*+ \} )
    (?<value> (?&quoted) | (?&comment) | (?&block) | \\. | / (?!\*) | [^()\[\]{}"'\\/] )
)
~sx
PATTERN;
        $property = <<<'PATTERN'
~\A--(?: [a-zA-Z0-9_\x{80}-\x{10FFFF}-] | \\(?: [a-fA-F0-9]{1,6} (?: \r\n | [ \t\r\n\f] )? | [^\r\n\fa-fA-F0-9] ) )+
    (?: [ \t\r\n\f]+ | /\* (?: [^*] | \* (?!/) )*+ \*/ )* :~ux
PATTERN;
        $hasDeclaration = false;
        foreach (preg_split($separator, $style) ?: [] as $declaration) {
            $declaration = preg_replace('~\A(?:[ \t\r\n\f]+|/\*(?:[^*]|\*(?!/))*+\*/)*~', '', $declaration);
            if ($declaration === '') {
                continue;
            }
            if (preg_match($property, $declaration ?? '') !== 1) {
                return false;
            }
            $hasDeclaration = true;
        }
        return $hasDeclaration;
    }

    /**
     * 管理后台 CSS 契约（2026-06-10：admin.css 永久退役）。
     *
     * admin 与前台共用 WeUI 单文件包 + assets/css/common.css，后台自有选择器必须
     * 使用 admin-* scope；禁止恢复 admin/assets/css/admin.css、PureCSS/Bootstrap/Tailwind
     * 和旧 Birchline 基础类（.btn/.table/.tabs/.field/.badge/.kpi 等）。
     */
    public function testAdminUsesWeuiAndCommonCssRuntime(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertFileDoesNotExist(
            $root . '/admin/assets/css/admin.css',
            'admin/assets/css/admin.css 已永久退役，不得恢复为运行时样式'
        );

        $commonCss = (string) file_get_contents($root . '/assets/css/common.css');
        foreach (['.admin-page', '.admin-login-page', '.admin-shell', '.admin-list', '.admin-compensation-grids'] as $needle) {
            self::assertStringContainsString($needle, $commonCss, 'common.css 必须提供后台 admin-* scope: ' . $needle);
        }
        foreach (['body.dashboard-page', 'dash-tabbar', '.app-shell', '.kpi-strip', '.tabs__item', '.dialog__actions'] as $needle) {
            self::assertStringNotContainsString($needle, $commonCss, 'common.css 不应保留旧后台选择器: ' . $needle);
        }

        $header = (string) file_get_contents($root . '/admin/views/layout/header.php');
        $notice = (string) file_get_contents($root . '/admin/views/auth/notice.php');
        foreach (['/app/assets/weui/css/weui.css', '/app/assets/weui/css/weuix.css', '/app/assets/css/common.css'] as $href) {
            self::assertStringContainsString($href, $header, 'admin header 必须加载 ' . $href);
            self::assertStringContainsString($href, $notice, 'admin notice 必须加载 ' . $href);
        }
        // 严格守护：admin 布局 CSS 引入顺序必须 weui → weuix → common 且恰好 3 个
        //（禁 extraCss / 页面级 runtime CSS），与前台 layout（testFrontendRuntimeCssLinksAreWeuiThenCommonOnly）享同级保护。
        foreach (['admin/views/layout/header.php' => $header, 'admin/views/auth/notice.php' => $notice] as $adminRel => $adminHtml) {
            preg_match_all('/<link\\s+[^>]*rel=["\']stylesheet["\'][^>]*href=["\']([^"\']+)["\']/i', $adminHtml, $adminCssMatches);
            $adminHrefs = array_map(
                static function (string $href): string {
                    return preg_replace('/\\?v=.*$/', '', $href) ?: $href;
                },
                $adminCssMatches[1]
            );
            self::assertCount(3, $adminHrefs, $adminRel . ' 必须恰好加载 3 个 CSS：weui + weuix + common（禁 extraCss / 页面级 runtime CSS）');
            self::assertStringContainsString('weui/css/weui.css', $adminHrefs[0], $adminRel . ' 第一应加载 weui.css');
            self::assertStringContainsString('weui/css/weuix.css', $adminHrefs[1], $adminRel . ' 第二应加载 weuix.css');
            self::assertStringContainsString('css/common.css', $adminHrefs[2], $adminRel . ' 第三应加载 common.css');
        }
        foreach (['/app/admin/assets/css/admin.css', '/app/assets/purecss/', 'bootstrap', 'tailwind'] as $needle) {
            self::assertStringNotContainsString($needle, $header, 'admin header 不得加载旧/第三方 CSS: ' . $needle);
            self::assertStringNotContainsString($needle, $notice, 'admin notice 不得加载旧/第三方 CSS: ' . $needle);
        }
        self::assertStringContainsString('<body class="admin-page">', $header);
        self::assertStringContainsString('<body class="admin-login-page">', $notice);

        // admin 可使用 WeUI 公开组件类，但不得回潮旧 Birchline 基础类或 PureCSS。
        $forbiddenPatterns = [
            'class="pure-', "class='pure-", 'class=\"pure-', 'pure-button', 'pure-form', 'pure-table', 'pure-menu',
            'class="btn', "class='btn", 'class="table"', "class='table'", 'class="tabs', "class='tabs",
            'class="field', "class='field", 'class="badge', "class='badge", 'class="kpi', "class='kpi",
            'app-shell', 'app-sidebar', 'app-main', 'app-header', 'class="dialog__actions', "class='dialog__actions",
            'table-scroll', 'empty-state', 'notice-shell', 'notice-card',
        ];
        $adminFiles = [];
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/admin/views', \FilesystemIterator::SKIP_DOTS));
        foreach ($iter as $f) {
            /** @var \SplFileInfo $f */
            if ($f->getExtension() === 'php') {
                $adminFiles[] = $f->getPathname();
            }
        }
        foreach (['components.js', 'pages/orders.js', 'pages/refund.js', 'pages/system.js'] as $jsRel) {
            $jsPath = $root . '/admin/assets/js/' . $jsRel;
            if (is_file($jsPath)) {
                $adminFiles[] = $jsPath;
            }
        }
        $violations = [];
        foreach ($adminFiles as $path) {
            $content = (string) file_get_contents($path);
            foreach ($forbiddenPatterns as $needle) {
                if (strpos($content, $needle) !== false) {
                    $rel = ltrim(str_replace($root, '', $path), '/');
                    $violations[] = $rel . ' 含禁用类: ' . $needle;
                }
            }
        }
        self::assertSame([], $violations,
            "admin 视图/JS 含 PureCSS/WeUI 私有类，违反 Birchline 契约：\n  " . implode("\n  ", $violations));
    }

    public function testHomeHeroKeepsPurchaseAsItsOnlyTask(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/home/index.php');
        $css = (string) file_get_contents($root . '/assets/css/common.css');

        $this->assertStringNotContainsString('id="heroLocation"', $view);
        $this->assertStringNotContainsString('城区覆盖查询', $view);
        $this->assertStringContainsString('去确认订单', $view);
        $this->assertStringNotContainsString('backdrop-filter:', $css);
    }

    /**
     * P2 表单统一：必填标记收敛为单一可访问原语。
     *
     * home（form-*）与 flow（flow-*）原各有一套必填标记：home 裸红星 "*"、
     * publish 灰字 "必填"。收敛为同一红星 .required + aria-label="必填"，
     * 既是「一套设计系统 / one of everything」，又满足「可达性非可选」
     * （屏幕阅读器读出"必填"而非"星号"）。
     */
    public function testRequiredFieldMarkerIsUnifiedAccessiblePrimitive(): void
    {
        $root = dirname(__DIR__, 2);
        $common = (string) file_get_contents($root . '/assets/css/common.css');
        $home = (string) file_get_contents($root . '/views/pages/home/index.php');

        // .required 须为 home/flow 共享原语（同一条规则被两个 scope 消费，符合 common.css 选择器须页面 scope 的守卫）
        self::assertStringContainsString('.home-page .required,.flow-page .required{color:var(--weui-RED-100);}', $common, 'common.css 必须提供 home/flow 共享的 .required 红星原语');

        $marker = '<span class="app-required" aria-label="必填">*</span>';
        self::assertStringContainsString($marker, $home, 'home 必填标记须为可访问红星原语（带 aria-label="必填"）');
        self::assertStringNotContainsString('<span class="app-required">*</span>', $home, 'home 不应保留无 aria-label 的裸红星');
        self::assertStringContainsString('id="photoInput" type="file" accept="image/*" aria-label="上传宠物照片" aria-required="true"', $home, '照片为必填，须带 aria-required');
        self::assertStringContainsString('id="homeDescription" name="description" maxlength="500" rows="5" data-counter-target="descriptionCount" aria-label="寻宠启事正文" aria-required="true"', $home, '启事正文为必填，须带 aria-required');
    }

    /**
     * P2 表单统一 Slice-3：全部 flow 表单（publish/after-sales/voucher）字段壳收敛到 weui-flat。
     *
     * 裸钩子 `flow-field`/`flow-input`/`flow-select`/`flow-textarea` 全仓视图清零，统一为
     * home 同款 `weui-cell form-field` 容器 + `form-input`/`form-select`/`form-textarea` 钩子。
     * textarea 顶部标签保留共享原语 `flow-label`（textarea 合法需全宽顶标签，非裸钩子）。
     */
    public function testFlowFormFieldShellsFullyConvergedToWeuiFlat(): void
    {
        $root = dirname(__DIR__, 2);
        $formViews = [
            'views/pages/after-sales/apply.php',
            'views/pages/voucher/refund.php',
        ];
        foreach ($formViews as $rel) {
            $c = (string) file_get_contents($root . '/' . $rel);
            self::assertStringNotContainsString('flow-field', $c, $rel . ' 不应再用 flow-field 裸钩子壳');
            self::assertStringNotContainsString('flow-input', $c, $rel . ' 不应再用 flow-input 裸钩子');
            self::assertStringNotContainsString('flow-select', $c, $rel . ' 不应再用 flow-select 裸钩子');
            self::assertStringNotContainsString('flow-textarea', $c, $rel . ' 不应再用 flow-textarea 裸钩子');
        }

        $as = (string) file_get_contents($root . '/views/pages/after-sales/apply.php');
        self::assertStringContainsString('<div class="weui-cell form-field', $as, 'after-sales 输入字段须用 home 同款 weui-flat 壳');
        self::assertStringContainsString('class="weui-input form-input"', $as, 'after-sales input 须用 weui-input form-input');

        $vr = (string) file_get_contents($root . '/views/pages/voucher/refund.php');
        self::assertStringContainsString('weui-textarea form-textarea', $vr, 'voucher 退款 textarea 须并入 form-textarea 家族');
    }

    /**
     * P4 设计系统收敛：清 --wds-* 死 token + 动效曲线统一 + 金额 tabular-nums。
     *
     * 1. --wds-* 整组设计 token（green/red/space/radius/duration/ease…）无人消费，全部删除；
     *    新增单一缓动 --ease 供所有交互过渡共享（One of everything + 减法预算）。
     * 2. 进度条（倒计时 bar）保留 linear 匀速语义，不并入 --ease。
     * 3. 金额原语补 font-variant-numeric:tabular-nums，价格/数字等宽对齐（细节偏执）。
     */
    public function testDesignSystemMotionAndNumericConvergence(): void
    {
        $root = dirname(__DIR__, 2);
        $common = (string) file_get_contents($root . '/assets/css/common.css');
        $compact = self::compactCss($common);

        // 死 --wds-* token 已删（防回潮）
        foreach ([
            '--wds-green:', '--wds-red:', '--wds-orange:', '--wds-blue:', '--wds-ink:',
            '--wds-muted:', '--wds-bg:', '--wds-surface:', '--wds-border:', '--wds-space-',
            '--wds-radius-sm:', '--wds-radius-md:', '--wds-radius-lg:', '--wds-radius-full:', '--wds-duration-', '--wds-ease:',
        ] as $dead) {
            self::assertStringNotContainsString($dead, $common, $dead . ' 是死 token，应已删除');
        }

        self::assertStringContainsString('--control-radius:8px;--control-radius-hairline:16px;', $compact, 'WeUI 按钮本体 8px；2x 发丝边框伪元素须用 16px 才能视觉一致');
        self::assertStringContainsString('.weui-btn:not(.weui-btn_mini):not(.weui-btn_xmini),.weui-btn:not(.weui-btn_mini):not(.weui-btn_xmini):active:before{border-radius:var(--control-radius);}', $compact);
        self::assertStringContainsString('.weui-btn:not(.weui-btn_mini):not(.weui-btn_xmini):after{border-radius:var(--control-radius-hairline);}', $compact);

        // 单一共享缓动 token + 关键交互过渡引用它（不再裸 ease/ease-out）
        self::assertStringContainsString('--ease:cubic-bezier(0.4,0,0.2,1);', $compact, '须定义单一共享缓动 --ease');
        self::assertMatchesRegularExpression('/\.checkout-pay-button,\.payment-primary-action\{[^}]*transition:background-color0\.2svar\(--ease\)/', $compact, 'checkout 支付按钮（与网关页主CTA 复用同声明）过渡须用 var(--ease)');
        self::assertMatchesRegularExpression('/\.checkout-method[^{]*\{[^}]*transition:[^}]*var\(--ease\)/', $compact, 'checkout 方法项过渡须用 var(--ease)');

        // checkout 倒计时回归 WeUI/form3 的纯文本节奏，不再渲染旧进度条。
        self::assertStringNotContainsString('checkout-countdown__bar', $common, 'checkout 不应回潮旧倒计时进度条');

        // 金额原语 tabular-nums（等宽数字对齐）
        self::assertMatchesRegularExpression('/\.checkout-amount,\.payment-gateway__amount\{[^}]*font-variant-numeric:tabular-nums/', $compact, 'checkout 金额大字（与网关页金额复用同声明）须 tabular-nums');
        self::assertMatchesRegularExpression('/\.flow-preview-value\{[^}]*font-variant-numeric:tabular-nums/', $compact, 'flow 详情值（金额/时间/号码）须 tabular-nums');
    }

    /**
     * 回归守护：表单流程页(flow/checkout/static) <select> 下拉箭头须为向下箭头(⌄)；首页 select 按需求
     * 保持 weui 默认右向箭头(›)；access 跳转箭头始终右向。
     *
     * weui.css（冻结只读）给 .weui-cell_select 的 chevron 与 .weui-cell_access 跳转箭头同款右向(›)，
     * 致流程页里「就地展开的下拉」与「跳转新页的链接」视觉无法区分（affordance 误导）。common.css 把
     * 流程页 select 箭头重绘为向下箭头（右+下边框 + rotate45），首页 select 不参与（回退 weui 右向），
     * access 导航箭头保持右向不动。
     * 钉死：① 流程页 select 箭头向下几何存在；② 首页 select 不得被并入向下规则；③ 该向下几何不得加到 access 导航箭头上。
     */
    public function testSelectDropdownArrowsPointDownWhileAccessArrowsStayRight(): void
    {
        $compact = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        // ① 流程页 select 下拉箭头 = 向下箭头(⌄)：右+下边框 + rotate(45deg)
        self::assertMatchesRegularExpression(
            '/\.flow-page\.weui-cell_select\.weui-cell__bd::after,\.checkout-page\.weui-cell_select\.weui-cell__bd::after,\.app-static-page\.weui-cell_select\.weui-cell__bd::after\{[^}]*border-width:02px2px0;transform:rotate\(45deg\)/',
            $compact,
            'common.css 须把流程页 select 下拉箭头重绘为向下箭头(border 右+下 + rotate45)，防回潮为右向导航箭头'
        );

        // ②a 官方 demo 对齐：weui-cell 里所有右箭头（select/access/select-before）收敛回官方 6×6
        //（本 build weui.css 原为 24×12 巨大 chevron）
        self::assertStringContainsString(
            '.weui-cell_select.weui-cell__bd::after{display:inline-block;width:6px;height:6px;margin-top:-4px;right:15px;}',
            $compact,
            'select 右箭头须收敛回官方 WeUI 6×6 小箭头几何（覆盖本 build weui.css 的 24×12 巨大 chevron）'
        );
        self::assertStringContainsString(
            '.weui-cell_access.weui-cell__ft::after{display:inline-block;width:6px;height:6px;margin-top:-4px;}',
            $compact,
            'access 导航右箭头须一并收敛回官方 6×6（同 build 同病）'
        );
        // select-before 变体全项目零使用，其箭头覆盖已随 2026-07-02 收敛删除；
        // 若未来引入 weui-cell_select-before，需同步补 6×6 覆盖并恢复对应断言。

        // ② 首页 select 不得出现在 common.css 的箭头重绘规则里（须回退 weui 默认右向箭头）
        self::assertStringNotContainsString(
            '.home-page.weui-cell_select.weui-cell__bd::after',
            $compact,
            '首页 select 须保持 weui 默认右向箭头(›)，不得被并入向下箭头规则'
        );

        // ③ access 导航箭头不得被改成向下（向下几何不得出现在 weui-cell_access 选择器上）
        self::assertStringNotContainsString(
            'weui-cell_access.weui-cell__ft::after{width:8px;height:8px;border-width:02px2px0',
            $compact,
            'access 跳转箭头须保持右向(›)，不得并入 select 向下箭头规则'
        );
    }

    /** 视图 / 静态 HTML 文件清单（守护测试 L1 / L2 共享） */
    private function collectViewFiles(string $root): array
    {
        $files = [];
        $directories = [
            $root . '/views',
            $root . '/admin/views',
            $root . '/public',
        ];
        foreach ($directories as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iter as $f) {
                /** @var \SplFileInfo $f */
                $ext = $f->getExtension();
                if ($ext === 'php' || $ext === 'html') {
                    $files[] = $f->getPathname();
                }
            }
        }
        // 仓库根 sitemap.html
        if (is_file($root . '/sitemap.html')) {
            $files[] = $root . '/sitemap.html';
        }
        return $files;
    }
}

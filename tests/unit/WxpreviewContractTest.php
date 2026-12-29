<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护 controllers/wxpreview/index.php 的薄入口契约。
 *
 * 背景：wxpreview 是 nginx 直入入口（不走 core/Router），是用户付费后看到的
 * 唯一交付物（moment of truth）。该入口若漂移（鉴权丢失 / 越权检查失效 /
 * 渲染层耦合业务），用户感知极强且无 Router-level smoke 兜底。
 *
 * 本测试守护：
 *   1. 文件存在、保持薄入口（≤ 120 行）
 *   2. session OPENID 鉴权链 + 未登录跳 /app/login
 *   3. 订单查询必须绑定 session openid（跨账户不泄露资源存在性）
 *   4. 渲染走 MomentsStudioService::renderContext（不内联渲染）
 *   5. 路由匹配 /wxpreview/{order_number}
 *   6. InputFilter::validateOrderNumber 校验订单号
 *   7. 仅 SUCCESS + USING 订单可预览（与 Poster 对齐）
 */
final class WxpreviewContractTest extends TestCase
{
    private string $entryPath;
    private string $entryContent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entryPath = dirname(__DIR__, 2) . '/controllers/wxpreview/index.php';
        $this->assertFileExists($this->entryPath);
        $this->entryContent = (string) file_get_contents($this->entryPath);
    }

    public function testEntryStaysThin(): void
    {
        $lineCount = count(explode("\n", $this->entryContent));
        $this->assertLessThanOrEqual(
            120,
            $lineCount,
            'wxpreview/index.php 必须保持薄入口（≤ 120 行）；新增业务请放入 MomentsStudioService。'
        );
    }

    public function testSessionNameMatchesFrontEntry(): void
    {
        // 2026-07-03：裸 session_start() 落在默认 PHPSESSID，读不到前台
        // WEIXUNCHONG_SESSION 里的 OPENID —— 已登录用户被 login↔wxpreview
        // 无限 302 死循环。会话名必须与 index.php（config/app.php session.name）同源。
        $this->assertStringContainsString(
            "require_once __DIR__ . '/../../core/SessionBootstrap.php'",
            $this->entryContent,
            'wxpreview 必须复用前台同一会话启动器。'
        );
        $this->assertStringContainsString(
            'SessionBootstrap::start(',
            $this->entryContent,
            '会话名与 Cookie 参数必须由共享启动器对齐前台。'
        );
        $this->assertStringContainsString(
            "require __DIR__ . '/../../config/app.php'",
            $this->entryContent,
            '会话名必须取自 config/app.php SSOT，不得硬编码。'
        );
    }

    public function testEntryLoadsViewHelperForTemplates(): void
    {
        // 2026-07-03：show.php / error/404.php 模板依赖 View::e / View::trustedHtml，
        // nginx 直入无前台 autoloader，漏 require 即整页 Fatal error。
        $this->assertStringContainsString(
            "require_once __DIR__ . '/../../core/View.php'",
            $this->entryContent,
            'wxpreview 薄入口必须显式加载 core/View.php 供模板使用。'
        );
    }

    public function testRequiresSessionOpenidBeforeQuery(): void
    {
        $this->assertStringContainsString(
            'Auth::getCurrentOpenId()',
            $this->entryContent,
            '未登录路径必须在 DB 查询前经 Auth SSOT 解析 OPENID（含 DEBUG_AUTO_LOGIN）。'
        );
        $this->assertStringContainsString(
            '/app/login',
            $this->entryContent,
            '未登录必须 302 跳微信 OAuth 入口。'
        );
    }

    public function testOrderLookupIsBoundToSessionOpenid(): void
    {
        $service = (string) file_get_contents(dirname(__DIR__, 2) . '/core/modules/MomentsStudio/MomentsStudioService.php');
        self::assertStringContainsString('AND openid = ?', $service);
        self::assertStringContainsString('getRowStrict(', $service);
        self::assertStringContainsString('MomentsStudioService::paidUsingOrderForOwner', $this->entryContent);
        self::assertStringContainsString('[$orderNumber, $openid]', $service);
        self::assertStringNotContainsString('getRowStrict(', $this->entryContent);
        self::assertStringNotContainsString('Database::getInstance()->' . 'query(', $this->entryContent);
        self::assertStringNotContainsString('/app/public/404-cant-visit-others.html', $this->entryContent);
    }

    public function testDelegatesRenderingToMomentsStudioService(): void
    {
        $this->assertStringContainsString(
            'MomentsStudioService::renderContext',
            $this->entryContent,
            '渲染上下文必须走 MomentsStudioService，不允许在入口内联拼装。'
        );
        $this->assertStringContainsString(
            'views/pages/wxpreview/show.php',
            $this->entryContent,
            '正常路径必须 require show.php 模板。'
        );
        $this->assertStringContainsString(
            'views/error/404.php',
            $this->entryContent,
            '错误路径必须复用统一 404 模板。'
        );
    }

    public function testRenderContextExtractCannotOverwriteLocalVariables(): void
    {
        $this->assertStringContainsString(
            'extract($context, EXTR_SKIP)',
            $this->entryContent,
            'wxpreview 渲染上下文必须使用 EXTR_SKIP，避免 service 返回意外键时覆盖入口局部变量。'
        );
    }

    public function testParsesOrderNumberFromCanonicalPath(): void
    {
        $this->assertStringContainsString(
            "~^/wxpreview/([^/?#]+)~",
            $this->entryContent,
            'URL 解析必须匹配 /wxpreview/{order_number} 形式（与 nginx 直入路径一致）。'
        );
    }

    public function testCanonicalPathPatternCompilesAndExtractsOrder(): void
    {
        $needle = "preg_match('";
        $start = strpos($this->entryContent, $needle);
        $this->assertNotFalse($start);
        $start += strlen($needle);
        $end = strpos($this->entryContent, "', \$uri, \$matches)", $start);
        $this->assertNotFalse($end);
        $pattern = substr($this->entryContent, $start, $end - $start);
        $warning = '';
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $matched = preg_match($pattern, '/wxpreview/20260605000000abcdef01', $matches);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('', $warning, 'wxpreview path regex must compile without PHP warnings.');
        $this->assertSame(1, $matched);
        $this->assertSame('20260605000000abcdef01', $matches[1] ?? '');
    }

    public function testValidatesOrderNumberWithInputFilter(): void
    {
        $this->assertStringContainsString(
            'InputFilter::validateOrderNumber',
            $this->entryContent,
            '订单号必须走 InputFilter::validateOrderNumber，与 Poster 等入口一致。'
        );
    }

    public function testRequiresPaidUsingOrder(): void
    {
        $service = (string) file_get_contents(dirname(__DIR__, 2) . '/core/modules/MomentsStudio/MomentsStudioService.php');
        $this->assertStringContainsString('trade_state', $service, '查询必须限定 trade_state。');
        $this->assertStringContainsString('SUCCESS', $service, '仅已支付成功订单可预览。');
        $this->assertStringContainsString('order_state', $service, '查询必须限定 order_state。');
        $this->assertStringContainsString('USING', $service, '仅 USING 状态订单可预览（与 Poster 对齐）。');
        $this->assertStringContainsString('paidUsingOrderForOwner', $this->entryContent);
    }

    public function testShowTemplateDefaultImageMatchesService(): void
    {
        $showPath = dirname(__DIR__, 2) . '/views/pages/wxpreview/show.php';
        $showContent = (string) file_get_contents($showPath);
        $this->assertStringContainsString(
            MomentsStudioService::defaultImageUrl(),
            $showContent,
            'show.php fallback 图片路径必须与 MomentsStudioService::defaultImageUrl() 一致。'
        );
    }

    public function testPhpDevRouterMirrorsWxpreviewRewrite(): void
    {
        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/tools/php-dev-router.php');
        $this->assertStringContainsString(
            "^/wxpreview/([^/?#]+)$",
            $router,
            'php-dev-router 必须镜像 nginx /wxpreview/{order} 直入入口。'
        );
        $this->assertStringContainsString(
            '/controllers/wxpreview/index.php',
            $router,
            'dev router 必须 require wxpreview 薄入口。'
        );
    }

    public function testRendersErrorTemplatesExist(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertFileExists($root . '/views/pages/wxpreview/show.php');
        $this->assertFileExists($root . '/views/error/404.php');
        $this->assertFileExists($root . '/core/modules/MomentsStudio/MomentsStudioService.php');
    }

    /**
     * mock 结构 ↔ service 输出对齐契约（G17 整改 2026-07-03，验收 2）。
     *
     * renderContext 恰好输出 adContent/imageUrl/isPreview 三键，show.php 三者
     * 全消费且微信原生广告卡结构（头像/昵称/正文/媒体/meta 行时间+广告标识/
     * more 按钮）齐全。service 加键 view 不消费、或 view 结构漂移都在此拦截。
     */
    public function testShowTemplateConsumesExactServiceContextAndKeepsMomentsCardAnatomy(): void
    {
        $show = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/wxpreview/show.php');

        // service 三键逐一被消费（默认值兜底行；容忍对齐空格）
        foreach (['adContent', 'imageUrl', 'isPreview'] as $key) {
            $this->assertMatchesRegularExpression(
                '/\$' . $key . '\s+=\s+\$' . $key . '\s+\?\?\s+/',
                $show,
                "show.php 必须兜底消费 service 键 \${$key}"
            );
        }

        // renderContext 返回键集不多不少（多出的键会被 EXTR_SKIP 静默丢弃，视为契约漂移）
        $context = MomentsStudioService::renderContext([
            'pay_district' => '朝阳区',
            'pay_species' => 'DOG',
            'pay_losttime' => '2026-06-01',
            'pay_lostlocation' => '朝阳公园',
            'pay_photos' => '[]',
        ]);
        $this->assertSame(['adContent', 'imageUrl', 'isPreview'], array_keys($context), 'renderContext 输出键集漂移');

        // 微信原生广告卡结构锚
        foreach ([
            'class="wxp-avatar"'      => '头像框',
            'class="wxp-brand-name"'  => '品牌昵称',
            'class="wxp-text"'        => '广告正文',
            'id="previewImage"'       => '广告图',
            '<span>1小时前</span>'     => 'meta 行时间',
            'class="wxp-ad-flag">广告' => 'meta 行广告标识（微信原生位置，非顶部 pill）',
            'class="wxp-more-btn"'    => 'more 按钮',
        ] as $needle => $label) {
            $this->assertStringContainsString($needle, $show, "微信广告卡结构缺失：{$label}");
        }

        // 预览水印类必须绑定 isPreview
        $this->assertStringContainsString("\$isPreview ? ' is-preview' : ''", $show, '水印类必须由 isPreview 驱动');
    }

    /**
     * 逐字段转义守卫（G17 整改 2026-07-03，验收 4）。
     *
     * show.php 的动态输出只允许两种形态：htmlspecialchars 后的 *Escaped 变量
     * 经 View::trustedHtml 直出，或原始变量经 View::e。裸 $adContent/$imageUrl
     * 直出即 XSS 面（正文含用户可控的走失地点）。
     */
    public function testShowTemplateEscapesEveryDynamicOutput(): void
    {
        $show = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/wxpreview/show.php');

        foreach (['shareTitle', 'shareDesc', 'shareImg', 'imageUrl', 'adContent'] as $var) {
            $this->assertMatchesRegularExpression(
                '/\$' . $var . 'Escaped\s*=\s*htmlspecialchars\(\$' . $var . ', ENT_QUOTES/',
                $show,
                "\${$var} 必须经 htmlspecialchars(ENT_QUOTES) 预转义"
            );
        }

        preg_match_all('/<\?=\s*(.+?)\s*\?>/s', $show, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $echo) {
            $this->assertMatchesRegularExpression(
                '/^(View::trustedHtml\(\$\w+Escaped\)|View::e\(.+\)|time\(\))$/s',
                $echo,
                "show.php 动态输出必须走 *Escaped+trustedHtml 或 View::e：{$echo}"
            );
        }
    }

    /**
     * PC / 非移动环境降级契约（G17 整改 2026-07-03，验收 4）。
     *
     * 预览按手机比例排版，PC 端必须隐藏手机框并给「建议用手机查看预览」提示；
     * JS 用 UA 判定，view 侧 pcNotice 默认 display:none 由 JS 反转。
     */
    public function testPcFallbackNoticeContractBetweenViewAndScript(): void
    {
        $show = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/wxpreview/show.php');
        $this->assertStringContainsString('id="pcNotice"', $show);
        $this->assertStringContainsString('id="phonePreview"', $show);
        $this->assertStringContainsString('建议用手机查看预览', $show, 'PC 降级提示文案缺失');
        $this->assertStringContainsString('.wxp-pc-notice{display:none;', $show, 'pcNotice 必须默认隐藏（移动端主路径零闪烁）');

        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/wxpreview-show.js');
        $this->assertStringContainsString('isMobile', $js);
        $this->assertMatchesRegularExpression('/Android\|webOS\|iPhone/', $js, 'UA 移动判定正则漂移');
        $this->assertStringContainsString("phone.style.display = 'none'", $js, '非移动端必须隐藏手机框');
        $this->assertStringContainsString("pc.style.display = 'block'", $js, '非移动端必须展示降级提示');
        $this->assertStringContainsString('返回订单详情', $show, '桌面限制态必须有主体可用的返回动作');
        $this->assertStringContainsString('id="showDesktopPreview"', $show, '桌面用户必须能选择继续查看');
        $this->assertStringContainsString("phone.style.display = 'block'", $js, '继续查看必须恢复预览内容');
    }

    public function testEntryHasRetryableFailureBoundaryAndTruthfulErrorCode(): void
    {
        $this->assertStringContainsString('catch (Throwable $e)', $this->entryContent);
        $this->assertStringContainsString("wxc_preview_render_error('预览暂时不可用'", $this->entryContent);
        $this->assertStringContainsString('503', $this->entryContent);
        $this->assertStringContainsString("'errorCode' => (string) \$status", $this->entryContent);
        $this->assertStringContainsString("'primaryActionLabel' => \$retryable ? '重试预览'", $this->entryContent);
    }

    public function testPreviewHasRealNavigationSemanticMainFocusAndImageRecovery(): void
    {
        $root = dirname(__DIR__, 2);
        $show = (string) file_get_contents($root . '/views/pages/wxpreview/show.php');
        $js = (string) file_get_contents($root . '/assets/js/pages/wxpreview-show.js');

        self::assertStringContainsString('class="wxp-nav"', $show);
        self::assertStringContainsString('返回订单详情', $show);
        self::assertStringContainsString('<main class="wxp-shell', $show);
        self::assertStringContainsString('aria-labelledby="wxpTitle"', $show);
        self::assertStringContainsString('id="previewStatus"', $show);
        self::assertStringContainsString('role="status"', $show);
        self::assertStringContainsString('id="previewImageError"', $show);
        self::assertStringContainsString(' hidden inert', $show);
        self::assertStringNotContainsString('id="previewImageError" role="alert" hidden', $show);
        self::assertStringContainsString('setPreviewErrorVisible', $js);
        self::assertStringContainsString('id="retryPreviewImage"', $show);
        self::assertStringNotContainsString('wechat-topnav.png', $show, '不可再以静态图片伪装微信导航控件');
        self::assertStringContainsString('alt="" aria-hidden="true"', $show, '模拟外壳图片应退出可访问树');
        self::assertStringContainsString('phone.focus()', $js, '桌面继续查看后焦点须进入新内容');
        self::assertStringContainsString("img.addEventListener('error'", $js);
        self::assertStringContainsString("retry.addEventListener('click'", $js);
        self::assertMatchesRegularExpression('/\.wxp-meta\{[^}]*color:#595959/s', $show);
        self::assertMatchesRegularExpression('/\.wxp-ad-flag\{[^}]*color:#595959/s', $show);
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/BuyController.php';
require_once APP_ROOT . '/core/modules/HttpErrorRecovery/ServerErrorRecovery.php';

/**
 * 页面级错误渲染契约（用户旅程审计 P0/P1 根因修复）。
 *
 * 背景：Controller::error() 仅 JSON（→ Response::error → json），Router 不做 Accept 协商。
 * successPage / voucher use / publish index 等页面级 GET 分支误用 error() →
 * 用户在浏览器看到原始 JSON 而非友好错误页。本契约钉死：
 *   1. 基类提供 errorPage() 渲染 HTML 错误页（带 HTTP status + 自定义文案）；
 *   2. 上述页面级分支改用 errorPage()，不再吐 JSON。
 */
final class PageErrorRenderingContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views']);
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy/success';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    public function testErrorPageRendersHtmlErrorViewWithStatusAndCustomCopy(): void
    {
        $controller = new BuyController(new Request());
        $method = wxc_test_accessible(new ReflectionMethod(Controller::class, 'errorPage'));
        $method->setAccessible(true);

        /** @var Response $resp */
        $resp = $method->invoke($controller, 403, '支付已收到', '请用支付时使用的微信登录后，在「我的订单」查看。', '');

        $rc = new ReflectionClass(Response::class);
        $statusProp = wxc_test_accessible($rc->getProperty('statusCode'));
        $statusProp->setAccessible(true);
        $contentProp = wxc_test_accessible($rc->getProperty('content'));
        $contentProp->setAccessible(true);
        $headersProp = wxc_test_accessible($rc->getProperty('headers'));
        $headersProp->setAccessible(true);

        self::assertSame(403, $statusProp->getValue($resp), 'errorPage 须带对应 HTTP status');
        $content = (string) $contentProp->getValue($resp);
        self::assertStringContainsString('<!doctype html>', strtolower($content), 'errorPage 须输出完整 HTML 文档');
        self::assertStringContainsString('支付已收到', $content, '须渲染自定义标题');
        self::assertStringContainsString('请用支付时使用的微信登录', $content, '须渲染自定义描述');
        self::assertStringNotContainsString('"success":false', $content, 'errorPage 不应是 JSON 错误体');
        $headers = (array) $headersProp->getValue($resp);
        self::assertStringContainsString('text/html', (string) ($headers['Content-Type'] ?? ''), 'Content-Type 须为 text/html 而非 application/json');
    }

    public function testPageLevelGetBranchesUseHtmlErrorNotRawJson(): void
    {
        $root = dirname(__DIR__, 2);

        $base = (string) file_get_contents($root . '/core/Controller.php');
        self::assertStringContainsString('function errorPage(', $base, '基类须提供 errorPage() 页面级 HTML 错误方法');

        $buy = (string) file_get_contents($root . '/controllers/BuyController.php');
        self::assertStringNotContainsString('$this->error(\'无权查看此订单\'', $buy, 'successPage 越权分支不应再吐 JSON error()');
        self::assertStringContainsString('errorPage(', $buy, 'BuyController 须用 errorPage 渲染支付成功越权页');
        self::assertStringNotContainsString('$this->redirect(\'/app\');', $buy, 'buy GET 参数/会话失败不应静默回首页，应 errorPage 给出会话已过期说明');

        $vu = (string) file_get_contents($root . '/controllers/VoucherUseController.php');
        self::assertStringNotContainsString('$this->error(\'卡券不存在\')', $vu, 'voucher use 卡券不存在不应吐 JSON');
        self::assertStringContainsString('errorPage(', $vu, 'VoucherUseController 须用 errorPage 渲染卡券问题页');

        // AfterSales::apply 订单不存在/越权：普通 GET/POST 均须渲 HTML 恢复页；
        // 只有明确 AJAX / application/json 调用方返回 JSON。
        $as = (string) file_get_contents($root . '/controllers/AfterSalesController.php');
        self::assertStringContainsString("viewBare('error/404'", $as, 'AfterSales 浏览器前置条件失败须渲完整 HTML 错误页而非吐 JSON');
        self::assertStringContainsString("'primaryActionUrl' => '/app/orders'", $as, '缺订单/订单不存在时须返回当前主体可用的订单列表');
        self::assertStringContainsString("'primaryActionUrl' => '/app/order?n=' . urlencode(\$orderNumber)", $as, '未支付订单须返回同一订单详情继续处理');
        self::assertStringContainsString('if ($this->wantsJsonResponse())', $as, '只有显式 JSON 调用方返回 JSON');
        self::assertStringContainsString('return $this->error($message, $status);', $as, '显式 JSON 调用方保留结构化错误');
    }

    // ── G-错误页三连整改：结构统一/缓存/零泄漏契约 ────────────────

    private const ERROR_VIEWS = [
        '403' => 'views/error/403.php',
        '404' => 'views/error/404.php',
        '500' => 'views/error/500.php',
    ];

    /**
     * 错误页 CSS 必须带 filemtime 版本参数：common.css 每轮 UI 批次都在变，
     * 裸链接会让部署后的错误页吃浏览器/CDN 旧缓存 CSS（base layout 已走 ?v=，
     * 错误页不得例外）。
     */
    public function testErrorPagesVersionTheirCommonCssLink(): void
    {
        $version = View::assetVersion('css/common.css');
        foreach (self::ERROR_VIEWS as $code => $rel) {
            $html = View::renderPartial('error/' . $code, []);
            self::assertMatchesRegularExpression(
                '/css\/common\.css\?v=' . preg_quote($version, '/') . '(?=["\'])/',
                $html,
                "{$rel} 的 common.css 链接必须带当前资源版本（防部署后旧缓存 CSS）"
            );
        }
    }

    private const STATIC_ERROR_PAGES = [
        'public/404.html',
        'public/404-cant-visit-others.html',
    ];

    /**
     * 静态错误页无法走 PHP；?v= 须与 common.css 内容 crc32 一致（跨 worktree 稳定）。
     */
    public function testStaticErrorPagesVersionTheirCommonCssLink(): void
    {
        $root = dirname(__DIR__, 2);
        $expected = $this->commonCssContentVersion($root);
        $versions = [];

        foreach (self::STATIC_ERROR_PAGES as $rel) {
            $source = (string) file_get_contents($root . '/' . $rel);
            self::assertMatchesRegularExpression(
                '/css\/common\.css\?v=(\d+)/',
                $source,
                "{$rel} 的 common.css 链接必须带数字版本参数（防部署后旧缓存 CSS）"
            );
            preg_match('/css\/common\.css\?v=(\d+)/', $source, $matches);
            $version = (string) ($matches[1] ?? '');
            self::assertSame($expected, $version, "{$rel} 的 ?v= 须等于 common.css 内容 crc32");
            $versions[$rel] = $version;
        }

        self::assertCount(1, array_unique(array_values($versions)), '两静态错误页的 common.css ?v= 须一致');
    }

    /**
     * 全量静态页指纹巡检：public/ 下所有 HTML + 根 sitemap.html 凡引用
     * common.css?v= 者，版本参数必须等于内容 crc32。
     * 缺口史：sitemap.html 曾在多轮 CSS 改动后滞留旧指纹（2026-09-28 审查发现），
     * 仅钉两错误页不足以覆盖全部静态页，故此处按目录扫描兜底。
     */
    public function testEveryStaticHtmlVersionsItsCommonCssLink(): void
    {
        $root = dirname(__DIR__, 2);
        $expected = $this->commonCssContentVersion($root);

        $files = array_merge(
            glob($root . '/public/*.html') ?: [],
            glob($root . '/public/*/*.html') ?: [],
            glob($root . '/public/*/*/*.html') ?: [],
            [$root . '/sitemap.html']
        );

        $checked = 0;
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            if (!preg_match('/css\/common\.css\?v=(\d+)/', $source, $matches)) {
                continue;
            }
            $checked++;
            $rel = substr($file, strlen($root) + 1);
            self::assertSame($expected, $matches[1], "{$rel} 的 ?v= 须等于 common.css 内容 crc32");
        }
        self::assertGreaterThanOrEqual(13, $checked, '指纹巡检须实际覆盖 public/ 全部静态页与 sitemap.html');
    }

    private function commonCssContentVersion(string $root): string
    {
        $cssPath = $root . '/assets/css/common.css';
        $contents = (string) file_get_contents($cssPath);

        return sprintf('%u', crc32($contents));
    }

    public function testStatic403PageMatchesDynamicCopyHierarchy(): void
    {
        $root = dirname(__DIR__, 2);
        $html = (string) file_get_contents($root . '/public/404-cant-visit-others.html');
        $dynamic = View::renderPartial('error/403', []);

        self::assertStringContainsString('class="flow-card weui-msg"', $html);
        self::assertStringContainsString('class="error-code weui-msg__icon-area" aria-hidden="true">403<', $html);
        self::assertStringContainsString('<h1 class="flow-headline">这条信息只对发布者可见</h1>', $html);
        self::assertStringContainsString('如果是您发布的，请用发布时的微信账号登录。', $html);
        self::assertStringContainsString('weui-msg__opr-area', $html);
        self::assertStringContainsString('href="/app/orders"', $html);
        self::assertStringContainsString('href="/app/"', $html);
        self::assertStringContainsString('查看我的订单', $html);
        self::assertStringContainsString('返回首页', $html);
        self::assertStringContainsString('这条信息只对发布者可见', $dynamic);
        self::assertStringContainsString('如果是您发布的，请用发布时的微信账号登录。', $dynamic);
    }

    public function testStatic404PageMatchesDynamicCopyHierarchy(): void
    {
        $root = dirname(__DIR__, 2);
        $html = (string) file_get_contents($root . '/public/404.html');

        self::assertStringContainsString('class="flow-card weui-msg"', $html);
        self::assertStringContainsString('class="error-code weui-msg__icon-area" aria-hidden="true">404<', $html);
        self::assertStringContainsString('<h1 class="flow-headline">找不到这个页面</h1>', $html);
        self::assertStringContainsString('链接可能已失效或地址有误。', $html);
        self::assertStringContainsString('请检查链接是否完整，或返回首页。', $html);
        self::assertStringContainsString('weui-msg__opr-area', $html);
    }

    public function testErrorPageActionButtonsUseEqualWidth(): void
    {
        $css = preg_replace('/\s+/', '', (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css')) ?: '';

        self::assertStringContainsString(
            '.flow-card.weui-msg.flow-btn,.flow-card.weui-msg.flow-btn-secondary,.poster-cta.weui-btn,.poster-share.weui-btn{box-sizing:border-box;width:100%;',
            $css,
            '错误页主/次按钮必须同宽'
        );

        self::assertDoesNotMatchRegularExpression(
            '/\.flow-page\.error-code\{[^}]*font-family/',
            $css,
            '错误码数字回归系统字体（保留 tabular-nums），不再用 monospace'
        );
        self::assertStringContainsString('.flow-page.error-code{', $css);
    }

    /**
     * 三要素结构统一矩阵（渲染级）：错误码 + 单 h1 标题 + 说明 + 行动提示 +
     * 主/次按钮 + 回首页出口 + noindex + track 像素，三页逐一钉死。
     */
    public function testErrorTrioKeepsUnifiedThreeElementStructure(): void
    {
        foreach (self::ERROR_VIEWS as $code => $rel) {
            $html = View::renderPartial('error/' . $code, []);

            self::assertStringContainsString('class="error-code weui-msg__icon-area" aria-hidden="true">' . $code . '<', $html, "{$code} 页错误码可见且不参与读屏");
            self::assertSame(1, substr_count($html, '<h1 '), "{$code} 页须恰一个 h1");
            self::assertStringContainsString('<h1 class="flow-headline">', $html, "{$code} 页标题为 flow-headline");
            self::assertStringContainsString('class="flow-desc"', $html, "{$code} 页须有说明");
            if ((string) $code === '403') {
                // 403 的 note 是可选补充说明层（默认行动指引已并入 desc），传入 message 时必须渲染
                $withMessage = View::renderPartial('error/403', ['message' => '如果刚才没有完成付款，不会产生重复扣款。']);
                self::assertStringContainsString('class="flow-note"', $withMessage, '403 页传入 message 须渲染 flow-note');
            } else {
                self::assertStringContainsString('class="flow-note"', $html, "{$code} 页须有行动提示");
            }
            self::assertStringContainsString('weui-msg__opr-area', $html, "{$code} 页须有行动区");
            self::assertStringContainsString('weui-btn weui-btn_primary', $html, "{$code} 页须有主按钮");
            self::assertStringContainsString('href="/app/"', $html, "{$code} 页须有回首页出口");
            self::assertStringContainsString('noindex,nofollow', $html, "{$code} 页禁止收录");
            self::assertStringContainsString('/app/track.php?page=', $html, "{$code} 页须有 PV 像素");
            self::assertStringContainsString('data-od-id="error-' . $code . '-section-1"', $html, "{$code} 页结构锚缺失");
        }
    }

    public function testAuthErrorStatesCanRenderCapabilityMatchedRecoveryActions(): void
    {
        $deleted = View::renderPartial('error/403', [
            'primaryActionUrl' => '/app/',
            'primaryActionLabel' => '返回首页',
            'secondaryActionUrl' => '/app/public/legal/agreement.html#contact',
            'secondaryActionLabel' => '联系客服',
        ]);
        self::assertStringNotContainsString('href="/app/orders"', $deleted);
        self::assertStringContainsString('href="/app/"', $deleted);
        self::assertStringContainsString('href="/app/public/legal/agreement.html#contact"', $deleted);

        $retry = View::renderPartial('error/404', [
            'note' => '请重新发起登录。',
            'primaryActionUrl' => '/app/login',
            'primaryActionLabel' => '重新登录',
            'secondaryActionUrl' => '/app/',
            'secondaryActionLabel' => '返回首页',
            'showOrderAction' => false,
        ]);
        self::assertStringContainsString('请重新发起登录。', $retry);
        self::assertStringContainsString('href="/app/login"', $retry);
        self::assertStringContainsString('>重新登录</a>', $retry);
        self::assertStringContainsString('href="/app/"', $retry);
        self::assertStringNotContainsString('href="/app/orders"', $retry);
    }

    public function testSharedNotFoundTemplateCanShowTheActualFourOrFiveHundredStatus(): void
    {
        $badRequest = View::renderPartial('error/404', ['errorCode' => '400']);
        $temporary = View::renderPartial('error/404', ['errorCode' => '503']);
        $invalid = View::renderPartial('error/404', ['errorCode' => '<script>']);

        self::assertStringContainsString('aria-hidden="true">400<', $badRequest);
        self::assertStringContainsString('aria-hidden="true">503<', $temporary);
        self::assertStringContainsString('aria-hidden="true">404<', $invalid);
    }

    /**
     * 500 零泄漏反面用例：调用方传入携带 XSS/异常消息/绝对路径的 title/desc 时
     * 必须被完整转义；渲染输出不得出现堆栈/路径样式串。
     */
    public function testError500EscapesHostileCopyAndLeaksNothing(): void
    {
        $hostileTitle = '<script>alert(1)</script>';
        $hostileDesc = "SQLSTATE[42S02] at /srv/example.invalid/app/core/Database.php:123\nStack trace: #0 {main}";

        $html = View::renderPartial('error/500', ['title' => $hostileTitle, 'desc' => $hostileDesc]);

        // 视图职责=完整转义（可执行注入归零）；「不把异常消息传进来」由 index.php 守卫钉住
        self::assertStringNotContainsString('<script>alert(1)</script>', $html, 'title 注入必须被转义');
        self::assertStringContainsString('&lt;script&gt;', $html);

        // 默认渲染（无注入）不得包含任何调试痕迹
        $plain = View::renderPartial('error/500', []);
        foreach (['Stack trace', 'Fatal error', 'PHP_VERSION', 'phpversion', '/srv/example.invalid/'] as $needle) {
            self::assertStringNotContainsString($needle, $plain, "500 页默认输出不得含 {$needle}");
        }

        // 视图源码禁词：任何人往 500 页塞异常对象输出即红
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/views/error/500.php');
        foreach (['getMessage', 'getTrace', 'var_dump', 'print_r', 'phpversion', 'PHP_VERSION', '$e->'] as $needle) {
            self::assertStringNotContainsString($needle, $source, "500 视图源码不得引用 {$needle}");
        }
    }

    public function testError500PostUsesSafeReturnInsteadOfReplayingSubmissionAsGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/user/logout?from=settings';
        $serverErrorRecovery = ServerErrorRecovery::forRequest('POST', $_SERVER['REQUEST_URI']);
        try {
            $html = View::renderPartial('error/500', compact('serverErrorRecovery'));
        } finally {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/buy/success';
        }

        self::assertStringContainsString('为避免重复提交，不会自动重试', $html);
        self::assertStringContainsString('刚才填写的内容可能无法恢复', $html);
        // #407 基线：「用户中心」统一为「我的」。
        self::assertStringContainsString('请返回「我的」确认当前账户状态', $html);
        self::assertStringNotContainsString('href="/app/user/logout?from=settings"', $html);
        self::assertStringNotContainsString('>再试一次</a>', $html);
        self::assertStringContainsString('href="/app/user"', $html);
        self::assertStringContainsString('>返回我的</a>', $html);
    }

    /** @dataProvider postRecoveryRouteProvider */
    public function testError500PostUsesDomainRecoveryRoute(string $requestUri, string $expectedUrl, string $expectedLabel): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = $requestUri;
        $serverErrorRecovery = ServerErrorRecovery::forRequest('POST', $requestUri);
        try {
            $html = View::renderPartial('error/500', compact('serverErrorRecovery'));
        } finally {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/buy/success';
        }

        self::assertStringContainsString('href="' . $expectedUrl . '"', $html);
        self::assertStringContainsString('>' . $expectedLabel . '</a>', $html);
        self::assertStringNotContainsString('href="' . htmlspecialchars($requestUri, ENT_QUOTES, 'UTF-8') . '"', $html);
    }

    /** @return array<string,array{string,string,string}> */
    public static function postRecoveryRouteProvider(): array
    {
        return [
            'payment' => ['/app/payment/checkout', '/app/orders?status=todo', '返回待处理订单'],
            'order sync' => ['/app/order/sync', '/app/orders', '返回订单列表'],
            'aftersales' => ['/app/aftersales/submit', '/app/orders?status=aftersales', '查看售后与退款'],
            'voucher' => ['/app/voucher', '/app/orders?status=pending_use', '返回待使用凭证'],
            'unknown' => ['/app/api/unknown-write', '/app/', '返回首页，重新进入'],
        ];
    }

    public function testError500GetKeepsIdempotentRetryAction(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/orders?status=todo';

        $serverErrorRecovery = ServerErrorRecovery::forRequest('GET', $_SERVER['REQUEST_URI']);
        $html = View::renderPartial('error/500', compact('serverErrorRecovery'));
        self::assertStringContainsString('href="/app/orders?status=todo"', $html);
        self::assertStringContainsString('>再试一次</a>', $html);
        self::assertStringNotContainsString('为避免重复提交', $html);
    }

    /**
     * index.php fatal handler 契约：生产强制走 500.php + 状态码 500；
     * debug 明文错误分支必须被「非生产 host」闸门包裹。
     */
    public function testIndexFatalHandlerRenders500PageAndGatesDebugByHost(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/index.php');

        self::assertStringContainsString('$debug = !$isProductionHost && ($config[\'debug\'] ?? false);', $index, 'debug 必须被生产 host 闸门包裹');
        self::assertStringContainsString("ServerErrorRecovery::forRequest(", $index, '入口须通过模块根投影安全恢复动作');
        self::assertStringContainsString("views/error/500.php", $index, 'fatal handler 须渲染 500 友好页');
        self::assertStringContainsString("->html(ob_get_clean(), 500)", $index, '500 页必须携带 HTTP 500 状态码');
        self::assertStringContainsString("SentryBootstrap::capture(\$e)", $index, '异常须上报，不静默');
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class InteractionValidityContractTest extends TestCase
{
    private const REPO_ROOT = APP_ROOT;

    public function testFrontendRoutesResolveToExistingControllerMethods(): void
    {
        foreach (glob(self::REPO_ROOT . '/config/routes/*.php') ?: [] as $routeFile) {
            $source = (string) file_get_contents($routeFile);
            preg_match_all(
                '/\$router->(?:get|post|any)\(\s*[\'\"][^\'\"]+[\'\"]\s*,\s*[\'\"]([^@\'\"]+)@([^\'\"]+)[\'\"]/',
                $source,
                $matches,
                PREG_SET_ORDER
            );

            foreach ($matches as $match) {
                $controllerClass = $match[1] . 'Controller';
                $method = $match[2];
                $controllerFile = self::REPO_ROOT . '/controllers/' . $controllerClass . '.php';

                self::assertFileExists($controllerFile, basename($routeFile) . " references missing {$controllerClass}");
                $controllerSource = (string) file_get_contents($controllerFile);
                self::assertMatchesRegularExpression(
                    '/function\s+' . preg_quote($method, '/') . '\s*\(/',
                    $controllerSource,
                    basename($routeFile) . " references missing {$controllerClass}::{$method}"
                );
            }
        }
    }

    public function testAdminRoutesResolveToExistingControllerMethods(): void
    {
        $routes = require self::REPO_ROOT . '/admin/config/routes.php';
        $routeGroups = array_merge($routes['ajax'] ?? [], $routes['layout'] ?? []);

        foreach ($routeGroups as $route) {
            $controllerClass = (string) $route['controller'];
            $method = (string) $route['method'];
            $fileName = (string) $route['controller_file'];
            $controllerFile = self::REPO_ROOT . '/admin/controllers/' . $fileName;

            self::assertFileExists($controllerFile, "admin route references missing {$controllerClass}");
            $controllerSource = (string) file_get_contents($controllerFile);
            self::assertMatchesRegularExpression(
                '/function\s+' . preg_quote($method, '/') . '\s*\(/',
                $controllerSource,
                "admin route references missing {$controllerClass}::{$method}"
            );
        }

        foreach (($routes['system_actions'] ?? []) as $action => $route) {
            $controllerFile = self::REPO_ROOT . '/admin/controllers/SystemController.php';
            $controllerSource = (string) file_get_contents($controllerFile);
            $method = (string) $route['method'];

            self::assertFileExists($controllerFile, "admin system action {$action} references missing SystemController");
            self::assertMatchesRegularExpression(
                '/function\s+' . preg_quote($method, '/') . '\s*\(/',
                $controllerSource,
                "admin system action {$action} references missing SystemController::{$method}"
            );
        }
    }

    public function testAdminSystemSensitiveActionsRequirePost(): void
    {
        $routes = require self::REPO_ROOT . '/admin/config/routes.php';

        self::assertTrue($routes['system_actions']['executeRefund']['require_post'] ?? false);
        self::assertTrue($routes['system_actions']['getRefundStats']['require_post'] ?? false);
        self::assertTrue($routes['system_actions']['viewLogs']['require_post'] ?? false);
    }

    public function testDeclaredPageScriptsExist(): void
    {
        foreach (glob(self::REPO_ROOT . '/controllers/*.php') ?: [] as $controllerFile) {
            $source = (string) file_get_contents($controllerFile);
            preg_match_all('/[\'\"]extraJs[\'\"]\s*=>\s*\[(.*?)\]/s', $source, $matches);
            foreach ($matches[1] as $listSource) {
                preg_match_all('/[\'\"]([^\'\"]+)[\'\"]/', $listSource, $scripts);
                foreach ($scripts[1] as $script) {
                    self::assertFileExists(self::REPO_ROOT . '/assets/' . $script, basename($controllerFile) . " declares missing {$script}");
                }
            }
        }

        foreach (AdminPageDefinition::all() as $key => $page) {
            $script = $page['page_script'] ?? null;
            if ($script !== null) {
                self::assertFileExists(self::REPO_ROOT . '/admin/assets/' . $script, $key . " declares missing {$script}");
            }
        }
    }

    public function testVisibleDataActionsHavePageScriptHandlers(): void
    {
        $pages = [
            'admin orders' => ['admin/views/orders/index.php', 'admin/assets/js/pages/orders.js'],
            'admin refund' => ['admin/views/refund/index.php', 'admin/assets/js/pages/refund.js'],
            'admin system' => ['admin/views/system/index.php', 'admin/assets/js/pages/system.js'],
            'account settings' => ['views/pages/account/settings.php', 'assets/js/pages/account-settings.js'],
        ];

        foreach ($pages as $label => [$viewRel, $scriptRel]) {
            $view = (string) file_get_contents(self::REPO_ROOT . '/' . $viewRel);
            $script = (string) file_get_contents(self::REPO_ROOT . '/' . $scriptRel);
            preg_match_all('/data-action=[\'\"]([^\'\"]+)[\'\"]/', $view, $matches);
            $actions = array_values(array_filter(array_unique($matches[1]), static function (string $action): bool {
                return strpos($action, '<?=') === false;
            }));

            foreach ($actions as $action) {
                if ($action === 'resolve-delete-blocker') {
                    self::assertMatchesRegularExpression(
                        '/<a\b(?=[^>]*data-action=[\'\"]resolve-delete-blocker[\'\"])(?=[^>]*href=[\'\"][^\'\"]+[\'\"])[^>]*>/',
                        $view,
                        'resolve-delete-blocker must remain a native anchor with a real href'
                    );
                    continue;
                }
                self::assertStringContainsString($action, $script, "{$label} action {$action} has no page script handler");
            }
        }
    }

    /**
     * 关键用户表单 submit 双击保护契约（2026-05-11）
     *
     * 用户视角：表单提交按钮在网络往返期间必须立刻锁定，避免：
     *   · 售后申请双击 → 重复工单 → 客服噪音
     *   · 注销账户双击 → 重复 POST → 服务端日志噪音
     *   · 主转化 / 发布 / 手机绑定 双击 → 重复支付 / 重复发布 / 重复短信
     *
     * 锁定模式之一即可：disabled = true / isSubmitting / setSubmitLoading / lockSubmit。
     * view 层不能用 HTML 默认 disabled（首次都点不了），必须 JS 在 submit 处理器里设。
     */
    public function testCriticalUserFormsHaveSubmitDoubleClickGuard(): void
    {
        $forms = [
            'home main conversion'     => 'assets/js/pages/home.js',
            'account settings logout'  => 'assets/js/pages/account-settings.js',
            'after-sales apply submit' => 'assets/js/pages/aftersales-apply.js',
        ];

        $lockPatterns = [
            '/\.disabled\s*=\s*true/',
            '/isSubmitting\s*=\s*true/',
            '/submitting\s*=\s*true/',
            '/logoutSubmitPending\s*=\s*true/',
            '/setSubmitLoading\s*\(\s*true/',
            '/lockSubmit\s*\(/',
        ];

        foreach ($forms as $label => $rel) {
            $script = (string) file_get_contents(self::REPO_ROOT . '/' . $rel);
            $matched = false;
            foreach ($lockPatterns as $pattern) {
                if (preg_match($pattern, $script) === 1) {
                    $matched = true;
                    break;
                }
            }
            self::assertTrue(
                $matched,
                "{$label} ({$rel}) lacks submit double-click guard "
                    . '(expected one of: disabled=true / isSubmitting=true / submitting=true / setSubmitLoading(true) / lockSubmit())'
            );
        }
    }

    public function testAccountConfirmActionsUseSharedDialogAndGuards(): void
    {
        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/account-settings.js');
        $pageUi = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/page-ui.js');
        $layout = (string) file_get_contents(self::REPO_ROOT . '/views/layouts/base.php');

        self::assertLessThan(
            strpos($layout, '<?php foreach ($extraJs as $js): ?>'),
            strpos($layout, "js/pages/page-ui.js"),
            'page-ui.js must load before page scripts so shared confirm is available'
        );
        self::assertStringContainsString('confirm: confirmAction', $pageUi, 'page-ui.js must expose the shared confirm adapter');
        foreach (['Escape', 'Tab', 'aria-modal', 'setLoading', 'previousFocus.focus'] as $contract) {
            self::assertStringContainsString($contract, $pageUi, "shared confirm adapter missing {$contract}");
        }
        self::assertStringContainsString('window.WXCPageUI.confirm', $script, 'account page must consume shared confirm adapter');
        self::assertStringContainsString('logoutSubmitPending = true', $script, 'logout submit must guard double submit');
        self::assertStringContainsString('deleteConfirmPending = true', $script, 'delete confirm must guard double submit');
        self::assertStringContainsString('return new Promise', $script, 'delete confirm must keep dialog controls disabled during async request');
        self::assertStringNotContainsString('function setDeleteLoading', $script, 'delete loading belongs to the shared confirm adapter');
    }

    public function testFrontendStandalonePagesDoNotUseInlineScriptOrEvents(): void
    {
        $paths = [
            'views/pages/wxpreview/show.php',
            'views/layouts/base.php',
            'views/layouts/payment.php',
            'views/error/403.php',
            'views/error/404.php',
            'views/error/500.php',
            'public/redirect/gongzhonghao.html',
            'public/redirect/gongyi.html',
        ];

        foreach ($paths as $relativePath) {
            $source = (string) file_get_contents(self::REPO_ROOT . '/' . $relativePath);
            self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/i', $source, $relativePath . ' must use external scripts');
            self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $source, $relativePath . ' must not use inline event attributes');
            self::assertStringNotContainsString('ontouchstart', $source, $relativePath);
        }
    }

    /**
     * page-ui.js 死代码回潮守护（2026-07-02 交互审查）。
     *
     * 全站视图/静态页均无 data-animate、.wxc-bottom-bar、label[data-plan]、#weuiToast
     * 钩子，且 .wxc-animate-in / .wxc-card--selected 效果类在任何 CSS 中不存在——
     * 对应 JS 块已删除。若要恢复某能力，须先在视图与 common.css 落地钩子/效果类。
     * 同时钉住仍有消费者的公开 API 面（voucher-refund/claim 用 setSubmitLoading，
     * 多页用 notify）。复制走 data-copy-target 委托，不挂公开 copy。
     */
    public function testPageUiCarriesNoDeadSelectorBlocks(): void
    {
        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/page-ui.js');

        foreach (['data-animate', 'wxc-bottom-bar', 'data-plan', 'weuiToast', 'weui-cell_warn', 'flow-choice'] as $deadHook) {
            self::assertStringNotContainsString($deadHook, $script, "page-ui.js 不得引用全站不存在的钩子 {$deadHook}（死代码勿回潮）");
        }

        foreach (['toast: showToast', 'notify: notify', 'setSubmitLoading: setSubmitLoading'] as $api) {
            self::assertStringContainsString($api, $script, "page-ui.js 公开 API 面须保留：{$api}");
        }
        self::assertStringNotContainsString('copy: copyText', $script, 'WXCPageUI.copy 无调用方，勿回潮');
        // payment/recovery 用 data-copy-target 委托；buy/success 走 buy-success.js 私有绑定。
        self::assertStringContainsString("closest('[data-copy-target]')", $script, '复制委托须保留（payment/recovery 使用）');
    }

    public function testStaticRedirectPagesUseExternalRedirectScript(): void
    {
        $script = self::REPO_ROOT . '/assets/js/pages/page-ui.js';
        self::assertFileExists($script);

        foreach (['public/redirect/gongzhonghao.html', 'public/redirect/gongyi.html'] as $relativePath) {
            $source = (string) file_get_contents(self::REPO_ROOT . '/' . $relativePath);
            self::assertStringContainsString('/app/assets/js/pages/page-ui.js', $source, $relativePath);
        }

        $scriptSource = (string) file_get_contents($script);
        self::assertStringContainsString("document.getElementById('qrcode')", $scriptSource);
        self::assertStringContainsString("document.getElementById('countdown')", $scriptSource);
        self::assertStringContainsString('window.location.href = target', $scriptSource);
    }

    /**
     * QR 渲染 API 守卫（2026-07-02）。
     *
     * assets/weui/js/qrcode.js 实为 qrcanvas v3.0.6（全局 window.qrcanvas），
     * 项目内不存在 window.QRCode。曾因误调 QRCode 构造器导致匿名成功页与
     * 公众号跳转页二维码静默不渲染（typeof 检查早退，连 claim URL 请求都被吞）。
     */
    public function testQrConsumersUseQrcanvasApiNotPhantomQrcodeGlobal(): void
    {
        $qrLib = (string) file_get_contents(self::REPO_ROOT . '/assets/weui/js/qrcode.js');
        self::assertStringContainsString('qrcanvas', $qrLib, 'qrcode.js 应为 qrcanvas 库');

        foreach ([
            'assets/js/pages/buy-success.js',
            'assets/js/pages/page-ui.js',
            'assets/js/pages/payment-wechat.js',
        ] as $rel) {
            $script = (string) file_get_contents(self::REPO_ROOT . '/' . $rel);
            self::assertStringNotContainsString('window.QRCode', $script, "{$rel} 不得引用不存在的 window.QRCode 全局（qrcode.js 是 qrcanvas 库）");
            if (strpos($script, 'qrcode') !== false || strpos($script, 'qrcanvas') !== false) {
                self::assertStringContainsString('qrcanvas.qrcanvas(', $script, "{$rel} QR 渲染须走 qrcanvas API");
            }
        }

        // 无 data-qr 时必须先请求 claim URL，不得因 QR 库检查早退吞掉请求
        $buySuccess = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/buy-success.js');
        self::assertMatchesRegularExpression(
            '/if\s*\(!url\)\s*\{\s*requestClaimUrl/',
            $buySuccess,
            'buy-success.js 须在缺 URL 时先请求 claim URL，再考虑渲染库可用性'
        );
    }

    // login 域守卫已迁出至 LoginInteractionContractTest（Q-07 拆桶）。

    // home 域守卫（od-id/gallery/keyframes/dev-router/上传管线/死钩子）已迁出至 HomeInteractionContractTest（Q-07 拆桶）。
}

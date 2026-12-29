<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class FrontendJourneyNarrativeContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    public function testJourneySsotNamesManagedMaterialsAsTheLiveCompleteHomepagePath(): void
    {
        $flow = (string) file_get_contents(self::ROOT . '/docs/flow-business.mmd');

        self::assertTrue(
            strpos($flow, 'PetMaterial') !== false || strpos($flow, 'wx_pet_deliveries') !== false,
            'SSOT must name managed pet-search materials as the live complete-homepage path'
        );
        self::assertStringContainsString('/user/materials', $flow);
        self::assertStringContainsString('/p/{public_id}', $flow);
        self::assertStringContainsString('延长支付窗口', $flow);
        self::assertDoesNotMatchRegularExpression(
            '/checkout\/restart[^\n]*新订单/',
            $flow,
            'checkout restart must extend the pay window, not place a new order'
        );
        self::assertTrue(
            strpos($flow, '未托管') !== false || strpos($flow, '历史') !== false,
            'voucher claim/redeem and /page /haibao must stay the unmanaged or historical path'
        );
        self::assertStringContainsString('无交付行', $flow);
        self::assertStringContainsString('fail-close', $flow);
        self::assertStringContainsString('不回落到卡券', $flow);
        self::assertTrue(
            strpos($flow, 'auto_use') !== false && (strpos($flow, '惰性') !== false || strpos($flow, '失效') !== false),
            'homepage auto_use must be inert once a delivery case exists'
        );
    }

    public function testHomeIsOneContinuousFormWithOneFinalAction(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');
        self::assertStringNotContainsString('data-journey-step', $view);
        self::assertStringNotContainsString('data-journey-next', $view);
        self::assertStringNotContainsString('data-journey-back', $view);
        self::assertStringNotContainsString('home-journey-steps', $view);
        self::assertStringNotContainsString('data-od-id="pet-section" hidden', $view);
        self::assertStringNotContainsString('data-od-id="photos-section" hidden', $view);
        self::assertStringNotContainsString('homeNearby', $view);
        self::assertStringNotContainsString('heroLocation', $view);
        self::assertStringContainsString('去确认订单', $view);
        self::assertSame(1, substr_count($view, 'type="submit"'));
        self::assertStringContainsString('<section class="app-plan-comparison"', $view);
        self::assertStringNotContainsString('<details class="app-plan-comparison"', $view);
        self::assertStringNotContainsString('current_step', $js);
        self::assertStringNotContainsString('journeyStep', $js);
        self::assertStringNotContainsString("window.addEventListener('popstate'", $js);
        self::assertStringNotContainsString('loadNearby', $js);
        self::assertStringNotContainsString('tencentMapCallback_', $js);
    }

    public function testSuccessPageNarratesSavedContextWithoutDuplicateEntry(): void
    {
        $success = (string) file_get_contents(self::ROOT . '/views/pages/buy/success.php');
        self::assertStringContainsString('资料已保存，请用微信绑定账户。', $success);
        self::assertStringNotContainsString('继续填写寻宠信息', $success);
    }

    public function testOrderDeliveryLinksAreGatedPerArtifactAndSecondaryInformationIsProgressive(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/order/detail.php');
        self::assertStringContainsString('$deliveryItems', $view);
        self::assertStringContainsString('$readyDeliveryItems', $view);
        self::assertStringContainsString('$failedDeliveryItems', $view);
        self::assertStringContainsString('$primaryDeliveryAction', $view);
        self::assertStringContainsString("'failed'", $view);
        self::assertStringContainsString('生成失败', $view);
        self::assertStringContainsString('申请人工处理', $view);
        self::assertStringContainsString("'label' => '打开' . (string)\$readyDeliveryItems[0]['name']", $view);
        self::assertStringContainsString('处理生成异常', $view);
        self::assertStringContainsString('查看素材进度', $view);
        self::assertStringContainsString('部分素材已可用', $view);
        self::assertStringContainsString('<details class="flow-disclosure"', $view);
        self::assertStringNotContainsString('$deliveryReady = $payTimeStamp > 0', $view);
        self::assertStringNotContainsString('>联系客服</a>', $view);
    }

    public function testAfterSalesStartsWithPurposeAndRevealsNecessaryFields(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/after-sales/apply.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/aftersales-apply.js');
        self::assertStringContainsString('说明问题并选择处理方式', $view);
        self::assertStringContainsString('id="aftersalesDetails"', $view);
        self::assertStringNotContainsString('id="aftersalesDetails" hidden', $view);
        self::assertStringContainsString('id="partialRefundAmount"', $view);
        self::assertStringNotContainsString('id="partialRefundAmount" hidden', $view);
        self::assertMatchesRegularExpression('/<section\b[^>]*id="partialRefundAmount"[^>]*>.*?<input\b[^>]*id="aftersalesRequestAmount"/s', $view, '无 JS 时部分退款金额输入须可见且可填写');
        self::assertStringContainsString('<noscript><p class="weui-cells__tips flow-note">浏览器未启用脚本，以下申请字段已全部展开；填写并核对后可直接提交。</p></noscript>', $view);
        self::assertStringContainsString('if (aftersalesDetails) aftersalesDetails.hidden = !checked;', $js);
        self::assertStringContainsString("if (amountWrap) amountWrap.hidden = !(checked && checked.value === '部分退款');", $js);
        self::assertStringContainsString('        toggleDetails();', $js, 'JS 启动时须立即按当前选择收敛字段');
        self::assertStringContainsString('href="/app/user">客服</a>', $view);
    }

    public function testNativeWeuiHierarchyDoesNotRegrowDecorativeSignals(): void
    {
        $root = self::ROOT;
        $css = (string) file_get_contents($root . '/assets/css/common.css');
        $login = (string) file_get_contents($root . '/views/pages/auth/wechat.php');
        $checkout = (string) file_get_contents($root . '/views/pages/payment/checkout.php');
        $checkoutJs = (string) file_get_contents($root . '/assets/js/pages/payment-checkout.js');
        $order = (string) file_get_contents($root . '/views/pages/order/detail.php');

        self::assertStringNotContainsString('.flow-kicker', $css);
        self::assertStringNotContainsString('backdrop-filter:', $css);
        self::assertStringNotContainsString('.checkout-method.is-selected', $css);
        self::assertStringNotContainsString("classList.toggle('is-selected'", $checkoutJs);
        self::assertStringNotContainsString('login-section-3', $login);
        self::assertSame(1, substr_count($checkout, '付款确认后将开始生成寻宠素材。'));
        self::assertStringNotContainsString('自动核销', $checkout);
        self::assertStringNotContainsString('完成后这里会出现可用链接', $order);
        self::assertStringContainsString(
            '.admin-nav__link[aria-current="page"]{background:var(--weui-FG-5,#ededed);color:var(--weui-FG-0);}',
            $css
        );
    }

    public function testKeyTaskPagesExposeOnePrimaryActionPerReachableState(): void
    {
        $singleStatePages = [
            'views/pages/home/index.php' => ['填写宠物信息，制作寻宠启事和海报', 'type="submit"'],
            'views/pages/auth/wechat.php' => ['登录后继续', 'id="authEnter"'],
            'views/pages/buy/success.php' => ['id="successHeroTitle"', 'id="successPrimaryAction"'],
            'views/pages/voucher/claim.php' => ['确认绑定到当前微信', 'id="submitBtn"'],
            'views/pages/after-sales/apply.php' => ['说明问题并选择处理方式', '提交处理申请'],
            'views/pages/account/settings.php' => ['id="account-next-action-title"', 'data-od-id="account-primary-action"'],
            'views/pages/payment/recovery.php' => ['id="paymentRecoveryTitle"', 'class="flow-btn weui-btn weui-btn_primary"'],
            'views/pages/poster/page.php' => ['看到请联系', 'poster-cta__call weui-btn weui-btn_primary'],
        ];

        foreach ($singleStatePages as $relative => [$taskMarker, $actionMarker]) {
            $view = (string) file_get_contents(self::ROOT . '/' . $relative);
            self::assertStringContainsString($taskMarker, $view, $relative . ' 必须明确当前主任务');
            self::assertSame(1, substr_count($view, $actionMarker), $relative . ' 每个可见状态只能有一个主行动');
            if ($relative !== 'views/pages/account/settings.php') {
                self::assertSame(1, substr_count($view, 'weui-btn_primary'), $relative . ' 不得出现竞争主 CTA');
            }
        }

        $claim = (string) file_get_contents(self::ROOT . '/views/pages/voucher/claim.php');
        self::assertStringContainsString('绑定后可在此微信查看订单和申请退款。', $claim);
        self::assertStringNotContainsString('填写资料', $claim);
        self::assertStringNotContainsString('申请售后', $claim);

        $checkout = (string) file_get_contents(self::ROOT . '/views/pages/payment/checkout.php');
        self::assertSame(1, substr_count($checkout, 'id="xcPayConfirm"'), '有效支付态只能有一个支付 CTA');
        self::assertSame(1, substr_count($checkout, 'id="checkoutRestartButton"'), '超时恢复态只能有一个重新支付 CTA');
        self::assertSame(2, substr_count($checkout, 'weui-btn_primary'), '收银台只允许有效态与超时态各自一个主 CTA');
        self::assertMatchesRegularExpression(
            '/<div\s+id="checkoutTimeoutPopup"[^>]*\bhidden\b[^>]*\binert\b[^>]*\baria-hidden="true"[^>]*>/',
            $checkout,
            '超时恢复态默认必须与有效支付态互斥，且不得以 dialog 角色进入无障碍树'
        );
        self::assertStringNotContainsString('id="checkoutTimeoutPopup" class="weui-popup__container popup-bottom checkout-timeout-popup" role="dialog"', $checkout);
    }

    public function testSecondaryTaskPagesKeepAnExplicitReturnOrRecoveryPath(): void
    {
        // 2026-11-21 前端重构：内页顶栏统一由 page-header 组件渲染，返回路径改由其参数声明。
        $contracts = [
            'views/pages/payment/checkout.php' => 'icon icon-109" aria-hidden="true"></span></a>',
            'views/pages/buy/success.php' => 'id="successExitAction"',
            'views/pages/order/list.php' => "'backAriaLabel' => '返回首页'",
            'views/pages/order/detail.php' => "'backHref' => '/app/orders', 'backLabel' => '订单', 'backAriaLabel' => '返回订单列表'",
            'views/pages/voucher/claim.php' => "View::component('page-header'",
            'views/pages/voucher/refund.php' => "'backHref' => '/app/orders?status=pending_use'",
            'views/pages/after-sales/apply.php' => "'backHref' => '/app/order?n=' . urlencode(\$orderNumberText)",
            'views/pages/account/settings.php' => "'backAriaLabel' => '返回首页'",
            'views/pages/auth/wechat.php' => "'backAriaLabel' => '返回首页'",
            'views/pages/payment/recovery.php' => 'class="flow-btn weui-btn weui-btn_primary"',
            'views/pages/poster/page.php' => "View::component('page-header'",
        ];

        foreach ($contracts as $relative => $returnOrRecoveryMarker) {
            $view = (string) file_get_contents(self::ROOT . '/' . $relative);
            self::assertStringContainsString($returnOrRecoveryMarker, $view, $relative . ' 必须提供显式返回或当前状态的恢复行动');
        }
    }

    public function testHomeHeroIdentityDoesNotPropagateToSecondaryPages(): void
    {
        $secondaryPages = glob(self::ROOT . '/views/pages/*/*.php') ?: [];
        self::assertNotEmpty($secondaryPages);

        foreach ($secondaryPages as $path) {
            $isHomePage = $path === self::ROOT . '/views/pages/home/index.php';
            if ($isHomePage) {
                continue;
            }
            $view = (string) file_get_contents($path);
            self::assertStringNotContainsString('home-hero-card', $view, $path . ' 不得复制首页 hero');
            self::assertStringNotContainsString('home-hero-copy', $view, $path . ' 不得复制首页 hero');
            self::assertStringNotContainsString('class="home-top"', $view, $path . ' 不得复制首页 hero');
        }
    }

    public function testRuntimeMarkupHasNoExecutableInlineScriptOrEventHandlers(): void
    {
        $allowedDataScripts = ['admin/views/layout/footer.php' => 'application/json'];
        $violations = [];

        foreach ($this->runtimeMarkupFiles() as $path) {
            $relative = substr($path, strlen(self::ROOT) + 1);
            $contents = (string) file_get_contents($path);
            if (preg_match('/\son[a-z][a-z0-9_-]*\s*=/i', $contents) === 1) {
                $violations[] = $relative . ' 含内联事件处理器';
            }
            preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $contents, $scripts, PREG_SET_ORDER);
            foreach ($scripts as $script) {
                $attributes = (string) ($script[1] ?? '');
                if (preg_match('/\bsrc\s*=/i', $attributes) === 1) {
                    continue;
                }
                $allowedType = $allowedDataScripts[$relative] ?? '';
                if ($allowedType !== '' && preg_match('/\btype\s*=\s*["\']' . preg_quote($allowedType, '/') . '["\']/i', $attributes) === 1) {
                    continue;
                }
                $violations[] = $relative . ' 含可执行 inline script';
            }
        }

        self::assertSame([], $violations, "运行时内联脚本违例：\n" . implode("\n", $violations));
    }

    public function testRuntimeNeverIntroducesDarkMode(): void
    {
        $paths = array_merge(
            $this->runtimeMarkupFiles(),
            [self::ROOT . '/assets/css/common.css'],
            glob(self::ROOT . '/assets/js/*.js') ?: [],
            glob(self::ROOT . '/assets/js/**/*.js') ?: [],
            glob(self::ROOT . '/assets/js/**/**/*.js') ?: [],
            glob(self::ROOT . '/admin/assets/js/*.js') ?: [],
            glob(self::ROOT . '/admin/assets/js/**/*.js') ?: [],
            glob(self::ROOT . '/admin/assets/js/**/**/*.js') ?: []
        );
        $patterns = [
            '/prefers-color-scheme\s*:\s*dark/i',
            '/\bcolor-scheme\s*:\s*(?:only\s+)?dark\b/i',
            '/\bdata-(?:theme|mode)\s*=\s*["\']dark["\']/i',
            '/\b(?:dark-mode|theme-dark)\b/i',
            '/classList\.(?:add|toggle)\(\s*["\']dark["\']/i',
        ];
        $violations = [];

        foreach (array_unique($paths) as $path) {
            $contents = (string) file_get_contents($path);
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $violations[] = substr($path, strlen(self::ROOT) + 1);
                    break;
                }
            }
        }

        self::assertSame([], $violations, "本项目不需要 Dark mode：\n" . implode("\n", $violations));
    }

    public function testAccountAuthErrorsLegalAndRedirectPagesKeepReducedHierarchy(): void
    {
        $account = (string) file_get_contents(self::ROOT . '/views/pages/account/settings.php');
        $login = (string) file_get_contents(self::ROOT . '/views/pages/auth/wechat.php');
        $error403 = (string) file_get_contents(self::ROOT . '/views/error/403.php');
        $error404 = (string) file_get_contents(self::ROOT . '/views/error/404.php');
        $error500 = (string) file_get_contents(self::ROOT . '/views/error/500.php');
        $charity = (string) file_get_contents(self::ROOT . '/public/redirect/gongyi.html');

        self::assertStringContainsString('class="login-brand-logo" src="/app/assets/img/logo.png"', $login, '登录门须用现有 logo 建立必要品牌识别');
        self::assertStringNotContainsString('flow-brand-logo', $login, '登录页不得复用首页营销式品牌组件');
        self::assertStringNotContainsString('flow-header--green', $login, '登录说明须保持安静的原生 WeUI 层级');
        self::assertStringNotContainsString('登录授权</h2>', $login, '协议和唯一登录动作之间不再插入重复标题');
        self::assertStringContainsString('<h2 id="login-purpose-title" class="weui-msg__title">登录后继续</h2>', $login);
        self::assertStringContainsString('class="weui-msg__opr-area"', $login, '协议与主 CTA 须收进 WeUI msg 操作区');
        self::assertStringNotContainsString('home-hero-card', $login, '登录门不得复制首页 hero 结构');
        self::assertStringNotContainsString('服务器开小差了', $error500, '错误页使用直接、可行动文案');
        foreach ([$error403, $error404, $error500] as $errorView) {
            self::assertStringNotContainsString('回首页看看', $errorView);
        }
        self::assertStringNotContainsString('<a class="flow-top-action" href="/app/">首页</a>', $charity, '同一页不得提供两个等价首页出口');
        self::assertStringContainsString("<?php if (\$accountProjectionPage['admin_dashboard_url'] !== ''): ?>", $account, '无后台入口时不得渲染空页脚');
    }

    public function testLegalPagesUseTopbarAsTheOnlyDocumentTitle(): void
    {
        $pages = [
            'public/legal/value-added-service-agreement.html' => 'legal-h1-center',
            'public/legal/collection-list.html' => 'legal-h1-center',
            'public/legal/personal-information-protection-guidelines.html' => '<h2>个人信息保护指引</h2>',
            'public/legal/privacy/info-table.html' => 'legal-subtitle-strong',
            'public/legal/privacy/ad-partner.html' => 'legal-subtitle-strong',
            'public/legal/privacy/android-sdk.html' => 'legal-subtitle-strong',
        ];

        foreach ($pages as $relative => $duplicateTitleHook) {
            $html = (string) file_get_contents(self::ROOT . '/' . $relative);
            self::assertStringNotContainsString($duplicateTitleHook, $html, $relative . ' 不得在页头后重复文档标题');
            self::assertSame(1, substr_count($html, '<h1'), $relative . ' 只保留页头中的一个主标题');
        }
    }

    public function testStaticRedirectPagesDoNotConsumeRetiredFlowKicker(): void
    {
        $redirectPages = glob(self::ROOT . '/public/redirect/*.html') ?: [];
        self::assertNotEmpty($redirectPages, '静态跳转页清单不能为空');

        foreach ($redirectPages as $redirectPage) {
            $html = (string) file_get_contents($redirectPage);
            self::assertStringNotContainsString('flow-kicker', $html, basename($redirectPage) . ' 不得重新消费已退役的 flow-kicker');
        }

        $gongzhonghao = (string) file_get_contents(self::ROOT . '/public/redirect/gongzhonghao.html');
        self::assertStringContainsString('alt="微寻宠" width="64" height="64"', $gongzhonghao);
    }

    /** @return list<string> */
    private function runtimeMarkupFiles(): array
    {
        $files = [];
        foreach (['views', 'admin/views', 'public'] as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                self::ROOT . '/' . $directory,
                FilesystemIterator::SKIP_DOTS
            ));
            foreach ($iterator as $file) {
                /** @var SplFileInfo $file */
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'html'], true)) {
                    continue;
                }
                $files[] = $file->getPathname();
            }
        }
        if (is_file(self::ROOT . '/sitemap.html')) {
            $files[] = self::ROOT . '/sitemap.html';
        }

        sort($files);
        return $files;
    }
}

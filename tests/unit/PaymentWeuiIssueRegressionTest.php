<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PaymentWeuiIssueRegressionTest extends TestCase
{
    public function testCheckoutKeepsBusyStateUntilNavigationActuallyReturns(): void
    {
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');

        self::assertStringNotContainsString('}, 15000);', $script);
        self::assertStringNotContainsString('支付方式打开时间较长。如未完成付款，可重新尝试。', $script);
        self::assertStringContainsString('if (event.persisted || submitLocked || awaitingExternalReturn)', $script);
    }

    public function testCheckoutCountdownAndProviderStatesAreProgrammaticallyAvailable(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/payment/checkout.php');
        $checkoutScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');
        $jsapi = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_jsapi.php');
        $wechat = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_wechat.php');

        self::assertStringNotContainsString('id="checkoutCountdown" aria-hidden="true"', $view);
        self::assertStringContainsString('aria-label="<?php echo View::e($countdownCopy[\'phase\'] === \'expired\' ? $countdownCopy[\'label\'] : \'交易剩余时间 \' . $remainingAccessibleText); ?>"', $view);
        self::assertStringContainsString("wrap.setAttribute('aria-label', accessibleRemainingLabel(seconds));", $checkoutScript);
        self::assertStringContainsString('id="paymentSelectFallbackTip" class="weui-cells__tips checkout-payment-tip" role="status" aria-live="polite" aria-atomic="true"', $view);
        self::assertStringContainsString("tip.classList.toggle('weui-cells__tips_warn', !!warning)", $checkoutScript);
        self::assertStringNotContainsString('id="statusText"', $jsapi, 'jsapi 面板不再保留与 statusAnnouncement 重复的状态行');
        self::assertStringNotContainsString('id="statusText" role="status"', $jsapi);
        self::assertStringContainsString('id="statusBlock" role="status" aria-live="polite" aria-atomic="true"', $jsapi);
        self::assertSame(1, substr_count($jsapi, 'role="status" aria-live="polite" aria-atomic="true"'));
        self::assertStringContainsString('id="statusAnnouncement">等待打开微信支付</span>', $jsapi);
        self::assertStringContainsString('id="statusBlock" role="status" aria-live="polite" aria-atomic="true"', $wechat);
    }

    public function testExpiredRestartAndCheckoutFailuresHaveRecoverableHtmlContracts(): void
    {
        $handoff = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/PaymentCheckoutController.php');
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');
        $recovery = (string) file_get_contents(APP_ROOT . '/views/pages/payment/recovery.php');

        self::assertMatchesRegularExpression('/CheckoutHandoffResult::error\(\s*409,/', $handoff);
        self::assertStringContainsString('付款结果正在确认，请勿重复付款', $handoff);
        self::assertStringContainsString('CheckoutWindow::resume', $handoff);
        self::assertStringNotContainsString('function expiredRestartResult', $handoff);
        self::assertStringContainsString("\$this->recoveryData(\$input['checkoutId'], \$selection['method'], \$pricing['price'])", $handoff);
        self::assertStringContainsString("renderPaymentView('pages/payment/recovery'", $controller);
        self::assertStringNotContainsString("text/plain; charset=utf-8", $controller);
        self::assertStringNotContainsString('response.status === 410', $script);
        self::assertStringContainsString('付款结果以支付平台发给微寻宠的通知为准', $recovery);
        self::assertStringNotContainsString('支付未发起，不会扣款。', $recovery);
        self::assertStringNotContainsString('未扣款，已填信息已保留。', (string) file_get_contents(APP_ROOT . '/views/pages/payment/checkout.php'));
        self::assertStringContainsString('重新打开收银台', (string) file_get_contents(APP_ROOT . '/views/pages/payment/checkout.php'));
        // 2026-11-21 前端重构：结算恢复页顶栏复用 page-header 组件（自定义 checkout-back 返回图标）。
        self::assertStringContainsString("View::component('page-header'", $recovery, '恢复页顶栏须复用 page-header 组件');
        self::assertStringContainsString("'backHtml' => '<a class=\"checkout-back\" href=\"' . View::e(\$recoveryUrlText) . '\"", $recovery);
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $recoveryHeader = View::component('page-header', ['backHtml' => '<span></span>', 'title' => '确认并支付']);
        self::assertStringContainsString('<header class="weui-header bg-white">', $recoveryHeader);
        self::assertStringContainsString('<span class="icon icon-109" aria-hidden="true"></span>', $recovery);
        self::assertStringContainsString('返回首页，稍后确认', $recovery);
        self::assertStringContainsString('返回首页', $recovery);
        self::assertStringContainsString('if (!$safeMethod || !empty($checkoutSession) || $checkoutId === \'\')', $handoff);
        self::assertStringContainsString("CheckoutHandoffResult::error(400, '支付会话已失效，请返回首页重新确认')", $handoff);
        self::assertStringNotContainsString('<main', $recovery);
    }

    public function testGatewayActionsExposeWeuiBusyAndPersistentStatusContracts(): void
    {
        $checkout = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');
        $alipayView = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_alipay.php');
        $alipayScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-alipay.js');
        $wechatView = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_wechat.php');
        $wechatScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-wechat.js');
        $jsapiView = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_jsapi.php');
        $jsapiScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-wechat-jsapi.js');

        self::assertStringContainsString("btn.setAttribute('aria-busy', 'true')", $checkout);
        self::assertStringNotContainsString("btn.removeAttribute('aria-busy')", $checkout);
        self::assertStringContainsString('class="payment-primary-action payment-primary-action--alipay weui-btn weui-btn_primary"', $alipayView);
        self::assertStringContainsString('id="alipayStatus" role="status" aria-live="polite"', $alipayView);
        self::assertStringContainsString("button.setAttribute('aria-busy', 'true')", $alipayScript);
        self::assertStringNotContainsString("button.removeAttribute('aria-busy')", $alipayScript);
        self::assertStringContainsString('class="payment-primary-action payment-primary-action--wechat weui-btn weui-btn_primary"', $wechatView);
        self::assertStringContainsString('id="wechatGatewayStatus" role="status" aria-live="polite"', $wechatView);
        self::assertStringContainsString("button.setAttribute('aria-disabled', 'true')", $wechatScript);
        self::assertStringContainsString("window.WXCGatewayHandoff.claim('wechat_h5')", $wechatScript);
        self::assertStringContainsString("if (previouslyOpened) {\n      disableMwebRetry();", $wechatScript);
        self::assertStringContainsString("if (previouslyOpened) {\n        disableAlipayRetry();", $alipayScript);
        self::assertStringContainsString('function disableMwebRetry()', $wechatScript);
        self::assertStringContainsString('function disableAlipayRetry()', $alipayScript);
        self::assertStringNotContainsString('if (previouslyOpened && status)', $wechatScript);
        self::assertStringNotContainsString('if (previouslyOpened && status)', $alipayScript);
        self::assertStringContainsString("providerPage ? providerPage.querySelector('[role=\"status\"]')", $checkout);
        self::assertStringNotContainsString('你可以再次尝试当前支付方式', $checkout);
        self::assertStringContainsString('id="payNowButton" aria-describedby="statusAnnouncement"', $jsapiView);
        self::assertStringContainsString('id="wechatJsapiRecoveryLink"', $jsapiView);
        self::assertStringNotContainsString('/app/payment/checkout/cancel', $jsapiScript);
        self::assertStringNotContainsString('/app/payment/checkout/retry', $jsapiScript);
        self::assertStringNotContainsString('retryAfterExplicitCancel', $jsapiScript);
        self::assertStringContainsString("fetch('/app/payment/checkout/abort-attempt'", $jsapiScript);
        self::assertStringContainsString("if (errMsg.indexOf('cancel') !== -1)", $jsapiScript);
        self::assertStringContainsString('已取消支付，可再次支付或返回修改服务信息', $jsapiScript);
        self::assertStringNotContainsString('已返回微信支付。付款结果仍在确认，请勿重复付款。', $jsapiScript);
        self::assertStringContainsString("fetch('/app/payment/checkout/abort-attempt'", $checkout);
        // 支付跳转页用真实品牌 SVG（brand_icon.php 单一来源），禁用字母占位图标
        foreach (['alipay' => $alipayView, 'wechat' => $wechatView, 'jsapi' => $jsapiView] as $label => $partial) {
            self::assertStringNotContainsString('>支<', $partial, "{$label} 不得用字母占位图标");
            self::assertStringNotContainsString('>微<', $partial, "{$label} 不得用字母占位图标");
            self::assertStringNotContainsString('>扫<', $partial, "{$label} 不得用字母占位图标");
            self::assertStringContainsString("require __DIR__ . '/brand_icon.php';", $partial, "{$label} 须经 brand_icon.php 渲染品牌图标");
            self::assertStringContainsString('class="payment-icon" aria-hidden="true"', $partial, "{$label} 图标容器不带品牌修饰类");
        }
        $unknownFailureStart = "        invoked = false;\n        showPollRecovery({";
        $unknownFailureOffset = strpos($jsapiScript, $unknownFailureStart);
        self::assertNotFalse($unknownFailureOffset);
        $unknownFailureEnd = strpos($jsapiScript, "\n    }\n", (int) $unknownFailureOffset);
        self::assertNotFalse($unknownFailureEnd);
        $unknownFailureBranch = substr(
            $jsapiScript,
            (int) $unknownFailureOffset,
            (int) $unknownFailureEnd - (int) $unknownFailureOffset
        );
        self::assertStringContainsString("showPollRecovery({\n            message: '暂时无法确认微信支付结果", $unknownFailureBranch);
        self::assertStringContainsString('poller.poll();', $unknownFailureBranch);
        self::assertStringNotContainsString("setGatewayButton('重新打开微信支付', false)", $unknownFailureBranch);
        self::assertStringNotContainsString("setCheckoutButton('重新支付', false)", $unknownFailureBranch);
    }

    public function testProviderHeadingsTimeoutIsolationAndWechatErrorsStayUnambiguous(): void
    {
        $checkout = (string) file_get_contents(APP_ROOT . '/views/pages/payment/checkout.php');
        $checkoutScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');
        $success = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');
        $wechat = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_wechat.php');

        // 2026-11-21 前端重构：网关顶栏复用 page-header 组件（titleTag=h2，保持 provider 页二级标题语义）。
        self::assertStringContainsString("'titleTag' => 'h2'", $checkout, '网关顶栏须显式声明 h2 标题语义');
        self::assertStringContainsString("'title' => \$gatewayTitle", $checkout);
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $gatewayHeader = View::component('page-header', ['titleTag' => 'h2', 'title' => '支付宝支付']);
        self::assertStringContainsString('<h2 class="weui-header-title f-black">支付宝支付</h2>', $gatewayHeader);
        self::assertStringNotContainsString('<h1', $gatewayHeader, '网关顶栏不得再引入第二个 h1');
        self::assertStringContainsString("var providerPage = document.querySelector('.checkout-provider-page')", $checkoutScript);
        self::assertStringContainsString('if (providerPage) providerPage.inert = true;', $checkoutScript);
        // #407 基线：标题措辞调整为「凭证正在生成 / 付款成功」。
        self::assertStringContainsString("\$isProcessing ? '凭证正在生成' : '付款成功'", $success);
        self::assertStringNotContainsString("\$isProcessing ? '正在生成凭证' : '完成账户绑定'", $success);
        self::assertStringContainsString('<?php elseif ($isNative && empty($error)): ?>', $wechat);
        self::assertStringContainsString('<?php elseif (empty($error)): ?>', $wechat);
        self::assertStringContainsString('role="alert"', $wechat);
    }

    public function testRecoveryResultAndPendingClaimExposeAccessibleState(): void
    {
        $recovery = (string) file_get_contents(APP_ROOT . '/views/pages/payment/recovery.php');
        $success = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');

        self::assertStringContainsString('aria-labelledby="paymentRecoveryTitle" tabindex="-1"', $recovery);
        self::assertStringContainsString('role="status" aria-live="polite" aria-atomic="true"', $recovery);
        self::assertStringContainsString('class="flow-btn weui-btn weui-btn_primary"', $success);
        self::assertStringContainsString('aria-disabled="true" aria-busy="true"', $success);
    }

    public function testNativeQrFailureAndPendingClaimKeepAccessibleRecoveryPaths(): void
    {
        $wechatView = (string) file_get_contents(APP_ROOT . '/views/pages/payment/partials/gateway_wechat.php');
        $wechatScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-wechat.js');
        $successView = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');
        $successScript = (string) file_get_contents(APP_ROOT . '/assets/js/pages/buy-success.js');

        self::assertStringNotContainsString('wechatQrRefreshForm', $wechatView);
        self::assertStringContainsString('返回首页，稍后确认', $wechatView);
        self::assertStringContainsString('function showQrRecovery(message)', $wechatScript);
        self::assertStringContainsString("showQrRecovery('二维码暂时无法显示", $wechatScript);
        self::assertStringNotContainsString('refreshForm.hidden = false;', $wechatScript);
        self::assertStringContainsString("container.setAttribute('role', 'img')", $wechatScript);
        self::assertStringNotContainsString('refreshButton.focus();', $wechatScript);

        self::assertStringContainsString('正在准备微信绑定…', $successView);
        self::assertStringContainsString('role="img" aria-label="微信绑定二维码"', $successView);
        self::assertStringContainsString('二维码不可用，请使用此链接完成微信绑定', $successScript);
        self::assertStringContainsString('claimReadyAnnounced', $successScript);
        self::assertStringNotContainsString('action.focus();', $successScript);
        self::assertStringNotContainsString('>✓<', $successView, '成功图标用 WeUI 原生 weui-icon-success，不用文本字形');
        self::assertStringContainsString('weui-icon-success weui-icon_msg', $successView);
    }

    public function testBuySuccessSeparatesLoadingFailureRecoveryAndPageLandmarkStates(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/buy-success.js');

        self::assertStringContainsString('class="weui-loading"', $view);
        self::assertStringContainsString('id="successExitAction"', $view);
        self::assertStringNotContainsString('buy-success-page page weui-msg', $view);
        self::assertStringNotContainsString('<main class="flow-content">', $view);
        self::assertStringContainsString('<div class="flow-content">', $view);
        self::assertStringContainsString("if (!resp.ok) throw new Error('claim_status_' + resp.status);", $script);
        self::assertStringContainsString('function showDeliveryFailure(message, recoveryUrl)', $script);
        self::assertStringContainsString('function showPollingFailure(message)', $script);
        self::assertStringContainsString("title.textContent = '凭证生成失败';", $script);
        self::assertStringContainsString("title.textContent = '暂时无法刷新进度';", $script);
        self::assertStringContainsString("showPollingFailure('网络不稳定，已停止自动刷新", $script);
        self::assertStringContainsString("showPollingFailure('自动刷新已暂停", $script);
        self::assertStringContainsString("action.classList.remove('weui-btn_disabled')", $script);
        self::assertStringContainsString("action.removeAttribute('aria-busy')", $script);
        self::assertStringNotContainsString('action.focus();', $script);
        self::assertStringContainsString("action.textContent = recoveryUrl ? '查看订单恢复说明' : '返回首页查看服务入口';", $script);
        self::assertStringContainsString("say('网络连接异常，正在重试", $script);
        self::assertStringContainsString("status.classList.toggle('success-status-line--warning'", $script);
    }
}

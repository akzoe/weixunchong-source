<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 支付渠道健壮性契约（支付前后端审查 P3 收尾）。
 *
 *  1. 支付宝 total_amount 须规范为 2 位小数字符串（number_format），而非直传 float；
 *     虽然支付宝通常容忍，但 2 位小数是其金额字段的规范要求。
 *  2. 微信 JSAPI 收银台倒计时超时后须 clearInterval(pollTimer) 停止 check-status 轮询，
 *     避免超时后每 3s 空转（Native 版已停，JSAPI 版对齐）。
 */
final class PaymentChannelHardeningContractTest extends TestCase
{
    /**
     * 轮询状态机唯一实现（Q-02 code-judo，2026-07-03）：
     * check-status 轮询的间隔预算/终态消费/网络重试反馈全部收敛在
     * assets/js/pages/payment-status-poller.js 的 createStatusPoller 工厂——
     * native 与 jsapi 两页只做接线，不得各自复制一份状态机（改策略必漏一边）。
     */
    private static function poller(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/payment-status-poller.js');
    }

    /** 两个轮询页超时分支须经 poller.stop() 停止空转，且不得自带 failStreak 状态机。 */
    public function testPollingPagesDelegateToSharedPoller(): void
    {
        foreach (['payment-wechat.js', 'payment-wechat-jsapi.js'] as $file) {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/' . $file);
            self::assertStringContainsString('WXCPaymentPoller.createStatusPoller', $src, $file . ' 须委托共享 poller 工厂');
            self::assertMatchesRegularExpression(
                '/remaining\s*<=\s*0\s*&&\s*!paid[\s\S]{0,520}poller\.stop\(\)/',
                $src,
                $file . ' 倒计时超时分支须 poller.stop() 停止空转轮询'
            );
            self::assertStringNotContainsString('failStreak', $src, $file . ' 不得自带失败计数状态机（防复制粘贴回潮）');
            self::assertStringNotContainsString('setInterval(pollStatus', $src, $file . ' 不得自建轮询 interval');
        }
    }

    /**
     * 轮询节奏须与服务端限流预算兼容：GET /payment/check-status 限流 10 次/30s；
     * 3s interval 恰好贴满上限，invoke 成功后手动补询即 429。默认 4s 钉死在 poller 一处。
     */
    public function testPollerDefaultIntervalLeavesRateLimitBudget(): void
    {
        self::assertMatchesRegularExpression(
            '/intervalMs\s*\|\|\s*4000/',
            self::poller(),
            'poller 默认间隔须 4000ms：3s 会贴满 check_status 限流（10 次/30s）'
        );
    }

    /**
     * 支付页只关心“异步付款是否已确认”。新交付订单可能正在生成、已生成或生成失败，
     * 都不会带 voucher_code；历史卡券订单仍可附带 voucher_code。
     */
    public function testPollerConsumesPaymentConfirmedWithoutCouplingDeliveryStates(): void
    {
        $poller = self::poller();
        self::assertMatchesRegularExpression(
            '/json\\.payment_confirmed\\s*===\\s*true/',
            $poller,
            'poller 须以 payment_confirmed 结束轮询'
        );
        self::assertStringContainsString("finish(json.voucher_code || '');", $poller);
        self::assertStringNotContainsString("json.status === 'paid_processing'", $poller);
        self::assertStringNotContainsString("json.status === 'paid' && json.voucher_code", $poller);
        self::assertStringNotContainsString('ready_private', $poller);
        self::assertStringNotContainsString('generation_failed', $poller);
    }

    /**
     * 网络失败重试策略：fetch 失败不得中断轮询（interval 固定重试），
     * 连续失败须给「网络不稳」反馈、恢复后还原状态文案。
     */
    public function testPollerKeepsRetryingWithNetworkFeedback(): void
    {
        $src = self::poller();

        self::assertMatchesRegularExpression('/failStreak\s*\+=\s*1/', $src, 'poller 须统计连续失败次数');
        self::assertStringContainsString('网络不稳', $src, '连续失败须给用户可见反馈');
        self::assertMatchesRegularExpression('/statusBeforeWarn/', $src, '恢复后须还原告警前文案');
        self::assertDoesNotMatchRegularExpression(
            '/catch\s*\(function\s*\(\)\s*\{\s*\}\)/',
            $src,
            '网络失败不得静默空吞（零反馈）'
        );
    }

    /**
     * HTTP 失败必须有确定的恢复路径，而非把 JSON 解析失败静默当作 pending：
     * 403 立即停表并提示返回收银台；429 读取 Retry-After；5xx 只有限重试，
     * 其余网络失败恢复时才还原原文案。两个微信页面只提供 onRecovery 接线。
     */
    public function testPollerMakesHttpFailuresRecoverableWithoutDuplicatingStateMachine(): void
    {
        $src = self::poller();

        self::assertStringContainsString('response.status === 403', $src);
        self::assertStringContainsString("stopWithRecovery('无权确认支付结果", $src);
        self::assertStringContainsString("response.status === 429", $src);
        self::assertStringContainsString("response.headers.get('Retry-After')", $src);
        self::assertStringContainsString('serverFailureStreak', $src);
        self::assertStringContainsString('服务暂时不可用，请稍后再确认支付结果。', $src);
        self::assertStringNotContainsString('.then(function (r) { return r.json(); })', $src);

        foreach (['payment-wechat.js', 'payment-wechat-jsapi.js'] as $file) {
            $page = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/' . $file);
            self::assertStringContainsString('onRecovery:', $page, $file . ' 须接线共享恢复回调');
            self::assertStringNotContainsString('serverFailureStreak', $page, $file . ' 不得复制 HTTP 重试状态机');
        }
        $jsapi = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/payment-wechat-jsapi.js');
        self::assertStringContainsString("document.getElementById('wechatJsapiRecoveryLink')", $jsapi);
    }

    /**
     * loading 图标可隐藏契约：weui.css 的 .weui-loading{display:inline-block}（类选择器）
     * 会覆盖 UA 样式表的 [hidden]{display:none}（属性选择器特异性更低），HTML hidden 属性
     * 单独不生效——支付成功/超时后转圈图标会一直转。须由 common.css 补
     * .weui-loading[hidden]{display:none;} 兜住，且两轮询页统一用 hidden 属性隐藏
     * （不得用无 CSS 规则支撑的 is-hidden 类）。
     */
    public function testLoadingIconHiddenAttributeActuallyHides(): void
    {
        $root = dirname(__DIR__, 2);

        $css = (string) file_get_contents($root . '/assets/css/common.css');
        self::assertMatchesRegularExpression(
            '/\.weui-loading\[hidden\]\s*\{\s*display\s*:\s*none/',
            $css,
            'common.css 须有 .weui-loading[hidden]{display:none}：类选择器 display 会压过 UA 的 [hidden] 规则'
        );

        foreach (['payment-wechat.js', 'payment-wechat-jsapi.js'] as $file) {
            $src = (string) file_get_contents($root . '/assets/js/pages/' . $file);
            self::assertStringNotContainsString(
                "classList.add('is-hidden')",
                $src,
                $file . ' 不得用 is-hidden 类隐藏 loading（common.css 无付款页作用域的 is-hidden 规则）'
            );
            self::assertMatchesRegularExpression(
                '/\.hidden\s*=/',
                $src,
                $file . ' 须用 hidden 属性隐藏 loading 图标'
            );
        }
    }

    /** JSAPI 环境探测：无 WeixinJSBridge（非微信环境）须给「请在微信内打开」回退而非静默失败。 */
    public function testJsapiFallsBackWhenBridgeMissing(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/payment-wechat-jsapi.js');

        self::assertMatchesRegularExpression(
            '/!window\.WeixinJSBridge[\s\S]{0,160}请在微信内打开/',
            $src,
            'JSAPI 无桥环境须提示「请在微信内打开」'
        );
    }

    /** JSAPI 超时后不得重用旧参数，必须进入只读付款确认。 */
    public function testJsapiTimeoutDelegatesToCheckoutRecoveryAndBlocksOldParameters(): void
    {
        $root = dirname(__DIR__, 2);
        $jsapi = (string) file_get_contents($root . '/assets/js/pages/payment-wechat-jsapi.js');
        $jsapiTemplate = (string) file_get_contents($root . '/views/pages/payment/partials/gateway_jsapi.php');
        $checkout = (string) file_get_contents($root . '/assets/js/pages/payment-checkout.js');

        self::assertStringContainsString('window.WXCCheckoutRecovery = { expire: markExpired }', $checkout);
        self::assertStringNotContainsString('restart_unchanged_checkout', $checkout);
        self::assertStringNotContainsString('checkoutRestartForm', $checkout);
        self::assertStringContainsString("'deadlineMs' => (int) (\$checkoutExpiresAt ?? 0) * 1000", $jsapiTemplate);
        self::assertMatchesRegularExpression(
            '/deadlineMs[\s\S]{0,220}Date\.now\(\)/',
            $jsapi,
            'JSAPI 倒计时须使用 checkout 绝对截止时间，而非重新开始固定时长'
        );
        self::assertMatchesRegularExpression(
            '/remaining\s*<=\s*0\s*&&\s*!paid[\s\S]{0,720}expired\s*=\s*true[\s\S]{0,720}setGatewayButton\(\'付款结果确认中\',\s*true\)[\s\S]{0,720}WXCCheckoutRecovery\.expire\(\)/',
            $jsapi,
            'JSAPI 超时须禁用旧按钮并委托 checkout recovery'
        );
        self::assertMatchesRegularExpression(
            '/function invokePayment\(\)\s*\{\s*if \(expired\) return;/',
            $jsapi,
            '超时后不得再次调用旧 JSAPI 参数'
        );
        self::assertMatchesRegularExpression(
            '/getBrandWCPayRequest[\s\S]{0,160}if \(expired\) return;/',
            $jsapi,
            '迟到的 JSAPI 回调不得重新开放旧支付请求'
        );
    }

    /**
     * 独立网关页（pages/payment/wechat|alipay|wechat_jsapi）已于 2026-07-03 删除：
     * 收银台收敛到 checkout.php + partials 后它们无任何渲染点。此守卫防止死代码回潮；
     * 逃生出路契约由半屏面板三条关闭路径承担（交互点测 gateway-* 断言）。
     */
    public function testStandaloneGatewayPagesStayDeleted(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (['wechat.php', 'alipay.php', 'wechat_jsapi.php'] as $file) {
            self::assertFileDoesNotExist(
                $root . '/views/pages/payment/' . $file,
                "独立网关页 {$file} 已删除（收银台=checkout.php+partials），不得回潮"
            );
        }
    }
}

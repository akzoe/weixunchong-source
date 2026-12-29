<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 订单详情页渲染契约（2026-07-03 订单详情页面组整改）。
 *
 *   1. 权益时间线 statusClass → data-status 映射须穷举 OrderBenefitService 的输出值域
 *      （service 新增状态类而视图不消费 = 静默落入 pending 灰点，进度失真）；
 *   2. CANCELED（超时未付自动关闭）不得渲染成「等待付款」+「暂无权益进度」死路——
 *      须显式告知已关闭并给重新购买出路；
 *   3. AI 润色文案输出必须转义，复制按钮 target 须为可解析选择器且带成功反馈，
 *      复制链降级（clipboard → execCommand → 失败 toast）不得静默。
 */
final class OrderDetailViewContractTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';

    public function testBenefitStatusClassMappingIsExhaustive(): void
    {
        $service = (string) file_get_contents(self::APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php');

        // service 输出值域固定四类：statusClass()/pyqStatusClass() 与内联三元只允许这四个
        preg_match_all("/'(status-[a-z]+)'/", $service, $m);
        $emitted = array_unique($m[1]);
        sort($emitted);
        self::assertSame(
            ['status-active', 'status-done', 'status-expired', 'status-processing'],
            $emitted,
            'OrderBenefitService statusClass 值域漂移：视图映射须同步扩展'
        );

        // 视图映射穷举消费：done/active/expired 显式分支 + 其余落 pending
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');
        foreach (['status-done', 'status-active', 'status-expired'] as $cls) {
            self::assertStringContainsString("'{$cls}'", $view, "detail.php 须显式消费 {$cls}");
        }
        foreach (['data-status="done">可用', 'data-status="cancelled">服务已结束', 'data-status="cancelled">生成失败', 'data-status="pending">生成中'] as $deliveryStatus) {
            self::assertStringContainsString($deliveryStatus, $view, '素材交付徽标须消费统一状态语义：' . $deliveryStatus);
        }
        self::assertMatchesRegularExpression(
            "/data-status=\"/",
            $view,
            '时间线徽标须输出 data-status 统一 5 值语义'
        );
    }

    public function testCanceledOrderRendersClosedStateWithRepurchasePath(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertMatchesRegularExpression(
            "/CANCELED/",
            $view,
            'detail.php 须显式处理 CANCELED（超时未付自动关闭），不得让已取消订单渲染成「等待付款」'
        );
        self::assertStringContainsString('订单已关闭', $view, 'CANCELED 须告知用户订单已关闭');
        self::assertMatchesRegularExpression(
            '/\$isCanceled[\s\S]{0,400}href="\/app\/"[^>]*class="flow-btn weui-btn weui-btn_primary">重新购买/',
            $view,
            'CANCELED 底部主行动须为可点的「重新购买」出路，而非灰 span 死路'
        );
    }

    public function testDeliveryLinksRequireTheSameUsingPaidStateAsTheirTargets(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertStringContainsString("\$orderStateText === 'USING'", $view);
        self::assertStringContainsString("(string)(\$order['trade_state'] ?? '') === 'SUCCESS'", $view);
        self::assertStringContainsString('!$deliveryTargetsAvailable', $view);
        self::assertStringContainsString('服务已到期。公开页、海报和朋友圈素材的链接已失效。', $view);
        self::assertStringNotContainsString('公开页、海报和朋友圈素材可在本页查看。', $view);
    }

    public function testAiPolishedTextIsEscapedAndCopyInteractionIsWired(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertMatchesRegularExpression(
            '/id="aiPolishedText"><\?= View::e\(\$aiText\) \?>/',
            $view,
            'AI 文案是用户可控输入的加工产物，输出必须经 View::e 转义'
        );
        self::assertStringContainsString('data-order-copy-target="#aiPolishedText"', $view, '复制按钮 target 须为可解析的 CSS 选择器（带 #）');
        self::assertStringContainsString('data-copy-toast="已复制"', $view, '复制成功须有 toast 反馈文案');

        $script = (string) file_get_contents(self::APP_ROOT . '/assets/js/pages/order-detail.js');
        self::assertStringContainsString("closest('[data-order-copy-target]')", $script, '复制委托缺失则详情页按钮点了没反应');
        self::assertStringContainsString("document.execCommand('copy') === true", $script, 'execCommand 返回 false 时不得误报成功');
        self::assertStringContainsString("setCopyStatus('复制失败", $script, '降级仍失败不得静默');
    }

    public function testVoucherRedeemCopyLivesInTheSnapshotNotOnlyProcessingTitle(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertStringContainsString('>凭证状态</span>', $view);
        self::assertStringContainsString('>凭证已核销</span>', $view);
    }

    public function testUnavailableProgressIsStatusTextWithRealReturnActionNotDisabledButton(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertStringContainsString('当前暂无可展示的素材进度', $view);
        self::assertStringContainsString('href="/app/orders" class="flow-btn weui-btn weui-btn_primary">返回订单列表</a>', $view);
        self::assertStringNotContainsString('weui-btn_disabled', $view);
        self::assertStringNotContainsString('aria-disabled="true">暂无权益进度', $view);
    }

    public function testProcessingDeliveryHasSyncPathAndUnpaidServiceEndIsUnavailable(): void
    {
        $controller = (string) file_get_contents(self::APP_ROOT . '/controllers/OrderController.php');
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');
        $script = (string) file_get_contents(self::APP_ROOT . '/assets/js/pages/order-detail.js');

        self::assertStringContainsString("'extraJs'  => ['js/pages/order-detail.js']", $controller);
        self::assertStringContainsString('if ($payTimeStamp <= 0)', $controller);
        self::assertStringContainsString('支付后开始计算', $view);
        self::assertStringContainsString('支付结果确认后，可在订单中查看后续进度。', $view);
        self::assertStringContainsString('id="orderSyncForm"', $view);
        self::assertStringContainsString('action="/app/order/sync"', $view);
        self::assertStringContainsString('刷新素材状态', $view);
        self::assertStringContainsString("window.location.reload()", $script);
    }

    public function testPendingPaymentBannerShowsAmountDueOnlyForNonVoucherOrders(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertMatchesRegularExpression(
            '/\$statusPhase === \'pending_pay\' && !\$isVoucherRedeem[\s\S]{0,200}应付 ¥<\?= View::e\(\$priceText\) \?>/',
            $view,
            '待付横幅须显示应付金额，且凭证核销单不得出现'
        );
    }

    public function testAftersalesEntrySplitsManagedDeliveryFromHistoricalOrder(): void
    {
        $controller = (string) file_get_contents(self::APP_ROOT . '/controllers/OrderController.php');
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/order/detail.php');

        self::assertStringContainsString('loadPaymentReturnProjection($orderNumber)', $controller);
        self::assertStringContainsString("'/app/delivery/aftersales?t='", $controller);
        self::assertStringContainsString("'/app/aftersales?order_number=' . \$orderNumberEnc", $view);
        self::assertStringContainsString('$managedAftersalesHref', $view);
        self::assertStringContainsString('$aftersalesHref', $view);
        self::assertStringNotContainsString('href="/app/aftersales?order_number=<?= urlencode($orderNumberText) ?>"', $view);
    }
}

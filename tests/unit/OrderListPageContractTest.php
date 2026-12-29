<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 守护订单列表前台 view 契约（G07 整改强化为渲染级矩阵）：
 * - pending voucher 卡片只含「申请退款」CTA（卡券发布已删除）
 * - 徽标矩阵：OrderState 5 值 + 凭证退款域 3 虚拟态 + aftersales 3 态逐一钉死
 *   文本与 data-status；未知状态回退不得渲染空徽标（无未知状态漏渲染）
 * - 空态/单条/多条三种数据形态渲染正确，入口可见性（tab 导航/快捷面板/空态 CTA）恒在
 * - view 消费的 $order 字段 ⊆ OrderRepository::LIST_COLUMNS ∪ 控制器虚拟订单键（AC4 字段对齐）
 */
final class OrderListPageContractTest extends TestCase
{
    private const VIEW = APP_ROOT . '/views/pages/order/list.php';

    protected function setUp(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
    }

    /** @param array<string,mixed> $overrides */
    private static function orderRow(array $overrides = []): array
    {
        return array_merge([
            'order_number'     => '20260421120000abcdef01',
            'order_state'      => 'USING',
            'order_msg'        => '进行中',
            'submit_time'      => '2026-07-01 10:00:00',
            'pay_time_stamp'   => time() - 3600,
            'vip_days'         => 7,
            'pay_plan'         => 138.0,
            'pay_name'         => '联系人',
            'pay_petname'      => '小花',
            'trade_state'      => 'SUCCESS',
            'aftersales_state' => 'NOT_APPLIED',
        ], $overrides);
    }

    /** @param array<int,array<string,mixed>> $orders */
    private static function render(array $orders, string $activeStatus = 'all', array $pagination = []): string
    {
        return View::renderPartial('pages/order/list', [
            'orders' => $orders,
            'activeStatus' => $activeStatus,
            'pagination' => $pagination,
        ]);
    }

    private static function badgeOf(string $html): array
    {
        self::assertSame(1, preg_match(
            '/class="flow-status" data-status="([^"]*)">([^<]*)</u',
            $html,
            $m
        ), '应渲染恰一个订单卡徽标');
        return ['data' => $m[1], 'text' => $m[2]];
    }

    public function testOrderListScriptLetsRealNavbarHrefsNavigate(): void
    {
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/order-list.js');
        self::assertStringContainsString("$(document).off('click', '.weui-navbar__item')", $js);
        self::assertStringContainsString('stopImmediatePropagation', $js);
        self::assertStringContainsString(', true)', $js);
    }

    public function testPendingVoucherCardExposesRefundCta(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        self::assertStringContainsString('/app/voucher/refund?voucher_code=', $view);
        self::assertStringContainsString('申请退款', $view);
        self::assertStringNotContainsString('去填写', $view);
        self::assertStringNotContainsString('/app/publish', $view);
    }

    public function testPendingUseVoucherCardRefundEntryCarriesItsVoucherCode(): void
    {
        // #405：待使用卡片的「申请退款」必须把当前凭证码带进退款页，
        // 裸 /app/voucher/refund 会让用户落进只有历史记录的空选页。
        foreach (['todo', 'pending_use'] as $status) {
            $html = self::render([self::orderRow([
                'is_voucher' => true,
                'voucher_code' => 'XC202601010001',
                'order_state' => 'PENDINGUSE',
            ])], $status);

            self::assertStringContainsString(
                'href="/app/voucher/refund?voucher_code=XC202601010001"',
                $html,
                "{$status} 的待使用卡片「申请退款」必须携带当前凭证码"
            );
            self::assertStringNotContainsString('href="/app/voucher/refund"', $html, "{$status} 不得渲染不带凭证码的裸退款入口");
        }
    }

    // ── AC2 徽标矩阵：订单态 + 凭证退款域虚拟态 ─────────────────

    /** @return array<string,array{string,string,string}> state → [state, 期望文本, 期望 data-status] */
    public static function orderStateBadgeProvider(): array
    {
        return [
            'PENDINGUSE' => ['PENDINGUSE', '待使用', 'pending'],
            'PENDINGPAY' => ['PENDINGPAY', '待支付', 'pending'],
            'USING'      => ['USING', '进行中', 'active'],
            'FINISHED'   => ['FINISHED', '已完成', 'done'],
            'CANCELED'   => ['CANCELED', '已关闭', 'cancelled'],
            'VOUCHER_REFUND_REVIEW' => ['VOUCHER_REFUND_REVIEW', '退款审核中', 'pending'],
            'VOUCHER_REFUNDING'     => ['VOUCHER_REFUNDING', '退款处理中', 'active'],
            'VOUCHER_REFUNDED'      => ['VOUCHER_REFUNDED', '已退款', 'refunded'],
            'VOUCHER_REFUND_FAILED' => ['VOUCHER_REFUND_FAILED', '退款需人工核对', 'cancelled'],
        ];
    }

    /** @dataProvider orderStateBadgeProvider */
    public function testOrderStateBadgeMatrix(string $state, string $expectedText, string $expectedData): void
    {
        $badge = self::badgeOf(self::render([self::orderRow(['order_state' => $state])]));
        self::assertSame($expectedText, $badge['text'], "state {$state} 徽标文本");
        self::assertSame($expectedData, $badge['data'], "state {$state} data-status");
    }

    public function testOrderStateMatrixCoversWholeOrderStateEnum(): void
    {
        // OrderState 值域扩张时本矩阵必须跟着补——差集非空即失败。
        $covered = array_column(self::orderStateBadgeProvider(), 0);
        self::assertSame([], array_values(array_diff(OrderState::ALL, $covered)), '徽标矩阵未覆盖 OrderState 全值域');
    }

    public function testUnknownOrderStateFallsBackToOrderMsg(): void
    {
        $badge = self::badgeOf(self::render([self::orderRow(['order_state' => 'SOMETHING_NEW', 'order_msg' => '自定义提示'])]));
        self::assertSame('自定义提示', $badge['text'], '未知状态应回退 order_msg');
        self::assertSame('pending', $badge['data'], '未知状态 data-status 应回退 pending');
    }

    public function testUnknownOrderStateWithEmptyMsgNeverRendersEmptyBadge(): void
    {
        // 无未知状态漏渲染：order_msg 为空串时不得渲染空文本徽标
        $badge = self::badgeOf(self::render([self::orderRow(['order_state' => 'SOMETHING_NEW', 'order_msg' => ''])]));
        self::assertSame('处理中', $badge['text'], 'order_msg 空串必须兜底「处理中」，不得渲染空徽标');
    }

    // ── AC2 徽标矩阵：aftersales tab ────────────────────────────

    /** @return array<string,array{string,string,string}> */
    public static function aftersalesBadgeProvider(): array
    {
        return [
            'APPLIED'    => ['APPLIED', '售后申请中', 'pending'],
            'IN_PROCESS' => ['IN_PROCESS', '售后处理中', 'active'],
            'COMPLETED'  => ['COMPLETED', '售后已完成', 'done'],
        ];
    }

    /** @dataProvider aftersalesBadgeProvider */
    public function testAftersalesBadgeMatrix(string $state, string $expectedText, string $expectedData): void
    {
        $html = self::render([self::orderRow(['aftersales_state' => $state])], 'aftersales');
        $badge = self::badgeOf($html);
        self::assertSame($expectedText, $badge['text'], "aftersales {$state} 徽标文本");
        self::assertSame($expectedData, $badge['data'], "aftersales {$state} data-status");
    }

    public function testEveryBadgeDataStatusHasCssTone(): void
    {
        // 徽标 data 值域必须在 common.css 有语义色，防止新状态渲染成无样式灰徽标。
        $css = (string) file_get_contents(APP_ROOT . '/assets/css/common.css');
        $dataValues = ['pending', 'active', 'done', 'cancelled', 'refunded'];
        foreach ($dataValues as $value) {
            self::assertStringContainsString('.flow-status[data-status="' . $value . '"]', $css, "data-status={$value} 缺 CSS 语义色");
        }

        $view = (string) file_get_contents(self::VIEW);
        preg_match_all("/'data' => '([a-z]+)'/", $view, $m);
        self::assertSame([], array_values(array_diff(array_unique($m[1]), $dataValues)), 'view 使用了 CSS 未定义的 data-status 值');
    }

    // ── AC3 空/单/多三形态 + 入口可见性 ─────────────────────────

    public function testEmptyStateRendersGuidanceAndKeepsEntries(): void
    {
        $html = self::render([]);
        self::assertStringContainsString('还没有订单', $html);
        self::assertStringContainsString('href="/app/"', $html, '空态须有返回首页出口');
        // #407 基线：待使用凭证快捷入口已并入筛选深链，空态保留售后恢复入口。
        self::assertStringContainsString('/app/orders?status=aftersales', $html, '空态须保留售后恢复入口');
        self::assertDoesNotMatchRegularExpression(
            '/id="ordersErrorSummary"[^>]*role="alert"/',
            $html,
            '无 query error 时错误摘要不得以 alert 角色进树'
        );
        self::assertMatchesRegularExpression(
            '/id="ordersErrorSummary"[^>]*\bhidden\b[^>]*\binert\b/',
            $html
        );
        self::assertStringNotContainsString('weui-media-box_text', $html, '空态不得渲染订单卡');
        self::assertEntryPanelsVisible($html);
    }

    public function testFilteredEmptyStateDescribesFilterAndReturnsToAllOrders(): void
    {
        $html = self::render([], 'in_use');

        self::assertStringContainsString('“进行中”分类下暂无订单', $html);
        self::assertStringContainsString('您可以切换分类或查看全部订单。', $html);
        self::assertStringContainsString('href="/app/orders?status=all"', $html);
        self::assertStringContainsString('查看全部订单', $html);
        self::assertStringNotContainsString('买过的会出现在这里', $html);
    }

    public function testActiveFilterIsExposedAsCurrentPage(): void
    {
        $html = self::render([], 'in_use');

        self::assertSame(1, substr_count($html, 'aria-current="page"'));
        self::assertMatchesRegularExpression(
            '/aria-current="page" href="\/app\/orders\?status=in_use"/',
            $html
        );
    }

    public function testAftersalesDeepLinkUsesSingleAriaCurrentAndDistinctHeading(): void
    {
        $html = self::render([self::orderRow(['aftersales_state' => 'APPLIED'])], 'aftersales');

        self::assertSame(1, substr_count($html, 'aria-current="page"'));
        self::assertStringContainsString('href="/app/orders?status=aftersales" aria-current="page"', $html);
        self::assertStringContainsString('<h1 class="weui-header-title f-black">退款与人工处理</h1>', $html);
        self::assertMatchesRegularExpression(
            '/class="weui-navbar__item weui-bar__item_on"[^>]*href="\/app\/orders\?status=todo"/',
            $html,
            '4 tab 视觉高亮仍落在待处理'
        );
    }

    public function testFinishedTabIsCanonicalFinishedQueryAndCurrentWhenActive(): void
    {
        $html = self::render([], 'finished');

        self::assertStringContainsString('href="/app/orders?status=finished"', $html);
        self::assertMatchesRegularExpression(
            '/aria-current="page" href="\/app\/orders\?status=finished"/',
            $html
        );
        self::assertStringNotContainsString('href="/app/orders?status=done"', $html);
    }

    public function testSingleOrderRendersOneCardWithDetailLink(): void
    {
        $html = self::render([self::orderRow()]);
        self::assertSame(1, substr_count($html, 'class="weui-media-box weui-media-box_text"'));
        self::assertStringContainsString('/app/order?n=20260421120000abcdef01', $html, '订单卡须有详情跳转');
        self::assertStringNotContainsString('还没有订单', $html);
        self::assertEntryPanelsVisible($html);
    }

    public function testFailedRefundVoucherOffersOnlyRefundReviewAction(): void
    {
        $html = self::render([self::orderRow([
            'is_voucher' => true,
            'voucher_code' => 'XC202601010001',
            'order_state' => 'VOUCHER_REFUND_FAILED',
        ])], 'aftersales');

        self::assertStringContainsString('核对退款', $html);
        self::assertStringContainsString('/app/voucher/refund?voucher_code=XC202601010001', $html);
        self::assertStringNotContainsString('去填写', $html);
    }

    public function testOrderActionsMeetTouchTargetMinimum(): void
    {
        $weui = preg_replace('/\s+/', '', (string) file_get_contents(APP_ROOT . '/assets/weui/css/weui.css')) ?? '';

        self::assertMatchesRegularExpression('/\.weui-form-preview__ft\{[^}]*line-height:50px/', $weui);
        self::assertStringContainsString('weui-form-preview__btn', (string) file_get_contents(self::VIEW));
    }

    public function testProcessingOrderUsesOneDistinctProgressActionWithoutReloadingCurrentFilter(): void
    {
        $html = self::render([self::orderRow(['order_state' => 'USING'])], 'in_use');

        self::assertStringNotContainsString('href="/app/orders?status=in_use" class="weui-form-preview__btn', $html);
        self::assertStringNotContainsString('查看最新状态', $html);
        self::assertSame(1, substr_count($html, '/app/order?n=20260421120000abcdef01'));
        self::assertStringContainsString('aria-label="查看素材与进度：小花"', $html);
        self::assertStringNotContainsString('查看素材与进度</a>', $html);
    }

    public function testRepeatedOrderActionsIncludeTheirOrderContext(): void
    {
        $pending = self::render([self::orderRow([
            'order_state' => 'PENDINGPAY',
            'pay_petname' => '',
        ])], 'todo');

        // #407 基线：动作语境「寻宠号」统一改「订单号」。
        self::assertMatchesRegularExpression('/aria-label="查看详情：订单号 [^"]+"/', $pending);
        self::assertMatchesRegularExpression('/aria-label="继续支付：订单号 [^"]+"/', $pending);
    }

    public function testCardCopyFollowsWhatTheUserNeedsNow(): void
    {
        $pending = self::render([self::orderRow(['order_state' => 'PENDINGPAY'])], 'todo');
        self::assertStringContainsString('>待支付</span> · ¥138.00</p>', $pending);
        self::assertStringNotContainsString('填写宠物信息', $pending);
        self::assertStringNotContainsString('还剩', $pending);

        $voucher = self::render([self::orderRow([
            'is_voucher' => true,
            'voucher_code' => 'XC202601010001',
            'order_state' => 'PENDINGUSE',
        ])], 'todo');
        self::assertStringContainsString('>待使用</span> · 可退款 · ¥138.00 · ••••010001</p>', $voucher);
        self::assertStringNotContainsString('填写宠物信息', $voucher);

        $using = self::render([self::orderRow(['order_state' => 'USING'])], 'in_use');
        self::assertStringContainsString('>进行中</span> · 还剩7天</p>', $using);

        $finished = self::render([self::orderRow(['order_state' => 'FINISHED'])], 'finished');
        self::assertStringContainsString('>已完成</span> · 7月1日</p>', $finished);

        $refund = self::render([self::orderRow([
            'is_voucher' => true,
            'voucher_code' => 'XC202601010001',
            'order_number' => 'XC202601010001',
            'order_state' => 'VOUCHER_REFUND_REVIEW',
        ])], 'aftersales');
        self::assertStringContainsString('>退款审核中</span> · ¥138.00 · ••••010001</p>', $refund);

        $todoAftersales = self::render([self::orderRow([
            'order_state' => 'USING',
            'aftersales_state' => 'APPLIED',
        ])], 'todo');
        self::assertStringContainsString('>售后申请中</span> · 7月1日</p>', $todoAftersales);
        self::assertStringNotContainsString('查看素材与进度：', $todoAftersales);
    }

    public function testManagedOrderShowsDeliverySecondaryStatusBelowServiceBadge(): void
    {
        // #476：服务期「进行中」徽标不动，真实交付行文案作为次级状态行。
        $html = self::render([self::orderRow([
            'order_state' => 'USING',
            'delivery_status_label' => '生成遇到问题',
        ])], 'in_use');

        self::assertStringContainsString('>进行中</span>', $html);
        self::assertStringContainsString('<p class="weui-media-box__desc">素材：生成遇到问题</p>', $html);

        $plain = self::render([self::orderRow(['order_state' => 'USING'])], 'in_use');
        self::assertStringNotContainsString('素材：', $plain);
    }

    public function testMaterialTasksLinkToOwnerDetailAndKeepOverlappingReasonsVisible(): void
    {
        $html = self::render([self::orderRow([
            'aftersales_state' => 'IN_PROCESS', 'generation_failed' => 1, 'has_new_clue' => 1,
            'delivery_status_label' => '公开中',
        ])], 'todo');
        self::assertSame('售后处理中', self::badgeOf($html)['text']);
        self::assertStringContainsString('素材：公开中', $html);
        self::assertStringContainsString('生成失败', $html);
        self::assertStringContainsString('新线索', $html);
        self::assertStringContainsString('href="/app/order?n=20260421120000abcdef01"', $html);
        self::assertStringNotContainsString('继续支付', $html);
    }

    public function testMaterialRefundKeepsItsOwnProgressInsteadOfShowingCompletedCase(): void
    {
        foreach (['refunding' => '退款处理中', 'failed_review' => '退款人工核对中', 'completed' => '退款已完成'] as $refund => $text) {
            $html = self::render([self::orderRow([
                'aftersales_state' => 'COMPLETED', 'refund_status' => $refund,
            ])], 'aftersales');
            self::assertSame($text, self::badgeOf($html)['text']);
        }
    }

    public function testMultipleOrdersRenderAllCards(): void
    {
        $orders = [
            self::orderRow(['order_number' => '20260421120000abcdef01']),
            self::orderRow(['order_number' => '20260421120000abcdef02', 'order_state' => 'FINISHED']),
            self::orderRow(['order_number' => '20260421120000abcdef03', 'order_state' => 'CANCELED']),
        ];
        $html = self::render($orders);
        self::assertSame(3, substr_count($html, 'class="weui-media-box weui-media-box_text"'));
        foreach (['abcdef01', 'abcdef02', 'abcdef03'] as $suffix) {
            self::assertStringContainsString($suffix, $html);
        }
        self::assertEntryPanelsVisible($html);
    }

    public function testQueryErrorShowsInPageAlert(): void
    {
        $_GET['error'] = '您有多张待使用卡券，请先选择一张。';
        try {
            $html = self::render([], 'pending_use');
        } finally {
            unset($_GET['error']);
        }

        self::assertStringContainsString('id="ordersErrorSummary"', $html);
        self::assertStringContainsString('您有多张待使用卡券，请先选择一张。', $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertDoesNotMatchRegularExpression(
            '/id="ordersErrorSummary"[^>]*\bhidden\b/',
            $html
        );
    }

    public function testNextPageKeepsTheCurrentFilterAndUsesOnlyOpaqueCursor(): void
    {
        $html = self::render([self::orderRow()], 'aftersales', [
            'has_next' => true,
            'next_url' => '/app/orders?status=aftersales&cursor=eyJ0IjoiMjAyNi0wOC0xNCIsInMiOiJvcmRlciIsImkiOjF9',
        ]);

        self::assertStringContainsString('aria-label="订单分页"', $html);
        self::assertStringContainsString('加载更多', $html);
        self::assertStringContainsString('status=aftersales&amp;cursor=', $html);
        self::assertStringNotContainsString('openid=', $html);
        self::assertStringNotContainsString('order_number=', $html);
    }

    private static function assertEntryPanelsVisible(string $html): void
    {
        // 4 tab 导航
        foreach (['all', 'todo', 'in_use', 'finished'] as $tab) {
            self::assertStringContainsString('href="/app/orders?status=' . $tab . '"', $html, "缺 {$tab} tab");
        }
        // 页尾快捷面板保留订单域入口，避免用户丢失售后恢复路径。
        // #407 基线：待使用凭证入口已并入筛选深链（pending_use 仍可由 controller 接受）。
        self::assertStringContainsString('退款与人工处理', $html);
        self::assertStringNotContainsString('href="/app/user"', $html);
        // 顶栏返回路径
        self::assertStringContainsString('<nav class="weui-header-left" aria-label="页面导航"><a class="f-black" href="/app/" aria-label="返回首页">首页</a></nav>', $html);
    }

    // ── AC4 view 消费字段与 repository 查询列对齐 ────────────────

    public function testViewConsumesOnlyRepositoryListColumnsOrVirtualKeys(): void
    {
        require_once APP_ROOT . '/core/modules/OrderRecords/OrderRepository.php';
        $listColumns = (new ReflectionClassConstant(OrderRepository::class, 'LIST_COLUMNS'))->getValue();
        $allowed = array_map('trim', explode(',', (string) $listColumns));
        // 控制器 fetchPendingVouchersAsOrders 虚拟订单附加键 + #476 OrderListProjection 交付投影键
        $allowed = array_merge($allowed, ['is_voucher', 'voucher_code', 'delivery_status_label', 'generation_failed', 'has_new_clue', 'refund_status']);

        $view = (string) file_get_contents(self::VIEW);
        preg_match_all("/\\\$order\\['([a-z_]+)'\\]/", $view, $m);
        $consumed = array_unique($m[1]);

        self::assertNotEmpty($consumed);
        self::assertSame(
            [],
            array_values(array_diff($consumed, $allowed)),
            'view 消费了 LIST_COLUMNS/虚拟键之外的字段（repository 不会返回，恒空）'
        );
    }
}

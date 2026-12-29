<?php
// P2-14: 单轴 ?status 参数；P3 · 行动语义 4 tab 收敛
// nav 仅显示 4 项；细分 URL（pending_pay / pending_use / aftersales）仍由 controller 接受用于深链
// 2026-05-08 重构：从三件套改为两件套（.page + .page-bd + .page-hd）— owner 决策：hero 弧形底仅 home/login 使用
$activeStatus = $activeStatus ?? 'all';
$errorMessage = InputFilter::sanitizeString((string)($_GET['error'] ?? ''), 200);
$tabs = [
    'all'      => '全部',
    'todo'     => '待处理',
    'in_use'   => '进行中',
    'finished' => '已完成',
];
$navActiveMap = [
    'pending_pay' => 'todo',
    'pending_use' => 'todo',
    'aftersales'  => 'todo',
];
$navActive = $navActiveMap[$activeStatus] ?? $activeStatus;
// P2-6: data 字段 = 跨前后台统一 5 值语义（pending|active|done|cancelled|refunded）
$statusMap = [
    'PENDINGUSE' => ['text' => '待使用', 'data' => 'pending'],
    'PENDINGPAY' => ['text' => '待支付', 'data' => 'pending'],
    'USING'      => ['text' => '进行中', 'data' => 'active'],
    'FINISHED'   => ['text' => '已完成', 'data' => 'done'],
    'CANCELED'   => ['text' => '已关闭', 'data' => 'cancelled'],
    // 凭证退款域三态（2026-07-02 用户旅程审查：退款过程必须对用户可见）
    'VOUCHER_REFUND_REVIEW' => ['text' => '退款审核中', 'data' => 'pending'],
    'VOUCHER_REFUNDING'     => ['text' => '退款处理中', 'data' => 'active'],
    'VOUCHER_REFUNDED'      => ['text' => '已退款',     'data' => 'refunded'],
    'VOUCHER_REFUND_FAILED' => ['text' => '退款需人工核对', 'data' => 'cancelled'],
    'VOUCHER_USED'          => ['text' => '已使用', 'data' => 'done'],
    'VOUCHER_EXPIRED'       => ['text' => '已过期', 'data' => 'cancelled'],
];
$aftersalesStatusMap = [
    'APPLIED'    => ['text' => '售后申请中', 'data' => 'pending'],
    'IN_PROCESS' => ['text' => '售后处理中', 'data' => 'active'],
    'COMPLETED'  => ['text' => '售后已完成', 'data' => 'done'],
];
$materialRefundMap = [
    'approved' => ['text' => '退款处理中', 'data' => 'active'],
    'retry_pending' => ['text' => '退款处理中', 'data' => 'active'],
    'refunding' => ['text' => '退款处理中', 'data' => 'active'],
    'reconciliation_required' => ['text' => '退款人工核对中', 'data' => 'pending'],
    'failed_review' => ['text' => '退款人工核对中', 'data' => 'pending'],
    'completed' => ['text' => '退款已完成', 'data' => 'refunded'],
];
$headerMap = [
    'todo'        => ['title' => '待处理'],
    'in_use'      => ['title' => '进行中'],
    'finished'    => ['title' => '已完成'],
    'aftersales' => ['title' => '退款与人工处理'],
    'pending_use' => ['title' => '待使用凭证'],
];
$headerKey = isset($headerMap[$activeStatus]) ? $activeStatus : $navActive;
$header = $headerMap[$headerKey] ?? ['title' => '我的订单'];
$pageHeading = $activeStatus === 'aftersales' ? $header['title'] : '我的订单';
$isFilteredEmpty = $activeStatus !== 'all';
$emptyTitle = $isFilteredEmpty ? '“' . $header['title'] . '”分类下暂无订单' : '还没有订单';
$emptyDesc = $isFilteredEmpty
    ? '您可以切换分类或查看全部订单。'
    : '下单后，您可以在这里查看订单和处理进度。';
$emptyPrimary = $isFilteredEmpty
    ? ['text' => '查看全部订单', 'href' => '/app/orders?status=all']
    : ['text' => '去首页', 'href' => '/app/'];
?>
<div class="flow-page visual-page page">
    <div class="flow-shell">
        <?php echo View::component('page-header', [
            'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
            'title' => $pageHeading,
        ]); ?>

        <nav class="weui-navbar" aria-label="订单筛选">
            <?php foreach ($tabs as $key => $label): ?>
                <a class="weui-navbar__item<?= $navActive === $key ? ' weui-bar__item_on' : '' ?>"<?= $activeStatus === $key ? ' aria-current="page"' : '' ?> href="/app/orders?status=<?= View::e($key) ?>"><?= View::e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <div
            id="ordersErrorSummary"
            class="weui-cells__tips weui-cells__tips_warn"
            tabindex="-1"
            <?php if ($errorMessage !== ''): ?>
            role="alert"
            aria-live="assertive"
            aria-atomic="true"
            <?php else: ?>
            hidden
            inert
            aria-hidden="true"
            <?php endif; ?>
        ><?= $errorMessage !== '' ? View::e($errorMessage) : '' ?></div>

        <?php if (empty($orders)): ?>
            <?php echo View::component('result-card', [
                'class' => 'weui-msg order-empty-state',
                'attrs' => ' data-od-id="orders-section-2"',
                'titleId' => 'orders-empty-title',
                'title' => $emptyTitle,
                'desc' => $emptyDesc,
                'actions' => [[
                    'href' => (string) $emptyPrimary['href'],
                    'label' => (string) $emptyPrimary['text'],
                    'variant' => 'primary',
                ]],
            ]); ?>
        <?php else: ?>
            <section data-od-id="orders-section-2" class="weui-panel">
                <div class="weui-panel__bd">
                <?php foreach ($orders as $order):
                    $orderState = (string) ($order['order_state'] ?? '');
                    // 未知状态回退徽标不得为空文本：order_msg 空串也兜底「处理中」
                    $orderMessageText = trim((string) ($order['order_msg'] ?? ''));
                    if ($orderMessageText === '') {
                        $orderMessageText = '处理中';
                    }
                    $submitTimeText = (string) ($order['submit_time'] ?? '');
                    $dateTs = strtotime($submitTimeText);
                    $dateLabel = $dateTs === false ? $submitTimeText : date('n月j日', $dateTs);
                    $isVoucher = !empty($order['is_voucher']);
                    $asState = (string) ($order['aftersales_state'] ?? '');
                    // 凭证虚拟订单（含退款域）始终按 order_state，不走售后映射
                    $useAftersales = !$isVoucher && (
                        $activeStatus === 'aftersales'
                        || $asState === 'APPLIED'
                        || $asState === 'IN_PROCESS'
                    );
                    $refundStatus = (string) ($order['refund_status'] ?? '');
                    if (!$isVoucher && isset($materialRefundMap[$refundStatus])) {
                        $status = $materialRefundMap[$refundStatus];
                    } elseif ($useAftersales) {
                        $status = $aftersalesStatusMap[$asState] ?? ['text' => $asState !== '' ? $asState : '处理中', 'data' => 'pending'];
                    } else {
                        $status = $statusMap[$orderState] ?? ['text' => $orderMessageText, 'data' => 'pending'];
                    }
                    $voucherCode  = (string)($order['voucher_code'] ?? '');
                    $deliveryStatusLabel = trim((string)($order['delivery_status_label'] ?? ''));
                    $petName      = trim((string)($order['pay_petname'] ?? ''));
                    $statusData   = (string)($status['data'] ?? 'pending');
                    $orderNumber  = (string)$order['order_number'];
                    $orderActionContext = $petName !== '' ? $petName : '订单号 ' . View::displayId($orderNumber);
                    $price        = number_format((float)($order['pay_plan'] ?? 0), 2);
                    $priceLabel   = '¥' . $price;
                    $idLabel      = View::displayId($orderNumber);
                    // 状态唯一口径 = computeOrderStates(normalizeOrderSnapshot)：PENDINGPAY 恒在
                    // 30min 续付窗口内（≥1800s 未付已归 CANCELED），视图不再重复过期判定（Q-04）。
                    $isPendingPay = !$isVoucher && $orderState === 'PENDINGPAY';
                    $detailUrl = '/app/order?n=' . urlencode($orderNumber);
                    $productTitle = $isVoucher
                        ? '寻宠凭证'
                        : ($petName !== '' ? $petName : '寻宠订单');
                    if ($useAftersales) {
                        $descMeta = $dateLabel;
                    } elseif ($isVoucher && $orderState === 'PENDINGUSE') {
                        $descMeta = '可退款 · ' . $priceLabel . ' · ' . View::displayId($voucherCode);
                    } elseif ($isVoucher && $orderState === 'VOUCHER_EXPIRED') {
                        $descMeta = '未用凭证 · ' . $priceLabel . ' · ' . View::displayId($voucherCode);
                    } elseif ($isVoucher && strpos($orderState, 'VOUCHER_REFUND') === 0) {
                        $descMeta = $priceLabel . ' · ' . $idLabel;
                    } elseif ($isVoucher) {
                        $descMeta = $dateLabel;
                    } elseif ($orderState === 'PENDINGPAY') {
                        $descMeta = $priceLabel;
                    } elseif ($orderState === 'USING') {
                        $payTs = (int) ($order['pay_time_stamp'] ?? 0);
                        $vipDays = (int) ($order['vip_days'] ?? 0);
                        $left = ($payTs > 0 && $vipDays > 0) ? $vipDays - (int) floor((time() - $payTs) / 86400) : 0;
                        $descMeta = $left > 0 ? '还剩' . $left . '天' : $dateLabel;
                    } else {
                        $descMeta = $dateLabel;
                    }
                    $rowHref = '';
                    $rowAria = '';
                    $actions = [];
                    if ($isVoucher) {
                        if ($orderState === 'PENDINGUSE') {
                            $actions[] = [
                                'href' => '/app/voucher/refund?voucher_code=' . urlencode($voucherCode),
                                'class' => 'weui-form-preview__btn weui-form-preview__btn_primary',
                                'text' => '申请退款',
                                'aria' => '',
                            ];
                        } elseif ($orderState === 'VOUCHER_EXPIRED') {
                            $actions[] = [
                                'href' => '/app/user#account-menu-support',
                                'class' => 'weui-form-preview__btn weui-form-preview__btn_primary',
                                'text' => '核对退款',
                                'aria' => '联系客户支持核对过期凭证退款',
                            ];
                        } elseif ($orderState === 'VOUCHER_REFUND_FAILED') {
                            $actions[] = [
                                'href' => '/app/voucher/refund?voucher_code=' . urlencode($voucherCode),
                                'class' => 'weui-form-preview__btn weui-form-preview__btn_primary',
                                'text' => '核对退款',
                                'aria' => '',
                            ];
                        }
                    } elseif ($isPendingPay) {
                        $actions[] = [
                            'href' => $detailUrl,
                            'class' => 'weui-form-preview__btn weui-form-preview__btn_default',
                            'text' => '查看详情',
                            'aria' => '查看详情：' . $orderActionContext,
                        ];
                        $actions[] = [
                            'href' => '/app/payment/checkout?order_number=' . urlencode($orderNumber),
                            'class' => 'weui-form-preview__btn weui-form-preview__btn_primary',
                            'text' => '继续支付',
                            'aria' => '继续支付：' . $orderActionContext,
                        ];
                    } elseif ($orderState === 'USING' && !$useAftersales) {
                        $rowHref = $detailUrl;
                        $rowAria = '查看素材与进度：' . $orderActionContext;
                    } else {
                        $rowHref = $detailUrl;
                        $rowAria = '查看详情：' . $orderActionContext;
                    }
                    $tasks = [];
                    if (!empty($order['has_new_clue'])) {
                        $tasks[] = '查看新线索';
                    }
                    if (!empty($order['generation_failed'])) {
                        $tasks[] = '查看生成失败的素材';
                    }
                    $taskLabel = implode(' · ', $tasks);
                    if ($taskLabel !== '') {
                        $rowAria = $taskLabel . '：' . $orderActionContext;
                    }
                    $boxIsLink = $rowHref !== '' && $actions === [];
                ?>
                    <<?= $boxIsLink ? 'a href="' . View::e($rowHref) . '" aria-label="' . View::e($rowAria) . '"' : 'article' ?> class="weui-media-box weui-media-box_text" data-status="<?= View::e($statusData) ?>">
                            <h4 class="weui-media-box__title"><?= View::e($productTitle) ?></h4>
                            <p class="weui-media-box__desc"><span class="flow-status" data-status="<?= View::e($statusData) ?>"><?= View::e($status['text']) ?></span> · <?= View::e($descMeta) ?></p>
                            <?php if ($deliveryStatusLabel !== ''): ?>
                            <p class="weui-media-box__desc">素材：<?= View::e($deliveryStatusLabel) ?></p>
                            <?php endif; ?>
                            <?php if ($taskLabel !== ''): ?>
                            <p class="weui-media-box__desc"><?= View::e($taskLabel) ?></p>
                            <?php endif; ?>
                        <?php if ($actions !== []): ?>
                        <div class="weui-form-preview">
                            <div class="weui-form-preview__ft">
                                <?php foreach ($actions as $action): ?>
                                    <a href="<?= View::e($action['href']) ?>" class="<?= View::e($action['class']) ?>"<?php if ($action['aria'] !== ''): ?> aria-label="<?= View::e($action['aria']) ?>"<?php endif; ?>><?= View::e($action['text']) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </<?= $boxIsLink ? 'a' : 'article' ?>>
                <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section data-od-id="orders-section-3" class="weui-cells" aria-label="快捷入口">
            <a class="weui-cell weui-cell_access" href="/app/orders?status=aftersales"<?= $activeStatus === 'aftersales' ? ' aria-current="page"' : '' ?>>
                <div class="weui-cell__bd"><p>退款与人工处理</p></div>
                <span class="weui-cell__ft"></span>
            </a>
        </section>

        <?php if (!empty($pagination['has_next'])): ?>
            <nav class="weui-btn-area" aria-label="订单分页">
                <a class="weui-btn weui-btn_default" href="<?= View::e((string) $pagination['next_url']) ?>">加载更多</a>
            </nav>
        <?php endif; ?>
    </div>
</div>

<!-- PV 埋点 -->
<img src="/app/track.php?page=order-list&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">

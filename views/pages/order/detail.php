<?php
$photoRaw = (string)($order['pay_photos'] ?? '');
$photos = json_decode($photoRaw, true);
if (!is_array($photos)) {
    $photos = array_filter(array_map('trim', explode(',', $photoRaw)));
}
$photos = array_values(array_filter($photos, static function ($photo): bool {
    return trim((string) $photo) !== '';
}));

$orderNumberText = (string) ($orderNumber ?? '');
$priceText = number_format((float) ($order['pay_plan'] ?? 0), 2);
$petNameText = trim((string)($order['pay_petname'] ?? '')) !== '' ? (string)$order['pay_petname'] : '未填写';
$vipEndTimeText = (int) $payTimeStamp > 0 && (string) ($vipEndTime ?? '') !== ''
    ? (string) $vipEndTime
    : '支付后开始计算';
$payTimeText = $payTimeStamp > 0 ? date('Y-m-d H:i:s', (int) $payTimeStamp) : '待支付';
$vipDaysText = (int) ($vipDays ?? 0) . ' 天';
$orderStateText = (string)($order['order_state'] ?? '');
$deliveryTargetsAvailable = (int)$payTimeStamp > 0
    && (string)($order['trade_state'] ?? '') === 'SUCCESS'
    && $orderStateText === 'USING';
$benefitsList = is_array($benefits ?? null) ? $benefits : [];
$benefitsById = [];
foreach ($benefitsList as $benefit) {
    $benefitsById[(string)($benefit['id'] ?? '')] = $benefit;
}
$orderNumberEnc = urlencode($orderNumberText);
$managedDelivery = !empty($managedDelivery);
$managedAftersalesHref = trim((string) ($managedAftersalesHref ?? ''));
$aftersalesHref = $managedDelivery
    ? $managedAftersalesHref
    : '/app/aftersales?order_number=' . $orderNumberEnc;
$aftersalesLabel = $managedDelivery ? '申请人工处理' : '申请退款或人工处理';
$isVoucherRedeem = (($foundingChannel ?? '') === OrderFoundingChannel::VOUCHER_REDEEM);

$statusCopyTable = [
    'pending_pay' => [
        'title' => '等待支付',
        'hint' => '支付结果确认后，可在订单中查看后续进度。',
    ],
    'processing' => [
        'title' => $isVoucherRedeem ? '凭证已核销' : '正在准备寻宠素材',
        'hint' => $isVoucherRedeem
            ? ('核销时间 ' . $payTimeText . '。素材进度会在本页更新。')
            : '支付已确认，素材进度会在本页更新。',
    ],
    'partial' => [
        'title' => '部分素材已可用',
        'hint' => null,
    ],
    'all_ready' => [
        'title' => '素材已可用',
        'hint' => '公开页、海报和朋友圈素材均可打开。',
    ],
    'finished' => [
        'title' => '服务已完成',
        'hint' => '服务已到期。公开页、海报和朋友圈素材的链接已失效。',
    ],
    'canceled' => [
        'title' => '订单已关闭',
        'hint' => '超时未支付，订单已自动关闭；如仍需寻宠请重新购买。',
    ],
];

$deliveryDefinitions = [
    'v_page' => [
        'name' => '公开寻宠页',
        'icon' => '页',
        'href' => '/page/' . $orderNumberEnc . '.html',
        'desc' => [
            'ready' => '打开链接，转发到微信群或朋友圈',
            'processing' => '公开页生成中，稍后刷新',
            'failed' => '当前没有可用链接。请申请人工处理，由客服核对素材生成问题。',
            'expired' => '当前链接已停止访问，如仍需服务请重新购买。',
        ],
    ],
    'v_a4_poster' => [
        'name' => 'A4 海报',
        'icon' => 'A4',
        'href' => '/haibao/a4/' . $orderNumberEnc,
        'desc' => [
            'ready' => '下载打印，贴在小区或宠物店门口',
            'processing' => 'A4 海报生成中，稍后刷新',
            'failed' => '当前没有可用链接。请申请人工处理，由客服核对素材生成问题。',
            'expired' => '当前链接已停止访问，如仍需服务请重新购买。',
        ],
    ],
    'v_phone_poster' => [
        'name' => '手机海报',
        'icon' => '图',
        'href' => '/haibao/phone/' . $orderNumberEnc,
        'desc' => [
            'ready' => '保存图片，发朋友圈或私信好友',
            'processing' => '手机海报生成中，稍后刷新',
            'failed' => '当前没有可用链接。请申请人工处理，由客服核对素材生成问题。',
            'expired' => '当前链接已停止访问，如仍需服务请重新购买。',
        ],
    ],
    'v_PYQ' => [
        'name' => '朋友圈创意',
        'icon' => '圈',
        'href' => 'https://www.weixunchong.com/wxpreview/' . $orderNumberEnc,
        'desc' => [
            'ready' => '打开创意图，长按保存后分享',
            'processing' => '朋友圈创意生成中，稍后刷新',
            'failed' => '当前没有可用链接。请申请人工处理，由客服核对素材生成问题。',
            'expired' => '当前链接已停止访问，如仍需服务请重新购买。',
        ],
    ],
];

$deliveryItems = [];
foreach ($deliveryDefinitions as $benefitId => $definition) {
    if ($benefitId === 'v_PYQ' && !isset($benefitsById['v_PYQ'])) {
        continue;
    }
    $benefit = $benefitsById[$benefitId] ?? [];
    $title = trim((string)($benefit['title'] ?? ''));
    $statusClass = (string)($benefit['statusClass'] ?? 'status-processing');
    $isFailed = strpos($title, '失败') !== false || strpos($title, '异常') !== false;
    $isReady = $deliveryTargetsAvailable && (
        $statusClass === 'status-done'
        || ($benefitId === 'v_PYQ' && in_array($statusClass, ['status-active', 'status-expired'], true))
    );
    $definition['state'] = !$deliveryTargetsAvailable
        ? 'expired'
        : ($isFailed ? 'failed' : ($isReady ? 'ready' : 'processing'));
    $deliveryItems[] = $definition;
}
$readyDeliveryItems = array_values(array_filter($deliveryItems, fn($item) => $item['state'] === 'ready'));
$failedDeliveryItems = array_values(array_filter($deliveryItems, fn($item) => $item['state'] === 'failed'));
$processingDeliveryItems = array_values(array_filter($deliveryItems, fn($item) => $item['state'] === 'processing'));

$primaryDeliveryAction = null;
if (!empty($readyDeliveryItems)) {
    $primaryDeliveryAction = [
        'href' => (string)$readyDeliveryItems[0]['href'],
        'label' => '打开' . (string)$readyDeliveryItems[0]['name'],
        'external' => true,
    ];
} elseif (!empty($failedDeliveryItems) && $aftersalesHref !== '') {
    $primaryDeliveryAction = ['href' => $aftersalesHref, 'label' => '处理生成异常', 'external' => false];
} elseif ($payTimeStamp > 0 && !empty($benefitsList)) {
    $primaryDeliveryAction = ['href' => '#benefits-timeline', 'label' => '查看素材进度', 'external' => false];
}
if ((int)$payTimeStamp > 0 && !$deliveryTargetsAvailable) {
    $primaryDeliveryAction = ['href' => '/app/', 'label' => '重新购买', 'external' => false];
}

// 状态唯一口径 = OrderController::normalizeOrderSnapshot：PENDINGPAY 恒在 30min 续付窗口内
//（≥1800s 未付已归 CANCELED），视图不再重复过期判定（Q-04；跨秒竞态由 checkout 服务端窗口兜底）。
$isPendingPay = $orderStateText === 'PENDINGPAY' && (int)$payTimeStamp <= 0;
// CANCELED = 超时未付自动关闭：不得渲染成「等待支付」死路（守卫 OrderDetailViewContractTest）
$isCanceled = $orderStateText === 'CANCELED' && (int)$payTimeStamp <= 0;

$statusPhase = 'pending_pay';
if ($isCanceled) {
    $statusPhase = 'canceled';
} elseif ($orderStateText === 'FINISHED') {
    $statusPhase = 'finished';
} elseif ($payTimeStamp > 0 && count($readyDeliveryItems) === count($deliveryItems) && count($deliveryItems) > 0) {
    $statusPhase = 'all_ready';
} elseif ($payTimeStamp > 0 && !empty($readyDeliveryItems) && count($readyDeliveryItems) < count($deliveryItems)) {
    $statusPhase = 'partial';
} elseif ($payTimeStamp > 0) {
    $statusPhase = 'processing';
}
$statusTitle = $statusCopyTable[$statusPhase]['title'];
$statusHint = $statusCopyTable[$statusPhase]['hint'];
if ($statusPhase === 'partial') {
    $statusHint = count($readyDeliveryItems) . ' 项素材可立即打开，其余仍在生成。';
}

$aiText = trim((string)($order['ai_polished_text'] ?? ''));
?>
<div class="flow-page visual-page page order-detail-page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/orders', 'backLabel' => '订单', 'backAriaLabel' => '返回订单列表',
      'title' => '订单详情',
    ]); ?>

    <div class="flow-content">
      <section data-od-id="order-detail-section-1" class="weui-msg status-banner" aria-labelledby="order-status-title">
        <div class="weui-msg__text-area">
          <p class="weui-msg__desc"><?= View::e($petNameText) ?></p>
          <h2 id="order-status-title" class="weui-msg__title"><?= View::e($statusTitle) ?></h2>
          <p class="weui-msg__desc"><?= View::e((string)$statusHint) ?></p>
          <?php if ($statusPhase === 'pending_pay' && !$isVoucherRedeem): ?>
          <p class="weui-msg__desc">应付 ¥<?= View::e($priceText) ?></p>
          <?php endif; ?>
        </div>
      </section>

      <?php if ($payTimeStamp > 0 && $orderNumberText !== ''): ?>
      <div class="flow-cells-title weui-cells__title">素材交付</div>
      <section data-od-id="order-detail-section-3" class="flow-section weui-panel">
        <div class="weui-panel__bd">
          <?php foreach ($deliveryItems as $item):
            $state = (string)$item['state'];
            $rowDesc = (string)($item['desc'][$state] ?? '');
          ?>
            <?php if ($state === 'ready'): ?>
            <a href="<?= View::e((string)$item['href']) ?>" target="_blank" rel="noopener" class="flow-row flow-row--access weui-media-box weui-media-box_text"><span class="flow-icon"><?= View::e((string)$item['icon']) ?></span><div class="flow-row-main"><p class="weui-media-box__title"><?= View::e((string)$item['name']) ?> <span class="flow-status status-done" data-status="done">可用</span></p><span class="weui-media-box__desc"><?= View::e($rowDesc) ?></span></div></a>
            <?php elseif ($state === 'expired'): ?>
            <div class="flow-row weui-media-box weui-media-box_text"><span class="flow-icon"><?= View::e((string)$item['icon']) ?></span><div class="flow-row-main"><p class="weui-media-box__title"><?= View::e((string)$item['name']) ?> <span class="flow-status status-expired" data-status="cancelled">服务已结束</span></p><span class="weui-media-box__desc"><?= View::e($rowDesc) ?></span></div></div>
            <?php elseif ($state === 'failed'): ?>
            <div class="flow-row weui-media-box weui-media-box_text"><span class="flow-icon"><?= View::e((string)$item['icon']) ?></span><div class="flow-row-main"><p class="weui-media-box__title"><?= View::e((string)$item['name']) ?> <span class="flow-status status-orange" data-status="cancelled">生成失败</span></p><span class="weui-media-box__desc">当前没有可用链接。<?php if ($aftersalesHref !== ''): ?>请<a href="<?= View::e($aftersalesHref) ?>">申请人工处理</a>，由客服核对素材生成问题。<?php else: ?>请联系客服核对素材生成问题。<?php endif; ?></span></div></div>
            <?php else: ?>
            <div class="flow-row weui-media-box weui-media-box_text"><span class="flow-icon"><?= View::e((string)$item['icon']) ?></span><div class="flow-row-main"><p class="weui-media-box__title"><?= View::e((string)$item['name']) ?> <span class="flow-status status-processing" data-status="pending">生成中</span></p><span class="weui-media-box__desc"><?= View::e($rowDesc) ?></span></div></div>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      </section>
      <?php if (!empty($processingDeliveryItems)): ?>
      <form id="orderSyncForm" class="flow-actions weui-btn-area" method="post" action="/app/order/sync">
        <?= CsrfProtection::getHiddenField() ?>
        <input type="hidden" name="order_number" value="<?= View::e($orderNumberText) ?>">
        <button id="orderSyncButton" type="submit" class="weui-btn weui-btn_mini weui-btn_plain-primary order-detail-refresh" aria-busy="false">刷新素材状态</button>
        <p id="orderSyncStatus" class="weui-cells__tips" role="status" aria-live="polite" tabindex="-1" hidden></p>
      </form>
      <?php endif; ?>
      <?php endif; ?>

      <?php if ($aiText !== ''): ?>
      <div class="flow-cells-title weui-cells__title">AI 润色后的寻宠启事</div>
      <section data-od-id="order-detail-section-6" class="flow-card weui-panel">
        <div class="weui-panel__bd">
          <div class="weui-media-box weui-media-box_text">
            <p class="weui-media-box__desc flow-note" id="aiPolishedText"><?= View::e($aiText) ?></p>
          </div>
        </div>
        <div class="flow-actions weui-btn-area">
          <button type="button" class="flow-btn-secondary weui-btn weui-btn_default"
                  data-order-copy-target="#aiPolishedText" data-copy-toast="已复制">复制文案</button>
          <p id="orderCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" tabindex="-1" hidden></p>
        </div>
      </section>
      <?php endif; ?>

      <?php if (!empty($photos)): ?>
      <div class="flow-cells-title weui-cells__title">照片快照</div>
      <section class="flow-section weui-panel">
        <div class="weui-panel__bd order-photo-grid">
          <?php foreach ($photos as $photo): ?>
            <span class="order-photo"><img src="<?= View::e((string)$photo) ?>" alt="宠物照片"></span>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php
      if (!empty($benefitsList)):
          $doneCount = 0;
          $activeCount = 0;
          foreach ($benefitsList as $b) {
              $statusClass = (string) ($b['statusClass'] ?? '');
              if ($statusClass === 'status-done') {
                  $doneCount++;
              } elseif ($statusClass === 'status-active') {
                  $activeCount++;
              }
          }
          $totalCount = count($benefitsList);
          $percent = $totalCount > 0 ? (int) round(($doneCount + $activeCount) / $totalCount * 100) : 0;
          $progressSummary = $doneCount . ' / ' . $totalCount . ' 已完成';
          if ($activeCount > 0) {
              $progressSummary .= ' · ' . $activeCount . ' 生效中';
          }
      ?>
      <details class="flow-disclosure" id="benefits-timeline"><summary>查看完整服务进度 · <?= View::e($progressSummary) ?></summary>
      <section data-od-id="order-detail-section-4" class="flow-card">
        <div class="weui-progress" role="progressbar" aria-valuenow="<?= View::e((string)$percent) ?>" aria-valuemin="0" aria-valuemax="100" aria-label="<?= View::e($progressSummary) ?>">
          <div class="weui-progress__bar"><div class="weui-progress__inner-bar flow-progress-fill" style="--progress: <?= View::e((string)$percent) ?>%"></div></div>
        </div>
        <div class="timeline flow-benefit-timeline">
          <ul>
            <?php foreach ($benefitsList as $b):
              $bClass = (string)($b['statusClass'] ?? 'status-processing');
              $bData = ($bClass === 'status-done') ? 'done'
                     : (($bClass === 'status-active') ? 'active'
                     : (($bClass === 'status-expired') ? 'cancelled' : 'pending'));
              $bDone = $bClass === 'status-done';
              $bActive = $bClass === 'status-active';
            ?>
            <li class="timeline-item<?= $bDone || $bActive ? '' : ' is-pending' ?> <?= View::e((string)($b['extraClass'] ?? '')) ?>">
              <?php if ($bDone): ?>
                <div class="timeline-item-color timeline-item-head-first"><i class="timeline-item-checked weui-icon-success-no-circle" aria-hidden="true"></i></div>
              <?php else: ?>
                <div class="<?= $bActive ? 'timeline-item-color ' : '' ?>timeline-item-head"></div>
              <?php endif; ?>
              <div class="timeline-item-tail"></div>
              <div class="timeline-item-content">
                <h4<?= $bActive ? ' class="recent"' : '' ?>>
                  <?= View::e((string)($b['name'] ?? '')) ?>
                  <span class="flow-status weui-badge <?= View::e($bClass) ?>" data-status="<?= View::e($bData) ?>"><?= View::e((string)($b['title'] ?? '处理中')) ?></span>
                </h4>
                <p><?= View::trustedHtml((string)($b['desc'] ?? '')) ?></p>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </section>
      </details>
      <?php endif; ?>

      <details class="flow-disclosure"><summary>查看订单和下单时填写的资料</summary>
      <div class="flow-cells-title weui-cells__title">订单信息</div>
      <section data-od-id="order-detail-section-2" class="flow-form-preview weui-form-preview">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">寻宠对象</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($petNameText) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">订单号</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($orderNumberText) ?></span></div>
          <?php if ($isVoucherRedeem): ?>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">凭证状态</span><span class="flow-preview-value weui-form-preview__value">凭证已核销</span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">核销时间</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($payTimeText) ?></span></div>
          <?php else: ?>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">支付金额</span><span class="flow-preview-value weui-form-preview__value">¥<?= View::e($priceText) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">支付时间</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($payTimeText) ?></span></div>
          <?php endif; ?>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">服务时长</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($vipDaysText) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">服务至</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($vipEndTimeText) ?></span></div>
        </div>
      </section>
      <div class="flow-cells-title weui-cells__title">提交信息快照</div>
      <section data-od-id="order-detail-section-5" class="flow-form-preview weui-form-preview">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">宠物名称</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['pay_petname'] ?? '')) ?></span></div>
          <?php
          $snapshotPetRows = [
              '品种' => trim((string) ($order['pay_pettype'] ?? '')),
              '毛色' => trim((string) ($order['pay_furcolor'] ?? '')),
              '性别' => trim((string) ($order['pay_petsex'] ?? '')),
              '体型' => trim((string) ($order['pay_petsize'] ?? '')),
          ];
          foreach ($snapshotPetRows as $label => $value):
              if ($value === '') {
                  continue;
              }
          ?>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label"><?= View::e($label) ?></span><span class="flow-preview-value weui-form-preview__value"><?= View::e($value) ?></span></div>
          <?php endforeach; ?>
          <?php if (!empty($order['pay_name'])): ?>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">您的称呼</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)$order['pay_name']) ?></span></div>
          <?php endif; ?>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">联系电话</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['pay_number'] ?? '')) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">走失日期</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['pay_losttime'] ?? '')) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">走失地区</span><span class="flow-preview-value weui-form-preview__value"><?= View::e(View::lostAreaDisplay((string)($order['pay_lostarea'] ?? ''))) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">走失地点</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['pay_lostlocation'] ?? '')) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">寻宠启事正文</span><span class="flow-preview-value weui-form-preview__value"><?= nl2br(View::e((string)($order['pay_content'] ?? ''))) ?></span></div>
        </div>
      </section>
      </details>

      <?php
      $asState = (string)($order['aftersales_state'] ?? AftersalesState::NOT_APPLIED);
      $asApplied = in_array($asState, [AftersalesState::APPLIED, AftersalesState::IN_PROCESS, AftersalesState::COMPLETED], true);
      $asStatusMap = [
        'APPLIED'    => ['text' => '已申请售后，等待处理', 'class' => 'status-orange', 'data' => 'pending'],
        'IN_PROCESS' => ['text' => '售后处理中',           'class' => 'status-blue',   'data' => 'active'],
        'COMPLETED'  => ['text' => '售后已完成',           'class' => 'status-green',  'data' => 'done'],
      ];
      $asStatus = $asStatusMap[$asState] ?? ['text' => AftersalesState::label($asState), 'class' => 'status-processing', 'data' => 'pending'];
      ?>
      <?php if ($asApplied): ?>
      <div class="flow-cells-title weui-cells__title">售后记录 <span class="flow-status weui-badge <?= View::e($asStatus['class']) ?>" data-status="<?= View::e((string)($asStatus['data'] ?? 'pending')) ?>"><?= View::e($asStatus['text']) ?></span></div>
      <section class="flow-form-preview weui-form-preview">
        <div class="weui-form-preview__bd">
          <?php if (!empty($order['aftersales_request'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">售后诉求</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['aftersales_request'] ?? '')) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($order['aftersales_partial_amount'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">申请金额</span><span class="flow-preview-value weui-form-preview__value">¥<?= number_format((float)$order['aftersales_partial_amount'], 2) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($order['aftersales_apply_time'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">申请时间</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['aftersales_apply_time'] ?? '')) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($order['aftersales_issue_type'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">问题类型</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)($order['aftersales_issue_type'] ?? '')) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($order['aftersales_description'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">问题描述</span><span class="flow-preview-value weui-form-preview__value"><?= nl2br(View::e((string)($order['aftersales_description'] ?? ''))) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($order['aftersales_contact_phone'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">联系电话</span><span class="flow-preview-value weui-form-preview__value"><?= View::e(ViewHelper::maskPhone((string)($order['aftersales_contact_phone'] ?? ''))) ?></span></div>
          <?php endif; ?>
        </div>
      </section>
      <?php if (!empty($order['aftersales_response'])): ?>
      <div class="flow-cells-title weui-cells__title">商家回复</div>
      <section class="flow-form-preview weui-form-preview">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">回复内容</span><span class="flow-preview-value weui-form-preview__value"><?= nl2br(View::e((string)$order['aftersales_response'])) ?></span></div>
          <?php if (!empty($order['aftersales_response_time'])): ?>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">回复时间</span><span class="flow-preview-value weui-form-preview__value"><?= View::e((string)$order['aftersales_response_time']) ?></span></div>
          <?php endif; ?>
        </div>
      </section>
      <?php endif; ?>
      <?php else: ?>
      <?php
      $orderPaidForAftersales = $payTimeStamp > 0 || (string)($order['trade_state'] ?? '') === 'SUCCESS';
      if ($orderPaidForAftersales && $aftersalesHref !== ''):
      ?>
      <div class="flow-actions weui-btn-area">
        <a href="<?= View::e($aftersalesHref) ?>"
           class="flow-btn-secondary weui-btn weui-btn_default"><?= View::e($aftersalesLabel) ?></a>
      </div>
      <div class="weui-cells__tips flow-note"><?= $managedDelivery ? '由客服核对素材问题，不在此申请退款。' : '适用于信息有误、退款或素材异常。' ?></div>
      <?php endif; ?>
      <?php endif; ?>

      <div class="bottom-bar">
        <div class="submit-inner">
        <?php if ($isPendingPay): ?>
          <a href="/app/payment/checkout?order_number=<?= urlencode($orderNumberText) ?>" class="flow-btn weui-btn weui-btn_primary">继续支付</a>
        <?php elseif ($isCanceled): ?>
          <a href="/app/" class="flow-btn weui-btn weui-btn_primary">重新购买</a>
        <?php elseif ($primaryDeliveryAction !== null): ?>
          <a href="<?= View::e((string)$primaryDeliveryAction['href']) ?>" class="flow-btn weui-btn weui-btn_primary"<?= !empty($primaryDeliveryAction['external']) ? ' target="_blank" rel="noopener"' : '' ?>><?= View::e((string)$primaryDeliveryAction['label']) ?></a>
        <?php else: ?>
          <div class="flow-note" role="status">当前暂无可展示的素材进度。</div>
          <a href="/app/orders" class="flow-btn weui-btn weui-btn_primary">返回订单列表</a>
        <?php endif; ?>
        <p class="weui-cells__tips"><a class="u-link" href="/app/user">查看客服联系方式</a></p>
        </div>
      </div>
    </div>
  </div>
</div>

<img src="/app/track.php?page=order-detail&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">

<?php
/**
 * 统一下单页：提交购卡后的金额确认 + 支付方式选择 + provider handoff
 */
$context = (string) ($context ?? 'mobile');
$methods = is_array($methods ?? null) ? $methods : [];
$summary = is_array($summary ?? null) ? $summary : [];
$restartNoticeText = (string) ($restartNotice ?? '');
$priceValue = $price ?? ($summary['price'] ?? '');
$priceText = is_numeric($priceValue) ? number_format((float) $priceValue, 2, '.', '') : (string) $priceValue;
$orderNumberStr = (string) ($orderNumber ?? '');
$planTypeText = (string) ($planType ?? ($summary['planType'] ?? ''));
$phoneText = (string) ($phone ?? ($summary['phone'] ?? ''));
$agreementTokenText = (string) ($agreementToken ?? '');
$checkoutIdText = (string) ($checkoutId ?? '');
$autoUseValue = (int) ($autoUse ?? ($summary['autoUse'] ?? 0));
$speciesText = (string) ($species ?? ($summary['species'] ?? ''));
$planNameText = (string) ($orderName ?? ($summary['planName'] ?? '工具包'));
$validDaysValue = (int) ($summary['validDays'] ?? 0);
$publicDays = $summary['publicDays'] ?? 0;
$publicNotice = ($summary['autoPublicAuthorized'] ?? false) === true && is_int($publicDays) && $publicDays > 0
    ? '素材生成后，自动公开寻宠信息、称呼和手机号，公开期限为 ' . $publicDays . ' 天。'
    : '本单保持私有，不自动公开寻宠信息、称呼和手机号。';
$maskedPhoneText = (string) ($summary['maskedPhone'] ?? '');
$contactNameText = trim((string) ($summary['contactName'] ?? ''));
$speciesLabelText = (string) ($summary['speciesLabel'] ?? '');
$petNameText = trim((string) ($summary['petName'] ?? ''));
$breedText = trim((string) ($summary['breed'] ?? ''));
$genderText = trim((string) ($summary['gender'] ?? ''));
$colorText = trim((string) ($summary['color'] ?? ''));
$sizeText = trim((string) ($summary['size'] ?? ''));
$lostDateText = trim((string) ($summary['lostDate'] ?? ''));
$lostAreaText = trim((string) ($summary['lostArea'] ?? ''));
$lostLocationText = trim((string) ($summary['lostLocation'] ?? ''));
$photoCountValue = (int) ($summary['photoCount'] ?? 0);
$subjectText = $petNameText !== '' ? $petNameText : ($speciesLabelText !== '' ? $speciesLabelText : '寻宠信息');
$checkoutMemoryRows = [
    ['label' => '服务有效期', 'value' => $validDaysValue > 0 ? $validDaysValue . ' 天' : ''],
    ['label' => '联系', 'value' => trim($contactNameText . ($maskedPhoneText !== '' ? ' · ' . $maskedPhoneText : ''))],
    ['label' => '品种', 'value' => $breedText],
    ['label' => '性别', 'value' => $genderText],
    ['label' => '毛色', 'value' => $colorText],
    ['label' => '体型', 'value' => $sizeText],
    ['label' => '走失日期', 'value' => $lostDateText],
    ['label' => '走失地区', 'value' => $lostAreaText],
    ['label' => '走失地点', 'value' => $lostLocationText],
    ['label' => '上传图片', 'value' => $photoCountValue > 0 ? $photoCountValue . ' 张照片' : ''],
];
$checkoutPrimaryLabels = ['服务有效期' => true, '联系' => true];
$checkoutPrimaryRows = [];
$checkoutMoreRows = [];
foreach ($checkoutMemoryRows as $row) {
    if (trim((string) $row['value']) === '') {
        continue;
    }
    if (isset($checkoutPrimaryLabels[(string) $row['label']])) {
        $checkoutPrimaryRows[] = $row;
        continue;
    }
    $checkoutMoreRows[] = $row;
}
$checkoutCountdownCopy = static function ($seconds) {
    $seconds = max(0, (int) $seconds);
    if ($seconds <= 0) {
        return [
            'phase' => 'expired',
            'label' => '付款时间已过。请刷新页面查看付款结果。',
            'suffix' => '',
            'showTime' => false,
        ];
    }
    if ($seconds <= 60) {
        return [
            'phase' => 'urgent',
            'label' => '支付即将超时，请在',
            'suffix' => '内支付',
            'showTime' => true,
        ];
    }
    return [
        'phase' => 'ok',
        'label' => '请在',
        'suffix' => '内支付',
        'showTime' => true,
    ];
};
$remainingSecondsValue = max(0, (int) ($remainingSeconds ?? 1800));
$countdownCopy = $checkoutCountdownCopy($remainingSecondsValue);
$remainingMinutes = (int) floor($remainingSecondsValue / 60);
$remainingRestSeconds = $remainingSecondsValue % 60;
$remainingText = $countdownCopy['showTime']
    ? sprintf('%02d:%02d', $remainingMinutes, $remainingRestSeconds)
    : '';
$remainingAccessibleText = $countdownCopy['phase'] === 'expired'
    ? $countdownCopy['label']
    : ($remainingMinutes > 0
        ? $remainingMinutes . ' 分 ' . $remainingRestSeconds . ' 秒'
        : $remainingRestSeconds . ' 秒');
$defaultMethodKey = (string) ($defaultMethodKey ?? '');
if ($defaultMethodKey === '' && !empty($methods) && is_array($methods[0] ?? null)) {
    $defaultMethodKey = (string) ($methods[0]['key'] ?? '');
}
$hasAny = !empty($methods);
$hasSingleMethod = count($methods) === 1;
$openGateway = !empty($openGateway);
$gatewayType = (string) ($gatewayType ?? '');
$gateway = is_array($gateway ?? null) ? $gateway : [];
$activeMethod = (string) ($activeMethod ?? '');
$gatewayTitle = (string) ($gatewayTitle ?? '完成支付');
$checkoutExpiresAtValue = (int) ($checkoutExpiresAt ?? 0);
$checkoutDeadlineMs = $checkoutExpiresAtValue > 0 ? $checkoutExpiresAtValue * 1000 : (time() + $remainingSecondsValue) * 1000;
$selectPaymentUrl = '/app/';
?>
<div class="flow-page weui-pay payment-confirm checkout-page page-bg" data-checkout-context="<?php echo View::e($context); ?>"<?php echo $openGateway ? ' hidden' : ''; ?>>
  <div class="flow-shell">
    <?php echo View::component('page-header', [
        'class' => 'checkout-topbar',
        'backHtml' => '<a class="checkout-back" href="/app/" referrerpolicy="no-referrer" aria-label="返回修改服务信息"><span class="icon icon-109" aria-hidden="true"></span></a>',
        'title' => '确认并支付',
    ]); ?>
    <div class="flow-content">
      <section data-od-id="payment-section-1" class="checkout-summary" aria-label="应付金额">
        <div class="checkout-summary__inner weui-pay-inner">
          <p class="checkout-countdown checkout-summary__timer weui-payselect-title" role="timer" aria-label="<?php echo View::e($countdownCopy['phase'] === 'expired' ? $countdownCopy['label'] : '交易剩余时间 ' . $remainingAccessibleText); ?>">
            <span id="checkoutCountdownLabel"><?php echo View::e($countdownCopy['label']); ?></span>
            <output id="checkoutCountdown" data-remaining-seconds="<?php echo View::e((string) $remainingSecondsValue); ?>" data-total-seconds="<?php echo View::e((string) $remainingSecondsValue); ?>" data-deadline-ms="<?php echo View::e((string) $checkoutDeadlineMs); ?>"<?php echo $countdownCopy['showTime'] ? '' : ' hidden'; ?>><?php echo View::e($remainingText); ?></output>
            <span id="checkoutCountdownSuffix"><?php echo View::e($countdownCopy['suffix']); ?></span>
          </p>
          <p id="checkoutCountdownAnnouncement" class="u-offscreen" role="status" aria-live="polite"></p>
          <p class="checkout-amount weui-pay-num"><small>¥</small><?php echo View::e((string) $priceText); ?></p>
          <p class="checkout-summary__subject"><?php echo View::e($planNameText . ' · ' . $subjectText); ?></p>
          <p class="checkout-summary__hint weui-pay-info">付款确认后将开始生成寻宠素材。</p>
          <p class="checkout-summary__hint weui-pay-info"><?php echo View::e($publicNotice); ?></p>
        </div>
      </section>

      <form id="paymentSelectForm" class="payment-confirm-form" method="post" action="/app/payment/checkout" data-od-id="payment-section-5">
        <?php echo CsrfProtection::getHiddenField(); ?>
        <?php if ($checkoutIdText === ''): ?>
        <input type="hidden" name="order_number" value="<?php echo View::e($orderNumberStr); ?>">
        <input type="hidden" name="plan_type" value="<?php echo View::e($planTypeText); ?>">
        <input type="hidden" name="phone" value="<?php echo View::e($phoneText); ?>">
        <input type="hidden" name="agreement_token" value="<?php echo View::e($agreementTokenText); ?>">
        <input type="hidden" name="auto_use" value="<?php echo View::e((string) $autoUseValue); ?>">
        <input type="hidden" name="species" value="<?php echo View::e($speciesText); ?>">
        <?php endif; ?>
        <input type="hidden" name="checkout_id" value="<?php echo View::e($checkoutIdText); ?>">

        <section class="checkout-payment-card" aria-labelledby="checkoutPaymentTitle">
          <div class="checkout-section-heading">
            <div class="checkout-section-title weui-cells__title" id="checkoutPaymentTitle">支付方式</div>
          </div>
          <section class="checkout-methods payment-methods weui-cells<?php echo View::e($hasSingleMethod ? '' : ' weui-cells_radio'); ?>"<?php echo $hasSingleMethod ? '' : ' role="radiogroup"'; ?> aria-label="支付方式">
            <?php foreach ($methods as $method): ?>
            <?php
                $key = (string) ($method['key'] ?? '');
                $tone = (string) ($method['tone'] ?? '');
                $id = 'payMethod_' . $key;
                $label = (string) ($method['label'] ?? '支付方式');
                $meta = (string) ($method['desc'] ?? '');
                $isAlipay = $tone === 'alipay';
                $isChecked = $key === $defaultMethodKey || ($activeMethod !== '' && ($key === $activeMethod || ($method['method'] ?? '') === $activeMethod));
                $buttonLabel = '立即支付 ¥' . $priceText;
                $loadingLabel = '正在打开支付…';
            ?>
            <?php if ($hasSingleMethod): ?>
            <div class="checkout-method payment-method checkout-method--<?php echo View::e($isAlipay ? 'alipay' : 'wechat'); ?> checkout-method--static weui-cell">
              <input class="checkout-method__input weui-check" name="pay_method" id="<?php echo View::e($id); ?>" type="hidden" value="<?php echo View::e($key); ?>" data-tone="<?php echo View::e($isAlipay ? 'alipay' : 'wechat'); ?>" data-button-label="<?php echo View::e($buttonLabel); ?>" data-loading-label="<?php echo View::e($loadingLabel); ?>">
            <?php else: ?>
            <label class="checkout-method payment-method checkout-method--<?php echo View::e($isAlipay ? 'alipay' : 'wechat'); ?> weui-cell weui-check__label" for="<?php echo View::e($id); ?>">
            <?php endif; ?>
              <span class="checkout-method__icon checkout-method__icon--<?php echo View::e($isAlipay ? 'alipay' : 'wechat'); ?>" aria-hidden="true">
              <?php $brand = $isAlipay ? 'alipay' : 'wechat'; require __DIR__ . '/partials/brand_icon.php'; ?>
              </span>
              <span class="checkout-method__body weui-cell__bd">
                <span class="checkout-method__label"><?php echo View::e($label); ?></span>
                <?php if ($meta !== ''): ?>
                <span class="checkout-method__meta"><?php echo View::e($meta); ?></span>
                <?php endif; ?>
              </span>
              <?php if (!$hasSingleMethod): ?>
              <span class="checkout-method__check weui-cell__hd">
                <input class="checkout-method__input weui-check" name="pay_method" id="<?php echo View::e($id); ?>" type="radio" value="<?php echo View::e($key); ?>" data-tone="<?php echo View::e($isAlipay ? 'alipay' : 'wechat'); ?>" data-button-label="<?php echo View::e($buttonLabel); ?>" data-loading-label="<?php echo View::e($loadingLabel); ?>"<?php echo $isChecked ? ' checked' : ''; ?>>
                <i class="checkout-method__mark weui-icon-checked"></i>
              </span>
              <?php endif; ?>
            <?php echo $hasSingleMethod ? '</div>' : '</label>'; ?>
            <?php endforeach; ?>
            <?php if (!$hasAny): ?>
            <p class="checkout-empty" role="alert">当前环境暂无可用支付方式。<a href="/app/">返回首页稍后再试</a></p>
            <?php endif; ?>
          </section>
          <p id="paymentSelectFallbackTip" class="weui-cells__tips checkout-payment-tip" role="status" aria-live="polite" aria-atomic="true"><?php echo View::e($restartNoticeText); ?></p>
        </section>

        <section class="checkout-order-card" aria-labelledby="checkoutOrderTitle">
          <div class="checkout-section-heading">
            <div class="checkout-section-title weui-cells__title" id="checkoutOrderTitle">服务信息</div>
          </div>
          <div class="checkout-order-panel">
          <ul class="checkout-order-list weui-pay-u">
            <?php foreach ($checkoutPrimaryRows as $row): ?>
            <li>
              <span class="title"><?php echo View::e((string) $row['label']); ?></span>
              <span class="content"><?php echo View::e((string) $row['value']); ?></span>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php if (!empty($checkoutMoreRows)): ?>
          <details class="checkout-order-more">
            <summary><span class="checkout-more-closed">查看其他信息（<?php echo View::e((string) count($checkoutMoreRows)); ?> 项）</span><span class="checkout-more-open">收起其他信息</span></summary>
            <ul class="checkout-order-list checkout-order-list--more weui-pay-u">
              <?php foreach ($checkoutMoreRows as $row): ?>
              <li>
                <span class="title"><?php echo View::e((string) $row['label']); ?></span>
                <span class="content"><?php echo View::e((string) $row['value']); ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
          </details>
          <?php endif; ?>
          </div>
        </section>

        <div class="checkout-dock pay-div">
          <button type="submit" id="xcPayConfirm" class="checkout-pay-button weui-btn weui-btn_primary<?php echo View::e($hasAny ? '' : ' weui-btn_disabled'); ?>"<?php echo $hasAny ? '' : ' disabled'; ?>><?php echo View::e($hasAny ? '立即支付 ¥' . $priceText : '暂无可用支付方式'); ?></button>
        </div>
      </form>

    </div>
  </div>
</div>

<?php if ($openGateway): ?>
<div class="flow-page payment-gateway-page checkout-provider-page page-bg" data-checkout-gateway="<?php echo View::e($gatewayType); ?>">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
        'backHtml' => '<a class="checkout-back" href="' . View::e($selectPaymentUrl) . '" referrerpolicy="no-referrer" aria-label="返回首页，稍后确认"><span class="icon icon-109" aria-hidden="true"></span></a>',
        'titleTag' => 'h2',
        'title' => $gatewayTitle,
    ]); ?>
    <div class="flow-content">
    <?php if ($gatewayType === 'wechat_jsapi'): ?>
      <?php require __DIR__ . '/partials/gateway_jsapi.php'; ?>
    <?php elseif ($gatewayType === 'wechat_h5' || $gatewayType === 'wechat_native'): ?>
      <?php
      $mode = $gatewayType === 'wechat_native' ? 'native' : 'h5';
      extract($gateway, EXTR_SKIP);
      require __DIR__ . '/partials/gateway_wechat.php';
      ?>
    <?php elseif ($gatewayType === 'alipay'): ?>
      <?php extract($gateway, EXTR_SKIP); require __DIR__ . '/partials/gateway_alipay.php'; ?>
    <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<div id="checkoutTimeoutPopup" class="weui-popup__container popup-bottom checkout-timeout-popup" hidden inert aria-labelledby="checkoutTimeoutTitle" aria-describedby="checkoutTimeoutDesc" aria-hidden="true">
  <div class="weui-popup__overlay"></div>
  <div class="weui-popup__modal checkout-timeout-modal">
    <div class="checkout-timeout-body">
      <h2 id="checkoutTimeoutTitle">支付超时通知</h2>
      <p id="checkoutTimeoutDesc">付款时间已过。如果您已尝试付款，请先核对账单，确认结果前请勿重复付款。<?php if ($checkoutIdText !== '' && ($restartExtendMinutes ?? 0) > 0): ?>如果还没付款，可重新打开收银台，延长 <?php echo (int) $restartExtendMinutes; ?> 分钟。<?php endif; ?></p>
      <button type="button" id="checkoutRestartButton" class="checkout-restart-button weui-btn weui-btn_primary"><?php echo $checkoutIdText !== '' ? '重新打开收银台' : '返回首页'; ?></button>
    </div>
  </div>
</div>

<template id="paymentCheckoutData"><?php echo json_encode([
    'context' => $context,
    'hasAny' => $hasAny,
    'remainingSeconds' => $remainingSecondsValue,
    'deadlineMs' => $checkoutDeadlineMs,
    'openGateway' => $openGateway,
    'checkoutId' => $checkoutIdText,
    'gatewayType' => $gatewayType,
    'activeMethod' => $activeMethod,
    'checkStatusUrl' => '/app/payment/check-status?' . http_build_query(['checkout_id' => $checkoutIdText]),
    'successUrl' => '/app/buy/success?' . http_build_query(['checkout_id' => $checkoutIdText]),
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></template>

<img src="/app/track.php?page=payment-checkout&amp;t=<?php echo time(); ?>" class="is-tracking-pixel" alt="" aria-hidden="true">

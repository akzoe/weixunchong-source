<?php
$paymentData = [
    'checkout_id' => (string) ($checkoutId ?? ''),
];
$successUrl = '/app/buy/success';
$successQuery = ['checkout_id' => (string) ($checkoutId ?? '')];
$jsApiPayload = is_string($jsApiParameters ?? null) ? (json_decode((string) $jsApiParameters, true) ?: []) : [];
$wechatJsapiPaymentData = [
    'jsApiParameters' => is_array($jsApiPayload) ? $jsApiPayload : [],
    'checkoutId' => (string) ($checkoutId ?? ''),
    'checkStatusParams' => $paymentData,
    'successUrl' => $successUrl,
    'successQuery' => $successQuery,
    'deadlineMs' => (int) ($checkoutExpiresAt ?? 0) * 1000,
];
$displayServiceId = View::displayId((string) ($orderNumber ?? ''));
$priceText = (string) ($price ?? '');
?>
<section class="weui-msg checkout-gateway-panel payment-cashier payment-cashier--wechat payment-cashier--jsapi" aria-label="微信支付">
  <div class="weui-msg__text-area">
    <span class="payment-icon" aria-hidden="true"><?php $brand = 'wechat'; require __DIR__ . '/brand_icon.php'; ?></span>
  <p class="payment-gateway__provider">微信内支付</p>
  <p class="payment-gateway__amount"><small>¥</small><?php echo View::e($priceText); ?></p>
  <p class="payment-countdown">微信支付剩余时间 <span id="countdownText">05:00</span></p>
  <?php if ($displayServiceId !== ''): ?>
  <p class="payment-gateway__meta">订单号 <?php echo View::e($displayServiceId); ?></p>
  <?php endif; ?>
  </div>
</section>
<div class="payment-status-line weui-loadmore" id="statusBlock" role="status" aria-live="polite" aria-atomic="true">
  <i class="weui-loading"></i>
  <span class="weui-loadmore__tips" id="statusAnnouncement">等待打开微信支付</span>
</div>
<div class="payment-action-dock pay-div checkout-gateway-actions">
  <div class="payment-action-dock__inner">
    <button type="button" class="payment-primary-action payment-primary-action--wechat weui-btn weui-btn_primary" id="payNowButton" aria-describedby="statusAnnouncement">打开微信支付</button>
    <a class="weui-btn weui-btn_default" id="wechatJsapiRecoveryLink" href="/app/" hidden>返回首页，稍后确认</a>
  </div>
</div>
<template id="wechatJsapiPaymentData"><?php echo json_encode($wechatJsapiPaymentData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></template>

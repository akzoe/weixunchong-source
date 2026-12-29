<?php
$mode = (string) ($mode ?? 'h5');
$isNative = $mode === 'native';
$orderNumberText = (string) ($orderNumber ?? '');
$checkoutIdText = (string) ($checkoutId ?? '');
$priceText = (string) ($price ?? '');
$paymentData = [
    'checkout_id' => $checkoutIdText,
];
$hasMweb = !empty($mwebUrl);
$hasCodeUrl = !empty($codeUrl);
$displayServiceId = View::displayId($orderNumberText);
?>
<section class="weui-msg checkout-gateway-panel payment-cashier payment-cashier--wechat<?php echo View::e($isNative ? ' payment-cashier--native' : ' payment-cashier--h5'); ?>" aria-label="微信支付">
  <div class="weui-msg__text-area">
    <span class="payment-icon" aria-hidden="true"><?php $brand = 'wechat'; require __DIR__ . '/brand_icon.php'; ?></span>
  <p class="payment-gateway__provider"><?php echo View::e($isNative ? '微信扫码支付' : '微信支付'); ?></p>
  <p class="payment-gateway__amount"><small>¥</small><?php echo View::e($priceText); ?></p>
  <p class="payment-gateway__status" id="wechatGatewayStatus" role="status" aria-live="polite" aria-atomic="true"><?php echo View::e($isNative ? '付款后请勿关闭本页，结果会自动确认' : ($hasMweb ? '跳转后请回到本页确认结果' : '当前不可用')); ?></p>
  <?php if ($isNative): ?>
  <p class="payment-countdown">二维码有效时间 <span id="countdownText">05:00</span></p>
  <p class="payment-gateway__meta">付款结果确认前请勿重复付款。</p>
  <?php endif; ?>
  <?php if ($displayServiceId !== ''): ?>
  <p class="payment-gateway__meta">订单号 <?php echo View::e($displayServiceId); ?></p>
  <?php endif; ?>
  </div>
</section>

<?php if (!empty($error)): ?>
  <div class="weui-cells__tips weui-cells__tips_warn" role="alert"><?php echo View::e($error); ?></div>
<?php endif; ?>

<?php if ($isNative && $hasCodeUrl): ?>
<section class="payment-action-panel payment-action-panel--qr" aria-label="微信扫码二维码">
  <div class="payment-qr-panel weui-msg">
    <div class="weui-msg__icon-area" id="qrcode" role="img" aria-label="微信支付二维码，正在生成" data-code-url="<?php echo View::e((string) $codeUrl); ?>" data-check-status-url="<?php echo View::e('/app/payment/check-status?' . http_build_query($paymentData)); ?>" data-checkout-id="<?php echo View::e($checkoutIdText); ?>"></div>
  </div>
  <div class="payment-status-line weui-loadmore" id="statusBlock" role="status" aria-live="polite" aria-atomic="true">
    <i class="weui-loading"></i>
    <span class="weui-loadmore__tips" id="statusText">打开微信扫一扫</span>
  </div>
  <p class="payment-qr-fallback"><a id="wechatQrFallbackLink" href="/app/" hidden>返回首页，稍后确认</a></p>
</section>
<?php elseif ($isNative && empty($error)): ?>
<p class="weui-cells__tips weui-cells__tips_warn" data-native-unavailable="1">微信支付二维码暂不可用，付款结果确认前请勿重复付款。请返回首页，稍后确认。</p>
<?php endif; ?>

<?php if (!$isNative): ?>
<div class="payment-action-dock pay-div checkout-gateway-actions">
  <div class="payment-action-dock__inner">
    <?php if ($hasMweb): ?>
      <a href="<?php echo View::e($mwebUrl); ?>" class="payment-primary-action payment-primary-action--wechat weui-btn weui-btn_primary" id="mwebPayButton" data-auto-open="1" aria-describedby="wechatGatewayStatus">打开微信支付</a>
    <?php elseif (empty($error)): ?>
      <p class="weui-cells__tips weui-cells__tips_warn" data-h5-unavailable="1">微信支付暂不可用，付款结果确认前请勿重复付款。请返回首页，稍后确认。</p>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

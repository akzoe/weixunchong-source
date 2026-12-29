<?php
$mode = (string) ($mode ?? 'wap');
$isPC = $mode === 'pc';
$orderNumberText = (string) ($orderNumber ?? '');
$priceText = (string) ($price ?? '');
$displayServiceId = View::displayId($orderNumberText);
$checkoutLabel = $isPC ? '打开支付宝收银台' : '打开支付宝支付';
?>
<section class="weui-msg checkout-gateway-panel payment-cashier payment-cashier--alipay<?php echo View::e($isPC ? ' payment-cashier--pc' : ' payment-cashier--wap'); ?>" aria-label="支付宝支付">
  <div class="weui-msg__text-area">
    <span class="payment-icon" aria-hidden="true"><?php $brand = 'alipay'; require __DIR__ . '/brand_icon.php'; ?></span>
  <p class="payment-gateway__provider"><?php echo View::e($isPC ? '支付宝扫码支付' : '支付宝支付'); ?></p>
  <p class="payment-gateway__amount"><small>¥</small><?php echo View::e($priceText); ?></p>
  <p class="payment-gateway__status" id="alipayStatus" role="status" aria-live="polite" aria-atomic="true">支付后请返回本页，自动确认结果</p>
  <?php if ($displayServiceId !== ''): ?>
  <p class="payment-gateway__meta">订单号 <?php echo View::e($displayServiceId); ?></p>
  <?php endif; ?>
  </div>
</section>
<div class="payment-action-dock pay-div checkout-gateway-actions">
  <div class="payment-action-dock__inner">
    <button type="button" class="payment-primary-action payment-primary-action--alipay weui-btn weui-btn_primary" id="submitAlipayForm" aria-describedby="alipayStatus"><?php echo View::e($checkoutLabel); ?></button>
  </div>
</div>
<div id="alipayFormContainer" data-auto-submit="1" hidden>
  <?php echo View::trustedHtml($payForm ?? ''); ?>
</div>

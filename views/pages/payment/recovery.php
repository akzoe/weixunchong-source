<?php
$titleText = (string) ($title ?? '付款结果需要确认');
$messageText = (string) ($message ?? '暂时无法确认付款结果，请勿重复付款。');
$amountValue = (float) ($amount ?? 0);
$methodLabelText = (string) ($methodLabel ?? '');
$recoveryUrlText = (string) ($recoveryUrl ?? '/app/');
$recoveryLabelText = (string) ($recoveryLabel ?? '返回首页，稍后确认');
$isClosed = (bool) ($closed ?? false);
?>
<div class="flow-page payment-recovery-page page-bg">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHtml' => '<a class="checkout-back" href="' . View::e($recoveryUrlText) . '" referrerpolicy="no-referrer" aria-label="' . View::e($recoveryLabelText) . '"><span class="icon icon-109" aria-hidden="true"></span></a>',
      'title' => '确认并支付',
    ]); ?>
    <div class="flow-content">
      <section class="weui-msg" aria-labelledby="paymentRecoveryTitle" tabindex="-1">
        <div class="weui-msg__icon-area"><i class="weui-icon-warn weui-icon_msg" aria-hidden="true"></i></div>
        <div class="weui-msg__text-area">
          <h2 class="weui-msg__title" id="paymentRecoveryTitle"><?php echo View::e($titleText); ?></h2>
          <p class="weui-msg__desc"><?php echo View::e($messageText); ?></p>
          <?php if ($isClosed): ?>
          <p class="flow-note" role="status" aria-live="polite" aria-atomic="true">订单未支付，不会产生扣款。</p>
          <?php else: ?>
          <p class="flow-note" role="status" aria-live="polite" aria-atomic="true">付款结果以支付平台发给微寻宠的通知为准。请稍后查看结果。</p>
          <?php endif; ?>

        </div>
        <?php if ($amountValue > 0 || $methodLabelText !== ''): ?>
        <div class="weui-cells" aria-label="本次支付信息">
          <?php if ($amountValue > 0): ?>
          <div class="weui-cell"><div class="weui-cell__bd">应付金额</div><div class="weui-cell__ft">¥<?php echo View::e(number_format($amountValue, 2, '.', '')); ?></div></div>
          <?php endif; ?>
          <?php if ($methodLabelText !== ''): ?>
          <div class="weui-cell"><div class="weui-cell__bd">支付方式</div><div class="weui-cell__ft"><?php echo View::e($methodLabelText); ?></div></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="flow-actions weui-msg__opr-area">
          <a href="<?php echo View::e($recoveryUrlText); ?>" class="flow-btn weui-btn weui-btn_primary"><?php echo View::e($recoveryLabelText); ?></a>
        </div>
      </section>
    </div>
  </div>
</div>

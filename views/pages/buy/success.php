<?php
/**
 * H5 匿名用户支付结果页
 *
 * 路径：GET /app/buy/success（由 BuyController::successPage 渲染，仅当 user_openid IS NULL 时进入）
 *
 * 骨架：结果 + 必要状态/绑定入口 + 主操作与独立退出路径
 */

/** @var string $voucherCode */
/** @var string $orderNumber */
/** @var float  $price */
/** @var string $planName */
/** @var string $claimUrl */

$orderNumberText = (string) ($orderNumber ?? '');
$checkoutIdText = (string) ($checkoutId ?? '');
$legacyRecoveryIdText = (string) ($legacyRecoveryId ?? '');
$voucherCodeText = (string) ($voucherCode ?? '');
$claimUrlText = (string) ($claimUrl ?? '');
$hasClaimUrl = $claimUrlText !== '';
$canRequestClaimToken = !empty($canRequestClaimToken);
$isProcessing = !empty($isProcessing);
$deliveryMode = !empty($deliveryMode);
$deliveryHeadline = (string) ($deliveryHeadline ?? '正在确认付款结果');
$deliveryDescription = (string) ($deliveryDescription ?? '请勿重复付款。');
$deliveryWorkspaceUrl = (string) ($deliveryWorkspaceUrl ?? '/app/order');
$deliveryWorkspaceLabel = (string) ($deliveryWorkspaceLabel ?? '查看订单详情');
$deliveryRefunded = !empty($deliveryRefunded);
$isPaymentRecovery = !empty($isPaymentRecovery);
$recoveryTitle = (string) ($recoveryTitle ?? '付款结果需要确认');
$recoveryMessage = (string) ($recoveryMessage ?? '暂时无法确认付款结果，请勿重复付款。');
$supportItems = is_array($supportItems ?? null) ? $supportItems : [];
$pageTitle = '付款结果';
$primaryActionHref = '/app/';
$primaryActionLabel = '返回首页';
$primaryActionPending = false;

if ($isPaymentRecovery) {
    $primaryActionHref = '/app/';
    $primaryActionLabel = '返回首页，稍后确认';
} elseif ($deliveryMode && !$deliveryRefunded) {
    $primaryActionHref = $deliveryWorkspaceUrl;
    $primaryActionLabel = $deliveryWorkspaceLabel !== '' ? $deliveryWorkspaceLabel : '查看订单详情';
} elseif ($isProcessing) {
    $primaryActionHref = $checkoutIdText !== ''
        ? '/app/buy/success?' . http_build_query(['checkout_id' => $checkoutIdText])
        : '/app/buy/success?order_number=' . rawurlencode($orderNumberText);
    $primaryActionLabel = '刷新查看结果';
} elseif ($hasClaimUrl) {
    $primaryActionHref = $claimUrlText;
    $primaryActionLabel = '打开微信完成绑定';
} elseif ($canRequestClaimToken) {
    $primaryActionHref = '#';
    $primaryActionLabel = '正在准备绑定…';
    $primaryActionPending = true;
}
$showExitAction = !$deliveryMode && $primaryActionHref !== '/app/';
$legacyFailureRecoveryUrl = $legacyRecoveryIdText !== ''
    ? '/app/buy/payment-recovery?' . http_build_query(['recovery_id' => $legacyRecoveryIdText])
    : '';
?>
<div class="flow-page visual-page buy-success-page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
      'title' => $pageTitle,
    ]); ?>
    <div class="flow-content">
      <section data-od-id="success-section-1" class="weui-msg success-hero" aria-labelledby="successHeroTitle"
               <?php if (!$deliveryMode && !$isPaymentRecovery && $isProcessing): ?>data-poll-endpoint="/app/buy/claim-status" data-checkout-id="<?= View::e($checkoutIdText) ?>" data-recovery-id="<?= View::e($legacyRecoveryIdText) ?>"<?php endif; ?>>
        <div class="weui-msg__icon-area">
          <?php if ($isPaymentRecovery): ?>
          <i class="weui-icon-warn weui-icon_msg" aria-hidden="true"></i>
          <?php elseif ($deliveryMode): ?>
          <?php if ($deliveryHeadline === '付款成功' || $deliveryRefunded): ?>
          <i class="weui-icon-success weui-icon_msg" id="successHeroIcon" aria-hidden="true"></i>
          <?php else: ?>
          <span class="weui-loading" id="successHeroIcon" aria-hidden="true"></span>
          <?php endif; ?>
          <?php elseif ($isProcessing): ?>
          <span class="weui-loading" id="successHeroIcon" aria-hidden="true"></span>
          <?php else: ?>
          <i class="weui-icon-success weui-icon_msg" id="successHeroIcon" aria-hidden="true"></i>
          <?php endif; ?>
        </div>
        <div class="weui-msg__text-area">
          <h2 class="weui-msg__title" id="successHeroTitle"><?php if ($isPaymentRecovery): ?><?= View::e($recoveryTitle) ?><?php elseif ($deliveryMode): ?><?= View::e($deliveryHeadline) ?><?php else: ?><?= $isProcessing ? '凭证正在生成' : '付款成功' ?><?php endif; ?></h2>
          <p class="weui-msg__desc" id="successHeroDesc"><?php if ($isPaymentRecovery): ?><?= View::e($recoveryMessage) ?><?php elseif ($deliveryMode): ?><?= View::e($deliveryDescription) ?><?php else: ?><?= $isProcessing ? '请勿重复付款，本页会自动刷新。' : '资料已保存，请用微信绑定账户。' ?><?php endif; ?></p>
          <?php if ($isPaymentRecovery): ?>
          <p class="flow-note" role="status" aria-live="polite" aria-atomic="true">付款结果以支付平台发给微寻宠的通知为准。请稍后查看结果。</p>
          <?php endif; ?>
          <?php if (($isPaymentRecovery || $deliveryMode) && $orderNumberText !== ''): ?>
          <p class="success-reference flow-wrap">订单号 <span id="recoveryOrderNumber"><?= View::e($orderNumberText) ?></span></p>
          <button type="button" class="weui-btn weui-btn_default" data-copy-target="#recoveryOrderNumber" data-copy-toast="订单号已复制">复制订单号</button>
          <?php if ($deliveryMode): ?>
          <p class="flow-note">还没绑定微信？请在微信打开微寻宠，进入「我的」→「找回已付订单」，用下单时的手机号验证。</p>
          <?php endif; ?>
          <p class="flow-note">请保存订单号，联系客服时提供。</p>
          <?php foreach ($supportItems as $supportItem): ?>
            <?php if (($supportItem['kind'] ?? '') === 'copy' && ($supportItem['value'] ?? '') !== ''): ?>
              <span id="recoveryCustomerWechat" class="u-offscreen"><?= View::e((string) $supportItem['value']) ?></span>
              <button type="button" class="weui-btn weui-btn_default" data-copy-target="#recoveryCustomerWechat" data-copy-toast="客服微信号已复制">复制客服微信</button>
            <?php elseif (($supportItem['kind'] ?? '') === 'external_command' && ($supportItem['href'] ?? '') !== ''): ?>
              <a href="<?= View::e((string) $supportItem['href']) ?>" class="weui-btn weui-btn_default">发送客服邮件</a>
            <?php elseif (($supportItem['kind'] ?? '') === 'status'): ?>
              <p class="flow-note" role="status"><?= View::e((string) ($supportItem['title'] ?? '客服联系方式暂不可用')) ?>：<?= View::e((string) ($supportItem['description'] ?? '请保存订单号，稍后再试。')) ?></p>
            <?php endif; ?>
          <?php endforeach; ?>
          <?php endif; ?>
          <?php if (!$deliveryMode && !$isPaymentRecovery && $isProcessing): ?>
          <p class="success-status-line" id="deliveryStatus" role="status" aria-live="polite" aria-atomic="true">正在创建凭证…</p>
          <?php elseif (!$deliveryMode && !$isPaymentRecovery && ($hasClaimUrl || $canRequestClaimToken)): ?>
          <div class="success-qr-panel">
            <div class="flow-qr" id="qrcode" role="img" aria-label="微信绑定二维码"
                 data-qr="<?= View::e($claimUrlText) ?>"
                 data-claim-endpoint="<?= View::e($canRequestClaimToken ? '/app/buy/claim-token' : '') ?>"
                 data-voucher-code="<?= View::e($voucherCodeText) ?>"
                 data-checkout-id="<?= View::e($checkoutIdText) ?>"
                 data-order-number="<?= View::e($orderNumberText) ?>"<?php echo $canRequestClaimToken && !$hasClaimUrl ? ' aria-busy="true"' : ''; ?>><?php if ($canRequestClaimToken && !$hasClaimUrl): ?><i class="weui-loading" aria-hidden="true"></i><?php endif; ?></div>
          </div>
          <p class="success-status-line" id="claimStatus" role="status" aria-live="polite" aria-atomic="true"><?= $canRequestClaimToken && !$hasClaimUrl ? '正在准备微信绑定…' : '用微信扫码，或点击下方按钮。' ?></p>
          <?php endif; ?>
          <?php if (!$deliveryMode && !$isPaymentRecovery && $isProcessing && $legacyFailureRecoveryUrl !== ''): ?>
          <a href="<?= View::e($legacyFailureRecoveryUrl) ?>" class="u-link">查看订单处理说明</a>
          <?php endif; ?>
          <?php if (!$deliveryMode && !$isPaymentRecovery && $orderNumberText !== ''): ?>
          <p class="success-reference">订单号 <span id="orderNo"><?= View::e($orderNumberText) ?></span><?php if ($voucherCodeText !== ''): ?> · 凭证码 <span id="voucherCode"><?= View::e($voucherCodeText) ?></span><?php endif; ?></p>
          <?php if ($isProcessing): ?>
          <button type="button" class="weui-btn weui-btn_default" data-copy-target="#orderNo" data-copy-toast="订单号已复制">复制订单号</button>
          <?php endif; ?>
          <?php endif; ?>
        </div>
      </section>
      <div class="flow-actions weui-btn-area">
        <a href="<?= View::e($primaryActionHref) ?>" class="flow-btn weui-btn weui-btn_primary" id="successPrimaryAction" referrerpolicy="no-referrer"<?php echo $primaryActionPending ? ' aria-disabled="true" aria-busy="true"' : ''; ?>><?= View::e($primaryActionLabel) ?></a>
        <?php if ($showExitAction): ?>
        <a href="/app/" class="flow-btn-secondary weui-btn weui-btn_default" id="successExitAction" referrerpolicy="no-referrer">返回首页</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

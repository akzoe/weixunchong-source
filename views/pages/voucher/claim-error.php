<?php
$claimRetryUrl = (string) ($retryUrl ?? '');
$claimRetryAfter = (int) ($retryAfterSeconds ?? 0);
$claimOprHtml = '';
if ($claimRetryUrl !== '') {
    $claimOprHtml .= '<a id="voucherClaimRetry" data-claim-retry-url="' . View::e($claimRetryUrl) . '"'
        . ($claimRetryAfter <= 0 ? ' href="' . View::e($claimRetryUrl) . '"' : '')
        . ' class="flow-btn weui-btn weui-btn_primary"'
        . ($claimRetryAfter > 0 ? ' aria-disabled="true" tabindex="-1"' : '')
        . '>重新确认绑定</a>';
} else {
    $claimOprHtml .= '<a href="/app/orders" class="flow-btn weui-btn weui-btn_primary">返回我的订单</a>';
}
if ($claimRetryUrl !== '') {
    $claimOprHtml .= '<a href="/app/orders" class="flow-btn-secondary weui-btn weui-btn_default">返回我的订单</a>';
}
$claimOprHtml .= '<a href="/app/user" class="weui-btn weui-btn_default">联系客服</a>';
?>
<div class="flow-page visual-page voucher-page voucher-claim-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/orders', 'backLabel' => '订单', 'backAriaLabel' => '返回我的订单',
      'title' => (string) ($errorTitle ?? '领取失败'),
    ]); ?>

    <div class="flow-content">
      <?php echo View::component('result-card', [
        'class' => 'weui-msg',
        'attrs' => ' role="alert"',
        'icon' => 'warn',
        'titleId' => 'voucher-claim-error-title',
        'title' => (string) ($errorTitle ?? '领取失败'),
        'desc' => (string) ($errorMessage ?? '暂时无法绑定凭证。'),
        'bodyHtml' => ($claimRetryAfter > 0
            ? '<p class="weui-msg__desc" role="status" data-claim-retry-after="' . View::e((string) $claimRetryAfter) . '">' . View::e((string) $claimRetryAfter) . ' 秒后可重试。</p>'
            : '')
          . '<p class="weui-msg__desc" data-claim-retry-label hidden>现在可以重新确认绑定。</p>',
        'oprClass' => 'flow-actions weui-msg__opr-area',
        'oprHtml' => $claimOprHtml,
      ]); ?>
    </div>
  </div>
</div>

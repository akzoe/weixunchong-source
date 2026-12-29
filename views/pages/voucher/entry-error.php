<?php
$entryOprHtml = '<a href="' . View::e((string) ($entryActionUrl ?? '/app/orders?status=pending_use')) . '" class="flow-btn weui-btn weui-btn_primary">' . View::e((string) ($entryActionLabel ?? '查看待使用凭证')) . '</a>'
    . '<a href="/app/" class="flow-btn-secondary weui-btn weui-btn_default">返回首页</a>';
?>
<div class="flow-page visual-page voucher-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
      'title' => (string) ($entryTitle ?? '无法打开凭证'),
    ]); ?>

    <div class="flow-content">
      <?php echo View::component('result-card', [
        'class' => 'weui-msg',
        'attrs' => ' role="alert"',
        'icon' => 'warn',
        'titleId' => 'voucher-entry-error-title',
        'title' => (string) ($entryTitle ?? '无法打开凭证'),
        'desc' => (string) ($entryDescription ?? '请从我的订单重新选择。'),
        'oprClass' => 'flow-actions weui-msg__opr-area',
        'oprHtml' => $entryOprHtml,
      ]); ?>
    </div>
  </div>
</div>

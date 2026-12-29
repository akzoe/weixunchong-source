<?php
$state = (string) ($projection['state'] ?? '');
$label = (string) ($projection['label'] ?? '未申请');
$message = (string) ($projection['message'] ?? '请说明哪份素材出了什么问题。您可以在这里查看客服回复。');
$requestMessage = (string) ($projection['request_message'] ?? '');
$requestedAt = (string) ($projection['requested_at'] ?? '');
$resolvedAt = (string) ($projection['resolved_at'] ?? '');
// #479：验签 token + 属主复核后展示的最小可核对身份（宠物名 + 订单尾号）。
$subjectPetName = trim((string) ($subject['pet_name'] ?? ''));
$subjectOrderTail = trim((string) ($subject['order_tail'] ?? ''));
$subjectOrderUrl = trim((string) ($subject['order_url'] ?? ''));
if ($subjectOrderUrl === '') {
    $subjectOrderUrl = '/app/orders';
}
$formAction = '/app/delivery/aftersales?t=' . rawurlencode((string) ($afterSalesToken ?? ''));
?>
<div class="flow-page managed-aftersales-page visual-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => $subjectOrderUrl, 'backLabel' => '本单', 'backAriaLabel' => '返回本单详情',
      'title' => '申请人工处理',
    ]); ?>
    <div class="flow-content">
      <section class="weui-msg" aria-labelledby="managed-aftersales-title">
        <div class="weui-msg__text-area">
          <h2 id="managed-aftersales-title" class="weui-msg__title"><?php echo View::e($label); ?></h2>
          <p class="weui-msg__desc"><?php echo View::e($message); ?></p>
          <?php if (!empty($justSubmitted) && ($state === 'APPLIED' || $state === 'IN_PROCESS')): ?>
            <p class="weui-msg__desc" role="status">已收到申请。请勿重复提交。进度会显示在本页。</p>
          <?php endif; ?>
        </div>
      </section>

      <section class="flow-form-preview weui-form-preview" aria-label="本单信息">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">宠物</span><span class="flow-preview-value weui-form-preview__value"><?php echo View::e($subjectPetName !== '' ? $subjectPetName : '寻宠素材'); ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">订单尾号</span><span class="flow-preview-value weui-form-preview__value"><?php echo View::e($subjectOrderTail !== '' ? $subjectOrderTail : '******'); ?></span></div>
        </div>
      </section>

      <?php if ($state === 'APPLIED' || $state === 'IN_PROCESS' || $state === 'COMPLETED'): ?>
        <section class="flow-form-preview weui-form-preview" aria-label="人工处理进度">
          <div class="weui-form-preview__bd">
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">当前进度</span><span class="flow-preview-value weui-form-preview__value"><?php echo View::e($label); ?></span></div>
            <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">您的说明</span><span class="flow-preview-value weui-form-preview__value"><?php echo View::e($requestMessage); ?></span></div>
            <?php if ($requestedAt !== ''): ?><div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">提交时间</span><span class="flow-preview-value weui-form-preview__value"><?php echo View::e($requestedAt); ?></span></div><?php endif; ?>
            <?php if ($resolvedAt !== ''): ?><div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">完成时间</span><span class="flow-preview-value weui-form-preview__value"><?php echo View::e($resolvedAt); ?></span></div><?php endif; ?>
          </div>
        </section>
      <?php else: ?>
        <?php if ($errorMessage !== ''): ?><p id="managedAfterSalesError" class="weui-cells__tips weui-cells__tips_warn" role="alert"><?php echo View::e($errorMessage); ?></p><?php endif; ?>
        <form method="post" action="<?php echo View::e($formAction); ?>">
          <?php echo CsrfProtection::getHiddenField(); ?>
          <div class="flow-cells-title weui-cells__title"><label for="managedAfterSalesMessage">请说明需要人工协助的内容</label></div>
          <section class="flow-section weui-cells weui-cells_form">
            <div class="weui-cell">
              <div class="weui-cell__bd">
                <textarea id="managedAfterSalesMessage" aria-describedby="managedAfterSalesCount managedAfterSalesHelp<?php echo $errorMessage !== '' ? ' managedAfterSalesError' : ''; ?>" class="weui-textarea form-textarea" name="request_message" rows="6" required data-counter-target="managedAfterSalesCountValue" data-counter-max="500" data-counter-cap placeholder="请尽量详细说明问题，便于人工处理。"><?php echo View::e((string) ($formValue ?? '')); ?></textarea>
                <div id="managedAfterSalesCount" class="weui-textarea-counter" aria-live="polite"><span id="managedAfterSalesCountValue"><?php echo mb_strlen((string) ($formValue ?? ''), 'UTF-8'); ?></span>/500</div>
              </div>
            </div>
          </section>
          <div class="flow-actions weui-btn-area"><button class="flow-btn weui-btn weui-btn_primary" type="submit">提交处理申请</button></div>
          <p id="managedAfterSalesHelp" class="weui-cells__tips">提交后可在此页查看进度与回复。此操作不会发起退款。</p>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>

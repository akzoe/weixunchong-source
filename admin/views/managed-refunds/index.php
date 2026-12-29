<?php
$status = (string) ($viewData['status'] ?? 'pending_approval');
$refunds = is_array($viewData['refunds'] ?? null) ? $viewData['refunds'] : [];
$pagination = is_array($viewData['pagination'] ?? null) ? $viewData['pagination'] : ['page' => 1, 'total_pages' => 1, 'total' => count($refunds)];
$filters = ['pending_approval' => '待审核', 'attention' => '超时与待核对', 'approved' => '已批准待提交', 'retry_pending' => '等待自动重试', 'refunding' => '退款处理中', 'reconciliation_required' => '渠道结果待核对', 'failed_review' => '待人工复核', 'completed' => '已完成', 'all' => '全部'];
?>
<form class="admin-search weui-cells weui-cells_form" method="get" role="search">
  <input type="hidden" name="page" value="managed-refunds">
  <div class="admin-field weui-cell weui-cell_select"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedRefundStatus">退款状态</label></div><div class="weui-cell__bd"><select id="managedRefundStatus" class="admin-input weui-select" name="status"><?php foreach ($filters as $key => $label): ?><option value="<?= htmlspecialchars($key, ENT_QUOTES) ?>"<?= $key === $status ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option><?php endforeach; ?></select></div></div>
  <button class="admin-btn admin-btn--primary weui-btn weui-btn_primary" type="submit">查看退款队列</button>
</form>
<section id="adminActionReceipt" class="admin-panel weui-form-preview" role="status" aria-live="polite" tabindex="-1" hidden></section>
<?php if ($refunds === []): ?>
  <div class="admin-empty weui-msg"><div class="weui-msg__text-area"><h2 class="weui-msg__title">当前没有对应的素材退款</h2><p class="weui-msg__desc"><?= $status === 'all' ? '暂无记录，有新记录时会在这里显示。' : '当前筛选下没有记录，可以查看全部状态。' ?></p></div><?php if ($status !== 'all'): ?><div class="weui-msg__opr-area"><a class="weui-btn weui-btn_default" href="?page=managed-refunds&amp;status=all">查看全部退款</a></div><?php endif; ?></div>
<?php else: ?>
  <section class="admin-list" aria-label="素材退款队列">
  <?php foreach ($refunds as $refund): ?>
    <article class="admin-list__item weui-form-preview">
      <div class="weui-form-preview__hd"><div class="weui-form-preview__item"><label class="weui-form-preview__label">素材</label><em class="weui-form-preview__value"><?= htmlspecialchars((string) ($refund['pet_name'] ?: '寻宠素材'), ENT_QUOTES) ?></em></div></div>
      <div class="weui-form-preview__bd">
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">状态</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $refund['label'], ENT_QUOTES) ?></span></div>
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">退款单号</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $refund['refund_no'], ENT_QUOTES) ?></span></div>
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">退款金额</label><span class="weui-form-preview__value">¥<?= htmlspecialchars((string) $refund['refund_amount'], ENT_QUOTES) ?></span></div>
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">审核时间</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $refund['approved_at'], ENT_QUOTES) ?></span></div>
      </div>
      <?php if (!empty($refund['can_approve']) || !empty($refund['can_verify']) || !empty($refund['can_retry_closure'])): ?>
        <div class="weui-form-preview__ft">
          <button type="button" class="admin-btn weui-btn weui-btn_primary weui-form-preview__btn weui-form-preview__btn_primary"
            <?php if (!empty($refund['can_approve'])): ?>
              data-managed-refund-case="<?= (int) $refund['case_id'] ?>"
            <?php else: ?>
              data-managed-refund-id="<?= (int) $refund['id'] ?>"
              data-managed-refund-action="<?= $refund['can_verify'] ? 'verify' : 'retry_closure' ?>"
            <?php endif; ?>
            data-refund-pet="<?= htmlspecialchars((string) ($refund['pet_name'] ?: '寻宠素材'), ENT_QUOTES) ?>"
            data-refund-amount="<?= htmlspecialchars((string) $refund['refund_amount'], ENT_QUOTES) ?>"
            data-order-tail="<?= htmlspecialchars((string) ($refund['order_tail'] ?? ''), ENT_QUOTES) ?>"
          ><?= $refund['can_approve'] ? '审核并提交退款' : ($refund['can_verify'] ? '查证微信退款' : '仅补关闭素材') ?></button>
        </div>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
  </section>
  <?php $pagination = ['page' => $pagination['page'], 'total_pages' => $pagination['total_pages'], 'total' => $pagination['total'], 'label' => '条素材退款', 'base_url' => '?page=managed-refunds&status=' . rawurlencode($status) . '&p=']; include __DIR__ . '/../components/pagination.php'; ?>
<?php endif; ?>
<dialog id="managedRefundModal"<?= $refunds === [] ? ' hidden inert' : '' ?> aria-labelledby="managedRefundModalTitle" aria-describedby="managedRefundModalDesc managedRefundReviewSummary managedRefundError">
  <form method="dialog">
    <div class="weui-dialog">
      <div class="weui-dialog__hd"><h2 class="weui-dialog__title" id="managedRefundModalTitle">审核并提交退款</h2></div>
      <div class="weui-dialog__bd">
        <p id="managedRefundModalDesc" class="admin-alert admin-alert--warning">仅限已确认无法交付的素材。确认后，系统将按核实的实付金额发起一次全额退款。若支付渠道未确认结果，系统将停止自动重试，等待人工核对。</p>
        <div id="managedRefundReviewSummary" class="weui-form-preview" aria-label="本笔退款核对">
          <div class="weui-form-preview__bd">
            <div class="weui-form-preview__item"><span class="weui-form-preview__label">宠物</span><span id="managedRefundPetName" class="weui-form-preview__value">待核对</span></div>
            <div class="weui-form-preview__item"><span class="weui-form-preview__label">订单尾号</span><span id="managedRefundOrderTail" class="weui-form-preview__value">待核对</span></div>
            <div class="weui-form-preview__item"><span class="weui-form-preview__label">退款金额</span><strong id="managedRefundAmount" class="weui-form-preview__value">待核对</strong></div>
          </div>
        </div>
        <div class="admin-field admin-field--stack weui-cell"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedRefundPassword">二级密码（必填）</label></div><div class="weui-cell__bd"><input id="managedRefundPassword" class="admin-input weui-input" type="password" autocomplete="off" required></div></div>
        <p id="managedRefundError" class="admin-alert admin-alert--danger" hidden inert aria-hidden="true"></p>
      </div>
      <div class="weui-dialog__ft admin-dialog__actions"><button type="button" class="weui-dialog__btn weui-dialog__btn_default admin-btn weui-btn weui-btn_default" data-managed-refund-cancel>取消并返回</button><button id="managedRefundConfirm" type="button" class="weui-dialog__btn weui-dialog__btn_primary admin-btn weui-btn weui-btn_warn">确认并提交全额退款</button></div>
    </div>
  </form>
</dialog>

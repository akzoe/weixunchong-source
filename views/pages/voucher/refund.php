<?php
// wx_refund_requests.status ENUM 6 值（含 20260417 扩展的 refunding + failed）
$statusTextMap = [
    'pending'   => '待审核',
    'approved'  => '已通过',
    'refunding' => '退款中',
    'completed' => '退款已完成',
    'rejected'  => '已拒绝',
    'failed'    => '处理失败',
];
// M5: wx_voucher.status 5 值文案 map（避免直接对用户展示英文 enum）
$voucherStatusTextMap = [
    'pending'   => '待使用',
    'used'      => '已使用',
    'refunding' => '退款中',
    'refunded'  => '凭证已作废',
    'expired'   => '已过期',
];
$selectedVoucherCode = (string)($voucherCode ?? '');
$canSubmit = !empty($canSubmit);
$refundBlocked = !empty($refundBlocked);
$refundUnavailableMessage = trim((string)($refundUnavailableMessage ?? ''));
$planNamesMap = is_array($planNames ?? null) ? $planNames : [];
$planName = (string)($planNamesMap[(string)($voucher['plan_type'] ?? '')] ?? '工具包');
$voucherStatusText = $voucherStatusTextMap[(string)($voucher['status'] ?? '')] ?? (string)($voucher['status'] ?? '');
$voucherCodeText = (string)($voucher['voucher_code'] ?? $selectedVoucherCode);
$displayVoucherCode = View::displayId($voucherCodeText);
$voucherPriceText = number_format((float)($voucher['price'] ?? 0), 2);
$refundRequestStatus = (string)($refundRequest['status'] ?? '');
$refundRequestCompleted = $refundRequestStatus === 'completed';
$refundRequestPending = in_array($refundRequestStatus, ['pending', 'approved', 'refunding'], true);
$failedRefundRequiresSupport = $refundRequestStatus === 'failed'
    && trim((string)($refundRequest['refund_no'] ?? '')) !== ''
    && $refundBlocked;
$voucherStatusDataMap = [
    'pending'   => 'pending',
    'used'      => 'done',
    'refunding' => 'active',
    'refunded'  => 'refunded',
    'expired'   => 'cancelled',
];
$refundStatusDataMap = [
    'pending'   => 'pending',
    'approved'  => 'active',
    'refunding' => 'active',
    'completed' => 'done',
    'rejected'  => 'cancelled',
    'failed'    => 'cancelled',
];
$voucherStatusData = $voucherStatusDataMap[(string)($voucher['status'] ?? '')] ?? 'pending';
?>
<div class="flow-page visual-page voucher-page voucher-refund-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/orders?status=pending_use', 'backLabel' => '订单', 'backAriaLabel' => '返回我的订单',
      'title' => '凭证退款',
      'rightHtml' => '<a class="f-black" href="/app/user">客服</a>',
      'rightAriaHidden' => false,
    ]); ?>

    <div class="flow-content">
      <section data-od-id="voucher-refund-section-1" class="weui-msg voucher-hero" aria-labelledby="voucher-refund-purpose-title">
        <div class="weui-msg__icon-area"><i class="weui-icon-info weui-icon_msg" aria-hidden="true"></i></div>
        <div class="weui-msg__text-area">
          <h2 id="voucher-refund-purpose-title" class="weui-msg__title">核对资格后申请退款</h2>
          <p class="weui-msg__desc">购买后 30 天内、尚未使用的凭证可申请全额退款。审核通过后原路退回，到账时间以支付渠道为准。已核销的凭证请到订单详情申请售后。</p>
        </div>
      </section>

    <?php if ($selectedVoucherCode === ''): ?>
      <section class="flow-card flow-card--center weui-msg voucher-empty-card">
        <div class="weui-msg__text-area">
          <h2 class="flow-card-title weui-msg__title">先从订单里选一个</h2>
          <p class="flow-note">请从「我的订单 · 待处理」选择凭证。</p>
        </div>
      </section>
    <?php elseif (empty($voucher)): ?>
      <section class="flow-card flow-card--center weui-msg voucher-empty-card">
        <div class="weui-msg__text-area">
          <h2 class="flow-card-title weui-msg__title">没找到这条记录</h2>
          <p class="flow-note">可能不属于当前账号。返回订单列表重新选择即可。</p>
        </div>
      </section>
    <?php else: ?>
      <section data-od-id="voucher-refund-section-2" class="flow-form-preview weui-form-preview" aria-label="退款资格摘要">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item">
            <span class="flow-preview-label weui-form-preview__label">凭证码</span>
            <span class="flow-preview-value weui-form-preview__value"><?= View::e($displayVoucherCode) ?></span>
          </div>
          <div class="flow-preview-item weui-form-preview__item">
            <span class="flow-preview-label weui-form-preview__label">工具包</span>
            <span class="flow-preview-value weui-form-preview__value"><?= View::e($planName) ?></span>
          </div>
          <div class="flow-preview-item weui-form-preview__item">
            <span class="flow-preview-label weui-form-preview__label">状态</span>
            <span class="flow-preview-value weui-form-preview__value"><span class="flow-status" data-status="<?= View::e($voucherStatusData) ?>"><?= View::e($voucherStatusText) ?></span></span>
          </div>
          <div class="flow-preview-item weui-form-preview__item">
            <span class="flow-preview-label weui-form-preview__label">金额</span>
            <span class="flow-preview-value weui-form-preview__value">¥<?= View::e($voucherPriceText) ?></span>
          </div>
        </div>
      </section>

      <?php if (!empty($refundRequest)): ?>
        <?php if ($refundRequestStatus === 'failed'): ?>
        <section class="flow-card weui-msg">
          <div class="weui-msg__text-area">
            <h2 class="weui-msg__title"><?= $failedRefundRequiresSupport ? '退款结果待核对' : '上次申请未进入处理' ?></h2>
            <p class="weui-msg__desc"><?= $failedRefundRequiresSupport ? '原退款单需要人工核对，请勿重复提交。' : '原退款单未进入处理，可在下方重新提交。' ?><?php if (!empty($refundRequest['refund_reason'])): ?><br>提交原因：<?= View::e((string)$refundRequest['refund_reason']) ?><?php endif; ?></p>
            <?php if ($failedRefundRequiresSupport): ?>
            <div class="flow-actions weui-msg__opr-area">
              <a href="/app/user" class="flow-btn weui-btn weui-btn_primary">去“我的”查看客服联系方式</a>
            </div>
            <?php endif; ?>
          </div>
        </section>
        <?php else: ?>
        <section class="flow-card weui-msg">
          <div class="weui-msg__text-area">
            <h2 class="weui-msg__title"><?= $refundRequestStatus === 'pending' ? '退款申请已提交' : View::e($statusTextMap[$refundRequestStatus] ?? $refundRequestStatus) ?></h2>
            <p class="weui-msg__desc"><?php if ($refundRequestCompleted): ?>退款已完成，无需继续操作。<?php else: ?><?= View::e($statusTextMap[$refundRequestStatus] ?? $refundRequestStatus) ?><?= $refundRequestPending ? '，审核通过后原路退回，到账时间以支付渠道为准。' : '。' ?><?php endif; ?><?php if (!empty($refundRequest['refund_reason'])): ?><br>提交原因：<?= View::e((string)$refundRequest['refund_reason']) ?><?php endif; ?></p>
          </div>
        </section>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($canSubmit): ?>
      <?php $voucherPrice = round((float)($voucher['price'] ?? 0), 2); ?>
      <form id="voucherRefundForm" method="post" action="/app/voucher/refund" novalidate>
        <?= CsrfProtection::getHiddenField() ?>
        <input type="hidden" name="voucher_code" value="<?= View::e((string)$voucher['voucher_code']) ?>">
        <input type="hidden" name="refund_type" value="full">
        <div id="voucherRefundFallbackTip" class="weui-cells__tips weui-cells__tips_warn" hidden inert aria-hidden="true"></div>
        <div class="weui-cells__tips voucher-refund-alert">
          本次可全额退款（¥<?= number_format($voucherPrice, 2) ?>）。
        </div>
        <div class="flow-cells-title weui-cells__title">退款说明</div>
        <section data-od-id="voucher-refund-section-3" class="flow-section weui-cells weui-cells_form">
          <div class="weui-cell form-field">
            <label class="flow-label" for="refundReason"><strong>退款原因</strong><span><span id="refundReasonCount">0</span>/500</span></label>
            <div class="weui-cell__bd"><textarea class="weui-textarea form-textarea" id="refundReason" name="refund_reason" placeholder="请说明退款原因（至少 10 字）" rows="5" required data-counter-target="refundReasonCount" data-counter-max="500" data-counter-cap aria-describedby="refundReasonError voucherRefundFallbackTip"></textarea></div>
            <div class="field-error" id="refundReasonError"></div>
          </div>
        </section>
        <div class="flow-actions weui-btn-area">
          <button type="submit" id="submitBtn" class="weui-btn weui-btn_default" aria-busy="false" aria-disabled="false" data-loading-label="正在提交退款申请…">确认提交退款申请</button>
        </div>
      </form>
      <?php else: ?>
      <div class="weui-cells__tips weui-cells__tips_warn voucher-refund-alert">
        <?php if ($refundUnavailableMessage !== ''): ?>
          <?= View::e($refundUnavailableMessage) ?>。请返回订单核对状态，或联系客服。
        <?php elseif ($refundBlocked): ?>
          已有退款单正在处理或等待人工核对，请勿重复提交。
        <?php elseif (($voucher['status'] ?? '') !== 'pending'): ?>
          当前状态是<?= View::e($voucherStatusText) ?>，只有待使用凭证支持自助退款。其它情况请联系客服。
        <?php else: ?>
          当前暂时无法提交，请刷新后重试。
        <?php endif; ?>
      </div>
      <?php endif; ?>
    <?php endif; ?>

    <div class="flow-cells-title weui-cells__title">最近 10 条退款记录</div>
    <?php if (empty($myRequests)): ?>
      <section class="flow-card flow-card--center weui-msg voucher-empty-card">
        <div class="weui-msg__text-area">
          <h2 class="flow-card-title weui-msg__title">暂无退款记录</h2>
        </div>
      </section>
    <?php else: ?>
      <section data-od-id="voucher-refund-section-4" class="flow-section weui-cells voucher-record-list">
        <?php foreach ($myRequests as $item):
          $rfStatus = (string)($item['status'] ?? '');
          $rfStatusData = $refundStatusDataMap[$rfStatus] ?? 'pending';
        ?>
          <div class="flow-row weui-cell">
            <span class="flow-icon flow-icon--orange" aria-hidden="true">退</span>
            <div class="flow-row-main weui-cell__bd">
              <p>凭证码 <?= View::e(View::displayId((string)$item['voucher_code'])) ?></p>
              <p class="weui-cell__desc"><?= View::e((string)($planNamesMap[(string)($item['plan_type'] ?? '')] ?? '工具包')) ?> · <?= View::e((string)($item['created_at'] ?? '')) ?> · ¥<?= number_format((float)($item['refund_amount'] ?? 0), 2) ?></p>
              <?php if (!empty($item['refund_reason'])): ?>
                <p class="weui-cell__desc">原因：<?= View::e((string)$item['refund_reason']) ?></p>
              <?php endif; ?>
            </div>
            <div class="weui-cell__ft"><span class="flow-status" data-status="<?= View::e($rfStatusData) ?>"><?= View::e($statusTextMap[$rfStatus] ?? $rfStatus) ?></span></div>
          </div>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>

      <div class="flow-actions weui-btn-area">
        <a href="/app/orders?status=pending_use" class="flow-btn-secondary weui-btn weui-btn_default">返回我的订单</a>
      </div>
    </div>
  </div>
</div>
<!-- P3 W3-1（2026-05-03）：inline JS 已移到 assets/js/pages/voucher-refund.js -->

<!-- PV 埋点 -->
<img src="/app/track.php?page=voucher-refund&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">

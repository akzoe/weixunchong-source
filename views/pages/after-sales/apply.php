<?php
$orderNumberText = (string) ($order_number ?? '');
$priceText = number_format((float) ($order['pay_plan'] ?? 0), 2);
$aftersalesStateText = AftersalesState::label($order['aftersales_state'] ?? null);
$formAction = '/app/aftersales?order_number=' . urlencode($orderNumberText);
$formValues = is_array($form_values ?? null) ? $form_values : [];
$selectedIssueTypes = is_array($formValues['issue_types'] ?? null) ? $formValues['issue_types'] : [];
$selectedRequestType = (string) ($formValues['request_type'] ?? '');
$contactPhoneValue = (string) ($formValues['phone'] ?? '');
$descriptionValue = (string) ($formValues['description'] ?? '');
$requestAmountValue = (string) ($formValues['request_amount'] ?? '');
$fieldErrors = is_array($field_errors ?? null) ? $field_errors : [];
$summaryMessages = array_values(array_unique(array_filter(array_merge(
    [isset($error_message) ? (string) $error_message : ''],
    array_values($fieldErrors)
))));
?>

<div class="flow-page visual-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/order?n=' . urlencode($orderNumberText),
      'backLabel' => '订单', 'backAriaLabel' => '返回订单详情',
      'title' => '申请退款或人工处理',
      'rightHtml' => '<a class="f-black" href="/app/user">客服</a>',
      'rightAriaHidden' => false,
    ]); ?>

    <div class="flow-content">
      <section data-od-id="after-sales-section-1" class="weui-msg" aria-labelledby="after-sales-purpose-title">
        <div class="weui-msg__text-area">
          <h2 id="after-sales-purpose-title" class="weui-msg__title">说明问题并选择处理方式</h2>
          <p id="aftersalesDetailsStatus" class="weui-msg__desc" role="status" aria-live="polite">请先选择处理方式，再填写说明。申请退款需要审核。选择“尽快与我联系”不会申请退款。</p>
        </div>
      </section>

      <section data-od-id="after-sales-section-2" class="flow-form-preview weui-form-preview">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">订单号</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($orderNumberText) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">支付金额</span><span class="flow-preview-value weui-form-preview__value">¥<?= View::e($priceText) ?></span></div>
          <div class="flow-preview-item weui-form-preview__item"><span class="flow-preview-label weui-form-preview__label">当前状态</span><span class="flow-preview-value weui-form-preview__value"><?= View::e($aftersalesStateText) ?></span></div>
        </div>
      </section>

      <?php if ($summaryMessages !== []): ?>
        <div id="aftersalesErrorSummary" class="weui-cells__tips weui-cells__tips_warn" role="alert" tabindex="-1">
          <ul>
            <?php foreach ($summaryMessages as $summaryMessage): ?>
              <li><?= View::e((string) $summaryMessage) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= View::e($formAction) ?>">
        <?= CsrfProtection::getHiddenField() ?>
        <div class="flow-cells-title weui-cells__title" id="aftersalesIssueTypeTitle">您遇到什么问题（可多选）</div>
        <section data-od-id="after-sales-section-3" class="flow-section form-field weui-cells weui-cells_checkbox<?= isset($fieldErrors['issue_types']) ? ' is-error' : '' ?>" role="group" aria-labelledby="aftersalesIssueTypeTitle">
          <?php foreach (($issueTypes ?? []) as $index => $issue): ?>
          <label class="weui-cell weui-check__label" for="issue-<?= View::e((string)$index) ?>">
            <span class="weui-cell__hd">
              <input class="weui-check" type="checkbox" name="aftersales_issue_type[]" id="issue-<?= View::e((string)$index) ?>" value="<?= View::e($issue) ?>"<?= in_array((string)$issue, $selectedIssueTypes, true) ? ' checked' : '' ?><?= isset($fieldErrors['issue_types']) ? ' aria-invalid="true" aria-describedby="aftersalesIssueTypeError"' : '' ?>>
              <i class="weui-icon-checked" aria-hidden="true"></i>
            </span>
            <span class="weui-cell__bd"><span><?= View::e($issue) ?></span></span>
          </label>
          <?php endforeach; ?>
          <div class="field-error" id="aftersalesIssueTypeError"><?= View::e((string) ($fieldErrors['issue_types'] ?? '')) ?></div>
        </section>

        <div class="flow-cells-title weui-cells__title" id="aftersalesRequestTypeTitle">需要怎么处理</div>
        <section data-od-id="after-sales-section-4" class="flow-card form-field<?= isset($fieldErrors['request_type']) ? ' is-error' : '' ?>">
          <?php echo View::component('radio-group', [
              'name' => 'aftersales_request_type',
              'idPrefix' => 'request',
              'containerId' => 'requestTypeGroup',
              'ariaLabelledby' => 'aftersalesRequestTypeTitle',
              'ariaInvalid' => isset($fieldErrors['request_type']),
              'ariaDescribedby' => 'aftersalesRequestTypeError',
              'options' => $requestTypes ?? [],
              'checked' => $selectedRequestType,
          ]); ?>
          <div class="field-error" id="aftersalesRequestTypeError"><?= View::e((string) ($fieldErrors['request_type'] ?? '')) ?></div>
        </section>

        <div id="aftersalesDetails" aria-labelledby="aftersalesDetailsStatus">
        <noscript><p class="weui-cells__tips flow-note">浏览器未启用脚本，以下申请字段已全部展开；填写并核对后可直接提交。</p></noscript>

        <section data-od-id="after-sales-section-5" class="flow-section weui-cells weui-cells_form" id="partialRefundAmount">
          <div class="weui-cell form-field<?= isset($fieldErrors['request_amount']) ? ' is-error' : '' ?>">
            <div class="weui-cell__hd"><label class="weui-label" for="aftersalesRequestAmount">部分退款金额</label></div>
            <div class="weui-cell__bd"><input class="weui-input form-input" id="aftersalesRequestAmount" type="number" step="0.01" min="0.01" max="<?= View::e((string)($order['pay_plan'] ?? '0')) ?>" name="aftersales_request_amount" value="<?= View::e($requestAmountValue) ?>" placeholder="最多 <?= number_format((float)($order['pay_plan'] ?? 0), 2) ?> 元" aria-invalid="<?= isset($fieldErrors['request_amount']) ? 'true' : 'false' ?>" aria-describedby="aftersalesRequestAmountError"></div>
            <div class="field-error" id="aftersalesRequestAmountError"><?= View::e((string) ($fieldErrors['request_amount'] ?? '')) ?></div>
          </div>
        </section>

        <div class="flow-cells-title weui-cells__title">问题说明</div>
        <section data-od-id="after-sales-section-6" class="flow-section weui-cells weui-cells_form">
          <div class="weui-cell form-field<?= isset($fieldErrors['description']) ? ' is-error' : '' ?>">
            <label class="flow-label" for="aftersalesDescription"><strong>说明</strong></label>
            <div class="weui-cell__bd">
              <textarea class="weui-textarea form-textarea" id="aftersalesDescription" name="aftersales_description" rows="6" data-counter-target="aftersalesDescriptionCountValue" data-counter-max="2000" data-counter-cap placeholder="您遇到了什么问题？希望客服怎么处理？" aria-label="问题说明" aria-invalid="<?= isset($fieldErrors['description']) ? 'true' : 'false' ?>" aria-describedby="aftersalesDescriptionError aftersalesDescriptionCount"><?= View::e($descriptionValue) ?></textarea>
              <div class="field-error" id="aftersalesDescriptionError"><?= View::e((string) ($fieldErrors['description'] ?? '')) ?></div>
              <div class="weui-textarea-counter" id="aftersalesDescriptionCount" aria-live="polite"><span id="aftersalesDescriptionCountValue"><?= mb_strlen($descriptionValue, 'UTF-8') ?></span>/2000</div>
            </div>
          </div>
          <div class="weui-cell form-field<?= isset($fieldErrors['phone']) ? ' is-error' : '' ?>">
            <div class="weui-cell__hd"><label class="weui-label" for="aftersalesContactPhone">联系电话</label></div>
            <div class="weui-cell__bd"><input class="weui-input form-input" id="aftersalesContactPhone" type="tel" maxlength="11" name="aftersales_contact_phone" value="<?= View::e($contactPhoneValue) ?>" placeholder="请输入手机号" aria-invalid="<?= isset($fieldErrors['phone']) ? 'true' : 'false' ?>" aria-describedby="aftersalesContactPhoneError"></div>
            <div class="field-error" id="aftersalesContactPhoneError"><?= View::e((string) ($fieldErrors['phone'] ?? '')) ?></div>
          </div>
        </section>

        <div class="flow-actions weui-btn-area">
          <button id="aftersalesSubmitButton" class="flow-btn weui-btn weui-btn_primary" type="submit" aria-busy="false" aria-disabled="false" aria-describedby="aftersalesSubmitHelp">提交处理申请</button>
        </div>
        <div id="aftersalesSubmitHelp" class="weui-cells__tips flow-note">提交后可在订单详情查看进度，请勿重复提交。</div>
        </div>
      </form>
    </div>
  </div>
</div>
<!-- P3 W3-1（2026-05-03）：inline JS 已移到 assets/js/pages/aftersales-apply.js -->

<!-- PV 埋点 -->
<img src="/app/track.php?page=after-sales-apply&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">

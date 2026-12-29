<div class="flow-page visual-page voucher-page voucher-claim-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', ['title' => '确认绑定']); ?>

    <div class="flow-content">
      <section class="weui-msg voucher-hero" aria-labelledby="voucher-claim-purpose-title">
        <div class="weui-msg__icon-area"><i class="weui-icon-info weui-icon_msg" aria-hidden="true"></i></div>
        <div class="weui-msg__text-area">
          <h2 id="voucher-claim-purpose-title" class="weui-msg__title">确认绑定到当前微信</h2>
          <p class="weui-msg__desc">绑定后可在此微信查看订单和申请退款。</p>
        </div>
      </section>

      <section class="flow-form-preview weui-form-preview">
        <div class="weui-form-preview__bd">
          <div class="flow-preview-item weui-form-preview__item">
            <span class="flow-preview-label weui-form-preview__label">凭证码</span>
            <span class="flow-preview-value weui-form-preview__value"><?php echo htmlspecialchars((string) ($voucherCode ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
          </div>
        </div>
      </section>

      <div class="weui-cells__tips">绑定后，您要用这个微信账号使用凭证、申请退款和查看订单。请先确认账号。</div>

      <form id="voucherClaimForm" method="post" action="/app/voucher/claim" class="flow-actions weui-btn-area">
        <?php echo CsrfProtection::getHiddenField(); ?>
        <input type="hidden" name="code" value="<?php echo htmlspecialchars((string) ($voucherCode ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="token" value="<?php echo htmlspecialchars((string) ($claimToken ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
        <button id="submitBtn" class="flow-btn weui-btn weui-btn_primary" type="submit" aria-disabled="false" aria-busy="false" data-loading-label="正在绑定到当前微信…">绑定到当前微信</button>
        <a href="/app/" class="flow-btn-secondary weui-btn weui-btn_default">返回首页</a>
      </form>
    </div>
  </div>
</div>

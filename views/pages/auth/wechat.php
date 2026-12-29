<?php
$agreementUrl = '/app/public/legal/agreement.html';
$privacyUrl = '/app/public/legal/privacy.html';
$valueAddedServiceUrl = '/app/public/legal/value-added-service-agreement.html';
$loginReturnUrl = (string) ($loginReturnUrl ?? '');
?>

<div class="flow-page visual-page login-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
      'title' => '微信登录',
    ]); ?>

    <div class="flow-content">
      <section data-od-id="login-section-1" class="weui-msg login-task" aria-labelledby="login-purpose-title">
        <div class="weui-msg__icon-area">
          <img class="login-brand-logo" src="/app/assets/img/logo.png" alt="" width="72" height="72">
        </div>
        <div class="weui-msg__text-area">
          <h2 id="login-purpose-title" class="weui-msg__title">登录后继续</h2>
          <p class="weui-msg__desc">用微信登录后，您可以查看订单和寻宠素材。</p>
        </div>
        <div class="weui-msg__opr-area">
          <form id="wechatLoginForm" method="get" action="/app/login/start">
            <?php if ($loginReturnUrl !== ''): ?><input type="hidden" name="return" value="<?= View::e($loginReturnUrl) ?>"><?php endif; ?>
            <section data-od-id="login-section-2" class="agreement-field login-agreement" aria-labelledby="login-agreement-title">
              <h2 id="login-agreement-title" class="is-visually-hidden">登录协议</h2>
              <div class="weui-agree">
                <label for="weuiAgree">
                  <input type="checkbox" id="weuiAgree" name="agreement" value="1" required class="weui-agree__checkbox" aria-describedby="weuiAgreeText weuiAgreeError" aria-invalid="false">
                  <i class="weui-icon-radio agreement-radio" aria-hidden="true"></i>
                  <span class="weui-agree__text">我已阅读并同意</span>
                </label>
                <span class="weui-agree__text" id="weuiAgreeText"><a href="<?= View::e($agreementUrl) ?>">《用户服务协议》</a>、<a href="<?= View::e($privacyUrl) ?>">《隐私政策》</a>与<a href="<?= View::e($valueAddedServiceUrl) ?>">《寻+服务协议》</a>，尤其是争议解决条款。</span>
              </div>
              <p id="weuiAgreeError" class="agreement-error" hidden inert aria-hidden="true">请先阅读并同意协议，再登录。</p>
            </section>
            <div class="weui-btn-area">
              <button type="submit" class="weui-btn weui-btn_primary weui-btn_disabled" id="authEnter" aria-disabled="true">微信一键登录</button>
            </div>
          </form>
          <p class="weui-cells__tips login-tip">首次登录时，系统会为您注册微寻宠账号。</p>
        </div>
      </section>
    </div>
  </div>
</div>

<!-- PV 埋点 -->
<img src="/app/track.php?page=auth-wechat&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">

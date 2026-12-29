<?php
// 受 controller 调用：可传入 $pageTitle / $title / $desc / $message 自定义文案；
// 否则回退到默认"只对发布者可见"的文案（默认 403 权限语义）。
$pageTitleText = (string) ($pageTitle ?? '无法访问 - 微寻宠');
$titleText = (string) ($title ?? '这条信息只对发布者可见');
$descText = (string) ($desc ?? '如果是您发布的，请用发布时的微信账号登录。');
$messageText = trim((string) ($message ?? ''));
$primaryActionUrlText = (string) ($primaryActionUrl ?? '/app/orders');
$primaryActionLabelText = (string) ($primaryActionLabel ?? '查看我的订单');
$secondaryActionUrlText = (string) ($secondaryActionUrl ?? '/app/');
$secondaryActionLabelText = (string) ($secondaryActionLabel ?? '返回首页');

$documentTitle = $pageTitleText;
$documentDescription = $descText;
$documentTrackPage = 'error-403';
ob_start();
?>
      <section data-od-id="error-403-section-1" class="flow-card weui-msg">
        <div class="flow-header weui-msg__text-area">
          <p class="error-code weui-msg__icon-area" aria-hidden="true">403</p>
          <h1 class="flow-headline"><?= View::e($titleText) ?></h1>
          <p class="flow-desc"><?= View::e($descText) ?></p>
          <?php if ($messageText !== ''): ?>
          <p class="flow-note"><?= View::e($messageText) ?></p>
          <?php endif; ?>
        </div>
        <div class="flow-actions weui-msg__opr-area">
          <a href="<?= View::e($primaryActionUrlText) ?>" class="flow-btn weui-btn weui-btn_primary"><?= View::e($primaryActionLabelText) ?></a>
          <?php if ($secondaryActionUrlText !== ''): ?>
          <a href="<?= View::e($secondaryActionUrlText) ?>" class="flow-btn-secondary weui-btn weui-btn_default"><?= View::e($secondaryActionLabelText) ?></a>
          <?php endif; ?>
        </div>
      </section>
<?php
$documentContent = (string) ob_get_clean();
require __DIR__ . '/_document.php';

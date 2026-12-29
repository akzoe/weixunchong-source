<?php
// 受 controller 调用：可传入 $title / $desc / $trackPage / $showOrderAction 自定义；
// 否则回退到默认"链接失效/地址有误"文案（默认 404 链接语义）。
$titleText = (string) ($title ?? '找不到这个页面');
$descText = (string) ($desc ?? '链接可能已失效或地址有误。');
$trackPageText = (string) ($trackPage ?? 'error-404');
$showOrderAction = (bool) ($showOrderAction ?? true);
$noteText = (string) ($note ?? '请检查链接是否完整，或返回首页。');
$primaryActionUrlText = (string) ($primaryActionUrl ?? '/app/');
$primaryActionLabelText = (string) ($primaryActionLabel ?? '返回首页');
$secondaryActionUrlText = (string) ($secondaryActionUrl ?? ($showOrderAction ? '/app/orders' : ''));
$secondaryActionLabelText = (string) ($secondaryActionLabel ?? '查看我的订单');
$errorCodeText = (string) ($errorCode ?? '404');
if (preg_match('/^[45]\d{2}$/', $errorCodeText) !== 1) {
    $errorCodeText = '404';
}

$documentTitle = $titleText . ' - 微寻宠';
$documentDescription = $descText;
$documentTrackPage = $trackPageText;
ob_start();
?>
      <section data-od-id="error-404-section-1" class="flow-card weui-msg">
        <div class="flow-header weui-msg__text-area">
          <p class="error-code weui-msg__icon-area" aria-hidden="true"><?= View::e($errorCodeText) ?></p>
          <h1 class="flow-headline"><?= View::e($titleText) ?></h1>
          <p class="flow-desc"><?= View::e($descText) ?></p>
          <p class="flow-note"><?= View::e($noteText) ?></p>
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

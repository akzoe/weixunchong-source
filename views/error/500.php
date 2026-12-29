<?php
// index.php fatal handler / controller 直接 require：可传入 $title / $desc 自定义；
// 否则回退到默认"稍后重试"文案（默认 500 临时故障语义）。不输出任何堆栈/异常细节。
$titleText = (string) ($title ?? '暂时无法处理请求');
$recovery = is_array($serverErrorRecovery ?? null)
    ? $serverErrorRecovery
    : ['retry' => false, 'url' => '/app/', 'label' => '返回首页，重新进入', 'hint' => '无法确认刚才提交到了哪一步。'];
$isSafeRetryMethod = !empty($recovery['retry']);
$descText = (string) ($desc ?? ($isSafeRetryMethod
    ? '暂时无法打开页面，请稍后刷新。'
    : '暂时无法确认提交结果。请先查看处理进度。'));
$recoveryUrl = (string) ($recovery['url'] ?? '/app/');
$recoveryLabel = (string) ($recovery['label'] ?? '返回首页，重新进入');
$recoveryHint = (string) ($recovery['hint'] ?? '无法确认刚才提交到了哪一步。');

$documentTitle = $titleText . ' - 微寻宠';
$documentDescription = $descText;
$documentTrackPage = 'error-500';
ob_start();
?>
      <section data-od-id="error-500-section-1" class="flow-card weui-msg">
        <div class="flow-header weui-msg__text-area">
          <p class="error-code weui-msg__icon-area" aria-hidden="true"><?= ($errorCode ?? '') === '503' ? '503' : '500' ?></p>
          <h1 class="flow-headline"><?= View::e($titleText) ?></h1>
          <p class="flow-desc"><?= View::e($descText) ?></p>
          <?php if ($isSafeRetryMethod): ?>
          <p class="flow-note"><?= View::e($recoveryHint) ?></p>
          <?php else: ?>
          <p class="flow-note">为避免重复提交，不会自动重试。刚才填写的内容可能无法恢复。<?= View::e($recoveryHint) ?></p>
          <?php endif; ?>
        </div>
        <div class="flow-actions weui-msg__opr-area">
          <?php if ($isSafeRetryMethod): ?>
          <a href="<?= View::e($recoveryUrl) ?>" class="flow-btn weui-btn weui-btn_primary"><?= View::e($recoveryLabel) ?></a>
          <a href="/app/" class="flow-btn-secondary weui-btn weui-btn_default">返回首页</a>
          <?php else: ?>
          <a href="<?= View::e($recoveryUrl) ?>" class="flow-btn weui-btn weui-btn_primary"><?= View::e($recoveryLabel) ?></a>
          <?php endif; ?>
        </div>
      </section>
<?php
$documentContent = (string) ob_get_clean();
require __DIR__ . '/_document.php';

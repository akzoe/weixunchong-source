<?php
/** @var array<string,mixed> $projection */
?>
<div class="flow-page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'title' => '', 'titleTag' => 'p', 'titleAriaHidden' => true, 'titleClass' => '',
    ]); ?>
    <div class="flow-content" aria-labelledby="recovered-title">
    <?php echo View::component('result-card', [
      'card' => true,
      'icon' => 'success',
      'headingTag' => 'h1',
      'titleId' => 'recovered-title',
      'title' => '已找回',
      'desc' => '主人已将' . (string) ($projection['pet_name'] ?: '这只宠物') . '标为“已找回”。谢谢您的帮助。',
      'bodyHtml' => '<p class="weui-msg__desc">照片和联系方式已不再公开。</p>',
      'attrs' => ' aria-labelledby="recovered-title"',
    ]); ?>
    </div>
  </div>
</div>

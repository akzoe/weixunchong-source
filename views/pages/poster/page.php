<?php
/**
 * 寻宠专页 · /page/{order}.html
 *
 * 设计意图：分享转发 + SEO 收录。容器走 base layout（含 og/canonical/description）。
 *
 * 期望变量：
 *   $orderNumber  string
 *   $species      string  '猫咪' / '狗狗' / '宠物'
 *   $petName      string
 *   $petType      string
 *   $petSex       string
 *   $petSize      string
 *   $furColor     string
 *   $lostTime     string
 *   $lostArea     string
 *   $lostLocation string
 *   $contactPhone string
 *   $description  string  AI 润色版或用户原文
 *   $photos       array
 *   $primaryPhoto string  站点相对或绝对 URL
 *   $district     string
 *   $shareTitle   string
 *   $shareUrl     string  当前请求主机上的 /page/{order}.html
 */

$extraPhotos = count($photos) > 1 ? array_slice($photos, 1, 4) : [];
$lostPlaceText = trim($lostArea . ' ' . $lostLocation);
$shareUrl = (string) ($shareUrl ?? '');
$shareUrlHtml = View::e($shareUrl);
$shareUrlHtml = str_replace(['/', '.', '-'], ['/<wbr>', '.<wbr>', '-<wbr>'], $shareUrlHtml);
$featureParts = array_filter([$petType, $petSex, $petSize, $furColor], static function ($value): bool {
    return trim((string)$value) !== '';
});
$featureText = implode(' · ', $featureParts);
?>
<div class="flow-page visual-page poster-public poster-page poster-page--detail">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'title' => '寻宠启事', 'titleTag' => 'p',
      'rightHtml' => $contactPhone !== '' ? '<a class="f-black" href="tel:' . View::e($contactPhone) . '" rel="nofollow">拨打</a>' : '',
      'rightAriaHidden' => false,
    ]); ?>

    <section class="flow-content" aria-label="公开寻宠内容">
      <section data-od-id="poster-page-section-1" class="weui-msg" aria-labelledby="poster-page-title">
        <div class="weui-msg__text-area">
          <h1 id="poster-page-title" class="weui-msg__title">急寻 <?= View::e($species) ?> · <?= View::e($petName) ?></h1>
          <p class="weui-msg__desc">走失于 <b><?= View::e($lostPlaceText) ?></b>，请帮忙留意。</p>
        </div>
      </section>

    <?php if ($primaryPhoto !== ''): ?>
    <div class="poster-photo" data-photo-frame>
      <img src="<?= View::e($primaryPhoto) ?>" alt="<?= View::e($petName) ?> 走失照片" loading="eager" data-photo-image>
      <div class="weui-msg__text-area" data-photo-error hidden inert aria-hidden="true">
        <p class="weui-msg__desc" data-photo-error-message>照片加载失败，请重试。</p>
        <button class="weui-btn weui-btn_mini weui-btn_default" type="button" data-photo-retry>重新加载照片</button>
      </div>
    </div>
    <?php else: ?>
    <div class="poster-photo weui-msg__text-area" role="status">
      <p class="weui-msg__desc">本页暂无可用照片，请根据下方特征联系主人核对。</p>
    </div>
    <?php endif; ?>

    <?php if ($extraPhotos !== []): ?>
    <div class="poster-photo-strip">
      <?php foreach ($extraPhotos as $p): ?>
      <div class="poster-photo-strip__item" data-photo-frame>
        <img src="<?= View::e($p) ?>" alt="<?= View::e($petName) ?> 照片" loading="lazy" data-photo-image>
        <div class="weui-msg__text-area" data-photo-error hidden inert aria-hidden="true">
          <p class="weui-msg__desc" data-photo-error-message>照片加载失败，请重试。</p>
          <button class="weui-btn weui-btn_mini weui-btn_default" type="button" data-photo-retry>重试</button>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <p class="weui-cells__tips" role="status">请先核对<?= $primaryPhoto !== '' ? '照片' : '下方特征' ?>和走失地点。<?php if ($contactPhone !== ''): ?>确认后，请拨打下方电话联系主人。<?php endif; ?></p>

    <?php /* 5 秒可读（2026-07-03）：电话主 CTA 从留言后上移到照片区之后——首屏即答"找谁/在哪丢/怎么联系"，sticky topbar 的「拨打」全程兜底。 */ ?>
    <?php if ($contactPhone !== ''): ?>
    <div class="poster-cta">
      <a class="poster-cta__call weui-btn weui-btn_primary" href="tel:<?= View::e($contactPhone) ?>" rel="nofollow">
        看到请联系：<?= View::e($contactPhone) ?>
      </a>
    </div>
    <?php endif; ?>

    <div data-od-id="poster-page-section-2" class="poster-info weui-panel" aria-labelledby="poster-timeline-title">
      <div class="weui-panel__hd"><h2 id="poster-timeline-title">走失时间线</h2></div>
      <div class="weui-panel__bd">
        <div class="weui-media-box weui-media-box_text">
          <h3 class="weui-media-box__title"><?= View::e($lostTime) ?></h3>
          <p class="weui-media-box__desc">最后出现在 <?= View::e($lostPlaceText) ?></p>
        </div>
        <div class="weui-media-box weui-media-box_text">
          <h3 class="weui-media-box__title">明显特征</h3>
          <p class="weui-media-box__desc"><?= $featureText !== '' ? View::e($featureText) : '可先根据照片和地点核对' ?></p>
        </div>
      </div>
    </div>

    <?php if ($description !== ''): ?>
    <div data-od-id="poster-page-section-3" class="poster-section weui-panel">
      <div class="poster-section__title">主人留言</div>
      <p class="poster-section__body"><?= nl2br(View::e($description)) ?></p>
    </div>
    <?php endif; ?>

    <div data-od-id="poster-page-section-4" class="poster-share weui-panel">
      <button class="weui-btn weui-btn_default" type="button" data-poster-share data-share-title="<?= View::e($shareTitle) ?>" data-share-url="<?= View::e($shareUrl) ?>" aria-describedby="posterShareStatus">分享寻宠页面</button>
      <a class="poster-share__url flow-preview-value" href="<?= View::e($shareUrl) ?>"><?= View::trustedHtml($shareUrlHtml) ?></a>
      <p class="weui-msg__desc" id="posterShareStatus" role="status" aria-live="polite" aria-atomic="true" hidden></p>
    </div>

    </section>
  </div>
</div>

<!-- PV 埋点 -->
<img src="/app/track.php?page=poster-page&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">

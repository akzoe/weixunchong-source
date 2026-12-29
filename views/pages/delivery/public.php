<?php
/** @var array<string, mixed> $projection */
$photos = is_array($projection['photos'] ?? null) ? $projection['photos'] : [];
$photos = array_values(array_filter($photos, 'is_string'));
$speciesCode = strtoupper(trim((string) ($projection['species'] ?? '')));
$speciesLabel = $speciesCode === 'DOG' ? '狗狗' : ($speciesCode === 'CAT' ? '猫咪' : '宠物');
$petName = trim((string) ($projection['pet_name'] ?? ''));
$heading = $petName !== '' ? $petName : ('走失' . $speciesLabel);
$kicker = '寻找走失' . $speciesLabel;
$featureParts = array_filter([
    trim((string) ($projection['color'] ?? '')),
    trim((string) ($projection['gender'] ?? '')),
    trim((string) ($projection['size'] ?? '')),
    trim((string) ($projection['breed'] ?? '')),
]);
$featureText = implode(' · ', $featureParts);
$region = trim((string) ($projection['region'] ?? ''));
$lostDate = trim((string) ($projection['lost_date'] ?? ''));
$lostDateDisplay = $lostDate;
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $lostDate, $dateParts) === 1) {
    $lostDateDisplay = ((int) $dateParts[1]) . '年' . ((int) $dateParts[2]) . '月' . ((int) $dateParts[3]) . '日';
}
$description = trim((string) ($projection['description'] ?? ''));
$contactName = trim((string) ($projection['contact_name'] ?? ''));
$contactPhone = trim((string) ($projection['contact_phone'] ?? ''));
$callLabel = $contactName !== '' ? ('联系' . $contactName) : '联系主人';
$placeHtml = '';
if ($lostDateDisplay !== '') {
    $placeHtml .= View::e($lostDateDisplay);
}
if ($region !== '') {
    $placeHtml .= ($placeHtml !== '' ? ' · ' : '') . '<span class="is-visually-hidden">走失地区</span>' . View::e($region);
}
?>
<div class="flow-page visual-page public-notice">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'title' => '寻宠启事', 'titleTag' => 'p', 'titleAriaHidden' => true, 'titleClass' => '',
    ]); ?>
    <?php if ($photos): ?>
    <?php if (count($photos) > 1): ?>
    <p class="weui-cells__tips" id="photo-hint">共 <?php echo View::e((string) count($photos)); ?> 张照片，左右滑动查看</p>
    <div class="public-photos" role="region" aria-labelledby="photo-hint" tabindex="0">
    <?php endif; ?>
    <?php foreach ($photos as $index => $photoUrl): ?>
    <div class="poster-photo" data-photo-frame>
      <img src="<?php echo View::e($photoUrl); ?>" alt="<?php echo View::e($heading . '的照片 ' . ($index + 1)); ?>" width="390" height="390" loading="<?php echo View::e($index === 0 ? 'eager' : 'lazy'); ?>" data-photo-image>
      <div class="weui-msg__text-area" data-photo-error hidden inert aria-hidden="true">
        <p class="weui-msg__desc" data-photo-error-message>照片加载失败，请重试。</p>
        <button class="weui-btn weui-btn_mini weui-btn_default" type="button" data-photo-retry>重新加载照片</button>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if (count($photos) > 1): ?></div><?php endif; ?>
    <?php else: ?>
    <div class="poster-photo weui-msg__text-area" role="status">
      <p class="weui-msg__desc">本页暂未提供照片，仍可根据下方特征协助寻找。</p>
    </div>
    <?php endif; ?>
    <section class="flow-content" aria-labelledby="public-delivery-title">
      <p class="flow-note"><?php echo View::e($kicker); ?></p>
      <h1 id="public-delivery-title" class="flow-headline"><?php echo View::e($heading); ?></h1>
      <?php if ($featureText !== ''): ?>
      <p class="flow-note"><?php echo View::e($featureText); ?></p>
      <?php endif; ?>
      <?php if ($placeHtml !== ''): ?>
      <p class="flow-note"><?php echo View::trustedHtml($placeHtml); ?></p>
      <?php endif; ?>
      <?php if ($description !== ''): ?>
      <p class="flow-desc"><?php echo nl2br(View::e($description), false); ?></p>
      <?php endif; ?>
      <?php if ($contactPhone !== ''): ?>
      <p class="weui-btn-area">
        <a class="weui-btn weui-btn_primary" href="tel:<?php echo View::e($contactPhone); ?>" rel="nofollow"><?php echo View::e($callLabel); ?></a>
      </p>
      <?php else: ?>
      <p class="flow-note">主人暂未公开联系方式。</p>
      <?php endif; ?>
      <h2 class="weui-cells__title">提供线索</h2>
      <p class="weui-cells__tips">您提交的线索和选填的手机号会发给宠物主人，不会公开。若线索被举报，处理举报的管理员也能查看这些信息。</p>
      <?php if (!empty($clueRetry)): ?>
      <p class="weui-cells__tips" id="clue-retry" role="alert" tabindex="-1">暂时无法确认提交结果，请稍后重试。如有验证题，请检查答案。</p>
      <?php elseif (!empty($clueReceived)): ?>
      <p class="weui-cells__tips" id="clue-received" role="status" tabindex="-1">感谢您提供线索。请勿重复提交。</p>
      <?php endif; ?>
      <form class="weui-cells weui-cells_form" method="post" action="/app/delivery/public/<?php echo View::e((string) ($publicId ?? '')); ?>/clue">
        <input type="hidden" name="csrf_token" value="<?php echo View::e(CsrfProtection::getToken()); ?>">
        <div class="is-visually-hidden" hidden inert aria-hidden="true">
          <label>公司<input name="company" tabindex="-1" autocomplete="off" aria-hidden="true"></label>
        </div>
        <div class="weui-cell">
          <div class="weui-cell__hd"><label class="weui-label" for="clue-body">线索</label></div>
          <div class="weui-cell__bd"><textarea id="clue-body" class="weui-textarea" name="clue_body" rows="3" minlength="2" maxlength="500" required placeholder="至少写两个字，例如看到它的地点和特征"></textarea></div>
        </div>
        <div class="weui-cell">
          <div class="weui-cell__hd"><label class="weui-label" for="clue-seen">看到它的日期</label></div>
          <div class="weui-cell__bd"><input id="clue-seen" class="weui-input" type="date" name="clue_seen" max="<?php echo View::e(date('Y-m-d')); ?>"></div>
        </div>
        <div class="weui-cell">
          <div class="weui-cell__hd"><label class="weui-label" for="clue-contact">手机号（选填）</label></div>
          <div class="weui-cell__bd"><input id="clue-contact" class="weui-input" type="tel" name="clue_contact" maxlength="11" inputmode="numeric" placeholder="选填"></div>
        </div>
        <?php if (!empty($clueChallenge['prompt'])): ?>
        <div class="weui-cell">
          <div class="weui-cell__hd"><label class="weui-label" for="clue-sum"><?php echo View::e((string) $clueChallenge['prompt']); ?></label></div>
          <div class="weui-cell__bd"><input id="clue-sum" class="weui-input" name="clue_sum" inputmode="numeric" required></div>
        </div>
        <?php endif; ?>
        <div class="weui-btn-area">
          <button class="weui-btn weui-btn_default" type="submit">提交线索</button>
        </div>
      </form>
    </section>
  </div>
</div>

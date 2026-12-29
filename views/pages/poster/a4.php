<?php
/**
 * A4 print poster for /haibao/a4/{order}.
 *
 * This view is intentionally self-contained so print CSS is available before
 * the browser lays out the physical A4 page. PosterController supplies only
 * the sanitized public projection prepared for the other poster views.
 */
$managedArtifact = !empty($managedArtifact);
$shareTitle = '急寻' . ($species ?? '宠物') . ' · ' . ($petName ?? '');
$lostTs = strtotime((string)($lostTime ?? ''));
$lostDateText = $lostTs > 0 ? date('Y 年 m 月 d 日', $lostTs) : '日期待确认';
$publicPageUrl = (string) ($publicPageUrl ?? '');
$extraPhotos = array_slice($photos, 1, $managedArtifact ? 8 : 5);
$stripCols = count($extraPhotos);
$remainingCount = max(0, count($photos) - 1 - $stripCols);
$lostPlaceText = trim($lostArea . ' ' . $lostLocation);
$descriptionSource = (string)($description ?? '');
$normalizedDescription = preg_replace('/\s+/u', ' ', trim($descriptionSource));
$descriptionPrintText = is_string($normalizedDescription) ? $normalizedDescription : $descriptionSource;
$denseTextLength = mb_strlen((string)$petName)
    + mb_strlen((string)$district)
    + mb_strlen($lostPlaceText)
    + mb_strlen($descriptionPrintText)
    + mb_strlen((string)$petType)
    + mb_strlen((string)$furColor);
$isDensePoster = $denseTextLength > 220
    || mb_strlen((string)$petName) > 24
    || mb_strlen((string)$district) > 40
    || mb_strlen($lostPlaceText) > 100
    || mb_strlen($descriptionPrintText) > 120
    || mb_strlen((string)$petType) > 24
    || mb_strlen((string)$furColor) > 24;
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title><?= View::e($shareTitle) ?> - A4 打印海报</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<?php if ($managedArtifact): foreach ($artifactCssUris as $cssUri): ?>
<link rel="stylesheet" href="<?= View::assetUri($cssUri) ?>">
<?php endforeach; else: ?>
<link rel="stylesheet" href="/app/assets/weui/css/weui.css">
<link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
<link rel="stylesheet" href="/app/assets/css/common.css?v=<?= View::e(View::assetVersion('css/common.css')) ?>">
<?php endif; ?>
<style>
/* @intentional-inline: this public share and print target needs physical-page CSS at first paint. */
:root {
    --poster-ink: #1f2329;
    --poster-paper: #fff;
    --poster-stage: #f2f3f5;
    --poster-accent: #c7362f;
    --poster-accent-soft: #fff1f0;
    --poster-muted: #60656f;
    --poster-line: #d8dbe0;
    --poster-surface: #f7f8fa;
    --poster-font: -apple-system, BlinkMacSystemFont, "PingFang SC", "Microsoft YaHei", sans-serif;
}
@page { size: A4 portrait; margin: 10mm; }
* { box-sizing: border-box; letter-spacing: 0; }
.is-tracking-pixel { display: none; }
html, body {
    margin: 0;
    padding: 0;
    background: var(--poster-stage);
    color: var(--poster-ink);
    font-family: var(--poster-font);
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
}
.a4-sheet, .a4-sheet * {
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}
.a4-toolbar {
    position: sticky;
    top: 0;
    z-index: 10;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 10px 14px;
    background: var(--poster-paper);
    border-bottom: 1px solid var(--poster-line);
}
.a4-toolbar__actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 8px;
}
.a4-toolbar .weui-btn {
    width: auto;
    min-width: 132px;
    min-height: 44px;
    margin: 0;
    padding: 10px 16px;
    border-radius: 4px;
    font-size: 15px;
    line-height: 22px;
}
.a4-toolbar .weui-btn_default {
    color: var(--poster-ink);
    background: var(--poster-paper);
    border: 1px solid var(--poster-line);
}
.a4-toolbar .weui-btn_primary {
    color: #fff;
    background: var(--poster-accent);
}
.a4-toolbar .weui-btn:focus-visible {
    outline: 3px solid #1a73e8;
    outline-offset: 2px;
}
.a4-sheet a:focus-visible, .a4-sheet button:focus-visible {
    outline: 3px solid #1a73e8;
    outline-offset: 2px;
}
.a4-sheet {
    width: 210mm;
    min-height: 297mm;
    margin: 16px auto;
    padding: 10mm;
    overflow: hidden;
    background: var(--poster-paper);
    border: 1px solid var(--poster-line);
}
.a4-banner {
    margin-bottom: 4mm;
    padding: 0 0 3.5mm;
    border-bottom: 1.2mm solid var(--poster-accent);
}
.a4-banner__kicker {
    margin: 0 0 2mm;
    color: var(--poster-accent);
    font-size: 11pt;
    font-weight: 700;
}
.a4-banner__urgent {
    margin: 0;
    color: var(--poster-ink);
    font-size: 38pt;
    font-weight: 800;
    line-height: 1.08;
    overflow-wrap: anywhere;
}
.a4-banner__urgent em {
    color: var(--poster-accent);
    font-style: normal;
}
.a4-banner__title {
    margin: 2mm 0 0;
    color: var(--poster-muted);
    font-size: 15pt;
    font-weight: 600;
    line-height: 1.3;
    overflow-wrap: anywhere;
}
.a4-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.55fr) minmax(64mm, .9fr);
    gap: 5mm;
    height: 150mm;
    margin-bottom: 4mm;
}
.a4-photo-stack {
    display: flex;
    min-width: 0;
    height: 100%;
    flex-direction: column;
    gap: 2.5mm;
}
.a4-photo {
    display: flex;
    min-height: 0;
    flex: 1;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    background: var(--poster-surface);
    border: .4mm solid var(--poster-line);
}
.a4-photo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
}
.a4-photo__placeholder {
    color: var(--poster-muted);
    font-size: 12pt;
}
.a4-photo-error {
    padding: 5mm;
    color: var(--poster-ink);
    font-size: 11pt;
    line-height: 1.5;
    text-align: center;
}
.a4-photo-error[hidden] { display: none; }
.a4-photo-error button {
    min-height: 44px;
    margin-top: 3mm;
    padding: 2mm 5mm;
    color: var(--poster-ink);
    background: var(--poster-paper);
    border: .3mm solid var(--poster-ink);
    border-radius: 4px;
    font: inherit;
}
.a4-photo-strip {
    display: grid;
    flex: 0 0 auto;
    grid-template-columns: repeat(var(--strip-cols), minmax(0, 1fr));
    gap: 1.5mm;
}
.a4-photo-strip__item {
    position: relative;
    overflow: hidden;
    aspect-ratio: 3 / 2;
    background: var(--poster-surface);
    border: .3mm solid var(--poster-line);
}
.a4-photo-strip__item img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
}
.a4-photo-strip__item .a4-photo-error {
    padding: 2mm;
    font-size: 7.5pt;
    line-height: 1.3;
}
.a4-photo-strip__item .a4-photo-error p { margin: 0; }
.a4-photo-strip__item .a4-photo-error button {
    min-height: 32px;
    margin-top: 1mm;
    padding: 1mm 2mm;
    font-size: 7pt;
}
.a4-photo-strip__more {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    background: rgba(31, 35, 41, .78);
    font-size: 18pt;
    font-weight: 800;
}
.a4-priority__contact {
    display: grid;
    min-width: 0;
    height: 100%;
    grid-template-rows: auto auto minmax(0, 1fr);
    gap: 3mm;
}
.a4-where, .a4-cta, .a4-qr {
    border-radius: 4px;
}
.a4-where {
    padding: 4mm;
    color: var(--poster-ink);
    background: var(--poster-surface);
    border-left: 1.2mm solid var(--poster-accent);
}
.a4-where__body {
    display: flex;
    min-width: 0;
    flex-direction: column;
    gap: 1mm;
}
.a4-where__label {
    margin: 0;
    color: var(--poster-accent);
    font-size: 10pt;
    font-weight: 700;
}
.a4-where__value {
    color: var(--poster-ink);
    font-size: 18pt;
    font-weight: 800;
    line-height: 1.25;
    overflow-wrap: anywhere;
}
.a4-cta {
    padding: 4mm;
    color: #fff;
    background: var(--poster-accent);
    text-align: left;
}
.a4-cta__label {
    margin: 0 0 1mm;
    font-size: 9pt;
    font-weight: 700;
}
.a4-cta__phone {
    margin: 0;
    font-size: 34pt;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    line-height: 1.08;
}
.a4-cta__phone a {
    color: #fff;
    text-decoration-thickness: .4mm;
    text-underline-offset: 1mm;
}
.a4-priority__contact .a4-cta__phone {
    font-size: 22pt;
    white-space: nowrap;
}
.a4-priority__contact .a4-cta__phone--unavailable {
    font-size: 12pt;
    line-height: 1.4;
    white-space: normal;
}
.a4-qr {
    display: flex;
    min-height: 0;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2mm;
    margin: 0;
    padding: 3mm;
    background: var(--poster-surface);
    border: .35mm solid var(--poster-line);
}
.a4-qr__code {
    display: flex;
    width: 42mm;
    height: 42mm;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    color: var(--poster-muted);
    border: .2mm solid var(--poster-line);
    font-size: 8pt;
    line-height: 1.4;
    text-align: center;
}
.a4-qr__code canvas {
    display: block;
    width: 100%;
    height: 100%;
}
.a4-qr__caption {
    min-width: 0;
    color: var(--poster-muted);
    font-size: 8.5pt;
    line-height: 1.35;
    text-align: center;
}
.a4-qr__caption strong {
    display: block;
    margin-bottom: 1mm;
    color: var(--poster-ink);
    font-size: 9.5pt;
}
.a4-qr__caption a {
    display: block;
    color: var(--poster-muted);
    overflow-wrap: anywhere;
}
.a4-support {
    margin: 0 0 4mm;
}
.a4-keyinfo {
    padding: 4mm;
    background: var(--poster-paper);
    border: .35mm solid var(--poster-line);
    border-radius: 4px;
}
.a4-keyinfo__title {
    margin: 0 0 2mm;
    color: var(--poster-ink);
    font-size: 11pt;
    font-weight: 800;
}
.a4-keyinfo__list {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 5mm;
}
.a4-keyinfo__row {
    display: grid;
    grid-template-columns: 15mm minmax(0, 1fr);
    gap: 2mm;
    padding: 1.3mm 0;
    border-bottom: .2mm solid var(--poster-line);
    font-size: 9.5pt;
}
.a4-keyinfo__label { color: var(--poster-muted); }
.a4-keyinfo__value {
    min-width: 0;
    color: var(--poster-ink);
    font-weight: 700;
    overflow-wrap: anywhere;
}
.a4-section {
    margin: 0 0 4mm;
    padding: 3.5mm 4mm;
    background: var(--poster-surface);
    border-left: 1.2mm solid var(--poster-accent);
}
.a4-section__title {
    margin: 0 0 1.5mm;
    color: var(--poster-ink);
    font-size: 10pt;
    font-weight: 800;
}
.a4-section__body {
    margin: 0;
    color: var(--poster-ink);
    font-size: 10.5pt;
    line-height: 1.55;
    overflow-wrap: anywhere;
}
.a4-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6mm;
    padding-top: 3mm;
    color: var(--poster-muted);
    border-top: .35mm solid var(--poster-line);
    font-size: 8.5pt;
    line-height: 1.4;
}
.a4-footer__brand {
    color: var(--poster-ink);
    font-weight: 700;
}
@media screen and (max-width: 840px) {
    .a4-sheet {
        width: calc(100vw - 16px);
        min-height: auto;
        margin: 8px auto;
        padding: 14px;
    }
    .a4-banner__urgent { font-size: 38px; }
    .a4-banner__title { font-size: 20px; }
    .a4-grid { height: auto; grid-template-columns: 1fr; }
    .a4-photo-stack, .a4-priority__contact { height: auto; }
    .a4-photo { min-height: auto; flex: none; aspect-ratio: 4 / 3; }
    .a4-priority__contact .a4-cta__phone { font-size: 32px; }
    .a4-keyinfo__list { grid-template-columns: 1fr; }
    .a4-footer { align-items: flex-start; flex-direction: column; }
}
@media print {
    body { background: #fff !important; }
    .a4-toolbar { display: none !important; }
    .a4-sheet {
        display: flex;
        min-height: 277mm !important;
        flex-direction: column;
        width: auto !important;
        margin: 0 !important;
        padding: 6mm !important;
        border: 0 !important;
    }
    .a4-banner, .a4-grid, .a4-photo, .a4-where, .a4-cta, .a4-qr,
    .a4-support, .a4-keyinfo, .a4-section, .a4-footer {
        break-inside: avoid;
        page-break-inside: avoid;
    }
    .a4-banner { margin-bottom: 2.5mm; padding-bottom: 2.5mm; }
    .a4-banner__kicker { margin-bottom: 1mm; font-size: 9pt; }
    .a4-banner__urgent { font-size: 32pt; }
    .a4-banner__title { margin-top: 1mm; font-size: 13pt; }
    .a4-grid { grid-template-columns: minmax(0, 1.6fr) minmax(62mm, .9fr); gap: 4mm; height: 148mm; margin-bottom: 3mm; }
    .a4-photo { height: auto; background: #fff !important; }
    .a4-photo-stack, .a4-priority__contact { gap: 1.5mm; }
    .a4-where { padding: 3mm; }
    .a4-where__value { font-size: 14pt; }
    .a4-cta { padding: 2.5mm; }
    .a4-priority__contact .a4-cta__phone { font-size: 19pt; }
    .a4-priority__contact .a4-cta__phone--unavailable { font-size: 10pt; }
    .a4-qr { gap: 1.5mm; padding: 2.5mm; }
    .a4-qr__code { width: 40mm; height: 40mm; }
    .a4-support { margin-bottom: 2.5mm; }
    .a4-keyinfo { padding: 2.5mm; }
    .a4-keyinfo__title { margin-bottom: 1mm; font-size: 9pt; }
    .a4-keyinfo__row { padding: .7mm 0; font-size: 8.5pt; }
    .a4-section { margin-bottom: 2.5mm; padding: 2mm 3mm; }
    .a4-section__title { margin-bottom: .7mm; font-size: 8.5pt; }
    .a4-section__body { font-size: 9pt; line-height: 1.35; }
    .a4-footer { margin-top: auto; padding-top: 2mm; font-size: 7.5pt; }
    .a4-sheet--dense { padding: 4mm !important; }
    .a4-sheet--dense .a4-banner { margin-bottom: 1.5mm; padding-bottom: 1.5mm; }
    .a4-sheet--dense .a4-banner__kicker { margin-bottom: .5mm; font-size: 7.5pt; }
    .a4-sheet--dense .a4-banner__urgent { font-size: 24pt; }
    .a4-sheet--dense .a4-banner__title { margin-top: .5mm; font-size: 10pt; line-height: 1.2; }
    .a4-sheet--dense .a4-grid { grid-template-columns: minmax(0, 1fr) minmax(62mm, 1fr); gap: 2.5mm; height: 96mm; margin-bottom: 1.5mm; }
    .a4-sheet--dense .a4-photo-stack, .a4-sheet--dense .a4-priority__contact { gap: 1mm; }
    .a4-sheet--dense .a4-photo { height: auto; }
    .a4-sheet--dense .a4-photo-strip { gap: .7mm; }
    .a4-sheet--dense .a4-where { padding: 1.5mm 2mm; }
    .a4-sheet--dense .a4-where__label { font-size: 7pt; }
    .a4-sheet--dense .a4-where__value { font-size: 10.5pt; line-height: 1.2; }
    .a4-sheet--dense .a4-cta { padding: 1.5mm 2mm; }
    .a4-sheet--dense .a4-cta__label { margin-bottom: .5mm; font-size: 7pt; }
    .a4-sheet--dense .a4-priority__contact .a4-cta__phone { font-size: 18pt; }
    .a4-sheet--dense .a4-priority__contact .a4-cta__phone--unavailable { font-size: 8pt; }
    .a4-sheet--dense .a4-qr { gap: 1mm; padding: 1mm; }
    .a4-sheet--dense .a4-qr__code { width: 30mm; height: 30mm; }
    .a4-sheet--dense .a4-qr__caption { font-size: 7pt; line-height: 1.25; }
    .a4-sheet--dense .a4-qr__caption strong { margin-bottom: .5mm; font-size: 8pt; }
    .a4-sheet--dense .a4-support { margin-bottom: 1.5mm; }
    .a4-sheet--dense .a4-keyinfo { padding: 1.5mm 2mm; }
    .a4-sheet--dense .a4-keyinfo__title { margin-bottom: .5mm; font-size: 7.5pt; }
    .a4-sheet--dense .a4-keyinfo__row { grid-template-columns: 11mm minmax(0, 1fr); gap: 1mm; padding: .25mm 0; font-size: 7.5pt; line-height: 1.2; }
    .a4-sheet--dense .a4-section { margin-bottom: 1.5mm; padding: 1.5mm 2mm; }
    .a4-sheet--dense .a4-section__title { margin-bottom: .5mm; font-size: 7pt; }
    .a4-sheet--dense .a4-section__body { font-size: 8.5pt; line-height: 1.25; }
    .a4-sheet--dense .a4-footer { padding-top: 1mm; font-size: 7pt; }
    .a4-photo-error button { display: none; }
}
</style>
</head>
<body>
<?php if (!$managedArtifact): ?>
<nav class="a4-toolbar" aria-label="海报操作">
    <div class="a4-toolbar__actions">
        <a class="weui-btn weui-btn_default" href="/page/<?= View::e($orderNumber) ?>.html" aria-label="返回寻宠页">返回寻宠页</a>
        <button class="weui-btn weui-btn_primary" type="button" id="printPoster">打印或保存 PDF</button>
    </div>
</nav>
<?php endif; ?>

<main class="a4-sheet<?= $isDensePoster ? ' a4-sheet--dense' : '' ?>" data-print-density="<?= $isDensePoster ? 'dense' : 'standard' ?>">
    <header data-od-id="poster-a4-section-1" class="a4-banner">
        <p class="a4-banner__kicker">寻宠启事 · 走失日期 <?= View::e($lostDateText) ?></p>
        <h1 class="a4-banner__urgent">急寻<em><?= View::e($species) ?></em> · <?= View::e($petName) ?></h1>
        <p class="a4-banner__title"><?= View::e($district) ?>走失，请先核对照片特征</p>
    </header>

    <div data-od-id="poster-a4-section-2" class="a4-grid">
        <div class="a4-photo-stack">
            <div class="a4-photo" data-core="photo" data-photo-frame>
                <?php if ($primaryPhoto !== ''): ?>
                <img src="<?= View::assetUri($primaryPhoto) ?>" alt="<?= View::e($petName) ?>的走失照片" data-photo-image>
                <div class="a4-photo-error" data-photo-error hidden inert aria-hidden="true">
                    <p data-photo-error-message>照片加载失败，请重试。</p>
                    <button type="button" data-photo-retry>重新加载照片</button>
                </div>
                <?php else: ?>
                <div class="a4-photo__placeholder" role="img" aria-label="暂未提供<?= View::e($petName) ?>的照片">暂未提供照片</div>
                <?php endif; ?>
            </div>

            <?php if ($stripCols > 0): ?>
            <div class="a4-photo-strip a4-photo-strip--cols" style="--strip-cols: <?= View::e((string)$stripCols) ?>" aria-label="更多辨认照片">
                <?php foreach ($extraPhotos as $i => $p): ?>
                <div class="a4-photo-strip__item" data-photo-frame>
                    <img src="<?= View::assetUri($p) ?>" alt="<?= View::e($petName) ?>的补充照片 <?= (int)$i + 1 ?>" data-photo-image>
                    <div class="a4-photo-error" data-photo-error hidden inert aria-hidden="true">
                        <p data-photo-error-message>补充照片加载失败，请重试。</p>
                        <button type="button" data-photo-retry>重新加载</button>
                    </div>
                    <?php if ($i === count($extraPhotos) - 1 && $remainingCount > 0): ?>
                    <div class="a4-photo-strip__more" aria-label="另有 <?= (int)$remainingCount ?> 张照片">+<?= (int)$remainingCount ?></div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="a4-priority__contact" aria-label="核心联系信息">
            <section data-od-id="poster-a4-section-3" class="a4-where" data-core="location">
                <div class="a4-where__body">
                    <h2 class="a4-where__label">走失地点</h2>
                    <span class="a4-where__value"><?= View::e($lostPlaceText) ?></span>
                </div>
            </section>

            <section data-od-id="poster-a4-section-4" class="a4-cta" data-core="phone" aria-labelledby="a4PhoneLabel">
                <h2 class="a4-cta__label" id="a4PhoneLabel">看到请联系<?= $managedArtifact ? ' · ' . View::e($contactName) : '' ?></h2>
                <?php if ($contactPhone !== ''): ?>
                <p class="a4-cta__phone"><a href="tel:<?= View::e($contactPhone) ?>" rel="nofollow"><?= View::e($contactPhone) ?></a></p>
                <?php else: ?>
                <p class="a4-cta__phone a4-cta__phone--unavailable"><?= $managedArtifact ? '未提供联系电话' : '请扫码查看最新联系方式' ?></p>
                <?php endif; ?>
            </section>

            <?php if (!$managedArtifact): ?>
            <figure class="a4-qr" data-core="qr" aria-labelledby="a4QrCaption">
                <div class="a4-qr__code" id="a4PublicQr" data-qr="<?= View::e($publicPageUrl) ?>">
                    <span data-qr-fallback role="status" aria-live="polite" aria-atomic="true">二维码加载中</span>
                </div>
                <figcaption class="a4-qr__caption" id="a4QrCaption">
                    <strong>扫码核对最新寻宠信息</strong>
                    <a href="<?= View::e($publicPageUrl) ?>">查看公开寻宠页</a>
                </figcaption>
            </figure>
            <?php endif; ?>
        </div>
    </div>

    <section class="a4-support" data-support-info aria-labelledby="a4ProfileTitle">
        <div class="a4-keyinfo">
            <h2 class="a4-keyinfo__title" id="a4ProfileTitle">辨认信息</h2>
            <div class="a4-keyinfo__list">
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">物种</span><span class="a4-keyinfo__value"><?= View::e($species) ?></span></div>
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">名字</span><span class="a4-keyinfo__value"><?= View::e($petName) ?></span></div>
                <?php if ($petType !== ''): ?>
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">品种</span><span class="a4-keyinfo__value"><?= View::e($petType) ?></span></div>
                <?php endif; ?>
                <?php if ($petSex !== ''): ?>
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">性别</span><span class="a4-keyinfo__value"><?= View::e($petSex) ?></span></div>
                <?php endif; ?>
                <?php if ($petSize !== ''): ?>
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">体型</span><span class="a4-keyinfo__value"><?= View::e($petSize) ?></span></div>
                <?php endif; ?>
                <?php if ($furColor !== ''): ?>
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">毛色</span><span class="a4-keyinfo__value"><?= View::e($furColor) ?></span></div>
                <?php endif; ?>
                <div class="a4-keyinfo__row"><span class="a4-keyinfo__label">时间</span><span class="a4-keyinfo__value"><?= View::e($lostTime) ?></span></div>
            </div>
        </div>
    </section>

    <?php if ($descriptionPrintText !== ''): ?>
    <section data-od-id="poster-a4-section-5" class="a4-section" aria-labelledby="a4MessageTitle">
        <h2 class="a4-section__title" id="a4MessageTitle">明显特征与说明</h2>
        <p class="a4-section__body"><?= View::e($descriptionPrintText) ?></p>
    </section>
    <?php endif; ?>

    <footer class="a4-footer">
        <span class="a4-footer__brand"><?= $managedArtifact ? '本物料由用户自行分发，不承诺找回结果' : '请扫码查看最新寻宠信息。' ?></span>
        <span>请勿追赶或惊吓宠物</span>
    </footer>
</main>
<?php if ($managedArtifact): require __DIR__ . '/../../artifacts/render-check.php'; else: ?>
<script src="/app/assets/js/pages/poster-photo-recovery.js"></script>
<script src="/app/assets/weui/js/qrcode.js"></script>
<script src="/app/assets/js/pages/poster-a4.js"></script>
<img src="/app/track.php?page=poster-a4&amp;t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">
<?php endif; ?>
</body>
</html>

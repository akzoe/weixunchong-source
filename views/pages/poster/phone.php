<?php
/**
 * 手机朋友圈海报 · /haibao/phone/{order}
 *
 * 设计气质："Quiet Notice" — 安静而笃定的寻宠通告。
 * 暖白卡纸 + 宠物照片为主角 + 单一朱砂红强调 + 克制留白，
 * 靠"一眼看清是谁、走失多久、打哪个电话"驱动朋友圈转发，而非堆装饰。
 *
 * 设计意图：朋友圈竖图尺寸（流式高度），用户长按截屏 / 长截图保存后转发。
 * 不走 base layout；自包含 inline CSS。
 *
 * 期望变量同 page.php，由 PosterController::prepareData() 提供。
 * 额外用到：$lostDays (int) 走失天数（朱砂红徽章）
 */
$managedArtifact = !empty($managedArtifact);
$shareTitle = '急寻' . ($species ?? '宠物') . ' · ' . ($petName ?? '');
$lostDateDisplay = trim((string)($lostTime ?? '')) ?: '—';
$extraPhotos = array_slice($photos, 1, $managedArtifact ? 8 : 4);
$galleryCols = min(4, count($extraPhotos));
$galleryRemaining = max(0, count($photos) - 1 - count($extraPhotos));
$lostPlaceText = trim($lostArea . ' ' . $lostLocation);
$descriptionPreview = $managedArtifact ? (string) ($description ?? '') : mb_substr((string)($description ?? ''), 0, 180);
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title><?= View::e($shareTitle) ?> - 朋友圈海报</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<style>
/* @intentional-inline: poster page is share-target (long-screenshot for WeChat moments), prioritize first-paint (no extra HTTP for CSS) */
:root{
    --paper:#f6f1e9;            /* 暖白卡纸 */
    --paper-edge:#efe7d8;       /* 卡纸边缘/底色 */
    --ink:#221f1b;             /* 近黑暖墨 */
    --ink-soft:#5f5649;        /* 次要灰墨，满足小字号可读对比 */
    --accent:#bb3b2e;          /* 朱砂红：主强调色 */
    --accent-ink:#fbf4e9;      /* 朱砂上的字 */
    --line:rgba(34,31,27,0.10);
    --img-edge:rgba(0,0,0,0.10);
    --serif:"Songti SC","STSong","SimSun","Noto Serif CJK SC",serif;
    --sans:-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;
    --mono:ui-monospace,"SF Mono","Menlo",monospace;
}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent;}
html,body{
    margin:0;padding:0;
    background:var(--paper-edge);
    font-family:var(--serif);
    color:var(--ink);
    min-height:100vh;
    -webkit-font-smoothing:antialiased;
    -moz-osx-font-smoothing:grayscale;
}

/* 分享提示条 */
.ph-tip{
    display:flex;min-height:44px;align-items:center;justify-content:center;gap:10px;
    background:#221f1b;background:var(--ink);color:#f6f1e9;color:var(--paper);
    padding:4px 12px;text-align:center;
    font-family:var(--sans);
    font-size:12px;line-height:1.6;letter-spacing:0.04em;
}
.ph-tip strong{color:#e7b54e;font-weight:600;}.ph-tip a{display:inline-flex;min-height:44px;align-items:center;color:#f6f1e9;color:var(--paper);font-weight:600;}

/* 卡纸舞台 */
.ph-stage{
    max-width:480px;margin:0 auto;
    padding:0 0 28px;
    background:var(--paper);
    position:relative;
    box-shadow:0 1px 0 rgba(255,255,255,0.5) inset,0 10px 40px -18px rgba(34,31,27,0.5);
}

/* 头部：急寻条 + 寻 [species] 巨标 */
.ph-head{padding:30px 30px 18px;text-align:center;}
.ph-eyebrow{
    display:inline-flex;align-items:center;gap:9px;
    font-family:var(--sans);
    font-size:11px;font-weight:600;letter-spacing:0.42em;
    color:var(--accent);
    margin:0 0 18px;padding-left:0.42em;
}
.ph-eyebrow::before,.ph-eyebrow::after{
    content:"";width:22px;height:1px;background:var(--accent);opacity:0.5;
}
.ph-title{
    font-family:var(--serif);
    font-size:62px;font-weight:900;
    letter-spacing:0.16em;line-height:1;
    margin:0 0 14px;text-indent:0.16em;
    text-wrap:balance;
}
.ph-title em{font-style:normal;color:var(--accent);}
.ph-sub{
    font-family:var(--serif);
    font-size:20px;font-weight:700;letter-spacing:0.06em;
    margin:0;text-wrap:balance;
}
.ph-place{
    font-family:var(--sans);
    font-size:12.5px;color:var(--ink-soft);
    margin:7px 0 0;letter-spacing:0.08em;
}

/* 走失天数徽章 */
.ph-badge{
    display:inline-flex;align-items:baseline;gap:7px;
    margin:18px 0 2px;padding:7px 18px;
    background:var(--accent);color:var(--accent-ink);
    border-radius:999px;
    box-shadow:0 6px 16px -8px rgba(187,59,46,0.7);
}
.ph-badge__text{font-family:var(--sans);font-size:11px;letter-spacing:0.28em;font-weight:500;}
.ph-badge__num{font-family:var(--serif);font-size:21px;font-weight:900;font-variant-numeric:tabular-nums;}
.ph-badge__unit{font-family:var(--sans);font-size:11px;letter-spacing:0.18em;}

/* 主角照片：干净卡框（去掉宝丽来倾斜/纸纹噪点） */
.ph-photo{
    margin:8px 24px 0;
    background:#fffdf9;
    padding:12px 12px 14px;
    border-radius:18px;            /* concentric：内框 6 + padding 12 = 18 */
    box-shadow:0 1px 2px rgba(34,31,27,0.10),0 16px 36px -22px rgba(34,31,27,0.55);
}
.ph-photo__frame{
    width:100%;aspect-ratio:4/5;
    border-radius:6px;overflow:hidden;
    background:var(--paper-edge);
    display:flex;align-items:center;justify-content:center;
    outline:1px solid var(--img-edge);outline-offset:-1px;
}
.ph-photo__frame img{
    width:100%;height:100%;object-fit:cover;display:block;
}
.ph-stage--artifact .ph-photo__frame img,.ph-stage--artifact .ph-gallery__item img{object-fit:contain;}
.ph-photo__ph{font-family:var(--serif);color:var(--ink-soft);font-size:14px;letter-spacing:0.14em;}
.ph-photo-error{padding:16px;text-align:center;font:13px/1.5 var(--sans);color:var(--ink);}
.ph-photo-error[hidden]{display:none;}
.ph-photo-error button{min-height:44px;margin-top:8px;padding:8px 12px;border:1px solid var(--ink);border-radius:4px;background:#fffdf9;color:var(--ink);font:inherit;}
.ph-gallery__item .ph-photo-error{padding:4px;font-size:11px;}
.ph-gallery__item .ph-photo-error button{min-width:44px;min-height:44px;margin-top:3px;padding:4px 6px;}
.ph-photo__cap{
    display:flex;align-items:baseline;justify-content:center;gap:10px;
    margin:12px 2px 0;
}
.ph-photo__name{font-family:var(--serif);font-size:16px;font-weight:800;color:var(--ink);}
.ph-photo__date{font-family:var(--mono);font-size:12px;color:var(--ink-soft);font-variant-numeric:tabular-nums;}

/* 多图缩略 gallery（修复：之前缺 grid-template-columns，会塌成单列） */
.ph-gallery{
    display:grid;
    grid-template-columns:repeat(var(--gallery-cols,4),minmax(0,1fr));
    gap:8px;margin:12px 24px 0;
}
.ph-gallery__item{
    aspect-ratio:1/1;border-radius:8px;overflow:hidden;
    background:var(--paper-edge);position:relative;
    outline:1px solid var(--img-edge);outline-offset:-1px;
}
.ph-gallery__item img{width:100%;height:100%;object-fit:cover;display:block;}
.ph-gallery__more{
    position:absolute;inset:0;
    background:rgba(34,31,27,0.55);color:var(--paper);
    display:flex;align-items:center;justify-content:center;
    font-family:var(--serif);font-size:18px;font-weight:800;font-variant-numeric:tabular-nums;
}

/* 信息列表 */
.ph-info{
    margin:22px 30px 0;padding:4px 0 0;
    font-family:var(--serif);
}
.ph-info__title{
    margin:0 0 6px;color:var(--accent);
    font-family:var(--sans);font-size:11px;font-weight:600;letter-spacing:0;
}
.ph-info__row{display:flex;align-items:baseline;gap:14px;padding:9px 0;}
.ph-info__row + .ph-info__row{border-top:1px solid var(--line);}
.ph-info__label{
    width:48px;flex-shrink:0;color:var(--ink-soft);
    font-family:var(--sans);font-size:11px;letter-spacing:0.24em;
}
.ph-info__value{flex:1;color:var(--ink);font-weight:700;letter-spacing:0.02em;word-break:break-word;text-wrap:pretty;}

/* 主人留言：信纸卡片（去掉大引号噪点，保留温度） */
.ph-letter{
    margin:20px 30px 0;padding:18px 20px;
    background:#fffdf9;
    border:1px solid var(--line);
    border-left:3px solid var(--accent);
    border-radius:10px;
}
.ph-letter__title{
    font-family:var(--sans);font-size:11px;letter-spacing:0.36em;
    color:var(--accent);margin:0 0 9px;font-weight:600;
}
.ph-letter__body{
    font-family:var(--serif);font-size:14.5px;line-height:1.85;
    color:#3a322b;margin:0;word-break:break-word;text-wrap:pretty;
}

/* CTA：朱砂红，电话为视觉锚点 */
.ph-cta{
    margin:22px 30px 0;padding:18px 16px 16px;
    background:var(--accent);color:var(--accent-ink);
    border-radius:14px;text-align:center;
    box-shadow:0 12px 28px -14px rgba(187,59,46,0.75);
}
.ph-cta__label{font-family:var(--sans);font-size:11px;letter-spacing:0.46em;margin:0 0 6px;opacity:0.92;padding-left:0.46em;}
.ph-cta__phone{margin:0;}
.ph-cta__phone a{
    display:inline-block;max-width:100%;min-height:44px;box-sizing:border-box;
    padding:7px 12px 5px;
    font-family:var(--mono);font-size:27px;font-weight:400;
    letter-spacing:0.04em;font-variant-numeric:tabular-nums;
    line-height:1.15;overflow-wrap:anywhere;
    color:var(--accent-ink);text-decoration:none;
    border-bottom:1px solid rgba(251,244,233,0.45);
    transition:transform 0.12s cubic-bezier(0.2,0,0,1);
}
.ph-cta__phone a:active{transform:scale(0.96);}

/* 品牌带 */
.ph-brand{margin:22px 30px 0;padding-top:16px;text-align:center;border-top:1px solid var(--line);}
.ph-brand__slogan{
    font-family:var(--serif);font-size:13px;font-weight:700;letter-spacing:0.3em;
    color:var(--ink);margin:0;
}
.ph-brand__url{font-family:var(--mono);font-size:10px;color:var(--ink-soft);margin:8px 0 0;letter-spacing:0.02em;}

@media (min-width:481px){
    .ph-stage{margin:16px auto;border-radius:4px;}
    .ph-title{font-size:72px;}
}

/* 自包含页不加载 common.css：PV 像素必须本地隐藏，防 track.php 异常时长截图带 broken-image */
.is-tracking-pixel{
    position:absolute;width:1px;height:1px;
    opacity:0;pointer-events:none;overflow:hidden;
}
</style>
</head>
<body>
<?php if (!$managedArtifact): ?>
<div class="ph-tip" role="note">
    <span>请用手机<strong>长截屏</strong>保存海报，再转发给朋友。</span>
    <a href="/page/<?= rawurlencode($orderNumber) ?>.html" aria-label="返回寻宠页">返回寻宠页</a>
</div>
<?php endif; ?>

<main class="ph-stage<?= $managedArtifact ? ' ph-stage--artifact' : '' ?>">
    <!-- 主角照片 -->
    <div class="ph-photo">
        <div class="ph-photo__frame" data-photo-frame>
            <?php if ($primaryPhoto !== ''): ?>
            <img src="<?= View::assetUri($primaryPhoto) ?>" alt="<?= View::e($petName) ?> 走失照片" data-photo-image>
            <div class="ph-photo-error" data-photo-error hidden inert aria-hidden="true">
                <p data-photo-error-message>照片加载失败，请重试。</p>
                <button type="button" data-photo-retry>重新加载照片</button>
            </div>
            <?php else: ?>
            <div class="ph-photo__ph">（暂 无 照 片）</div>
            <?php endif; ?>
        </div>
        <p class="ph-photo__cap">
            <span class="ph-photo__name"><?= View::e($petName) ?></span>
            <span class="ph-photo__date"><?= View::e($lostDateDisplay) ?></span>
        </p>
    </div>

    <!-- 多图 gallery -->
    <?php if ($galleryCols > 0): ?>
    <div class="ph-gallery ph-gallery--cols" style="--gallery-cols: <?= View::e((string)$galleryCols) ?>">
        <?php foreach ($extraPhotos as $gi => $gp): ?>
        <div class="ph-gallery__item" data-photo-frame>
            <img src="<?= View::assetUri($gp) ?>" alt="<?= View::e($petName) ?> 补充照片" data-photo-image>
            <div class="ph-photo-error" data-photo-error hidden inert aria-hidden="true">
                <span data-photo-error-message>照片加载失败，请重试。</span>
                <button type="button" data-photo-retry>重试</button>
            </div>
            <?php if ($gi === count($extraPhotos) - 1 && $galleryRemaining > 0): ?>
            <div class="ph-gallery__more">+<?= (int)$galleryRemaining ?></div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- 身份、地点与走失状态 -->
    <header class="ph-head">
        <p class="ph-eyebrow">急寻 · LOST</p>
        <h1 class="ph-title" aria-label="<?= View::e($shareTitle) ?>">寻 <em><?= View::e($species) ?></em></h1>
        <p class="ph-sub"><?= View::e($petName) ?><?= $district !== '' ? ' · ' . View::e($district) : '' ?></p>
        <p class="ph-place">最后出现：<?= View::e($lostPlaceText) ?></p>

        <?php if (!$managedArtifact): ?>
        <div class="ph-badge" role="status" aria-label="已走失 <?= (int)$lostDays ?> 天">
            <span class="ph-badge__text">已 走 失</span>
            <span class="ph-badge__num"><?= (int)$lostDays ?></span>
            <span class="ph-badge__unit">天</span>
        </div>
        <?php endif; ?>
    </header>

    <!-- 主任务：联系主人 -->
    <?php if ($contactPhone !== ''): ?>
    <div data-od-id="poster-phone-section-3" class="ph-cta">
        <p class="ph-cta__label">看 到 请 联 系<?= $managedArtifact ? ' · ' . View::e($contactName) : '' ?></p>
        <p class="ph-cta__phone"><a href="tel:<?= View::e($contactPhone) ?>" rel="nofollow"><?= View::e($contactPhone) ?></a></p>
    </div>
    <?php endif; ?>

    <!-- 线索核对 -->
    <div data-od-id="poster-phone-section-1" class="ph-info">
        <h2 class="ph-info__title">线索核对</h2>
        <div class="ph-info__row"><span class="ph-info__label">时间</span><span class="ph-info__value"><?= View::e($lostDateDisplay) ?></span></div>
        <?php if ($petType !== ''): ?>
        <div class="ph-info__row"><span class="ph-info__label">品种</span><span class="ph-info__value"><?= View::e($petType) ?></span></div>
        <?php endif; ?>
        <?php if ($petSex !== ''): ?>
        <div class="ph-info__row"><span class="ph-info__label">性别</span><span class="ph-info__value"><?= View::e($petSex) ?></span></div>
        <?php endif; ?>
        <?php if ($furColor !== ''): ?>
        <div class="ph-info__row"><span class="ph-info__label">毛色</span><span class="ph-info__value"><?= View::e($furColor) ?></span></div>
        <?php endif; ?>
        <?php if ($petSize !== ''): ?>
        <div class="ph-info__row"><span class="ph-info__label">体型</span><span class="ph-info__value"><?= View::e($petSize) ?></span></div>
        <?php endif; ?>
        <div class="ph-info__row"><span class="ph-info__label">走失</span><span class="ph-info__value"><?= View::e($lostPlaceText) ?></span></div>
    </div>

    <!-- 主人留言信纸 -->
    <?php if ($description !== ''): ?>
    <div data-od-id="poster-phone-section-2" class="ph-letter">
        <p class="ph-letter__title">主 人 留 言</p>
        <p class="ph-letter__body"><?= nl2br(View::e($descriptionPreview)) ?></p>
    </div>
    <?php endif; ?>

    <!-- 转发号召带 -->
    <footer class="ph-brand">
        <p class="ph-brand__slogan"><?= $managedArtifact ? '用户自行分发 · 不承诺找回结果' : '看到请联系主人 · 帮忙转发周知' ?></p>
        <?php if (!$managedArtifact): ?><p class="ph-brand__url">№ <?= View::e($orderNumber) ?></p><?php endif; ?>
    </footer>
</main>
<?php if ($managedArtifact): require __DIR__ . '/../../artifacts/render-check.php'; else: ?>
<script src="/app/assets/js/pages/poster-photo-recovery.js"></script>
<!-- PV 埋点 -->
<img src="/app/track.php?page=poster-phone&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">
<?php endif; ?>
</body>
</html>

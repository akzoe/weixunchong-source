<?php
/**
 * Moments Studio · 朋友圈广告 mock 展示页
 *
 * 数据来源：MomentsStudioService::renderContext()
 * 期望变量：
 *   $adContent  string  朋友圈正文
 *   $imageUrl   string  缓存后的本地图片 URL
 *   $isPreview  bool    SPEC 2.2 预留：是否带预览水印
 *
 * SPEC 3.4 (2026-04-26)：样式已收敛到 assets/css/common.css，px 级打磨到广告级
 */
$adContent = $adContent ?? '寻宠线索征集中，欢迎帮忙留意。';
$imageUrl  = $imageUrl  ?? '/app/controllers/wxpreview/img/brand-avatar.png';
$isPreview = $isPreview ?? false;
$orderNumberText = (string) ($orderNumber ?? '');

// SPEC 3.3 mini：分享 meta —— 微信浏览器原生分享 ··· 时使用
$shareTitle = $adContent;
$shareDesc  = '这是朋友圈广告预览。转发寻宠启事，请使用订单里的公开寻宠页链接。';
// 绝对 URL 给图片 og（微信对相对路径不友好）
$shareImg   = Config::toAbsoluteUrl($imageUrl);
$shareTitleEscaped = htmlspecialchars($shareTitle, ENT_QUOTES, 'UTF-8');
$shareDescEscaped = htmlspecialchars($shareDesc, ENT_QUOTES, 'UTF-8');
$shareImgEscaped = htmlspecialchars($shareImg, ENT_QUOTES, 'UTF-8');
$imageUrlEscaped = htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8');
$adContentEscaped = htmlspecialchars($adContent, ENT_QUOTES, 'UTF-8');
$previewAlt = '朋友圈广告中的寻宠图片：' . mb_substr(trim(strip_tags($adContent)), 0, 36);
$previewAltEscaped = htmlspecialchars($previewAlt, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <title><?= View::trustedHtml($shareTitleEscaped) ?> - 微寻宠</title>
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="description" content="<?= View::trustedHtml($shareDescEscaped) ?>">
    <!-- Open Graph (主流分享平台 + 部分微信场景) -->
    <meta property="og:title" content="<?= View::trustedHtml($shareTitleEscaped) ?>">
    <meta property="og:description" content="<?= View::trustedHtml($shareDescEscaped) ?>">
    <meta property="og:image" content="<?= View::trustedHtml($shareImgEscaped) ?>">
    <meta property="og:type" content="article">
    <link rel="stylesheet" href="/app/assets/weui/css/weui.css">
    <link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
    <link rel="stylesheet" href="/app/assets/css/common.css?v=<?= View::e(View::assetVersion('css/common.css')) ?>">
    <style>
    /* @intentional-inline: 朋友圈广告 mock 视觉 —— 模拟微信原生 Moments 卡片（PingFang SC / 微信蓝 #576B95），与产品设计语言不同源；FrontendDataFlowContractTest 明令禁止 wxp- 进 common.css，故按 share-target 页惯例内联（同 poster a4/phone 白名单）。原稿见 git 94070e5 旧 wxpreview 专属样式表，2-file 收敛误删后于本页补回。 */
    body.wxpreview-page{background:#ededed;color:#222;font-family:-apple-system,BlinkMacSystemFont,'PingFang SC','Helvetica Neue','Microsoft YaHei',sans-serif;}
    .wxp-shell{position:relative;max-width:420px;margin:0 auto;padding:0 0 24px;}
    .wxp-shell:focus-visible{outline:3px solid #576b95;outline-offset:2px;}
    .wxp-shell.is-preview::after{content:'微寻宠 · 预览';position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(-30deg);font-size:48px;font-weight:600;color:rgba(0,0,0,0.18);pointer-events:none;white-space:nowrap;letter-spacing:4px;z-index:10;}
    .wxp-phone-head img,.wxp-mock-block img{display:block;width:100%;}
    .wxp-note{background:rgba(0,0,0,0.72);color:#fff;font-size:12px;line-height:30px;text-align:center;letter-spacing:.02em;}
    .wxp-nav{display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:8px;min-height:48px;padding:0 12px;background:#fff;border-bottom:1px solid #d9d9d9;}
    .wxp-nav a{display:inline-flex;align-items:center;min-width:44px;min-height:44px;color:#1f5f91;text-decoration:none;font-size:15px;}
    .wxp-title{margin:0;text-align:center;font-size:17px;font-weight:600;letter-spacing:0;}
    .wxp-nav__spacer{width:44px;}
    .wxp-status{min-height:22px;margin:0;padding:4px 12px;background:#fff;color:#595959;font-size:13px;line-height:1.4;text-align:center;}
    .wxp-card{background:#fff;padding:14px 14px 12px;box-shadow:0 .5px 0 rgba(0,0,0,0.04);}
    .wxp-brand-row{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;}
    .wxp-brand-main{display:flex;gap:10px;align-items:flex-start;}
    .wxp-avatar{flex-shrink:0;width:46px;height:46px;border-radius:6px;overflow:hidden;background:#f2f2f2;}
    .wxp-avatar img,.wxp-media img{display:block;width:100%;height:100%;object-fit:cover;}
    .wxp-brand-name{color:#576b95;font-size:17px;font-weight:500;line-height:1.4;margin-top:2px;}
    .wxp-text{padding-left:56px;margin-top:4px;font-size:16px;line-height:1.55;color:#1a1a1a;letter-spacing:.01em;word-break:break-word;overflow-wrap:anywhere;text-wrap:pretty;}
    /* 真实化（2026-07-03）：单图按原始比例呈现（微信不强制 4:3），竖图超高时按微信裁切上限 max-height 收口；圆角对齐原生 4px。 */
    .wxp-media{margin:8px 0 6px 56px;width:62%;max-width:min(250px,calc(100% - 70px));min-height:60px;background:#f2f2f2;border-radius:4px;overflow:hidden;}
    .wxp-media img{height:auto;max-height:300px;}
    .wxp-media-error{padding:12px;color:#1a1a1a;font-size:14px;line-height:1.5;text-align:center;}
    .wxp-media-error[hidden]{display:none;}
    .wxp-media-error .weui-btn{margin-top:8px;}
    .wxp-media-error a{display:inline-block;margin-top:10px;color:#1f5f91;}
    .wxp-meta{display:flex;justify-content:space-between;align-items:center;padding-left:56px;color:#595959;font-size:13px;margin-top:4px;}
    /* 广告标识对齐微信原生：底部 meta 行时间旁灰字，非顶部 pill。 */
    .wxp-meta-left{display:flex;align-items:center;gap:10px;}
    .wxp-ad-flag{color:#595959;font-size:13px;letter-spacing:.02em;}
    .wxp-more-btn{flex:0 0 auto;width:34px;height:20px;background:url('/app/controllers/wxpreview/img/moment-more-btn.svg') center/cover no-repeat;}
    .wxp-pc-notice{display:none;padding:20px;}
    .wxp-pc-notice .weui-msg{background:#fff;border-radius:16px;padding:32px 20px;max-width:420px;margin:24px auto;}
    </style>
</head>
<body class="visual-page wxpreview-page">
<div class="wxp-note">仅本人预览：分享请使用订单中的公开寻宠页面链接</div>
<div class="wxp-pc-notice" id="pcNotice">
    <div class="weui-msg">
        <div class="weui-msg__icon-area"><i class="weui-icon-info weui-icon_msg"></i></div>
        <div class="weui-msg__text-area">
            <h2 class="weui-msg__title">建议用手机查看预览</h2>
            <p class="weui-msg__desc">请在手机上查看预览效果。</p>
        </div>
        <div class="weui-msg__opr-area">
            <a href="/app/order?n=<?= View::e(rawurlencode($orderNumberText)) ?>" class="weui-btn weui-btn_primary" aria-label="返回订单详情">返回订单详情</a>
            <button type="button" class="weui-btn weui-btn_default" id="showDesktopPreview">仍在电脑查看</button>
        </div>
    </div>
</div>
<main class="wxp-shell<?= View::e($isPreview ? ' is-preview' : '') ?>" id="phonePreview" tabindex="-1" aria-labelledby="wxpTitle">
    <nav class="wxp-nav" aria-label="预览导航">
        <a href="/app/order?n=<?= View::e(rawurlencode($orderNumberText)) ?>" aria-label="返回订单详情">返回订单详情</a>
        <h1 class="wxp-title" id="wxpTitle">朋友圈广告预览</h1>
        <span class="wxp-nav__spacer" aria-hidden="true"></span>
    </nav>
    <p class="wxp-status" id="previewStatus" role="status" aria-live="polite"></p>
    <div class="wxp-phone-head">
        <img src="/app/controllers/wxpreview/img/status-bar-light.svg" alt="" aria-hidden="true">
    </div>
    <div data-od-id="wxpreview-section-1" class="wxp-card">
        <div class="wxp-brand-row">
            <div class="wxp-brand-main">
                <div class="wxp-avatar"><img src="/app/controllers/wxpreview/img/brand-avatar.png" alt="" aria-hidden="true"></div>
                <div class="wxp-brand-name">微寻宠同城</div>
            </div>
        </div>
        <div class="wxp-text"><?= View::trustedHtml($adContentEscaped) ?></div>
        <div class="wxp-media">
            <img id="previewImage" src="<?= View::trustedHtml($imageUrlEscaped) ?>" alt="<?= View::trustedHtml($previewAltEscaped) ?>">
            <div class="wxp-media-error" id="previewImageError" hidden inert aria-hidden="true">
                <p>寻宠预览图片加载失败，请检查网络后重试。</p>
                <button type="button" class="weui-btn weui-btn_mini weui-btn_default" id="retryPreviewImage">重新加载图片</button>
                <a href="/app/order?n=<?= View::e(rawurlencode($orderNumberText)) ?>" aria-label="返回订单详情">返回订单详情</a>
            </div>
        </div>
        <div class="wxp-meta"><span class="wxp-meta-left"><span>1小时前</span><span class="wxp-ad-flag">广告</span></span><span class="wxp-more-btn" aria-hidden="true"></span></div>
    </div>
    <div data-od-id="wxpreview-section-2" class="wxp-mock-block"><img src="/app/controllers/wxpreview/img/moments-mock.webp" alt="" aria-hidden="true"></div>
</main>
<script src="/app/assets/js/pages/wxpreview-show.js"></script>
<!-- PV 埋点 -->
<img src="/app/track.php?page=wxpreview-show&t=<?=time()?>" class="is-tracking-pixel" alt="" aria-hidden="true">
</body>
</html>

<?php
// 错误页共用文档壳：标题、说明、样式版本与 PV 像素只在这里维护。
$documentTitle = (string) ($documentTitle ?? '微寻宠');
$documentDescription = (string) ($documentDescription ?? '');
$documentTrackPage = (string) ($documentTrackPage ?? 'error');
$documentContent = (string) ($documentContent ?? '');
?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <title><?php echo View::e($documentTitle); ?></title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="description" content="<?php echo View::e($documentDescription); ?>">
  <meta name="robots" content="noindex,nofollow">
  <link rel="icon" type="image/png" href="/app/assets/img/logo.png">
  <link rel="stylesheet" href="/app/assets/weui/css/weui.css">
  <link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
  <link rel="stylesheet" href="/app/assets/css/common.css?v=<?php echo View::e(View::assetVersion('css/common.css')); ?>">
</head>
<body class="flow-page">
  <div class="flow-shell">
    <main class="flow-content">
      <?php echo View::trustedHtml($documentContent); ?>
    </main>
  </div>
<!-- PV 埋点 -->
<img src="/app/track.php?page=<?php echo View::e($documentTrackPage); ?>&t=<?php echo (int) time(); ?>" class="is-tracking-pixel" alt="" aria-hidden="true">
</body>
</html>

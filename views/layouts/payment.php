<?php
/** 支付页面布局模板 */
$pageTitle = $pageTitle ?? '支付订单 - 微寻宠';
$theme = $theme ?? 'wechat';
$themeColor = $themeColor ?? ($theme === 'alipay' ? '#1677FF' : '#07C160');
$extraJs = is_array($extraJs ?? null) ? $extraJs : [];
$assetsBase = '/app/assets';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="<?= htmlspecialchars($themeColor) ?>">
  <meta name="robots" content="noindex,nofollow">
  <title><?= htmlspecialchars($pageTitle) ?></title>
  <link rel="icon" type="image/png" href="/app/assets/img/logo.png">
  <link rel="stylesheet" href="/app/assets/weui/css/weui.css">
  <link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
  <link rel="stylesheet" href="/app/assets/css/common.css?v=<?= View::e(View::assetVersion('css/common.css')) ?>">

</head>
<body>
<main id="main-content">
<?= View::trustedHtml($pageContent ?? '') ?>
</main>

<?php foreach ($extraJs as $js): ?>
<script src="<?= View::e($assetsBase) ?>/<?= View::e((string)$js) ?>?v=<?= View::e(View::assetVersion((string)$js)) ?>"></script>
<?php endforeach; ?>
</body>
</html>

<?php
// 首页独立加载 wf-weui，其他页面沿用共用 WeUI 运行库。

$pageTitle  = $pageTitle ?? '微寻宠';
$bodyClass  = $bodyClass ?? '';
$isHome = $bodyClass === 'home-body';
$extraJs    = is_array($extraJs ?? null) ? $extraJs : [];
$isWechat   = $isWechat ?? false;
$env        = $env ?? 'h5';
$themeColor = $themeColor ?? '#07C160';
$a          = '/app/assets';
$_appConfig = [
    'env' => $env,
    'isWechat' => (bool) $isWechat,
    'baseUrl' => '/app',
    'version' => '3.0.0',
];
$_appConfigJson = htmlspecialchars(json_encode($_appConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
$_appDataJson = (!empty($jsData) && is_array($jsData))
    ? htmlspecialchars(json_encode($jsData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8')
    : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="<?= htmlspecialchars($themeColor) ?>">
    <meta name="format-detection" content="telephone=no">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <?= CsrfProtection::getMetaTag() ?>
    <?php if (!empty($noindex)): ?>
    <meta name="robots" content="noindex,nofollow">
    <?php endif; ?>
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <?php
        // SEO meta（由 controller 通过 $pageDescription 传入；空则用通用 fallback）
        $_metaDesc = trim((string) ($pageDescription ?? ''));
        if ($_metaDesc === '') {
            // LEGAL.md §1.1 工具定位 + §3.2 推荐表述：禁"平台"/效果承诺，强调"工具生成 + 用户自行分享"
            $_metaDesc = '微寻宠 · 同城寻猫寻狗 AI 工具，生成海报、寻宠网页和 PDF 传单，供您自行分享。';
        }
        // og:image fallback 用项目 logo（400x400，符合最小尺寸要求）
        $_ogImage = trim((string) ($pageOgImage ?? ''));
        if ($_ogImage === '') {
            $_ogImage = 'https://www.weixunchong.com/app/assets/img/logo.png';
        }
        // canonical：自动从当前请求路径构造（剥 query / fragment），controller 可用 $canonicalUrl 覆盖
        $_canonical = trim((string) ($canonicalUrl ?? ''));
        if ($_canonical === '') {
            $_path = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
            $_canonical = 'https://www.weixunchong.com' . ($_path === false ? '/' : $_path);
        }
    ?>
    <meta name="description" content="<?= htmlspecialchars($_metaDesc) ?>">
    <link rel="canonical" href="<?= htmlspecialchars($_canonical) ?>">
    <link rel="icon" type="image/png" href="<?= View::e($a) ?>/img/logo.png">
    <link rel="apple-touch-icon" href="<?= View::e($a) ?>/img/logo.png">
    <meta property="og:title" content="<?= htmlspecialchars($pageTitle) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($_metaDesc) ?>">
    <meta property="og:image" content="<?= htmlspecialchars($_ogImage) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($_canonical) ?>">
    <meta property="og:type" content="website">

    <?php if ($isHome): ?>
    <?php $homeAssets = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/app/'), '?') === '/app' ? 'app/assets/' : 'assets/'; ?>
    <?php foreach (['home/dist/weui.css', 'home/dist/weuix.css', 'home/home.css'] as $style): ?>
    <link rel="stylesheet" href="<?= View::e($homeAssets . $style) ?>?v=<?= View::e(View::assetVersion($style)) ?>">
    <?php endforeach; ?>
    <?php foreach (array_merge(['home/dist/weui.js', 'js/common/csrf-interceptor.js', 'js/common/app-bootstrap.js'], $extraJs) as $js): ?>
    <script defer src="<?= View::e($homeAssets . $js) ?>?v=<?= View::e(View::assetVersion($js)) ?>"></script>
    <?php endforeach; ?>
    <?php else: ?>
    <link rel="stylesheet" href="<?= View::e($a) ?>/weui/css/weui.css">
    <link rel="stylesheet" href="<?= View::e($a) ?>/weui/css/weuix.css">
    <link rel="stylesheet" href="<?= View::e($a) ?>/css/common.css?v=<?= View::e(View::assetVersion('css/common.css')) ?>">
    <?php endif; ?>
</head>
<?php if ($isHome): ?>
<body class="app-home-body" data-env="<?= htmlspecialchars($env) ?>" data-weui-plus data-weui-theme="light" data-weui-recipe="radio input textarea button picker.city">
    <main class="app-page" id="main-content">
        <?= View::trustedHtml($pageContent) ?>
    </main>
<?php else: ?>
<body class="<?= htmlspecialchars($bodyClass) ?>" data-env="<?= htmlspecialchars($env) ?>">
    <div class="page">
        <div class="page-bd" id="main-content" role="main">
            <?= View::trustedHtml($pageContent) ?>
        </div>
    </div>

    <script src="<?= View::e($a) ?>/weui/js/zepto.min.js"></script>
    <script src="<?= View::e($a) ?>/weui/js/zepto.weui.js"></script>
    <script src="<?= View::e($a) ?>/js/common/csrf-interceptor.js"></script>
<?php endif; ?>
    <template id="app-config" data-json="<?= View::trustedHtml($_appConfigJson) ?>"></template>
    <?php if ($_appDataJson !== ''): ?>
    <template id="app-data" data-json="<?= View::trustedHtml($_appDataJson) ?>"></template>
    <?php endif; ?>
    <?php if (!$isHome): ?>
    <script src="<?= View::e($a) ?>/js/common/app-bootstrap.js?v=<?= View::e(View::assetVersion('js/common/app-bootstrap.js')) ?>"></script>
    <!-- Phase 3+4: 公共轻交互脚本（Toast/确认层/Android修复）-->
    <script src="<?= View::e($a) ?>/js/pages/page-ui.js?v=<?= View::e(View::assetVersion('js/pages/page-ui.js')) ?>"></script>
    <?php foreach ($extraJs as $js): ?>
    <script src="<?= View::e($a) ?>/<?= View::e((string)$js) ?>?v=<?= View::e(View::assetVersion((string) $js)) ?>"></script>
    <?php endforeach; ?>
    <?php endif; ?>
</body>
</html>

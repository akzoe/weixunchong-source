<?php
if (!class_exists('CsrfProtection')) {
    require_once __DIR__ . '/../../../core/modules/Csrf/CsrfProtection.php';
}

$pageTitle = '微寻宠后台';
$pageSubtitle = '管理员登录';
$loginAction = isset($loginAction) ? (string) $loginAction : '/app/admin/index.php?action=login';
$loginError = isset($loginError) ? (string) $loginError : '';
$loginInvalidCredentials = isset($loginInvalidCredentials) && $loginInvalidCredentials === true;
$usernameValue = isset($usernameValue) ? (string) $usernameValue : '';
$loginReturnTo = isset($loginReturnTo) ? (string) $loginReturnTo : '/app/admin/index.php';
$commonCssVersion = is_file(__DIR__ . '/../../../assets/css/common.css')
    ? (string) filemtime(__DIR__ . '/../../../assets/css/common.css')
    : '1';
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $pageTitle ?></title>
    <link rel="stylesheet" href="/app/assets/weui/css/weui.css">
    <link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
    <link rel="stylesheet" href="/app/assets/css/common.css?v=<?= htmlspecialchars($commonCssVersion, ENT_QUOTES, 'UTF-8') ?>">
</head>
<body class="admin-login-page">
<div class="admin-login">
    <main class="admin-login__card" role="main" aria-label="<?= htmlspecialchars($pageSubtitle, ENT_QUOTES, 'UTF-8') ?>">
        <h1 class="admin-login__title weui-cells__title"><?= $pageTitle ?></h1>
        <?php if ($loginError !== ''): ?>
        <section id="adminLoginError" class="admin-alert admin-alert--danger" role="alert" aria-live="assertive" aria-atomic="true" tabindex="-1" aria-labelledby="adminLoginErrorTitle">
            <h2 id="adminLoginErrorTitle">登录未完成</h2>
            <p><?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if ($loginInvalidCredentials): ?>
            <p>请核对账号，再输入密码。</p>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <form id="adminLoginForm" action="<?= htmlspecialchars($loginAction, ENT_QUOTES, 'UTF-8') ?>" method="post" autocomplete="off" aria-busy="false"<?= $loginError !== '' ? ' aria-describedby="adminLoginError"' : '' ?>>
            <?= CsrfProtection::getHiddenField() ?>
            <input type="hidden" name="return_to" value="<?= htmlspecialchars($loginReturnTo, ENT_QUOTES, 'UTF-8') ?>">
            <div class="weui-cells weui-cells_form">
                <div class="admin-field admin-field--stack weui-cell<?= $loginInvalidCredentials ? ' weui-cell_warn' : '' ?>">
                    <div class="weui-cell__hd"><label class="admin-field__label weui-label" for="adminUsername">账号</label></div>
                    <div class="weui-cell__bd"><input id="adminUsername" class="admin-input weui-input" type="text" name="username" value="<?= htmlspecialchars($usernameValue, ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" required<?= $loginError !== '' ? ' aria-describedby="adminLoginError"' : '' ?><?= $loginInvalidCredentials ? ' aria-invalid="true"' : '' ?><?= $loginError === '' ? ' autofocus' : '' ?>></div>
                </div>
                <div class="admin-field admin-field--stack weui-cell<?= $loginInvalidCredentials ? ' weui-cell_warn' : '' ?>">
                    <div class="weui-cell__hd"><label class="admin-field__label weui-label" for="adminPassword">密码</label></div>
                    <div class="weui-cell__bd"><input id="adminPassword" class="admin-input weui-input" type="password" name="password" autocomplete="current-password" required<?= $loginError !== '' ? ' aria-describedby="adminLoginError"' : '' ?><?= $loginInvalidCredentials ? ' aria-invalid="true"' : '' ?>></div>
                </div>
            </div>
            <div class="weui-btn-area">
                <button class="admin-btn admin-btn--primary admin-btn--lg weui-btn weui-btn_primary" type="submit">登录后台</button>
            </div>
        </form>
    </main>
</div>
<?php
$loginJs = __DIR__ . '/../../assets/js/login.js';
$loginJsVersion = is_file($loginJs) ? (string) filemtime($loginJs) : '1';
?>
<script src="/app/admin/assets/js/login.js?v=<?= htmlspecialchars($loginJsVersion, ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>

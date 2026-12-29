<?php
// admin 入口级错误页（独立完整 HTML，不依赖 View::init，供 admin_render_error() 渲染）。
// 与 views/auth/notice.php 同款独立模式，统一后台异常响应视觉为 WeUI weui-msg。
$errorTitle = isset($errorTitle) ? (string) $errorTitle : '操作无法完成';
$errorDesc = isset($errorDesc) ? (string) $errorDesc : '请返回后台重试。';
$errorCode = isset($errorCode) ? (string) $errorCode : '';
$commonCssVersion = is_file(__DIR__ . '/../../../assets/css/common.css')
    ? (string) filemtime(__DIR__ . '/../../../assets/css/common.css')
    : '1';
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8') ?> - 管理后台</title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="/app/assets/weui/css/weui.css">
    <link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
    <link rel="stylesheet" href="/app/assets/css/common.css?v=<?= htmlspecialchars($commonCssVersion, ENT_QUOTES, 'UTF-8') ?>">
</head>
<body class="admin-login-page">
<div class="admin-login">
    <main class="admin-login__card weui-msg admin-login__msg" role="main">
        <div class="weui-msg__icon-area"><i class="weui-icon-warn weui-icon_msg" aria-hidden="true"></i></div>
        <div class="weui-msg__text-area">
            <h1 class="weui-msg__title"><?= htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="weui-msg__desc"><?= htmlspecialchars($errorDesc, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div class="weui-msg__opr-area">
            <a href="/app/admin/index.php" class="weui-btn weui-btn_primary">重新进入后台</a>
        </div>
        <?php if ($errorCode !== ''): ?>
        <div class="weui-msg__extra-area"><p class="admin-login__sub">错误码 <?= htmlspecialchars($errorCode, ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>

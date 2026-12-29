<?php
/**
 * Admin layout header — WeUI + common.css runtime (2026-06-10)
 *
 * admin/assets/css/admin.css 已永久退役。后台加载 WeUI 单文件包
 * 与 assets/css/common.css；模态用 HTML5 <dialog>，toast 用 <output role="status">。
 */
if (!class_exists('CsrfProtection')) {
    require_once __DIR__ . '/../../../core/modules/Csrf/CsrfProtection.php';
}
require_once __DIR__ . '/../../../core/View.php';
require_once __DIR__ . '/_ticket-helper.php';
require_once __DIR__ . '/../../../core/modules/AdminPage/AdminPageDefinition.php';

$dashboardCurrentPage = isset($page) ? (string) $page : 'home';
$dashboardPageDefinition = AdminPageDefinition::resolve($dashboardCurrentPage);
$dashboardHeaderTitle = (string) $dashboardPageDefinition['title'];
$dashboardHtmlTitle = $dashboardHeaderTitle . ' · 管理后台';
$commonCssVersion = View::fileVersion(__DIR__ . '/../../../assets/css/common.css');

$adminUsername = $_SESSION['admin_username'] ?? '管理员';
if (strpos($adminUsername, 'wechat:') === 0) {
    $openidTail = substr($adminUsername, 7);
    $displayName = substr($openidTail, 0, 6) . '***';
} else {
    $displayName = $adminUsername;
}
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($dashboardHtmlTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="/app/assets/weui/css/weui.css">
    <link rel="stylesheet" href="/app/assets/weui/css/weuix.css">
    <link rel="stylesheet" href="/app/assets/css/common.css?v=<?= htmlspecialchars($commonCssVersion, ENT_QUOTES, 'UTF-8') ?>">
    <?= CsrfProtection::getMetaTag() ?>
</head>
<body class="admin-page">
<a class="admin-skip-link" href="#adminMainContent">跳到主要内容</a>
<div class="admin-shell">
    <?php require __DIR__ . '/sidebar.php'; ?>

    <div class="admin-main">
        <header class="admin-header" role="banner">
            <div>
                <h1 id="adminPageTitle" class="admin-header__title"><?= htmlspecialchars($dashboardHeaderTitle, ENT_QUOTES, 'UTF-8') ?></h1>
                <p class="is-visually-hidden" id="adminTaskContext"><?= htmlspecialchars((string) $dashboardPageDefinition['task_context'], ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="admin-header__meta">
                <span class="admin-header__user"><?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?></span>
                <form action="/app/admin/index.php?action=logout" method="post" data-confirm-title="退出登录" data-confirm="确认退出登录？">
                    <?= CsrfProtection::getHiddenField() ?>
                    <button class="admin-btn admin-btn--ghost admin-btn--sm weui-btn weui-btn_default" type="submit">退出</button>
                </form>
            </div>
        </header>

        <output id="adminFeedback" class="weui-toptips" role="status" aria-live="polite" hidden>
            <span id="adminFeedbackText"></span>
        </output>

        <main id="adminMainContent" role="main" aria-labelledby="adminPageTitle" tabindex="-1">

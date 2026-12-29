<?php
/** Admin side menu — WeUI cells + common.css runtime */
require_once __DIR__ . '/_ticket-helper.php';
require_once __DIR__ . '/../../../core/modules/AdminPage/AdminPageDefinition.php';
$config = require __DIR__ . '/../../config/config.php';
$currentPage = isset($dashboardCurrentPage) ? (string) $dashboardCurrentPage : 'home';
$ticketQuery = dashboard_ticket_query();
$navItems = AdminPageDefinition::navigation();
$homeHref = $config['base_path'] . '/index.php' . ($ticketQuery !== '' ? '?' . ltrim($ticketQuery, '&') : '');
?>
<nav class="admin-nav" role="navigation" aria-label="主导航">
    <a class="admin-nav__brand" href="<?= htmlspecialchars($homeHref, ENT_QUOTES) ?>" aria-label="微寻宠后台首页">微寻宠</a>
    <div class="weui-cells admin-nav__cells">
        <?php foreach ($navItems as $navItem):
            $key = (string) $navItem['key'];
            $label = (string) $navItem['nav_label'];
            $href = ($key === 'home')
                ? $homeHref
                : $config['base_path'] . '/index.php?page=' . $key . $ticketQuery;
            $active = $currentPage === $key;
            $ariaCurrent = $active ? ' aria-current="page"' : '';
        ?>
        <a class="weui-cell weui-cell_access admin-nav__link" href="<?= htmlspecialchars($href, ENT_QUOTES) ?>" data-admin-shortcut="<?= htmlspecialchars((string) $navItem['shortcut'], ENT_QUOTES) ?>"<?= $ariaCurrent ?>><div class="weui-cell__bd"><?= htmlspecialchars($label) ?></div><div class="weui-cell__ft"></div></a>
        <?php endforeach; ?>
    </div>
</nav>

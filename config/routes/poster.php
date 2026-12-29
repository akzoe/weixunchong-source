<?php
/**
 * 寻宠专页与海报路由
 *
 * 这些路径在 nginx 层经 deploy/nginx-rewrite.conf 从 /page/* 和 /haibao/* 重写过来：
 *   /page/{order}.html       → /app/poster/page/{order}
 *   /haibao/a4/{order}       → /app/poster/a4/{order}
 *   /haibao/phone/{order}    → /app/poster/phone/{order}
 *
 * 设计意图：公开访问（分享传播 + SEO），不强制 OAuth；order 由 PosterController 按当前订单号格式校验。
 *
 * Loaded by config/routes.php; expects $router.
 */

$router->get('/poster/page/{order:[A-Za-z0-9]+}',  'Poster@page');
$router->get('/poster/a4/{order:[A-Za-z0-9]+}',    'Poster@a4');
$router->get('/poster/phone/{order:[A-Za-z0-9]+}', 'Poster@phone');

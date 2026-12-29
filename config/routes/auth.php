<?php
/**
 * 微信 OAuth 认证
 * Loaded by config/routes.php; expects $router.
 *
 * /login           协议勾选 + 一键登录页（公众号菜单入口）。可携带 ?return=返回 URL
 * /login/start     拉起微信 OAuth，可携带 ?return=
 * /login/callback  微信 OAuth 回调（微信平台只校验域名白名单，路径代码侧自由控制）
 */

$router->get('/login', 'Auth@wechat');
$router->get('/login/start', 'Auth@start');
$router->get('/login/callback', 'Auth@callback');

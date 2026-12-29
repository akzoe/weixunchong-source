<?php
/**
 * 购卡入口（POST /buy）与支付成功枢纽（/buy/success）
 * Loaded by config/routes.php; expects $router.
 */

$router->any('/buy', 'Buy@pay');
// M3 (2026-05-03): 删除 /buy/preview + /buy/preview/confirm 路由（preview dead code 清理，参 BuyController.php）
$router->get('/buy/success', 'Buy@successPage');
$router->get('/buy/payment-recovery', 'Buy@paymentRecovery');
$router->get('/buy/claim-status', 'Buy@claimStatus');
$router->post('/buy/claim-token', 'Buy@claimToken');

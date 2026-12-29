<?php
/**
 * 订单 + 售后申请
 * Batch C (2026-04-24): 售后 list/detail 已并入订单，仅保留 apply 动作页
 * Loaded by config/routes.php; expects $router.
 */

// 订单
$router->get('/order', 'Order@detail');
$router->get('/orders', 'Order@list');
$router->post('/order/sync', 'Order@syncStatus');

// 售后（仅 apply 动作页）
$router->any('/aftersales', 'AfterSales@apply');

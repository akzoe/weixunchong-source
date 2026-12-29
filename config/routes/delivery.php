<?php

$router->get('/delivery/aftersales', 'ManagedAfterSales@apply');
$router->post('/delivery/aftersales', 'ManagedAfterSales@apply');
/**
 * Managed 公开交付：仅随机 public ID；不进入 legacy order poster。
 * Loaded by config/routes.php; expects $router.
 */

$router->get('/delivery/public/{publicId:[a-f0-9]{32}}', 'ManagedPublic@show');
$router->post('/delivery/public/{publicId:[a-f0-9]{32}}/clue', 'ManagedPublic@submitClue');

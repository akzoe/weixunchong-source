<?php
/**
 * 用户中心（我的 / 登出 / 注销）
 * Loaded by config/routes.php; expects $router.
 */

$router->get('/user', 'Account@settings');
$router->get('/user/materials', 'Account@materials');
$router->get('/user/materials/download', 'Account@downloadMaterial');
$router->post('/user/materials/public', 'Account@publicMaterialAction');
$router->post('/user/materials/clue', 'Account@clueAction');
$router->post('/user/materials/expedite', 'Account@requestMaterialExpedite');
$router->post('/user/materials/update', 'Account@requestMaterialUpdate');
$router->post('/user/materials/claim/request', 'Account@requestMaterialClaimOtp');
$router->post('/user/materials/claim/verify', 'Account@verifyMaterialClaimOtp');
$router->post('/user/materials/recover/request', 'Account@requestMaterialRecoveryOtp');
$router->post('/user/materials/recover/verify', 'Account@verifyMaterialRecoveryOtp');
$router->post('/user/logout', 'Account@logout');
$router->post('/user/delete', 'Account@submitDelete');

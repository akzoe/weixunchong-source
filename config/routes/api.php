<?php
/**
 * API（草稿 / 上传 / 校验）
 * Loaded by config/routes.php; expects $router.
 *
 * 草稿正式路径统一走 /api/draft/*；旧 /draft/auto-save + /draft/restore 已下线。
 */

// 草稿
$router->post('/api/draft/save', 'Draft@save');
$router->get('/api/draft/get', 'Draft@get');
$router->post('/api/draft/preview', 'Draft@preview');

// 上传
$router->post('/upload/image', 'Upload@image');
$router->post('/upload/h5', 'Upload@h5Image');
$router->post('/api/upload', 'Upload@apiImage');

// 其他 API
$router->post('/api/validate', 'Api@validate');

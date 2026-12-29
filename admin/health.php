<?php
/**
 * 健康检查端点 (无需认证，公开响应只返回粗粒度状态)
 * GET /app/admin/health.php
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!defined('APP_ROOT')) {
    define('APP_ROOT', realpath(__DIR__ . '/..') ?: dirname(__DIR__));
}

require_once APP_ROOT . '/core/modules/HttpSecurityHeaders/SecurityHeaders.php';
SecurityHeaders::send();

if (is_file(APP_ROOT . '/vendor/autoload.php')) {
    require_once APP_ROOT . '/vendor/autoload.php';
}
require_once APP_ROOT . '/core/EnvConfig.php';
require_once APP_ROOT . '/core/modules/ErrorReporting/SentryBootstrap.php';
require_once APP_ROOT . '/core/Database.php';
require_once APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php';

SentryBootstrap::init();

$detailed = HealthCheck::isDetailedRequest($_SERVER);
$result = HealthCheck::buildPayload($detailed);
$payload = $result['payload'];

http_response_code($result['healthy'] ? 200 : 503);
echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

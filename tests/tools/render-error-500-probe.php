<?php
/**
 * Local E2E probe: render views/error/500.php with HTTP 500 (testing / DEBUG_AUTO_LOGIN only).
 * Wired from tools/php-dev-router.php — not deployed, not a production route.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}

require APP_ROOT . '/tests/bootstrap.php';

View::init(['path' => APP_ROOT . '/views']);

require_once APP_ROOT . '/core/modules/HttpErrorRecovery/ServerErrorRecovery.php';

$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/app/__p02_p38_server_error_probe__';

$serverErrorRecovery = ServerErrorRecovery::forRequest(
    (string) $_SERVER['REQUEST_METHOD'],
    (string) $_SERVER['REQUEST_URI']
);

ob_start();
include APP_ROOT . '/views/error/500.php';
$html = (string) ob_get_clean();

http_response_code(500);
header('Content-Type: text/html; charset=utf-8');
echo $html;

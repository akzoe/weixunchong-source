<?php
/** 前端控制器 — 所有请求的统一入口 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
date_default_timezone_set('Asia/Shanghai');
define('APP_ROOT', __DIR__);

if (is_file(APP_ROOT . '/vendor/autoload.php')) {
    require_once APP_ROOT . '/vendor/autoload.php';
}

$config = require APP_ROOT . '/config/app.php';

spl_autoload_register(function ($class) {
    $file = APP_ROOT . '/core/' . $class . '.php';
    if (file_exists($file)) {
        $realPath = realpath($file);
        if ($realPath && strpos($realPath, APP_ROOT) === 0) {
            require_once $realPath;
        }
    }
});

ConfigLoader::init(APP_ROOT . '/config');
View::init($config['view']);
SentryBootstrap::init();

// SECURITY: 生产环境强制禁用 DEBUG_MODE
$serverName = $_SERVER['SERVER_NAME'] ?? '';
$isProductionHost = strpos($serverName, 'weixunchong.com') !== false;
if ($isProductionHost && EnvConfig::get('DEBUG_MODE')) {
    Logger::channel('default')->warning('SECURITY: DEBUG_MODE blocked at entry point (production: ' . $serverName . ')');
    EnvConfig::override('DEBUG_MODE', false);
}

$sessionConfig = require APP_ROOT . '/config/session.php';
require_once APP_ROOT . '/core/SessionBootstrap.php';
SessionBootstrap::start($config, $sessionConfig, ConfigLoader::getTimeout('session.frontend_lifetime', 7200));

$request = new Request();
$router = new Router();
require APP_ROOT . '/config/routes.php';

try {
    $response = $router->dispatch($request);
} catch (Throwable $e) {
    Logger::channel('default')->error('Router Error: ' . $e->getMessage());
    SentryBootstrap::capture($e);
    $debug = !$isProductionHost && ($config['debug'] ?? false);
    $errorFile = APP_ROOT . '/views/error/500.php';
    if (!$debug && file_exists($errorFile)) {
        require_once APP_ROOT . '/core/modules/HttpErrorRecovery/ServerErrorRecovery.php';
        $serverErrorRecovery = ServerErrorRecovery::forRequest(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/app/')
        );
        ob_start();
        include $errorFile;
        $response = (new Response())->html(ob_get_clean(), 500);
    } else {
        $response = Response::error($debug ? $e->getMessage() : '服务器内部错误', 500);
    }
}

$response->send();

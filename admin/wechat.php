<?php
declare(strict_types=1);

// Private server-to-server endpoint. Never route it through the public admin site.
ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../core/EnvConfig.php';
$key = (string) (getenv('WF_WECHAT_BRIDGE_KEY') ?: EnvConfig::get('WF_WECHAT_BRIDGE_KEY', ''));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || strlen($key) < 32
    || !hash_equals($key, (string) ($_SERVER['HTTP_X_WF_BRIDGE'] ?? ''))) {
    http_response_code(404);
    exit;
}
try {
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../core/modules/Logging/Logger.php';
    require_once __DIR__ . '/../core/ConfigLoader.php';
    require_once __DIR__ . '/../core/modules/AdminSecurity/WechatAdministrator.php';
    $appId = (string) EnvConfig::get('WECHAT_APP_ID', '');
    $rowId = (string) (getenv('WF_WECHAT_ADMIN_ROW_ID') ?: EnvConfig::get('WF_WECHAT_ADMIN_ROW_ID', ''));
    if ($appId === '' || $appId !== ($_POST['appid'] ?? null)
        || ($rowId !== '' && !filter_var($rowId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
        throw new RuntimeException('Invalid configuration');
    }
    $admin = WechatAdministrator::current(Database::getInstance(), (int) $rowId);
    $result = [];
    if ($admin !== '' && ($_POST['action'] ?? '') === 'exchange' && is_string($_POST['code'] ?? null)) {
        $result = WechatAdministrator::exchange($admin, Auth::verifiedWechatAdmin($_POST['code']), $key);
    } elseif ($admin !== '' && ($_POST['action'] ?? '') === 'check'
        && hash_equals(WechatAdministrator::subject($admin, $key), (string) ($_POST['subject'] ?? ''))) {
        $result = ['active' => true];
    }
    http_response_code($result ? 200 : 403);
    echo json_encode($result);
} catch (Throwable $error) {
    http_response_code(503);
    echo '{}';
}

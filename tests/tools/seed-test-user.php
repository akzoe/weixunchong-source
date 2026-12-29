#!/usr/bin/env php
<?php
/**
 * Seed the DEBUG_AUTO_LOGIN wx_users identity for local test/E2E runs.
 *
 * Usage:
 *   APP_CONFIG_PATH="$(pwd)/.env.php.test" php tests/tools/seed-test-user.php
 *   php tests/tools/seed-test-user.php --openid=oTestOpenid0123456789abcdef
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}

function usage(): string
{
    return "Usage: php tests/tools/seed-test-user.php [--config=/path/.env.php.test] [--openid=OPENID] [--username=NAME]\n";
}

function fail(string $message, int $code): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

$options = getopt('', ['config:', 'openid:', 'username:', 'help']);
if (isset($options['help'])) {
    echo usage();
    exit(0);
}

$configPath = (string)($options['config'] ?? getenv('APP_CONFIG_PATH') ?: ($root . '/.env.php.test'));
if ($configPath === '' || !is_file($configPath)) {
    fail('missing test config: ' . $configPath . PHP_EOL . usage(), 1);
}

putenv('APP_CONFIG_PATH=' . $configPath);

$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
require_once $root . '/core/EnvConfig.php';
require_once $root . '/core/modules/Logging/Logger.php';
require_once $root . '/core/Database.php';

$config = EnvConfig::all();
$dbName = (string)($config['DB_NAME'] ?? '');
if (!preg_match('/_test$/', $dbName)) {
    fail('refuse to seed wx_users in non-test database: ' . ($dbName !== '' ? $dbName : '<empty>'), 3);
}

$openid = trim((string)($options['openid'] ?? ($config['TEST_OPENID'] ?? '')));
if ($openid === '') {
    fail('TEST_OPENID is required for local auto-login', 4);
}
if (strlen($openid) > 64) {
    fail('openid is too long for wx_users.openid', 5);
}

$username = trim((string)($options['username'] ?? 'E2E User'));
if ($username === '') {
    $username = 'E2E User';
}
$username = mb_substr($username, 0, 64, 'UTF-8');

$db = Database::getInstance();
$db->executeTestSql(
    "INSERT INTO wx_users (openid, username, avatar_url, registration_time, last_visit_time)
     VALUES (?, ?, '', NOW(), NOW())
     ON DUPLICATE KEY UPDATE username = VALUES(username), last_visit_time = VALUES(last_visit_time)",
    [$openid, $username]
);

$row = $db->getRow('SELECT id, openid, username, last_visit_time FROM wx_users WHERE openid = ?', [$openid]);

echo json_encode([
    'success' => true,
    'db_name' => $dbName,
    'openid' => $openid,
    'user_id' => isset($row['id']) ? (int)$row['id'] : null,
    'username' => (string)($row['username'] ?? $username),
    'last_visit_time' => (string)($row['last_visit_time'] ?? ''),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

'use strict';

const path = require('path');
const { spawnSync } = require('./php-runtime-helper');

const APP_ROOT = path.resolve(__dirname, '../..');
const DEFAULT_ADMIN_OPENID = process.env.TEST_ADMIN_OPENID || 'oE2EAdmin0123456789abcdef';
const DEFAULT_TICKET_SECRET = process.env.TEST_DASHBOARD_TICKET_SECRET || process.env.DASHBOARD_TICKET_SECRET || 'test_dashboard_ticket_secret';

function configuredAdminUsername() {
    const configPath = process.env.TEST_APP_CONFIG_PATH || path.join(APP_ROOT, '.env.php.test');
    const script = `
if (is_file('${configPath.replace(/'/g, "'\\''")}')) {
    putenv('APP_CONFIG_PATH=${configPath.replace(/'/g, "'\\''")}');
}
require_once '${APP_ROOT}/core/EnvConfig.php';
\$config = require '${APP_ROOT}/admin/config/config.php';
echo (string)(\$config['auth']['username'] ?? '');
`;
    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) {
        return '';
    }
    return result.stdout.trim();
}

const DEFAULT_ADMIN_USERNAME = process.env.TEST_DASHBOARD_ADMIN_USERNAME || process.env.SNAPSHOT_TEST_USERNAME || configuredAdminUsername() || 'explicit_test_admin';
const DEFAULT_ADMIN_PASSWORD = process.env.TEST_DASHBOARD_ADMIN_PASSWORD || 'explicit_test_password';

function assertSafeE2eTarget(baseUrl) {
    if (/weixunchong\.com/i.test(baseUrl) && !process.env.TEST_ALLOW_PROD_E2E) {
        throw new Error('拒绝对生产域名运行管理后台 E2E；如确需人工验证，请显式设置 TEST_ALLOW_PROD_E2E=1');
    }
}

function ensureAdminUser(openid = DEFAULT_ADMIN_OPENID) {
    const configPath = process.env.TEST_APP_CONFIG_PATH || path.join(APP_ROOT, '.env.php.test');
    const script = `
putenv('APP_CONFIG_PATH=${configPath.replace(/'/g, "'\\''")}');
require_once '${APP_ROOT}/core/EnvConfig.php';
require_once '${APP_ROOT}/core/modules/Logging/Logger.php';
require_once '${APP_ROOT}/core/Database.php';
$config = EnvConfig::all();
$dbName = (string)($config['DB_NAME'] ?? '');
$isTestDb = (bool) preg_match('/_test$/', $dbName);
if (!$isTestDb && getenv('TEST_ALLOW_NON_TEST_DB') !== '1') {
    fwrite(STDERR, 'refuse to seed non-test database: ' . $dbName . PHP_EOL);
    exit(3);
}
$db = Database::getInstance();
$openid = '${openid.replace(/'/g, "'\\''")}';
if (!$isTestDb) {
    if (!preg_match('/^oE2EAdmin[A-Za-z0-9_-]+$/', $openid)) {
        fwrite(STDERR, 'refuse non-test seed for non-synthetic openid' . PHP_EOL);
        exit(4);
    }
    if ($db->getRow('SELECT id FROM wx_users WHERE openid = ?', [$openid])) {
        fwrite(STDERR, 'refuse to overwrite existing non-test user: ' . $openid . PHP_EOL);
        exit(5);
    }
    $db->executeTestSql(
        "INSERT INTO wx_users (openid, username, avatar_url, admin_role) VALUES (?, 'E2E Admin', '', 'admin')",
        [$openid]
    );
} else {
    $db->executeTestSql(
        "INSERT INTO wx_users (openid, username, avatar_url, admin_role) VALUES (?, 'E2E Admin', '', 'admin') ON DUPLICATE KEY UPDATE username = VALUES(username), admin_role = VALUES(admin_role)",
        [$openid]
    );
}
echo json_encode(['openid' => '${openid.replace(/'/g, "'\\''")}']);
`;

    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) {
        throw new Error(`seed admin user failed: ${result.stderr || result.stdout}`);
    }
    return openid;
}

function cleanupAdminUser(openid = DEFAULT_ADMIN_OPENID) {
    const configPath = process.env.TEST_APP_CONFIG_PATH || path.join(APP_ROOT, '.env.php.test');
    const script = `
putenv('APP_CONFIG_PATH=${configPath.replace(/'/g, "'\\''")}');
require_once '${APP_ROOT}/core/EnvConfig.php';
require_once '${APP_ROOT}/core/modules/Logging/Logger.php';
require_once '${APP_ROOT}/core/Database.php';
$config = EnvConfig::all();
$dbName = (string)($config['DB_NAME'] ?? '');
$isTestDb = (bool) preg_match('/_test$/', $dbName);
if (!$isTestDb && getenv('TEST_ALLOW_NON_TEST_DB') !== '1') {
    fwrite(STDERR, 'refuse to clean non-test database: ' . $dbName . PHP_EOL);
    exit(3);
}
$db = Database::getInstance();
$openid = '${openid.replace(/'/g, "'\\''")}';
if (!$isTestDb && !preg_match('/^oE2EAdmin[A-Za-z0-9_-]+$/', $openid)) {
    fwrite(STDERR, 'refuse non-test cleanup for non-synthetic openid' . PHP_EOL);
    exit(4);
}
$db->executeTestSql("DELETE FROM wx_users WHERE openid = ? AND username = 'E2E Admin'", [$openid]);
echo json_encode(['cleaned_openid' => '${openid.replace(/'/g, "'\\''")}']);
`;

    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) {
        throw new Error(`cleanup admin user failed: ${result.stderr || result.stdout}`);
    }
}

function dashboardTicketQuery(openid = DEFAULT_ADMIN_OPENID, secret = DEFAULT_TICKET_SECRET) {
    const configPath = process.env.TEST_APP_CONFIG_PATH || path.join(APP_ROOT, '.env.php.test');
    const script = `
putenv('APP_CONFIG_PATH=${configPath.replace(/'/g, "'\\''")}');
putenv('DASHBOARD_TICKET_SECRET=${secret.replace(/'/g, "'\\''")}');
require_once '${APP_ROOT}/core/EnvConfig.php';
require_once '${APP_ROOT}/core/modules/AdminTicket/DashboardTicket.php';
echo DashboardTicket::sign('${openid.replace(/'/g, "'\\''")}');
`;

    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) {
        throw new Error(`dashboard ticket sign failed: ${result.stderr || result.stdout}`);
    }
    const query = result.stdout.trim();
    if (!query || !query.includes('dt_k=')) {
        throw new Error('dashboard ticket sign returned an invalid one-time query');
    }
    return query;
}

function appendQuery(url, query) {
    const separator = url.includes('?') ? '&' : '?';
    return `${url}${separator}${query}`;
}

module.exports = {
    DEFAULT_ADMIN_OPENID,
    DEFAULT_TICKET_SECRET,
    DEFAULT_ADMIN_USERNAME,
    DEFAULT_ADMIN_PASSWORD,
    assertSafeE2eTarget,
    ensureAdminUser,
    cleanupAdminUser,
    dashboardTicketQuery,
    appendQuery,
};

<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../admin/DashboardController.php';
require_once __DIR__ . '/../../admin/controllers/RefundController.php';

/**
 * W6-C (2026-05-11) 实时角色复核测试。
 *
 * 关注 DashboardController::recheckAdminRoleLive() 在生产环境（非 testing 豁免）下的行为：
 *   1) password session 用户名匹配配置管理员 → 通过
 *   2) password session 用户名不匹配配置管理员 → 403 + session 销毁
 *   3) legacy session 缺 admin_openid → 401 + session 销毁
 *   4) legacy openid 在 wx_users 中 admin_role≠'admin' → 403 + session 销毁
 *   5) legacy openid 在 wx_users 中 admin_role='admin' → 通过
 *
 * 通过反射直调 protected 方法，避开 CSRF / sec_password 链路；HTTP response code 由
 * PHPUnit runtime 接管（CLI 环境下 http_response_code 不会真的写头），output buffer 捕获 JSON 体断言。
 */
final class DashboardRecheckAdminRoleTest extends IntegrationTestCase
{
    /** @var ReflectionMethod */
    private $recheck;

    /** @var RefundController */
    private $controller;

    private string $envBackup = '';
    private string $dashboardConfigPathBackup = '';
    private string $dashboardConfigPath = '';
    private string $testOpenid = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->db)) {
            return;
        }

        $this->dashboardConfigPathBackup = (string) getenv('DASHBOARD_CONFIG_PATH');
        $this->dashboardConfigPath = APP_ROOT . '/tmp/20260610_dashboard_recheck_config.php';
        if (!is_dir(dirname($this->dashboardConfigPath))) {
            mkdir(dirname($this->dashboardConfigPath), 0777, true);
        }
        file_put_contents(
            $this->dashboardConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'phpunit_explicit_admin', 'password_hash' => '" . password_hash('phpunit_admin_pass', PASSWORD_BCRYPT) . "'], 'auth' => ['secondary_password_hash' => '']];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->dashboardConfigPath);
        DashboardConfig::reload();

        // ⚠️ 顺序敏感：DashboardController::__construct() 会先调 requireAdminRole()，
        //    它在 testing 下豁免、在 production 下读 $_SESSION['admin_role']；
        //    我们要测的是 recheckAdminRoleLive 而非 requireAdminRole，因此**先**在 testing
        //    env 下完成构造，**再**切到 production，让单测精准命中 recheck 分支。
        $this->envBackup = (string) getenv('APP_ENV');
        EnvConfig::override('ENV', 'testing');
        $this->resetConfigCache();
        $this->controller = new RefundController();
        putenv('APP_ENV=production');
        EnvConfig::override('ENV', 'production');
        $this->resetConfigCache();

        $ref = new ReflectionClass(DashboardController::class);
        $this->recheck = wxc_test_accessible($ref->getMethod('recheckAdminRoleLive'));

        $this->testOpenid = 'oW6C_test_' . bin2hex(random_bytes(4));
        $_SESSION = [];
        $_POST = [];

        // 清理可能残留的测试用户
        $this->db->executeTestSql("DELETE FROM wx_users WHERE openid LIKE 'oW6C_test_%'");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeTestSql("DELETE FROM wx_users WHERE openid LIKE 'oW6C_test_%'");
        }
        $_SESSION = [];
        $_POST = [];
        if ($this->envBackup === '') {
            putenv('APP_ENV');
        } else {
            putenv('APP_ENV=' . $this->envBackup);
        }
        if ($this->dashboardConfigPathBackup === '') {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->dashboardConfigPathBackup);
        }
        if ($this->dashboardConfigPath !== '' && is_file($this->dashboardConfigPath)) {
            unlink($this->dashboardConfigPath);
        }
        EnvConfig::reload();
        DashboardConfig::reload();
        $this->resetConfigCache();
        parent::tearDown();
    }

    private function callRecheck(): array
    {
        ob_start();
        $ok = (bool) $this->recheck->invoke($this->controller);
        $body = ob_get_clean() ?: '';
        $decoded = json_decode($body, true);
        return ['ok' => $ok, 'body' => is_array($decoded) ? $decoded : []];
    }

    public function test_session_missing_admin_openid_returns_401_and_destroys_session(): void
    {
        $_SESSION['admin_logged_in'] = true;
        // 不设置 admin_openid
        $r = $this->callRecheck();
        $this->assertFalse($r['ok']);
        $this->assertSame('会话异常，请重新登录', $r['body']['message'] ?? '');
        $this->assertFalse($r['body']['success'] ?? true);
        $this->assertEmpty($_SESSION, 'malformed session must be wiped so reload can reach the login gate');
    }

    public function test_password_session_matching_configured_admin_passes(): void
    {
        $config = DashboardConfig::reload();
        $configuredUsername = (string) ($config['auth']['username'] ?? '');

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = $configuredUsername;
        $_SESSION['admin_password_hash_fp'] = DashboardConfig::passwordHashFingerprint();

        $r = $this->callRecheck();
        $this->assertTrue($r['ok']);
        $this->assertSame($configuredUsername, $_SESSION['admin_username'] ?? '');
    }

    public function test_password_session_rejects_rotated_password_hash_fingerprint(): void
    {
        $config = DashboardConfig::reload();
        $configuredUsername = (string) ($config['auth']['username'] ?? '');

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = $configuredUsername;
        $_SESSION['admin_password_hash_fp'] = hash('sha256', 'stale-password-hash');

        $r = $this->callRecheck();
        $this->assertFalse($r['ok']);
        $this->assertSame('权限已变更，请重新登录', $r['body']['message'] ?? '');
        $this->assertEmpty($_SESSION, 'password session with stale hash fingerprint must be wiped');
    }

    public function test_password_session_rejects_missing_hash_fingerprint(): void
    {
        $config = DashboardConfig::reload();
        $configuredUsername = (string) ($config['auth']['username'] ?? '');

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = $configuredUsername;

        $r = $this->callRecheck();
        $this->assertFalse($r['ok']);
        $this->assertSame('权限已变更，请重新登录', $r['body']['message'] ?? '');
        $this->assertEmpty($_SESSION, 'password session without hash fingerprint must be wiped');
    }

    public function test_password_session_mismatching_configured_admin_is_destroyed(): void
    {
        $config = DashboardConfig::reload();
        $configuredUsername = (string) ($config['auth']['username'] ?? 'disabled-admin');

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = $configuredUsername . '_other';

        $r = $this->callRecheck();
        $this->assertFalse($r['ok']);
        $this->assertSame('权限已变更，请重新登录', $r['body']['message'] ?? '');
        $this->assertEmpty($_SESSION, 'password session with mismatched admin username must be wiped');
    }

    public function test_role_demoted_in_db_returns_403_and_destroys_session(): void
    {
        // 写一条 wx_users 行，admin_role 非 admin
        $this->db->insert('wx_users', [
            'openid'     => $this->testOpenid,
            'admin_role' => 'auditor',
        ]);

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_openid'] = $this->testOpenid;
        $_SESSION['admin_role'] = 'admin'; // 旧 session 缓存

        $r = $this->callRecheck();
        $this->assertFalse($r['ok']);
        $this->assertSame('权限已变更，请重新登录', $r['body']['message'] ?? '');
        $this->assertEmpty($_SESSION, 'session must be wiped on demotion');
    }

    public function test_role_still_admin_in_db_passes(): void
    {
        $this->db->insert('wx_users', [
            'openid'     => $this->testOpenid,
            'admin_role' => 'admin',
        ]);

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_openid'] = $this->testOpenid;
        $_SESSION['admin_role'] = 'admin';

        $r = $this->callRecheck();
        $this->assertTrue($r['ok']);
        $this->assertSame('', json_encode($r['body']) === '[]' ? '' : 'unexpected body');
        $this->assertSame($this->testOpenid, $_SESSION['admin_openid'] ?? '', 'session must be preserved on success');
    }

    public function test_unknown_openid_treated_as_demotion(): void
    {
        // 不插 wx_users，模拟 admin 账号被删
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_openid'] = 'oW6C_test_unknown_' . bin2hex(random_bytes(4));
        $_SESSION['admin_role'] = 'admin';

        $r = $this->callRecheck();
        $this->assertFalse($r['ok']);
        $this->assertSame('权限已变更，请重新登录', $r['body']['message'] ?? '');
        $this->assertEmpty($_SESSION, 'unknown openid → session wiped');
    }
}

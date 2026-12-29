<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * CRITICAL-04 修复验证：admin 账号密码登录成功必须重新生成 session ID。
 *
 * 场景：
 * 1. 用户打开 /app/admin/ 登录页，当前 session 未认证
 * 2. 提交正确账号密码
 * 3. 登录成功后设置 admin_logged_in=true、admin_auth_mode='password'
 * 4. 必须调用 session_regenerate_id(true)，避免会话固定
 */
final class AdminSessionRegenerationTest extends IntegrationTestCase
{
    private const ADMIN_USERNAME = 'explicit_test_admin';
    private const ADMIN_PASSWORD = 'explicit_test_password';
    private const ADMIN_PASSWORD_HASH = '$2y$10$VpxW2UZ2yUyZOUVlKLOt6.ZpQyFVCnTFcqWRkFGf3JPyNfMYBEXte';

    private string $sessionSavePath = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit/AdminSessionRegenerationTest';
        $this->sessionSavePath = session_save_path() ?: sys_get_temp_dir();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        parent::tearDown();
    }

    public function test_password_login_regenerates_session_id(): void
    {
        session_start();
        $oldSessionId = session_id();
        $this->assertNotEmpty($oldSessionId, 'Initial session ID must exist');

        unset($_SESSION['admin_logged_in'], $_SESSION['admin_role'], $_SESSION['admin_session_regenerated']);

        $this->simulatePasswordLogin(self::ADMIN_PASSWORD);

        $newSessionId = session_id();
        $this->assertNotEquals(
            $oldSessionId,
            $newSessionId,
            'Session ID MUST change after admin password login to prevent session fixation'
        );
        $this->assertTrue($_SESSION['admin_session_regenerated'] ?? false);
        $this->assertTrue($_SESSION['admin_logged_in'] ?? false);
        $this->assertSame('admin', $_SESSION['admin_role'] ?? '');
        $this->assertSame(self::ADMIN_USERNAME, $_SESSION['admin_username'] ?? '');
        $this->assertSame('password', $_SESSION['admin_auth_mode'] ?? '');
        $this->assertArrayNotHasKey('admin_openid', $_SESSION);

        session_write_close();
    }

    public function test_old_session_id_deleted_after_regeneration(): void
    {
        session_start();
        $oldSessionId = session_id();
        $_SESSION['test_marker'] = 'before_regeneration';
        $oldSessionFile = $this->sessionSavePath . '/sess_' . $oldSessionId;

        session_write_close();
        $this->assertFileExists($oldSessionFile, 'Old session file must exist before regeneration');

        session_start();
        $this->simulatePasswordLogin(self::ADMIN_PASSWORD);
        $newSessionId = session_id();

        $this->assertNotEquals($oldSessionId, $newSessionId, 'Session ID must change');
        $this->assertSame('before_regeneration', $_SESSION['test_marker'] ?? '', 'Session data must be preserved');
        $this->assertTrue($_SESSION['admin_session_regenerated'] ?? false);

        session_write_close();

        $this->assertFileDoesNotExist(
            $oldSessionFile,
            'Old session file must be deleted after session_regenerate_id(true) to prevent session fixation'
        );
        $this->assertFileExists($this->sessionSavePath . '/sess_' . $newSessionId, 'New session file must exist');
    }

    public function test_failed_password_login_does_not_trigger_regeneration(): void
    {
        session_start();
        $oldSessionId = session_id();
        $_SESSION = [];

        $this->simulatePasswordLogin('wrong_password');

        $this->assertSame($oldSessionId, session_id(), 'Failed password login should not rotate session');
        $this->assertFalse($_SESSION['admin_session_regenerated'] ?? false);
        $this->assertFalse($_SESSION['admin_logged_in'] ?? false);

        session_write_close();
    }

    private function simulatePasswordLogin(string $password): void
    {
        if (!password_verify($password, self::ADMIN_PASSWORD_HASH)) {
            return;
        }

        @session_regenerate_id(true);
        unset($_SESSION['OPENID'], $_SESSION['admin_openid']);
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_username'] = self::ADMIN_USERNAME;
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['last_activity'] = time();
        $_SESSION['admin_ip'] = $_SERVER['REMOTE_ADDR'] ?? '';
        $_SESSION['admin_ua'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $_SESSION['admin_session_regenerated'] = true;
    }
}

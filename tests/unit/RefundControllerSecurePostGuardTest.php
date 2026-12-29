<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/Database.php';
require_once APP_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/admin/controllers/RefundController.php';

/**
 * RefundController::review() 的 secure-post 守卫契约。
 *
 * 动作第一行是 `if (!$this->validateSecurePost('sec_password')) { return; }`：
 * 守卫通过时必须继续执行（此处以非空 JSON 响应为探针），
 * 守卫被反转（! 移除）时会静默 return —— 本测试钉死该行为差异。
 */
final class RefundControllerSecurePostGuardTest extends TestCase
{
    private string $configPath = '';
    /** @var string|false */
    private $previousConfigPath;
    private $previousDbInstance;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        $this->configPath = APP_ROOT . '/tmp/refund_guard_config_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(
            $this->configPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'admin', 'password_hash' => "
            . var_export(password_hash('admin-pw', PASSWORD_BCRYPT), true)
            . "], 'auth' => ['secondary_password_hash' => "
            . var_export(password_hash('guard-pw', PASSWORD_BCRYPT), true)
            . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->configPath);
        DashboardConfig::reload();

        $instance = new ReflectionProperty(Database::class, 'instance');
        $instance->setAccessible(true);
        $this->previousDbInstance = $instance->getValue();
        $instance->setValue(null, new RecordingFakeDatabase(null));

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION = [
            'admin_auth_mode' => 'password',
            'admin_username' => 'admin',
            'admin_role' => 'admin',
            'admin_password_hash_fp' => DashboardConfig::passwordHashFingerprint(),
            'CSRF_TOKEN' => 'guard-csrf-token',
            'CSRF_TOKEN_TIME' => time(),
        ];
        $_POST = [
            'csrf_token' => 'guard-csrf-token',
            'sec_password' => 'guard-pw',
        ];
    }

    protected function tearDown(): void
    {
        $instance = new ReflectionProperty(Database::class, 'instance');
        $instance->setAccessible(true);
        $instance->setValue(null, $this->previousDbInstance);

        if ($this->previousConfigPath === false) {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        }
        DashboardConfig::reload();
        if ($this->configPath !== '' && is_file($this->configPath)) {
            unlink($this->configPath);
        }
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        parent::tearDown();
    }

    public function testReviewProceedsToRequestValidationWhenSecurePostPasses(): void
    {
        $controller = new RefundController();
        ob_start();
        try {
            $controller->review();
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertNotSame('', $output, '守卫通过时动作必须产生 JSON 响应而不是静默返回');
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('success', $decoded);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/DashboardController.php';

/** A locked secondary challenge must not accept another guess, even a correct one. */
final class AdminSecondaryPasswordThrottleTest extends TestCase
{
    private string $configPath;
    private $previousConfigPath;
    private array $savedPost;
    private array $savedSession;
    private array $savedServer;

    protected function setUp(): void
    {
        $this->savedPost = $_POST;
        $this->savedSession = $_SESSION ?? [];
        $this->savedServer = $_SERVER;
        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        $this->configPath = tempnam(sys_get_temp_dir(), 'wxc-secondary-boundary-');
        file_put_contents($this->configPath, '<?php return ' . var_export([
            'auth' => ['secondary_password_hash' => password_hash('correct-test-password', PASSWORD_BCRYPT, ['cost' => 4])],
        ], true) . ';');
        putenv('DASHBOARD_CONFIG_PATH=' . $this->configPath);
        $_SESSION = ['admin_auth_mode' => 'password', 'admin_username' => 'boundary-admin', 'admin_role' => 'admin'];
        $_SERVER['REMOTE_ADDR'] = '192.0.2.71';
        wxc_test_reset_rate_state();
    }

    protected function tearDown(): void
    {
        putenv($this->previousConfigPath === false ? 'DASHBOARD_CONFIG_PATH' : 'DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        unlink($this->configPath);
        $_POST = $this->savedPost;
        $_SESSION = $this->savedSession;
        $_SERVER = $this->savedServer;
        wxc_test_reset_rate_state();
    }

    private function controller(): DashboardController
    {
        return new class extends DashboardController {
            public int $lastStatus = 0;
            public string $lastMessage = '';
            public function __construct() {}
            public function verify(bool $form): bool {
                return $form ? $this->verifySecondaryPasswordForm('/app/admin/') : $this->verifySecondaryPassword();
            }
            protected function json(array $data, int $statusCode = 200): void {
                $this->lastStatus = $statusCode;
                $this->lastMessage = (string) ($data['message'] ?? '');
            }
            protected function flashAndRedirect(string $url, ?string $error = null, ?string $success = null): void {
                $this->lastMessage = (string) $error;
            }
        };
    }

    public static function modes(): array { return ['json' => [false], 'form' => [true]]; }

    /** @dataProvider modes */
    public function testExhaustedFailureBudgetBlocksCorrectPasswordToo(bool $form): void
    {
        $controller = $this->controller();
        $_POST = ['sec_password' => 'incorrect'];
        for ($i = 0; $i < 5; $i++) { self::assertFalse($controller->verify($form)); }
        $_POST = ['sec_password' => 'correct-test-password'];
        self::assertFalse($controller->verify($form));
        self::assertStringContainsString('次数过多', $controller->lastMessage);
        if (!$form) { self::assertSame(429, $controller->lastStatus); }
    }

    /** @dataProvider modes */
    public function testSuccessfulOperationsDoNotConsumeFailureBudget(bool $form): void
    {
        $controller = $this->controller();
        $_POST = ['sec_password' => 'correct-test-password'];
        for ($i = 0; $i < 8; $i++) { self::assertTrue($controller->verify($form)); }
        $_POST = ['sec_password' => 'incorrect'];
        self::assertFalse($controller->verify($form));
        self::assertStringContainsString('验证失败', $controller->lastMessage);
    }

    /** @dataProvider modes */
    public function testGlobalFailureBudgetCannotBeBypassedByChangingAdministrator(bool $form): void
    {
        $controller = $this->controller();
        $_POST = ['sec_password' => 'incorrect'];
        for ($i = 0; $i < 20; $i++) {
            $_SESSION['admin_username'] = 'boundary-admin-' . $i;
            self::assertFalse($controller->verify($form));
        }
        $_SESSION['admin_username'] = 'boundary-admin-fresh';
        $_POST = ['sec_password' => 'correct-test-password'];
        self::assertFalse($controller->verify($form));
        self::assertStringContainsString('次数过多', $controller->lastMessage);
    }

    public function testUnavailableRateStorageFailsClosed(): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, 'storageDir'));
        $previous = $property->getValue(null);
        // The config is a regular file, not a directory: this cannot affect the
        // real rate store and reproduces an unavailable backend deterministically.
        $property->setValue(null, $this->configPath . '/');
        try {
            $_POST = ['sec_password' => 'correct-test-password'];
            $controller = $this->controller();
            self::assertFalse($controller->verify(false));
            self::assertSame(429, $controller->lastStatus);
        } finally {
            $property->setValue(null, $previous);
        }
    }
}

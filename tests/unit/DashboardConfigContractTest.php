<?php

use PHPUnit\Framework\TestCase;

final class DashboardConfigContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    private string $previousConfigPath = '';
    private string $tmpConfigPath = '';

    protected function setUp(): void
    {
        $this->previousConfigPath = (string) getenv('DASHBOARD_CONFIG_PATH');
        $tmpDir = self::REPO_ROOT . '/tmp';
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0777, true);
        }
        $this->tmpConfigPath = $tmpDir . '/20260511_050400_dashboard_config_missing_base_path.php';
        file_put_contents($this->tmpConfigPath, "<?php\nreturn ['auth' => ['secondary_password_hash' => '']];\n");
    }

    protected function tearDown(): void
    {
        if ($this->previousConfigPath !== '') {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        } else {
            putenv('DASHBOARD_CONFIG_PATH');
        }
        if ($this->tmpConfigPath !== '' && is_file($this->tmpConfigPath)) {
            unlink($this->tmpConfigPath);
        }
    }

    public function testDefaultBasePathUsesAdminWhenConfigOmitsBasePath(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('/app/admin', $config['base_path']);
    }

    public function testPlaceholderPasswordLoginCredentialsFailClosed(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'your_admin_username', 'password_hash' => 'your_admin_password_hash']];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('', $config['auth']['username']);
        self::assertSame('', $config['auth']['password_hash']);
    }

    public function testDisabledExamplePasswordLoginCredentialsFailClosed(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        $bundledHash = 'disabled-password-hash';
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'disabled-admin', 'password_hash' => " . var_export($bundledHash, true) . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('', $config['auth']['username']);
        self::assertSame('', $config['auth']['password_hash']);
    }

    public function testExplicitPasswordLoginCredentialsArePreserved(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        $hash = password_hash('explicit_test_password', PASSWORD_BCRYPT);
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'explicit_test_admin', 'password_hash' => " . var_export($hash, true) . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('explicit_test_admin', $config['auth']['username']);
        self::assertTrue(password_verify('explicit_test_password', $config['auth']['password_hash']));
    }

    public function testPasswordLoginMatchesAcceptsExplicitCredentials(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        $hash = password_hash('explicit_test_password', PASSWORD_BCRYPT);
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'explicit_test_admin', 'password_hash' => " . var_export($hash, true) . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        DashboardConfig::reload();

        self::assertTrue(DashboardConfig::passwordLoginMatches('explicit_test_admin', 'explicit_test_password'));
        self::assertFalse(DashboardConfig::passwordLoginMatches('explicit_test_admin', 'wrong_password'));
        self::assertFalse(DashboardConfig::passwordLoginMatches('someone_else', 'explicit_test_password'));
    }

    public function testPasswordLoginMatchesFailsClosedOnDisabledExampleCredentials(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        // 登录门必须与 recheckAdminRoleLive 共用同一 fail-closed SSOT：
        // 示例用户名 'disabled-admin' 被归一化置空 → 无论口令如何都不放行。
        $bundledHash = 'disabled-password-hash';
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'disabled-admin', 'password_hash' => " . var_export($bundledHash, true) . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        DashboardConfig::reload();

        self::assertFalse(DashboardConfig::passwordLoginMatches('disabled-admin', 'any-password'));
        self::assertFalse(DashboardConfig::passwordLoginMatches('', ''));
    }

    public function testPasswordLoginMatchesFailsClosedOnPlaceholderCredentials(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => 'your_admin_username', 'password_hash' => 'your_admin_password_hash']];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        DashboardConfig::reload();

        self::assertFalse(DashboardConfig::passwordLoginMatches('your_admin_username', 'your_admin_password_hash'));
    }

    public function testLegacyAliasesOnlySupplyBasePathAndSecondaryConfirmation(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        $hash = password_hash('legacy-key-password', PASSWORD_BCRYPT);
        $secondary = password_hash('legacy-secondary', PASSWORD_BCRYPT);
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ["
            . "'DASHBOARD_BASE_PATH' => '/app/admin/legacy',"
            . "'DASHBOARD_ADMIN_USERNAME' => 'legacy_admin',"
            . "'DASHBOARD_ADMIN_PASSWORD_HASH' => " . var_export($hash, true) . ","
            . "'DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH' => " . var_export($secondary, true)
            . "];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('/app/admin/legacy', $config['base_path']);
        self::assertSame('', $config['auth']['username']);
        self::assertSame('', $config['auth']['password_hash']);
        self::assertFalse(DashboardConfig::passwordLoginMatches('legacy_admin', 'legacy-key-password'));
        self::assertSame($secondary, $config['auth']['secondary_password_hash']);
    }

    public function testPlaceholderSecondaryPasswordHashFailsClosed(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['auth' => ['secondary_password_hash' => 'your_admin_secondary_password_hash']];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('', $config['auth']['secondary_password_hash']);
    }

    public function testDefaultFallbackLoadsManagedEnvironmentConfig(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        $previous = getenv('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH');
        $hash = password_hash('fallback-secondary-password', PASSWORD_BCRYPT);
        try {
            putenv('DASHBOARD_CONFIG_PATH');
            putenv('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH=' . $hash);
            EnvConfig::resetForTesting();
            $config = DashboardConfig::reload();

            self::assertSame('/app/admin', $config['base_path']);
            self::assertSame($hash, $config['auth']['secondary_password_hash']);
        } finally {
            if ($previous === false) {
                putenv('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH');
            } else {
                putenv('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH=' . $previous);
            }
            EnvConfig::resetForTesting();
        }
    }

    public function testAdminOperationVerifiesTheConfiguredSecondaryPassword(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/AdminOpService.php';

        $hash = password_hash('explicit-secondary-password', PASSWORD_BCRYPT);
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['auth' => ['secondary_password_hash' => " . var_export($hash, true) . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);

        self::assertTrue(AdminOpService::verifySecondaryPassword('explicit-secondary-password'));
        self::assertFalse(AdminOpService::verifySecondaryPassword('wrong-secondary-password'));
        self::assertFalse(AdminOpService::verifySecondaryPassword(['explicit-secondary-password']));
        self::assertFalse(AdminOpService::verifySecondaryPassword(new stdClass()));
        self::assertFalse(AdminOpService::verifySecondaryPassword(null));
    }

    /** load() 在缓存为空时必须执行 reload；返回类型 array 不允许落出 null。 */
    public function testLoadReadsConfigWhenCacheIsEmpty(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $cache = new ReflectionProperty(DashboardConfig::class, 'cached');
        $cache->setAccessible(true);
        $cache->setValue(null, null);

        $config = DashboardConfig::load();
        self::assertIsArray($config);
        self::assertSame('/app/admin', $config['base_path']);
    }

    /** 用户名为空但配置了有效 password_hash 时，登录匹配必须 fail-closed。 */
    public function testEmptyUsernameWithValidPasswordHashNeverMatches(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        $hash = password_hash('explicit_test_password', PASSWORD_BCRYPT);
        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['snapshot_password_login' => ['enabled' => true, 'username' => '', 'password_hash' => " . var_export($hash, true) . "]];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        DashboardConfig::reload();

        self::assertFalse(
            DashboardConfig::passwordLoginMatches('', 'explicit_test_password'),
            '空用户名不得通过密码校验（拒绝 fail-open 认证）'
        );
    }

    /** 非字符串 DASHBOARD_BASE_PATH 必须强制转成字符串而不是走默认路径。 */
    public function testNonStringBasePathAliasIsCastToString(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        file_put_contents($this->tmpConfigPath, "<?php\nreturn ['DASHBOARD_BASE_PATH' => 123];\n");
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('123', $config['base_path']);
    }

    /** 顶层大写别名映射到 auth 时必须统一为字符串类型。 */
    public function testNonStringAuthAliasValueIsCastToString(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';

        file_put_contents(
            $this->tmpConfigPath,
            "<?php\nreturn ['DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH' => 12345];\n"
        );
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        $config = DashboardConfig::reload();

        self::assertSame('12345', $config['auth']['secondary_password_hash']);
    }

    private function setLoginConfig(array $config): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';
        file_put_contents($this->tmpConfigPath, "<?php\nreturn " . var_export($config, true) . ";\n");
        putenv('DASHBOARD_CONFIG_PATH=' . $this->tmpConfigPath);
        DashboardConfig::reload();
    }

    public function testOldConfigAndPartialOptInCannotActivatePasswordLogin(): void
    {
        $pair = ['username' => 'fixture-only', 'password_hash' => password_hash('local-only', PASSWORD_BCRYPT)];
        $saved = EnvConfig::all();
        try {
            EnvConfig::override('DASHBOARD_ADMIN_USERNAME', $pair['username']);
            EnvConfig::override('DASHBOARD_ADMIN_PASSWORD_HASH', $pair['password_hash']);
            foreach ([null, [], $pair, ['enabled' => true], ['enabled' => true, 'username' => 'fixture-only'],
                ['enabled' => true, 'password_hash' => $pair['password_hash']], ['enabled' => false] + $pair,
                ['enabled' => 1] + $pair, ['enabled' => 'true'] + $pair, ['enabled' => '1'] + $pair,
                ['enabled' => true, 'username' => []] + $pair, ['enabled' => true, 'password_hash' => 'invalid'] + $pair,
                ['enabled' => true, 'username' => 'your_admin_username'] + $pair] as $candidate) {
                $this->setLoginConfig(['auth' => $pair, 'snapshot_password_login' => $candidate]);
                self::assertFalse(DashboardConfig::passwordLoginMatches('fixture-only', 'local-only'));
                self::assertSame('', DashboardConfig::passwordHashFingerprint());
                self::assertSame('', DashboardConfig::load()['auth']['username']);
            }
            putenv('DASHBOARD_CONFIG_PATH');
            DashboardConfig::reload();
            self::assertFalse(DashboardConfig::passwordLoginMatches('fixture-only', 'local-only'));
            self::assertSame('', DashboardConfig::passwordHashFingerprint());
        } finally {
            EnvConfig::setForTesting($saved);
        }
    }

    public function testOptOutInvalidatesAnExistingPasswordSessionWithoutTestingExemption(): void
    {
        require_once self::REPO_ROOT . '/admin/DashboardController.php';
        $saved = EnvConfig::all();
        $session = $_SESSION ?? [];
        $server = $_SERVER;
        try {
            EnvConfig::override('ENV', 'production');
            self::assertTrue(Config::isProduction());
            $controller = new class extends DashboardController {
                public int $status = 0;
                public function __construct() {}
                public function recheck(): bool { return $this->recheckAdminRoleLive(); }
                protected function json(array $data, int $statusCode = 200): void { $this->status = $statusCode; }
            };
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $pair = ['username' => 'fixture-only', 'password_hash' => password_hash('local-only', PASSWORD_BCRYPT)];
            $this->setLoginConfig(['snapshot_password_login' => ['enabled' => true] + $pair]);
            self::assertTrue(DashboardConfig::passwordLoginMatches('fixture-only', 'local-only'));
            $fp = DashboardConfig::passwordHashFingerprint();
            self::assertNotSame('', $fp);
            $_SESSION = ['admin_auth_mode' => 'password', 'admin_username' => 'fixture-only',
                'admin_password_hash_fp' => $fp, 'admin_role' => 'admin', 'admin_logged_in' => true];
            self::assertTrue($controller->recheck());
            $this->setLoginConfig(['snapshot_password_login' => ['enabled' => false] + $pair, 'auth' => $pair]);
            self::assertSame('', DashboardConfig::passwordHashFingerprint());
            self::assertFalse($controller->recheck());
            self::assertSame(403, $controller->status);
            self::assertSame([], $_SESSION);
        } finally {
            $_SERVER = $server;
            $_SESSION = $session;
            EnvConfig::setForTesting($saved);
        }
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/subprocess.php';

/**
 * Auth 会话自举契约（2026-09-22 变异测试补缺，ledger core_modules_Authentication_Auth）。
 *
 * ensureSessionStarted() 的 MethodCallRemoval 变异在 PHPUnit 进程内不可观测
 * （setUp 已 session_start），必须在 session_status()==PHP_SESSION_NONE 的子进程中验证：
 * 每个公开入口必须在读 $_SESSION 之前启动会话——去掉后函数照常返回结果，
 * 但身份状态永远不会落到持久会话里（等价于每次都匿名）。
 */
final class AuthSessionBootTest extends TestCase
{
    private string $sessionDir = '';

    protected function setUp(): void
    {
        $this->sessionDir = APP_ROOT . '/tmp/auth_sess_' . bin2hex(random_bytes(4));
        mkdir($this->sessionDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->sessionDir !== '' && is_dir($this->sessionDir)) {
            foreach (glob($this->sessionDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($this->sessionDir);
        }
    }

    /** beginWechatOAuth 必须先启动会话再签发挑战（L71） */
    public function testBeginWechatOauthStartsSession(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
Auth::beginWechatOAuth(false, '/app/x');
echo 'STATUS=' . session_status() . '|CHALLENGE=' . (isset($_SESSION['WECHAT_OAUTH_CHALLENGE']) ? 'yes' : 'no');
PHP
        );

        self::assertSame('STATUS=2|CHALLENGE=yes', $result['stdout'], $result['stderr']);
    }

    /** consumeWechatOauthState 必须先启动会话再读挑战（L91） */
    public function testConsumeWechatOauthStateStartsSession(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
$verdict = Auth::consumeWechatOauthState('x');
echo 'STATUS=' . session_status() . '|REASON=' . $verdict['reason'];
PHP
        );

        self::assertSame('STATUS=2|REASON=missing_challenge', $result['stdout'], $result['stderr']);
    }

    /** currentIdentity 必须先启动会话再读身份（L357） */
    public function testCurrentIdentityStartsSession(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
Auth::currentIdentity();
echo 'STATUS=' . session_status();
PHP
        );

        self::assertSame('STATUS=2', $result['stdout'], $result['stderr']);
    }

    /** setRedirectUrl 必须先启动会话再写 REDIRECT_URL（L473） */
    public function testSetRedirectUrlStartsSession(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
Auth::setRedirectUrl('/app/orders');
echo 'STATUS=' . session_status() . '|REDIRECT=' . ($_SESSION['REDIRECT_URL'] ?? 'none');
PHP
        );

        self::assertSame('STATUS=2|REDIRECT=/app/orders', $result['stdout'], $result['stderr']);
    }

    /** getRedirectUrl 必须先启动会话再读 REDIRECT_URL（L483） */
    public function testGetRedirectUrlStartsSession(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
Auth::getRedirectUrl();
echo 'STATUS=' . session_status();
PHP
        );

        self::assertSame('STATUS=2', $result['stdout'], $result['stderr']);
    }

    /** ensureDebugSession 内部必须在写 $_SESSION 前启动会话（L387，DEBUG 开启时） */
    public function testEnsureDebugSessionStartsSessionWhenInjecting(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
$method = new ReflectionMethod(Auth::class, 'ensureDebugSession');
$method->setAccessible(true);
$injected = $method->invoke(null);
echo 'STATUS=' . session_status() . '|INJECTED=' . ($injected ? 'yes' : 'no');
PHP
            , true
        );

        self::assertSame('STATUS=2|INJECTED=yes', $result['stdout'], $result['stderr']);
    }

    /**
     * requireWechatAuth 必须先启动会话再读 OPENID（L39）：
     * 会话文件里已有 OPENID 时，不启动会话会把登录用户当成匿名 → 重新走 OAuth 并 exit。
     */
    public function testRequireWechatAuthLoadsExistingSessionIdentity(): void
    {
        $result = $this->runBootProbe(<<<'PHP'
session_start();
$_SESSION['OPENID'] = 'oid_stored';
session_write_close();
$_SESSION = [];

$fake = new RecordingFakeDatabase(['username' => 'active']);
$prop = new ReflectionProperty(Auth::class, 'db');
$prop->setAccessible(true);
$prop->setValue(null, $fake);

echo 'OID=' . Auth::requireWechatAuth();
PHP
            , false, true
        );

        self::assertSame('OID=oid_stored', $result['stdout'], $result['stderr']);
    }

    /**
     * @return array{stdout:string,stderr:string,code:int}
     */
    private function runBootProbe(string $body, bool $debugOn = false, bool $loadFakeDb = false): array
    {
        $debug = $debugOn ? 'true' : 'false';
        $fakeRequire = $loadFakeDb
            ? 'require ' . var_export(APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php', true) . ';'
            : '';
        $prelude = str_replace(
            ['__APP_ROOT__', '__SESS_DIR__', '__DEBUG__', '__FAKE__'],
            [var_export(APP_ROOT, true), var_export($this->sessionDir, true), $debug, $fakeRequire],
            <<<'PHP'
<?php
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
__FAKE__
EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
    'ENV' => 'testing',
    'DEBUG_MODE' => __DEBUG__,
    'DEBUG_AUTO_LOGIN' => __DEBUG__,
    'TEST_OPENID' => 'oid_boot_probe',
    'TEST_USER_ID' => 66,
    'WECHAT_APP_ID' => 'wxbootprobe',
    'WECHAT_APP_SECRET' => 'secret_bootprobe',
    'CALLBACK_URL' => 'https://example.test/app/auth/callback',
]));
Config::reload();
$authConfig = new ReflectionProperty(Auth::class, 'config');
$authConfig->setAccessible(true);
$authConfig->setValue(null, null);

session_save_path(__SESS_DIR__);
session_id('bootprobe' . substr(md5((string) mt_rand()), 0, 8));
PHP
        );

        return wxc_test_run_php($prelude . "\n" . $body . "\n");
    }
}

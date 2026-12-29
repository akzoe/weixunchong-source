<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class AuthDeletedAccountContractTest extends TestCase
{
    private ?RecordingFakeDatabase $db = null;

    protected function setUp(): void
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_start();

        $_SESSION['OPENID'] = 'deleted_openid';
        $_SESSION['USER_ID'] = 99;
        $_SESSION['user_id'] = 99;
        $_SESSION['username'] = '已注销';
        $_SESSION['_last_user_check'] = time();

        $this->db = new RecordingFakeDatabase(['id' => 99, 'username' => '已注销', 'admin_role' => 'admin']);

        $this->setAuthStatic('db', $this->db);
    }

    protected function tearDown(): void
    {
        $this->setAuthStatic('db', null);
        $this->db = null;

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    }

    public function testDeletedAccountLoginClearsIdentitySessionAndDoesNotReviveUser(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'saveUserInfo'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $result = $method->invoke(null, 'deleted_openid', ['nickname' => '新昵称']);

        self::assertFalse($result);
        self::assertArrayNotHasKey('OPENID', $_SESSION);
        self::assertArrayNotHasKey('USER_ID', $_SESSION);
        self::assertArrayNotHasKey('user_id', $_SESSION);
        self::assertArrayNotHasKey('username', $_SESSION);
        self::assertSame([], $this->db->updates);
        self::assertSame([], $this->db->inserts);
    }

    public function testCurrentIdentityClearsDeletedAccountSession(): void
    {
        $_SESSION['OPENID'] = 'deleted_openid';
        $_SESSION['USER_ID'] = 99;
        $_SESSION['user_id'] = 99;
        $_SESSION['user_phone'] = '13900139000';
        $_SESSION['username'] = '已注销';

        $identity = Auth::currentIdentity();

        self::assertNull($identity['openid']);
        self::assertNull($identity['phone']);
        self::assertFalse($identity['has_identity']);
        self::assertArrayNotHasKey('OPENID', $_SESSION);
        self::assertArrayNotHasKey('user_phone', $_SESSION);
    }

    public function testGetCurrentOpenIdClearsDeletedAccountSession(): void
    {
        $_SESSION['OPENID'] = 'deleted_openid';
        $_SESSION['USER_ID'] = 99;
        $_SESSION['user_phone'] = '13900139000';

        self::assertNull(Auth::getCurrentOpenId());
        self::assertArrayNotHasKey('OPENID', $_SESSION);
        self::assertArrayNotHasKey('user_phone', $_SESSION);
    }

    public function testCurrentOpenIdFailsClosedWhenUserLookupThrows(): void
    {
        $_SESSION['OPENID'] = 'active_but_unverified_openid';
        $_SESSION['USER_ID'] = 100;
        $_SESSION['user_id'] = 100;
        $this->setAuthStatic('db', new RecordingFakeDatabase(static function () {
            throw new Exception('simulated database outage');
        }));

        self::assertNull(Auth::getCurrentOpenId());
        self::assertArrayNotHasKey('OPENID', $_SESSION);
    }

    public function testDeletedAccountCannotKeepAdminRole(): void
    {
        self::assertSame('', Auth::getAdminRoleForOpenId('deleted_openid'));
    }

    public function testRequireWechatAuthRechecksExistingOpenIdBeforeIntervalShortcut(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/Authentication/Auth.php');

        self::assertStringContainsString('if (!self::isActiveSessionOpenId((string) $_SESSION[\'OPENID\']))', $source);
        self::assertStringContainsString('header(\'Location: \' . self::beginWechatOAuth', $source);
    }


    public function testWechatUserInfoLogContextMasksOpenid(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/core/modules/Authentication/Auth.php');

        self::assertStringContainsString('LogSanitizer::mask($openid, \'openid\')', $source);
        self::assertStringNotContainsString('getWechatUserInfo(openid:{$openid})', $source);
    }

    public function testAuthCallbackRecoveryActionsMatchTheAvailableIdentityCapability(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/AuthController.php');

        self::assertStringContainsString("'primaryActionUrl' => '/app/login'", $source);
        self::assertStringContainsString("'primaryActionLabel' => '重新登录'", $source);
        self::assertStringContainsString("'secondaryActionUrl' => '/app/public/legal/agreement.html#contact'", $source);
        self::assertStringNotContainsString("'desc' => '无法重新登录；如需协助请联系客服。',\n                ])->status(403)", $source);
    }

    private function setAuthStatic(string $name, $value): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(Auth::class, $name));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, $value);
    }
}

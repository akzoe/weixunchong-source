<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * Auth.php 边界条件测试
 *
 * 测试重点：
 * - 浮点数精度（时间计算）
 * - 空字符串/null 处理
 * - 数组边界条件
 * - 整数溢出边界
 * - 字符串长度限制
 * - 安全边界（认证相关）
 */
final class AuthBoundaryTest extends TestCase
{
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';

        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_test',
            'WECHAT_APP_SECRET' => 'secret',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        $this->resetAuthStatic('config', null);

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_start();
    }

    protected function tearDown(): void
    {
        $this->resetAuthStatic('db', null);
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetAuthStatic('config', null);

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    }

    // ── 1. 时间计算边界（第 103-104 行） ──

    public function testStateValidationHandlesNegativeIssuedAt(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = ['state' => 'expected', 'issued_at' => -1, 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('expected');

        self::assertFalse($result['valid']);
        self::assertSame('expired_state', $result['reason']);
    }

    public function testStateValidationHandlesZeroIssuedAt(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = ['state' => 'expected', 'issued_at' => 0, 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('expected');

        self::assertFalse($result['valid']);
        self::assertSame('expired_state', $result['reason']);
    }

    public function testStateValidationHandlesMissingIssuedAt(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = ['state' => 'expected', 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('expected');

        self::assertFalse($result['valid']);
        self::assertSame('missing_challenge', $result['reason']);
    }

    public function testStateValidationHandlesNonNumericIssuedAt(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = ['state' => 'expected', 'issued_at' => 'invalid', 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('expected');

        self::assertFalse($result['valid']);
        self::assertSame('expired_state', $result['reason']);
    }

    // ── 2. 数组边界条件（第 183、251 行） ──

    public function testGetAdminRoleForOpenIdHandlesNullRow(): void
    {
        $db = new RecordingFakeDatabase(null);
        $this->resetAuthStatic('db', $db);

        $result = Auth::getAdminRoleForOpenId('nonexistent_openid');

        self::assertSame('', $result);
    }

    public function testSaveUserInfoHandlesNullExistingUser(): void
    {
        $db = new RecordingFakeDatabase(null);
        $db->nextInsertId = 777;
        $this->resetAuthStatic('db', $db);

        $result = $this->invokeSaveUserInfo('new_openid', []);

        self::assertTrue($result);
        self::assertCount(1, $db->inserts);
        self::assertSame([], $db->updates);
    }

    // ── 3. 空字符串处理（第 335 行） ──

    public function testGetAdminRoleForOpenIdHandlesEmptyString(): void
    {
        $result = Auth::getAdminRoleForOpenId('');

        self::assertSame('', $result);
    }

    public function testGetAdminRoleForOpenIdHandlesWhitespaceOnly(): void
    {
        $result = Auth::getAdminRoleForOpenId('   ');

        self::assertSame('', $result);
    }

    // ── 4. parse_url 边界条件（第 580、662、663 行） ──

    public function testNormalizeOauthRedirectUrlHandlesInvalidUrl(): void
    {
        $result = $this->invokeNormalizeOauthRedirectUrl('not-a-valid-url');

        self::assertNull($result);
    }

    public function testNormalizeOauthRedirectUrlHandlesNullPath(): void
    {
        $result = $this->invokeNormalizeOauthRedirectUrl('https://www.weixunchong.com');

        self::assertNull($result);
    }

    public function testIsSafeRedirectUrlHandlesInvalidUrl(): void
    {
        $result = $this->invokeIsSafeRedirectUrl('not-a-valid-url');

        self::assertFalse($result);
    }

    public function testIsSafeRedirectUrlHandlesNullScheme(): void
    {
        $result = $this->invokeIsSafeRedirectUrl('://www.weixunchong.com/path');

        self::assertFalse($result);
    }

    public function testIsSafeRedirectUrlHandlesNullHost(): void
    {
        $result = $this->invokeIsSafeRedirectUrl('https:///path');

        self::assertFalse($result);
    }

    // ── 5. 字符串长度限制（state、scope token） ──

    public function testStateLengthIsExactly32Characters(): void
    {
        Auth::beginWechatOAuth(false, '/app/orders');
        $state = (string) $_SESSION['WECHAT_OAUTH_CHALLENGE']['state'];

        self::assertSame(32, strlen($state));
    }

    // ── 6. 安全边界（重定向） ──

    public function testSetRedirectUrlHandlesNullResult(): void
    {
        Auth::setRedirectUrl('not-a-valid-url');

        self::assertArrayNotHasKey('REDIRECT_URL', $_SESSION);
    }

    public function testGetRedirectUrlHandlesNullSessionValue(): void
    {
        $result = Auth::getRedirectUrl();

        self::assertNull($result);
    }

    public function testGetRedirectUrlHandlesNonStringSessionValue(): void
    {
        $_SESSION['REDIRECT_URL'] = 123;

        $result = Auth::getRedirectUrl();

        self::assertNull($result);
    }

    // ── 7. 字符串处理边界（控制字符、反斜杠） ──

    public function testIsSafeRedirectUrlRejectsControlCharacters(): void
    {
        $result = $this->invokeIsSafeRedirectUrl("/app/orders" . chr(0));

        self::assertFalse($result);
    }

    public function testIsSafeRedirectUrlRejectsBackslash(): void
    {
        $result = $this->invokeIsSafeRedirectUrl('/app\\orders');

        self::assertFalse($result);
    }

    public function testIsSafeRedirectUrlRejectsDoubleSlashProtocol(): void
    {
        $result = $this->invokeIsSafeRedirectUrl('//evil.com/path');

        self::assertFalse($result);
    }

    public function testIsSafeRedirectUrlRejectsEncodedBackslash(): void
    {
        $result = $this->invokeIsSafeRedirectUrl('/%5C%5Cevil.com/path');

        self::assertFalse($result);
    }

    // ── 8. 数组键边界（session 字段） ──

    public function testClearIdentitySessionHandlesMissingKeys(): void
    {
        $_SESSION = ['OTHER_KEY' => 'value'];

        $this->invokeClearIdentitySession();

        self::assertArrayHasKey('OTHER_KEY', $_SESSION);
        self::assertArrayNotHasKey('OPENID', $_SESSION);
    }

    // ── 9. 超长字符串边界 ──

    public function testSetRedirectUrlHandlesVeryLongUrl(): void
    {
        $longUrl = '/app/' . str_repeat('a', 10000);

        Auth::setRedirectUrl($longUrl);

        self::assertArrayHasKey('REDIRECT_URL', $_SESSION);
    }

    // ── 辅助方法 ──

    private function invokeSaveUserInfo(string $openid, array $userInfo): bool
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'saveUserInfo'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return (bool) $method->invoke(null, $openid, $userInfo);
    }

    private function invokeNormalizeOauthRedirectUrl(string $url): ?string
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'normalizeOauthRedirectUrl'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invoke(null, $url);
    }

    private function invokeIsSafeRedirectUrl(string $url): bool
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'isSafeRedirectUrl'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invoke(null, $url);
    }

    private function invokeClearIdentitySession(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'clearIdentitySession'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke(null);
    }

    private function resetAuthStatic(string $name, $value): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(Auth::class, $name));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, $value);
    }
}

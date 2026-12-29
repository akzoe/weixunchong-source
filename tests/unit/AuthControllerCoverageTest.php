<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/AuthController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AuthController 行为覆盖：
 * - wechat()：已登录 → sanitizeRedirectUrl 直跳；未登录 → 存 return + 渲染登录页
 * - start()：userinfo 布尔解析、return 透传 → 微信 OAuth authorize URL
 * - callback()：state 缺失/不匹配 → 400 失效页；code 缺失 → 400；
 *   微信 API 不可达 → Throwable → 400「微信登录失败」
 *
 * 不可达说明：deleted_account（403 注销页）与成功重定向分支需要真实
 * api.weixin.qq.com 应答（openid + saveUserInfo），单测环境无法复现——
 * 记为「需真实微信回包」不可达分支。
 */
final class AuthControllerCoverageTest extends TestCase
{
    private const OPENID = 'oAuthUser0000000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/login';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        $this->resetAuthConfig();
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        $this->resetAuthConfig();
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    // ---------- wechat() ----------

    public function testWechatRedirectsLoggedInUserToSanitizedReturn(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['return'] = '/app/orders';

        $response = (new AuthController(new Request()))->wechat();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/orders', $this->headersOf($response)['Location'] ?? '');
    }

    public function testWechatRedirectsLoggedInUserToHomeWithoutReturn(): void
    {
        $this->loginAs(self::OPENID);

        $response = (new AuthController(new Request()))->wechat();

        self::assertSame('/app/', $this->headersOf($response)['Location'] ?? '');
    }

    public function testWechatRejectsExternalReturnForLoggedInUser(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['return'] = 'https://evil.example.com/phish';

        $response = (new AuthController(new Request()))->wechat();

        // 开放重定向防护：非法 return 回退 '/app/'
        self::assertSame('/app/', $this->headersOf($response)['Location'] ?? '');
    }

    public function testWechatRendersLoginPageWithoutReturn(): void
    {
        $response = (new AuthController(new Request()))->wechat();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('微信', $html);
        self::assertSame('', $this->loginReturnUrlOf($html));
        self::assertArrayNotHasKey('REDIRECT_URL', $_SESSION);
    }

    public function testWechatStoresSafeReturnAndEchoesIt(): void
    {
        $_GET['return'] = '/app/orders';

        $response = (new AuthController(new Request()))->wechat();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertSame('/app/orders', $_SESSION['REDIRECT_URL'] ?? '');
        self::assertSame('/app/orders', $this->loginReturnUrlOf($html));
    }

    public function testWechatDoesNotStoreUnsafeReturn(): void
    {
        $_GET['return'] = 'https://evil.example.com/x';

        $response = (new AuthController(new Request()))->wechat();

        self::assertSame(200, $this->statusOf($response));
        self::assertArrayNotHasKey('REDIRECT_URL', $_SESSION);
        self::assertSame('/app/', $this->loginReturnUrlOf($this->bodyOf($response)));
    }

    public function testWechatIgnoresNonStringReturnParam(): void
    {
        $_GET['return'] = ['/app/orders']; // 数组 → is_string false → ''

        $response = (new AuthController(new Request()))->wechat();

        self::assertSame(200, $this->statusOf($response));
        self::assertSame('', $this->loginReturnUrlOf($this->bodyOf($response)));
    }

    // ---------- start() ----------

    public function testStartRedirectsToWechatAuthorizeWithBaseScope(): void
    {
        EnvConfig::override('WECHAT_APP_ID', 'wx-test-appid-0001');

        $response = (new AuthController(new Request()))->start();
        $location = (string) ($this->headersOf($response)['Location'] ?? '');

        self::assertSame(302, $this->statusOf($response));
        self::assertStringStartsWith('https://open.weixin.qq.com/connect/oauth2/authorize?', $location);
        self::assertStringContainsString('scope=snsapi_base', $location);
        self::assertStringContainsString('redirect_uri=', $location);
        self::assertStringContainsString('state=', $location);
        // OAuth challenge 已入 session
        self::assertNotEmpty($_SESSION['WECHAT_OAUTH_CHALLENGE']['state'] ?? '');
    }

    public function testStartUsesUserinfoScopeWhenRequested(): void
    {
        EnvConfig::override('WECHAT_APP_ID', 'wx-test-appid-0001');
        $_GET['userinfo'] = '1';

        $response = (new AuthController(new Request()))->start();
        $location = (string) ($this->headersOf($response)['Location'] ?? '');

        self::assertStringContainsString('scope=snsapi_userinfo', $location);
        self::assertSame(1, (int) ($_SESSION['WECHAT_OAUTH_CHALLENGE']['require_user_info'] ?? 0));
    }

    public function testStartStoresSafeReturnUrl(): void
    {
        EnvConfig::override('WECHAT_APP_ID', 'wx-test-appid-0001');
        $_GET['return'] = '/app/orders?status=in_use';

        (new AuthController(new Request()))->start();

        self::assertSame('/app/orders?status=in_use', $_SESSION['REDIRECT_URL'] ?? '');
    }

    public function testStartNormalizesUnsafeReturnToFallback(): void
    {
        EnvConfig::override('WECHAT_APP_ID', 'wx-test-appid-0001');
        $_GET['return'] = 'https://evil.example.com/x';

        (new AuthController(new Request()))->start();

        // resolveOauthReturnUrl → 非法 return → '/app/'
        self::assertSame('/app/', $_SESSION['REDIRECT_URL'] ?? '');
    }

    // ---------- callback() ----------

    public function testCallbackWithoutStateRendersExpiredPage(): void
    {
        $response = (new AuthController(new Request()))->callback();
        $html = $this->bodyOf($response);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('登录已失效', $html);
        self::assertStringContainsString('auth-callback-invalid', $html);
    }

    public function testCallbackWithMismatchedStateRendersExpiredPage(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = [
            'state' => 'expected-state',
            'issued_at' => time(),
            'require_user_info' => false,
        ];
        $_GET['state'] = 'wrong-state';
        $_GET['code'] = 'x';

        $response = (new AuthController(new Request()))->callback();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('登录已失效', $this->bodyOf($response));
    }

    public function testCallbackWithValidStateButMissingCodeRendersExpiredPage(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = [
            'state' => 'expected-state',
            'issued_at' => time(),
            'require_user_info' => false,
        ];
        $_GET['state'] = 'expected-state';
        // code 缺失 → missing_oauth_code → InvalidArgumentException → 400 失效页

        $response = (new AuthController(new Request()))->callback();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('登录已失效', $this->bodyOf($response));
        // state 已被单次消费
        self::assertArrayNotHasKey('WECHAT_OAUTH_CHALLENGE', $_SESSION);
    }

    /**
     * 合法 state + code → 调真实 api.weixin.qq.com：
     * 无网/超时/errcode 任一结果都走 Throwable → 400「微信登录失败」。
     */
    public function testCallbackApiFailureRendersGenericFailurePage(): void
    {
        $_SESSION['WECHAT_OAUTH_CHALLENGE'] = [
            'state' => 'expected-state',
            'issued_at' => time(),
            'require_user_info' => false,
        ];
        $_GET['state'] = 'expected-state';
        $_GET['code'] = 'invalid-code';

        $response = (new AuthController(new Request()))->callback();
        $html = $this->bodyOf($response);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('微信登录失败', $html);
        self::assertStringContainsString('auth-callback-error', $html);
    }

    // ---------- helpers ----------

    private function loginAs(string $openid): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger/8.0.49(0x18003037) iPhone';
        $this->resetEnvDetector();
        $_SESSION['OPENID'] = $openid;
        $_SESSION['_last_user_check'] = time();
    }

    private function resetEnvDetector(): void
    {
        wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'))->setValue(null, null);
    }

    /** Auth::$config 缓存 EnvConfig::all() —— override 后须同步重置。 */
    private function resetAuthConfig(): void
    {
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'config'))->setValue(null, null);
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'))->setValue(null, $fake);
    }

    /** 从渲染 HTML 中提取 loginReturnUrl hidden input 的 value。 */
    private function loginReturnUrlOf(string $html): string
    {
        if (preg_match('/name="return"[^>]*value="([^"]*)"/', $html, $m) === 1
            || preg_match('/value="([^"]*)"[^>]*name="return"/', $html, $m) === 1) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        return '';
    }

    use ReadsTestResponse;
}

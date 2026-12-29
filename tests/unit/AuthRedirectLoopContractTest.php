<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AuthRedirectLoopContractTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        require_once self::APP_ROOT . '/core/modules/Authentication/Auth.php';
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_test',
            'WECHAT_APP_SECRET' => 'secret',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        $this->resetAuthConfigCache();

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }

        $_GET = [];
        $_SERVER['REQUEST_URI'] = '/app/login/start';
        $_SERVER['HTTP_HOST'] = 'www.weixunchong.com';
        $_SERVER['SERVER_NAME'] = 'www.weixunchong.com';
        $_SERVER['HTTPS'] = 'on';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        unset($_SERVER['REQUEST_URI'], $_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME'], $_SERVER['HTTPS']);
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetAuthConfigCache();

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    }

    public function testAbsoluteLoginCallbackReturnUrlCannotBeStoredAsOauthRedirectTarget(): void
    {
        Auth::beginWechatOAuth(
            false,
            'https://www.weixunchong.com/app/login/callback?code=CODE&state=STATE'
        );

        self::assertSame('/app/', $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testStaleAbsoluteLoginCallbackSessionRedirectIsIgnoredWhenStartingOauthAgain(): void
    {
        session_start();
        $_SESSION['REDIRECT_URL'] = 'https://www.weixunchong.com/app/login/callback?code=OLD&state=OLD';

        Auth::beginWechatOAuth(false, null);

        self::assertSame('/app/', $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testNormalAbsoluteSameSiteReturnUrlIsStillAllowed(): void
    {
        Auth::beginWechatOAuth(false, 'https://www.weixunchong.com/app/orders?status=pending_use');

        self::assertSame('https://www.weixunchong.com/app/orders?status=pending_use', $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testOauthCallbackFallbackIgnoresHostHeader(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.example';
        EnvConfig::setForTesting([
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_test',
            'WECHAT_APP_SECRET' => 'secret',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]);
        $this->resetAuthConfigCache();

        $url = Auth::beginWechatOAuth(false, '/app/orders');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertSame('https://www.weixunchong.com/app/login/callback', $query['redirect_uri'] ?? null);
    }

    public function testExternalReturnUrlFallsBackToAppRoot(): void
    {
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('https://evil.example/phish', '/app/'));
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('//evil.example/phish', '/app/'));
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/\\evil.example/phish', '/app/'));
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/%5C%5Cevil.example/phish', '/app/'));
    }

    public function testEncodedControlCharactersAreRejectedAfterRawUrlDecode(): void
    {
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/app/orders%0d%0aLocation:%20//evil.example', '/app/'));
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('https://www.weixunchong.com/app/orders%0aSet-Cookie:%20x', '/app/'));
    }

    public function testSameSiteReturnUrlSurvivesSanitizer(): void
    {
        self::assertSame(
            'https://www.weixunchong.com/app/orders?status=pending_use',
            Auth::sanitizeRedirectUrl('https://www.weixunchong.com/app/orders?status=pending_use', '/app/')
        );
    }

    public function testLoginPageCannotStoreCallbackReturnUrl(): void
    {
        Auth::setRedirectUrl('https://www.weixunchong.com/app/login/callback?code=CODE&state=STATE');

        self::assertSame('/app/', $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testConsumedRedirectUrlNeverReturnsCallbackUrl(): void
    {
        session_start();
        $_SESSION['REDIRECT_URL'] = 'https://www.weixunchong.com/app/login/callback?code=OLD&state=OLD';

        self::assertSame('/app/', Auth::getRedirectUrl());
        self::assertArrayNotHasKey('REDIRECT_URL', $_SESSION);
    }

    public function testCallerProvidedRedirectUrlSurvivesOauthStartWithoutExplicitReturnUrl(): void
    {
        session_start();
        $target = 'https://www.weixunchong.com/app/payment/checkout?checkout_id=abc123&method=wechat_jsapi';
        $_SESSION['REDIRECT_URL'] = $target;

        Auth::beginWechatOAuth(false, null);

        self::assertSame($target, $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testPhoneOnlyIdentityStillSeesWechatLoginInsteadOfRedirectingBackToUserCenter(): void
    {
        require_once self::APP_ROOT . '/controllers/AuthController.php';
        View::init(['path' => self::APP_ROOT . '/views', 'layout' => 'layouts/base']);

        session_start();
        $_SESSION['user_phone'] = '13900139000';
        $_GET = ['return' => '/app/user'];
        $_SERVER['REQUEST_URI'] = '/app/login?return=/app/user';

        $response = (new AuthController(new Request()))->wechat();
        $headers = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'));
        $content = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        if (PHP_VERSION_ID < 80100) {
            $headers->setAccessible(true);
            $content->setAccessible(true);
        }

        self::assertArrayNotHasKey('Location', $headers->getValue($response));
        self::assertStringContainsString('微信一键登录', (string) $content->getValue($response));
        self::assertSame('/app/user', $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testRequireWechatAuthMustNotOverrideCallerRedirectWithCurrentRequestPath(): void
    {
        // 微信内收银台 POST 提交触发 OAuth 时，调用方（resolveWechatJsapiOpenId）已经
        // setRedirectUrl 带 checkout_id 的完整回跳地址；requireWechatAuth 若把
        // getCurrentRequestPath()（POST 下只剩裸 path）作为 returnUrl 传给
        // beginWechatOAuth，会覆盖调用方地址，OAuth 回跳丢参落 404。
        $src = (string) file_get_contents(self::APP_ROOT . '/core/modules/Authentication/Auth.php');

        self::assertStringNotContainsString(
            'beginWechatOAuth((bool) $requireUserInfo, self::getCurrentRequestPath())',
            $src,
            'requireWechatAuth 不得用 getCurrentRequestPath() 覆盖调用方已设置的 OAuth 回跳地址'
        );
    }

    // ── 变异测试补缺（2026-09-22 ledger core_modules_Authentication_Auth L636-L663）──

    /**
     * 原始串控制字符边界：0x1f 必须拒绝（<0x20 下界不可外移），
     * 首尾空格经 trim 后合法（<=0x20 会误杀），DEL/0x80/~ 边界不可漂移。
     */
    public function testControlCharBoundariesInRawRedirectUrl(): void
    {
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/app/x' . chr(0x1f), '/app/'), '0x1f 控制字符必须拒绝');
        self::assertSame(' /app/x ', Auth::sanitizeRedirectUrl(' /app/x ', '/app/'), '首尾空格 trim 后合法（normalize 返回原串）');
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/app/x' . chr(0x7f), '/app/'), 'DEL 必须拒绝');
        self::assertSame('/app/x' . chr(0x80), Auth::sanitizeRedirectUrl('/app/x' . chr(0x80), '/app/'), '0x80 不是 0x7f 边界');
        self::assertSame('/app/x~y', Auth::sanitizeRedirectUrl('/app/x~y', '/app/'), '~ 是合法字符');
    }

    /**
     * 解码后控制字符边界（第二层循环）：%1f 拒绝、%7e/%80 边界不漂移。
     */
    public function testControlCharBoundariesInDecodedRedirectUrl(): void
    {
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/app/x%1f', '/app/'), '解码后 0x1f 必须拒绝');
        self::assertSame('/app/', Auth::sanitizeRedirectUrl('/app/x%7f', '/app/'), '解码后 DEL 必须拒绝');
        self::assertSame('/app/x%7ey', Auth::sanitizeRedirectUrl('/app/x%7ey', '/app/'), '解码后 ~ 合法');
        self::assertSame('/app/x%80y', Auth::sanitizeRedirectUrl('/app/x%80y', '/app/'), '解码后 0x80 合法');
        self::assertSame('/app/%6frders', Auth::sanitizeRedirectUrl('/app/%6frders', '/app/'), '合法编码字符必须放行原串');
        // 0x20 空格不是控制字符：`<`（而非 `<=`）放行解码后的空格路径
        self::assertSame('/app/a%20b', Auth::sanitizeRedirectUrl('/app/a%20b', '/app/'), '解码后空格(0x20)必须放行');
        self::assertSame('/app/my order', Auth::sanitizeRedirectUrl('/app/my order', '/app/'), '字面空格路径必须放行');
    }

    /**
     * setRedirectUrl 内部必须先 trim 再做相对路径判定：
     * 去掉 trim 后 ' /app/x ' 首字符是空格，被 parse_url 判为外链而拒绝。
     */
    public function testSetRedirectUrlTrimsWhitespaceBeforeSafetyCheck(): void
    {
        Auth::setRedirectUrl(' /app/orders ');

        self::assertSame(' /app/orders ', $_SESSION['REDIRECT_URL'] ?? null, '空白包裹的相对路径 trim 后合法，原串入库');
    }

    private function resetAuthConfigCache(): void
    {
        $ref = new ReflectionClass(Auth::class);
        $property = wxc_test_accessible($ref->getProperty('config'));
        $property->setAccessible(true);
        $property->setValue(null, null);
    }
}

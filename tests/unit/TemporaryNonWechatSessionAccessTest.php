<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 临时非微信访问白名单守护。
 *
 * 目的：允许部分用户页在非微信 UA 下复用已有 OPENID session，
 * 但不得扩散到支付、登录、首页静默 OAuth 或后台。
 */
final class TemporaryNonWechatSessionAccessTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';

    public function testTemporaryWhitelistContainsOnlyUserPages(): void
    {
        $config = require self::APP_ROOT . '/config/app.php';
        $paths = $config['temporary_non_wechat_session_paths'] ?? null;

        self::assertIsArray($paths);
        self::assertSame([
            '/user',
        ], $paths);
    }

    public function testControllerAllowsConfiguredPathsWithoutChangingGlobalWechatDetection(): void
    {
        $src = (string) file_get_contents(self::APP_ROOT . '/core/Controller.php');

        self::assertStringContainsString('temporary_non_wechat_session_paths', $src);
        self::assertStringContainsString('!EnvDetector::isWechat() && !$this->allowsNonWechatSession($appConfig)', $src);
        self::assertStringContainsString('private function allowsNonWechatSession(array $appConfig): bool', $src);
    }

    public function testAccountPageUsesSharedRedirectAuthGate(): void
    {
        $src = (string) file_get_contents(self::APP_ROOT . '/controllers/AccountController.php');

        self::assertStringContainsString('$openid = $this->requireAuthRedirect();', $src);
        self::assertStringNotContainsString('$openid = Auth::requireWechatAuth();', $src);
    }

    public function testWechatHomeStaysPublicH5AndDoesNotStartOauth(): void
    {
        $src = (string) file_get_contents(self::APP_ROOT . '/controllers/HomeController.php');

        self::assertStringContainsString('public function index(array $params): Response', $src);
        self::assertStringNotContainsString('Auth::requireWechatAuth();', $src);
        self::assertStringNotContainsString('EnvDetector::isWechat() && !Auth::getCurrentOpenId()', $src);
    }

    public function testDebugAutoLoginRequiresExplicitConfigFlag(): void
    {
        $auth = (string) file_get_contents(self::APP_ROOT . '/core/modules/Authentication/Auth.php');
        $env = (string) file_get_contents(self::APP_ROOT . '/core/EnvConfig.php');

        self::assertStringContainsString('empty($config[\'DEBUG_AUTO_LOGIN\'])', $auth);
        self::assertStringContainsString("'DEBUG_AUTO_LOGIN'", $env);
    }

    public function testDirectOpenIdConsumersReceiveGuardedDebugIdentity(): void
    {
        $auth = (string) file_get_contents(self::APP_ROOT . '/core/modules/Authentication/Auth.php');

        self::assertMatchesRegularExpression(
            '/public static function getCurrentOpenId\(\)\s*\{\s*self::ensureSessionStarted\(\);\s*if \(empty\(\$_SESSION\[\'OPENID\'\]\) && empty\(\$_SESSION\[\'user_phone\'\]\)\) \{\s*self::ensureDebugSession\(\);/s',
            $auth,
            '无任何身份时直接调用 getCurrentOpenId 也必须获得非生产 DEBUG_AUTO_LOGIN 身份，且不得覆盖手机号身份'
        );
    }
}

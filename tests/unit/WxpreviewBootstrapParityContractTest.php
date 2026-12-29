<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * R-07 / H-06：wxpreview（nginx 直入）必须与前台 index.php 在会话/bootstrap
 * 上保持契约一致，否则已登录用户读不到 WEIXUNCHONG 会话里的 OPENID。
 *
 * 守护面：
 *   - session.name 同源（config/app.php）
 *   - session Cookie ini 四件套先于 session_start()
 *   - 安全头经 SecurityHeaders SSOT（不走 Response::send 的薄入口）
 *   - 订单查询绑定 session openid（AND openid = ?）
 */
final class WxpreviewBootstrapParityContractTest extends TestCase
{
    private string $frontEntry;
    private string $wxpreviewEntry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->frontEntry = (string) file_get_contents(APP_ROOT . '/index.php');
        $this->wxpreviewEntry = (string) file_get_contents(APP_ROOT . '/controllers/wxpreview/index.php');
    }

    public function testBootstrapParityWithMainFrontIndex(): void
    {
        $appConfigPath = "config/app.php";
        $sessionConfigPath = "config/session.php";

        self::assertStringContainsString($appConfigPath, $this->frontEntry);
        self::assertStringContainsString($appConfigPath, $this->wxpreviewEntry);
        self::assertStringContainsString($sessionConfigPath, $this->frontEntry);
        self::assertStringContainsString($sessionConfigPath, $this->wxpreviewEntry);

        self::assertStringContainsString('SessionBootstrap::start(', $this->frontEntry);
        self::assertStringContainsString('SessionBootstrap::start(', $this->wxpreviewEntry);

        $helper = (string) file_get_contents(APP_ROOT . '/core/SessionBootstrap.php');
        self::assertMatchesRegularExpression(
            '/session_name\(\$\w+\[\'session\'\]\[\'name\'\]\s*\?\?\s*\'WEIXUNCHONG\'\)/',
            $helper,
            '共享启动器须从 app 配置读取 session.name'
        );

        $cookieIniKeys = [
            'session.cookie_secure',
            'session.cookie_httponly',
            'session.cookie_samesite',
            'session.use_strict_mode',
        ];
        $startPos = strpos($helper, 'session_start();');
        self::assertIsInt($startPos);
        foreach ($cookieIniKeys as $iniKey) {
            self::assertStringContainsString($iniKey, $helper);
            self::assertLessThan($startPos, strpos($helper, $iniKey), "SessionBootstrap: {$iniKey} 必须先于 session_start()");
        }
        $wxStart = strpos($this->wxpreviewEntry, 'SessionBootstrap::start(');

        self::assertStringContainsString('$response->send();', $this->frontEntry, '前台统一经 Response::send 发响应与安全头');
        $responseSource = (string) file_get_contents(APP_ROOT . '/core/Response.php');
        self::assertStringContainsString('SecurityHeaders::', $responseSource, 'Response::send 须接线 SecurityHeaders SSOT');

        self::assertStringContainsString(
            "require_once __DIR__ . '/../../core/modules/HttpSecurityHeaders/SecurityHeaders.php'",
            $this->wxpreviewEntry
        );
        self::assertStringContainsString('SecurityHeaders::send()', $this->wxpreviewEntry);
        self::assertGreaterThan($wxStart, strpos($this->wxpreviewEntry, 'SecurityHeaders::send()'), '安全头须在会话启动之后发出');

        self::assertStringContainsString('MomentsStudioService::paidUsingOrderForOwner', $this->wxpreviewEntry);
        self::assertStringContainsString('Auth::getCurrentOpenId()', $this->wxpreviewEntry);
        $service = (string) file_get_contents(APP_ROOT . '/core/modules/MomentsStudio/MomentsStudioService.php');
        self::assertStringContainsString('AND openid = ?', $service);
        self::assertStringContainsString('[$orderNumber, $openid]', $service);
        $openidCheckPos = strpos($this->wxpreviewEntry, 'Auth::getCurrentOpenId()');
        $lookupPos = strpos($this->wxpreviewEntry, 'MomentsStudioService::paidUsingOrderForOwner');
        self::assertIsInt($openidCheckPos);
        self::assertIsInt($lookupPos);
        self::assertLessThan($lookupPos, $openidCheckPos, 'OPENID 鉴权必须在属主绑定查询之前');
    }
}

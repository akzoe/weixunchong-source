<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/AuthController.php';

/**
 * AuthController::wechat 渲染契约：登录中转页必须带 pageTitle、auth-wechat.js，
 * 且仅在存在 return 参数时输出回跳 hidden input（loginReturnUrl 三目分支）。
 */
final class AuthControllerWechatViewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EnvConfig::override('DEBUG_MODE', false);
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/auth/wechat';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    public function testWechatPageRendersTitleScriptAndNoReturnInputWithoutParam(): void
    {
        $response = (new AuthController(new Request()))->wechat();
        $html = $this->body($response);

        // L21 ArrayItemRemoval：pageTitle 缺失 → <title> 塌成默认值
        self::assertStringContainsString('<title>微寻宠</title>', $html);
        // L23 ArrayItemRemoval：auth-wechat.js 是登录页唯一脚本
        self::assertStringContainsString('js/pages/auth-wechat.js', $html);
        // L24 NotIdentical/Ternary：无 return 时不得输出回跳 input
        self::assertStringNotContainsString('name="return"', $html);
    }

    public function testWechatPageEchoesSanitizedReturnUrlWhenParamPresent(): void
    {
        $_GET = ['return' => '/app/orders'];
        $response = (new AuthController(new Request()))->wechat();
        $html = $this->body($response);

        // L24 三目两分支：有 return → 输出 sanitized hidden input
        self::assertStringContainsString('name="return" value="/app/orders"', $html);
        self::assertSame('/app/orders', (string) ($_SESSION['REDIRECT_URL'] ?? ''));
    }

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}

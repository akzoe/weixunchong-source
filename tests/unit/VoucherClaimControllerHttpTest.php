<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/VoucherClaimController.php';

/**
 * VoucherClaimController::claim 的 GET 入口契约：
 * code/token 必须 trim 后才进格式校验；未登录时 requireAuthRedirect 的
 * Response 必须直接返回（InstanceOf_ 分支），不得继续进 verifyClaimToken。
 */
final class VoucherClaimControllerHttpTest extends TestCase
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
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim?code=XC12345678&token=tok';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    public function testClaimTrimsCodeAndTokenBeforeValidation(): void
    {
        // L34/L35 UnwrapTrim：带空白的合法 code/token 必须先 trim 再校验，
        // 未 trim 会被 validateCodeFormat 拒绝 → 400，而非进入 OAuth 跳转。
        $_GET = ['code' => ' XC12345678 ', 'token' => ' tok '];
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertStringContainsString('/app/login', (string) ($this->headersOf($response)['Location'] ?? ''));
    }

    public function testClaimRejectsWhitespaceOnlyToken(): void
    {
        // trim 后 token 为空 → 链接参数缺失 400（而非 302 进 OAuth）
        $_GET = ['code' => 'XC12345678', 'token' => '   '];
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('链接参数缺失或格式错误', $this->body($response));
    }

    public function testClaimRedirectsUnauthenticatedUserToLogin(): void
    {
        // L43 InstanceOf_：未登录时 requireAuthRedirect 返回 Response 必须原样返回；
        // 若分支被删掉，openid=Response 会被传进 verifyClaimToken 直接 TypeError。
        $_GET = ['code' => 'XC12345678', 'token' => 'tok'];
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        $location = (string) ($this->headersOf($response)['Location'] ?? '');
        self::assertStringContainsString('/app/login', $location);
        self::assertStringContainsString('return=', $location);
    }

    public function testClaimPostWithBadCsrfRendersExpiredFailurePage(): void
    {
        // L170 Concat：失败页 pageTitle 必须是 "{title} - 微寻宠"（顺序不能反）
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['code' => 'XC12345678', 'token' => 'tok'];
        $response = (new VoucherClaimController(new Request()))->claim([]);
        $html = $this->body($response);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('<title>领取确认已过期 - 微寻宠</title>', $html);
        self::assertStringContainsString('页面验证已过期', $html);
    }

    use ReadsTestResponse;

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}

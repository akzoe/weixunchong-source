<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/VoucherUseController.php';

/**
 * VoucherUseController::use 入口契约：path code 优先、query code 兜底，
 * 两者都须 trim 后再过 validateCodeFormat；未登录 → 302 回跳登录。
 */
final class VoucherUseControllerHttpTest extends TestCase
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
        $_SERVER['REQUEST_URI'] = '/app/voucher';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    public function testUsePrefersPathCodeAndRedirectsToLogin(): void
    {
        // L18 Coalesce：path code 必须被读取（'' ?? code → '' → 200 入口错误而非 302）
        $_SERVER['REQUEST_URI'] = '/app/voucher/XC12345678';
        $response = (new VoucherUseController(new Request()))->use(['code' => 'XC12345678']);

        self::assertSame(302, $this->statusOf($response));
        $location = (string) ($this->headersOf($response)['Location'] ?? '');
        self::assertStringContainsString('/app/login', $location);
        self::assertStringContainsString(rawurlencode('/app/voucher/refund?voucher_code=XC12345678'), $location);
    }

    public function testUseTrimsPathCodeBeforeValidation(): void
    {
        // L18 UnwrapTrim：带空白的 code 必须 trim；否则走 400「凭证码无效」
        $response = (new VoucherUseController(new Request()))->use(['code' => ' XC12345678 ']);

        self::assertSame(302, $this->statusOf($response));
        self::assertStringContainsString('/app/login', (string) ($this->headersOf($response)['Location'] ?? ''));
    }

    public function testUseFallsBackToTrimmedQueryCode(): void
    {
        // L19 UnwrapTrim：query code 同样必须 trim
        $_GET = ['code' => ' XC87654321 '];
        $_SERVER['REQUEST_URI'] = '/app/voucher?code=XC87654321';
        $response = (new VoucherUseController(new Request()))->use([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertStringContainsString('XC87654321', (string) ($this->headersOf($response)['Location'] ?? ''));
    }

    public function testUseRejectsMalformedCodeWith400(): void
    {
        $response = (new VoucherUseController(new Request()))->use(['code' => 'not-a-code']);
        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('凭证码无效', $this->body($response));
    }

    use ReadsTestResponse;

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}

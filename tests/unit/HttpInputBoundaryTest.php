<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Request-boundary behavior, not source-text checks; no database or providers. */
final class HttpInputBoundaryTest extends TestCase
{
    private array $savedGet;
    private array $savedPost;
    private array $savedServer;
    private array $savedSession;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $this->savedServer = $_SERVER;
        $this->savedSession = $_SESSION;
        $_GET = $_POST = $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/orders?status=todo';
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_SERVER = $this->savedServer;
        $_SESSION = $this->savedSession;
    }

    public function testArrayRewriteCannotCrashTheFrontController(): void
    {
        $_GET['_route'] = ['orders'];
        self::assertSame('/orders', (new Request())->uri());
    }

    /** @dataProvider pathProvider */
    public function testAppPrefixIsAWholePathSegment(string $path, string $expected): void
    {
        $_SERVER['REQUEST_URI'] = $path;
        self::assertSame($expected, (new Request())->uri());
    }

    public static function pathProvider(): array
    {
        return [
            ['/app', '/'], ['/app/', '/'], ['/app/user?x=1', '/user'],
            ['/application/orders', '/application/orders'], ['/apple', '/apple'],
            ['/app/app/order', '/app/order'],
        ];
    }

    public function testStringRewriteStillTakesPrecedenceOverOriginalPath(): void
    {
        $_GET['_route'] = '/app/delivery/public/abc?ignored=1';
        self::assertSame('/delivery/public/abc', (new Request())->uri());
    }

    /** @dataProvider malformedTokenProvider */
    public function testMalformedPostTokenIsRejectedEvenWithAValidHeader($token): void
    {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = CsrfProtection::getToken();
        $_POST['csrf_token'] = $token;
        self::assertFalse(CsrfProtection::verify());
    }

    public static function malformedTokenProvider(): array
    {
        return [[[]], [['nested' => ['value']]], [123], [false]];
    }

    public function testHeaderTokenWorksOnlyWhenNoPostTokenIsPresent(): void
    {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = CsrfProtection::getToken();
        self::assertTrue(CsrfProtection::verify());
        $_POST['csrf_token'] = '';
        self::assertFalse(CsrfProtection::verify());
    }

    public function testMalformedHeaderTokenIsRejectedWithoutWarnings(): void
    {
        CsrfProtection::getToken();
        $_SERVER['HTTP_X_CSRF_TOKEN'] = ['not-a-string'];
        self::assertFalse(CsrfProtection::verify());
    }

    public function testExpiredHeaderTokenCannotBeReused(): void
    {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = CsrfProtection::getToken();
        $_SESSION['CSRF_TOKEN_TIME'] = 1;
        self::assertFalse(CsrfProtection::verify());
    }

    /** @dataProvider invalidJsonProvider */
    public function testJsonEncodingFailureCannotBeReportedAsHttpSuccess(array $data): void
    {
        $response = (new Response())->json($data, 201);
        $status = wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'));
        $content = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        self::assertSame(500, $status->getValue($response));
        $payload = json_decode($content->getValue($response), true);
        self::assertFalse($payload['success']);
        self::assertSame('响应编码失败', $payload['message']);
        self::assertArrayNotHasKey('private_value', $payload);
    }

    public static function invalidJsonProvider(): array
    {
        return [[['private_value' => "\xB1\x31"]], [['private_value' => INF]]];
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PaymentController.php';

/**
 * PaymentController::checkStatus 限流参数契约：check_status 窗口是 10 次/30 秒，
 * 参数被改动（如 10→9）时必须有测试失败。用记录型 double 钉死实参，
 * 同时覆盖「无 checkout_id → 403」的兜底分支。
 */
final class PaymentControllerCheckStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/payment/check-status';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    public function testCheckStatusRateLimitUsesTenRequestsPerThirtySeconds(): void
    {
        $controller = new PaymentControllerCheckStatusDouble(new Request());
        $response = $controller->checkStatus([]);

        self::assertSame([['check_status', 10, 30]], $controller->rateLimitCalls);
        self::assertSame(403, $this->statusOf($response));
        self::assertSame('请从原支付页面查看', $this->jsonOf($response)['msg'] ?? '');
    }

    public function testCheckStatusReturns429WithRetryAfterWhenLimited(): void
    {
        $controller = new PaymentControllerCheckStatusDouble(new Request());
        $controller->limited = true;
        $response = $controller->checkStatus([]);

        self::assertSame(429, $this->statusOf($response));
        self::assertSame('30', $this->headersOf($response)['Retry-After'] ?? '');
        self::assertSame('请求过于频繁，请稍后再试', $this->jsonOf($response)['message'] ?? '');
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        $decoded = json_decode((string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response), true);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

final class PaymentControllerCheckStatusDouble extends PaymentController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];
    public bool $limited = false;

    public function checkStatus(array $params = []): Response
    {
        return parent::checkStatus();
    }

    protected function isRateLimitExceeded(string $key, int $limit = 10, int $window = 60): bool
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return $this->limited;
    }
}

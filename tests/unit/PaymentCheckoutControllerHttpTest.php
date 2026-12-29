<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PaymentCheckoutController.php';

/**
 * PaymentCheckoutController 行为契约：restart 的限流参数 (5,60)，以及
 * 错误结果映射恢复页时的 status→title 分支（410=支付会话已过期）、
 * amount/methodLabel 展示、payment layout 包装。
 */
final class PaymentCheckoutControllerHttpTest extends TestCase
{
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
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    public function testRestartRateLimitsWithFivePerMinuteAfterValidCsrf(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $handoff = new PaymentCheckoutHandoffStub(CheckoutHandoffResult::redirect('/app/x'));
        $controller = new PaymentCheckoutControllerDouble(new Request(), $handoff);

        $response = $controller->restart([]);

        self::assertSame([['payment_checkout_restart', 5, 60]], $controller->rateLimitCalls);
        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/x', $this->headersOf($response)['Location'] ?? '');
        self::assertSame('restart', $handoff->lastCall);
    }

    public function testCheckoutPostMapsError410ToExpiredSessionRecoveryPage(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $handoff = new PaymentCheckoutHandoffStub(
            CheckoutHandoffResult::error(410, '会话超时', ['methodLabel' => ' 微信支付 '])
        );
        $controller = new PaymentCheckoutControllerDouble(new Request(), $handoff);

        $response = $controller->checkout([]);
        $html = $this->body($response);

        // status===410 → “支付会话已过期”；pageTitle 与页面 title 同源（#407 用语统一）
        self::assertSame(410, $this->statusOf($response));
        self::assertStringContainsString('支付会话已过期', $html);
        self::assertStringContainsString('<title>支付会话已过期 - 微寻宠</title>', $html);
        // L74：methodLabel 必须 trim
        self::assertStringContainsString('>微信支付</div>', $html);
        self::assertStringNotContainsString('> 微信支付 <', $html);
        // L67：amount 缺省为 0 → 不渲染金额行
        self::assertStringNotContainsString('应付金额', $html);
    }

    public function testCheckoutPostMapsNon410ErrorToGenericTitleAndAmountRow(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $handoff = new PaymentCheckoutHandoffStub(
            CheckoutHandoffResult::error(400, '参数错误', ['amount' => 12.5, 'methodLabel' => '支付宝'])
        );
        $controller = new PaymentCheckoutControllerDouble(new Request(), $handoff);

        $response = $controller->checkout([]);
        $html = $this->body($response);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('暂时无法打开支付方式', $html);
        self::assertStringContainsString('¥12.50', $html);
    }

    public function testCheckoutShowsOnlyThisOrdersConfirmedPublicChoiceBeforePay(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_GET['auto_public_authorized'] = $_POST['auto_public_authorized'] = '1';
        foreach ([
            [[], false],
            [['autoPublicAuthorized' => false, 'publicDays' => 30], false],
            [['autoPublicAuthorized' => 'false', 'publicDays' => 30], false],
            [['autoPublicAuthorized' => true], false],
            [['autoPublicAuthorized' => true, 'publicDays' => 0], false],
            [['autoPublicAuthorized' => true, 'publicDays' => 30], true],
            [['autoPublicAuthorized' => true, 'publicDays' => 14], true],
        ] as [$choice, $isPublic]) {
            $handoff = new PaymentCheckoutHandoffStub(CheckoutHandoffResult::page('pages/payment/checkout', [
                'checkoutId' => 'test',
                'summary' => $choice + ['validDays' => 7, 'petName' => '豆包', 'breed' => '橘猫'],
            ]));
            $controller = new PaymentCheckoutControllerDouble(new Request(), $handoff);
            $html = $this->body($controller->checkout([]));
            $visible = explode('<details', $html, 2)[0];
            $public = '素材生成后，自动公开寻宠信息、称呼和手机号，公开期限为 ';
            $private = '本单保持私有，不自动公开寻宠信息、称呼和手机号。';
            self::assertStringContainsString($isPublic ? $public . $choice['publicDays'] . ' 天。' : $private, $visible);
            self::assertStringNotContainsString($isPublic ? $private : $public, $html);
            self::assertStringNotContainsString('name="auto_public_authorized"', $html);
        }
    }

    public function testCheckoutPostRendersPaymentLayoutForCheckoutView(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $handoff = new PaymentCheckoutHandoffStub(
            CheckoutHandoffResult::page('pages/payment/checkout', ['priceText' => '1.00', 'checkoutId' => 'x', 'orderNumber' => 'o', 'amount' => 1.0], 200)
        );
        $controller = new PaymentCheckoutControllerDouble(new Request(), $handoff);

        $response = $controller->checkout([]);
        $html = $this->body($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertSame('checkout', $handoff->lastCall);
        self::assertStringContainsString('id="main-content"', $html, 'payment layout 包装必须存在');
    }

    /**
     * CSRF 失败必须落审计日志：checkout() 与 restart() 两处 reportFailure()
     * 任一被移除都会静默丢失风控证据。
     */
    public function testInvalidCsrfReportsFailureToAuditLog(): void
    {
        $logDir = APP_ROOT . '/tmp/mutproof-csrf-' . getmypid();
        @mkdir($logDir, 0777, true);
        Logger::reset();
        Logger::setLogDir($logDir);
        unset($_POST['csrf_token']);
        $handoff = new PaymentCheckoutHandoffStub(
            CheckoutHandoffResult::page('error/403', ['title' => 'x'], 403)
        );
        $controller = new PaymentCheckoutControllerDouble(new Request(), $handoff);

        $controller->checkout([]);
        $controller->restart([]);

        $log = (string) @file_get_contents($logDir . '/default.log');
        Logger::reset();
        @unlink($logDir . '/default.log');
        @rmdir($logDir);

        self::assertSame(2, substr_count($log, '[CSRF]'), 'checkout 与 restart 的 CSRF 失败各须落一条审计');
        self::assertSame('invalidCsrf', $handoff->lastCall);
    }

    use ReadsTestResponse;

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}

final class PaymentCheckoutControllerDouble extends PaymentCheckoutController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return null;
    }
}

final class PaymentCheckoutHandoffStub extends CheckoutHandoff
{
    public string $lastCall = '';
    private CheckoutHandoffResult $result;

    public function __construct(CheckoutHandoffResult $result)
    {
        $this->result = $result;
    }

    public function checkout(Request $request): CheckoutHandoffResult
    {
        unset($request);
        $this->lastCall = 'checkout';
        return $this->result;
    }

    public function restart(Request $request): CheckoutHandoffResult
    {
        unset($request);
        $this->lastCall = 'restart';
        return $this->result;
    }

    public function invalidCsrf(Request $request): CheckoutHandoffResult
    {
        unset($request);
        $this->lastCall = 'invalidCsrf';
        return $this->result;
    }
}

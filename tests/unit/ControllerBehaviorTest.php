<?php

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/controller/VoucherControllerTrait.php';

class ControllerBehaviorProbe extends Controller
{
    use VoucherControllerTrait;

    public function probeNoindex(): bool
    {
        $method = wxc_test_accessible(new ReflectionMethod(Controller::class, 'shouldNoindex'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return (bool) $method->invoke($this);
    }

    public function probeErrorPage(int $code = 403, string $title = '', string $desc = '', string $message = ''): Response
    {
        return $this->errorPage($code, $title, $desc, $message);
    }

    public function probeErrorPageDefault(): Response
    {
        // 不传参，走 errorPage 的默认 code=403
        return $this->errorPage();
    }

    public function probeHasIdentity(array $identity): bool
    {
        return $this->hasIdentity($identity);
    }

    public function probeAuthRequired(string $returnUrl, bool $expectsJson): Response
    {
        return $this->authRequiredResponse($returnUrl, $expectsJson);
    }
}

/**
 * Controller 基类行为契约：shouldNoindex 前缀清单、errorPage 模板映射，
 * 以及 VoucherControllerTrait 身份判断 / 未登录响应。
 */
final class ControllerBehaviorTest extends TestCase
{
    private $originalRoute = null;

    public static function setUpBeforeClass(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
    }

    protected function setUp(): void
    {
        $this->originalRoute = $_GET['_route'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->originalRoute === null) {
            unset($_GET['_route']);
        } else {
            $_GET['_route'] = $this->originalRoute;
        }
    }

    private function controllerForUri(string $uri): ControllerBehaviorProbe
    {
        $_GET['_route'] = $uri;
        return new ControllerBehaviorProbe(new Request());
    }

    private static function responseContent(Response $response): string
    {
        $prop = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        return (string) $prop->getValue($response);
    }

    private static function responseStatus(Response $response): int
    {
        $prop = wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'));
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        return (int) $prop->getValue($response);
    }

    /** @dataProvider noindexUriProvider */
    public function testNoindexCoversPrivatePrefixes(string $uri, bool $expected): void
    {
        self::assertSame($expected, $this->controllerForUri($uri)->probeNoindex(), $uri);
    }

    public static function noindexUriProvider(): array
    {
        return [
            'auth exact' => ['/app/auth', true],
            'auth child' => ['/app/auth/callback', true],
            'order child' => ['/app/order/123', true],
            'orders list' => ['/app/orders', true],
            'aftersales' => ['/app/aftersales/x', true],
            'user' => ['/app/user', true],
            'voucher' => ['/app/voucher', true],
            'payment' => ['/app/payment/abc', true],
            'buy success' => ['/app/buy/success', true],
            'home is public' => ['/app/', false],
            'buy non-success is public' => ['/app/buy', false],
            'orderish prefix not matched' => ['/app/orderly', false],
        ];
    }

    public function testErrorPageDefaultStatusIs403(): void
    {
        $response = $this->controllerForUri('/app/')->probeErrorPageDefault();
        self::assertSame(403, self::responseStatus($response));
        self::assertStringContainsString('403', self::responseContent($response));
    }

    public function testErrorPage404Uses404Template(): void
    {
        $response = $this->controllerForUri('/app/')->probeErrorPage(404);
        self::assertSame(404, self::responseStatus($response));
        self::assertStringContainsString('404', self::responseContent($response));
    }

    public function testErrorPageUnknownCodeFallsBackTo403Template(): void
    {
        // 未知 code 用 403 模板渲染，但 HTTP status 保留原值；
        // 模板清单改动会把 402 当模板名直接渲染不存在的视图。
        $response = $this->controllerForUri('/app/')->probeErrorPage(402);
        self::assertSame(402, self::responseStatus($response));
        self::assertStringContainsString('403', self::responseContent($response));
    }

    public function testErrorPageIncludesCustomMessage(): void
    {
        $response = $this->controllerForUri('/app/')->probeErrorPage(403, '', '', '自定义错误说明Xyz');
        self::assertStringContainsString('自定义错误说明Xyz', self::responseContent($response));
    }

    public function testHasIdentityAcceptsPhoneOnly(): void
    {
        $c = $this->controllerForUri('/app/');
        self::assertTrue($c->probeHasIdentity(['openid-x', null]));
        self::assertTrue($c->probeHasIdentity([null, '13800000000']));
        self::assertFalse($c->probeHasIdentity([null, null]));
    }

    public function testAuthRequiredJsonResponseIs401WithSuccessFalse(): void
    {
        $c = $this->controllerForUri('/app/');
        $response = $c->probeAuthRequired('/app/voucher?code=X', true);
        self::assertSame(401, self::responseStatus($response));
        $payload = json_decode(self::responseContent($response), true);
        self::assertSame(false, $payload['success']);
        self::assertSame('/app/login?return=' . rawurlencode('/app/voucher?code=X'), $payload['redirect']);
    }

    public function testAuthRequiredHtmlResponseRedirectsToLogin(): void
    {
        $c = $this->controllerForUri('/app/');
        $response = $c->probeAuthRequired('/app/voucher?code=X', false);
        self::assertSame(302, self::responseStatus($response));
    }
}

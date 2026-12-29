<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
        parent::tearDown();
    }

    public function testMatchesParameterizedRouteWithConstraint(): void
    {
        $router = new Router();
        $router->get('/pets/{id:\\d+}/poster', static function (): void {
        });

        $match = $router->match($this->request('GET', '/app/pets/42/poster'));

        $this->assertIsArray($match);
        $this->assertSame(['id' => '42'], $match['params']);
    }

    public function testMatchesHexLengthConstraintWithNestedBraces(): void
    {
        $router = new Router();
        $router->get('/delivery/public/{publicId:[a-f0-9]{32}}', static function (): void {
        });

        $id = 'cafef00d0000000000000000abcdef0a';
        $match = $router->match($this->request('GET', '/app/delivery/public/' . $id));
        $this->assertIsArray($match);
        $this->assertSame(['publicId' => $id], $match['params']);
        $this->assertNull($router->match($this->request('GET', '/app/delivery/public/' . substr($id, 0, 31))));
    }

    public function testCompiledRouteRegexIsCachedAcrossMatches(): void
    {
        $router = new Router();
        $router->get('/orders/{number:[A-Z0-9]+}', static function (): void {
        });

        $this->assertNotNull($router->match($this->request('GET', '/app/orders/ABC123')));
        $this->assertNotNull($router->match($this->request('GET', '/app/orders/XYZ789')));

        $ref = new ReflectionClass($router);
        $property = wxc_test_accessible($ref->getProperty('compiledPatternCache'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $cache = $property->getValue($router);

        $this->assertCount(1, $cache);
        $this->assertArrayHasKey('/orders/{number:[A-Z0-9]+}', $cache);
    }

    public function testHeadFallsBackToGetWhenHeadRouteIsNotRegistered(): void
    {
        $router = new Router();
        $router->get('/health', static function (): void {
        });

        $this->assertNotNull($router->match($this->request('HEAD', '/app/health')));
    }

    public function testAnyRegistersBothGetAndPost(): void
    {
        $router = new Router();
        $router->any('/multi', static function (): void {
        });

        $this->assertNotNull($router->match($this->request('GET', '/app/multi')));
        $this->assertNotNull($router->match($this->request('POST', '/app/multi')));
    }

    public function testPostRouteIsNotMistakenForGetWhenHeadRoutesAbsent(): void
    {
        // HEAD 回落条件 `HEAD && !isset(HEAD)` 弱化为 || 后，
        // 任何方法都会在无 HEAD 路由时被改写成 GET，POST 路由静默失效。
        $router = new Router();
        $router->post('/only-post', static function (): void {
        });

        $this->assertNotNull($router->match($this->request('POST', '/app/only-post')));
        $this->assertNull($router->match($this->request('GET', '/app/only-post')));
    }

    public function testPlaceholderWithoutConstraintMatchesAnySegment(): void
    {
        // {id} 无约束时默认 [^/]+；isset/=== 判断错位会让约束退化为空，路由失配。
        $router = new Router();
        $router->get('/pets/{id}', static function (): void {
        });

        $match = $router->match($this->request('GET', '/app/pets/42'));
        $this->assertNotNull($match);
        $this->assertSame(['id' => '42'], $match['params']);
        $this->assertNull($router->match($this->request('GET', '/app/pets')));
    }

    public function testDispatchResolvesControllerClassAndAction(): void
    {
        // 类名拼接 / 文件路径拼接 / class_exists 反转都会让可用控制器变成 404。
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);

        $router = new Router();
        $router->get('/voucher', 'VoucherUse@use');

        $response = $router->dispatch($this->request('GET', '/app/voucher'));

        $ref = wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'));
        if (PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        $this->assertSame(302, (int) $ref->getValue($response), 'dispatch should reach VoucherUseController::use and jump pending_use when no code');
    }

    private function request(string $method, string $uri): Request
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        return new Request();
    }
}
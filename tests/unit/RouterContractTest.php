<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Router 404 渲染契约：无匹配路由与损坏的 controller@action 处理器均须输出 HTML 404 页，
 * 不得在浏览器 GET 旅程中回落到 Response::error JSON。
 */
final class RouterContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views']);
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
        parent::tearDown();
    }

    public function testCallControllerMissingHandlerReturnsHtmlNotJson(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/Router.php');
        self::assertStringContainsString('function htmlNotFoundResponse(', $source, 'Router 须集中渲染 HTML 404');
        self::assertStringNotContainsString('return Response::error("页面不存在", 404);', $source, 'callController 不得对缺失处理器吐 JSON 404');

        $router = new Router();
        $router->get('/hydra-r05-missing-file', 'HydraR05MissingFile@index');
        $resp = $router->dispatch($this->request('/app/hydra-r05-missing-file'));
        $this->assertHtml404($resp, '缺失控制器文件');

        $router2 = new Router();
        $router2->get('/hydra-r05-missing-method', 'Home@hydraR05MethodDoesNotExist');
        $resp2 = $router2->dispatch($this->request('/app/hydra-r05-missing-method'));
        $this->assertHtml404($resp2, '缺失控制器方法');
    }

    public function testUnmatchedRouteUsesSameHtmlNotFoundResponse(): void
    {
        $router = new Router();
        $resp = $router->dispatch($this->request('/app/no-such-route-hydra-r05'));
        $this->assertHtml404($resp, '无匹配路由');
    }

    private function request(string $uri): Request
    {
        $_SERVER['REQUEST_URI'] = $uri;
        return new Request();
    }

    private function assertHtml404(Response $resp, string $context): void
    {
        $rc = new ReflectionClass(Response::class);
        $statusProp = wxc_test_accessible($rc->getProperty('statusCode'));
        $statusProp->setAccessible(true);
        $contentProp = wxc_test_accessible($rc->getProperty('content'));
        $contentProp->setAccessible(true);
        $headersProp = wxc_test_accessible($rc->getProperty('headers'));
        $headersProp->setAccessible(true);

        self::assertSame(404, $statusProp->getValue($resp), "{$context} 须 HTTP 404");
        $content = (string) $contentProp->getValue($resp);
        self::assertStringContainsString('<!doctype html>', strtolower($content), "{$context} 须输出 HTML 文档");
        self::assertStringContainsString('找不到这个页面', $content, "{$context} 须渲染标准 404 文案");
        self::assertStringNotContainsString('"success":false', $content, "{$context} 不应是 JSON 错误体");
        $headers = (array) $headersProp->getValue($resp);
        self::assertStringContainsString('text/html', (string) ($headers['Content-Type'] ?? ''), "{$context} Content-Type 须为 text/html");
    }
}

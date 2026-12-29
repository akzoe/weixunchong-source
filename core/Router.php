<?php

class Router
{
    private array $routes = [];
    private array $compiledPatternCache = [];

    public function get(string $pattern, $handler): self
    {
        return $this->addRoute('GET', $pattern, $handler);
    }

    public function post(string $pattern, $handler): self
    {
        return $this->addRoute('POST', $pattern, $handler);
    }

    public function any(string $pattern, $handler): self
    {
        $this->addRoute('GET', $pattern, $handler);
        $this->addRoute('POST', $pattern, $handler);
        return $this;
    }

    private function addRoute(string $method, string $pattern, $handler): self
    {
        $this->routes[$method][] = [
            'pattern' => $pattern,
            'handler' => $handler,
        ];

        return $this;
    }

    public function match(Request $request): ?array
    {
        $method = $request->method();
        $uri = $request->uri();

        // RFC 7231 §4.3.2: HEAD 语义等同 GET，仅丢弃响应体。
        // 未显式注册 HEAD 路由时回落到 GET，使 curl -I / CDN 健康检查 / SEO 爬虫正常工作。
        if ($method === 'HEAD' && !isset($this->routes['HEAD'])) {
            $method = 'GET';
        }

        if (!isset($this->routes[$method])) {
            return null;
        }

        foreach ($this->routes[$method] as $route) {
            $params = $this->matchPattern($route['pattern'], $uri);
            if ($params !== false) {
                return [
                    'handler' => $route['handler'],
                    'params' => $params,
                ];
            }
        }

        return null;
    }

    private function matchPattern(string $pattern, string $uri)
    {
        $regex = $this->compilePattern($pattern);

        if (preg_match($regex, $uri, $matches)) {
            return array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
        }

        return false;
    }

    private function compilePattern(string $pattern): string
    {
        if (isset($this->compiledPatternCache[$pattern])) {
            return $this->compiledPatternCache[$pattern];
        }

        return $this->compiledPatternCache[$pattern] = '#^' . preg_replace_callback(
            '#\{(\w+)(?::((?:[^{}]|\{[^{}]*\})*))?\}#',
            function ($matches) {
                $constraint = (isset($matches[2]) && $matches[2] !== '') ? $matches[2] : '[^/]+';
                return "(?P<{$matches[1]}>$constraint)";
            },
            $pattern
        ) . '$#';
    }

    public function dispatch(Request $request): Response
    {
        $match = $this->match($request);

        if (!$match) {
            return $this->htmlNotFoundResponse();
        }

        $handler = $match['handler'];
        $params = $match['params'];

        if (is_string($handler)) {
            return $this->callController($handler, $request, $params);
        }

        if (is_callable($handler)) {
            return $handler($request, $params);
        }

        return Response::error('无效的路由处理器', 500);
    }

    private function callController(string $handler, Request $request, array $params): Response
    {
        [$controllerName, $action] = explode('@', $handler);

        $controllerClass = $controllerName . 'Controller';
        $controllerFile = __DIR__ . '/../controllers/' . $controllerClass . '.php';

        if (!file_exists($controllerFile)) {
            Logger::channel('default')->error("[Router] 控制器文件不存在: {$controllerFile}");
            return $this->htmlNotFoundResponse();
        }

        require_once $controllerFile;

        if (!class_exists($controllerClass)) {
            Logger::channel('default')->error("[Router] 控制器类未定义: {$controllerClass}");
            return $this->htmlNotFoundResponse();
        }

        $controller = new $controllerClass($request);

        if (!method_exists($controller, $action)) {
            Logger::channel('default')->error("[Router] 方法不存在: {$controllerClass}::{$action}");
            return $this->htmlNotFoundResponse();
        }

        return $controller->$action($params);
    }

    private function htmlNotFoundResponse(): Response
    {
        $html = '';
        $errorFile = __DIR__ . '/../views/error/404.php';
        if (file_exists($errorFile)) {
            ob_start();
            include $errorFile;
            $html = ob_get_clean();
        }

        return (new Response())->html($html, 404);
    }
}
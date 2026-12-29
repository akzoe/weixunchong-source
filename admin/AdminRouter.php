<?php
/**
 * Admin 路由分发器。
 * 页面与动作装配事实来自 AdminPageDefinition；本 implementation 只负责分发。
 */

final class AdminRouter
{
    private static array $routes = [];

    public static function load(string $routesFile): void
    {
        self::$routes = require $routesFile;
    }

    /**
     * Decide which admin destination a query maps to. dispatch() only executes it.
     *
     * @return array{kind:'ajax',route:array<string,mixed>}|array{kind:'system',action:array<string,mixed>}|array{kind:'layout'}
     */
    public static function match(string $page, string $action, string $controller = ''): array
    {
        if (empty(self::$routes)) {
            self::load(__DIR__ . '/config/routes.php');
        }
        $ajax = self::findAjaxRoute($page, $action);
        if ($ajax !== null) {
            return ['kind' => 'ajax', 'route' => $ajax];
        }
        $systemActions = self::$routes['system_actions'] ?? [];
        if ($controller === 'system' && isset($systemActions[$action])) {
            return ['kind' => 'system', 'action' => $systemActions[$action]];
        }
        return ['kind' => 'layout'];
    }

    public static function dispatch(Request $request, array $config): void
    {
        $page = (string) ($_GET['page'] ?? 'home');
        $action = (string) ($_GET['action'] ?? '');
        $matched = self::match($page, $action, (string) ($_GET['controller'] ?? ''));
        if ($matched['kind'] === 'ajax') {
            self::executeAjax($matched['route'], $request, $config);
            return;
        }
        if ($matched['kind'] === 'system') {
            self::executeSystem($matched['action']);
            return;
        }
        self::renderLayout($page, $request, $config);
    }

    /** @return array<string,mixed>|null */
    private static function findAjaxRoute(string $page, string $action): ?array
    {
        foreach (self::$routes['ajax'] as $route) {
            if ($route['page'] !== $page) {
                continue;
            }
            if ($route['action_query'] !== null && $route['action_query'] !== $action) {
                continue;
            }
            return $route;
        }
        return null;
    }

    /** @param array<string,mixed> $systemAction */
    private static function executeSystem(array $systemAction): void
    {
        if ($systemAction['require_post'] && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            self::methodNotAllowed();
            return;
        }
        $systemPage = AdminPageDefinition::resolve('system');
        self::requireController((string) $systemPage['controller_file']);
        $controller = new SystemController();
        $controller->{$systemAction['method']}();
        exit;
    }

    private static function executeAjax(array $route, Request $request, array $config): void
    {
        if (!empty($route['require_post']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            self::methodNotAllowed();
            return;
        }
        self::requireController((string) $route['controller_file']);
        $controller = self::instantiate($route['controller'], $route['controller_type'], $request, $config);
        $controller->{$route['method']}();
        exit;
    }

    private static function renderLayout(string $page, Request $request, array $config): void
    {
        $layoutRoutes = self::$routes['layout'] ?? [];
        $default = self::$routes['default_layout'] ?? 'home';
        $page = isset($layoutRoutes[$page]) ? $page : $default;
        $route = $layoutRoutes[$page];

        self::requireController((string) $route['controller_file']);
        $controller = self::instantiate($route['controller'], $route['controller_type'], $request, $config);
        $pageJs = $route['page_script'] !== null ? [(string) $route['page_script']] : [];

        if (AdminWorkspaceResponse::requested()) {
            $controller->{$route['method']}();
            return;
        }
        require_once __DIR__ . '/views/layout/header.php';
        $controller->{$route['method']}();
        require_once __DIR__ . '/views/layout/footer.php';
    }

    private static function requireController(string $file): void
    {
        require_once __DIR__ . '/controllers/' . $file;
    }

    private static function instantiate(string $class, string $type, Request $request, array $config): object
    {
        if ($type === 'config') {
            return new $class($config);
        }
        if ($type === 'none') {
            return new $class();
        }
        return new $class($request);
    }

    private static function methodNotAllowed(): void
    {
        http_response_code(405);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }
}

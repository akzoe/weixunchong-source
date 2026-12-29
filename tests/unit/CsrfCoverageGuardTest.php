<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护：所有非豁免 POST 路由对应 controller method 首段必须校验 CSRF。
 *
 * 历史背景（2026-04-25 R7-1）：前端曾存在发起请求但后端未校验 CSRF 的缺口。
 * 修复后，本测试锁定全部 POST 端点必须验 CSRF，禁止再有"前发后不接"的不对称漏洞。
 *
 * 扫描范围：config/routes/*.php 中 $router->post(...) / $router->any(...) 路由。
 *
 * 豁免（外部签名校验代替 CSRF）：
 *  - PaymentNotify@notifyWechat / @notifyAlipay / @notifyWechatRefund / @notifyAlipayRefund
 *    （4 个支付/退款回调，由 Wxpay/Alipay SDK 验签名）
 *
 * 工作机制：
 *  1. 解析 routes/*.php 提取 (METHOD, PATH, Controller@method)
 *  2. 对非豁免方法，读源文件，确认其前 30 行内出现 CsrfProtection::verify* 校验
 */
final class CsrfCoverageGuardTest extends TestCase
{
    /** Controller@method 形式的豁免清单（外部签名校验已防护，无需 CSRF） */
    private const EXEMPT = [
        'PaymentNotify@notifyWechat',
        'PaymentNotify@notifyAlipay',
        'PaymentNotify@notifyWechatRefund',
        'PaymentNotify@notifyAlipayRefund',
    ];

    public function testEveryPostRouteVerifiesCsrf(): void
    {
        $root = dirname(__DIR__, 2);
        $routesDir = $root . '/config/routes';
        $this->assertDirectoryExists($routesDir);

        $posts = $this->collectPostRoutes($routesDir);
        $this->assertNotEmpty($posts, 'should have collected POST routes');

        $violations = [];
        foreach ($posts as $route) {
            [$path, $handler, $routeFile, $method] = [$route['path'], $route['handler'], $route['file'], $route['method']];
            if (in_array($handler, self::EXEMPT, true)) {
                continue;
            }
            [$ctrlName, $methodName] = explode('@', $handler, 2);
            $ctrlFile = $root . '/controllers/' . $ctrlName . 'Controller.php';
            if (!is_file($ctrlFile)) {
                $violations[] = strtoupper($method) . " {$path}  → {$handler}  (controller file not found: {$ctrlFile})";
                continue;
            }
            $scanLines = $method === 'any' ? 80 : 30;
            if (!$this->methodHasCsrfGuard($ctrlFile, $methodName, $scanLines)) {
                $violations[] = strtoupper($method) . " {$path}  → {$handler}  (首段未见 CsrfProtection::verifyOrDie；"
                    . "见 {$ctrlFile})";
            }
        }

        $this->assertSame(
            [],
            $violations,
            "POST-capable 路由 CSRF 守护失败（违反 根 AGENTS.md 的 controllers/ 章节规则）：\n  - "
                . implode("\n  - ", $violations)
                . "\n\n修复方法：在对应 method 首段加 CsrfProtection::verifyOrDie(...)；"
                . "\n如该路由需要返回 HTML/redirect Response，则使用 CsrfProtection::verify() 并在失败分支立即返回。"
                . "\n如系外部签名校验场景（如支付回调），请在本测试 EXEMPT 常量补充并附理由。"
        );
    }

    public function testEveryAdminPostRouteUsesSecurePostValidator(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = require $root . '/admin/config/routes.php';

        $checks = [];
        foreach ($routes['ajax'] ?? [] as $route) {
            if (empty($route['require_post'])) {
                continue;
            }
            $checks[] = [
                'label' => 'admin ajax page=' . ($route['page'] ?? '') . '&action=' . ($route['action_query'] ?? ''),
                'controller' => (string) ($route['controller'] ?? ''),
                'method' => (string) ($route['method'] ?? ''),
            ];
        }

        foreach ($routes['system_actions'] ?? [] as $action => $route) {
            if (empty($route['require_post'])) {
                continue;
            }
            $checks[] = [
                'label' => 'admin system action=' . $action,
                'controller' => 'SystemController',
                'method' => (string) ($route['method'] ?? ''),
            ];
        }

        $violations = [];
        foreach ($checks as $check) {
            $controllerFile = $this->adminControllerFile($root, $check['controller']);
            if (!is_file($controllerFile)) {
                $violations[] = $check['label'] . ' controller file not found: ' . $controllerFile;
                continue;
            }
            if (!$this->methodHasAdminSecurePostGuard($controllerFile, $check['method'])) {
                $violations[] = $check['label'] . ' → ' . $check['controller'] . '::' . $check['method']
                    . ' 未见 validateSecurePost/validateSecurePostForm/validateAuthorizationProof';
            }
        }

        $this->assertSame([], $violations, "Admin POST 路由安全守护失败：\n  - " . implode("\n  - ", $violations));
    }

    public function testFormSecurePostValidatorEnforcesLiveRoleRecheck(): void
    {
        $root = dirname(__DIR__, 2);
        $src = (string) file_get_contents($root . '/admin/DashboardController.php');
        $this->assertNotSame('', $src, 'DashboardController.php must be readable');

        $body = $this->methodBodyAnyVisibility($src, 'validateSecurePostForm');
        $this->assertNotNull($body, 'validateSecurePostForm() 必须存在');
        $this->assertStringContainsString(
            'recheckAdminRoleLive()',
            (string) $body,
            'validateSecurePostForm() 必须包含 recheckAdminRoleLive()：与 validateSecurePost() 对称，'
                . '防止未来表单态敏感操作绕过实时角色复核'
        );
    }

    public function testLateCsrfVerificationDoesNotSatisfyPostRouteGuard(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'csrf_late_');
        $this->assertIsString($fixture);
        $lines = [
            '<?php',
            'class LateCsrfController {',
            '    public function late(array $params): Response {',
        ];
        for ($i = 0; $i < 35; $i++) {
            $lines[] = '        $sideEffect' . $i . ' = true;';
        }
        $lines[] = "        CsrfProtection::verifyOrDie('CSRF', true);";
        $lines[] = '    }';
        $lines[] = '}';
        file_put_contents($fixture, implode("\n", $lines));

        try {
            $this->assertFalse($this->methodHasCsrfGuard($fixture, 'late', 30));
            $this->assertTrue($this->methodHasCsrfGuard($fixture, 'late', 80));
        } finally {
            @unlink($fixture);
        }
    }

    /**
    * @return array<int, array{method:string,path:string,handler:string,file:string}>
     */
    private function collectPostRoutes(string $dir): array
    {
        $out = [];
        foreach (glob($dir . '/*.php') as $file) {
            $src = file_get_contents($file);
            if ($src === false) {
                continue;
            }
            // $router->post('/path', 'Controller@method', ...) / $router->any(...)
            if (preg_match_all(
                "/\\\$router->(post|any)\(\s*['\"]([^'\"]+)['\"]\s*,\s*['\"]([^'\"]+)['\"]/",
                $src,
                $m,
                PREG_SET_ORDER
            )) {
                foreach ($m as $hit) {
                    $out[] = [
                        'method' => $hit[1],
                        'path' => $hit[2],
                        'handler' => $hit[3],
                        'file' => $file,
                    ];
                }
            }
        }
        return $out;
    }

    private function methodHasCsrfGuard(string $controllerFile, string $methodName, int $scanLines): bool
    {
        $src = file_get_contents($controllerFile);
        if ($src === false) {
            return false;
        }
        $body = $this->methodBody($src, $methodName);
        if ($body === null) {
            return false;
        }
        $lines = preg_split("/\r?\n/", $body) ?: [];
        $head = implode("\n", array_slice($lines, 0, $scanLines));
        return strpos($head, 'CsrfProtection::verifyOrDie') !== false
            || strpos($head, 'CsrfProtection::verify(') !== false;
    }

    private function methodHasAdminSecurePostGuard(string $controllerFile, string $methodName): bool
    {
        $src = file_get_contents($controllerFile);
        if ($src === false) {
            return false;
        }
        $pattern = '/public\s+function\s+' . preg_quote($methodName, '/') . '\s*\(/';
        if (!preg_match($pattern, $src, $mm, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $tail = substr($src, $mm[0][1]);
        $lines = preg_split("/\r?\n/", $tail) ?: [];
        $head = implode("\n", array_slice($lines, 0, 40));
        if (strpos($head, 'validateSecurePost(') !== false
            || strpos($head, 'validateSecurePostForm(') !== false
            || strpos($head, 'validateAuthorizationProof(') !== false
        ) {
            return true;
        }
        $baseFile = dirname($controllerFile, 2) . '/DashboardController.php';
        $baseSrc = is_file($baseFile) ? (string) file_get_contents($baseFile) : '';
        $baseHelper = $this->methodBodyAnyVisibility($baseSrc, 'guardAdminWriteAction');
        $baseGuarded = is_string($baseHelper) && strpos($baseHelper, 'validateSecurePost(') !== false;

        if (strpos($head, '$this->guardAdminWriteAction(') !== false) {
            return $baseGuarded;
        }
        if (strpos($head, '$this->guardAction()') !== false) {
            $helper = $this->methodBodyAnyVisibility($src, 'guardAction');
            if (!is_string($helper)) {
                return false;
            }
            if (strpos($helper, 'validateSecurePost(') !== false) {
                return true;
            }
            return strpos($helper, 'guardAdminWriteAction(') !== false && $baseGuarded;
        }
        return false;
    }

    private function adminControllerFile(string $root, string $controller): string
    {
        $map = [
            'DashboardHomeController' => 'HomeController.php',
            'AdminOrderController' => 'OrderController.php',
        ];
        return $root . '/admin/controllers/' . ($map[$controller] ?? ($controller . '.php'));
    }

    private function methodBodyAnyVisibility(string $src, string $methodName): ?string
    {
        $pattern = '/(?:public|protected|private)\s+function\s+' . preg_quote($methodName, '/') . '\s*\(/';
        if (!preg_match($pattern, $src, $mm, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $open = strpos($src, '{', $mm[0][1]);
        if ($open === false) {
            return null;
        }
        $depth = 0;
        $length = strlen($src);
        for ($i = $open; $i < $length; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $open, $i - $open + 1);
                }
            }
        }
        return null;
    }

    private function methodBody(string $src, string $methodName): ?string
    {
        $pattern = '/public\s+function\s+' . preg_quote($methodName, '/') . '\s*\(/';
        if (!preg_match($pattern, $src, $mm, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $open = strpos($src, '{', $mm[0][1]);
        if ($open === false) {
            return null;
        }

        $depth = 0;
        $length = strlen($src);
        for ($i = $open; $i < $length; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $open, $i - $open + 1);
                }
            }
        }

        return null;
    }
}

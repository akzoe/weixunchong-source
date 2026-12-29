<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护 E2E 测试的零 npm 依赖原则。
 *
 * 现状（2026-04-24 核实）：
 * - `tests/e2e/*.js` 全部使用 Node.js 内置 `http` + `url` + `child_process`
 * - `package.json` 的 `dependencies` 为空，无 Playwright/node-fetch/axios
 * - 优点：零 `npm install` 成本；CI 启动快；无浏览器二进制
 * - 代价：每脚本自实现 CookieJar / redirect chain / header parse
 *
 * 如未来需要引入 Playwright 等浏览器自动化工具，应：
 * 1. 明确触发场景（如需要 JS 执行的场景测试）
 * 2. 与本测试的约束一起升级：把 Playwright 列入白名单
     * 3. 同步更新根 AGENTS.md 的 tests/e2e/ 章节
 *
 * 守护对象：防止未来 LLM/开发者不经意引入 `require('playwright')` 等 npm 依赖，
 *          让 CI 从"开箱即跑"变成"先 npm install"。
 */
final class E2EDependencyTest extends TestCase
{
    /** 禁止在 tests/e2e/ 下出现的 npm require 目标 */
    private const FORBIDDEN_NPM_REQUIRES = [
        'playwright',
        'puppeteer',
        'node-fetch',
        'axios',
        'got',
        'superagent',
    ];

    public function testE2EScriptsUseOnlyNodeBuiltins(): void
    {
        $e2eDir = dirname(__DIR__, 2) . '/tests/e2e';
        $this->assertDirectoryExists($e2eDir);

        $violations = [];
        foreach (glob($e2eDir . '/*.js') as $file) {
            $content = (string) file_get_contents($file);
            $rel = 'tests/e2e/' . basename($file);

            foreach (self::FORBIDDEN_NPM_REQUIRES as $pkg) {
                // 匹配 require('pkg') / require("pkg") / from 'pkg' 等
                $patterns = [
                    "require('{$pkg}')",
                    "require(\"{$pkg}\")",
                    "from '{$pkg}'",
                    "from \"{$pkg}\"",
                ];
                foreach ($patterns as $p) {
                    if (strpos($content, $p) !== false) {
                        $violations[] = "{$rel} references npm package '{$pkg}' — 违反 E2E 零依赖原则";
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "E2E 脚本引入了非内置依赖：\n" . implode("\n", $violations)
            . "\n\n如确需引入，同步更新 package.json + 根 AGENTS.md 的 tests/e2e/ 章节 + 本测试的白名单。"
        );
    }

    public function testPackageJsonKeepsDependenciesEmpty(): void
    {
        $pkgJson = dirname(__DIR__, 2) . '/package.json';
        $this->assertFileExists($pkgJson);

        $pkg = json_decode((string) file_get_contents($pkgJson), true);
        $this->assertIsArray($pkg);

        $deps = $pkg['dependencies'] ?? [];
        $this->assertSame(
            [],
            $deps,
            'package.json dependencies 必须保持为空对象；E2E 走 Node 内置模块，'
            . '如需新增请同步更新本测试与 根 AGENTS.md 的 tests/e2e/ 章节'
        );
    }

    public function testNodeRunAllIsTheOnlyE2ERunner(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertFileExists($root . '/tests/e2e/run-all.js');
        $this->assertFileDoesNotExist($root . '/tests/run-e2e.sh');
    }

    public function testRunAllPreflightsAppReachabilityBeforeSuites(): void
    {
        $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/e2e/run-all.js');

        $this->assertStringContainsString('preflightBaseUrl', $runner);
        $this->assertStringContainsString("E2E_SKIP_PREFLIGHT", $runner);
        $this->assertStringContainsString("new URL('/app/'", $runner);
        $this->assertStringContainsString('process.exit(2)', $runner);
    }

    public function testPhpDevRouterServesAppStaticAssets(): void
    {
        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/tools/php-dev-router.php');

        $this->assertStringContainsString("strpos(\$uri, '/app/assets/') === 0", $router);
        $this->assertStringContainsString("strpos(\$uri, '/app/admin/assets/') === 0", $router);
        $this->assertStringContainsString("'css' => 'text/css; charset=utf-8'", $router);
        $this->assertStringContainsString("'js' => 'application/javascript; charset=utf-8'", $router);
    }

    public function testPhpDevRouterMirrorsPublicPosterRewrites(): void
    {
        $root = dirname(__DIR__, 2);
        $router = (string) file_get_contents($root . '/tools/php-dev-router.php');
        $rewrite = (string) file_get_contents($root . '/deploy/nginx-rewrite.conf');
        $orderPattern = '[0-9]{10}|[0-9]{18}|[0-9]{14}[0-9A-Fa-f]{8}(?:[0-9A-Fa-f]{8})?';

        foreach ([$router, $rewrite] as $publicRewrite) {
            $this->assertStringContainsString('^/page/(' . $orderPattern . ')\\.html$', $publicRewrite);
            $this->assertStringContainsString('^/haibao/(a4|phone)/(' . $orderPattern . ')$', $publicRewrite);
        }
        $this->assertStringContainsString('poster/page/', $router);
        $this->assertStringContainsString("'poster/' . \$m[1] . '/' . \$m[2]", $router);
        foreach ([$router, $rewrite] as $managedRewrite) {
            $this->assertStringContainsString("/p/([a-f0-9]{32})", $managedRewrite);
            $this->assertStringContainsString('delivery/public/', $managedRewrite);
        }
    }

    public function testPublicPosterRewriteOrderPatternRejectsPrivateAndMalformedIdentifiers(): void
    {
        $pattern = '/^(?:[0-9]{10}|[0-9]{18}|[0-9]{14}[0-9A-Fa-f]{8}(?:[0-9A-Fa-f]{8})?)$/';

        foreach ([
            '1660000001',
            '123456789012345678',
            '20260731123045abcdef12',
            '20260731123045abcdef1234567890',
        ] as $orderNumber) {
            $this->assertSame(1, preg_match($pattern, $orderNumber), $orderNumber);
        }

        foreach ([
            '123456789',
            '12345678901',
            'RF20260731123045abcdef12',
            'RP20260731123045abcdef1234567890',
            '20260731123045abcdef1g',
            '20260731123045abcdef12/extra',
            '../20260731123045abcdef12',
        ] as $orderNumber) {
            $this->assertSame(0, preg_match($pattern, $orderNumber), $orderNumber);
        }
    }

    public function testAdminAuthHelperDoesNotOverwriteNonTestUsers(): void
    {
        $helper = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/e2e/admin-auth-helper.js');

        $this->assertStringContainsString('refuse to overwrite existing non-test user', $helper);
        $this->assertStringContainsString('refuse non-test seed for non-synthetic openid', $helper);
        $this->assertStringContainsString('if (!$isTestDb)', $helper);
        $this->assertMatchesRegularExpression('/if \(\!\$isTestDb\)[\s\S]*INSERT INTO wx_users[\s\S]*?\)"[\s\S]*?\} else \{[\s\S]*ON DUPLICATE KEY UPDATE/', $helper);
    }

    public function testDashboardSecurityDeferredChecksHaveNarrowJustifications(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/e2e/dashboard-security.js');

        foreach (['T06 rate limit threshold', 'T07 cookie cleared POST', 'T08 XSS reflection', 'T09 path traversal'] as $check) {
            $this->assertStringContainsString($check, $script);
        }
        $this->assertStringContainsString('T05 second password: 有 CSRF 但缺二级密码', $script);
        $this->assertStringContainsString('testT05_SecondPasswordMissingRejected', $script);
        foreach (['TODO', '后续实现', 'T03~T09'] as $broadSkip) {
            $this->assertStringNotContainsString($broadSkip, $script, 'dashboard-security skips must be narrow and explicitly justified');
        }
        $this->assertStringContainsString('rate-limit state is intentionally file-backed', $script);
        $this->assertStringContainsString('legacy cms.delete endpoint was removed', $script);
    }
}

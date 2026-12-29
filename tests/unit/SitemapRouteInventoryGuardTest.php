<?php

use PHPUnit\Framework\TestCase;

final class SitemapRouteInventoryGuardTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    public function testSitemapHtmlListsConfiguredFrontendRouteFacts(): void
    {
        $html = $this->sitemapHtml();
        $inventory = $this->sitemapRouteInventory($html, false);

        foreach ($this->configuredFrontendRoutes() as $route) {
            $key = $route['method'] . ' ' . $this->normalizeRoutePath('/app' . $route['path'], false);

            $this->assertArrayHasKey(
                $key,
                $inventory,
                $route['file'] . ' route ' . $route['method'] . ' /app' . $route['path'] .
                ' must appear in sitemap.html as an internal route fact.'
            );
            $this->assertStringContainsString(
                $route['handler'],
                $html,
                $route['file'] . ' handler ' . $route['handler'] . ' must be represented in sitemap.html.'
            );
        }
    }

    public function testSitemapHtmlListsConfiguredAdminRouteFacts(): void
    {
        $html = $this->sitemapHtml();
        $inventory = $this->sitemapRouteInventory($html, true);

        foreach ($this->configuredAdminRoutes() as $route) {
            $key = $route['method'] . ' ' . $this->normalizeRoutePath($route['url'], true);

            $this->assertArrayHasKey(
                $key,
                $inventory,
                'admin/config/routes.php route ' . $route['method'] . ' ' . $route['url'] .
                ' must appear in sitemap.html as an internal route fact.'
            );
            $this->assertStringContainsString(
                $route['handler'],
                $html,
                'admin/config/routes.php handler ' . $route['handler'] . ' must be represented in sitemap.html.'
            );
        }
    }

    public function testRouteInventoryOnlyNavigatesGetCapableRoutes(): void
    {
        $html = $this->sitemapHtml();
        $inventory = $this->sitemapRouteInventory($html, false);
        $hrefs = $this->sitemapHrefs($html);

        foreach ($this->configuredFrontendRoutes() as $route) {
            $key = $route['method'] . ' ' . $this->normalizeRoutePath('/app' . $route['path'], false);
            $this->assertArrayHasKey(
                $key,
                $inventory,
                'Configured route ' . $route['method'] . ' /app' . $route['path'] .
                ' should remain visible in sitemap.html inventory text.'
            );

            if (strpos($route['path'], '{') !== false) {
                continue;
            }

            $href = '/app' . ($route['path'] === '/' ? '/' : $route['path']);
            if ($route['method'] === 'POST') {
                $this->assertNonNavigableRouteFact(
                    $html,
                    'POST',
                    $href,
                    !$this->frontendPathAllowsGet($route['path'])
                );
                continue;
            }

            // A GET handler is not necessarily a GET page: checkout, refunds,
            // OAuth callback and resource reads require real per-user proof.
            $contextBound = [
                '/buy', '/buy/success', '/buy/payment-recovery', '/buy/claim-status',
                '/payment/checkout', '/payment/check-status', '/api/draft/get',
                '/aftersales', '/delivery/aftersales', '/voucher/claim',
                '/order', '/user/materials/download', '/login/start', '/login/callback',
            ];
            if (in_array($route['path'], $contextBound, true)) {
                $this->assertNonNavigableRouteFact($html, $route['method'], $href, true);
                $this->assertFalse(
                    $this->hrefExists($href, $hrefs),
                    'Context-dependent GET handler must not be advertised as a working link: ' . $href
                );
                continue;
            }

            $this->assertTrue(
                $this->hrefExists($href, $hrefs),
                'Self-contained GET entry should link to ' . $href . '.'
            );
        }

        foreach ($this->configuredAdminRoutes() as $route) {
            if ($route['requires_post']) {
                $this->assertNonNavigableRouteFact($html, 'POST', $route['url'], true);
                continue;
            }

            $this->assertContains(
                $route['url'],
                $hrefs,
                'GET Admin sitemap route should link to ' . $route['url'] . '.'
            );
        }
    }

    public function testGoneAndDenyBoundariesAreRecordedWithoutNavigationLinks(): void
    {
        $html = $this->sitemapHtml();

        foreach (['gone', 'deny'] as $boundary) {
            preg_match_all(
                '/<(?!a\\b)[^>]*data-route-boundary="' . $boundary . '"[^>]*>/',
                $html,
                $matches
            );
            $this->assertNotEmpty($matches[0], $boundary . ' boundaries must remain visible as non-navigable route facts.');
        }

        foreach ([
            '/app/controllers/notify-voucher.php',
            '/app/controllers/notify-voucher-alipay.php',
            '/app/controllers/pay-voucher.php',
            '/app/controllers/pay-voucher-alipay.php',
            '/app/controllers/ip_proxy.php',
            '/app/controllers/fetch_top_info.php',
            '/app/AGENTS.md',
            '/app/docs/',
            '/app/tmp/',
            '/app/TMP/',
            '/app/.kiro/',
            '/app/vendor/',
            '/app/tasks/',
            '/app/core/',
            '/app/config/',
            '/app/database/',
            '/app/scripts/',
            '/app/tools/',
            '/app/tests/',
            '/app/logs/',
            '/app/rate_limit/',
        ] as $path) {
            $this->assertStringNotContainsString('href="' . $path . '"', $html, $path . ' must not be advertised as navigable.');
        }
    }

    public function testSitemapHtmlUsesCurrentOpaqueDashboardTicketParameters(): void
    {
        $html = $this->sitemapHtml();
        // Ticket parameters are a route fact, never a clickable fake credential.
        preg_match_all('/data-route-path="([^"]*dt_k=[^"]+)"/', $html, $ticketMatches);
        $ticketHrefs = $ticketMatches[1] ?? [];
        $this->assertStringNotContainsString('href="/app/admin/index.php?dt_k=', $html);

        $this->assertStringNotContainsString('dt_o', $html);
        $this->assertStringNotContainsString('dt_n', $html);
        $this->assertCount(1, $ticketHrefs, 'sitemap.html should contain one DashboardTicket audit link.');

        $query = (string) parse_url($ticketHrefs[0], PHP_URL_QUERY);
        parse_str($query, $parameters);
        $parameterNames = array_keys($parameters);
        sort($parameterNames);

        $this->assertSame(
            ['dt_k', 'dt_s', 'dt_t'],
            $parameterNames,
            'DashboardTicket audit links must use only the current opaque dt_k/dt_t/dt_s contract.'
        );
    }

    public function testSitemapHtmlViewInventoryExactlyMatchesTrackedRuntimeViews(): void
    {
        $trackedViews = $this->trackedFiles(['views', 'admin/views'], '.php');
        $expected = $trackedViews;
        preg_match_all(
            '/\bVIEW ((?:admin\/)?views\/[A-Za-z0-9._\/-]+\.php)\b/',
            $this->sitemapHtml(),
            $matches
        );
        $actual = $matches[1];
        sort($actual);

        $this->assertSame(
            $expected,
            $actual,
            'sitemap.html VIEW entries must exactly match tracked front and admin runtime view files.'
        );
    }

    public function testSitemapHtmlBusinessJavascriptInventoryExactlyMatchesTrackedRuntimeFiles(): void
    {
        $expected = $this->trackedFiles(['assets/js', 'admin/assets/js'], '.js');
        preg_match_all(
            '#\bJS /app/((?:admin/)?assets/js/[A-Za-z0-9._/-]+\.js)\b#',
            $this->sitemapHtml(),
            $matches
        );
        $actual = $matches[1];
        sort($actual);

        $this->assertSame(
            $expected,
            $actual,
            'sitemap.html business JS entries must exactly match current front and admin runtime files.'
        );
    }

    public function testSitemapHtmlDoesNotReferenceRetiredModulesDocument(): void
    {
        $this->assertStringNotContainsString('docs/modules.mmd', $this->sitemapHtml());
    }

    public function testSitemapHtmlListsEveryConsoleCommand(): void
    {
        $html = $this->sitemapHtml();
        $files = glob(self::REPO_ROOT . '/core/cli/commands/*Command.php') ?: [];
        $this->assertNotEmpty($files, 'core/cli/commands must contain console commands.');

        $names = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match("/protected static \\\$defaultName = '([^']+)';/", $source, $match) !== 1) {
                continue;
            }
            $names[] = $match[1];
        }
        sort($names);
        $this->assertNotEmpty($names, 'CLI command inventory parser collected no defaultName values.');

        preg_match_all('/php bin\/console ([a-z]+:[a-z-]+)/', $html, $listed);
        $actual = $listed[1];
        sort($actual);

        $this->assertSame(
            $names,
            $actual,
            'sitemap.html section 19 must list every core/cli/commands defaultName exactly once.'
        );
    }

    /**
     * @return array<int, array{method: string, path: string, handler: string, file: string}>
     */
    private function configuredFrontendRoutes(): array
    {
        $files = glob(self::REPO_ROOT . '/config/routes/*.php') ?: [];
        sort($files);
        $this->assertNotEmpty($files, 'config/routes/*.php must contain route modules.');

        $routes = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $callCount = preg_match_all('/\$router->(?:get|post|any)\s*\(/', $source);
            preg_match_all(
                '/\$router->(get|post|any)\(\s*\'([^\']+)\'\s*,\s*\'([^\']+)\'(?:\s*,\s*\'[^\']+\')?\s*\)/s',
                $source,
                $matches,
                PREG_SET_ORDER
            );

            $relativeFile = substr($file, strlen(self::REPO_ROOT) + 1);
            $this->assertSame(
                $callCount,
                count($matches),
                $relativeFile . ' contains a route declaration shape this guard does not parse.'
            );

            foreach ($matches as $match) {
                $routes[] = [
                    'method' => strtoupper($match[1]),
                    'path' => $match[2],
                    'handler' => $match[3],
                    'file' => $relativeFile,
                ];
            }
        }

        $this->assertNotEmpty($routes, 'Frontend route inventory parser collected no routes.');

        return $routes;
    }

    /**
     * @return array<int, array{method: string, url: string, handler: string, requires_post: bool}>
     */
    private function configuredAdminRoutes(): array
    {
        $config = require self::REPO_ROOT . '/admin/config/routes.php';
        $routes = [];

        foreach (($config['layout'] ?? []) as $page => $route) {
            $routes[] = [
                'method' => 'GET',
                'url' => '/app/admin/index.php?page=' . $page,
                'handler' => $this->adminHandler($route['controller'], $route['method']),
                'requires_post' => false,
            ];
        }

        foreach (($config['ajax'] ?? []) as $route) {
            $url = '/app/admin/index.php?page=' . $route['page'];
            if ($route['action_query'] !== null) {
                $url .= '&action=' . $route['action_query'];
            }

            $routes[] = [
                'method' => !empty($route['require_post']) ? 'POST' : 'GET',
                'url' => $url,
                'handler' => $this->adminHandler($route['controller'], $route['method']),
                'requires_post' => !empty($route['require_post']),
            ];
        }

        foreach (($config['system_actions'] ?? []) as $action => $route) {
            $routes[] = [
                'method' => !empty($route['require_post']) ? 'POST' : 'GET',
                'url' => '/app/admin/index.php?controller=system&action=' . $action,
                'handler' => 'System@' . $route['method'],
                'requires_post' => !empty($route['require_post']),
            ];
        }

        $this->assertNotEmpty($routes, 'admin/config/routes.php route inventory parser collected no routes.');

        return $routes;
    }

    private function sitemapHtml(): string
    {
        $html = file_get_contents(self::REPO_ROOT . '/sitemap.html');
        $this->assertNotFalse($html, 'sitemap.html must exist and be readable.');

        return html_entity_decode((string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    private function sitemapRouteInventory(string $html, bool $keepQuery): array
    {
        preg_match_all('#\b(GET|POST|ANY)\s+(/app(?:/[^\s<]*)?)#', $html, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches, 'sitemap.html must contain method/path route inventory entries.');

        $inventory = [];
        foreach ($matches as $match) {
            $path = $this->normalizeRoutePath($match[2], $keepQuery);
            $inventory[$match[1] . ' ' . $path] = $match[0];
        }

        return $inventory;
    }

    /**
     * @return array<int, string>
     */
    private function sitemapHrefs(string $html): array
    {
        preg_match_all('/href="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    private function normalizeRoutePath(string $path, bool $keepQuery): string
    {
        if (strpos($path, '/app') === 0) {
            $path = substr($path, 4);
        }
        if ($path === '') {
            $path = '/';
        }
        if (!$keepQuery) {
            $queryPos = strpos($path, '?');
            if ($queryPos !== false) {
                $path = substr($path, 0, $queryPos);
            }
        }

        return (string) preg_replace('#\{([A-Za-z_][A-Za-z0-9_]*)(?::[^/]+)?\}#', '{$1}', $path);
    }

    private function adminHandler(string $controller, string $method): string
    {
        return preg_replace('/Controller$/', '', $controller) . '@' . $method;
    }

    /**
     * @param array<int, string> $hrefs
     */
    private function assertNonNavigableRouteFact(
        string $html,
        string $method,
        string $path,
        bool $mustNotLink
    ): void {
        $this->assertStringContainsString(
            'data-route-method="' . $method . '" data-route-path="' . $path . '"',
            $html,
            $method . ' route ' . $path . ' must have a non-navigable inventory row.'
        );
        if ($mustNotLink) {
            $this->assertDoesNotMatchRegularExpression(
                '#<a[^>]+href="' . preg_quote($path, '#') . '"[^>]*>[^<]*<span[^>]*>POST ' . preg_quote($path, '#') . '</span>#',
                $html,
                $method . ' route ' . $path . ' inventory fact must not itself be a GET link.'
            );
        }
    }

    private function frontendPathAllowsGet(string $path): bool
    {
        foreach ($this->configuredFrontendRoutes() as $route) {
            if ($route['method'] === 'GET' && $route['path'] === $path) {
                return true;
            }
        }

        return false;
    }

    private function hrefExists(string $expectedPath, array $hrefs): bool
    {
        foreach ($hrefs as $href) {
            if ($href === $expectedPath || strpos($href, $expectedPath . '?') === 0) {
                return true;
            }
        }

        return false;
    }


    /**
     * @param array<int, string> $roots
     * @return array<int, string>
     */
    private function trackedFiles(array $roots, string $extension): array
    {
        $command = 'git -C ' . escapeshellarg(self::REPO_ROOT) . ' ls-files --';
        foreach ($roots as $root) {
            $command .= ' ' . escapeshellarg($root);
        }

        exec($command . ' 2>&1', $tracked, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $tracked));

        $untrackedCommand = 'git -C ' . escapeshellarg(self::REPO_ROOT) . ' ls-files --others --exclude-standard --';
        foreach ($roots as $root) {
            $untrackedCommand .= ' ' . escapeshellarg($root);
        }
        exec($untrackedCommand . ' 2>&1', $untracked, $untrackedExitCode);
        $this->assertSame(0, $untrackedExitCode, implode("\n", $untracked));

        $files = array_values(array_filter(
            array_unique(array_merge($tracked, $untracked)),
            static function (string $path) use ($extension): bool {
                return substr($path, -strlen($extension)) === $extension
                    && is_file(self::REPO_ROOT . '/' . $path);
            }
        ));
        sort($files);

        return $files;
    }
}

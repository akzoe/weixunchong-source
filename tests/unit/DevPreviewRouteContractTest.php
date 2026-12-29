<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 本地预览导航是开发辅助入口：无显式本地门槛时必须拒绝，且不得进入生产路由或部署内容。
 */
final class DevPreviewRouteContractTest extends TestCase
{
    public function testPreviewHubFailsClosedWithoutLocalGate(): void
    {
        $result = $this->requestPreviewHub();

        self::assertSame(404, $result['status']);
        self::assertSame('Not Found', $result['body']);
        self::assertStringNotContainsString('页面直达导航', $result['body']);
    }

    /**
     * @dataProvider localPreviewGateProvider
     */
    public function testPreviewHubIsAvailableWithTestingAndAnExplicitLocalGate(string $name, string $value): void
    {
        $result = $this->requestLocalRouter('/app/__dev_preview__', 'GET', $name, $value, 'testing');

        self::assertSame(200, $result['status'], $result['body']);
        self::assertStringContainsString('页面直达导航', $result['body']);
        self::assertStringNotContainsString('Not Found', $result['body']);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function localPreviewGateProvider(): array
    {
        return [
            'automatic local login' => ['DEBUG_AUTO_LOGIN', '1'],
            'explicit preview switch' => ['WXC_DEV_PREVIEW', '1'],
        ];
    }

    public function testPreviewPaymentResultsUseTwoDistinctCheckoutEntries(): void
    {
        $result = $this->requestLocalRouter('/app/__dev_preview__', 'GET', 'DEBUG_AUTO_LOGIN', '1', 'testing');
        $dom = new DOMDocument();
        $dom->loadHTML($result['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        self::assertSame(0, $xpath->query('//a[starts-with(@href,"/app/buy/success")]')->length);
        $buttons = $xpath->query('//button[@data-checkout]');
        self::assertSame(2, $buttons->length);
        $orders = [];
        foreach ($buttons as $button) {
            $url = $button->getAttribute('data-checkout');
            self::assertSame('/app/payment/checkout', parse_url($url, PHP_URL_PATH));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('select', $query['method']);
            self::assertNotEmpty($query['order_number']);
            $orders[] = $query['order_number'];
        }
        self::assertCount(2, array_unique($orders));
    }

    public function testTestingEnvironmentAloneCannotEnablePreviewHub(): void
    {
        $result = $this->requestLocalRouter('/app/__dev_preview__', 'GET', null, null, 'testing');

        self::assertSame(404, $result['status']);
        self::assertSame('Not Found', $result['body']);

        $root = dirname(__DIR__, 2);
        $launcher = (string) file_get_contents($root . '/tools/start-dev-preview.sh');
        $prepare = (string) file_get_contents($root . '/tools/prepare-integration-db.sh');
        self::assertStringContainsString('export ENV="testing"', $launcher);
        self::assertStringContainsString('export DEBUG_AUTO_LOGIN="1"', $launcher);
        self::assertStringContainsString('export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"', $launcher);
        self::assertStringContainsString('WXC_DEV_START_MYSQL:-0', $launcher);
        self::assertStringContainsString('WXC_REQUIRE_READY_TEST_DB=1', $launcher);
        self::assertStringContainsString('ENV_FILE="$ROOT/.env.php.test"', $prepare);
        self::assertStringContainsString('*_test) ENV_FILE="$APP_CONFIG_PATH" ;;', $prepare);
        self::assertStringContainsString('WXC_REQUIRE_READY_TEST_DB:-0', $prepare);
        self::assertStringContainsString('设置 WXC_DEV_START_MYSQL=1 后可启动 Docker MySQL。', $prepare);
        self::assertLessThan(
            strpos($launcher, 'bash "$ROOT/tools/prepare-integration-db.sh"'),
            strpos($launcher, 'export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"')
        );
    }

    public function testPreviewHubRejectsNonLoopbackRequest(): void
    {
        $result = $this->requestLocalRouter('/app/__dev_preview__', 'GET', 'WXC_DEV_PREVIEW', '1', 'testing', '192.0.2.10');

        self::assertSame(404, $result['status']);
        self::assertSame('Not Found', $result['body']);
    }

    /**
     * @dataProvider falseLookingPreviewGateProvider
     */
    public function testPreviewHubRejectsFalseLookingGateValues(string $name, string $value): void
    {
        $result = $this->requestLocalRouter('/app/__dev_preview__', 'GET', $name, $value, 'testing');

        self::assertSame(404, $result['status'], $value);
        self::assertSame('Not Found', $result['body'], $value);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function falseLookingPreviewGateProvider(): array
    {
        return [
            'automatic login zero' => ['DEBUG_AUTO_LOGIN', '0'],
            'automatic login false' => ['DEBUG_AUTO_LOGIN', 'false'],
            'preview switch zero' => ['WXC_DEV_PREVIEW', '0'],
            'preview switch false' => ['WXC_DEV_PREVIEW', 'false'],
        ];
    }

    /**
     * @dataProvider repositoryRootPathProvider
     */
    public function testDevRouterNeverServesRepositoryRootFiles(string $uri): void
    {
        $result = $this->requestLocalRouter($uri);

        self::assertSame(404, $result['status'], $uri);
        self::assertSame('Not Found', $result['body'], $uri);
    }

    /** @return array<string,array{0:string}> */
    public static function repositoryRootPathProvider(): array
    {
        return [
            'managed config' => ['/.env.php'],
            'dependency lockfile' => ['/composer.lock'],
            'tool PHP file' => ['/tools/check-view-escaping.php'],
            'test PHP file' => ['/tests/tools/seed-interaction-fixtures.php'],
        ];
    }

    public function testPreviewHubRequiresGetAndUsesScopedRuntimePaths(): void
    {
        $result = $this->requestLocalRouter('/app/__dev_preview__', 'POST', 'WXC_DEV_PREVIEW', '1', 'testing');
        self::assertSame(404, $result['status']);
        self::assertSame('Not Found', $result['body']);

        $root = dirname(__DIR__, 2);
        $launcher = (string) file_get_contents($root . '/tools/start-dev-preview.sh');
        $standardLauncher = (string) file_get_contents($root . '/tools/start-dev-server.sh');
        $hub = (string) file_get_contents($root . '/tools/dev-preview-hub.php');
        self::assertStringContainsString('WXC_DEV_HOST must be 127.0.0.1', $launcher);
        self::assertStringContainsString('WXC_DEV_HOST must be 127.0.0.1', $standardLauncher);
        self::assertStringContainsString('PID 文件未指向本仓库 dev server', $standardLauncher);
        self::assertStringContainsString('ps -p "$old_pid" -o command=', $standardLauncher);
        self::assertStringContainsString('wxc-dev-preview-${REPO_KEY}-${PORT}', $launcher);
        self::assertStringContainsString('WXC_DEV_PREVIEW_MANIFEST', $launcher);
        self::assertStringContainsString('PID 文件未指向本仓库 dev server', $launcher);
        self::assertStringContainsString('ps -p "$old_pid" -o command=', $launcher);
        self::assertStringContainsString('PID_FILES=(', (string) file_get_contents($root . '/tools/stop-dev-server.sh'));
        self::assertStringContainsString("getenv('WXC_DEV_PREVIEW_MANIFEST')", $hub);
    }

    public function testPreviewHubRemainsOutsideProductionRoutesAndDeploymentPayload(): void
    {
        $root = dirname(__DIR__, 2);
        $router = (string) file_get_contents($root . '/tools/php-dev-router.php');
        $hub = 'dev-preview-hub.php';
        $endpoint = '__dev_preview__';

        $gatePosition = strpos($router, $endpoint);
        $hubPosition = strpos($router, $hub);
        self::assertIsInt($gatePosition);
        self::assertIsInt($hubPosition);
        self::assertLessThan($hubPosition, $gatePosition);
        self::assertStringContainsString('$_SERVER[\'REQUEST_METHOD\'] !== \'GET\'', $router);
        self::assertStringContainsString('REMOTE_ADDR', $router);

        $routeFiles = array_merge([$root . '/config/routes.php'], glob($root . '/config/routes/*.php') ?: []);
        foreach ($routeFiles as $routeFile) {
            $routeSource = (string) file_get_contents($routeFile);
            self::assertSame(false, strpos($routeSource, $endpoint), basename($routeFile) . ' must not expose the local preview endpoint');
            self::assertSame(false, strpos($routeSource, $hub), basename($routeFile) . ' must not load the local preview hub');
        }

        $deployIgnore = (string) file_get_contents($root . '/.deployignore');
        self::assertMatchesRegularExpression('/^tools\/$/m', $deployIgnore);
    }

    /** @return array{status:int,body:string} */
    private function requestPreviewHub(?string $gateName = null, ?string $gateValue = null): array
    {
        return $this->requestLocalRouter('/app/__dev_preview__', 'GET', $gateName, $gateValue);
    }

    /** @return array{status:int,body:string} */
    private function requestLocalRouter(string $uri, string $method = 'GET', ?string $gateName = null, ?string $gateValue = null, ?string $environment = null, string $remoteAddress = '127.0.0.1'): array
    {
        $routerPath = dirname(__DIR__, 2) . '/tools/php-dev-router.php';
        $script = <<<'PHP'
foreach (['ENV', 'DEBUG_AUTO_LOGIN', 'WXC_DEV_PREVIEW'] as $name) {
    putenv($name);
}
if (__ENVIRONMENT__ !== null) {
    putenv('ENV=' . __ENVIRONMENT__);
}
if (__GATE_NAME__ !== null) {
    putenv(__GATE_NAME__ . '=' . __GATE_VALUE__);
}
$_SERVER['REQUEST_URI'] = __URI__;
$_SERVER['REQUEST_METHOD'] = __METHOD__;
$_SERVER['REMOTE_ADDR'] = __REMOTE_ADDRESS__;
ob_start();
include __ROUTER_PATH__;
$body = (string) ob_get_clean();
echo json_encode([
    'status' => http_response_code() ?: 200,
    'body' => $body,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
PHP;
        $script = str_replace(
            ['__GATE_NAME__', '__GATE_VALUE__', '__ENVIRONMENT__', '__URI__', '__METHOD__', '__REMOTE_ADDRESS__', '__ROUTER_PATH__'],
            [var_export($gateName, true), var_export($gateValue, true), var_export($environment, true), var_export($uri, true), var_export($method, true), var_export($remoteAddress, true), var_export($routerPath, true)],
            $script
        );

        $output = [];
        $exitCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);
        $raw = implode("\n", $output);
        self::assertSame(0, $exitCode, $raw);

        $result = json_decode($raw, true);
        self::assertIsArray($result, $raw);
        self::assertIsInt($result['status'] ?? null, $raw);
        self::assertIsString($result['body'] ?? null, $raw);

        return ['status' => $result['status'], 'body' => $result['body']];
    }
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/HomeController.php';

final class HomeControllerTest extends IntegrationTestCase
{
    private string $suffix;
    private string $openid;
    private string $requestIp;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        $appConfig = require APP_ROOT . '/config/app.php';
        View::init($appConfig['view']);

        $this->suffix = strtoupper(bin2hex(random_bytes(4)));
        $this->openid = 'oTEST_HOME_' . $this->suffix;
        $this->requestIp = '10.0.0.' . (string) random_int(2, 250);

        $this->cleanupRecords();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->cleanupRecords();
        }

        $_GET = [];
        $_POST = [];
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }

        EnvConfig::resetForTesting();
        $this->resetConfigCache();

        $envDetector = new ReflectionClass(EnvDetector::class);
        $cachedEnvironment = wxc_test_accessible($envDetector->getProperty('cached'));
        $cachedEnvironment->setAccessible(true);
        $cachedEnvironment->setValue(null, null);

        $auth = new ReflectionClass(Auth::class);
        $authConfig = wxc_test_accessible($auth->getProperty('config'));
        $authConfig->setAccessible(true);
        $authConfig->setValue(null, null);

        parent::tearDown();
    }

    public function testWechatHomeStartsSilentLoginWhenIdentitySessionIsMissing(): void
    {
        // 本用例验证真实缺失身份的 OAuth 门；不得继承本地 .env.php.test 的调试自动登录。
        EnvConfig::override('DEBUG_MODE', false);
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        $this->resetConfigCache();
        $auth = new ReflectionClass(Auth::class);
        $authConfig = wxc_test_accessible($auth->getProperty('config'));
        $authConfig->setValue(null, null);
        $this->bootHomeContext(null);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0 PHPUnit';

        $response = (new HomeController(new Request()))->index([]);
        $ref = new ReflectionClass($response);
        $statusProperty = wxc_test_accessible($ref->getProperty('statusCode'));
        $statusProperty->setAccessible(true);
        $headersProperty = wxc_test_accessible($ref->getProperty('headers'));
        $headersProperty->setAccessible(true);

        self::assertSame(302, $statusProperty->getValue($response));
        self::assertSame('/app/login/start?return=%2Fapp%2F', $headersProperty->getValue($response)['Location'] ?? null);
    }

    public function testHomeIndexEmitsSessionPrefillWithoutCapturedAt(): void
    {
        $this->bootHomeContext($this->openid);
        $_SESSION[HomePrefillService::SESSION_KEY] = [
            'species' => 'CAT',
            'pet_name' => '橘座',
            'breed' => '中华田园猫',
            'gender' => '公',
            'size' => '中型',
            'color' => '橘色',
            'lost_date' => '2026-04-20',
            'lost_area' => '北京市朝阳区',
            'lost_location' => '朝阳公园南门',
            'contact_name' => '测试用户',
            'contact_phone' => '13800138000',
            'description' => '橘猫一只',
            'photos' => ['https://img.weixunchong.com/home-prefill-test.jpg'],
            'captured_at' => time(),
        ];

        $html = $this->extractHtmlResponse((new HomeController(new Request()))->index([]));
        $appData = $this->extractAppDataJson($html);

        self::assertArrayHasKey('homePrefill', $appData);
        self::assertSame('橘座', $appData['homePrefill']['pet_name'] ?? null);
        self::assertSame('13800138000', $appData['homePrefill']['contact_phone'] ?? null);
        self::assertSame('CAT', $appData['homePrefill']['species'] ?? null);
        self::assertArrayNotHasKey('captured_at', $appData['homePrefill']);
        self::assertStringContainsString('橘座', $html);
        self::assertStringContainsString('13800138000', $html);
        self::assertStringNotContainsString('captured_at', $html);
    }

    public function testHomeFooterShowsDashboardEntryForAdminUserOnly(): void
    {
        $guestHtml = $this->renderHome(null);
        self::assertStringNotContainsString('管理后台', $guestHtml);
        self::assertStringNotContainsString('/app/admin/index.php', $guestHtml);

        $this->seedUser('');
        $normalHtml = $this->renderHome($this->openid);
        self::assertStringNotContainsString('/app/admin/index.php', $normalHtml);
        // #407 基线：页尾「用户中心」入口更名为「我的」。
        self::assertStringContainsString('href="/app/user">我的</a>', $normalHtml);

        $this->db->update('wx_users', ['admin_role' => 'admin'], 'openid = ?', [$this->openid]);
        $adminHtml = $this->renderHome($this->openid);

        self::assertStringContainsString('管理后台', $adminHtml);
        self::assertStringContainsString('/app/admin/index.php', $adminHtml);
        // #407 基线：「用户中心」入口更名为「我的」。
        self::assertStringContainsString('>我的</a>', $adminHtml);
        self::assertStringContainsString('/app/user', $adminHtml);
        self::assertMatchesRegularExpression(
            '/<p class="weui-footer__links">.*\\/app\\/admin\\/index\\.php/s',
            $adminHtml
        );
    }


    private function renderHome(?string $openid): string
    {
        $this->bootHomeContext($openid);
        $controller = new HomeController(new Request());
        $response = $controller->index([]);
        return $this->extractHtmlResponse($response);
    }

    private function bootHomeContext(?string $openid): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
        $_SERVER['REMOTE_ADDR'] = $this->requestIp;
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit H5';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = 'off';
        $_SESSION = [];

        $envDetector = new ReflectionClass(EnvDetector::class);
        $cachedEnvironment = wxc_test_accessible($envDetector->getProperty('cached'));
        $cachedEnvironment->setAccessible(true);
        $cachedEnvironment->setValue(null, null);

        if ($openid !== null && $openid !== '') {
            $_SESSION['OPENID'] = $openid;
        }
    }

    private function seedUser(string $adminRole): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => $adminRole,
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
    }


    private function cleanupRecords(): void
    {
        $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number LIKE ? OR openid = ?', ['HOME_%', $this->openid ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid ?? '']);
    }

    private function extractHtmlResponse(Response $response): string
    {
        $ref = new ReflectionClass($response);
        $contentProperty = wxc_test_accessible($ref->getProperty('content'));
        return (string) $contentProperty->getValue($response);
    }

    private function extractJsonResponse(Response $response): array
    {
        $ref = new ReflectionClass($response);
        $contentProperty = wxc_test_accessible($ref->getProperty('content'));
        $json = json_decode((string) $contentProperty->getValue($response), true);
        self::assertIsArray($json);
        return $json;
    }

    private function extractAppDataJson(string $html): array
    {
        if (!preg_match('/<template id="app-data" data-json="([^"]+)"/', $html, $matches)) {
            self::fail('首页未输出 app-data 模板');
        }

        $json = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}

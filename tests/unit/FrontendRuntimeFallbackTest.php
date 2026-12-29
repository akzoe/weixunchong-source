<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../controllers/ApiController.php';
require_once __DIR__ . '/../../controllers/AfterSalesController.php';

final class FrontendRuntimeFallbackTest extends TestCase
{
    private $originalAuthDb;
    private $originalDatabaseInstance;

    protected function setUp(): void
    {
        parent::setUp();
        $authRef = new ReflectionClass(Auth::class);
        $this->originalAuthDb = wxc_test_accessible($authRef->getProperty('db'))->getValue(null);
        $databaseProperty = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        if (PHP_VERSION_ID < 80100) {
            $databaseProperty->setAccessible(true);
        }
        $this->originalDatabaseInstance = $databaseProperty->getValue();
        require_once __DIR__ . '/support/RecordingFakeDatabase.php';
        $databaseProperty->setValue(null, new RecordingFakeDatabase());
        $config = require APP_ROOT . '/config/app.php';
        View::init($config['view']);
        ConfigLoader::init(APP_ROOT . '/config');

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTPS'] = 'off';
        $this->resetEnvDetectorCache();
    }

    protected function tearDown(): void
    {
        $authRef = new ReflectionClass(Auth::class);
        wxc_test_accessible($authRef->getProperty('db'))->setValue(null, $this->originalAuthDb);
        $databaseProperty = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        if (PHP_VERSION_ID < 80100) {
            $databaseProperty->setAccessible(true);
        }
        $databaseProperty->setValue(null, $this->originalDatabaseInstance);
        EnvConfig::reload();
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }
        parent::tearDown();
    }

    private function resetEnvDetectorCache(): void
    {
        $ref = new ReflectionClass(EnvDetector::class);
        wxc_test_accessible($ref->getProperty('cached'))->setValue(null, null);
    }


    public function testValidateApiAcceptsContactPhoneAlias(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/api/validate';
        $_POST = [
            'csrf_token' => CsrfProtection::getToken(),
            'field' => 'contact_phone',
            'value' => '13900139000',
        ];

        $controller = new ApiController(new Request());
        $response = $controller->validate([]);
        $info = $this->extractResponse($response);

        self::assertSame(200, $info['status']);
        self::assertSame([
            'valid' => true,
            'type' => 'phone',
        ],         json_decode($info['content'], true));
    }

    public function testAfterSalesApplyMissingOrderRendersHtmlError(): void
    {
        $info = $this->afterSalesEligibilityResponse('GET', '');

        self::assertSame(400, $info['status']);
        self::assertStringContainsString('text/html', $info['headers']['Content-Type'] ?? '');
        self::assertStringContainsString('缺少订单信息', $info['content']);
        self::assertStringContainsString('flow-page', $info['content']);
    }

    public function testAfterSalesBrowserPostEligibilityFailureStillRendersHtml(): void
    {
        $info = $this->afterSalesEligibilityResponse('POST', '');

        self::assertSame(400, $info['status']);
        self::assertStringContainsString('text/html', $info['headers']['Content-Type'] ?? '');
        self::assertStringContainsString('缺少订单信息', $info['content']);
        self::assertStringNotContainsString('"success":false', $info['content']);
    }

    public function testAfterSalesAjaxPostEligibilityFailureReturnsJson(): void
    {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $info = $this->afterSalesEligibilityResponse('POST', '');

        self::assertSame(400, $info['status']);
        self::assertStringContainsString('application/json', $info['headers']['Content-Type'] ?? '');
        self::assertSame('订单号格式无效', json_decode($info['content'], true)['message'] ?? null);
    }

    /** @return array{status:int,headers:array<string,string>,content:string} */
    private function afterSalesEligibilityResponse(string $method, string $orderNumber): array
    {
        EnvConfig::setForTesting([
            'DEBUG_MODE' => false,
            'DEBUG_AUTO_LOGIN' => false,
        ]);
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/app/aftersales';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0 PHPUnit';
        $_GET = $orderNumber === '' ? [] : ['order_number' => $orderNumber];
        $_POST = $method === 'POST' ? ['csrf_token' => CsrfProtection::getToken()] : [];
        $this->resetEnvDetectorCache();
        $_SESSION['OPENID'] = 'unit_test_openid';
        $authRef = new ReflectionClass(Auth::class);
        wxc_test_accessible($authRef->getProperty('db'))->setValue(null, new class {
            public function getRow(string $sql, array $params = []): array
            {
                return ['username' => '', 'admin_role' => ''];
            }
        });

        $controller = new AfterSalesController(new Request());
        return $this->extractResponse($controller->apply());
    }

    /**
     * @return array{status:int,headers:array<string,string>,content:string}
     */
    private function extractResponse(Response $response): array
    {
        $ref = new ReflectionClass($response);
        return [
            'status' => (int) wxc_test_accessible($ref->getProperty('statusCode'))->getValue($response),
            'headers' => (array) wxc_test_accessible($ref->getProperty('headers'))->getValue($response),
            'content' => (string) wxc_test_accessible($ref->getProperty('content'))->getValue($response),
        ];
    }
}

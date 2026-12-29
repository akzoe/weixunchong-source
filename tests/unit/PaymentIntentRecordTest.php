<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PaymentCheckoutController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/checkout_window_lookup.php';

final class PaymentIntentRecordTest extends TestCase
{
    private $previousDatabaseInstance = null;
    private $previousAuthDatabase = null;
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousAuthDatabase = $this->authDatabaseProperty()->getValue();
        $this->previousEnvConfig = EnvConfig::all();
        wxc_test_database_instance_property()->setValue(null, new PaymentIntentRecordSuccessDatabaseStub());
        $this->authDatabaseProperty()->setValue(null, new PaymentIntentActiveUserDatabase());
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $this->clearRateLimitFiles();
        $this->bootGetCheckoutRequest();
    }

    /**
     * 清理 payment_checkout 限流文件，避免同进程多个 POST checkout 用例
     * （10 req/60s/IP）累计触发 429。
     */
    private function clearRateLimitFiles(): void
    {
        $dir = wxc_test_rate_limit_dir();
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '*.txt') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * 清掉 EnvDetector 静态缓存，使 resolveSelectContext 按本用例 UA 重新判定。
     */
    private function resetEnvDetectorCache(): void
    {
        $property = wxc_test_accessible((new ReflectionClass(EnvDetector::class))->getProperty('cached'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, null);
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        $this->authDatabaseProperty()->setValue(null, $this->previousAuthDatabase);
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        parent::tearDown();
    }

    public function testGetCheckoutMethodOnlyPreselectsAndDoesNotRecordIntent(): void
    {
        $orderNumber = '20260421120000abcdef01';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $_GET['order_number'] = $orderNumber;
        $_GET['phone'] = $phone;
        $_GET['method'] = 'alipay';
        $_GET['agreement_token'] = $token;

        $stub = new PaymentIntentRecordFailureDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $response = (new PaymentCheckoutController(new Request()))->checkout();

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringContainsString('id="payMethod_alipay" type="radio" value="alipay" data-tone="alipay" data-button-label="立即支付 ¥138.00"', $this->responseContent($response));
        self::assertStringNotContainsString('checkout-gateway-mask', $this->responseContent($response));
        self::assertSame(0, $stub->paymentIntentInsertAttempts);
    }

    /**
     * AC1: the root checkout result renders the locked PC method order and default.
     */
    public function testCheckoutRenderedMethodsMatchCatalogForPcContext(): void
    {
        $orderNumber = '20260421120000abcdef10';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $_GET['order_number'] = $orderNumber;
        $_GET['phone'] = $phone;
        $_GET['agreement_token'] = $token;
        $this->resetEnvDetectorCache(); // UA=PHPUnit → pc context

        $stub = new PaymentIntentRecordFailureDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $response = (new PaymentCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);
        self::assertSame(200, $this->responseStatus($response));

        preg_match_all('/id="payMethod_([a-z0-9_]+)"/', $html, $matches);
        self::assertSame(['wechat_native', 'alipay'], $matches[1]);
        self::assertStringContainsString(
            'id="payMethod_wechat_native" type="radio" value="wechat_native"',
            $html,
            'PC checkout must default to the caller-visible native payment option'
        );
    }

    public function testCheckoutDoesNotRenderSubjectSummaryRow(): void
    {
        $orderNumber = '20260421120000abcdef09';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $_GET['order_number'] = $orderNumber;
        $_GET['phone'] = $phone;
        $_GET['agreement_token'] = $token;

        $stub = new PaymentIntentRecordFailureDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $response = (new PaymentCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringNotContainsString('class="title">寻宠</span>', $html);
        self::assertDoesNotMatchRegularExpression(
            '/<span>(宠物|猫咪|狗狗)<\/span>\s*<span>\1/u',
            $html,
            'checkout 不渲染订单摘要时也不得回潮重复物种标签'
        );
    }

    public function testPostIntentRecordFailureBlocksCheckoutBeforePayParams(): void
    {
        $orderNumber = '20260421120000abcdef01';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'alipay',
            'agreement_token' => $token,
        ]);

        $stub = new PaymentIntentRecordFailureDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->fakePayloads['alipay'] = [
            'type' => 'alipay',
            'theme' => 'alipay',
            'gateway' => ['mode' => 'pc', 'payForm' => '<form></form>'],
            'extraJs' => [],
        ];

        $response = $controller->checkout();

        self::assertSame(503, $this->responseStatus($response));
        self::assertStringContainsString('text/html', $this->responseHeaders($response)['Content-Type'] ?? '');
        self::assertStringContainsString('支付请求创建失败，请稍后重试', $this->responseContent($response));
        self::assertStringContainsString('付款结果以支付平台发给微寻宠的通知为准', $this->responseContent($response));
        self::assertStringContainsString('返回首页，稍后确认', $this->responseContent($response));
        self::assertStringNotContainsString('支付未发起，不会扣款。', $this->responseContent($response));
        self::assertStringContainsString('支付宝支付', $this->responseContent($response));
        self::assertStringContainsString('¥138.00', $this->responseContent($response));
        self::assertSame(1, $stub->paymentIntentInsertAttempts);
        self::assertSame(1, $controller->gatewayCreateAttempts, 'Alipay signing is local; failed persistence must not hand its form to the browser');
        self::assertStringNotContainsString('alipaysubmit', $this->responseContent($response));
    }

    public function testCheckoutIdPostUsesSessionFactsBeforeHiddenFields(): void
    {
        $orderNumber = '20260421120000abcdef11';
        $phone = '13800138000';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, 138.0, 'standard', []);
        $this->bootPostCheckoutRequest([
            'checkout_id' => $checkoutId,
            'order_number' => 'INVALID',
            'phone' => '123',
            'agreement_token' => 'bogus',
            'plan_type' => 'invalid',
            'pay_method' => 'alipay',
        ]);

        $stub = new PaymentIntentRecordFailureDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->fakePayloads['alipay']=['type'=>'alipay','theme'=>'alipay','gateway'=>['mode'=>'pc','payForm'=>'<form></form>'],'extraJs'=>[]];
        $response = $controller->checkout();

        self::assertSame(503, $this->responseStatus($response));
        self::assertSame(1, $stub->paymentIntentInsertAttempts);
        self::assertSame($orderNumber,$stub->lastIntent['out_trade_no']);
        self::assertSame($phone,$stub->lastIntent['phone']);
        self::assertSame(138.0,(float) $stub->lastIntent['amount']);
        self::assertSame('standard',$stub->lastIntent['plan_type']);
    }

    public function testPostCheckoutInvalidCsrfReturnsReadableHtmlPage(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'checkout_csrf_');
        self::assertIsString($script);

        $code = <<<'PHP'
<?php
$root = __APP_ROOT__;
require $root . '/tests/bootstrap.php';
require_once $root . '/tests/unit/support/RecordingFakeDatabase.php';
require_once $root . '/tests/unit/support/checkout_window_lookup.php';
require_once $root . '/controllers/PaymentCheckoutController.php';

$db = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
if (PHP_VERSION_ID < 80100) {
    $db->setAccessible(true);
}
$db->setValue(null, new RecordingFakeDatabase());

View::init(['path' => $root . '/views', 'layout' => 'layouts/base']);

$_GET = [];
$_POST = [];
$_SESSION = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/app/payment/checkout';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
$_SERVER['HTTPS'] = 'off';

session_id('checkoutcsrf' . bin2hex(random_bytes(4)));
session_start();
$_SESSION = [];

$orderNumber = '20260421120000abcdef04';
$phone = '13800138000';
$checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, 138.0, 'standard', []);
$entry = wxc_test_live_checkout_row($checkoutId);

$_POST = [
    'order_number' => $orderNumber,
    'phone' => $phone,
    'pay_method' => 'alipay',
    'agreement_token' => (string) ($entry['agreement_token'] ?? ''),
    'checkout_id' => $checkoutId,
    'csrf_token' => 'invalid-csrf-token',
];

$response = (new PaymentCheckoutController(new Request()))->checkout();

$read = static function (Response $response, string $property) {
    $ref = wxc_test_accessible(new ReflectionProperty(Response::class, $property));
    if (PHP_VERSION_ID < 80100) {
        $ref->setAccessible(true);
    }
    return $ref->getValue($response);
};

echo json_encode([
    'status' => (int) $read($response, 'statusCode'),
    'headers' => (array) $read($response, 'headers'),
    'content' => (string) $read($response, 'content'),
    'checkout_id' => $checkoutId,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
PHP;
        $code = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), $code);
        file_put_contents($script, $code);

        $output = [];
        $exitCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);
        @unlink($script);

        $raw = implode("\n", $output);
        self::assertSame(0, $exitCode, $raw);
        self::assertStringNotContainsString('CSRF_INVALID', $raw);
        self::assertStringNotContainsString('{"success":false', $raw);

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            foreach (array_reverse($output) as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                    break;
                }
            }
        }
        self::assertIsArray($payload, '子进程应返回 Response 载荷，实际输出：' . $raw);
        self::assertSame(303, $payload['status'] ?? null);
        self::assertSame(
            '/app/payment/checkout?checkout_id=' . ($payload['checkout_id'] ?? ''),
            $payload['headers']['Location'] ?? ''
        );
        self::assertSame('', $payload['headers']['Content-Type'] ?? '');
        self::assertSame('', $payload['content'] ?? '');
    }

    public function testPostCheckoutInvalidCsrfWithoutResolvableIdRendersRecoveryHtml(): void
    {
        $this->bootPostCheckoutRequest([
            'checkout_id' => 'invalid-checkout-id',
        ]);
        $_POST['csrf_token'] = 'invalid-csrf-token';

        $response = (new PaymentCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);

        self::assertSame(403, $this->responseStatus($response));
        self::assertStringContainsString('text/html', $this->responseHeaders($response)['Content-Type'] ?? '');
        self::assertStringContainsString('<title>支付页面已过期 - 微寻宠</title>', $html);
        self::assertStringContainsString('<h1 class="flow-headline">支付页面已过期</h1>', $html);
        self::assertStringContainsString('href="/app/"', $html);
        self::assertStringContainsString('>返回首页</a>', $html);
        self::assertSame(1, substr_count(strtolower($html), '<!doctype html>'));
        self::assertSame(1, preg_match_all('/<html\b/i', $html));
    }

    public function testRestartExpiredCheckoutExtendsPaymentWindow(): void
    {
        $orderNumber = '20260421120000abcdef06';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800138000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $csrfToken = CsrfProtection::refreshToken();
        $this->replacePost([
            'checkout_id' => $checkoutId,
            'method' => 'alipay',
            'csrf_token' => $csrfToken,
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout/restart';

        $response = (new PaymentCheckoutController(new Request()))->restart();

        self::assertSame(303, $this->responseStatus($response));
        self::assertSame(
            '/app/payment/checkout?checkout_id=' . $checkoutId,
            $this->responseHeaders($response)['Location'] ?? null
        );
        self::assertIsArray(wxc_test_live_checkout_row($checkoutId));
        $remaining = CheckoutGuard::remainingSeconds($orderNumber);
        $expectedTtl = CheckoutWindow::payTtlSeconds();
        self::assertGreaterThan($expectedTtl - 10, $remaining);
        self::assertLessThanOrEqual($expectedTtl, $remaining);
    }

    public function testRestartInvalidCsrfDoesNotExtendExpiredWindow(): void
    {
        $orderNumber = '20260421120000abcdef30';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800138000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $this->replacePost([
            'checkout_id' => $checkoutId,
            'method' => 'alipay',
            'csrf_token' => 'invalid-csrf-token',
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout/restart';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = (new PaymentCheckoutController(new Request()))->restart();

        self::assertSame(403, $this->responseStatus($response));
        self::assertNull(wxc_test_live_checkout_row($checkoutId));
        self::assertSame(0, CheckoutGuard::remainingSeconds($orderNumber));
        self::assertStringContainsString('支付页面已过期', $this->responseContent($response));
        self::assertStringContainsString('返回首页', $this->responseContent($response));
    }

    public function testRestartRateLimitStillApplies(): void
    {
        $orderNumber = '20260421120000abcdef31';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800138000', 138.0, 'standard', []);
        $csrfToken = CsrfProtection::refreshToken();
        $this->replacePost([
            'checkout_id' => $checkoutId,
            'method' => 'alipay',
            'csrf_token' => $csrfToken,
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout/restart';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $last = null;
        for ($i = 0; $i < 6; $i++) {
            $last = (new PaymentCheckoutController(new Request()))->restart();
        }

        self::assertSame(429, $this->responseStatus($last));
        self::assertSame($checkoutId, wxc_test_live_checkout_row($checkoutId)['checkout_id'] ?? null);
        self::assertSame(1, $this->checkoutCountForOrder($orderNumber));
    }

    public function testRestartedCheckoutRendersPersistentRecoveryNotice(): void
    {
        $orderNumber = '20260421120000abcdef18';
        $phone = '13800138000';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, 138.0, 'standard', [
            'method' => 'wechat_jsapi',
            'restart_status' => 'created',
        ]);
        $this->replaceGet(['checkout_id' => $checkoutId]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $this->resetEnvDetectorCache();

        $response = (new PaymentCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringContainsString('新支付会话已创建，请重新选择支付方式。', $html);
        self::assertStringNotContainsString('wechatJsapiPaymentData', $html);
    }

    public function testRestartBeyondGraceTreatsSessionAsExpired(): void
    {
        $orderNumber = '20260421120000abcdef16';
        $phone = '13800138000';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);

        $csrfToken = CsrfProtection::refreshToken();
        $this->replacePost([
            'checkout_id' => $checkoutId,
            'method' => 'alipay',
            'csrf_token' => $csrfToken,
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout/restart';

        $response = (new PaymentCheckoutController(new Request()))->restart();
        $html = $this->responseContent($response);

        self::assertSame(410, $this->responseStatus($response));
        self::assertArrayNotHasKey('Location', $this->responseHeaders($response));
        self::assertStringContainsString('支付会话已失效', $html);
        self::assertStringContainsString('返回首页，稍后确认', $html);
        self::assertStringNotContainsString('请检查网络', $html);
    }

    public function testGetExpiredCheckoutInRestartGraceRendersTimeoutPopup(): void
    {
        $orderNumber = '20260421120000abcdef12';
        $this->bootGetCheckoutRequest();
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800138000', 138.0, 'standard', [
            'summary' => ['pet_name' => '原来的猫', 'species' => 'CAT'],
        ]);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $_GET['checkout_id'] = $checkoutId;

        $response = (new PaymentCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringContainsString('id="checkoutTimeoutPopup"', $html);
        self::assertStringContainsString('data-remaining-seconds="0"', $html);
        self::assertStringContainsString('原来的猫', $html);
    }

    public function testCheckoutSummaryUsesCheckoutSnapshotInsteadOfCurrentPrefill(): void
    {
        $this->bootGetCheckoutRequest();
        $checkoutId = CheckoutGuard::issueCheckout('20260421120000abcdef13', '13800138000', 138.0, 'standard', [
            'summary' => ['pet_name' => '签发时猫', 'species' => 'CAT'],
        ]);
        $_SESSION[HomePrefillService::SESSION_KEY] = [
            'pet_name' => '后来改的狗',
            'species' => 'DOG',
            'captured_at' => time(),
        ];
        $_GET['checkout_id'] = $checkoutId;

        $response = (new PaymentCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringContainsString('签发时猫', $html);
        self::assertStringNotContainsString('后来改的狗', $html);
    }

    public function testPostMobileAlipayRendersDirectHandoffWithoutCheckoutSheet(): void
    {
        $orderNumber = '20260421120000abcdef02';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'alipay',
            'agreement_token' => $token,
        ]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)';
        $this->resetEnvDetectorCache();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'ALIPAY_APP_ID' => '2021000000000000',
            'ALIPAY_PRIVATE_KEY' => $this->generatePrivateKey(),
            'ALIPAY_PUBLIC_KEY' => '',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $response = (new DeliveryIsolatedCheckoutController(new Request()))->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertSame(1, $stub->paymentIntentInsertAttempts);
        self::assertStringNotContainsString('checkout-gateway-mask', $html);
        self::assertStringNotContainsString('weui-half-screen-dialog', $html);
        self::assertStringContainsString('checkout-provider-page', $html);
        self::assertStringContainsString('id="submitAlipayForm"', $html);
        self::assertStringContainsString('id="alipayFormContainer" data-auto-submit="1" hidden', $html);
        self::assertStringContainsString("id='alipaysubmit'", $html);
        self::assertStringContainsString('js/pages/payment-checkout.js', $html);
        self::assertStringContainsString('js/pages/payment-alipay.js', $html);
        self::assertStringContainsString('https://www.weixunchong.com/app/notify/alipay', $html);
        self::assertSame(1, preg_match('#/app/payment/check-status\\?checkout_id=([a-f0-9]{32})#', $html, $statusMatch));
        self::assertIsArray(wxc_test_live_checkout_row((string) ($statusMatch[1] ?? '')));
    }

    public function testPostAlipayPersistsAuthenticatedIntentOwnerWithoutDraft(): void
    {
        $orderNumber = '20260421120000abcdef14';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'alipay',
            'agreement_token' => $token,
        ]);
        $_SESSION['OPENID'] = 'oIntentOwner';
        $_SESSION['_last_user_check'] = time();

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->fakePayloads['alipay'] = [
            'type' => 'alipay',
            'theme' => 'alipay',
            'gateway' => ['mode' => 'pc', 'payForm' => '<form></form>'],
            'extraJs' => [],
        ];

        $response = $controller->checkout();

        self::assertSame(200, $this->responseStatus($response));
        self::assertSame('oIntentOwner', $stub->paymentIntentData['owner_openid'] ?? null);
        self::assertNull($stub->paymentIntentData['draft_id'] ?? null);
    }

    public function testPostFailsBeforeIntentAndGatewayWhenSessionIdentityBecomesUnavailable(): void
    {
        $orderNumber = '20260421120000abcdef15';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'alipay',
            'agreement_token' => $token,
        ]);
        $_SESSION['OPENID'] = 'stale-session-owner';

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);
        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->forceOwnerResolutionUnavailable = true;
        $controller->fakePayloads['alipay'] = [
            'type' => 'alipay',
            'gateway' => ['mode' => 'pc', 'payForm' => '<form></form>'],
        ];

        $response = $controller->checkout();

        self::assertSame(503, $this->responseStatus($response));
        self::assertStringContainsString('暂时无法确认当前账号，请稍后重试', $this->responseContent($response));
        self::assertSame(0, $stub->paymentIntentInsertAttempts);
        self::assertSame(0, $controller->gatewayCreateAttempts);
    }

    public function testPostWechatJsapiRendersDirectPaymentDataWithoutCheckoutSheet(): void
    {
        $orderNumber = '20260421120000abcdef05';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'wechat_jsapi',
            'agreement_token' => $token,
        ]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $_SESSION['OPENID'] = 'oTestWechatJsapiOpenid';
        $_SESSION['_last_user_check'] = time();

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        // 通过 createGateway seam 注入 fake JSAPI 网关，取代旧 env hack
        // PAYMENT_CHECKOUT_TEST_JSAPI_PARAMETERS：不再依赖真实 WxpayJsapiService。
        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->fakePayloads['wechat_jsapi'] = [
            'type' => 'wechat_jsapi',
            'theme' => 'wechat',
            'gateway' => ['jsApiParameters' => json_encode([
                'appId' => 'wx_test_app',
                'timeStamp' => '1710000000',
                'nonceStr' => 'nonce',
                'package' => 'prepay_id=wx_test_prepay',
                'signType' => 'RSA',
                'paySign' => 'signed',
            ], JSON_UNESCAPED_SLASHES)],
            'extraJs' => ['js/pages/payment-wechat-jsapi.js'],
        ];

        $response = $controller->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertSame(1, $stub->paymentIntentInsertAttempts);
        self::assertStringNotContainsString('checkout-gateway-mask', $html);
        self::assertStringNotContainsString('weui-half-screen-dialog', $html);
        self::assertStringContainsString('checkout-provider-page', $html);
        self::assertStringContainsString('<template id="wechatJsapiPaymentData">', $html);
        self::assertStringContainsString('prepay_id=wx_test_prepay', $html);
        self::assertStringContainsString('js/pages/payment-checkout.js', $html);
        self::assertStringContainsString('js/pages/payment-wechat-jsapi.js', $html);
    }

    public function testPostWechatH5RendersDirectHandoffWithoutCheckoutSheet(): void
    {
        $orderNumber = '20260421120000abcdef07';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'wechat_h5',
            'agreement_token' => $token,
        ]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)';
        $this->resetEnvDetectorCache();

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->fakePayloads['wechat_h5'] = [
            'type' => 'wechat_h5',
            'theme' => 'wechat',
            'gateway' => ['mode' => 'h5', 'mwebUrl' => 'https://wx.tenpay.com/fake-mweb', 'error' => null],
            'extraJs' => ['js/pages/payment-wechat.js'],
        ];

        $response = $controller->checkout();

        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertSame(1, $stub->paymentIntentInsertAttempts);
        self::assertStringNotContainsString('checkout-gateway-mask', $html);
        self::assertStringNotContainsString('weui-half-screen-dialog', $html);
        self::assertStringContainsString('checkout-provider-page', $html);
        self::assertStringContainsString('id="mwebPayButton" data-auto-open="1"', $html);
        self::assertStringContainsString('href="https://wx.tenpay.com/fake-mweb"', $html);
        self::assertStringContainsString('js/pages/payment-checkout.js', $html);
        self::assertStringContainsString('js/pages/payment-wechat.js', $html);
        self::assertSame(1, preg_match('#/app/payment/check-status\\?checkout_id=([a-f0-9]{32})#', $html, $statusMatch));
        self::assertIsArray(wxc_test_live_checkout_row((string) ($statusMatch[1] ?? '')));
    }

    public function testPostWechatNativeRendersGatewayViaFakeAdapter(): void
    {
        $orderNumber = '20260421120000abcdef08';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'wechat_native',
            'agreement_token' => $token,
        ]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';
        $this->resetEnvDetectorCache();

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $controller = new FakeGatewayCheckoutController(new Request());
        $controller->fakePayloads['wechat_native'] = [
            'type' => 'wechat_native',
            'theme' => 'wechat',
            'gateway' => ['mode' => 'native', 'codeUrl' => 'weixin://wxpay/bizpayurl?pr=fake', 'error' => null],
            'extraJs' => ['weui/js/qrcode.js', 'js/pages/payment-wechat.js'],
        ];

        $response = $controller->checkout();
        $html = $this->responseContent($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertSame(1, $stub->paymentIntentInsertAttempts);
        self::assertStringNotContainsString('checkout-gateway-mask', $html);
        self::assertStringNotContainsString('weui-half-screen-dialog', $html);
        self::assertStringContainsString('checkout-provider-page', $html);
        self::assertStringContainsString('weui/js/qrcode.js', $html);
    }

    public function testPostAlipayMissingPrivateKeyReturnsRecoverableErrorBeforeIntentRecord(): void
    {
        $orderNumber = '20260421120000abcdef03';
        $phone = '13800138000';
        $token = CheckoutGuard::issue($orderNumber, $phone, 138.0);
        $this->bootPostCheckoutRequest([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'pay_method' => 'alipay',
            'agreement_token' => $token,
        ]);
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'ALIPAY_APP_ID' => '2021000000000000',
            'ALIPAY_PRIVATE_KEY' => '',
            'ALIPAY_PUBLIC_KEY' => '',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));

        $stub = new PaymentIntentRecordSuccessDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $stub);

        $response = (new DeliveryIsolatedCheckoutController(new Request()))->checkout();

        self::assertSame(503, $this->responseStatus($response));
        self::assertSame(0, $stub->paymentIntentInsertAttempts);
        self::assertStringContainsString('支付请求创建失败，请稍后重试', $this->responseContent($response));
        self::assertStringContainsString('付款结果以支付平台发给微寻宠的通知为准', $this->responseContent($response));
        self::assertStringContainsString('返回首页，稍后确认', $this->responseContent($response));
        self::assertStringNotContainsString('支付未发起，不会扣款。', $this->responseContent($response));
        self::assertStringNotContainsString('服务器内部错误', $this->responseContent($response));
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }

    private function replaceGet(array $get): void
    {
        $GLOBALS['_GET'] = $get;
    }

    private function replacePost(array $post): void
    {
        $GLOBALS['_POST'] = $post;
    }

    private function bootGetCheckoutRequest(): void
    {
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTPS'] = 'off';
    }

    private function bootPostCheckoutRequest(array $post): void
    {
        $this->replaceGet([]);
        $this->replacePost($post);
        $existingSession = $_SESSION;
        $csrfToken = CsrfProtection::refreshToken();
        $_SESSION = array_merge($existingSession, $_SESSION);
        $_POST['csrf_token'] = $csrfToken;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTPS'] = 'off';
    }

    private function checkoutCountForOrder(string $orderNumber): int
    {
        $count = 0;
        foreach ($_SESSION['wxc_checkout_entries'] ?? [] as $entry) {
            if (is_array($entry) && (string) ($entry['order_number'] ?? '') === $orderNumber) {
                $count++;
            }
        }

        return $count;
    }

    private function responseStatus(Response $response): int
    {
        $property = wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        return (int) $property->getValue($response);
    }

    private function responseContent(Response $response): string
    {
        $property = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        return (string) $property->getValue($response);
    }

    private function responseHeaders(Response $response): array
    {
        $property = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        return (array) $property->getValue($response);
    }

    private function authDatabaseProperty(): ReflectionProperty
    {
        $property = wxc_test_accessible((new ReflectionClass(Auth::class))->getProperty('db'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        return $property;
    }

    private function generatePrivateKey(): string
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($key === false) {
            self::fail('Unable to generate RSA private key for checkout gateway test');
        }

        openssl_pkey_export($key, $privateKey);
        return (string) $privateKey;
    }
}

final class PaymentIntentActiveUserDatabase
{
    public function getRow($sql, $params = [])
    {
        return ['username' => 'active'];
    }
}

final class PaymentIntentRecordSuccessDatabaseStub extends RecordingFakeDatabase
{
    public int $paymentIntentInsertAttempts = 0;
    /** @var array<string,mixed> */
    public array $paymentIntentData = [];

    public function __construct()
    {
        parent::__construct();
    }

    public function insertIgnore($table, $data)
    {
        if ((string) $table === 'wx_payment_intents') {
            $this->paymentIntentInsertAttempts++;
            $this->paymentIntentData = $data;
            return parent::insertIgnore($table, $data);
        }
        throw new RuntimeException('unexpected insertIgnore table: ' . (string) $table);
    }

    public function getRow($sql, $params = [])
    {
        if (stripos((string) $sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => '测试用户'];
        }
        return null;
    }
}

final class PaymentIntentRecordFailureDatabaseStub extends RecordingFakeDatabase
{
    public int $paymentIntentInsertAttempts = 0;
    public array $lastIntent = [];

    public function __construct()
    {
        parent::__construct();
    }

    public function insertIgnore($table, $data)
    {
        if ((string) $table === 'wx_payment_intents') {
            $this->paymentIntentInsertAttempts++;
            $this->lastIntent = $data;
            throw new RuntimeException('simulated payment intent insert failure');
        }
        throw new RuntimeException('unexpected insertIgnore table: ' . (string) $table);
    }

    public function getRow($sql, $params = [])
    {
        if (stripos((string) $sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => '测试用户'];
        }
        return null;
    }
}

/**
 * 预置载荷的假支付网关，用于在不触发真实 SDK 的前提下覆盖 4 渠道调起路径。
 */
final class FakePaymentGateway implements PaymentGateway
{
    /** @var array<string,mixed> */
    private array $payload;

    /** @param array<string,mixed> $payload */
    public function __construct(array $payload)
    {
        $this->payload = $payload;
    }

    public function build(CheckoutContext $ctx): array
    {
        return $this->payload;
    }
}

final class DeliveryIsolatedCheckoutController extends PaymentCheckoutController
{
    public function __construct(Request $request)
    {
        parent::__construct($request, new DeliveryIsolatedCheckoutHandoff());
    }
}

final class DeliveryIsolatedCheckoutHandoff extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        return true;
    }
}

/**
 * 通过 handoff seam 注入假网关，同时保留测试调用侧的 controller API。
 */
final class FakeGatewayCheckoutController extends PaymentCheckoutController
{
    /** @var array<string,array<string,mixed>> */
    public array $fakePayloads = [];
    public int $gatewayCreateAttempts = 0;
    public bool $forceOwnerResolutionUnavailable = false;

    public function __construct(Request $request)
    {
        parent::__construct($request, new FakeGatewayCheckoutHandoff($this));
    }
}

final class FakeGatewayCheckoutHandoff extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    private FakeGatewayCheckoutController $controller;

    public function __construct(FakeGatewayCheckoutController $controller)
    {
        $this->controller = $controller;
    }

    protected function getAuthenticatedOpenId(): ?string
    {
        return $this->controller->forceOwnerResolutionUnavailable
            ? null
            : parent::getAuthenticatedOpenId();
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        return true;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        $this->controller->gatewayCreateAttempts++;
        if (!isset($this->controller->fakePayloads[$method])) {
            return null;
        }

        return new FakePaymentGateway($this->controller->fakePayloads[$method]);
    }
}

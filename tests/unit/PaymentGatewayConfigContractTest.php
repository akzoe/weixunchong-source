<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class PaymentGatewayConfigContractTest extends TestCase
{
    private array $previousEnvConfig = [];
    private $previousDatabaseInstance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        wxc_test_database_instance_property()->setValue(null, new RecordingFakeDatabase());
        $this->previousEnvConfig = EnvConfig::all();
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        parent::tearDown();
    }

    public function testCheckoutRoutesAndOauthStayAtRootSeam(): void
    {
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/payment.php');
        self::assertStringContainsString("/notify/wechat', 'PaymentNotify@notifyWechat'", $routes);
        self::assertStringContainsString("/notify/alipay', 'PaymentNotify@notifyAlipay'", $routes);

        $checkout = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        self::assertStringContainsString('Auth::requireWechatAuth()', $checkout);
    }

    public function testExampleEnvDocumentsCanonicalCallbackUrls(): void
    {
        $example = (string) file_get_contents(APP_ROOT . '/.env.php.example');
        self::assertStringContainsString("'ALIPAY_NOTIFY_URL' => 'https://your_domain/app/notify/alipay'", $example);
        self::assertStringContainsString("'ALIPAY_RETURN_URL' => 'https://your_domain/app/buy/success'", $example);
        self::assertStringContainsString("'CALLBACK_URL' => 'https://your_domain/app/login/callback'", $example);
        self::assertStringNotContainsString('controllers/alipay-notify.php', $example);
        self::assertStringNotContainsString('controllers/weixin/callback.php', $example);
    }

    public function testWechatJsapiRootHidesProviderImplementationDetails(): void
    {
        $root = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/WxpayJsapiService.php');

        foreach (['curl_init', 'simplexml_load_string', 'CURLOPT_SSL_', 'HTTP_X_FORWARDED_FOR', 'md5('] as $implementationDetail) {
            self::assertStringNotContainsString($implementationDetail, $root);
        }
    }

    public function testWechatJsapiRootExposesOnlyPaymentBehaviors(): void
    {
        $expectedPublicMethods = [
            '__wakeup',
            'createJsBizPackage',
            'getDefaultNotifyUrl',
            'getInstance',
            'setAutoUse',
            'setDraftId',
            'setPhone',
            'setSpecies',
        ];
        $actualPublicMethods = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(WxpayJsapiService::class))->getMethods(ReflectionMethod::IS_PUBLIC)
        );
        sort($expectedPublicMethods);
        sort($actualPublicMethods);

        self::assertSame($expectedPublicMethods, $actualPublicMethods);
        self::assertFalse((new ReflectionClass(WxpayJsapiService::class))->getParentClass());
    }

    public function testAlipayWapAndPcFormsKeepCanonicalProviderContractThroughCheckoutRoot(): void
    {
        $pc = $this->checkout('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)');
        $mobile = $this->checkout('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)');

        foreach ([[$pc, 'alipay.trade.page.pay', 'FAST_INSTANT_TRADE_PAY'], [$mobile, 'alipay.trade.wap.pay', 'QUICK_WAP_WAY']] as $case) {
            [$result, $method, $productCode] = $case;
            self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
            self::assertSame('alipay', $result->data['gatewayType']);
            $params = $this->extractAlipayFormParams((string) $result->data['payForm']);
            self::assertSame($method, $params['method']);
            self::assertSame('https://www.weixunchong.com/app/notify/alipay', $params['notify_url']);
            self::assertStringStartsWith('https://www.weixunchong.com/app/buy/success?checkout_id=', $params['return_url']);
            self::assertStringNotContainsString('order_number=', $params['return_url']);
            $biz = json_decode($params['biz_content'], true);
            self::assertSame($productCode, $biz['product_code'] ?? null);
            self::assertSame(number_format((float) ConfigLoader::getPlans()['standard']['price'], 2, '.', ''), (string) ($biz['total_amount'] ?? ''));
            self::assertSame('5m', $biz['timeout_express'] ?? null);
            self::assertSame('p=13900139000&au=1&sp=CAT&d=321', urldecode((string) ($biz['passback_params'] ?? '')));
            self::assertArrayHasKey('sign', $params);
            self::assertStringNotContainsString("document.forms['alipaysubmit'].submit()", (string) $result->data['payForm']);
        }
    }

    public function testCheckoutRootAcceptsSandboxGatewayAndRejectsUnexpectedHost(): void
    {
        $sandbox = $this->checkout('Mozilla/5.0', 'https://openapi-sandbox.alipay.com/gateway.do');
        self::assertStringContainsString('https://openapi-sandbox.alipay.com/gateway.do?charset=', (string) $sandbox->data['payForm']);

        $fallback = $this->checkout('Mozilla/5.0', 'https://evil.example/gateway.do');
        self::assertStringContainsString('https://openapi.alipay.com/gateway.do?charset=', (string) $fallback->data['payForm']);
        self::assertStringNotContainsString('evil.example', (string) $fallback->data['payForm']);
    }

    private function checkout(string $userAgent, string $gateway = 'https://openapi.alipay.com/gateway.do'): CheckoutHandoffResult
    {
        EnvConfig::setForTesting([
            'ALIPAY_APP_ID' => 'app_gateway_contract',
            'ALIPAY_PRIVATE_KEY' => $this->generatePrivateKey(),
            'ALIPAY_PUBLIC_KEY' => '',
            'ALIPAY_GATEWAY' => $gateway,
            'SITE_URL' => 'https://www.weixunchong.com',
            'PAYMENT_TIMEOUT' => 300,
        ]);
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();
        $orderNumber = '20260604123456' . substr(hash('sha256', $userAgent . $gateway), 0, 8);
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'pay_method' => 'alipay',
            'auto_use' => '1',
            'species' => 'CAT',
        ]);
        return (new AlipayContractCheckoutHandoff())->checkout(new Request());
    }

    /** @return array<string,string> */
    private function extractAlipayFormParams(string $html): array
    {
        $params = [];
        preg_match_all("/<input type='hidden' name='([^']+)' value='([^']*)'\/>/", $html, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $params[html_entity_decode($match[1], ENT_QUOTES, 'UTF-8')] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
        }
        return $params;
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }

    private function replacePost(array $post): void
    {
        $GLOBALS['_POST'] = $post;
    }

    private function resetEnvDetectorCache(): void
    {
        $property = wxc_test_accessible((new ReflectionClass(EnvDetector::class))->getProperty('cached'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, null);
    }

    private function generatePrivateKey(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);
        return (string) $privateKey;
    }
}

final class AlipayContractCheckoutHandoff extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return 321;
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

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        return true;
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class PaymentGatewayBuildContractTest extends TestCase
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
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';
        $this->resetEnvDetectorCache();
    }

    protected function tearDown(): void
    {
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        EnvConfig::setForTesting($this->previousEnvConfig);
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        parent::tearDown();
    }

    public function testWechatNativeBuildReturnsCodeUrlPayload(): void
    {
        $result = $this->checkout('wechat_native', [
            'createCodeUrl' => 'weixin://wxpay/bizpayurl?pr=abc',
        ]);

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_native', $result->data['gatewayType']);
        self::assertSame('wechat', $result->data['theme']);
        self::assertSame('native', $result->data['mode']);
        self::assertSame('weixin://wxpay/bizpayurl?pr=abc', $result->data['codeUrl']);
        self::assertNull($result->data['error']);
        self::assertContains('weui/js/qrcode.js', $result->data['extraJs']);
        $pollerIdx = array_search('js/pages/payment-status-poller.js', $result->data['extraJs'], true);
        $wechatIdx = array_search('js/pages/payment-wechat.js', $result->data['extraJs'], true);
        self::assertNotFalse($pollerIdx);
        self::assertNotFalse($wechatIdx);
        self::assertLessThan($wechatIdx, $pollerIdx);
    }

    public function testWechatNativeBuildDegradesInlineOnFailure(): void
    {
        $result = $this->checkout('wechat_native', [
            'createCodeUrl' => new RuntimeException('gateway down'),
        ]);

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_native', $result->data['gatewayType']);
        self::assertNull($result->data['codeUrl']);
        self::assertSame('支付请求创建失败，请稍后重试', $result->data['error']);
    }

    public function testWechatH5BuildReturnsMwebUrlPayload(): void
    {
        $result = $this->checkout('wechat_h5', [
            'createMwebUrl' => 'https://wx.tenpay.com/mweb?token=t',
        ], 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)');

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_h5', $result->data['gatewayType']);
        self::assertSame('wechat', $result->data['theme']);
        self::assertSame('h5', $result->data['mode']);
        self::assertSame('https://wx.tenpay.com/mweb?token=t', $result->data['mwebUrl']);
        self::assertNull($result->data['error']);
    }

    public function testWechatH5BuildDegradesInlineOnFailure(): void
    {
        $result = $this->checkout('wechat_h5', [
            'createMwebUrl' => new RuntimeException('mweb down'),
        ], 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)');

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_h5', $result->data['gatewayType']);
        self::assertNull($result->data['mwebUrl']);
        self::assertSame('支付请求创建失败，请稍后重试', $result->data['error']);
    }

    public function testWechatJsapiBuildReturnsJsApiParameters(): void
    {
        $result = $this->checkout('wechat_jsapi', [
            'getDefaultNotifyUrl' => 'https://www.weixunchong.com/app/notify/wechat',
            'createJsBizPackage' => [
                'appId' => 'wxTEST',
                'paySign' => 'SIG',
                'package' => 'prepay_id=x',
            ],
        ], 'Mozilla/5.0 MicroMessenger/8.0.47');

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_jsapi', $result->data['gatewayType']);
        self::assertSame('wechat', $result->data['theme']);
        $decoded = json_decode((string) $result->data['jsApiParameters'], true);
        self::assertSame('wxTEST', $decoded['appId'] ?? null);
        self::assertSame('prepay_id=x', $decoded['package'] ?? null);
        $pollerIdx = array_search('js/pages/payment-status-poller.js', $result->data['extraJs'], true);
        $jsapiIdx = array_search('js/pages/payment-wechat-jsapi.js', $result->data['extraJs'], true);
        self::assertNotFalse($pollerIdx);
        self::assertNotFalse($jsapiIdx);
        self::assertLessThan($jsapiIdx, $pollerIdx);
    }

    public function testWechatJsapiRoutesContextSettersAndHexEscapesThroughRoot(): void
    {
        // setPhone/setAutoUse/setSpecies/setDraftId 必须进入 service 并进入 attach；
        // jsApiParameters 必须带 JSON_HEX_* 转义防止 JS 注入。
        $handoff = new RecordingServiceCheckoutHandoff(321);
        $result = $this->checkoutWithHandoff(
            'wechat_jsapi',
            $handoff,
            'Mozilla/5.0 MicroMessenger/8.0.47'
        );

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        $calls = [];
        foreach ($handoff->serviceCalls as [$name, $args]) {
            $calls[$name] = $args;
        }
        self::assertSame(['13900139000'], $calls['setPhone'] ?? null);
        self::assertSame([1], $calls['setAutoUse'] ?? null);
        self::assertSame(['CAT'], $calls['setSpecies'] ?? null);
        self::assertSame([321], $calls['setDraftId'] ?? null);
        $raw = (string) $result->data['jsApiParameters'];
        self::assertStringContainsString('prepay_id=a\u0026b', $raw, 'JSON_HEX_AMP 必须转义 &');
        $decoded = json_decode($raw, true);
        self::assertSame('p=13900139000&au=1&sp=CAT&d=321', $decoded['attach'] ?? null);
    }

    public function testWechatJsapiBuildReturnsRootErrorOnFailure(): void
    {
        $result = $this->checkout('wechat_jsapi', [
            'getDefaultNotifyUrl' => 'https://www.weixunchong.com/app/notify/wechat',
            'createJsBizPackage' => new RuntimeException('jsapi down'),
        ], 'Mozilla/5.0 MicroMessenger/8.0.47');

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(500, $result->status);
        self::assertSame('支付请求创建失败，请稍后重试', $result->message);
    }

    public function testAlipayBuildReturnsPayFormPayload(): void
    {
        $result = $this->checkout('alipay', [
            'doPagePay' => '<form id="alipaysubmit"></form>',
            'doWapPay' => '<form id="alipaysubmit"></form>',
        ]);

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('alipay', $result->data['gatewayType']);
        self::assertSame('alipay', $result->data['theme']);
        self::assertContains($result->data['mode'], ['pc', 'wap']);
        self::assertSame('<form id="alipaysubmit"></form>', $result->data['payForm']);
        self::assertContains('js/pages/payment-alipay.js', $result->data['extraJs']);
    }

    public function testAlipayRoutesContextSettersAndDesktopModeThroughRoot(): void
    {
        // out_trade_no/orderName 必须经 setter 进入 service；桌面 UA 必须给 pc 模式。
        $handoff = new RecordingServiceCheckoutHandoff(null);
        $result = $this->checkoutWithHandoff(
            'alipay',
            $handoff,
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'
        );

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('pc', $result->data['mode']);
        $calls = [];
        foreach ($handoff->serviceCalls as [$name, $args]) {
            $calls[$name] = $args;
        }
        self::assertSame([$result->data['orderNumber']], $calls['setOutTradeNo'] ?? null);
        self::assertSame(['标准工具包'], $calls['setOrderName'] ?? null);
    }

    public function testAlipayBuildReturnsRootErrorOnFailure(): void
    {
        $error = new RuntimeException('alipay down');
        $result = $this->checkout('alipay', [
            'doPagePay' => $error,
            'doWapPay' => $error,
        ]);

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(503, $result->status);
        self::assertSame('支付请求创建失败，请稍后重试', $result->message);
    }

    /**
     * @dataProvider providerMethods
     */
    public function testProviderFailuresNeverLeakSensitiveDetail(
        string $method,
        string $userAgent,
        string $operation
    ): void {
        $leaky = new RuntimeException(
            'SQLSTATE[42S02] DB_PASS=s3cr3tKey openid=oLEAK9999 pay_name=private'
        );
        $returns = [$operation => $leaky];
        if ($method === 'wechat_jsapi') {
            $returns['getDefaultNotifyUrl'] = 'https://www.weixunchong.com/app/notify/wechat';
        }
        if ($method === 'alipay') {
            $returns['doPagePay'] = $leaky;
            $returns['doWapPay'] = $leaky;
        }

        $result = $this->checkout($method, $returns, $userAgent);
        $visible = $result->kind === CheckoutHandoffResult::ERROR
            ? $result->message
            : (string) ($result->data['error'] ?? '');

        self::assertSame('支付请求创建失败，请稍后重试', $visible);
        foreach (['SQLSTATE', 's3cr3tKey', 'DB_PASS', 'oLEAK9999', 'pay_name'] as $needle) {
            self::assertStringNotContainsString($needle, $visible);
        }
        self::assertStringNotContainsString(
            'oOpenidForJsapi',
            json_encode($result->data, JSON_UNESCAPED_UNICODE) ?: ''
        );
    }

    /**
     * @return array<string,array{0:string,1:string,2:string}>
     */
    public static function providerMethods(): array
    {
        return [
            'jsapi' => [
                'wechat_jsapi',
                'Mozilla/5.0 MicroMessenger/8.0.47',
                'createJsBizPackage',
            ],
            'h5' => [
                'wechat_h5',
                'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
                'createMwebUrl',
            ],
            'native' => [
                'wechat_native',
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                'createCodeUrl',
            ],
            'alipay' => [
                'alipay',
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                'doPagePay',
            ],
        ];
    }

    public function testCheckoutRootKeepsControlledProviderTransportSeam(): void
    {
        self::assertTrue(method_exists(CheckoutHandoff::class, 'createProviderTransport'));
        self::assertTrue(method_exists(CheckoutHandoff::class, 'createProviderConfiguration'));
    }

    public function testWechatH5BuildsCanonicalUnifiedOrderThroughRoot(): void
    {
        $this->configureProviderUrls();
        $handoff = new ProviderTransportProbeCheckoutHandoff();
        $result = $this->checkoutWithHandoff(
            'wechat_h5',
            $handoff,
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)'
        );

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat', $result->data['theme']);
        self::assertCount(1, $handoff->requests);
        $request = $handoff->requests[0];
        $payload = $this->decodeWechatRequest($request['payload']);
        self::assertSame('https://api.mch.weixin.qq.com/pay/unifiedorder', $request['url']);
        self::assertSame('MWEB', $payload['trade_type']);
        self::assertSame('wx-contract', $payload['appid']);
        self::assertSame('merchant-contract', $payload['mch_id']);
        self::assertSame($result->data['orderNumber'], $payload['out_trade_no']);
        self::assertSame('标准工具包', $payload['body']);
        self::assertSame('https://merchant.example/app/notify/wechat', $payload['notify_url']);
        self::assertSame('p=13900139000&au=1&sp=CAT&d=321', $payload['attach']);
        self::assertMatchesRegularExpression('/^[0-9]{14}$/', $payload['time_expire']);
        self::assertSame((string) ((int) round($result->data['price'] * 100)), $payload['total_fee']);
        self::assertSame(
            ConfigLoader::getTimeout('curl.default_timeout', 30),
            $request['options'][CURLOPT_TIMEOUT] ?? null
        );
        $scene = json_decode($payload['scene_info'], true);
        self::assertSame('Wap', $scene['h5_info']['type'] ?? null);
        self::assertSame('merchant.example', $scene['h5_info']['wap_url'] ?? null);
        self::assertSame('Merchant Checkout', $scene['h5_info']['wap_name'] ?? null);
        self::assertStringContainsString(
            'redirect_url=' . urlencode('https://merchant.example/app/buy/success?checkout_id=' . $result->data['checkoutId']),
            (string) $result->data['mwebUrl']
        );
        self::assertStringContainsString('wx.tenpay.com/mweb', (string) $result->data['mwebUrl']);
        self::assertStringNotContainsString('order_number=', (string) $result->data['mwebUrl']);
        self::assertContains('js/pages/payment-wechat.js', $result->data['extraJs']);
    }

    public function testWechatH5PrefersProviderConfigurationAndTrimsWapFieldsThroughRoot(): void
    {
        // 注入的 providerConfiguration 必须优先于 EnvConfig，且 wap_url/wap_name 需 trim。
        $this->configureProviderUrls();
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'MCHID' => 'env-mch', 'WECHAT_APP_ID' => 'env-app',
            'WECHAT_H5_WAP_URL' => 'env.example', 'WECHAT_H5_WAP_NAME' => 'Env Name',
        ]));
        $handoff = new ProviderTransportProbeCheckoutHandoff();
        $handoff->providerConfigurationOverride = [
            'MCHID' => 'probe-mch', 'WECHAT_APP_ID' => 'probe-app', 'API_KEY' => 'contract-key',
            'WECHAT_H5_WAP_URL' => ' pad.example ', 'WECHAT_H5_WAP_NAME' => ' Padded Name ',
        ];
        $result = $this->checkoutWithHandoff(
            'wechat_h5',
            $handoff,
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)'
        );

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        $payload = $this->decodeWechatRequest($handoff->requests[0]['payload']);
        self::assertSame('probe-app', $payload['appid']);
        self::assertSame('probe-mch', $payload['mch_id']);
        $scene = json_decode($payload['scene_info'], true);
        self::assertSame('pad.example', $scene['h5_info']['wap_url'] ?? null);
        self::assertSame('Padded Name', $scene['h5_info']['wap_name'] ?? null);

        $nativeHandoff = new ProviderTransportProbeCheckoutHandoff();
        $nativeHandoff->providerConfigurationOverride = [
            'MCHID' => 'probe-mch', 'WECHAT_APP_ID' => 'probe-app', 'API_KEY' => 'contract-key',
        ];
        $nativeResult = $this->checkoutWithHandoff(
            'wechat_native',
            $nativeHandoff,
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'
        );
        self::assertSame(CheckoutHandoffResult::PAGE, $nativeResult->kind);
        $nativePayload = $this->decodeWechatRequest($nativeHandoff->requests[0]['payload']);
        self::assertSame('probe-app', $nativePayload['appid']);
        self::assertSame('probe-mch', $nativePayload['mch_id']);
    }

    public function testWechatNativeBuildsCanonicalUnifiedOrderThroughRoot(): void
    {
        $this->configureProviderUrls();
        $handoff = new ProviderTransportProbeCheckoutHandoff();
        $result = $this->checkoutWithHandoff(
            'wechat_native',
            $handoff,
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'
        );

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat', $result->data['theme']);
        self::assertCount(1, $handoff->requests);
        $request = $handoff->requests[0];
        $payload = $this->decodeWechatRequest($request['payload']);
        self::assertSame('https://api.mch.weixin.qq.com/pay/unifiedorder', $request['url']);
        self::assertSame('NATIVE', $payload['trade_type']);
        self::assertSame('wx-contract', $payload['appid']);
        self::assertSame($result->data['orderNumber'], $payload['product_id']);
        self::assertSame($result->data['orderNumber'], $payload['out_trade_no']);
        self::assertSame('标准工具包', $payload['body']);
        self::assertSame('https://merchant.example/app/notify/wechat', $payload['notify_url']);
        self::assertSame('p=13900139000&au=1&sp=CAT&d=321', $payload['attach']);
        self::assertMatchesRegularExpression('/^[0-9]{14}$/', $payload['time_expire']);
        self::assertSame((string) ((int) round($result->data['price'] * 100)), $payload['total_fee']);
        self::assertSame(
            ConfigLoader::getTimeout('curl.default_timeout', 30),
            $request['options'][CURLOPT_TIMEOUT] ?? null
        );
        self::assertSame('weixin://wxpay/bizpayurl?pr=contract', $result->data['codeUrl']);
    }

    public function testControlledTransportCanUseDefaultProviderConfigurationThroughRoot(): void
    {
        $this->configureProviderUrls();
        $handoff = new ProviderTransportProbeCheckoutHandoff(false);
        $result = $this->checkoutWithHandoff(
            'wechat_h5',
            $handoff,
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)'
        );

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertCount(1, $handoff->requests);
        $payload = $this->decodeWechatRequest($handoff->requests[0]['payload']);
        self::assertSame('merchant-contract', $payload['mch_id']);
        self::assertSame('wx-contract', $payload['appid']);
        self::assertSame('merchant.example', json_decode($payload['scene_info'], true)['h5_info']['wap_url'] ?? null);
    }

    private function configureProviderUrls(): void
    {
        EnvConfig::setForTesting([
            'SITE_URL' => 'https://merchant.example',
            'WXPAY_NOTIFY_URL' => 'https://merchant.example/app/notify/wechat',
            'PAYMENT_TIMEOUT' => 300,
            'MCHID' => 'merchant-contract',
            'WECHAT_APP_ID' => 'wx-contract',
            'API_KEY' => 'contract-key',
            'WECHAT_H5_WAP_URL' => 'merchant.example',
            'WECHAT_H5_WAP_NAME' => 'Merchant Checkout',
        ]);
    }

    /** @return array<string,mixed> */
    private function decodeWechatRequest(string $payload): array
    {
        $xml = simplexml_load_string($payload, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        $decoded = json_decode(json_encode($xml), true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /** @param array<string,mixed> $returns */
    private function checkout(string $method, array $returns, ?string $userAgent = null): CheckoutHandoffResult
    {
        return $this->checkoutWithHandoff(
            $method,
            new ProviderServiceProbeCheckoutHandoff($returns),
            $userAgent
        );
    }

    private function checkoutWithHandoff(
        string $method,
        CheckoutHandoff $handoff,
        ?string $userAgent = null
    ): CheckoutHandoffResult {
        $_SERVER['HTTP_USER_AGENT'] = $userAgent
            ?? 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';
        $this->resetEnvDetectorCache();

        $orderNumber = '20260604000000' . substr(hash('sha256', $method), 0, 8);
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => $method,
            'auto_use' => '1',
            'species' => 'CAT',
        ]);

        return $handoff->checkout(new Request());
    }

    private function replacePost(array $post): void
    {
        $GLOBALS['_POST'] = $post;
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }

    private function resetEnvDetectorCache(): void
    {
        $property = wxc_test_accessible((new ReflectionClass(EnvDetector::class))->getProperty('cached'));
        $property->setValue(null, null);
    }
}

final class ProviderServiceProbeCheckoutHandoff extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    /** @var array<string,mixed> */
    private array $returns;

    /** @param array<string,mixed> $returns */
    public function __construct(array $returns)
    {
        $this->returns = $returns;
    }

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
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

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        return 'oOpenidForJsapi';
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

    protected function createProviderService(string $method): ?object
    {
        return new class($this->returns) {
            /** @var array<string,mixed> */
            private array $returns;

            /** @param array<string,mixed> $returns */
            public function __construct(array $returns)
            {
                $this->returns = $returns;
            }

            /** @param array<int,mixed> $args */
            public function __call(string $name, array $args)
            {
                unset($args);
                if (!array_key_exists($name, $this->returns)) {
                    return null;
                }
                $value = $this->returns[$name];
                if ($value instanceof Throwable) {
                    throw $value;
                }
                return $value;
            }
        };
    }
}

final class RecordingServiceCheckoutHandoff extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    /** @var array<int,array{0:string,1:array}> 记录注入 service 收到的全部调用 */
    public array $serviceCalls = [];

    private ?int $draftId;

    public function __construct(?int $draftId)
    {
        $this->draftId = $draftId;
    }

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return $this->draftId;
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

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        return 'oOpenidForJsapi';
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

    protected function createProviderService(string $method): ?object
    {
        return new class($this) {
            /** @var RecordingServiceCheckoutHandoff */
            private $outer;

            public function __construct(RecordingServiceCheckoutHandoff $outer)
            {
                $this->outer = $outer;
            }

            /** @param array<int,mixed> $args */
            public function __call(string $name, array $args)
            {
                $this->outer->serviceCalls[] = [$name, $args];
                if ($name === 'getDefaultNotifyUrl') {
                    return 'https://merchant.example/app/notify/wechat';
                }
                if ($name === 'createJsBizPackage') {
                    $set = [];
                    foreach ($this->outer->serviceCalls as [$n, $a]) {
                        $set[$n] = $a[0] ?? null;
                    }
                    return [
                        'appId' => 'wxTEST',
                        'package' => 'prepay_id=a&b',
                        'attach' => 'p=' . ($set['setPhone'] ?? '')
                            . '&au=' . (int) ($set['setAutoUse'] ?? 0)
                            . '&sp=' . ($set['setSpecies'] ?? '')
                            . '&d=' . ($set['setDraftId'] ?? ''),
                    ];
                }
                if ($name === 'doPagePay' || $name === 'doWapPay') {
                    return '<form id="alipaysubmit"></form>';
                }
                return null;
            }
        };
    }
}

final class ProviderTransportProbeCheckoutHandoff extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    /** @var array<int,array{url:string,payload:string,options:array<int,mixed>}> */
    public array $requests = [];

    /** @var array<string,mixed>|null 非空时替代默认 providerConfiguration */
    public ?array $providerConfigurationOverride = null;

    private bool $provideConfiguration;

    public function __construct(bool $provideConfiguration = true)
    {
        $this->provideConfiguration = $provideConfiguration;
    }

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return 321;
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

    protected function createProviderTransport(string $method): ?callable
    {
        return function (string $url, string $payload, array $options) use ($method): string {
            $this->requests[] = ['url' => $url, 'payload' => $payload, 'options' => $options];
            if ($method === 'wechat_h5') {
                return '<xml><return_code><![CDATA[SUCCESS]]></return_code>'
                    . '<mweb_url><![CDATA[https://wx.tenpay.com/mweb?token=contract]]></mweb_url></xml>';
            }
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code>'
                . '<result_code><![CDATA[SUCCESS]]></result_code>'
                . '<code_url><![CDATA[weixin://wxpay/bizpayurl?pr=contract]]></code_url></xml>';
        };
    }

    protected function createProviderConfiguration(string $method): ?array
    {
        if ($this->providerConfigurationOverride !== null) {
            return $this->providerConfigurationOverride;
        }
        if (!$this->provideConfiguration) {
            return null;
        }
        return [
            'MCHID' => 'merchant-contract',
            'WECHAT_APP_ID' => 'wx-contract',
            'API_KEY' => 'contract-key',
            'WECHAT_H5_WAP_URL' => 'merchant.example',
            'WECHAT_H5_WAP_NAME' => 'Merchant Checkout',
        ];
    }
}

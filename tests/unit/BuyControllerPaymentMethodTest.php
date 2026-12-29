<?php
declare(strict_types=1);

require_once APP_ROOT . '/controllers/BuyController.php';
require_once APP_ROOT . '/tests/unit/support/checkout_window_lookup.php';

/**
 * 购买入口 legacy payment_method 的 checkout 快照合同。
 *
 * GET /buy 曾在控制器内解析旧别名；这些用例先锁定它写入 opaque
 * checkout session 的 method，避免重构后仅页面 fallback 相同而恢复链路变更。
 */
final class BuyControllerPaymentMethodTest extends \PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
        $GLOBALS['_SERVER'] = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/app/buy',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'PHPUnit',
            'HTTP_HOST' => 'localhost',
        ];
        $this->resetEnvDetectorCache();
    }

    protected function tearDown(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
        $GLOBALS['_SERVER']['REQUEST_METHOD'] = 'GET';
        $this->resetEnvDetectorCache();
        parent::tearDown();
    }

    /**
     * @dataProvider legacyPaymentMethodProvider
     * @param mixed $paymentMethod
     */
    public function testLegacyPaymentMethodIsPreservedInCheckoutSnapshot(
        string $userAgent,
        $paymentMethod,
        string $expectedMethod
    ): void {
        $entry = $this->issueBuyCheckout($userAgent, ['payment_method' => $paymentMethod]);

        self::assertSame($expectedMethod, $entry['method'] ?? null);
    }

    public function testBuyCheckoutLeavesMethodEmptyWhenLegacyPaymentMethodIsMissing(): void
    {
        $entry = $this->issueBuyCheckout('Mozilla/5.0 (Macintosh)', []);

        self::assertSame('', $entry['method'] ?? null);
    }

    public function testExplicitMethodWinsOverLegacyPaymentMethod(): void
    {
        $entry = $this->issueBuyCheckout('Mozilla/5.0 (Macintosh)', [
            'method' => 'legacy_current',
            'payment_method' => 'wechat',
        ]);

        self::assertSame('legacy_current', $entry['method'] ?? null);
    }

    /**
     * @return array<string,array{0:string,1:mixed,2:string}>
     */
    public static function legacyPaymentMethodProvider(): array
    {
        return [
            'pc wechat alias' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'wechat', 'wechat_native'],
            'pc empty legacy value' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', '', 'wechat_native'],
            'pc array legacy value becomes historical text' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', ['wechat'], 'array'],
            'mobile wechat alias' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)', 'wechat', 'wechat_h5'],
            'wechat in-app wechat alias' => ['Mozilla/5.0 MicroMessenger/8.0.47', 'wechat', 'wechat_jsapi'],
            'alipay in-app wechat alias' => ['AlipayClient/10.5.0', 'wechat', 'wechat_h5'],
            'legacy aliases stay concrete' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'jsapi', 'wechat_jsapi'],
            'legacy h5 alias' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'h5', 'wechat_h5'],
            'legacy native alias' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'native', 'wechat_native'],
            'legacy concrete wechat_h5' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'wechat_h5', 'wechat_h5'],
            'legacy concrete wechat_native' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'wechat_native', 'wechat_native'],
            'legacy concrete wechat_jsapi' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'wechat_jsapi', 'wechat_jsapi'],
            'legacy select stays select' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'select', 'select'],
            'legacy alipay stays alipay' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'alipay', 'alipay'],
            'unknown legacy value remains normalized text' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', ' Legacy_Channel ', 'legacy_channel'],
        ];
    }

    /** @param array<string,mixed> $methodQuery @return array<string,mixed> */
    private function issueBuyCheckout(string $userAgent, array $methodQuery): array
    {
        $GLOBALS['_SERVER']['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();

        $orderNumber = '20260728123456' . bin2hex(random_bytes(4));
        $phone = '13800138000';
        $planType = 'standard';
        $amount = (float) ConfigLoader::getPlans($planType)['price'];
        $agreementToken = CheckoutGuard::issue($orderNumber, $phone, $amount);
        $GLOBALS['_GET'] = array_merge([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => $planType,
            'agreement_token' => $agreementToken,
        ], $methodQuery);

        $response = (new BuyController(new Request()))->pay([]);
        $headers = $this->responseHeaders($response);
        parse_str((string) parse_url((string) ($headers['Location'] ?? ''), PHP_URL_QUERY), $query);
        $checkoutId = (string) ($query['checkout_id'] ?? '');

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $checkoutId);
        $entry = wxc_test_live_checkout_row($checkoutId);
        self::assertIsArray($entry);

        return $entry;
    }

    /** @return array<string,string> */
    private function responseHeaders(Response $response): array
    {
        $property = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'));
        return (array) $property->getValue($response);
    }

    private function resetEnvDetectorCache(): void
    {
        $reflection = new ReflectionClass(EnvDetector::class);
        $property = wxc_test_accessible($reflection->getProperty('cached'));
        $property->setValue(null, null);
    }
}

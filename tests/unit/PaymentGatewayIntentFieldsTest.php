<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutContext.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/PaymentGateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WechatNativeGateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WechatH5Gateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WechatJsapiGateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/AlipayGateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/AlipayService.php';

/**
 * 网关适配器意图字段契约：build() 必须把 CheckoutContext 的订单号/金额/订单名/
 * 主体字段完整转交给支付 provider，返回值保留渠道模式与资源清单。
 * 通过注入 recording fake provider 直接驱动真实 build()。
 */
final class PaymentGatewayIntentFieldsTest extends TestCase
{
    private function context(): CheckoutContext
    {
        return new CheckoutContext(
            'WXC-INTENT-001',
            'standard',
            138.0,
            '寻宠标准物料',
            '13800138000',
            'agreement-token',
            'CHK-INTENT',
            1,
            'cat',
            9,
            'oOPENID_INTENT'
        );
    }

    /** @param list<array{0:string,1:array}> $calls */
    private function assertCallRecorded(array $calls, string $method, $firstArg = null): void
    {
        $matches = array_filter($calls, static function (array $call) use ($method, $firstArg): bool {
            return $call[0] === $method && ($firstArg === null || ($call[1][0] ?? null) === $firstArg);
        });
        self::assertNotEmpty($matches, $method . ' was not invoked on the provider service');
    }

    public function testNativeGatewayForwardsFeeAndOrderFields(): void
    {
        $service = new RecordingPayProviderStub();
        $result = (new WechatNativeGateway($service))->build($this->context());

        self::assertSame('wechat_native', $result['type']);
        self::assertSame('native', $result['gateway']['mode']);
        self::assertSame('weixin://pay.test/QR', $result['gateway']['codeUrl']);
        self::assertNull($result['gateway']['error']);
        self::assertContains('weui/js/qrcode.js', $result['extraJs']);
        self::assertContains('js/pages/payment-status-poller.js', $result['extraJs']);

        $this->assertCallRecorded($service->calls, 'setTotalFee', 138.0);
        $this->assertCallRecorded($service->calls, 'setOutTradeNo', 'WXC-INTENT-001');
        $this->assertCallRecorded($service->calls, 'setOrderName', '寻宠标准物料');
        $this->assertCallRecorded($service->calls, 'setNotifyUrl');
        $this->assertCallRecorded($service->calls, 'setPhone', '13800138000');
        $this->assertCallRecorded($service->calls, 'setAutoUse', 1);
        $this->assertCallRecorded($service->calls, 'setSpecies', 'cat');
        $this->assertCallRecorded($service->calls, 'setDraftId', 9);
        $this->assertCallRecorded($service->calls, 'createCodeUrl');
    }

    public function testH5GatewayForwardsOrderFieldsAndKeepsPollerAssets(): void
    {
        $service = new RecordingPayProviderStub();
        $result = (new WechatH5Gateway($service))->build($this->context());

        self::assertSame('wechat_h5', $result['type']);
        self::assertSame('h5', $result['gateway']['mode']);
        self::assertSame('https://wx.tenpay.test/mweb', $result['gateway']['mwebUrl']);
        self::assertSame(['js/pages/payment-wechat.js'], $result['extraJs']);

        $this->assertCallRecorded($service->calls, 'setTotalFee', 138.0);
        $this->assertCallRecorded($service->calls, 'setOutTradeNo', 'WXC-INTENT-001');
        $this->assertCallRecorded($service->calls, 'setOrderName', '寻宠标准物料');
        $this->assertCallRecorded($service->calls, 'setReturnUrl');
        $this->assertCallRecorded($service->calls, 'createMwebUrl');
    }

    public function testJsapiGatewayForwardsSubjectFieldsAndHexEncodesPackage(): void
    {
        $service = new RecordingPayProviderStub();
        $service->package = [
            'appId' => 'wxTEST',
            'timeStamp' => '1700000000',
            'nonceStr' => 'n<1>',
            'package' => 'prepay_id=wx<prepay>',
            'signType' => 'RSA',
            'paySign' => 'a&b"c\'d',
        ];

        $result = (new WechatJsapiGateway($service))->build($this->context());

        self::assertSame('wechat_jsapi', $result['type']);
        $encoded = (string) ($result['gateway']['jsApiParameters'] ?? '');
        self::assertStringContainsString('prepay_id', $encoded);
        // JSON_HEX_* 全量转义：<>&'" 必须分别以 \uXXXX 形式出现。
        self::assertStringContainsString('\u003C', $encoded, 'angle brackets must be hex-escaped');
        self::assertStringContainsString('\u0026', $encoded, 'ampersands must be hex-escaped');
        self::assertStringContainsString('\u0027', $encoded, 'apostrophes must be hex-escaped');
        self::assertStringContainsString('\u0022', $encoded, 'quotes must be hex-escaped');
        self::assertStringNotContainsString('wx<prepay>', $encoded);
        self::assertSame(
            ['js/pages/payment-status-poller.js', 'js/pages/payment-wechat-jsapi.js'],
            $result['extraJs']
        );

        $this->assertCallRecorded($service->calls, 'setPhone', '13800138000');
        $this->assertCallRecorded($service->calls, 'setAutoUse', 1);
        $this->assertCallRecorded($service->calls, 'setSpecies', 'cat');
        $this->assertCallRecorded($service->calls, 'setDraftId', 9);
        $this->assertCallRecorded($service->calls, 'createJsBizPackage');
    }

    public function testJsapiPackageReceivesOrderAndOpenid(): void
    {
        $service = new RecordingPayProviderStub();
        (new WechatJsapiGateway($service))->build($this->context());

        foreach ($service->calls as $call) {
            if ($call[0] === 'createJsBizPackage') {
                self::assertSame('oOPENID_INTENT', $call[1][0]);
                self::assertSame(138.0, $call[1][1]);
                self::assertSame('WXC-INTENT-001', $call[1][2]);
                self::assertSame('寻宠标准物料', $call[1][3]);
                return;
            }
        }
        self::fail('createJsBizPackage was not invoked');
    }

    public function testAlipayServiceBuildsSignedPayFormWithExactFields(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));

        EnvConfig::setForTesting([
            'ALIPAY_APP_ID' => 'app_form_1',
            'ALIPAY_PRIVATE_KEY' => (string) $pem,
            'ALIPAY_PUBLIC_KEY' => 'pub',
            'ALIPAY_NOTIFY_URL' => 'https://m.example/notify',
            'ALIPAY_RETURN_URL' => 'https://m.example/back',
            'PAYMENT_TIMEOUT' => 300,
        ]);
        try {
            $service = (new AlipayService())
                ->setOutTradeNo('OT-FORM-1')
                ->setTotalFee(12.34)
                ->setOrderName('寻宠标准物料')
                ->setPhone('13800138000')
                ->setSpecies('cattype_1234')
                ->setAutoUse(1)
                ->setDraftId(7);
            $html = $service->doPagePay(false);
        } finally {
            EnvConfig::reload();
        }

        self::assertStringContainsString(
            "action='https://openapi.alipay.com/gateway.do?charset=utf-8'",
            $html,
            '表单必须指向支付宝网关'
        );
        self::assertStringNotContainsString('submit()', $html, 'autoSubmit=false 不得渲染自动提交脚本');

        preg_match_all("/name='([^']+)' value='([^']*)'/", $html, $matches);
        $params = array_combine($matches[1], array_map('html_entity_decode', $matches[2]));
        self::assertIsArray($params);
        self::assertSame('app_form_1', $params['app_id'] ?? null);
        self::assertSame('alipay.trade.page.pay', $params['method'] ?? null);
        self::assertSame('utf-8', $params['charset'] ?? null);
        self::assertSame('RSA2', $params['sign_type'] ?? null);
        self::assertSame('1.0', $params['version'] ?? null);
        self::assertSame('https://m.example/notify', $params['notify_url'] ?? null);
        self::assertSame('https://m.example/back', $params['return_url'] ?? null);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', (string) ($params['timestamp'] ?? ''));
        self::assertNotEmpty($params['sign'] ?? null, '表单必须携带 RSA2 签名');

        $biz = json_decode((string) ($params['biz_content'] ?? ''), true);
        self::assertIsArray($biz);
        self::assertSame('OT-FORM-1', $biz['out_trade_no'] ?? null, 'out_trade_no 必须透传');
        self::assertSame('FAST_INSTANT_TRADE_PAY', $biz['product_code'] ?? null);
        self::assertSame('12.34', $biz['total_amount'] ?? null);
        self::assertSame('寻宠标准物料', $biz['subject'] ?? null);
        self::assertSame('5m', $biz['timeout_express'] ?? null, '超时分钟数必须 ceil(timeout/60)');

        $passback = [];
        parse_str((string) urldecode((string) ($biz['passback_params'] ?? '')), $passback);
        self::assertSame('13800138000', $passback['p'] ?? null);
        self::assertSame('1', $passback['au'] ?? null);
        self::assertSame('CATTYPE_12', $passback['sp'] ?? null, 'species 必须截断 10 字符后大写');
        self::assertSame('7', $passback['d'] ?? null);
    }

    public function testAlipayServiceRejectsNonWhitelistedGatewayUrl(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));

        $evilUrls = [
            'https://openapi.alipay.com/gateway.do.evil.example',
            'https://evil.example/x=https://openapi.alipay.com/gateway.do',
        ];
        foreach ($evilUrls as $evil) {
            EnvConfig::setForTesting([
                'ALIPAY_APP_ID' => 'app_form_1',
                'ALIPAY_PRIVATE_KEY' => (string) $pem,
                'ALIPAY_PUBLIC_KEY' => 'pub',
                'ALIPAY_GATEWAY' => $evil,
            ]);
            try {
                $service = (new AlipayService())->setOutTradeNo('OT-1')->setTotalFee(1.0)->setOrderName('x');
                $html = $service->doPagePay(false);
            } finally {
                EnvConfig::reload();
            }
            self::assertStringContainsString(
                "action='https://openapi.alipay.com/gateway.do?charset=utf-8'",
                $html,
                '非白名单网关必须回退到生产网关（首尾锚点校验）'
            );
            self::assertStringNotContainsString('evil', $html);
        }
    }

    private function withUserAgent(?string $ua, callable $fn)
    {
        $previous = $_SERVER['HTTP_USER_AGENT'] ?? null;
        if ($ua === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $ua;
        }
        $cached = wxc_test_accessible((new ReflectionClass(EnvDetector::class))->getProperty('cached'));
        $previousCached = $cached->getValue();
        $cached->setValue(null, null);
        try {
            return $fn();
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $previous;
            }
            $cached->setValue(null, $previousCached);
        }
    }

    public function testAlipayGatewayForwardsOrderFieldsAndReportsPcMode(): void
    {
        $service = new RecordingPayProviderStub();
        $ctx = $this->context();
        $result = $this->withUserAgent(
            'Mozilla/5.0 (X11; Linux x86_64) Desktop/1.0',
            static function () use ($service, $ctx) {
                return (new AlipayGateway($service))->build($ctx);
            }
        );

        self::assertSame('alipay', $result['type']);
        self::assertSame('pc', $result['gateway']['mode'], 'desktop UA must report pc mode');
        self::assertSame('<form>page</form>', $result['gateway']['payForm']);
        self::assertSame(['js/pages/payment-alipay.js'], $result['extraJs']);

        $this->assertCallRecorded($service->calls, 'setOutTradeNo', 'WXC-INTENT-001');
        $this->assertCallRecorded($service->calls, 'setTotalFee', 138.0);
        $this->assertCallRecorded($service->calls, 'setOrderName', '寻宠标准物料');
        $this->assertCallRecorded($service->calls, 'setPhone', '13800138000');
        $this->assertCallRecorded($service->calls, 'setDraftId', 9);
        $this->assertCallRecorded($service->calls, 'doPagePay');
    }

    public function testAlipayGatewayReportsWapModeOnMobileUa(): void
    {
        $service = new RecordingPayProviderStub();
        $ctx = $this->context();
        $result = $this->withUserAgent(
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148',
            static function () use ($service, $ctx) {
                return (new AlipayGateway($service))->build($ctx);
            }
        );

        self::assertSame('wap', $result['gateway']['mode'], 'mobile UA must report wap mode');
        $this->assertCallRecorded($service->calls, 'doWapPay');
    }
}

/**
 * 记录型支付 provider 桩：所有 setXxx/createXxx 经 __call 落账，
 * create* 返回可配固定值；不触碰网络与单例。
 */
final class RecordingPayProviderStub
{
    /** @var list<array{0:string,1:array}> */
    public array $calls = [];

    /** @var array<string,mixed> */
    public array $package = ['appId' => 'wxTEST', 'package' => 'prepay_id=wx1', 'signType' => 'RSA', 'paySign' => 's'];

    public function __call(string $name, array $args)
    {
        $this->calls[] = [$name, $args];
        switch ($name) {
            case 'createCodeUrl':
                return 'weixin://pay.test/QR';
            case 'createMwebUrl':
                return 'https://wx.tenpay.test/mweb';
            case 'createJsBizPackage':
                return $this->package;
            case 'getDefaultNotifyUrl':
                return 'https://notify.test/wechat';
            case 'doPagePay':
                return '<form>page</form>';
            case 'doWapPay':
                return '<form>wap</form>';
        }
        return null;
    }
}

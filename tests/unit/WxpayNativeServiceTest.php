<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/Internal/WxpayNativeService.php';

/**
 * WxpayNativeServiceTest —— Native 统一下单的传输/金额/签名契约。
 *
 * 覆盖 escaped mutants：
 *   - Coalesce          构造器 `$providerConfiguration ?? self::getConfig()`（注入配置必须赢）
 *   - This ×4           fluent setter 必须返回 $this
 *   - ArrayItemRemoval  unified 载荷不得丢 `appid` / cURL options 不得丢超时
 *   - Decrement/Increment/Multiplication/RoundingFamily  total_fee 分换算必须精确
 *   - CastString        transport 返回值 / code_url 的 (string) 收敛（等价，见 disposition）
 */
final class WxpayNativeServiceTest extends TestCase
{
    private const PROVIDER_CONFIG = [
        'MCHID'         => 'INJ_MCH_001',
        'WECHAT_APP_ID' => 'INJ_APP_001',
        'API_KEY'       => 'INJ_KEY_0123456789abcdef',
    ];

    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting([
            'MCHID'         => 'ENV_MCH_999',
            'WECHAT_APP_ID' => 'ENV_APP_999',
            'API_KEY'       => 'ENV_KEY_999',
        ]);
        $this->resetWxpayConfigCache();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetWxpayConfigCache();
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testCreateCodeUrlBuildsCompleteSignedUnifiedOrder(): void
    {
        $captured = [];
        $service = $this->serviceWithTransport($captured);

        $url = $service
            ->setPhone('13900139000')
            ->setAutoUse(1)
            ->setSpecies('cat')
            ->setDraftId(654)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_NATIVE_001')
            ->setOrderName('信息技术服务')
            ->setNotifyUrl('https://example.test/app/payment/notify-wechat')
            ->createCodeUrl();

        self::assertSame('weixin://wxpay/bizpayurl?pr=UNITCODE', $url);
        self::assertSame('https://api.mch.weixin.qq.com/pay/unifiedorder', $captured['url']);

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('INJ_APP_001', (string) $params['appid'], '统一下单必须携带注入的 appid');
        self::assertSame('INJ_MCH_001', (string) $params['mch_id']);
        self::assertSame('WXC_NATIVE_001', (string) $params['out_trade_no']);
        self::assertSame('WXC_NATIVE_001', (string) $params['product_id']);
        self::assertSame('信息技术服务', (string) $params['body']);
        self::assertSame('NATIVE', (string) $params['trade_type']);
        self::assertSame('https://example.test/app/payment/notify-wechat', (string) $params['notify_url']);
        self::assertSame('100', (string) $params['total_fee'], '1.00 元必须换算为 100 分');
        self::assertSame('203.0.113.10', (string) $params['spbill_create_ip']);
        self::assertSame('p=13900139000&au=1&sp=CAT&d=654', (string) $params['attach']);
        self::assertSame(16, strlen((string) $params['nonce_str']));
        self::assertMatchesRegularExpression('/^\d{14}$/', (string) $params['time_expire']);

        self::assertSame(
            WxpayBase::getSign($params, self::PROVIDER_CONFIG['API_KEY']),
            (string) $params['sign'],
            'sign 必须按注入 API_KEY 对全部参数签名'
        );
    }

    public function testInjectedProviderConfigWinsOverEnvConfig(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_NATIVE_CFG')
            ->setNotifyUrl('https://example.test/n')
            ->createCodeUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('INJ_MCH_001', (string) $params['mch_id'], '构造注入配置必须优先于 EnvConfig 单例');
        self::assertSame('INJ_APP_001', (string) $params['appid']);
        self::assertSame(
            WxpayBase::getSign($params, 'INJ_KEY_0123456789abcdef'),
            (string) $params['sign'],
            '签名密钥必须来自注入配置而非 EnvConfig'
        );
    }

    public function testTotalFeeRoundsHalfCentUpToCents(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('0.995')
            ->setOutTradeNo('WXC_NATIVE_ROUND')
            ->setNotifyUrl('https://example.test/n')
            ->createCodeUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('100', (string) $params['total_fee'], '0.995 元必须 round 为 100 分（floor 会少收 1 分）');
    }

    public function testTotalFeeRejectsSubCentTruncation(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('138.00')
            ->setOutTradeNo('WXC_NATIVE_FEE')
            ->setNotifyUrl('https://example.test/n')
            ->createCodeUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('13800', (string) $params['total_fee']);
    }

    public function testTransportReceivesCurlTimeoutOption(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_NATIVE_OPT')
            ->setNotifyUrl('https://example.test/n')
            ->createCodeUrl();

        self::assertArrayHasKey(CURLOPT_TIMEOUT, $captured['options'], 'cURL options 必须携带超时');
        self::assertSame(
            ConfigLoader::getTimeout('curl.default_timeout', 30),
            $captured['options'][CURLOPT_TIMEOUT]
        );
    }

    public function testCurlTimeoutFallsBackTo30WhenConfigKeyMissing(): void
    {
        $tmpConfig = sys_get_temp_dir() . '/wxc_cfg_' . bin2hex(random_bytes(4));
        mkdir($tmpConfig, 0775, true);
        file_put_contents($tmpConfig . '/timeouts.php', '<?php return [];');
        ConfigLoader::init($tmpConfig);
        ConfigLoader::clear();

        $captured = [];
        try {
            $this->serviceWithTransport($captured)
                ->setTotalFee('1.00')
                ->setOutTradeNo('WXC_NATIVE_OPT_FB')
                ->setNotifyUrl('https://example.test/n')
                ->createCodeUrl();
        } finally {
            ConfigLoader::init(APP_ROOT . '/config');
            ConfigLoader::clear();
            unlink($tmpConfig . '/timeouts.php');
            rmdir($tmpConfig);
        }

        self::assertSame(30, $captured['options'][CURLOPT_TIMEOUT], '配置缺键时必须回退 30s 默认超时');
    }

    public function testFluentSettersReturnSameInstance(): void
    {
        $service = $this->serviceWithTransport($discard);
        self::assertSame($service, $service->setTotalFee('1.00'));
        self::assertSame($service, $service->setOutTradeNo('X'));
        self::assertSame($service, $service->setOrderName('Y'));
        self::assertSame($service, $service->setNotifyUrl('Z'));
    }

    public function testCreateCodeUrlThrowsOnReturnCodeFail(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[签名错误]]></return_msg></xml>';
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('签名错误');
        $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createCodeUrl();
    }

    public function testCreateCodeUrlThrowsOnResultCodeFail(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code><result_code><![CDATA[FAIL]]></result_code>'
                . '<err_code><![CDATA[NOTENOUGH]]></err_code><err_code_des><![CDATA[余额不足]]></err_code_des></xml>';
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('余额不足');
        $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createCodeUrl();
    }

    public function testCreateCodeUrlThrowsWhenCodeUrlMissing(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code><result_code><![CDATA[SUCCESS]]></result_code></xml>';
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('获取支付二维码失败');
        $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createCodeUrl();
    }

    public function testCreateCodeUrlThrowsOnMalformedXml(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return 'not-xml-at-all';
        });

        $internalErrors = libxml_use_internal_errors(true);
        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('XML Parse Error');
            $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createCodeUrl();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    public function testCreateCodeUrlTreatsNullTransportReturnAsParseError(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return null;
        });

        $internalErrors = libxml_use_internal_errors(true);
        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('XML Parse Error');
            $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createCodeUrl();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    /** @param array<string,mixed> $captured 通过引用回填 transport 收到的参数 */
    private function serviceWithTransport(&$captured, ?callable $transport = null): WxpayNativeService
    {
        $transport = $transport ?? function (string $url, string $payload, array $options) use (&$captured): string {
            $captured = ['url' => $url, 'payload' => $payload, 'options' => $options];
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code><result_code><![CDATA[SUCCESS]]></result_code>'
                . '<code_url><![CDATA[weixin://wxpay/bizpayurl?pr=UNITCODE]]></code_url></xml>';
        };
        return WxpayNativeService::withTransport($transport, self::PROVIDER_CONFIG);
    }

    private function resetWxpayConfigCache(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))->setValue(null, null);
    }
}

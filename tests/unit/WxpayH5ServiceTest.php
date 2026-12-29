<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/Internal/WxpayH5Service.php';

/**
 * WxpayH5ServiceTest —— H5(MWEB) 统一下单的传输/金额/scene_info/redirect 契约。
 *
 * 覆盖 escaped mutants：Coalesce 配置源、CastString/UnwrapTrim wap 字段归一化、
 * This ×5 fluent setter、ArrayItemRemoval h5_info.type/cURL options、
 * RoundingFamily 分换算、±1 超时默认、CastString transport/mweb_url、Assignment redirect_url。
 */
final class WxpayH5ServiceTest extends TestCase
{
    private const PROVIDER_CONFIG = [
        'MCHID'              => 'INJ_MCH_H5',
        'WECHAT_APP_ID'      => 'INJ_APP_H5',
        'API_KEY'            => 'INJ_KEY_H5_0123456789ab',
        'WECHAT_H5_WAP_URL'  => 'h5.example.test',
        'WECHAT_H5_WAP_NAME' => '测试站点',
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
        $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetWxpayConfigCache();
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testCreateMwebUrlBuildsCompleteSignedUnifiedOrder(): void
    {
        $captured = [];
        $url = $this->serviceWithTransport($captured)
            ->setPhone('13900139000')
            ->setAutoUse(1)
            ->setSpecies('dog')
            ->setDraftId(321)
            ->setTotalFee('138.00')
            ->setOutTradeNo('WXC_H5_001')
            ->setOrderName('信息技术服务')
            ->setNotifyUrl('https://example.test/app/payment/notify-wechat')
            ->createMwebUrl();

        self::assertSame('https://pay.example.test/mweb?_t=1', $url);
        self::assertSame('https://api.mch.weixin.qq.com/pay/unifiedorder', $captured['url']);

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('INJ_APP_H5', (string) $params['appid']);
        self::assertSame('INJ_MCH_H5', (string) $params['mch_id']);
        self::assertSame('WXC_H5_001', (string) $params['out_trade_no']);
        self::assertSame('MWEB', (string) $params['trade_type']);
        self::assertSame('13800', (string) $params['total_fee']);
        self::assertSame('203.0.113.20', (string) $params['spbill_create_ip']);
        self::assertSame('p=13900139000&au=1&sp=DOG&d=321', (string) $params['attach']);
        self::assertMatchesRegularExpression('/^\d{14}$/', (string) $params['time_expire']);

        $scene = json_decode((string) $params['scene_info'], true);
        self::assertSame('Wap', $scene['h5_info']['type'], 'h5_info.type 必须为 Wap');
        self::assertSame('h5.example.test', $scene['h5_info']['wap_url']);
        self::assertSame('测试站点', $scene['h5_info']['wap_name']);

        self::assertSame(
            WxpayBase::getSign($params, self::PROVIDER_CONFIG['API_KEY']),
            (string) $params['sign']
        );
    }

    public function testInjectedProviderConfigWinsOverEnvConfig(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_H5_CFG')
            ->setNotifyUrl('https://example.test/n')
            ->createMwebUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('INJ_MCH_H5', (string) $params['mch_id']);
        self::assertSame(
            WxpayBase::getSign($params, 'INJ_KEY_H5_0123456789ab'),
            (string) $params['sign']
        );
    }

    public function testWapUrlAndNameAreTrimmedBeforeSceneInfo(): void
    {
        $captured = [];
        $config = self::PROVIDER_CONFIG;
        $config['WECHAT_H5_WAP_URL'] = '  padded.example.test  ';
        $config['WECHAT_H5_WAP_NAME'] = "  微寻宠\t";

        WxpayH5Service::withTransport($this->captureInto($captured), $config)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_H5_TRIM')
            ->setNotifyUrl('https://example.test/n')
            ->createMwebUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        $scene = json_decode((string) $params['scene_info'], true);
        self::assertSame('padded.example.test', $scene['h5_info']['wap_url'], 'wap_url 空白必须 trim');
        self::assertSame('微寻宠', $scene['h5_info']['wap_name'], 'wap_name 空白必须 trim');
    }

    public function testEmptyWapFieldsFallBackToDefaults(): void
    {
        $captured = [];
        $config = self::PROVIDER_CONFIG;
        $config['WECHAT_H5_WAP_URL'] = '   ';
        $config['WECHAT_H5_WAP_NAME'] = '';

        WxpayH5Service::withTransport($this->captureInto($captured), $config)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_H5_DEF')
            ->setNotifyUrl('https://example.test/n')
            ->createMwebUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        $scene = json_decode((string) $params['scene_info'], true);
        self::assertSame('www.weixunchong.com', $scene['h5_info']['wap_url']);
        self::assertSame('微寻宠', $scene['h5_info']['wap_name']);
    }

    public function testTotalFeeRoundsHalfCentUpToCents(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('0.995')
            ->setOutTradeNo('WXC_H5_ROUND')
            ->setNotifyUrl('https://example.test/n')
            ->createMwebUrl();

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('100', (string) $params['total_fee']);
    }

    public function testTransportReceivesCurlTimeoutOption(): void
    {
        $captured = [];
        $this->serviceWithTransport($captured)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_H5_OPT')
            ->setNotifyUrl('https://example.test/n')
            ->createMwebUrl();

        self::assertArrayHasKey(CURLOPT_TIMEOUT, $captured['options']);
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
                ->setOutTradeNo('WXC_H5_OPT_FB')
                ->setNotifyUrl('https://example.test/n')
                ->createMwebUrl();
        } finally {
            ConfigLoader::init(APP_ROOT . '/config');
            ConfigLoader::clear();
            unlink($tmpConfig . '/timeouts.php');
            rmdir($tmpConfig);
        }

        self::assertSame(30, $captured['options'][CURLOPT_TIMEOUT]);
    }

    public function testFluentSettersReturnSameInstance(): void
    {
        $service = $this->serviceWithTransport($discard);
        self::assertSame($service, $service->setTotalFee('1.00'));
        self::assertSame($service, $service->setOutTradeNo('X'));
        self::assertSame($service, $service->setOrderName('Y'));
        self::assertSame($service, $service->setNotifyUrl('Z'));
        self::assertSame($service, $service->setReturnUrl('R'));
    }

    public function testMwebUrlIsReturnedAsPlainString(): void
    {
        $url = $this->serviceWithTransport($captured)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_H5_STR')
            ->setNotifyUrl('https://example.test/n')
            ->createMwebUrl();

        self::assertIsString($url);
        self::assertSame('https://pay.example.test/mweb?_t=1', $url);
    }

    public function testReturnUrlIsAppendedToMwebUrl(): void
    {
        $url = $this->serviceWithTransport($captured)
            ->setTotalFee('1.00')
            ->setOutTradeNo('WXC_H5_RED')
            ->setNotifyUrl('https://example.test/n')
            ->setReturnUrl('https://example.test/after pay?x=1')
            ->createMwebUrl();

        self::assertSame(
            'https://pay.example.test/mweb?_t=1&redirect_url=' . urlencode('https://example.test/after pay?x=1'),
            $url,
            'redirect_url 必须拼接在 mweb_url 之后而非替换它'
        );
    }

    public function testCreateMwebUrlThrowsOnReturnCodeFail(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[商户号错误]]></return_msg></xml>';
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('商户号错误');
        $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createMwebUrl();
    }

    public function testCreateMwebUrlThrowsOnErrCodeDesWithoutMwebUrl(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code>'
                . '<err_code_des><![CDATA[不支持的交易类型]]></err_code_des></xml>';
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('不支持的交易类型');
        $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createMwebUrl();
    }

    public function testCreateMwebUrlThrowsWhenNothingReturned(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code></xml>';
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('获取支付链接失败');
        $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createMwebUrl();
    }

    public function testCreateMwebUrlTreatsNullTransportReturnAsParseError(): void
    {
        $service = $this->serviceWithTransport($captured, function () {
            return null;
        });

        $internalErrors = libxml_use_internal_errors(true);
        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('XML Parse Error');
            $service->setTotalFee('1.00')->setOutTradeNo('X')->setNotifyUrl('u')->createMwebUrl();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    /** @param array<string,mixed> $captured 通过引用回填 transport 收到的参数 */
    private function serviceWithTransport(&$captured, ?callable $transport = null): WxpayH5Service
    {
        return WxpayH5Service::withTransport($transport ?? $this->captureInto($captured), self::PROVIDER_CONFIG);
    }

    private function captureInto(&$captured): callable
    {
        return function (string $url, string $payload, array $options) use (&$captured): string {
            $captured = ['url' => $url, 'payload' => $payload, 'options' => $options];
            return '<xml><return_code><![CDATA[SUCCESS]]></return_code><result_code><![CDATA[SUCCESS]]></result_code>'
                . '<mweb_url><![CDATA[https://pay.example.test/mweb?_t=1]]></mweb_url></xml>';
        };
    }

    private function resetWxpayConfigCache(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))->setValue(null, null);
    }
}

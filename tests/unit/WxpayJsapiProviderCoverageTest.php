<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WxpayJsapiProvider.php';

/**
 * WxpayJsapiProviderCoverageTest —— 微信 JSAPI provider 的刻画性测试。
 *
 * transport seam：与 WxpayH5Service/WxpayNativeService 同款 ——
 * `new WxpayJsapiProvider(callable $transport, ?array $config)`；
 * transport 收到 (url, xmlPayload, options) 并返回响应 XML 字符串。
 * transport=null 时回退真实 curlPost（用 https_proxy 拒绝覆盖该路径）。
 */
final class WxpayJsapiProviderCoverageTest extends TestCase
{
    private const PROVIDER_CONFIG = [
        'MCHID'         => 'jsapi-mch-001',
        'WECHAT_APP_ID' => 'wx-jsapi-app-001',
        'API_KEY'       => 'jsapi-key-0123456789abcdef01234567',
    ];

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];
    /** @var array<string,mixed> */
    private array $previousServer = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_jsapi_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
        EnvConfig::setForTesting([
            'MCHID'         => 'env-mch',
            'WECHAT_APP_ID' => 'env-app',
            'API_KEY'       => 'env-key',
        ]);
        $this->resetWxpayConfigCache();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    }

    protected function tearDown(): void
    {
        $this->restoreProxyEnv();
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetWxpayConfigCache();
        $_SERVER = $this->previousServer;
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── 构造 ─────────────────────────────────────────────────────

    public function testConstructorLoadsProviderCredentialsFromEnvConfig(): void
    {
        $provider = new WxpayJsapiProvider();
        self::assertInstanceOf(WxpayJsapiProvider::class, $provider);
    }

    public function testConstructorThrowsWhenConfigEmpty(): void
    {
        EnvConfig::setForTesting([]);
        $this->resetWxpayConfigCache();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('支付配置文件不存在');
        new WxpayJsapiProvider();
    }

    // ── 统一下单载荷 + jsapi package ──────────────────────────────

    public function testCreateJsBizPackageBuildsSignedUnifiedOrderAndPayPackage(): void
    {
        $captured = [];
        $provider = $this->providerWithTransport($captured, '<xml>'
            . '<return_code><![CDATA[SUCCESS]]></return_code>'
            . '<result_code><![CDATA[SUCCESS]]></result_code>'
            . '<prepay_id><![CDATA[wx20260922prepay0001]]></prepay_id>'
            . '</xml>');

        $package = $provider
            ->setPhone('13900139000')
            ->setAutoUse(1)
            ->setSpecies('cat')
            ->setDraftId(7)
            ->createJsBizPackage(
                'oJSAPI_OPENID_001',
                '138.00',
                'WXC_JSAPI_001',
                '信息技术服务',
                'https://merchant.example/app/notify/wechat',
                1700000000
            );

        // ── 统一下单请求 ──
        self::assertSame('https://api.mch.weixin.qq.com/pay/unifiedorder', $captured['url']);
        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('wx-jsapi-app-001', (string) $params['appid']);
        self::assertSame('jsapi-mch-001', (string) $params['mch_id']);
        self::assertSame('oJSAPI_OPENID_001', (string) $params['openid']);
        self::assertSame('WXC_JSAPI_001', (string) $params['out_trade_no']);
        self::assertSame('信息技术服务', (string) $params['body']);
        self::assertSame('JSAPI', (string) $params['trade_type']);
        self::assertSame('13800', (string) $params['total_fee'], '元必须换算成分');
        self::assertSame('203.0.113.7', (string) $params['spbill_create_ip']);
        self::assertSame('https://merchant.example/app/notify/wechat', (string) $params['notify_url']);
        self::assertSame('p=13900139000&au=1&sp=CAT&d=7', (string) $params['attach']);
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9]{16}$/', (string) $params['nonce_str']);
        self::assertMatchesRegularExpression('/^\d{14}$/', (string) $params['time_expire']);
        self::assertSame(
            WxpayBase::getSign($params, self::PROVIDER_CONFIG['API_KEY']),
            (string) $params['sign'],
            '统一下单签名必须可用 API_KEY 重算'
        );

        // ── jsapi package 二次签名 ──
        self::assertSame('wx-jsapi-app-001', $package['appId']);
        self::assertSame('1700000000', $package['timeStamp'], 'timeStamp 必须字符串化');
        self::assertSame('prepay_id=wx20260922prepay0001', $package['package']);
        self::assertSame('MD5', $package['signType']);
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9]{16}$/', $package['nonceStr']);
        $signParams = $package;
        unset($signParams['paySign']);
        self::assertSame(
            WxpayBase::getSign($signParams, self::PROVIDER_CONFIG['API_KEY']),
            $package['paySign'],
            'paySign 必须对 package 五元组重签'
        );
    }

    public function testCreateJsBizPackageRoundsFractionalFenUp(): void
    {
        $captured = [];
        $this->providerWithTransport($captured, '<xml>'
            . '<return_code><![CDATA[SUCCESS]]></return_code>'
            . '<result_code><![CDATA[SUCCESS]]></result_code>'
            . '<prepay_id><![CDATA[wx-pre]]></prepay_id></xml>')
            ->createJsBizPackage('openid', '0.995', 'NO_ROUND', 'n', 'https://n.example/', 1);

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('100', (string) $params['total_fee'], '0.995 元必须四舍五入为 100 分');
    }

    public function testCreateJsBizPackageDefaultsAttachToPay(): void
    {
        $captured = [];
        $this->providerWithTransport($captured, '<xml>'
            . '<return_code><![CDATA[SUCCESS]]></return_code>'
            . '<result_code><![CDATA[SUCCESS]]></result_code>'
            . '<prepay_id><![CDATA[wx-pre]]></prepay_id></xml>')
            ->createJsBizPackage('openid', '1.00', 'NO_ATTACH', 'n', 'https://n.example/', 1);

        $params = WxpayBase::xmlToArray($captured['payload']);
        self::assertSame('pay', (string) $params['attach']);
    }

    // ── provider 错误分支 ─────────────────────────────────────────

    public function testCreateJsBizPackageThrowsWithReturnMsgOnReturnCodeFail(): void
    {
        $provider = $this->providerWithTransport($captured, '<xml>'
            . '<return_code><![CDATA[FAIL]]></return_code>'
            . '<return_msg><![CDATA[商户号错误]]></return_msg></xml>');

        try {
            $provider->createJsBizPackage('openid', '1.00', 'NO3', 'n', 'https://n.example/', 1);
            self::fail('must throw');
        } catch (Exception $e) {
            self::assertSame('商户号错误', $e->getMessage());
        }
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('统一下单失败', $log);
        self::assertStringContainsString('商户号错误', $log);
    }

    public function testCreateJsBizPackageThrowsWithErrCodeOnResultCodeFail(): void
    {
        $provider = $this->providerWithTransport($captured, '<xml>'
            . '<return_code><![CDATA[SUCCESS]]></return_code>'
            . '<result_code><![CDATA[FAIL]]></result_code>'
            . '<err_code><![CDATA[NOTENOUGH]]></err_code></xml>');

        try {
            $provider->createJsBizPackage('openid', '1.00', 'NO4', 'n', 'https://n.example/', 1);
            self::fail('must throw');
        } catch (Exception $e) {
            self::assertSame('NOTENOUGH', $e->getMessage());
        }
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('统一下单业务失败', $log);
        self::assertStringContainsString('NOTENOUGH', $log);
    }

    public function testCreateJsBizPackageThrowsXmlParseErrorOnMalformedResponse(): void
    {
        $provider = $this->providerWithTransport($captured, 'not-xml-at-all');

        $internalErrors = libxml_use_internal_errors(true);
        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('XML Parse Error');
            $provider->createJsBizPackage('openid', '1.00', 'NO5', 'n', 'https://n.example/', 1);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    // ── transport=null 回退真实 curl（代理拒绝路径）─────────────────

    public function testDefaultTransportFailsDeterministicallyWhenEndpointRefused(): void
    {
        $this->forceConnectionRefused();
        $provider = new WxpayJsapiProvider(null, self::PROVIDER_CONFIG);

        try {
            $provider->createJsBizPackage('openid', '1.00', 'NO6', 'n', 'https://n.example/', 1);
            self::fail('unreachable provider endpoint must throw');
        } catch (Exception $e) {
            self::assertStringContainsString('cURL请求失败', $e->getMessage());
        }
    }

    // ── helpers ──────────────────────────────────────────────────

    /** @param array<string,mixed> $captured 引用回填 transport 收到的 (url,payload,options) */
    private function providerWithTransport(&$captured, string $responseXml): WxpayJsapiProvider
    {
        return new WxpayJsapiProvider(
            function (string $url, string $payload, array $options) use (&$captured, $responseXml): string {
                $captured = ['url' => $url, 'payload' => $payload, 'options' => $options];
                return $responseXml;
            },
            self::PROVIDER_CONFIG
        );
    }

    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->previousProxyEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->previousProxyEnv = [];
    }

    private function resetWxpayConfigCache(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))
            ->setValue(null, null);
    }
}

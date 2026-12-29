<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/WxpayJsapiService.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/PaymentGateway.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';

/**
 * WxpayJsapiServiceCoverageTest —— 微信 JSAPI 模块根服务（门面）刻画性测试。
 *
 * 职责边界：WxpayJsapiService 只做三件事 —— 单例管理、把字段 setter 透传给
 * provider、把 createJsBizPackage/getDefaultNotifyUrl 委托给 provider/Config。
 * provider 构造在 ctor 内 `new WxpayJsapiProvider()`（真实 transport=null 走 curl），
 * 因此委托正确性经反射注入 spy-provider 验证；真实 provider 的端到端调用经
 * https_proxy 拒绝路径断言异常透传（与 WxpayJsapiProviderCoverageTest 同款手法）。
 */
final class WxpayJsapiServiceCoverageTest extends TestCase
{
    private const PROVIDER_ENV = [
        'MCHID'         => 'svc-mch-001',
        'WECHAT_APP_ID' => 'wx-svc-app-001',
        'API_KEY'       => 'svc-key-0123456789abcdef0123456',
    ];

    private array $previousEnvConfig = [];
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, self::PROVIDER_ENV));
        Config::reload();
        $this->resetWxpayConfigCache();
        $this->resetServiceInstance();
    }

    protected function tearDown(): void
    {
        $this->restoreProxyEnv();
        EnvConfig::setForTesting($this->previousEnvConfig);
        Config::reload();
        $this->resetWxpayConfigCache();
        $this->resetServiceInstance();
        parent::tearDown();
    }

    // ── 单例生命周期 ────────────────────────────────────────────

    public function testGetInstanceReturnsStableSingleton(): void
    {
        $a = WxpayJsapiService::getInstance();
        $b = WxpayJsapiService::getInstance();

        self::assertInstanceOf(WxpayJsapiService::class, $a);
        self::assertSame($a, $b, 'getInstance 必须返回同一实例');
    }

    public function testSingletonCachesProviderAcrossCalls(): void
    {
        $service = WxpayJsapiService::getInstance();
        $spy = new WxpayJsapiServiceProviderSpy();
        $this->swapProvider($service, $spy);

        // 再次 getInstance 必须复用已注入 provider 的单例，不得重建真实 provider
        self::assertSame($service, WxpayJsapiService::getInstance());
        $service->setPhone('13900139000');
        self::assertSame([['setPhone', '13900139000']], $spy->calls);
    }

    public function testCloneIsBlocked(): void
    {
        $service = WxpayJsapiService::getInstance();

        $this->expectException(Error::class);
        clone $service;
    }

    public function testWakeupIsPubliclyCallableAndKeepsState(): void
    {
        $service = WxpayJsapiService::getInstance();
        $this->swapProvider($service, new WxpayJsapiServiceProviderSpy());

        // __wakeup 为空实现：反序列化后对象可用且不带未定义状态
        $copy = unserialize(serialize($service));
        self::assertInstanceOf(WxpayJsapiService::class, $copy);
    }

    // ── provider 委托（注入 seam）────────────────────────────────

    public function testCreateJsBizPackageDelegatesAllArgumentsToProvider(): void
    {
        $service = WxpayJsapiService::getInstance();
        $spy = new WxpayJsapiServiceProviderSpy();
        $spy->packageResult = ['appId' => 'wx-svc-app-001', 'package' => 'prepay_id=wx-pre'];
        $this->swapProvider($service, $spy);

        $result = $service->createJsBizPackage(
            'oOPENID',
            '19.90',
            'WXC_ORDER_001',
            '托管寻宠物料',
            'https://n.example/notify',
            1700000123
        );

        self::assertSame(
            [['createJsBizPackage', 'oOPENID', '19.90', 'WXC_ORDER_001', '托管寻宠物料', 'https://n.example/notify', 1700000123]],
            $spy->calls,
            '六个参数必须按序原样透传给 provider'
        );
        self::assertSame(['appId' => 'wx-svc-app-001', 'package' => 'prepay_id=wx-pre'], $result);
    }

    public function testFluentSettersDelegateToProviderAndReturnService(): void
    {
        $service = WxpayJsapiService::getInstance();
        $spy = new WxpayJsapiServiceProviderSpy();
        $this->swapProvider($service, $spy);

        $chained = $service
            ->setPhone('13800138000')
            ->setAutoUse(1)
            ->setSpecies('dog')
            ->setDraftId(42);

        self::assertSame($service, $chained, 'setter 必须返回服务自身以支持链式调用');
        self::assertSame(
            [
                ['setPhone', '13800138000'],
                ['setAutoUse', 1],
                ['setSpecies', 'dog'],
                ['setDraftId', 42],
            ],
            $spy->calls,
            '四个 setter 必须按序透传原始参数'
        );
    }

    public function testProviderExceptionPropagatesThroughService(): void
    {
        $service = WxpayJsapiService::getInstance();
        $spy = new WxpayJsapiServiceProviderSpy();
        $spy->throwOnCreate = new RuntimeException('provider exploded');
        $this->swapProvider($service, $spy);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('provider exploded');
        $service->createJsBizPackage('o', '1.00', 'N', 'n', 'https://n.example/', 1);
    }

    // ── getDefaultNotifyUrl ──────────────────────────────────────

    public function testGetDefaultNotifyUrlPrefersWxpayNotifyUrl(): void
    {
        EnvConfig::setForTesting(array_merge(self::PROVIDER_ENV, [
            'WXPAY_NOTIFY_URL' => 'https://wx-notify.example/pay',
            'NOTIFY_URL' => 'https://generic.example/pay',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        Config::reload();

        self::assertSame('https://wx-notify.example/pay', WxpayJsapiService::getInstance()->getDefaultNotifyUrl());
    }

    public function testGetDefaultNotifyUrlFallsBackToNotifyUrlThenSiteUrl(): void
    {
        EnvConfig::setForTesting(array_merge(self::PROVIDER_ENV, [
            'WXPAY_NOTIFY_URL' => null,
            'NOTIFY_URL' => 'https://generic.example/pay',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        Config::reload();
        self::assertSame('https://generic.example/pay', WxpayJsapiService::getInstance()->getDefaultNotifyUrl());

        EnvConfig::setForTesting(array_merge(self::PROVIDER_ENV, [
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        Config::reload();
        self::assertSame(
            'https://www.weixunchong.com/app/notify/wechat',
            WxpayJsapiService::getInstance()->getDefaultNotifyUrl(),
            '两级都缺失时必须回落 SITE_URL + 默认路径'
        );
    }

    // ── 真实 provider 端到端（transport=null → curl 拒绝路径）──────

    public function testRealProviderFailurePropagatesOutOfService(): void
    {
        $this->forceConnectionRefused();
        $service = WxpayJsapiService::getInstance(); // 未注入 spy → 真实 provider

        try {
            $service->createJsBizPackage('openid', '1.00', 'NO', 'n', 'https://n.example/', 1);
            self::fail('unreachable provider endpoint must throw');
        } catch (Exception $e) {
            self::assertStringContainsString('cURL请求失败', $e->getMessage());
        }
    }

    // ── PaymentGateway 接口文件 ──────────────────────────────────

    public function testPaymentGatewayInterfaceIsLoadable(): void
    {
        self::assertTrue(interface_exists('PaymentGateway'), 'PaymentGateway 接口必须可加载');
        self::assertTrue((new ReflectionClass('PaymentGateway'))->isInterface());
    }

    // ── helpers ──────────────────────────────────────────────────

    private function swapProvider(WxpayJsapiService $service, object $provider): void
    {
        wxc_test_accessible(new ReflectionProperty(WxpayJsapiService::class, 'provider'))
            ->setValue($service, $provider);
    }

    private function resetServiceInstance(): void
    {
        wxc_test_accessible(new ReflectionProperty(WxpayJsapiService::class, 'instance'))
            ->setValue(null, null);
    }

    private function resetWxpayConfigCache(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))
            ->setValue(null, null);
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
}

/** WxpayJsapiService 委托面的记录型替身（非 provider 子类，仅 duck-typing）。 */
final class WxpayJsapiServiceProviderSpy
{
    /** @var list<array<int,mixed>> */
    public array $calls = [];

    /** @var array<string,mixed> */
    public array $packageResult = [];

    public ?RuntimeException $throwOnCreate = null;

    public function createJsBizPackage($openid, $totalFee, $outTradeNo, $orderName, $notifyUrl, $timestamp): array
    {
        $this->calls[] = ['createJsBizPackage', $openid, $totalFee, $outTradeNo, $orderName, $notifyUrl, $timestamp];
        if ($this->throwOnCreate !== null) {
            throw $this->throwOnCreate;
        }
        return $this->packageResult;
    }

    public function setPhone($phone): self
    {
        $this->calls[] = ['setPhone', $phone];
        return $this;
    }

    public function setAutoUse($autoUse): self
    {
        $this->calls[] = ['setAutoUse', $autoUse];
        return $this;
    }

    public function setSpecies($species): self
    {
        $this->calls[] = ['setSpecies', $species];
        return $this;
    }

    public function setDraftId($draftId): self
    {
        $this->calls[] = ['setDraftId', $draftId];
        return $this;
    }
}

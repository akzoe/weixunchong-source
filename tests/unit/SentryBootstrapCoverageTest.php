<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sentry\SentrySdk;
use Sentry\State\Hub;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * SentryBootstrapCoverageTest — Sentry 初始化引导刻画。
 *
 * 契约：
 *   - SENTRY_DSN 未配置 → init() 静默返回（不触 SDK init）；
 *   - DSN 已配置 → \Sentry\init() 绑定 client 到当前 hub；
 *   - initialized 标志幂等（二次 init 直接返回）；
 *   - capture() 在无 client 时是安全 no-op（SDK 已装时走 \Sentry\captureException，
 *     hub 无 client 不发网络）。
 *
 * 注意：DSN init 用语法合法的占位 DSN —— init 只建 client/transport 对象，
 * 不产生网络流量；capture 测试在「无 client hub」上跑，保证零外呼。
 * tearDown 重置 hub 与 initialized 标志，防止泄漏到其它测试。
 */
final class SentryBootstrapCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->resetSentry();
    }

    protected function tearDown(): void
    {
        $this->resetSentry();
        $this->cliTearDown();
    }

    private function resetSentry(): void
    {
        wxc_test_accessible((new ReflectionClass(SentryBootstrap::class))->getProperty('initialized'))
            ->setValue(null, false);
        if (class_exists(SentrySdk::class)) {
            SentrySdk::setCurrentHub(new Hub(null));
        }
    }

    private function initialized(): bool
    {
        return (bool) wxc_test_accessible((new ReflectionClass(SentryBootstrap::class))->getProperty('initialized'))
            ->getValue();
    }

    public function testInitWithoutDsnIsSilentNoop(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), ['SENTRY_DSN' => '']));

        SentryBootstrap::init();

        self::assertTrue($this->initialized(), 'init 后标志必须置位');
        self::assertNull(SentrySdk::getCurrentHub()->getClient(), '未配 DSN 不得绑定 client');
    }

    public function testInitIsIdempotent(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), ['SENTRY_DSN' => '']));

        SentryBootstrap::init();
        SentryBootstrap::init(); // 二次调用必须短路返回

        self::assertTrue($this->initialized());
    }

    public function testInitWithDsnBindsClient(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'SENTRY_DSN' => 'https://0123456789abcdef0123456789abcdef@o0.ingest.sentry.io/0',
            'APP_ENV' => 'testing',
            'APP_RELEASE' => 'cov-test',
        ]));

        SentryBootstrap::init();

        self::assertTrue($this->initialized());
        self::assertNotNull(
            SentrySdk::getCurrentHub()->getClient(),
            '配置 DSN 后必须把 client 绑到当前 hub'
        );
    }

    public function testCaptureWithoutClientIsSafeNoop(): void
    {
        // hub 无 client → captureException 短路返回，零网络
        SentryBootstrap::capture(new RuntimeException('probe'));

        self::assertTrue(true, '无 client 时 capture 不得抛错');
    }
}

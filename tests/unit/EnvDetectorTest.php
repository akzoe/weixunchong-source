<?php

use PHPUnit\Framework\TestCase;

/**
 * EnvDetector UA 识别契约：缓存静态，需逐用例清理。
 */
final class EnvDetectorTest extends TestCase
{
    private ?string $originalUa = null;

    protected function setUp(): void
    {
        $this->originalUa = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $this->resetCache();
    }

    protected function tearDown(): void
    {
        if ($this->originalUa === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $this->originalUa;
        }
        $this->resetCache();
    }

    private function resetCache(): void
    {
        $prop = wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'));
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        $prop->setValue(null, null);
    }

    public function testUppercaseMobileUserAgentIsH5(): void
    {
        // /i 缺失时全大写 MOBILE/ANDROID 会被漏判为 browser。
        $_SERVER['HTTP_USER_AGENT'] = 'MOBILE SAFARI ON ANDROID';
        self::assertSame('h5', EnvDetector::detect());
        self::assertTrue(EnvDetector::isH5());
    }

    public function testWechatUserAgentCountsAsMobile(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.0';
        self::assertSame('wechat', EnvDetector::detect());
        self::assertTrue(EnvDetector::isMobile());
    }

    public function testAlipayUserAgentCountsAsMobile(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 AlipayClient/10.0';
        self::assertTrue(EnvDetector::isMobile());
    }

    public function testDesktopUserAgentIsNotMobile(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X)';
        self::assertSame('browser', EnvDetector::detect());
        self::assertFalse(EnvDetector::isMobile());
    }
}

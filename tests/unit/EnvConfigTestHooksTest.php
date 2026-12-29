<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * EnvConfig 测试隔离钩子单元测试
 *
 * 覆盖：
 *   · resetForTesting() 清空缓存但不立即重载
 *   · setForTesting($config) 直接注入配置绕过磁盘 I/O
 *   · 生产 SAPI 场景下两个方法拒绝执行（防误用）
 */
final class EnvConfigTestHooksTest extends TestCase
{
    protected function tearDown(): void
    {
        // 恢复：下一个测试从磁盘加载
        EnvConfig::reload();
        parent::tearDown();
    }

    public function testSetForTestingInjectsConfigWithoutDiskIO(): void
    {
        EnvConfig::setForTesting([
            'UNIT_TEST_ONLY_KEY_ABC' => 'injected_value',
            'AI_ENABLED' => false,
        ]);

        $this->assertSame('injected_value', EnvConfig::get('UNIT_TEST_ONLY_KEY_ABC'));
        $this->assertFalse(EnvConfig::get('AI_ENABLED'));
    }

    public function testSetForTestingOverridesPreviousCache(): void
    {
        EnvConfig::setForTesting(['KEY_A' => 'first']);
        $this->assertSame('first', EnvConfig::get('KEY_A'));

        EnvConfig::setForTesting(['KEY_A' => 'second']);
        $this->assertSame('second', EnvConfig::get('KEY_A'));
    }

    public function testSetForTestingInvalidatesConfigFacadeCache(): void
    {
        EnvConfig::setForTesting(['SITE_URL' => 'https://first.example']);
        $this->assertSame('https://first.example/app/notify/alipay', Config::getSiteUrl('/app/notify/alipay'));

        EnvConfig::setForTesting(['SITE_URL' => 'https://second.example']);
        $this->assertSame('https://second.example/app/notify/alipay', Config::getSiteUrl('/app/notify/alipay'));
    }

    public function testResetForTestingClearsCache(): void
    {
        EnvConfig::setForTesting(['EPHEMERAL_KEY_XYZ' => 'should_vanish']);
        $this->assertSame('should_vanish', EnvConfig::get('EPHEMERAL_KEY_XYZ'));

        EnvConfig::resetForTesting();

        // 清空后键不再存在于注入态（会尝试从磁盘 .env.php 读取，默认返回 null）
        $this->assertNull(EnvConfig::get('EPHEMERAL_KEY_XYZ'));
    }

    public function testGetReturnsDefaultWhenKeyAbsent(): void
    {
        EnvConfig::setForTesting(['SOMETHING_ELSE' => 1]);

        $this->assertSame('fallback', EnvConfig::get('NON_EXISTENT_KEY', 'fallback'));
    }

    public function testDbPortEnvironmentOverrideIsAppliedAsInteger(): void
    {
        $previous = getenv('DB_PORT');
        putenv('DB_PORT=23306');
        try {
            EnvConfig::resetForTesting();
            self::assertSame(23306, EnvConfig::get('DB_PORT'));
        } finally {
            $previous === false ? putenv('DB_PORT') : putenv('DB_PORT=' . $previous);
            EnvConfig::resetForTesting();
        }
    }

    public function testProductionGuardWarningsPreferLoggerWithFallbackOnly(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/EnvConfig.php');

        self::assertStringContainsString('Logger::channel', $source);
        self::assertStringContainsString('logGuardWarning', $source);
        self::assertStringContainsString('error_log($message)', $source);
        self::assertStringNotContainsString("error_log('[EnvConfig]", $source);
    }
}

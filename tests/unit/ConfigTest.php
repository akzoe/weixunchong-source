<?php

use PHPUnit\Framework\TestCase;

/**
 * Config 公共契约：get/getSiteUrl/toAbsoluteUrl。
 * Config 静态缓存 + EnvConfig 测试钩子，tearDown 复原。
 */
final class ConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::setForTesting([]);
        Config::reload();
        parent::tearDown();
    }

    public function testGetIsPubliclyAccessible(): void
    {
        EnvConfig::setForTesting(['X_PROBE_KEY' => 'probe-value']);
        Config::reload();

        self::assertSame('probe-value', Config::get('X_PROBE_KEY'));
        self::assertSame('dflt', Config::get('X_MISSING_KEY', 'dflt'));
    }

    public function testSiteUrlJoinsPathWithoutLeadingSlash(): void
    {
        EnvConfig::setForTesting(['SITE_URL' => 'https://example.com']);
        Config::reload();

        self::assertSame('https://example.com/app/x', Config::getSiteUrl('app/x'));
        self::assertSame('https://example.com/app/x', Config::getSiteUrl('/app/x'));
    }

    public function testSiteUrlToleratesNonStringConfigValue(): void
    {
        // (string) cast 缺失时数组型配置值会让 rtrim() 直接 TypeError；
        // 有 cast 则得到 'Array'、URL 校验失败、回退域名拼接。
        // 进程内数组转 string 会触发 warning 干扰断言，用子进程隔离观察。
        $code = 'require ' . var_export(APP_ROOT . '/tests/bootstrap.php', true) . ';'
            . ' EnvConfig::setForTesting(["SITE_URL" => ["oops"]]);'
            . ' Config::reload();'
            . ' echo Config::getSiteUrl();';

        $lines = [];
        $exit = 0;
        exec(
            escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 -r ' . escapeshellarg($code) . ' 2>&1',
            $lines,
            $exit
        );

        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertStringStartsWith('https://', implode('', $lines));
    }

    public function testToAbsoluteUrlLeavesAbsoluteUntouched(): void
    {
        self::assertSame('https://a.com/x', Config::toAbsoluteUrl('https://a.com/x'));
        self::assertSame('HTTPS://A.COM/x', Config::toAbsoluteUrl('HTTPS://A.COM/x'));
    }

    public function testToAbsoluteUrlTreatsMidStringSchemeAsRelative(): void
    {
        // '/r?u=https://x' 以 / 开头是相对路径；去掉 ^ 锚点会因串中 :// 误判为绝对地址放行。
        EnvConfig::setForTesting(['SITE_URL' => 'https://example.com']);
        Config::reload();

        self::assertSame(
            'https://example.com/r?u=https://x',
            Config::toAbsoluteUrl('/r?u=https://x')
        );
    }

    public function testToAbsoluteUrlRootSlashIsPrefixed(): void
    {
        EnvConfig::setForTesting(['SITE_URL' => 'https://example.com']);
        Config::reload();

        self::assertSame('https://example.com/', Config::toAbsoluteUrl('/'));
    }

    public function testToAbsoluteUrlLeavesBareRelativePath(): void
    {
        self::assertSame('images/a.png', Config::toAbsoluteUrl('images/a.png'));
        self::assertSame('', Config::toAbsoluteUrl(''));
    }
}

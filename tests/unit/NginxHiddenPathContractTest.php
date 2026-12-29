<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Nginx must deny hidden directories even if an old deployment left them behind. */
final class NginxHiddenPathContractTest extends TestCase
{
    private const NESTED_PATTERN = '#^/app/(?:[^/]+/)+\.[^/]+(?:/|$)#i';

    public function testHiddenRootDirectoriesUsePrefixPrecedenceOverGenericPhp(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/deploy/nginx-rewrite.conf');
        self::assertStringContainsString('location ^~ /app/. { return 404; }', $source);
        self::assertStringContainsString('location ^~ /app/core/ { return 404; }', $source);
        self::assertStringContainsString('location ^~ /app/vendor/ { return 404; }', $source);
    }

    public function testWechatAdminBridgeIsDeniedOnThePublicSite(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/deploy/nginx-rewrite.conf');

        self::assertStringContainsString('location = /app/admin/wechat.php { return 404; }', $source);
    }

    public function testHiddenNestedDirectoriesAreRejectedBeforeTheStaticFileBypass(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/deploy/nginx-rewrite.conf');
        $parent = strpos($source, 'location /app/ {');
        $nested = strpos($source, 'location ~* ^/app/(?:[^/]+/)+\.[^/]+(?:/|$) { return 404; }', $parent === false ? 0 : $parent);
        $static = strpos($source, 'if (-f $request_filename)', $parent === false ? 0 : $parent);
        self::assertNotFalse($parent);
        self::assertNotFalse($nested);
        self::assertNotFalse($static);
        self::assertGreaterThan($parent, $nested);
        self::assertLessThan($static, $nested);
    }

    public static function pathProvider(): array
    {
        return [
            'nested git' => ['/app/public/.git/config', true],
            'nested hidden php' => ['/app/assets/private/.svn/hook.php', true],
            'nested secret file' => ['/app/assets/.env.php', true],
            'nested hidden at endpoint' => ['/app/public/.metadata', true],
            'legal html' => ['/app/public/legal/privacy.html', false],
            'runtime image' => ['/app/assets/img/logo.webp', false],
            'workspace path' => ['/app/user/materials', false],
        ];
    }

    /** @dataProvider pathProvider */
    public function testNestedHiddenPatternDoesNotBlockVisibleRoutes(string $uri, bool $hidden): void
    {
        self::assertSame($hidden, preg_match(self::NESTED_PATTERN, $uri) === 1);
    }
}

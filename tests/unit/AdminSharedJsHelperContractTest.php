<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 守护：admin 页面 JS 的鉴权失效判定与 JSON 容错解析必须收敛在
 * components.js 单一定义，并由 secure-actions.js 消费；页面 adapter 不得触碰解析/鉴权细节。
 */
final class AdminSharedJsHelperContractTest extends TestCase
{
    private const COMPONENTS = APP_ROOT . '/admin/assets/js/components.js';

    /** @var string[] */
    private const PAGE_JS = [
        APP_ROOT . '/admin/assets/js/pages/orders.js',
        APP_ROOT . '/admin/assets/js/pages/refund.js',
        APP_ROOT . '/admin/assets/js/pages/system.js',
    ];

    public function testComponentsExportsSharedHelpers(): void
    {
        $source = (string) file_get_contents(self::COMPONENTS);

        self::assertStringContainsString('window.parseJsonOrFallback = parseJsonOrFallback', $source);
        self::assertStringContainsString('window.shouldRefreshAuth = shouldRefreshAuth', $source);
        self::assertStringContainsString("resp.status === 401", $source);
    }

    public function testPageScriptsDoNotRedefineSharedHelpers(): void
    {
        foreach (self::PAGE_JS as $path) {
            $source = (string) file_get_contents($path);
            $relative = str_replace(APP_ROOT . '/', '', $path);

            self::assertDoesNotMatchRegularExpression(
                '/function\s+parseJsonOrFallback\s*\(/',
                $source,
                $relative . ' 不得本地重定义 parseJsonOrFallback，统一用 components.js 共享定义'
            );
            self::assertDoesNotMatchRegularExpression(
                '/function\s+shouldRefreshAuth\s*\(/',
                $source,
                $relative . ' 不得本地重定义 shouldRefreshAuth，统一用 components.js 共享定义'
            );
            self::assertStringNotContainsString('parseJsonOrFallback', $source, $relative . ' 应通过 SecureAdminAction 间接消费 JSON 解析');
            self::assertStringContainsString('AdminSecureActions', $source, $relative . ' 须消费 deep 安全动作 interface');
        }

        $secure = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        self::assertStringContainsString('window.parseJsonOrFallback(response)', $secure);
        self::assertStringContainsString('window.shouldRefreshAuth(response, data)', $secure);
    }
}

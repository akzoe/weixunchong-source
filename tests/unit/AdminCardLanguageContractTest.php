<?php

use PHPUnit\Framework\TestCase;

/**
 * 回归守护：admin 后台卡片容器采用首页卡片语言（圆角 --card-radius），
 * 而非旧的 border:1px solid 硬描边方块。
 *
 * 2026-07-01：admin 视觉对齐首页基准（指标卡/面板/空态/搜索/筛选/表格/登录卡由硬边改为
 * 圆角）。与 FrontendCssContractTest 的 flow/checkout/payment 设计层 CSS 契约同级保护，
 * 钉死防回潮为硬边（丢失即后台与前台视觉语言分裂）。
 */
final class AdminCardLanguageContractTest extends TestCase
{
    private static function compactCss(string $css): string
    {
        return preg_replace('/\s+/', '', $css) ?? $css;
    }

    public function testAdminCardContainersUseHomeCardLanguage(): void
    {
        $compact = self::compactCss((string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css'));

        foreach ([
            '.admin-panel,.admin-empty',
            '.admin-list__item.weui-form-preview',
            '.admin-login__card',
        ] as $selector) {
            $pattern = '/' . preg_quote($selector, '/')
                . '\{[^}]*border-radius:var\(--card-radius\)/';
            self::assertMatchesRegularExpression(
                $pattern,
                $compact,
                'admin 卡片容器须用首页卡片语言（圆角 --card-radius）: ' . $selector
            );
        }
    }
}

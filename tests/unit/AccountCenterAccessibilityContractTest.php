<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AccountCenterAccessibilityContractTest extends TestCase
{
    public function testLongAccountNicknameUsesNativeWrappingUtility(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $weuix = (string) file_get_contents($root . '/assets/weui/css/weuix.css');

        self::assertStringContainsString('<span class="wrap">', $view);
        self::assertMatchesRegularExpression(
            '/\.wrap\s*\{[^}]*white-space:\s*pre-wrap;[^}]*word-wrap:\s*break-word;[^}]*word-break:\s*break-all;/s',
            $weuix,
            'WeUIX wrap primitive 须允许连续长文本换行'
        );
    }

    public function testDangerDisclosureNamesItsControlledContent(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');

        self::assertStringContainsString(
            '<summary class="weui-cell weui-cell_access u-danger-panel__hd" aria-controls="delete-section-body">',
            $view,
            '注销 disclosure 须明确关联受控正文，便于读屏理解展开结果'
        );
        self::assertStringContainsString('id="delete-section-body"', $view);
    }

    public function testNativeCopyCommandKeepsVisibleValueAndKeyboardFocus(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $common = (string) file_get_contents($root . '/assets/css/common.css');
        $compact = (string) preg_replace('/\s+/', '', $common);

        self::assertStringContainsString('class="weui-btn weui-btn_mini weui-btn_plain-primary flow-top-action account-copy-action" data-action="copy-wechat"', $view);
        self::assertStringContainsString('data-copy-value', $view, '完整微信号须持续可见并可手动选择');
        self::assertStringContainsString(
            '.flow-pagea:focus-visible,.flow-pagebutton:focus-visible,.flow-pagesummary:focus-visible{outline:2pxsolidvar(--weui-INFO);outline-offset:2px;}',
            $compact,
            '账户命令须保留可见键盘焦点'
        );
        self::assertStringContainsString(
            '.weui-cell[hidden]{display:none;}',
            $compact,
            'WeUI cell 的 flex display 不得覆盖原生 hidden 语义'
        );
    }

    public function testAccountFeedbackStaysWithinTheCurrentPageAndDoesNotStealFocus(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $script = (string) file_get_contents($root . '/assets/js/pages/account-settings.js');

        self::assertStringContainsString('id="accountCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden', $view);
        self::assertStringContainsString('id="accountLogoutStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden', $view);
        self::assertStringContainsString("!copied, 'accountCopyStatus');", $script);
        self::assertStringContainsString("notify(message, true, 'accountLogoutStatus');", $script);
        self::assertStringContainsString("status.textContent = message;", $script);
        self::assertStringNotContainsString('document.body.appendChild(status);', $script);
        self::assertStringNotContainsString('control.focus()', $script);
        self::assertStringNotContainsString('submitButton.focus()', $script);
    }

    public function testAdminDestinationUsesNaturalTextLinkMetrics(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $common = (string) file_get_contents($root . '/assets/css/common.css');

        self::assertStringContainsString(
            '<p class="weui-footer__text"><a href="<?= View::e($accountProjectionPage[\'admin_dashboard_url\']) ?>">管理后台</a></p>',
            $view,
            'P3.A 的管理后台入口须保持普通文字链接语义与自然文字尺寸'
        );
        self::assertStringNotContainsString('class="weui-footer__link">管理后台</a>', $view);
        self::assertStringContainsString('.flow-page a:focus-visible', $common, '普通文字链接仍须有可见键盘焦点');
    }
}

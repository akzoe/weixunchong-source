<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Quiet, task-first UI: remove redundant instructional copy without losing
 * identity, navigation, financial warnings, or accessible interaction status.
 */
final class QuietTaskUiContractTest extends TestCase
{
    public function testHomeExplainsTheMaterialsAndWorkspaceKeepsItsNavigation(): void
    {
        $root = dirname(__DIR__, 2);
        $home = (string) file_get_contents($root . '/views/pages/home/index.php');
        $materials = (string) file_get_contents($root . '/views/pages/account/materials.php');
        $admin = (string) file_get_contents($root . '/admin/views/layout/header.php');
        $login = (string) file_get_contents($root . '/admin/views/auth/notice.php');

        self::assertStringContainsString('id="home-hero-title"', $home);
        self::assertStringContainsString('<p>同城寻猫寻狗AI工具</p>', $home);
        self::assertStringContainsString('填写走失信息，付款后生成寻宠网页、手机海报与 A4 传单', $home);
        self::assertStringContainsString('清晰正面照更利于识别和转发', $home);
        self::assertStringContainsString('id="agreementConfirmed"', $home);
        self::assertStringContainsString('id="autoPublicAuthorized"', $home);
        self::assertStringContainsString('<a class="u-link" href="/app/orders">历史订单</a>', $materials);
        self::assertStringNotContainsString('这里列出当前微信名下', $materials);
        self::assertStringContainsString('id="adminPageTitle"', $admin);
        self::assertStringContainsString('class="is-visually-hidden" id="adminTaskContext"', $admin);
        self::assertStringNotContainsString('class="admin-login__sub', $login);
    }

    public function testDesktopAndMobileUseSameTokenDrivenAccessibleControls(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css');

        self::assertLessThanOrEqual(500, substr_count($css, "\n") + 1);
        $home = (string) preg_replace('/\s+/', '', (string) file_get_contents(dirname(__DIR__, 2) . '/assets/home/home.css'));
        self::assertStringContainsString('.app-home-hero-cardp{', $home);
        self::assertStringNotContainsString('.app-selector-list{display:grid;', $home);
        self::assertStringContainsString('width:min(100%,46rem)', $home);
        self::assertStringContainsString('.app-selector-card:focus-within,.app-plan-card:focus-within', $home);
        self::assertStringContainsString('.app-agreement-fieldlabel::before{content:"";position:absolute;top:-10px;left:-10px;width:44px;height:44px;}', $home);
        self::assertStringContainsString('.app-required{opacity:0;color:var(--plus-red-text);}', $home);
        self::assertStringContainsString('.app-show-required.app-required{opacity:1;}', $home);
        self::assertStringContainsString('.app-is-error{outline:2pxsolidvar(--weui-RED);', $home);
        self::assertStringContainsString('@media(prefers-reduced-motion:reduce){.app-is-error-pulse{animation:none;}', $home);
        self::assertStringContainsString('@media (min-width:769px)', $css);
        self::assertStringContainsString('@media (max-width:768px)', $css);
        self::assertStringContainsString('.admin-list>:not(.admin-list__item){grid-column:1/-1;}', $css);
        self::assertStringContainsString('.admin-nav__link[aria-current="page"]', $css);
        self::assertStringContainsString(':focus-visible', $css);
        self::assertStringContainsString('min-height:44px', $css);
    }

    public function testPosterShareFeedbackIsHiddenUntilThereIsAResult(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/poster/page.php');
        $script = (string) file_get_contents($root . '/assets/js/pages/poster-public.js');

        self::assertStringContainsString('id="posterShareStatus" role="status" aria-live="polite" aria-atomic="true" hidden', $view);
        self::assertStringContainsString('status.hidden = false;', $script);
        self::assertStringContainsString('navigator.share', $script);
        self::assertStringContainsString('copyShareUrl(url)', $script);
    }

    public function testRefundWarningAndPrivacyConsentRemainVisibleAndExplicit(): void
    {
        $root = dirname(__DIR__, 2);
        $refund = (string) file_get_contents($root . '/admin/views/managed-refunds/index.php');
        $aftersales = (string) file_get_contents($root . '/views/pages/after-sales/apply.php');
        $home = (string) file_get_contents($root . '/views/pages/home/index.php');

        self::assertStringContainsString('仅限已确认无法交付的素材。确认后，系统将按核实的实付金额发起一次全额退款。', $refund);
        self::assertStringContainsString('若支付渠道未确认结果，系统将停止自动重试，等待人工核对。', $refund);
        self::assertStringContainsString('id="managedRefundPassword"', $refund);
        self::assertStringContainsString('申请退款需要审核。选择“尽快与我联系”不会申请退款。', $aftersales);
        self::assertStringContainsString('（可选）我同意在素材生成后，自动公开我的寻宠信息、称呼和手机号。', $home);
        self::assertStringContainsString('不承诺最终曝光', $home);
    }
}

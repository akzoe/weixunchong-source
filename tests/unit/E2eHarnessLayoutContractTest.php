<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 交互点测 E2E 结构契约（Q-01，2026-07-03 热核审查）。
 *
 * interaction-points.js 曾单文件越过 1k 行线（744→1240+），三个并行会话同日向
 * 同一文件追加断言，互踩风险持续升高。本守卫钉住拆分后的目标结构：
 *   - 主文件只留 环境护栏 + seed + 按序装载 groups + 汇总退出码（≤200 行）；
 *   - lib/harness.js 收敛共享基建（rec/assert/page/attachCapture/checkout proof/…）；
 *   - groups/<domain>.js 按页面域分组，每文件 ≤400 行，导出 register(ctx)。
 */
final class E2eHarnessLayoutContractTest extends TestCase
{
    private const E2E_DIR = APP_ROOT . '/tools/e2e-chrome';

    public function testMainEntryStaysThin(): void
    {
        $main = self::E2E_DIR . '/interaction-points.js';
        self::assertFileExists($main);
        $lines = substr_count((string) file_get_contents($main), "\n") + 1;
        self::assertLessThanOrEqual(
            200,
            $lines,
            "interaction-points.js 应只留护栏+seed+装载 groups+汇总（≤200 行），实测 {$lines} 行；新增断言请进 groups/<domain>.js"
        );
    }

    public function testHarnessExportsSharedInfra(): void
    {
        $harness = self::E2E_DIR . '/lib/harness.js';
        self::assertFileExists($harness, '缺共享基建 lib/harness.js');
        $src = (string) file_get_contents($harness);

        foreach (['rec', 'assert', 'clickViaLabel', 'attachCapture', 'page', 'assertCanonicalCheckoutUrl', 'resumeOwnedCheckout', 'seedFixtures', 'summarize'] as $export) {
            self::assertMatchesRegularExpression(
                '/\b' . $export . '\b/',
                (string) preg_replace('/^[\s\S]*module\.exports/', 'module.exports', $src),
                "lib/harness.js 须导出 {$export}"
            );
        }
    }

    public function testHarnessDoesNotSuppressScriptSecurityErrors(): void
    {
        $src = (string) file_get_contents(self::E2E_DIR . '/lib/harness.js');

        self::assertStringNotContainsString('Content Security Policy directive .*script-src', $src);
        self::assertStringNotContainsString('Running the JavaScript URL', $src);
    }

    public function testHarnessOnlyIgnoresRateLimitedTelemetryPixelWhenItsUrlIsInConsoleLocation(): void
    {
        $src = (string) file_get_contents(self::E2E_DIR . '/lib/harness.js');

        self::assertStringContainsString("/\\/track\\.php/.test(txt + loc) && /\\b429\\b|Too Many Requests/i.test(txt)", $src);
        self::assertStringContainsString('if (m.type() !== \'error\') return;', $src);
        self::assertStringContainsString('if (u.host === sameHost && r.status() >= 400 && !isExpected && !/\\/favicon|\\/track\\.php/.test(u.pathname))', $src);
    }

    public function testGroupsSplitByDomainAndStayFocused(): void
    {
        $groups = glob(self::E2E_DIR . '/groups/*.js') ?: [];
        self::assertGreaterThanOrEqual(5, count($groups), 'groups/ 应按页面域拆出至少 5 个模块');

        foreach ($groups as $file) {
            $src = (string) file_get_contents($file);
            $lines = substr_count($src, "\n") + 1;
            self::assertLessThanOrEqual(
                400,
                $lines,
                basename($file) . " 超过 400 行（实测 {$lines}）；请再按页面域细分"
            );
            self::assertStringContainsString(
                'module.exports',
                $src,
                basename($file) . ' 须导出 register(ctx)'
            );
            self::assertMatchesRegularExpression(
                '/register\s*[:=(]|exports\s*=\s*{\s*register/',
                $src,
                basename($file) . ' 须导出 register(ctx)'
            );
        }
    }

    public function testInteractionRunnerRegistersRequiredJourneyGroups(): void
    {
        $runner = (string) file_get_contents(self::E2E_DIR . '/interaction-points.js');
        $admin = (string) file_get_contents(self::E2E_DIR . '/groups/admin.js');

        foreach (['buy-handoff', 'front-lost-area', 'account', 'legal-pages', 'recovery-pages'] as $group) {
            self::assertStringContainsString(
                "require('./groups/{$group}')",
                $runner,
                "交互总入口必须注册 {$group} 旅程组"
            );
        }

        self::assertStringContainsString("require('./admin-orders')", $admin, 'admin façade 必须拥有订单工作台子组');
        self::assertStringContainsString("require('./groups/voucher-aftersales')", $runner, '售后流程须保留独立交互点测');
        self::assertStringContainsString('await adminOrders.register(', $admin, 'admin façade 必须在共享认证上下文中执行订单工作台子组');
    }

    public function testBrowserEvidenceUsesSessionBoundCheckoutProofWithoutProviderHandoff(): void
    {
        $harness = (string) file_get_contents(self::E2E_DIR . '/lib/harness.js');
        $payment = (string) file_get_contents(self::E2E_DIR . '/groups/payment.js');
        $context = (string) file_get_contents(self::E2E_DIR . '/groups/payment-context.js');
        $recovery = (string) file_get_contents(self::E2E_DIR . '/groups/payment-recovery.js');
        $runner = (string) file_get_contents(self::E2E_DIR . '/interaction-points.js');

        foreach ([$payment, $context, $recovery] as $source) {
            self::assertStringContainsString('resumeOwnedCheckout', $source);
            self::assertStringNotContainsString('/app/payment/checkout?order_number=', $source);
        }
        self::assertStringNotContainsString('gatewayPanel', $runner);
        self::assertStringNotContainsString('gatewayPanel', $harness);
        self::assertStringNotContainsString("p.click('#xcPayConfirm')", $payment);
    }

    public function testInteractionRunnerCallsBrowserSuiteWithoutAlipayConfiguration(): void
    {
        $runner = (string) file_get_contents(APP_ROOT . '/tools/run-interaction-e2e.sh');

        self::assertMatchesRegularExpression('~^node[ \t]+"\$ROOT/tools/e2e-chrome/interaction-points\.js"[ \t]*$~m', $runner);
        self::assertStringNotContainsString('WXC_IX_ALIPAY', $runner);
        self::assertStringNotContainsString('IX_ALIPAY_CONFIGURED', $runner);
    }

    public function testInteractionRunnerIncludesRefundRaceRegression(): void
    {
        $runner = (string) file_get_contents(APP_ROOT . '/tools/run-interaction-e2e.sh');

        self::assertStringContainsString(
            'tools/e2e-chrome/refund-review-race.js',
            $runner,
            '必跑交互门须执行退款弹窗并发/生命周期 Chromium 回归'
        );
    }
}

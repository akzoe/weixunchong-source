<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class P02P38ScreenshotEvidenceContractTest extends TestCase
{
    private const RUNNER = APP_ROOT . '/tools/e2e-chrome/p02-p38-screenshots.js';
    private const SHELL_RUNNER = APP_ROOT . '/tools/run-p02-p38-screenshots.sh';
    private const HARNESS = APP_ROOT . '/tools/e2e-chrome/lib/harness.js';
    private const SEEDER = APP_ROOT . '/tests/tools/seed-interaction-fixtures.php';

    public function testRunnerIncludesHomepageBaselineAtNarrowAndWideViewports(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);

        self::assertStringContainsString("id: 'P01'", $runner);
        self::assertStringContainsString("path: '/app/'", $runner);
        self::assertStringContainsString("{ tag: '390x844', width: 390, height: 844 }", $runner);
        self::assertStringContainsString("{ tag: '1280x900', width: 1280, height: 900 }", $runner);
        self::assertStringNotContainsString("{ tag: '320x752', width: 320, height: 752 }", $runner);
        self::assertStringContainsString('P01–P38', $runner);

        preg_match_all("/\bid: '(P\d{2}(?:[ab])?)'/", $runner, $matches);
        $actualIds = array_values(array_unique($matches[1]));
        sort($actualIds, SORT_NATURAL);
        $expectedIds = ['P01', 'P02', 'P03', 'P04', 'P05', 'P06a'];
        for ($number = 8; $number <= 44; $number++) {
            $expectedIds[] = sprintf('P%02d', $number);
        }
        sort($expectedIds, SORT_NATURAL);
        self::assertSame($expectedIds, $actualIds);
    }

    public function testRunnerStartsWithIsolatedFileBackedRateLimitState(): void
    {
        $runner = (string) file_get_contents(self::SHELL_RUNNER);

        self::assertStringNotContainsString('rm -f "$ROOT"/core/rate_limit/*.txt', $runner);
        self::assertStringContainsString('php74-serve.sh', $runner);
        self::assertStringContainsString('WXC_VERIFY_RUNTIME_DIR', (string) file_get_contents(APP_ROOT . '/tools/php74-serve.sh'));
        self::assertStringContainsString('storageDir', (string) file_get_contents(APP_ROOT . '/tests/fixtures/http-runtime.php'));
        self::assertStringContainsString("status: 401", (string) file_get_contents(self::RUNNER));
        self::assertStringNotContainsString("status: 429", (string) file_get_contents(self::RUNNER));
    }

    public function testP14UsesRefundEligibleFixtureAndOnlyAcceptsTheCanonicalForm(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);
        $seeder = (string) file_get_contents(self::SEEDER);

        self::assertStringContainsString("const refundableVoucher = requireFixture(FX, 'refundEligibleVoucher');", $runner);
        self::assertStringContainsString('voucher/refund?voucher_code=${encodeURIComponent(refundableVoucher)}', $runner);
        self::assertStringContainsString("waitSelector: '#voucherRefundForm'", $runner);
        self::assertStringNotContainsString("id: 'P14', path: `/app/voucher/refund?code=", $runner);
        self::assertStringNotContainsString("'#refundForm, .voucher-refund-page'", $runner);
        foreach ([
            "form.getAttribute('method')",
            "form.getAttribute('action')",
            "input[name=\"voucher_code\"]",
            "form.querySelector('#refundReason')",
            "#voucherRefundForm #submitBtn",
            'P14 未观察到可提交的真实退款表单',
        ] as $contract) {
            self::assertStringContainsString($contract, $runner, $contract);
        }
        self::assertStringContainsString("'refundEligibleVoucher' => \$pendVoucher", $seeder);
        self::assertStringContainsString("'publicId' => \$publicId", $seeder);
        self::assertStringContainsString('cafef00d0000000000000000abcdef0a', $seeder);
        self::assertStringContainsString('/app/assets/img/logo.png', $seeder);
        self::assertStringContainsString("'page', 'phone', 'a4'", $seeder);
    }

    public function testMaterialsEntryChecksTheSeededOrderAndItsVisibleMaterial(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);
        $start = strpos($runner, "id: 'P39'");
        $end = strpos($runner, "id: 'P40'");
        self::assertIsInt($start);
        self::assertIsInt($end);
        $spec = substr($runner, $start, $end - $start);
        self::assertStringContainsString("path: '/app/user/materials'", $spec);
        self::assertStringContainsString("url.href === new URL('/app/order?n=' + encodeURIComponent(publicOrder), BASE).href", $spec);
        self::assertStringContainsString('[data-material-card] a[href="/p/${publicId}"]', $spec);
        self::assertStringContainsString("'publicOrder' => \$publicOrder", (string) file_get_contents(self::SEEDER));
    }

    public function testCheckoutScreenshotsUseContextBoundProofAndRedactItFromEvidence(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);
        $harness = (string) file_get_contents(self::HARNESS);

        self::assertStringContainsString('ownedCheckoutOrder: pendingPayOrder', $runner);
        self::assertStringContainsString('paymentReturnOrder: pendingPayOrder', $runner);
        self::assertStringNotContainsString('warmupPath:', $runner);
        self::assertStringNotContainsString('/app/payment/checkout?order_number=', $runner);
        self::assertStringContainsString("'checkout_id'", $runner);
        self::assertStringContainsString('resumeOwnedCheckout(page.context()', $runner);
        self::assertStringContainsString('assertCanonicalCheckoutUrl', $harness);
        self::assertStringContainsString('resumeOwnedCheckout', $harness);

        $p36 = strpos($runner, "id: 'P36'");
        self::assertNotFalse($p36);
        self::assertStringContainsString('needsSession: false', substr($runner, $p36, 700));
        self::assertStringContainsString('expectedStatus: 403', substr($runner, $p36, 700));
    }

    public function testCaptureGatesScreenshotOnResponseStateInteractionAndRuntimeEvidence(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);
        $harness = (string) file_get_contents(self::HARNESS);

        $finalUrlCheck = strpos($runner, 'if (!finalUrlMatches(spec, requestedUrl, page.url()))');
        $statusCheck = strpos($runner, 'if (status !== expectedStatus)');
        $contentTypeCheck = strpos($runner, "if (!/^text\\/html\\b/i.test(evidence.contentType))");
        $stateCheck = strpos($runner, "waitFor({ state: 'visible', timeout: 15000 })");
        $interactionCheck = strpos($runner, '交互断言失败');
        $runtimeCheck = strpos($runner, '运行时错误、请求失败或同源失败资源');
        $screenshot = strpos($runner, 'await page.screenshot(');

        foreach ([$finalUrlCheck, $statusCheck, $contentTypeCheck, $stateCheck, $interactionCheck, $runtimeCheck] as $position) {
            self::assertNotFalse($position);
            self::assertLessThan($screenshot, $position);
        }
        self::assertNotFalse($screenshot);
        foreach ([
            'requestedUrl', 'finalUrl', 'httpStatus', 'expectedHttpStatus', 'contentType',
            'requiredState', 'interactionAssertions', 'consoleErrors', 'pageErrors',
            'sameOriginFailedResources', 'failedRequests', 'expectedFailures', 'observedExpectedFailures',
            'sha256', 'gitSha', 'ok',
        ] as $field) {
            self::assertStringContainsString($field, $runner, $field);
        }
        self::assertStringContainsString('p.on(\'requestfailed\'', $harness);
        self::assertStringContainsString('isExpectedFailureResponse(r, u)', $harness);
        self::assertStringContainsString('response.request().isNavigationRequest()', $runner);
        self::assertStringContainsString('responseUrl.href === failure.url', $runner);
        self::assertStringContainsString('response.status() === failure.status', $runner);
        self::assertStringContainsString("consolePath: '/app/admin/index.php?action=login'", $runner);
        self::assertStringContainsString('expectedFailureObservationMatches', $runner);
        self::assertStringContainsString('expectedFailures.length > 0', $runner);
        self::assertStringContainsString('allowQuery: true', $runner);
    }

    public function testSeedAndStaleManifestFailuresRemainFailClosed(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);

        self::assertStringContainsString('const FX = harness.seedFixtures();', $runner);
        self::assertStringNotContainsString('fixture seed 跳过', $runner);
        self::assertStringNotContainsString('console.warn', $runner);
        self::assertStringContainsString('if (fs.existsSync(MANIFEST)) fs.unlinkSync(MANIFEST);', $runner);
        self::assertStringContainsString('process.exit(failed > 0 ? 1 : 0);', $runner);
        self::assertStringContainsString('process.exit(2);', $runner);
        self::assertStringContainsString('failedRequests: [],', $runner);
    }

    public function testBaselineManifestRequiresCurrentSupplementalVisualStates(): void
    {
        $runner = (string) file_get_contents(self::RUNNER);
        $stateEvidence = (string) file_get_contents(APP_ROOT . '/tools/e2e-chrome/lib/visual-state-evidence.js');
        $interaction = (string) file_get_contents(APP_ROOT . '/tools/e2e-chrome/interaction-points.js');

        self::assertStringContainsString('verifySupplementalStateEvidence()', $runner);
        self::assertStringContainsString('report.gitSha !== GIT_SHA', $runner);
        self::assertStringContainsString("require('./lib/visual-state-evidence')", $runner);
        self::assertStringContainsString('report.total !== expectedKeys.length', $runner);
        self::assertStringContainsString('new Set(actualKeys).size !== actualKeys.length', $runner);
        self::assertStringContainsString('key !== expectedKeys[index]', $runner);
        self::assertStringContainsString('hashFile(file) !== result.sha256', $runner);
        self::assertStringContainsString('supplementalStateEvidence,', $runner);
        self::assertStringContainsString('const EXPECTED = [', $stateEvidence);
        foreach (['validation', 'modal', 'loading', 'empty', 'error-recovery', 'success', 'terminal-result', 'confirmation'] as $kind) {
            self::assertStringContainsString("'{$kind}'", $stateEvidence, $kind);
        }
        self::assertStringContainsString('const collectingFullEvidence = !process.env.IX_ONLY;', $interaction);
        self::assertStringContainsString('if (collectingFullEvidence) visualStateEvidence.reset();', $interaction);
        self::assertStringContainsString('if (harness.hasFailures())', $interaction);
        self::assertStringContainsString('visualStateEvidence.finalize()', $interaction);
    }
}

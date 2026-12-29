<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * VoucherClaimController / claim 视图静态契约（2026-07-03 卡券领取页整改）
 *
 * 行为分支（幂等/越权/token）归 tests/integration/VoucherClaimServiceTest；
 * 本测试钉 HTTP 层三分支 UI 反馈、CSRF 门与 GET 只读契约。
 */
final class VoucherClaimControllerContractTest extends TestCase
{
    private static function controllerSource(): string
    {
        return (string) file_get_contents(APP_ROOT . '/controllers/VoucherClaimController.php');
    }

    /** pending 不存在 / 非 pending（已过期等）/ 已被他人领取 三分支反馈明确且状态码语义正确 */
    public function testClaimFailureBranchesHaveDistinctUserFacingFeedback(): void
    {
        $source = self::controllerSource();

        $expected = [
            ["VoucherClaimService::REASON_VOUCHER_NOT_FOUND => ['凭证不存在或链接已失效。', 404]", '不存在分支'],
            ["VoucherClaimService::REASON_NOT_PENDING       => ['凭证已失效或不可领取，请联系客服核实。', 403]", '非 pending/过期分支'],
            ["VoucherClaimService::REASON_OWNED_BY_OTHER    => ['该凭证已被其他微信账号领取，如有疑问请联系客服。', 409]", '已被他人领取分支'],
        ];
        foreach ($expected as [$needle, $label]) {
            self::assertStringContainsString($needle, $source, "{$label}须有明确 UI 反馈与状态码");
        }
    }

    /** POST 必须先过 CSRF 门；GET 分支只读（不触达 claim 写路径） */
    public function testPostRequiresCsrfAndGetHasNoSideEffects(): void
    {
        $source = self::controllerSource();

        self::assertMatchesRegularExpression(
            '/if \(\$this->request->isPost\(\)\) \{\s*if \(!CsrfProtection::verify\(\)\) \{\s*CsrfProtection::reportFailure\(\);/',
            $source,
            'POST 分支第一件事必须是 CSRF 校验'
        );

        // 写路径（VoucherClaimService::claim）只允许出现在 submitClaim 私有方法内，GET 主分支只做 verifyClaimToken + 渲染
        self::assertSame(1, substr_count($source, 'VoucherClaimService::claim('), 'claim 写路径只允许一个调用点');
        $getBranch = substr($source, strpos($source, 'return $this->submitClaim();'), strpos($source, 'private function submitClaim') - strpos($source, 'return $this->submitClaim();'));
        self::assertStringNotContainsString('VoucherClaimService::claim(', $getBranch, 'GET 分支不得触达绑定写路径');
        self::assertStringContainsString('VoucherClaimService::verifyClaimToken', $getBranch, 'GET 确认页须先校验 token（只读）');
    }

    /** 确认页表单：POST 回同一入口，携带 CSRF hidden 与 code/token hidden，值经转义输出 */
    public function testClaimConfirmationFormCarriesCsrfAndHiddenPayload(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/voucher/claim.php');

        self::assertStringContainsString('<form id="voucherClaimForm" method="post" action="/app/voucher/claim"', $view);
        self::assertStringContainsString('CsrfProtection::getHiddenField()', $view);
        self::assertStringContainsString('<input type="hidden" name="code"', $view);
        self::assertStringContainsString('<input type="hidden" name="token"', $view);
        self::assertSame(3, substr_count($view, 'htmlspecialchars('), 'code/token/凭证码展示均须转义输出');
    }

    public function testClaimFailuresStayInsideARecoverablePageWithAccurateVisibleStatus(): void
    {
        $controller = self::controllerSource();
        $errorView = (string) file_get_contents(APP_ROOT . '/views/pages/voucher/claim-error.php');

        self::assertStringContainsString('CsrfProtection::verify()', $controller);
        self::assertStringContainsString('CsrfProtection::reportFailure()', $controller);
        self::assertStringContainsString('isRateLimitExceeded(', $controller);
        self::assertStringContainsString('claimFailureResponse', $controller);
        self::assertStringNotContainsString("viewBare('error/403'", $controller);
        self::assertStringNotContainsString('状态码：', $errorView, '错误页不向用户展示诊断状态码');
        self::assertStringContainsString('返回我的订单', $errorView);

        View::init(['path' => APP_ROOT . '/views']);
        $noRetry = View::renderPartial('pages/voucher/claim-error', [
            'errorTitle' => '领取失败',
            'errorMessage' => '当前无法完成领取。',
            'statusCode' => 404,
        ]);
        self::assertSame(1, substr_count($noRetry, '>返回我的订单</a>'), '无 retryUrl 时只渲染一个返回订单入口');
        $withRetry = View::renderPartial('pages/voucher/claim-error', [
            'errorTitle' => '领取失败',
            'errorMessage' => '当前无法完成领取。',
            'statusCode' => 429,
            'retryUrl' => '/app/voucher/claim?x=1',
            'retryAfterSeconds' => 0,
        ]);
        self::assertSame(1, substr_count($withRetry, '>返回我的订单</a>'), '有 retryUrl 时次按钮仍保留且唯一');
        self::assertStringContainsString('id="voucherClaimRetry"', $withRetry);
    }

    public function testClaimPageHasBusyStateAndSingleMainLandmarkContract(): void
    {
        $controller = self::controllerSource();
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/voucher/claim.php');
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/voucher-claim.js');

        self::assertStringContainsString("'extraJs' => ['js/pages/voucher-claim.js']", $controller);
        self::assertStringContainsString('id="voucherClaimForm"', $view);
        self::assertStringContainsString('id="submitBtn"', $view);
        self::assertStringContainsString("View::component('page-header', ['title' => '确认绑定'])", $view, '凭证绑定页顶栏须复用 page-header 组件（默认返回首页）');
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $claimHeader = View::component('page-header', ['title' => '确认绑定']);
        self::assertStringContainsString('aria-label="返回首页"', $claimHeader);
        self::assertStringContainsString('<header class="weui-header bg-white">', $claimHeader);
        self::assertStringContainsString('<nav class="weui-header-left" aria-label="页面导航">', $claimHeader);
        self::assertStringNotContainsString('<main', $view);
        self::assertStringContainsString('data-loading-label="正在绑定到当前微信…"', $view);
        self::assertStringContainsString('>绑定到当前微信</button>', $view);
        self::assertStringContainsString('WXCPageUI.setSubmitLoading(true, button)', $js);
        self::assertStringContainsString("window.addEventListener('pageshow'", $js);
        self::assertStringContainsString('WXCPageUI.setSubmitLoading(false, button)', $js);
    }

    public function testRateLimitedClaimShowsWaitAwareRecoveryAndAlternativeExit(): void
    {
        $controller = self::controllerSource();
        $errorView = (string) file_get_contents(APP_ROOT . '/views/pages/voucher/claim-error.php');

        self::assertStringContainsString('$claimWindowSeconds = 60;', $controller);
        self::assertStringContainsString("'voucher_claim', 20, \$claimWindowSeconds", $controller);
        self::assertStringContainsString("'retryAfterSeconds' => \$retryAfterSeconds", $controller);
        self::assertStringContainsString("View::e((string) \$claimRetryAfter) . ' 秒后可重试。</p>'", $errorView);
        self::assertStringContainsString('data-claim-retry-after', $errorView);
        self::assertStringContainsString('id="voucherClaimRetry"', $errorView);
        self::assertStringContainsString('aria-disabled="true"', $errorView);
        self::assertStringContainsString('data-claim-retry-label', $errorView);
        self::assertStringContainsString('data-claim-retry-url', $errorView);
        self::assertStringContainsString("'extraJs' => ['js/pages/voucher-claim.js']", $controller);
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/voucher-claim.js');
        self::assertStringContainsString('voucherClaimRetry', $js);
        self::assertStringContainsString('claimRetryAfter', $js);
        self::assertStringContainsString('Date.now() + (remaining * 1000)', $js);
        self::assertStringContainsString('Math.ceil((deadline - Date.now()) / 1000)', $js);
        self::assertStringContainsString("window.addEventListener('pageshow'", $js);
        self::assertStringNotContainsString('remaining -= 1', $js);
        self::assertStringContainsString('removeAttribute(\'aria-disabled\')', $js);
        self::assertStringContainsString("setAttribute('href'", $js);
        self::assertStringContainsString('返回我的订单', $errorView);
    }
}

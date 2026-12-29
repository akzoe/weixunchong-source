<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 卡券核销页面组契约（2026-07-03 /voucher 整改强化）。
 *
 *   1. code 路由约束与 VoucherService::validateCodeFormat 一致——
 *      任何一处漂移都会静默放行伪码或拒真码；
 *   2. 保留词与畸形 code 不得被 {code} 路由吞掉（404 兜底）；
 *   3. GET /voucher 只看待用凭证与退款，不再 POST 核销；
 *   4. 券信息卡渲染快照（displayId + 转义）与组件零死代码。
 */
final class VoucherUsePageContractTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';

    protected function setUp(): void
    {
        require_once self::APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
    }

    // ── 1. code 三处格式一致性 ──

    public function testRouteConstraintIsEquivalentToValidatorRegex(): void
    {
        $routes = (string) file_get_contents(self::APP_ROOT . '/config/routes/voucher.php');

        preg_match('/\{code:([^}]+)\}/', $routes, $m);
        self::assertNotEmpty($m[1] ?? '', 'voucher 路由须有 {code:...} 约束');

        // 路由约束展开后必须与 validateCodeFormat 的 /^XC[A-Z0-9]{8}$/ 识别同一语言
        $routeRegex = '/^' . str_replace('/', '\/', $m[1]) . '$/';
        $samples = ['XCABCD2345', 'XC00000000', 'XCZZZZZZZZ', 'XCABCD234', 'XCABCD23456', 'xcabcd2345', 'XCabcd2345', 'RFABCD2345', 'XCABCD 234', ''];
        foreach ($samples as $sample) {
            self::assertSame(
                VoucherService::validateCodeFormat($sample),
                preg_match($routeRegex, $sample) === 1,
                "路由约束与 validateCodeFormat 对「{$sample}」判定不一致"
            );
        }
    }

    public function testValidCodesAlwaysPassValidatorAndRoute(): void
    {
        $router = $this->buildVoucherRouter();
        $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        for ($i = 0; $i < 50; $i++) {
            $code = 'XC';
            for ($j = 0; $j < 8; $j++) {
                $code .= $characters[random_int(0, strlen($characters) - 1)];
            }
            self::assertTrue(VoucherService::validateCodeFormat($code), "合法券码 {$code} 未过校验器");
            $match = $router->match($this->request('GET', '/app/voucher/' . $code));
            self::assertNotNull($match, "合法券码 {$code} 未匹配路由");
            self::assertSame('VoucherUse@use', $match['handler']);
        }
    }

    // ── 2. 保留词 / 畸形 code 404 兜底 ──

    public function testReservedWordsAndMalformedCodesDoNotMatchCodeRoute(): void
    {
        $router = $this->buildVoucherRouter();

        foreach (['use', 'anything', 'XCABCD234', 'XCABCD23456', 'xcabcd2345', 'redeem2', 'XC_ABCD234'] as $bad) {
            $match = $router->match($this->request('GET', '/app/voucher/' . $bad));
            self::assertNull($match, "「/voucher/{$bad}」不得被 {code} 路由吞掉（应 404）");
        }

        // 显式注册的兄弟路由不受 {code} 影响
        $refund = $router->match($this->request('GET', '/app/voucher/refund'));
        self::assertNotNull($refund);
        self::assertSame('VoucherRefund@request', $refund['handler']);

        $legit = $router->match($this->request('GET', '/app/voucher/XCABCD2345'));
        self::assertNotNull($legit);
        self::assertSame(['code' => 'XCABCD2345'], $legit['params']);
    }

    // ── 3. redeem 安全门 + 状态机幂等 ──

    public function testUsePageDoesNotRedeemAndKeepsPendingGate(): void
    {
        $src = (string) file_get_contents(self::APP_ROOT . '/controllers/VoucherUseController.php');

        self::assertStringNotContainsString('function submitUse', $src);
        self::assertStringNotContainsString('SubmissionService::redeemForSubject', $src);
        self::assertStringNotContainsString('/app/publish', $src);
        self::assertStringNotContainsString('findOpenidByCodeAndPhone', $src);
        self::assertStringNotContainsString('MULTIPLE_PENDING_VOUCHERS:', $src);
    }

    public function testRedeemIdempotencyIsEnforcedByStateMachine(): void
    {
        $service = (string) file_get_contents(self::APP_ROOT . '/core/modules/Submission/SubmissionService.php');

        self::assertStringContainsString('pendingBlockReason', $service, '核销前须通过稳定 reason 校验券仍为 pending（已用/退款中/过期均拒）');
        self::assertMatchesRegularExpression(
            '/transitionStatus|assertCanTransitionTo/',
            $service,
            '核销落库须走 VoucherRepository 状态机唯一写路径（PENDING→USED 单向，天然幂等）'
        );

        $page = (string) file_get_contents(self::APP_ROOT . '/controllers/VoucherUseController.php');
        self::assertStringContainsString('VoucherService::pendingBlockReason', $page, '凭证页渲染前须以稳定原因拦截非 pending 券（403 而非可提交表单）');
        self::assertStringContainsString('voucherUnavailableResponse', $page, '不可用状态必须进入状态对应恢复页');
        self::assertStringNotContainsString('function submitUse', $page);
    }

    public function testVoucherUsePageDoesNotMapSubmissionFailureOutcomes(): void
    {
        $controller = (string) file_get_contents(self::APP_ROOT . '/controllers/VoucherUseController.php');
        $service = (string) file_get_contents(self::APP_ROOT . '/core/modules/Submission/SubmissionService.php');

        self::assertStringNotContainsString('SubmissionService::failurePresentation', $controller);
        self::assertStringNotContainsString("'recovery_url' =>", $controller);
        self::assertStringNotContainsString('function failurePresentation', $service);
    }

    public function testVoucherUseRendersStatusSpecificRecoveryForUnavailableVoucher(): void
    {
        $controller = (string) file_get_contents(self::APP_ROOT . '/controllers/VoucherUseController.php');
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/voucher/entry-error.php');

        self::assertStringContainsString('VoucherService::pendingBlockReason', $controller);
        self::assertStringContainsString('voucherUnavailableResponse', $controller);
        foreach ([
            '凭证已经使用',
            '凭证正在退款',
            '凭证已经退款',
            '凭证已经过期',
        ] as $title) {
            self::assertStringContainsString($title, $controller);
        }
        self::assertStringContainsString("'entryActionUrl'", $controller);
        self::assertStringContainsString("'entryActionLabel'", $controller);
        self::assertStringContainsString('$entryActionUrl ?? \'/app/orders?status=pending_use\'', $view);
        self::assertStringContainsString('$entryActionLabel ?? \'查看待使用凭证\'', $view);
    }

    // ── 4. 券期限模型 ──

    public function testVoucherTimingModelSeparatesStoredExpiryFromPlanServiceDays(): void
    {
        $timing = VoucherService::timingForDisplay([
            'plan_type' => 'standard',
            'expire_time' => '2026-09-01 10:00:00',
        ]);

        self::assertSame('2026-09-01 10:00:00', $timing['redemption_expiry']);
        self::assertSame(3, $timing['service_days']);
    }

    public function testVoucherEntryExplainsMissingOrInvalidCodeAndPathWinsOverQuery(): void
    {
        $controller = (string) file_get_contents(self::APP_ROOT . '/controllers/VoucherUseController.php');
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/voucher/entry-error.php');

        self::assertStringContainsString("\$pathCode !== '' ? \$pathCode : \$queryCode", $controller);
        self::assertStringContainsString("pages/voucher/entry-error", $controller);
        $identityOffset = strpos($controller, '$identity = $this->getUserIdentity();');
        self::assertNotFalse($identityOffset);
        $entryBranch = substr($controller, 0, $identityOffset);
        self::assertStringContainsString("return \$this->redirect('/app/orders?status=pending_use');", $entryBranch);
        self::assertStringContainsString('return $this->entryErrorResponse(true);', $entryBranch);
        self::assertStringNotContainsString('return $this->entryErrorResponse(false);', $entryBranch);
        self::assertStringContainsString("'/app/voucher/refund?voucher_code=' . rawurlencode(\$code)", $controller);
        self::assertStringContainsString('链接里的凭证码格式不正确', $controller);
        self::assertStringContainsString('$entryActionUrl ?? \'/app/orders?status=pending_use\'', $view);
        self::assertStringContainsString('$entryActionLabel ?? \'查看待使用凭证\'', $view);
    }

    private function buildVoucherRouter(): Router
    {
        $router = new Router();
        require self::APP_ROOT . '/config/routes/voucher.php';
        return $router;
    }

    private function request(string $method, string $uri): Request
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        return new Request();
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/BuyController.php';
require_once APP_ROOT . '/tests/unit/support/checkout_window_lookup.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class BuyControllerHttpSeamTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = $_SESSION ?? [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset($_SERVER['HTTP_SEC_FETCH_DEST']);
        parent::tearDown();
    }

    public function testPostedPayRejectsMissingAgreementAndBadPhoneAndBadPlan(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '',
            'contact_phone' => '13800138000',
            'plan_type' => 'standard',
        ];
        $agreement = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(400, $this->httpStatus($agreement));
        self::assertStringContainsString('请先阅读并同意', $this->httpBody($agreement));

        $_POST['agreement_confirmed'] = ['1'];
        $arrayAgree = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(400, $this->httpStatus($arrayAgree));
        self::assertStringContainsString('请先阅读并同意', $this->httpBody($arrayAgree));

        $_POST['agreement_confirmed'] = '1';
        $_POST['contact_phone'] = 'bad';
        $phone = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(400, $this->httpStatus($phone));
        self::assertStringContainsString('手机号格式不正确', $this->httpBody($phone));

        $_POST['contact_phone'] = '13800138000';
        $_POST['plan_type'] = 'not-a-plan';
        $plan = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(400, $this->httpStatus($plan));
        self::assertStringContainsString('无效的服务套餐类型', $this->httpBody($plan));
    }

    public function testEnhancedCheckoutUsesConfiguredPriceDespitePostedAmount(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '1', 'plan_type' => 'enhanced', 'contact_phone' => '13800138000',
        ];
        $_POST['amount'] = '138';
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(302, $this->httpStatus($response));
        $location = $this->httpHeaders($response)['Location'] ?? '';
        self::assertMatchesRegularExpression('#^/app/payment/checkout\?checkout_id=[a-f0-9]{32}$#', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $entry = wxc_test_live_checkout_row((string) $query['checkout_id']);
        self::assertSame('enhanced', $entry['plan_type'] ?? null);
        self::assertSame(198.0, $entry['amount'] ?? null);
    }

    public function testPostedPayIssuesCheckoutAndRedirects(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '1',
            'contact_phone' => '13800138000',
            'plan_type' => 'standard',
            'auto_use' => '1',
            'species' => 'CAT',
            'auto_public_authorized' => '1',
        ];
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        $location = $this->httpHeaders($response)['Location'] ?? '';

        self::assertSame(302, $this->httpStatus($response));
        self::assertMatchesRegularExpression('#^/app/payment/checkout\?checkout_id=[a-f0-9]{32}$#', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $entry = wxc_test_live_checkout_row((string) ($query['checkout_id'] ?? ''));
        self::assertIsArray($entry);
        self::assertSame('1', (string) ($entry['auto_use'] ?? ''));
        self::assertSame('CAT', (string) ($entry['species'] ?? ''));
        self::assertSame('1', (string) ($entry['auto_public_authorized'] ?? ''));

        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '1',
            'contact_phone' => '13800138000',
            'plan_type' => 'standard',
        ];
        $plain = (new BuyControllerHttpDouble(new Request()))->pay([]);
        parse_str((string) parse_url($this->httpHeaders($plain)['Location'] ?? '', PHP_URL_QUERY), $plainQuery);
        $plainEntry = wxc_test_live_checkout_row((string) ($plainQuery['checkout_id'] ?? ''));
        self::assertIsArray($plainEntry);
        self::assertArrayNotHasKey('auto_use', $plainEntry);
        self::assertArrayNotHasKey('species', $plainEntry);
        self::assertArrayNotHasKey('auto_public_authorized', $plainEntry);
    }

    public function testLegacyGetPayWithoutProofRendersExpiredPage(): void
    {
        $_GET = [];
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(404, $this->httpStatus($response));
        self::assertStringContainsString('没有进行中的订单', $this->httpBody($response));
    }

    public function testLegacyGetPayWithInvalidPlanRendersExpiredPage(): void
    {
        $_GET = [
            'order_number' => '202607281234567890',
            'phone' => '13800138000',
            'plan_type' => 'nope',
            'agreement_token' => 'x',
        ];
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        self::assertSame(404, $this->httpStatus($response));
        self::assertStringContainsString('支付会话可能已过期', $this->httpBody($response));
    }

    public function testClaimStatusForbiddenJsonAndDocument(): void
    {
        $json = (new BuyControllerHttpDouble(new Request()))->claimStatus([]);
        self::assertSame(403, $this->httpStatus($json));
        self::assertFalse($this->httpJson($json)['success']);
        self::assertSame('请从原支付页面查看', $this->httpJson($json)['message'] ?? '');

        $_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
        $html = (new BuyControllerHttpDouble(new Request()))->claimStatus([]);
        self::assertSame(403, $this->httpStatus($html));
        self::assertStringContainsString('请从原支付页面进入', $this->httpBody($html));
        // L271：错误页 title 必须带 ' - 微寻宠' 后缀
        self::assertStringContainsString('<title>请从原支付页面进入 - 微寻宠</title>', $this->httpBody($html));

        // L437：Sec-Fetch-Dest 比较必须先 strtolower——'Document' 大小写混合也要走 HTML 分支
        $_SERVER['HTTP_SEC_FETCH_DEST'] = 'Document';
        $mixed = (new BuyControllerHttpDouble(new Request()))->claimStatus([]);
        self::assertSame(403, $this->httpStatus($mixed));
        self::assertStringContainsString('请从原支付页面进入', $this->httpBody($mixed));
        unset($_SERVER['HTTP_SEC_FETCH_DEST']);
    }

    public function testClaimStatusRateLimitUsesThirtyPerMinute(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->claimStatus([]);
        self::assertSame([['buy_claim_status', 30, 60]], $controller->rateLimitCalls);
    }

    public function testClaimStatusTrimsCheckoutIdBeforeLiveLookup(): void
    {
        // L380 UnwrapTrim：checkout_id 必须 trim 后查会话
        $_GET = ['checkout_id' => ' ' . str_repeat('ab', 16)];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->checkoutRow = ['order_number' => '202607281234567890'];
        $response = $controller->claimStatus([]);

        self::assertSame(str_repeat('ab', 16), $controller->liveCheckoutIdArg);
        self::assertSame(200, $this->httpStatus($response));
    }

    public function testClaimStatusWithDeadCheckoutAndRecoveryFallsBackToLegacy(): void
    {
        // L386 Identical：checkout 查不到但带 recovery_id → 走 legacy 状态查询而不是 403
        $_GET = ['checkout_id' => str_repeat('cd', 16), 'recovery_id' => str_repeat('11', 16)];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->checkoutRow = null;
        $controller->legacyClaim = ['kind' => 'pending'];

        $response = $controller->claimStatus([]);
        self::assertSame(200, $this->httpStatus($response));
        self::assertSame('pending', $this->httpJson($response)['state'] ?? '');
    }

    public function testClaimStatusTrimsCheckoutOrderNumber(): void
    {
        // L390 UnwrapTrim：checkout 行里的 order_number 必须 trim 后才过 validateOrderNumber
        $_GET = ['checkout_id' => str_repeat('ab', 16)];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->checkoutRow = ['order_number' => ' 202607281234567890 '];
        $response = $controller->claimStatus([]);

        // trim 后合法 → 走 legacy pending 200；未 trim → 403
        self::assertSame(200, $this->httpStatus($response));
        self::assertSame('pending', $this->httpJson($response)['state'] ?? '');
    }

    public function testClaimStatusManagedCheckoutIsGone(): void
    {
        $_GET = ['checkout_id' => str_repeat('ab', 16)];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->checkoutRow = ['order_number' => '202607281234567890'];
        $controller->deliveryProjection = ['kind' => 'managed'];

        $response = $controller->claimStatus([]);
        self::assertSame(410, $this->httpStatus($response));
        self::assertFalse($this->httpJson($response)['success']);
        self::assertStringContainsString('不需要领取凭证', $this->httpJson($response)['message'] ?? '');
    }

    /**
     * @dataProvider claimStatusStateProvider
     * @param array<string,string> $legacy
     */
    public function testClaimStatusLegacyStates(array $legacy, int $status, string $state): void
    {
        $_GET = ['recovery_id' => 'rec1'];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->legacyClaim = $legacy;

        $response = $controller->claimStatus([]);
        $payload = $this->httpJson($response);
        self::assertSame($status, $this->httpStatus($response));
        if ($state === 'forbidden') {
            self::assertFalse($payload['success']);
            return;
        }
        self::assertTrue($payload['success']);
        self::assertSame($state, $payload['state'] ?? '');
        if ($state === 'failed') {
            self::assertStringContainsString('recovery_id=seed1', (string) ($payload['recoveryUrl'] ?? ''));
        }
    }

    /** @return array<string,array{0:array<string,string>,1:int,2:string}> */
    public static function claimStatusStateProvider(): array
    {
        return [
            'ready' => [['kind' => 'ready'], 200, 'ready'],
            'failed' => [['kind' => 'failed', 'recovery_id' => 'seed1'], 200, 'failed'],
            'pending' => [['kind' => 'pending'], 200, 'pending'],
            'unknown' => [['kind' => 'nope'], 403, 'forbidden'],
        ];
    }

    public function testClaimStatusRejectsUnprovenCheckoutOrder(): void
    {
        $_GET = ['checkout_id' => str_repeat('ab', 16)];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->checkoutRow = ['order_number' => '202607281234567890'];
        $controller->proofOk = false;

        $response = $controller->claimStatus([]);
        self::assertSame(403, $this->httpStatus($response));
        self::assertFalse($this->httpJson($response)['success']);
    }

    public function testClaimTokenManagedAndMissingProof(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'checkout_id' => str_repeat('ab', 16),
            'voucher_code' => 'XC12345678',
        ];
        $missing = new BuyControllerHttpDouble(new Request());
        $missing->checkoutRow = null;
        $missingJson = $missing->claimToken([]);
        self::assertSame(403, $this->httpStatus($missingJson));
        self::assertFalse($this->httpJson($missingJson)['success']);

        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $managed = new BuyControllerHttpDouble(new Request());
        $managed->checkoutRow = ['order_number' => '202607281234567890'];
        $managed->deliveryProjection = ['kind' => 'managed'];
        $managedJson = $managed->claimToken([]);
        self::assertSame(410, $this->httpStatus($managedJson));
        self::assertFalse($this->httpJson($managedJson)['success']);

        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $claim = new BuyControllerHttpDouble(new Request());
        $claim->checkoutRow = ['order_number' => '202607281234567890'];
        $claim->deliveryProjection = ['kind' => 'unmanaged'];
        $claim->claimIssue = ['kind' => 'claim', 'claim_url' => '/app/claim/x'];
        $ok = $claim->claimToken([]);
        self::assertSame(200, $this->httpStatus($ok));
        self::assertTrue($this->httpJson($ok)['success']);
        self::assertSame('/app/claim/x', $this->httpJson($ok)['claimUrl'] ?? '');

        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $denied = new BuyControllerHttpDouble(new Request());
        $denied->checkoutRow = ['order_number' => '202607281234567890'];
        $denied->claimIssue = ['kind' => 'deny', 'message' => '不可领取', 'status' => 422];
        $fail = $denied->claimToken([]);
        self::assertSame(422, $this->httpStatus($fail));
        self::assertFalse($this->httpJson($fail)['success']);
        self::assertSame('不可领取', $this->httpJson($fail)['message'] ?? '');
    }

    public function testPaymentRecoveryRendersProcessingAndReviewAndRejectsUnknown(): void
    {
        $_GET = ['recovery_id' => 'abc'];
        $processing = new BuyControllerHttpDouble(new Request());
        $processing->legacyRecovery = ['kind' => 'processing'];
        $processingHtml = $processing->paymentRecovery([]);
        self::assertSame(200, $this->httpStatus($processingHtml));
        self::assertStringContainsString('订单仍在处理中', $this->httpBody($processingHtml));
        self::assertStringContainsString('noindex,nofollow', $this->httpBody($processingHtml));

        $review = new BuyControllerHttpDouble(new Request());
        $review->legacyRecovery = ['kind' => 'needs_manual_review', 'order_number' => '202607281234567890'];
        $reviewHtml = $review->paymentRecovery([]);
        self::assertStringContainsString('订单需要人工核验', $this->httpBody($reviewHtml));
        self::assertStringContainsString('noindex,nofollow', $this->httpBody($reviewHtml));

        $_GET = ['recovery_id' => 'abc'];
        $unknown = new BuyControllerHttpDouble(new Request());
        $unknown->legacyRecovery = ['kind' => 'gone'];
        $unknownResponse = $unknown->paymentRecovery([]);
        self::assertSame(403, $this->httpStatus($unknownResponse));
        $unknownBody = $this->httpBody($unknownResponse);
        self::assertStringNotContainsString('href="/app/orders"', $unknownBody, '匿名恢复页不得指向需要登录的订单列表');

        $_SESSION['OPENID'] = 'oWX_TEST_RECOVERY';
        $loggedInBody = $this->httpBody((new BuyControllerHttpDouble(new Request()))->paymentRecovery([]));
        self::assertStringContainsString('href="/app/orders"', $loggedInBody, '已登录恢复页须给出订单列表第二入口');
        self::assertStringContainsString('查看我的订单', $loggedInBody);
        unset($_SESSION['OPENID']);
    }

    public function testSuccessPageManagedAwaitingClaimIsBlocked(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successResolved = [
            'checkout' => ['order_number' => '202607281234567890'],
            'managed_claim' => true,
            'order_number' => '202607281234567890',
            'error' => null,
        ];
        $controller->deliveryProjection = ['kind' => 'managed', 'status' => PetMaterialDelivery::AWAITING_PAYMENT];
        $html = $this->httpBody($controller->successPage([]));
        self::assertStringContainsString('正在确认付款结果', $html);
        self::assertStringContainsString('请稍后从支付页面返回', $html);
    }

    public function testSuccessPageManagedDeliveryRendersCopy(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successResolved = [
            'checkout' => ['order_number' => '202607281234567890'],
            'managed_claim' => false,
            'order_number' => '202607281234567890',
            'error' => null,
        ];
        $controller->deliveryProjection = ['kind' => 'managed', 'status' => PetMaterialDelivery::GENERATING];
        $html = $this->httpBody($controller->successPage([]));
        self::assertStringContainsString('付款成功', $html);
        self::assertStringContainsString('寻宠素材正在生成', $html);
        self::assertStringContainsString('noindex,nofollow', $html);
    }

    public function testSuccessPageManagedAwaitingWithoutClaimStillShowsCopy(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successResolved = [
            'checkout' => ['order_number' => '202607281234567890'],
            'managed_claim' => false,
            'order_number' => '202607281234567890',
            'error' => null,
        ];
        $controller->deliveryProjection = ['kind' => 'managed', 'status' => PetMaterialDelivery::AWAITING_PAYMENT];
        $response = $controller->successPage([]);
        $html = $this->httpBody($response);
        self::assertSame(200, $this->httpStatus($response));
        self::assertStringContainsString('正在确认付款结果', $html);
        self::assertStringContainsString('请勿重复付款', $html);
        self::assertStringNotContainsString('请稍后从支付页面返回查看付款结果', $html);
    }

    public function testSuccessPageProcessingWithoutCheckoutIsForbidden(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->paymentKind = ['kind' => 'processing', 'order_number' => '202607281234567890'];
        $html = $this->httpBody($controller->successPage([]));
        self::assertStringContainsString('请从原支付页面进入', $html);
    }

    public function testSuccessPageProcessingWithCheckoutRendersPollPage(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successResolved = [
            'checkout' => ['order_number' => '202607281234567890'],
            'managed_claim' => false,
            'order_number' => '202607281234567890',
            'error' => null,
        ];
        $controller->paymentKind = ['kind' => 'processing', 'order_number' => '202607281234567890'];
        $html = $this->httpBody($controller->successPage([]));
        self::assertStringContainsString('凭证正在生成', $html);
        self::assertStringContainsString('data-poll-endpoint="/app/buy/claim-status"', $html);
        self::assertStringContainsString('noindex,nofollow', $html);
        self::assertStringNotContainsString('/app/buy/claim-token', $html);
        self::assertStringNotContainsString('正在准备微信绑定', $html);
    }

    public function testSuccessPageAnonymousAndRedirectAndUnknown(): void
    {
        $anonymous = new BuyControllerHttpDouble(new Request());
        $anonymous->paymentKind = [
            'kind' => 'anonymous',
            'voucher' => [
                'voucher_code' => 'XC12345678',
                'out_trade_no' => '202607281234567890',
                'price' => 9.9,
                'plan_type' => 'standard',
            ],
            'claim_token' => 'tok',
            'can_request_claim_token' => false,
        ];
        $anonHtml = $this->httpBody($anonymous->successPage([]));
        self::assertStringContainsString('付款成功', $anonHtml);
        self::assertStringContainsString('打开微信完成绑定', $anonHtml);
        self::assertStringContainsString('noindex,nofollow', $anonHtml);

        $pendingToken = new BuyControllerHttpDouble(new Request());
        $pendingToken->paymentKind = [
            'kind' => 'anonymous',
            'voucher' => [
                'voucher_code' => 'XC12345678',
                'out_trade_no' => '202607281234567890',
                'price' => 9.9,
                'plan_type' => 'standard',
            ],
            'claim_token' => '',
            'can_request_claim_token' => true,
        ];
        self::assertStringContainsString('正在准备绑定', $this->httpBody($pendingToken->successPage([])));

        $redirect = new BuyControllerHttpDouble(new Request());
        $redirect->paymentKind = ['kind' => 'redirect', 'location' => '/app/orders'];
        $redirected = $redirect->successPage([]);
        self::assertSame(302, $this->httpStatus($redirected));
        self::assertSame('/app/orders', $this->httpHeaders($redirected)['Location'] ?? '');

        $unknown = new BuyControllerHttpDouble(new Request());
        $unknown->paymentKind = ['kind' => 'nope', 'title' => '无法确认', 'description' => '回首页'];
        $denied = $unknown->successPage([]);
        self::assertSame(403, $this->httpStatus($denied));
        self::assertStringContainsString('无法确认', $this->httpBody($denied));
    }

    public function testSuccessPageDeniedReturnWritesAuditLog(): void
    {
        // L228-231：未知回跳必须落审计：'[BuyController::successPage] 支付回跳被拒绝:
        // order=<脱敏>, reason=<原因>' —— MethodCallRemoval/ConcatOperandRemoval 都会断链。
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successResolved = [
            'checkout' => ['order_number' => '202607281234567890'],
            'managed_claim' => false,
            'order_number' => '202607281234567890',
            'error' => null,
        ];
        $controller->paymentKind = [
            'kind' => 'nope',
            'reason' => 'audit_reason',
            'title' => '无法确认',
            'description' => '回首页',
        ];

        $logDir = APP_ROOT . '/tmp/buy_success_audit_' . bin2hex(random_bytes(4));
        @mkdir($logDir, 0777, true);
        Logger::setLogDir($logDir);
        try {
            $response = $controller->successPage([]);
            $log = (string) @file_get_contents($logDir . '/payment.log');
        } finally {
            Logger::reset();
            foreach (glob($logDir . '/*.log') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($logDir);
        }

        self::assertSame(403, $this->httpStatus($response));
        self::assertStringContainsString('[BuyController::successPage] 支付回跳被拒绝', $log);
        self::assertStringContainsString('order=202607***', $log);
        self::assertStringContainsString('reason=audit_reason', $log);
    }

    public function testSuccessPageCheckoutErrorStopsBeforeDelivery(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successError = true;
        $response = $controller->successPage([]);
        self::assertSame(403, $this->httpStatus($response));
        self::assertStringContainsString('本次支付页面已失效', $this->httpBody($response));
    }

    public function testResolveSuccessCheckoutHandlesEmptyInvalidAndMissingSession(): void
    {
        $controller = new BuyController(new Request());
        $method = wxc_test_accessible(new ReflectionMethod(BuyController::class, 'resolveSuccessCheckout'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $empty = $method->invoke($controller, '', '202607281234567890');
        self::assertNull($empty['checkout']);
        self::assertNull($empty['error']);
        self::assertSame('202607281234567890', $empty['order_number']);
        self::assertFalse($empty['managed_claim']);

        $invalid = $method->invoke($controller, 'not-a-checkout-id', '202607281234567890');
        self::assertNull($invalid['checkout']);
        self::assertFalse($invalid['managed_claim']);
        self::assertInstanceOf(Response::class, $invalid['error']);
        self::assertSame(403, $this->httpStatus($invalid['error']));

        $missing = $method->invoke($controller, str_repeat('ab', 16), '202607281234567890');
        self::assertNull($missing['checkout']);
        self::assertFalse($missing['managed_claim']);
        self::assertInstanceOf(Response::class, $missing['error']);
        self::assertStringContainsString('本次支付页面已失效', $this->httpBody($missing['error']));

        $liveId = CheckoutGuard::issueCheckout('202607281234567890', '13800138000', 9.9, 'standard', []);
        $live = $method->invoke($controller, $liveId, '202607281234567890');
        self::assertIsArray($live['checkout']);
        self::assertFalse($live['managed_claim']);
        self::assertNull($live['error']);
        self::assertSame('202607281234567890', $live['order_number']);
    }

    /**
     * @dataProvider deliveryCopyProvider
     */
    public function testManagedDeliverySuccessCopy(string $status, string $headline, string $needle, bool $refunded): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->claimRecoveryId = str_repeat('ef', 16);
        $response = $controller->showDeliverySuccess($status, str_repeat('ab', 16));
        $html = $this->httpBody($response);

        self::assertSame(200, $this->httpStatus($response));
        self::assertStringContainsString($headline, $html);
        self::assertStringContainsString($needle, $html);
        // L297/L298：pageTitle 必须是 "{headline} - 微寻宠"
        self::assertStringContainsString('<title>' . $headline . ' - 微寻宠</title>', $html);
        if ($refunded) {
            self::assertStringContainsString('返回首页', $html);
            self::assertStringNotContainsString('claim_recovery=', $html);
        } elseif ($status === PetMaterialDelivery::AWAITING_PAYMENT) {
            self::assertStringNotContainsString('claim_recovery=', $html);
            self::assertStringContainsString('/app/buy/success?', $html);
            self::assertStringNotContainsString('/app/orders', $html);
        } else {
            self::assertStringContainsString('/app/user/materials?claim_recovery=' . str_repeat('ef', 16), $html);
        }
        if ($status === PetMaterialDelivery::READY_PRIVATE) {
            self::assertStringNotContainsString('请在微信里的「我的」查看订单', $html);
        }
        if ($status === PetMaterialDelivery::PUBLIC) {
            self::assertStringNotContainsString('未公开', $html);
        }
    }

    /** @return array<string,array{0:string,1:string,2:string,3:bool}> */
    public static function deliveryCopyProvider(): array
    {
        return [
            'awaiting' => [PetMaterialDelivery::AWAITING_PAYMENT, '正在确认付款结果', '请勿重复付款', false],
            'generating' => [PetMaterialDelivery::GENERATING, '付款成功', '寻宠素材正在生成', false],
            'refunded' => [PetMaterialDelivery::REFUNDED, '退款已完成', '寻宠素材访问已关闭', true],
            'ready' => [PetMaterialDelivery::READY_PRIVATE, '付款成功', '素材已生成但未公开', false],
            'public' => [PetMaterialDelivery::PUBLIC, '付款成功', '请在微信里的「我的」查看订单', false],
            'failed' => [PetMaterialDelivery::GENERATION_FAILED, '付款成功', '催促加急', false],
            'recovered' => [PetMaterialDelivery::RECOVERED, '付款成功', '寻宠已找回', false],
            'closed' => [PetMaterialDelivery::CLOSED, '付款成功', '素材交付已关闭', false],
            'hidden' => [PetMaterialDelivery::CONTACT_HIDDEN, '付款成功', '公开联系人已隐藏', false],
            'expired' => [PetMaterialDelivery::EXPIRED, '付款成功', '公开联系人已隐藏', false],
        ];
    }

    public function testManagedDeliverySuccessIgnoresBrokenClaimRecovery(): void
    {
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->throwOnClaimRecovery = true;
        $html = $this->httpBody($controller->showDeliverySuccess(PetMaterialDelivery::GENERATING, str_repeat('ab', 16)));
        self::assertStringContainsString('付款成功', $html);
        self::assertStringContainsString('/app/order?n=202607281234567890', $html);
        self::assertStringNotContainsString('claim_recovery=', $html);
    }

    public function testPostedPayNormalizesAutoUseAndSpecies(): void
    {
        // L61/L63：auto_use 必须 strtolower+trim、species 必须 strtoupper+trim
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '1',
            'contact_phone' => '13800138000',
            'plan_type' => 'standard',
            'auto_use' => ' TRUE ',
            'species' => ' cat ',
            'auto_public_authorized' => ' TRUE ',
        ];
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        $location = (string) ($this->httpHeaders($response)['Location'] ?? '');

        self::assertSame(302, $this->httpStatus($response));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $entry = wxc_test_live_checkout_row((string) ($query['checkout_id'] ?? ''));
        self::assertIsArray($entry);
        self::assertSame('1', (string) ($entry['auto_use'] ?? ''));
        self::assertSame('CAT', (string) ($entry['species'] ?? ''));
        self::assertSame('1', (string) ($entry['auto_public_authorized'] ?? ''), 'auto_public_authorized=TRUE 须同样视为已授权');
    }

    public function testPostedPayCheckoutEntryCarriesPlanAmount(): void
    {
        // L43 Coalesce：checkout entry.amount 必须等于套餐价（138.0），
        // 0 ?? $plan['price'] 会把金额清零——资金路径必须留证。
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '1',
            'contact_phone' => '13800138000',
            'plan_type' => 'standard',
        ];
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        $location = (string) ($this->httpHeaders($response)['Location'] ?? '');

        self::assertSame(302, $this->httpStatus($response));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $entry = wxc_test_live_checkout_row((string) ($query['checkout_id'] ?? ''));
        self::assertIsArray($entry);
        self::assertSame(138.0, $entry['amount'] ?? null);
    }

    public function testPostedPayClearsUnusableBoundOrderNumber(): void
    {
        // L53 NotIdentical：bound 订单不可复用时必须清掉 restore 绑定，
        // mutant（=== ''）会跳过清理，把死订单号留在 session。
        require_once APP_ROOT . '/core/modules/HomePrefill/HomePrefillService.php';
        $_SESSION['OPENID'] = 'oUser';
        HomePrefillService::restoreThisOrder(
            ['pet_name' => 'Mochi', 'lost_location' => '南门', 'contact_phone' => '13800138000'],
            '202607281234567890'
        );
        self::assertSame('202607281234567890', HomePrefillService::restoreOrderNumber());

        // DB 查不到该 bound 订单 → 不可复用 → 生成新单 + 清绑定
        // #412 契约更新：旧绑定清除后重绑到新立订单号，
        // 使本次提交之后的回退复投仍走同一订单号（幂等）。
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false ? ['username' => '管'] : null;
        });
        $dbProp = wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'));
        $authProp = wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'));
        $prevDb = $dbProp->getValue();
        $prevAuth = $authProp->getValue();
        $dbProp->setValue(null, $fake);
        $authProp->setValue(null, $fake);
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'contact_phone' => '13800138000',
                'plan_type' => 'standard',
            ];
            $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
            self::assertSame(302, $this->httpStatus($response));
            $bound = HomePrefillService::restoreOrderNumber();
            self::assertNotSame('', $bound);
            self::assertNotSame('202607281234567890', $bound);
        } finally {
            $dbProp->setValue(null, $prevDb);
            $authProp->setValue(null, $prevAuth);
            unset($_SESSION['OPENID']);
        }
    }

    /**
     * #412 超驰安全序 + #410 匿名守卫的源码契约：
     * in-flight 检查必须先于复用/超驰（否则会把 provider 已接手的单取消掉）；
     * 待支付行只能在已认证 openid 下立单（openid='' 写孤儿行无法被「我的订单」找到）。
     */
    public function testPostedPayGuardsRunInFlightBeforeSupersedeAndBoundToOpenid(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php');

        $inFlightPos = strpos($source, 'paymentInFlight($boundOrderNumber)');
        $reusePos = strpos($source, 'reusablePendingPayOrderNumber(');
        $supersedePos = strpos($source, 'supersedePendingPayOrder(');
        $createPos = strpos($source, 'createPendingPayOrder(');

        self::assertIsInt($inFlightPos, '复投前必须检查 provider 在途支付');
        self::assertIsInt($reusePos, '必须尝试复用绑定订单');
        self::assertIsInt($supersedePos, '不可复用时必须超驰取消旧单');
        self::assertIsInt($createPos, '必须立待支付订单行');
        self::assertLessThan($reusePos, $inFlightPos, '在途检查必须先于复用判定');
        self::assertLessThan($supersedePos, $reusePos, '复用必须先于超驰取消');
        self::assertLessThan($createPos, $supersedePos, '超驰必须先于立单');

        // 立单必须限定 openid !== ''（匿名购买不落订单行）。
        $openidGuardPos = strpos($source, "if (\$openid !== '' && \$orderNumber !== \$boundOrderNumber) {", $supersedePos);
        self::assertIsInt($openidGuardPos, '待支付行立单必须由 openid 守卫');
        self::assertLessThan($createPos, $openidGuardPos, 'openid 守卫必须包住立单调用');
    }

    public function testLegacyGetPayTrimsParamsAndStoresExtras(): void
    {
        // L105/107/108 UnwrapTrim + L131/132/133 Coalesce：GET 参数须 trim，
        // extras 缺省 '' 语义必须保留（'' ?? v → '' 会吞掉合法值）。
        $order = '202607281234567890';
        $phone = '13800138000';
        $amount = (float) (ConfigLoader::getPlans('standard')['price'] ?? 0);
        $token = CheckoutGuard::issue($order, $phone, $amount);

        $_GET = [
            'order_number' => ' ' . $order . ' ',
            'phone' => ' ' . $phone . ' ',
            'plan_type' => 'standard',
            'agreement_token' => ' ' . $token . ' ',
            'method' => 'alipay',
            'auto_use' => '1',
            'auto_public_authorized' => '1',
            'species' => 'CAT',
        ];
        $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        $location = (string) ($this->httpHeaders($response)['Location'] ?? '');

        self::assertSame(302, $this->httpStatus($response), 'trim 后的合法 legacy 参数必须放行');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $entry = wxc_test_live_checkout_row((string) ($query['checkout_id'] ?? ''));
        self::assertIsArray($entry);
        self::assertSame($order, (string) ($entry['order_number'] ?? ''));
        self::assertSame('alipay', (string) ($entry['method'] ?? ''));
        self::assertSame('1', (string) ($entry['auto_use'] ?? ''));
        self::assertSame('1', (string) ($entry['auto_public_authorized'] ?? ''));
        self::assertSame('CAT', (string) ($entry['species'] ?? ''));
    }

    public function testLegacyGetPayCastsScalarParamsWhenArrays(): void
    {
        // L105-108 CastString：query() 整数组是未过滤的原始 $_GET，
        // 数组参数必须先 (string) 转 'Array' 再被校验拒绝 → 404 过期页；
        // 去掉 cast 会把 null/array 送进 string 类型参数 → TypeError/500。
        $order = '202607281234567890';
        $phone = '13800138000';
        $amount = (float) (ConfigLoader::getPlans('standard')['price'] ?? 0);
        $token = CheckoutGuard::issue($order, $phone, $amount);
        $base = [
            'order_number' => $order,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
        ];

        foreach (['order_number', 'plan_type', 'phone', 'agreement_token'] as $key) {
            $_GET = $base;
            $_GET[$key] = ['x'];
            // 生产环境 (string)['x'] 只产生 warning 得 'Array'；PHPUnit 会把 warning
            // 转成异常，所以测试里临时吞掉 E_WARNING 观察真实行为分支。
            set_error_handler(static function (): bool {
                return true;
            });
            try {
                $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
            } finally {
                restore_error_handler();
            }
            self::assertSame(404, $this->httpStatus($response), "{$key}=array 必须走 404 过期页而不是 TypeError");
            self::assertStringContainsString('没有进行中的订单', $this->httpBody($response));
        }
    }

    public function testLegacyGetPayCastsExtrasToString(): void
    {
        // L130-133 CastString：extras 数组值必须落成字符串 'Array' 进 session，
        // 去掉 cast 会把原数组写进 checkout entry。
        $order = '202607281234567890';
        $phone = '13800138000';
        $amount = (float) (ConfigLoader::getPlans('standard')['price'] ?? 0);
        $token = CheckoutGuard::issue($order, $phone, $amount);
        $_GET = [
            'order_number' => $order,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'method' => ['alipay'],
            'auto_use' => ['1'],
            'auto_public_authorized' => ['1'],
            'species' => ['CAT'],
        ];
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $response = (new BuyControllerHttpDouble(new Request()))->pay([]);
        } finally {
            restore_error_handler();
        }
        self::assertSame(302, $this->httpStatus($response));
        $location = (string) ($this->httpHeaders($response)['Location'] ?? '');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $entry = wxc_test_live_checkout_row((string) ($query['checkout_id'] ?? ''));
        self::assertIsArray($entry);
        foreach (['method', 'auto_use', 'auto_public_authorized', 'species'] as $key) {
            self::assertSame('Array', $entry[$key] ?? null, "{$key} 必须被 (string) 归一成 'Array'");
        }
    }

    public function testClaimTokenRateLimitAndForbiddenStatus(): void
    {
        // L452：限流窗口 (20,60)；L468：死 checkout → 403 而不是其它码
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'checkout_id' => str_repeat('ab', 16),
        ];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->checkoutRow = null;
        $response = $controller->claimToken([]);

        self::assertSame(403, $this->httpStatus($response));
        self::assertSame('请从原支付页面查看', $this->httpJson($response)['message'] ?? '');
        self::assertSame([['buy_claim_token', 20, 60]], $controller->rateLimitCalls);

        // L468：proof 校验失败也必须是 403（不是 404 等其它码）
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'order_number' => '202607281234567890',
        ];
        $noProof = new BuyControllerHttpDouble(new Request());
        $noProof->proofOk = false;
        $denied = $noProof->claimToken([]);
        self::assertSame(403, $this->httpStatus($denied));
        self::assertSame('请从原支付页面查看', $this->httpJson($denied)['message'] ?? '');
    }

    public function testClaimTokenTrimsPostedOrderNumberBeforeProofCheck(): void
    {
        // L457 UnwrapTrim：无 checkout_id 时 order_number 必须 trim 后进 proof 校验
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'checkout_id' => '',
            'order_number' => ' 202607281234567890 ',
            'voucher_code' => 'XC12345678',
        ];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->proofOk = true;
        $controller->deliveryProjection = ['kind' => 'unmanaged'];
        $controller->claimIssue = ['kind' => 'deny', 'message' => '不可领取', 'status' => 422];

        $response = $controller->claimToken([]);
        // trim 后通过 proof → 走到 issueClaim → deny 422；未 trim → 403
        self::assertSame(422, $this->httpStatus($response));
        self::assertSame('不可领取', $this->httpJson($response)['message'] ?? '');
    }

    public function testSuccessPageTrimsOrderNumberBeforeResolve(): void
    {
        // L166 UnwrapTrim：query 的 order_number 必须 trim 后传给 resolveSuccessCheckout
        $_GET = ['order_number' => ' 202607281234567890 '];
        $controller = new BuyControllerHttpDouble(new Request());
        $controller->successResolved = [
            'checkout' => ['order_number' => '202607281234567890'],
            'managed_claim' => false,
            'order_number' => '202607281234567890',
            'error' => null,
        ];
        $controller->paymentKind = ['kind' => 'redirect', 'location' => '/app/order?n=202607281234567890'];
        $response = $controller->successPage([]);

        self::assertSame('202607281234567890', $controller->resolvedOrderNumber);
        self::assertSame(302, $this->httpStatus($response));
    }

    public function testResolveSuccessCheckoutDetectsManagedClaimProof(): void
    {
        // L546 InstanceOf_：liveSessionRow 失效但 openForClaim 仍有 proof 时
        // 必须识别为 managed_claim=true，否则成功页会误判成 recovery error。
        $order = '202607281234567890';
        $checkoutId = CheckoutGuard::issueCheckout($order, '13800138000', 138.0, 'standard', []);
        self::assertNotSame('', $checkoutId);

        // 模拟 restart 过的会话行：liveSessionRow 返回 null，openForClaim 仍有效
        $_SESSION['wxc_checkout_entries'][$checkoutId]['restarted_checkout_id'] = str_repeat('ee', 16);

        $controller = new BuyController(new Request());
        $method = wxc_test_accessible(new ReflectionMethod(BuyController::class, 'resolveSuccessCheckout'));
        $resolved = $method->invoke($controller, $checkoutId, $order);

        self::assertIsArray($resolved);
        self::assertTrue((bool) $resolved['managed_claim'], 'claim-only checkout 必须标记 managed_claim');
        self::assertNull($resolved['error']);
        self::assertSame($order, $resolved['order_number']);
    }

    public function testPetMaterialClaimSeamIsProtectedAndNewsService(): void
    {
        // L586 ProtectedVisibility / L588 NewObject：seam 必须 protected 且真的
        // `return new PetMaterialClaim()`。注入 secret + fake DB 让构造函数成功，
        // NewObject mutant（去掉 return）会返回 null → assertInstanceOf 失败。
        $method = new ReflectionMethod(BuyController::class, 'petMaterialClaim');
        self::assertTrue($method->isProtected(), 'petMaterialClaim 必须是 protected 以供测试 double 覆盖');

        EnvConfig::override('PET_MATERIAL_CLAIM_SECRET', 'test-secret');
        $dbProp = wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'));
        $prevDb = $dbProp->getValue();
        $dbProp->setValue(null, new RecordingFakeDatabase(null));
        try {
            $instance = wxc_test_accessible($method)->invoke(new BuyController(new Request()));
            self::assertInstanceOf(PetMaterialClaim::class, $instance);
        } finally {
            $dbProp->setValue(null, $prevDb);
            EnvConfig::resetForTesting();
        }
    }

    public function testCsrfGuardDiesWithJsonErrorOnPayAndClaimToken(): void
    {
        // L18/L451 MethodCallRemoval + L451 TrueValue：pay() 与 claimToken() 的
        // verifyOrDie 必须在无效 token 时以 CSRF_INVALID JSON 终止进程。
        // verifyOrDie 内部 exit，只能子进程取证。
        $script = tempnam(sys_get_temp_dir(), 'buy_csrf_');
        self::assertIsString($script);

        $code = <<<'PHP'
<?php
$root = __APP_ROOT__;
require $root . '/tests/bootstrap.php';
require_once $root . '/controllers/BuyController.php';

$_GET = [];
$_POST = ['csrf_token' => 'forged-token'];
$_SESSION = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/app/buy';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
$_SERVER['HTTPS'] = 'off';

session_id('buycsrf' . bin2hex(random_bytes(4)));
session_start();
$_SESSION = [];

$method = $argv[1] ?? 'pay';
$response = (new BuyController(new Request()))->{$method}([]);
// verifyOrDie 存活时到不了这里（已 exit）
echo 'RESPONSE_REACHED:' . get_class($response);
PHP;
        $code = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), $code);
        file_put_contents($script, $code);

        foreach (['pay', 'claimToken'] as $method) {
            $output = [];
            $exitCode = 0;
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($method) . ' 2>&1', $output, $exitCode);
            $raw = implode("\n", $output);
            self::assertStringContainsString(
                'CSRF_INVALID',
                $raw,
                "{$method} 伪造 CSRF token 必须以 CSRF_INVALID JSON 终止，实际输出：{$raw}"
            );
            self::assertStringNotContainsString('RESPONSE_REACHED', $raw);
        }
        @unlink($script);
    }

    private function httpStatus(Response $response): int
    {
        return (int) (wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode')))->getValue($response);
    }

    private function httpBody(Response $response): string
    {
        return (string) (wxc_test_accessible(new ReflectionProperty(Response::class, 'content')))->getValue($response);
    }

    /** @return array<string,string> */
    private function httpHeaders(Response $response): array
    {
        return (array) (wxc_test_accessible(new ReflectionProperty(Response::class, 'headers')))->getValue($response);
    }

    /** @return array<string,mixed> */
    private function httpJson(Response $response): array
    {
        $decoded = json_decode($this->httpBody($response), true);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

final class BuyControllerHttpDouble extends BuyController
{
    /** @var array<string,mixed>|null */
    public $checkoutRow = null;
    /** @var array<string,mixed> */
    public array $deliveryProjection = ['kind' => 'unmanaged'];
    /** @var array<string,mixed> */
    public array $legacyClaim = ['kind' => 'pending'];
    /** @var array<string,mixed> */
    public array $legacyRecovery = ['kind' => 'gone'];
    /** @var array<string,mixed> */
    public array $claimIssue = ['kind' => 'deny', 'message' => '不可领取', 'status' => 422];
    /** @var array<string,mixed> */
    public array $paymentKind = ['kind' => 'processing', 'order_number' => '202607281234567890'];
    /** @var array<string,mixed> */
    public array $successResolved = [
        'checkout' => null,
        'managed_claim' => false,
        'order_number' => '',
        'error' => null,
    ];
    public bool $successError = false;
    public bool $proofOk = true;
    public string $claimRecoveryId = '';
    public bool $throwOnClaimRecovery = false;
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];
    /** @var string|null 记录 liveCheckoutRow 收到的原始 checkout_id 实参 */
    public $liveCheckoutIdArg = null;
    /** @var string|null 记录 resolveSuccessCheckout 收到的 orderNumber 实参 */
    public $resolvedOrderNumber = null;

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return null;
    }

    protected function resolveSuccessCheckout(string $checkoutId, string $orderNumber): array
    {
        $this->resolvedOrderNumber = $orderNumber;
        unset($checkoutId);
        if ($this->successError) {
            return [
                'checkout' => null,
                'managed_claim' => false,
                'order_number' => $orderNumber,
                'error' => $this->paymentRecoveryError(
                    '请从原支付页面进入',
                    '本次支付页面已失效，请返回首页重新进入。'
                ),
            ];
        }
        $resolved = $this->successResolved;
        $resolved['error'] = $resolved['error'] ?? null;
        if ($resolved['order_number'] === '') {
            $resolved['order_number'] = $orderNumber;
        }
        return $resolved;
    }

    protected function liveCheckoutRow(string $checkoutId): ?array
    {
        $this->liveCheckoutIdArg = $checkoutId;
        return $this->checkoutRow;
    }

    protected function canRenderProcessingSuccess(string $orderNumber): bool
    {
        return $this->proofOk && InputFilter::validateOrderNumber($orderNumber);
    }

    protected function petMaterialDelivery()
    {
        return new BuyControllerDeliveryStub($this->deliveryProjection);
    }

    protected function paymentReturn()
    {
        return new BuyControllerPaymentReturnStub($this->legacyClaim, $this->legacyRecovery, $this->claimIssue, $this->paymentKind);
    }

    protected function petMaterialClaim()
    {
        $throw = $this->throwOnClaimRecovery;
        $recovery = $this->claimRecoveryId;
        return new class ($throw, $recovery) {
            /** @var bool */
            private $throwOn;
            /** @var string */
            private $recovery;

            public function __construct(bool $throwOn, string $recovery)
            {
                $this->throwOn = $throwOn;
                $this->recovery = $recovery;
            }

            public function issueRecoveryFromCheckout(string $checkoutId): string
            {
                unset($checkoutId);
                if ($this->throwOn) {
                    throw new RuntimeException('claim secret missing');
                }
                return $this->recovery;
            }
        };
    }

    public function showDeliverySuccess(string $status, string $checkoutId): Response
    {
        return $this->renderPetMaterialDeliverySuccess($status, $checkoutId, '202607281234567890');
    }
}

final class BuyControllerDeliveryStub
{
    /** @var array<string,mixed> */
    private $projection;

    /** @param array<string,mixed> $projection */
    public function __construct(array $projection)
    {
        $this->projection = $projection;
    }

    /** @return array<string,mixed> */
    public function loadPaymentReturnProjection(string $orderNumber): array
    {
        unset($orderNumber);
        return $this->projection;
    }
}

final class BuyControllerPaymentReturnStub
{
    /** @var array<string,mixed> */
    private $legacyClaim;
    /** @var array<string,mixed> */
    private $legacyRecovery;
    /** @var array<string,mixed> */
    private $claimIssue;
    /** @var array<string,mixed> */
    private $paymentKind;

    public function __construct(
        array $legacyClaim,
        array $legacyRecovery,
        array $claimIssue,
        array $paymentKind = ['kind' => 'unknown']
    ) {
        $this->legacyClaim = $legacyClaim;
        $this->legacyRecovery = $legacyRecovery;
        $this->claimIssue = $claimIssue;
        $this->paymentKind = $paymentKind;
    }

    /** @return array<string,mixed> */
    public function resolve(string $voucherCode, string $orderNumber, string $sessionOpenid): array
    {
        unset($voucherCode, $orderNumber, $sessionOpenid);
        return $this->paymentKind;
    }

    /** @return array<string,mixed> */
    public function legacyClaimStatus(string $checkoutId, string $recoveryId): array
    {
        unset($checkoutId, $recoveryId);
        return $this->legacyClaim;
    }

    /** @return array<string,mixed> */
    public function legacyRecovery(string $recoveryId): array
    {
        unset($recoveryId);
        return $this->legacyRecovery;
    }

    /** @return array<string,mixed> */
    public function issueClaim(string $voucherCode, string $orderNumber): array
    {
        unset($voucherCode, $orderNumber);
        return $this->claimIssue;
    }

    public function issueLegacyFailureRecoverySeed(string $checkoutId): string
    {
        unset($checkoutId);
        return '';
    }
}

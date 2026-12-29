<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once APP_ROOT . '/controllers/PaymentCheckoutController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class CheckoutHandoffTest extends TestCase
{
    /** @var mixed */
    private $previousDatabaseInstance = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->setDatabaseInstance(new RecordingFakeDatabase());
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetectorCache();
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->resetEnvDetectorCache();
        parent::tearDown();
    }

    public function testSafeCheckoutWithoutOrderReturnsBuyRedirectOutcome(): void
    {
        $result = (new CheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame('/app/buy', $result->location);
        self::assertSame(302, $result->status);
    }

    public function testExplicitInvalidCheckoutIdReturnsRecoveryErrorWithoutRedirect(): void
    {
        $this->replaceGet(['checkout_id' => 'bogus']);

        $result = (new CheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(400, $result->status);
        self::assertSame('支付会话已失效，请返回首页重新确认', $result->message);
        self::assertSame('', $result->location);
    }

    public function testInvalidPhoneIsRejectedBeforeMissingOrderFallback(): void
    {
        $this->replaceGet(['phone' => 'not-a-phone']);

        $result = (new CheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(400, $result->status);
        self::assertSame('手机号格式不正确', $result->message);
    }

    public function testGetBuildsSelectionPageWithoutOpeningGateway(): void
    {
        $orderNumber = '20260721123000abcdef01';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'method' => 'alipay',
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('pages/payment/checkout', $result->view);
        self::assertSame($orderNumber, $result->data['orderNumber'] ?? null);
        self::assertSame('alipay', $result->data['activeMethod'] ?? null);
        self::assertFalse((bool) ($result->data['openGateway'] ?? true));
        self::assertSame('', $result->data['gatewayType'] ?? null);
        self::assertSame('支持扫码支付', $result->data['paymentContextHint'] ?? null);
        self::assertSame('完成支付', $result->data['gatewayTitle'] ?? null);
        self::assertSame('确认支付', $result->data['pageTitle'] ?? null);
        self::assertSame(['js/pages/payment-checkout.js'], $result->data['extraJs'] ?? null);
        self::assertSame('138****8000', $result->data['summary']['maskedPhone'] ?? null);
        self::assertSame((int) intdiv(CheckoutWindow::payTtlSeconds(), 60), $result->data['restartExtendMinutes'] ?? null);
    }

    public function testCheckoutSummaryUsesOnlyTheCurrentOrderPublicationChoice(): void
    {
        foreach ([false, true] as $consent) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $id = CheckoutGuard::issueCheckout(
                $consent ? '20260728123000abcdef91' : '20260728123000abcdef92',
                '13800138000', 138.0, 'standard', $consent ? ['auto_public_authorized' => '1'] : []
            );
            $this->replaceGet(['checkout_id' => $id, 'auto_public_authorized' => $consent ? '0' : '1']);
            $result = (new AnonymousCheckoutHandoff())->checkout(new Request());
            self::assertSame($consent, $result->data['summary']['autoPublicAuthorized'] ?? null);
            self::assertSame(30, $result->data['summary']['publicDays'] ?? null);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $this->replacePost(['checkout_id' => $id, 'pay_method' => 'alipay', 'auto_public_authorized' => $consent ? '0' : '1']);
            $handoff = new GatewayProbeCheckoutHandoff();
            $handoff->checkout(new Request());
            self::assertSame($consent, $handoff->lastAutoPublicAuthorized);
            $this->resetRequestGlobals();
        }
    }

    public function testGetRestoresCheckoutSnapshotMethodWhenAllowedInCurrentContext(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260728123000abcdef01',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('alipay', $result->data['activeMethod'] ?? null);
    }

    public function testGetDoesNotRestoreCheckoutSnapshotMethodOutsideCurrentContext(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260728123000abcdef03',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_inapp', $result->data['context'] ?? null);
        self::assertSame('', $result->data['activeMethod'] ?? null);
        self::assertSame('wechat_jsapi', $result->data['defaultMethodKey'] ?? null);
    }

    public function testPostRejectsInvalidMethodInsteadOfRestoringCheckoutSnapshot(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260728123000abcdef02',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'checkout_id' => $checkoutId,
            'pay_method' => 'wechat_jsapi',
        ]);

        $result = (new GatewayProbeCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(400, $result->status);
        self::assertSame('请选择支付方式', $result->message);
    }

    public function testHeadBuildsSelectionPageWithoutOpeningGateway(): void
    {
        $orderNumber = '20260721123000abcdef06';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'method' => 'alipay',
        ]);

        $result = (new GatewayForbiddenCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('pages/payment/checkout', $result->view);
        self::assertFalse((bool) ($result->data['openGateway'] ?? true));
    }

    /**
     * @dataProvider selectionContexts
     * @param string[] $expectedMethods
     */
    public function testSelectionMethodsAndDefaultFollowCallerContext(
        string $userAgent,
        string $expectedContext,
        array $expectedMethods,
        string $expectedDefault,
        array $expectedTones
    ): void {
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();
        $orderNumber = '20260721123000' . substr(hash('sha256', $expectedContext), 0, 8);
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame($expectedContext, $result->data['context']);
        self::assertSame($expectedMethods, array_column($result->data['methods'], 'key'));
        self::assertSame($expectedDefault, $result->data['defaultMethodKey']);
        self::assertSame($expectedTones, array_column($result->data['methods'], 'tone'));
        foreach ($result->data['methods'] as $method) {
            self::assertSame(
                ['key', 'label', 'desc', 'method', 'icon', 'tone'],
                array_keys($method)
            );
        }
    }

    /** @return array<string,array{0:string,1:string,2:string[],3:string,4:string[]}> */
    public static function selectionContexts(): array
    {
        return [
            'wechat in-app' => [
                'Mozilla/5.0 MicroMessenger/8.0.47',
                'wechat_inapp',
                ['wechat_jsapi'],
                'wechat_jsapi',
                ['wechat'],
            ],
            'alipay in-app' => [
                'AlipayClient/10.5.0',
                'alipay_inapp',
                ['alipay'],
                'alipay',
                ['alipay'],
            ],
            'desktop' => [
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                'pc',
                ['wechat_native', 'alipay'],
                'wechat_native',
                ['wechat', 'alipay'],
            ],
            'mobile browser' => [
                'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
                'mobile',
                ['alipay', 'wechat_h5'],
                'alipay',
                ['alipay', 'wechat'],
            ],
        ];
    }

    /**
     * @dataProvider requestedMethodCases
     * @param mixed $method
     */
    public function testRequestedMethodAliasesAndFallbacksStayBehindRootResult(
        $method,
        string $userAgent,
        string $expectedActive,
        string $expectedDefault
    ): void {
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();
        $orderNumber = '20260721123000' . substr(hash('sha256', serialize($method) . $userAgent), 0, 8);
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'method' => $method,
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame($expectedActive, $result->data['activeMethod']);
        self::assertSame($expectedDefault, $result->data['defaultMethodKey']);
    }

    /** @return array<string,array{0:mixed,1:string,2:string,3:string}> */
    public static function requestedMethodCases(): array
    {
        return [
            'native alias on desktop' => [
                'native',
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                'wechat_native',
                'wechat_native',
            ],
            'unknown method' => [
                'unknown',
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                '',
                'wechat_native',
            ],
            'select method' => [
                'select',
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                '',
                'wechat_native',
            ],
            'array method' => [
                ['unexpected'],
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
                '',
                'wechat_native',
            ],
            'active method outside mobile context' => [
                'native',
                'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
                'wechat_native',
                'alipay',
            ],
        ];
    }

    /**
     * @dataProvider rejectedPostedMethods
     * @param mixed $method
     */
    public function testUnsupportedPostedMethodsFailBeforeGatewayCreation($method, string $userAgent): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();
        $orderNumber = '20260721123000' . substr(hash('sha256', serialize($method) . $userAgent), 0, 8);
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'pay_method' => $method,
        ]);

        $result = (new GatewayForbiddenCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(400, $result->status);
        self::assertSame('请选择支付方式', $result->message);
    }

    /** @return array<string,array{0:mixed,1:string}> */
    public static function rejectedPostedMethods(): array
    {
        return [
            'unknown' => ['unknown', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'],
            'select' => ['select', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'],
            'array' => [['unexpected'], 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'],
            'wechat outside Alipay context' => ['wechat', 'AlipayClient/10.5.0'],
        ];
    }

    public function testUnsupportedFactoryMethodIsNullThroughRootExtensionSeam(): void
    {
        self::assertNull((new FactoryProbeCheckoutHandoff())->gatewayFor('unsupported'));
    }

    public function testAlipayLocalFormIsHandedOffOnlyAfterPersistence(): void
    {
        $orderNumber = '20260721123000abcdef02';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => 'alipay',
        ]);

        $handoff = new GatewayProbeCheckoutHandoff();
        $result = $handoff->checkout(new Request());

        self::assertSame(['gateway:alipay', 'intent', 'delivery'], $handoff->events);
        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertTrue((bool) ($result->data['openGateway'] ?? false));
        self::assertSame('支付宝支付', $result->data['gatewayTitle'] ?? null);
        self::assertSame('支持扫码支付', $result->data['paymentContextHint'] ?? null);
        self::assertSame('pc', $result->data['mode'] ?? null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) ($result->data['checkoutId'] ?? ''));
    }

    public function testPostReplacesUnresolvedBodyCheckoutIdBeforeGatewayHandoff(): void
    {
        $orderNumber = '20260721123000abcdef07';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'checkout_id' => 'attacker-stale-id',
            'pay_method' => 'alipay',
        ]);

        $handoff = new GatewayProbeCheckoutHandoff();
        $result = $handoff->checkout(new Request());
        $checkoutId = (string) ($result->data['checkoutId'] ?? '');

        self::assertSame(['gateway:alipay', 'intent', 'delivery'], $handoff->events);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $checkoutId);
        self::assertNotSame('attacker-stale-id', $checkoutId);
        self::assertIsArray(CheckoutWindow::liveSessionRow($checkoutId));
    }

    public function testRestartDoesNotCreateReplacementWhilePaymentResultIsUncertain(): void
    {
        $oldCheckoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef03',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        self::assertTrue($this->lockCheckout($oldCheckoutId));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $oldCheckoutId, 'method' => 'alipay']);

        $result = (new AnonymousCheckoutHandoff())->restart(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(409, $result->status);
        self::assertStringContainsString('付款结果正在确认', $result->message);
        self::assertNotSame(BrowserCheckout::FOLLOW, CheckoutWindow::inspectGet($this->mustCheckoutId($oldCheckoutId))->kind);
        self::assertIsArray(CheckoutWindow::liveSessionRow($oldCheckoutId));
    }

    public function testRestartExtendsRecentlyExpiredCheckoutPaymentWindow(): void
    {
        $orderNumber = '20260721123000abcdef19';
        $oldCheckoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $_SESSION['wxc_checkout_entries'][$oldCheckoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $oldCheckoutId, 'method' => 'alipay']);

        $result = (new AnonymousCheckoutHandoff())->restart(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame(303, $result->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $oldCheckoutId, $result->location);
        self::assertIsArray(CheckoutWindow::liveSessionRow($oldCheckoutId));
        self::assertGreaterThan(290, CheckoutGuard::remainingSeconds($orderNumber));
        self::assertNotNull(CheckoutWindow::openForPay(CheckoutId::parse($oldCheckoutId)));
    }

    public function testRestartTwiceOnSamePayableCheckoutDoesNotMintSecondOrder(): void
    {
        $orderNumber = '20260721123000abcdef20';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId, 'method' => 'alipay']);

        $first = (new AnonymousCheckoutHandoff())->restart(new Request());
        $second = (new AnonymousCheckoutHandoff())->restart(new Request());
        $sameOrderIds = [];
        foreach ($_SESSION['wxc_checkout_entries'] ?? [] as $id => $entry) {
            if (is_array($entry) && (string) ($entry['order_number'] ?? '') === $orderNumber) {
                $sameOrderIds[] = (string) $id;
            }
        }

        self::assertSame(CheckoutHandoffResult::REDIRECT, $first->kind);
        self::assertSame(303, $first->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $checkoutId, $first->location);
        self::assertSame(CheckoutHandoffResult::REDIRECT, $second->kind);
        self::assertSame(303, $second->status);
        self::assertSame($first->location, $second->location);
        self::assertSame([$checkoutId], $sameOrderIds);
        self::assertNotNull(CheckoutWindow::openForPay(CheckoutId::parse($checkoutId)));
    }

    public function testRestartFollowsSuccessorCheckout(): void
    {
        $oldCheckoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef21',
            '13800138000',
            138.0,
            'standard'
        );
        $newCheckoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef22',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $row = $_SESSION['wxc_checkout_entries'][$oldCheckoutId] ?? [];
        $row['restarted_checkout_id'] = $newCheckoutId;
        $row['expires_at'] = time();
        $_SESSION['wxc_checkout_entries'][$oldCheckoutId] = $row;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $oldCheckoutId, 'method' => 'alipay']);

        $result = (new AnonymousCheckoutHandoff())->restart(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame(303, $result->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $newCheckoutId, $result->location);
        self::assertNull(CheckoutWindow::openForPay(CheckoutId::parse($oldCheckoutId)));
        self::assertNotNull(CheckoutWindow::openForPay(CheckoutId::parse($newCheckoutId)));
    }

    public function testGetOldCheckoutUrlRecoversRestartedCheckout(): void
    {
        $oldCheckoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef10',
            '13800138000',
            138.0,
            'standard'
        );
        $newCheckoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef11',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $row = $_SESSION['wxc_checkout_entries'][$oldCheckoutId] ?? [];
        $row['restarted_checkout_id'] = $newCheckoutId;
        $row['expires_at'] = time();
        $_SESSION['wxc_checkout_entries'][$oldCheckoutId] = $row;
        $this->replaceGet(['checkout_id' => $oldCheckoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame(303, $result->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $newCheckoutId, $result->location);
    }

    public function testRecentlyExpiredCheckoutBuildsRestartPageWithoutRestoringPayment(): void
    {
        $orderNumber = '20260721123000abcdef04';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            ['summary' => ['pet_name' => '原来的猫', 'species' => 'CAT']]
        );
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame($checkoutId, $result->data['checkoutId'] ?? null);
        self::assertSame(0, $result->data['remainingSeconds'] ?? null);
        self::assertSame(
            time() + CheckoutWindow::restartGraceSeconds() - 10,
            $result->data['checkoutRestartExpiresAt'] ?? null
        );
        self::assertFalse((bool) ($result->data['openGateway'] ?? true));
        self::assertSame('原来的猫', $result->data['summary']['petName'] ?? null);
        self::assertSame(BrowserCheckout::GRACE, CheckoutWindow::inspectGet(CheckoutId::parse($checkoutId))->kind);
        self::assertNull(CheckoutWindow::openForPay(CheckoutId::parse($checkoutId)));
    }

    public function testGetAwaitingConfirmationDoesNotStartSecondHandoff(): void
    {
        $liveId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef23',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        self::assertTrue($this->lockCheckout($liveId));
        $this->replaceGet(['checkout_id' => $liveId]);

        $live = (new AnonymousCheckoutHandoff())->checkout(new Request());

        $expiredId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef24',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        self::assertTrue($this->lockCheckout($expiredId));
        $_SESSION['wxc_checkout_entries'][$expiredId]['expires_at'] = time() - 10;
        $this->replaceGet(['checkout_id' => $expiredId]);
        $expired = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $live->kind);
        self::assertSame(409, $live->status);
        self::assertStringContainsString('付款结果正在确认', $live->message);
        self::assertFalse((bool) ($live->data['openGateway'] ?? false));
        self::assertNull(CheckoutWindow::openForPay(CheckoutId::parse($liveId)));
        self::assertSame(CheckoutHandoffResult::ERROR, $expired->kind);
        self::assertSame(409, $expired->status);
        self::assertStringContainsString('付款结果正在确认', $expired->message);
        self::assertSame(BrowserCheckout::AWAITING, CheckoutWindow::inspectGet(CheckoutId::parse($expiredId))->kind);
        self::assertNull(CheckoutWindow::openForPay(CheckoutId::parse($expiredId)));
    }

    public function testRestartUnknownHexCheckoutReturnsExpiredRecovery(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => str_repeat('ab', 16), 'method' => 'alipay']);

        $result = (new AnonymousCheckoutHandoff())->restart(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(410, $result->status);
        self::assertSame('', $result->location);
        self::assertStringContainsString('支付会话已失效', $result->message);
    }

    public function testRestartKeepsWechatInAppCatalog(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $this->resetEnvDetectorCache();
        $orderNumber = '20260721123000abcdef25';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            ['method' => 'wechat_jsapi']
        );
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId, 'method' => 'wechat_jsapi']);

        $restart = (new AnonymousCheckoutHandoff())->restart(new Request());
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->replaceGet(['checkout_id' => $checkoutId]);
        $page = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $restart->kind);
        self::assertSame(303, $restart->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $checkoutId, $restart->location);
        self::assertSame(CheckoutHandoffResult::PAGE, $page->kind);
        self::assertSame('wechat_inapp', $page->data['context'] ?? null);
        self::assertSame(['wechat_jsapi'], array_column($page->data['methods'] ?? [], 'key'));
        self::assertGreaterThan(290, (int) ($page->data['remainingSeconds'] ?? 0));
        self::assertFalse((bool) ($page->data['openGateway'] ?? true));
    }

    public function testRestartRejectsInvalidOrStaleCheckoutAsExpiredSession(): void
    {
        foreach ([
            ['checkout_id' => ''],
            ['checkout_id' => 'invalid-checkout-id'],
        ] as $post) {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $this->replacePost($post + ['method' => 'alipay']);

            $result = (new AnonymousCheckoutHandoff())->restart(new Request());

            self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
            self::assertSame(410, $result->status);
            self::assertSame('', $result->location);
            self::assertStringContainsString('支付会话已失效', $result->message);
        }
    }

    public function testCheckoutViewWiresRestartToExtendPaymentWindow(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/payment/checkout.php');
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');

        self::assertStringNotContainsString("'restartDeadlineMs' =>", $view);
        self::assertStringNotContainsString('checkoutRestartForm', $view);
        self::assertStringNotContainsString('restartRequestTimer', $script);
        self::assertStringContainsString('/app/payment/checkout/restart', $script);
        self::assertStringContainsString("form.action = '/app/payment/checkout/restart';", $script);
        self::assertStringContainsString("getElementById('checkoutRestartButton')", $script);
        self::assertStringContainsString('function restartPayment()', $script);
        self::assertStringNotContainsString('function confirmTimeoutStatus()', $script);
    }

    public function testInvalidCsrfWithoutResolvableCheckoutBuildsRecoveryPage(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => 'invalid-checkout-id']);

        $result = (new CheckoutHandoff())->invalidCsrf(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame(403, $result->status);
        self::assertSame('error/403', $result->view);
        self::assertSame('支付页面已过期', $result->data['title'] ?? null);
        self::assertSame('/app/', $result->data['primaryActionUrl'] ?? null);
        self::assertSame('返回首页', $result->data['primaryActionLabel'] ?? null);
    }

    public function testInvalidCsrfOnPayableCheckoutDoesNotExtendWindow(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef26',
            '13800138000',
            138.0,
            'standard',
            []
        );
        $expiresBefore = (int) ($_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] ?? 0);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId]);

        $result = (new CheckoutHandoff())->invalidCsrf(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame(303, $result->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $checkoutId, $result->location);
        self::assertSame($expiresBefore, (int) ($_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] ?? 0));
    }

    public function testJsapiOAuthResolutionPrecedesPaymentAttemptLock(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260813123000abcdef16',
            '13800138000',
            138.0,
            'standard',
            []
        );
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $this->resetEnvDetectorCache();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId, 'pay_method' => 'wechat_jsapi']);

        $handoff = new JsapiAuthFailureCheckoutHandoff();
        $result = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(500, $result->status);
        self::assertFalse($this->isCheckoutAwaiting($checkoutId));
        self::assertSame(['auth'], $handoff->events);
    }

    public function testAlipayGatewayBuildFailureLeavesCheckoutRetryable(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260813123000abcdef11',
            '13800138000',
            138.0,
            'standard',
            []
        );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId, 'pay_method' => 'alipay']);

        $handoff = new GatewayFailureCheckoutHandoff();
        $first = $handoff->checkout(new Request());
        $second = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $first->kind);
        self::assertSame(503, $first->status);
        self::assertSame(CheckoutHandoffResult::ERROR, $second->kind);
        self::assertSame(503, $second->status, '本地 form 构建失败后，同一 checkout 必须还能重试');
        self::assertFalse($this->isCheckoutAwaiting($checkoutId));
        self::assertSame([
            'gateway:alipay',
            'gateway:alipay',
        ], $handoff->events);
    }

    public function testRolledBackCommitDoesNotLeaveCheckoutWaitingForWechat(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function commit()
            {
                throw new RuntimeException('synthetic commit failure');
            }
        };
        $this->setDatabaseInstance($db);
        $id = CheckoutGuard::issueCheckout('20260813123000abcdef18', '13800138000', 138.0, 'standard');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $id, 'pay_method' => 'wechat_native']);
        $handoff = new GatewayProbeCheckoutHandoff();

        self::assertSame(503, $handoff->checkout(new Request())->status);
        self::assertSame(['intent', 'delivery'], $handoff->events);
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertFalse($this->isCheckoutAwaiting($id));
    }

    public function testWechatGatewayBuildFailureKeepsConfirmationPending(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260813123000abcdef17',
            '13800138000',
            138.0,
            'standard',
            []
        );
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $this->resetEnvDetectorCache();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId, 'pay_method' => 'wechat_jsapi']);

        $handoff = new GatewayFailureCheckoutHandoff();
        $result = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(503, $result->status);
        self::assertTrue($this->isCheckoutAwaiting($checkoutId));
        self::assertSame(['intent', 'delivery', 'gateway:wechat_jsapi'], $handoff->events);
    }

    public function testProviderHandoffBlocksAnotherCheckoutPostUntilExplicitCancel(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260813123000abcdef12',
            '13800138000',
            138.0,
            'standard',
            []
        );
        self::assertTrue($this->lockCheckout($checkoutId));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => $checkoutId, 'pay_method' => 'alipay']);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(409, $result->status);
        self::assertStringContainsString('付款结果正在确认', $result->message);
    }

    public function testBrowserCancelCannotReopenConfirmationPendingCheckout(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260813123000abcdef13',
            '13800138000',
            138.0,
            'standard',
            []
        );
        self::assertTrue($this->lockCheckout($checkoutId));

        self::assertTrue($this->isCheckoutAwaiting($checkoutId));
        self::assertFalse(method_exists(CheckoutGuard::class, 'authorizeRetryAfterExplicitCancel'));
        self::assertFalse(method_exists(CheckoutGuard::class, 'consumeExplicitCancelRetry'));
    }

    public function testControllerKeepsOnlyHttpAdaptationAndDelegatesBothEntryPoints(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/PaymentCheckoutController.php');

        self::assertStringContainsString('$this->handoff->checkout($this->request)', $source);
        self::assertStringContainsString('$this->handoff->restart($this->request)', $source);
        self::assertStringContainsString('$this->handoff->invalidCsrf($this->request)', $source);
        self::assertStringContainsString("rateLimit('payment_checkout_restart', 5, 60)", $source);
        self::assertStringContainsString('CsrfProtection::verify()', $source);
        self::assertStringNotContainsString('function resolveGatewayBundle', $source);
        self::assertStringNotContainsString('function buildGatewayPayload', $source);

        $handoff = new ReflectionClass(CheckoutHandoff::class);
        $publicMethods = array_values(array_filter(
            $handoff->getMethods(ReflectionMethod::IS_PUBLIC),
            static function (ReflectionMethod $method): bool {
                return $method->getDeclaringClass()->getName() === CheckoutHandoff::class;
            }
        ));
        $publicMethodNames = array_map(static function (ReflectionMethod $method): string {
            return $method->getName();
        }, $publicMethods);
        sort($publicMethodNames);
        self::assertSame(['abortUnconfirmedAttempt', 'checkout', 'closedOrderExists', 'invalidCsrf', 'normalizeLegacyPaymentMethod', 'paymentInFlight', 'restart', 'resumeOrder', 'reusablePendingPayOrderNumber', 'supersedePendingPayOrder'], $publicMethodNames);

        $controller = new ReflectionClass(PaymentCheckoutController::class);
        foreach ($controller->getMethods(ReflectionMethod::IS_PRIVATE) as $method) {
            self::assertLessThanOrEqual(
                8,
                $method->getNumberOfParameters(),
                $method->getName() . ' must keep the controller interface narrow'
            );
        }
    }

    public function testGetPageDataCarriesOrderFactsThroughRootPageModel(): void
    {
        $orderNumber = '20260721123000abcdef30';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'method' => 'alipay',
            'auto_use' => '1',
            'species' => 'dog',
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        // 页面模型必须把订单事实逐项投到视图数据；任何一项被改动/丢失
        // （ArrayItem 变异会把 'key' => 改成 'key' >）都会破坏收银页渲染。
        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('standard', $result->data['planType'] ?? null);
        self::assertSame('13800138000', $result->data['phone'] ?? null);
        self::assertSame($token, $result->data['agreementToken'] ?? null);
        self::assertSame(1, $result->data['autoUse'] ?? null);
        self::assertSame('DOG', $result->data['species'] ?? null);
        self::assertSame(
            (string) (ConfigLoader::getPlans()['standard']['name'] ?? ''),
            $result->data['orderName'] ?? null
        );
        self::assertIsInt($result->data['checkoutExpiresAt'] ?? null);
        self::assertGreaterThan(time(), (int) $result->data['checkoutExpiresAt']);
    }

    public function testJsapiGatewayWithoutJsApiParametersLeavesTheKeyAbsent(): void
    {
        $orderNumber = '20260721123000abcdef31';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 MicroMessenger/8.0.47';
        $this->resetEnvDetectorCache();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => 'wechat_jsapi',
        ]);

        $result = (new JsapiPayloadProbeCheckoutHandoff())->checkout(new Request());

        // && 守卫：只有 jsapi 通道且 payload 已带 jsApiParameters 时才透出；
        // 退化为 || 会在缺参时写入 null 键并掩盖授权包缺失。
        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_jsapi', $result->data['gatewayType'] ?? null);
        self::assertArrayNotHasKey('jsApiParameters', $result->data);
    }

    private function selectionResultFor(string $userAgent): CheckoutHandoffResult
    {
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();
        $orderNumber = '20260731123000' . substr(hash('sha256', $userAgent), 0, 8);
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
        ]);

        return (new AnonymousCheckoutHandoff())->checkout(new Request());
    }

    public function testRootPageModelDistinguishesSingleMethodContext(): void
    {
        $result = $this->selectionResultFor('Mozilla/5.0 MicroMessenger/8.0.47');

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_inapp', $result->data['context'] ?? null);
        self::assertCount(1, $result->data['methods'] ?? []);
        self::assertSame('wechat_jsapi', $result->data['methods'][0]['key'] ?? null);
        self::assertSame('wechat_jsapi', $result->data['defaultMethodKey'] ?? null);
    }

    public function testRootPageModelDistinguishesMultipleMethodContext(): void
    {
        $result = $this->selectionResultFor('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)');

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('pc', $result->data['context'] ?? null);
        self::assertSame(['wechat_native', 'alipay'], array_column($result->data['methods'] ?? [], 'key'));
        self::assertSame('wechat_native', $result->data['defaultMethodKey'] ?? null);
    }

    /** @dataProvider deliveryFailureMethods */
    public function testDeliverySnapshotFailureStopsBeforeProviderHandoff(string $method): void
    {
        $orderNumber = '20260810123000abcdef10';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'pay_method' => $method,
        ]);

        $handoff = new DeliveryFailureCheckoutHandoff();
        $result = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(503, $result->status);
        self::assertSame('寻宠资料保存失败，请稍后重试', $result->message);
        self::assertSame($method === 'alipay' ? ['gateway:alipay','intent','delivery'] : ['intent','delivery'], $handoff->events);
        self::assertFalse((bool) ($result->data['openGateway'] ?? false));
        self::assertSame([], $result->data['gateway'] ?? []);
    }

    public function deliveryFailureMethods(): array { return [['alipay'],['wechat_native']]; }

    public function testRootProviderHandoffResultRendersVisibleHeadingWithoutRealProvider(): void
    {
        $orderNumber = '20260731123000abcdef01';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'pay_method' => 'alipay',
        ]);

        $result = (new GatewayProbeCheckoutHandoff())->checkout(new Request());
        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('pages/payment/checkout', $result->view);
        self::assertSame('支付宝支付', $result->data['gatewayTitle'] ?? null);

        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $html = View::renderPartial($result->view, $result->data);
        self::assertStringContainsString('<h2 class="weui-header-title f-black">支付宝支付</h2>', $html);
        self::assertStringContainsString('aria-label="返回首页，稍后确认"', $html);
        self::assertStringContainsString('class="checkout-back" href="/app/"', $html);
        self::assertStringContainsString('<span class="icon icon-109" aria-hidden="true"></span>', $html);
        self::assertStringContainsString('class="payment-brand-icon payment-brand-icon--alipay"', $html);
        self::assertStringNotContainsString('>支</span>', $html, '跳转页不再用字母占位图标');
    }

    /**
     * 续付决策根接缝：已支付订单回跳订单列表，绝不重发收银台。
     * @see CheckoutResumeService::resolve
     */
    public function testResumeRedirectsToOrdersWhenOrderAlreadyPaid(): void
    {
        $order = $this->resumeOrderRow(['pay_time_stamp' => time()]);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame('/app/orders', $result->location);
    }

    /**
     * 同订单已有 provider handoff（payment_attempt_state=awaiting）时
     * 必须返回 409 等待确认，禁止并发重发支付。
     */
    public function testResumeReturns409WhenProviderHandoffAwaiting(): void
    {
        $orderNumber = '20260721123000abcdef02';
        $pendingCheckoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            []
        );
        self::assertTrue($this->lockCheckout($pendingCheckoutId));

        $result = $this->driveResumeCheckout($this->resumeOrderRow(), $orderNumber);

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(409, $result->status);
        self::assertStringContainsString('付款结果正在确认', $result->message);
    }

    /**
     * 窗口内未付订单续付：签发新 checkout 并把金额/套餐/物种/摘要写入会话，
     * 重定向回 /app/payment/checkout?checkout_id=…。
     */
    public function testResumeNeverSubstitutesTodaysPriceForAnUnknownAmount(): void
    {
        foreach (['9.90', '0', '', null, '138abc'] as $amount) {
            $result = $this->driveResumeCheckout($this->resumeOrderRow(['pay_plan' => $amount, 'vip_days' => 7]));
            self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
            self::assertSame(410, $result->status);
        }
    }

    public function testResumeUsesStoredPriceEvenWhenLinkNamesAnotherPlan(): void
    {
        foreach ([['standard', 'enhanced', 138, 3], ['enhanced', 'standard', 198, 7]] as [$stored, $query, $price, $days]) {
            $order = $this->resumeOrderRow(['pay_plan' => (string) $price, 'vip_days' => $days]);
            $this->setDatabaseInstance(new ResumeOrderDatabaseStub($order));
            $this->replaceGet(['order_number' => '20260721123000abcdef01', 'plan_type' => $query, 'method' => 'alipay']);
            $result = (new ResumingCheckoutHandoff('oRESUME_OPENID'))->checkout(new Request());
            $entry = CheckoutWindow::liveSessionRow($this->checkoutIdFromLocation($result->location));
            self::assertSame($stored, $entry['plan_type']);
            self::assertSame((float) $price, $entry['amount']);
            PetMaterialDelivery::assertCheckoutPrerequisites($entry['summary'], $entry['phone'], false);
        }
    }

    public function testResumeReissuesCheckoutWithinWindowCarryingOrderFacts(): void
    {
        $order = $this->resumeOrderRow(['pay_species' => ' dog ']);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertStringStartsWith('/app/payment/checkout?checkout_id=', $result->location);
        $checkoutId = $this->checkoutIdFromLocation($result->location);
        $entry = CheckoutWindow::liveSessionRow($checkoutId);
        self::assertIsArray($entry);
        self::assertSame(138.0, $entry['amount'] ?? null, '套餐价格必须以浮点金额入会话');
        self::assertSame('standard', $entry['plan_type'] ?? null);
        self::assertSame('alipay', $entry['method'] ?? null);
        self::assertSame('DOG', $entry['species'] ?? null, '物种必须 trim+大写归一化');
        self::assertSame('张三', $entry['summary']['contact_name'] ?? null);
        self::assertSame(['a.jpg', 'b.jpg'], $entry['summary']['photos'] ?? null);
    }

    /**
     * 库存储手机号带空白时必须先 trim 再校验，否则合法续付被误拒。
     */
    public function testResumeTrimsStoredPhoneBeforeValidation(): void
    {
        $order = $this->resumeOrderRow(['pay_number' => ' 13800138000 ']);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertStringStartsWith('/app/payment/checkout?checkout_id=', $result->location);
        $entry = CheckoutWindow::liveSessionRow($this->checkoutIdFromLocation($result->location));
        self::assertSame('13800138000', $entry['phone'] ?? null);
    }

    /** 库存储手机号非法 → 不签发 checkout，落「已关闭」页而非静默回退。 */
    public function testResumeRejectsOrderWithInvalidStoredPhone(): void
    {
        $order = $this->resumeOrderRow(['pay_number' => '12345']);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(410, $result->status);
        self::assertTrue($result->data['closed'] ?? false);
    }

    /**
     * 已取消订单不得续付；order_state 归一化必须容忍大小写与空白。
     * #411：落「已关闭 + 重新购买」（410），不再静默回退购买页。
     */
    public function testResumeRejectsCanceledOrder(): void
    {
        $order = $this->resumeOrderRow(['order_state' => ' canceled ']);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(410, $result->status);
        self::assertTrue($result->data['closed'] ?? false);
    }

    /**
     * 续付窗口上界：订单龄超过 payment.order_resume_window（默认 1800s）
     * → 落「已关闭 + 重新购买」（410）。
     */
    public function testResumeRejectsOrderOlderThanResumeWindow(): void
    {
        $order = $this->resumeOrderRow([
            'submit_time' => date('Y-m-d H:i:s', time() - 1800),
        ]);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(410, $result->status);
        self::assertTrue($result->data['closed'] ?? false);
    }

    /**
     * 窗口内边界：订单龄仍小于窗口默认 1800s → 必须放行续付。
     */
    public function testResumeReissuesWhenOrderAgeStillWithinWindow(): void
    {
        $order = $this->resumeOrderRow([
            'submit_time' => date('Y-m-d H:i:s', time() - 1799),
        ]);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertStringStartsWith(
            '/app/payment/checkout?checkout_id=',
            $result->location,
            '订单龄 < 1800s 的续付不得被拒绝'
        );
    }

    /** 物种归一化白名单：cat → CAT 必须保留（与 dog 对称）。 */
    public function testResumeNormalizesCatSpeciesIntoCheckoutSession(): void
    {
        $order = $this->resumeOrderRow(['pay_species' => 'cat']);

        $result = $this->driveResumeCheckout($order);

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        $entry = CheckoutWindow::liveSessionRow($this->checkoutIdFromLocation($result->location));
        self::assertSame('CAT', $entry['species'] ?? null);
    }

    /** reusablePendingPayOrderNumber：openid 为空必须短路，不得触库。 */
    public function testReusablePendingPayOrderNumberRejectsBlankOpenid(): void
    {
        $db = new ResumeOrderDatabaseStub($this->resumeOrderRow());
        $this->setDatabaseInstance($db);

        $result = (new CheckoutHandoff())->reusablePendingPayOrderNumber('20260721123000abcdef01', '');

        self::assertNull($result);
        self::assertSame([], $db->queries, 'openid 为空必须短路返回，不得查询订单');
    }

    /** 过期/不可续付订单不得返回可复用单号。 */
    public function testReusablePendingPayOrderNumberRejectsNonPendingOrder(): void
    {
        $order = $this->resumeOrderRow([
            'submit_time' => date('Y-m-d H:i:s', time() - 7200),
        ]);
        $this->setDatabaseInstance(new ResumeOrderDatabaseStub($order));

        $result = (new CheckoutHandoff())->reusablePendingPayOrderNumber('20260721123000abcdef01', 'oRESUME');

        self::assertNull($result);
    }

    /** 库存储手机号带空白 → trim 校验通过 → 返回存储的单号而非入参。 */
    public function testReusablePendingPayOrderNumberTrimsPhoneAndReturnsStoredOrderNumber(): void
    {
        $order = $this->resumeOrderRow([
            'order_number' => '20260721123000abcdef77',
            'pay_number' => ' 13800138000 ',
        ]);
        $this->setDatabaseInstance(new ResumeOrderDatabaseStub($order));

        $result = (new CheckoutHandoff())->reusablePendingPayOrderNumber('20260721123000abcdef01', 'oRESUME');

        self::assertSame('20260721123000abcdef77', $result, '返回值必须是订单行里的 order_number');
    }

    /** #412：本次提交手机号与订单存储值不一致 → 不可复用（复用会撞 intent 一致性断言 → 503）。 */
    public function testReusablePendingPayOrderNumberRejectsPhoneMismatch(): void
    {
        $this->setDatabaseInstance(new ResumeOrderDatabaseStub($this->resumeOrderRow()));

        $result = (new CheckoutHandoff())->reusablePendingPayOrderNumber(
            '20260721123000abcdef01',
            'oRESUME',
            '13900139001',
            'standard'
        );

        self::assertNull($result, '手机号不一致的订单不得幂等复用');
    }

    /** #412：套餐不一致 → 不可复用。存储行 pay_plan=138/vip_days=3 对应 standard。 */
    public function testReusablePendingPayOrderNumberRejectsPlanMismatch(): void
    {
        $this->setDatabaseInstance(new ResumeOrderDatabaseStub($this->resumeOrderRow()));

        $result = (new CheckoutHandoff())->reusablePendingPayOrderNumber(
            '20260721123000abcdef01',
            'oRESUME',
            '13800138000',
            'enhanced'
        );

        self::assertNull($result, '套餐不一致的订单不得幂等复用');
    }

    /** 手机号+套餐均一致 → 复用返回存储单号。 */
    public function testReusablePendingPayOrderNumberAcceptsMatchingFields(): void
    {
        $this->setDatabaseInstance(new ResumeOrderDatabaseStub($this->resumeOrderRow()));

        $result = (new CheckoutHandoff())->reusablePendingPayOrderNumber(
            '20260721123000abcdef01',
            'oRESUME',
            '13800138000',
            'standard'
        );

        self::assertSame('20260721123000abcdef01', $result);
    }

    /** #412 超驰：取消属主未付待支付单（order_state→CANCELED），保证至多一笔可支付单。 */
    public function testSupersedePendingPayOrderMarksOwnerRowCanceled(): void
    {
        $db = new ResumeOrderDatabaseStub($this->resumeOrderRow());
        $this->setDatabaseInstance($db);

        $done = (new CheckoutHandoff())->supersedePendingPayOrder('20260721123000abcdef01', 'oRESUME');

        self::assertTrue($done);
        $orderUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_submitted_info';
        }));
        self::assertCount(1, $orderUpdates, '必须仅写一次订单行');
        self::assertSame('CANCELED', $orderUpdates[0]['data']['order_state'] ?? null);
        self::assertSame(['20260721123000abcdef01', 'oRESUME', 'SUCCESS'], $orderUpdates[0]['params'], '超驰必须按订单号+属主限定且排除已成功支付行');
    }

    /** 空白 openid 不得触发超驰写。 */
    public function testSupersedePendingPayOrderRejectsBlankOpenid(): void
    {
        $db = new ResumeOrderDatabaseStub($this->resumeOrderRow());
        $this->setDatabaseInstance($db);

        self::assertFalse((new CheckoutHandoff())->supersedePendingPayOrder('20260721123000abcdef01', ''));
        self::assertSame([], $db->updates, 'openid 为空不得写库');
    }

    /** #412 双源之一：wx_payment_intents.status=created → 续付判为付款确认中，不再发收银台。 */
    public function testResumeOutcomeTreatsCreatedIntentAsPendingConfirmation(): void
    {
        $stub = new ResumeOrderDatabaseStub($this->resumeOrderRow());
        $stub->intent = ['id' => 9, 'out_trade_no' => '20260721123000abcdef01', 'status' => 'created'];
        $this->setDatabaseInstance($stub);
        $this->replaceGet([
            'order_number' => '20260721123000abcdef01',
            'plan_type' => 'standard',
            'method' => 'alipay',
        ]);

        $result = (new ResumingCheckoutHandoff('oRESUME_OPENID'))->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(409, $result->status, 'provider 已接手的订单必须拦停续付');
        self::assertStringContainsString('请勿重复付款', (string) $result->message);
    }

    /**
     * 未知 plan_type 必须回落 standard：Ternary 反转会把非法套餐原样透出。
     */
    public function testGetCheckoutWithUnknownPlanFallsBackToStandardPricing(): void
    {
        $orderNumber = '20260721123000abcdef40';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'not-a-plan',
            'agreement_token' => $token,
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('standard', $result->data['planType'] ?? null);
        self::assertSame($price, $result->data['price'] ?? null);
    }

    /**
     * 合法非默认套餐（enhanced）必须按请求透出 planType 与价格。
     */
    public function testGetCheckoutWithEnhancedPlanKeepsRequestedPlanAndPrice(): void
    {
        $orderNumber = '20260721123000abcdef41';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['enhanced']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'enhanced',
            'agreement_token' => $token,
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('enhanced', $result->data['planType'] ?? null);
        self::assertSame($price, $result->data['price'] ?? null);
    }

    /**
     * POST 签发 checkout 会话行：method/species/draft_id/flags/summary 必须逐项落库，
     * 且页面输出 activeMethod/openGateway/successUrl 携带 checkout_id。
     */
    public function testPostIssuedSessionRowCarriesMethodSpeciesDraftFlagsAndSuccessUrl(): void
    {
        $orderNumber = '20260721123000abcdef42';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SESSION['wxc_home_publish_prefill'] = [
            'captured_at' => time(),
            'pet_name' => '豆豆',
            'contact_name' => '张三',
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => 'alipay',
            'species' => ' dog ',
            'auto_use' => '1',
            'auto_public_authorized' => '1',
        ]);

        $handoff = new DraftSeamCheckoutHandoff();
        $handoff->draftId = 7;
        $result = $handoff->checkout(new Request());
        $checkoutId = (string) ($result->data['checkoutId'] ?? '');
        $row = $_SESSION['wxc_checkout_entries'][$checkoutId] ?? null;

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $checkoutId);
        self::assertIsArray($row, '签发后 checkout 会话行必须存在');
        self::assertSame('alipay', $row['method'] ?? null);
        self::assertSame('DOG', $row['species'] ?? null, '物种必须 trim+strtoupper 归一化后落入 extras');
        self::assertSame(7, $row['draft_id'] ?? null);
        self::assertSame(1, $row['auto_use'] ?? null);
        self::assertSame('1', $row['auto_public_authorized'] ?? null);
        self::assertSame('豆豆', $row['summary']['pet_name'] ?? null);
        self::assertSame('张三', $row['summary']['contact_name'] ?? null);
        self::assertIsString($row['agreement_token'] ?? null);
        self::assertNotSame('', (string) ($row['agreement_token'] ?? ''));
        self::assertSame('alipay', $result->data['activeMethod'] ?? null);
        self::assertTrue((bool) ($result->data['openGateway'] ?? false));
        self::assertStringContainsString(
            'success?checkout_id=' . $checkoutId,
            (string) ($result->data['successUrl'] ?? ''),
            'successUrl 必须是 /app/buy/success?checkout_id=<id> 形态供支付成功页回跳'
        );
    }

    /**
     * draftId=0 时 extras 不得写入 draft_id；缺省 auto_use/auto_public_authorized
     * 必须落 0/'0'。
     */
    public function testPostIssuedSessionSkipsDraftAndDefaultsFlags(): void
    {
        $orderNumber = '20260721123000abcdef43';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => 'alipay',
        ]);

        $handoff = new DraftSeamCheckoutHandoff();
        $handoff->draftId = 0;
        $result = $handoff->checkout(new Request());
        $checkoutId = (string) ($result->data['checkoutId'] ?? '');
        $row = $_SESSION['wxc_checkout_entries'][$checkoutId] ?? null;

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertIsArray($row);
        self::assertArrayNotHasKey('draft_id', $row, 'draftId<=0 时不得写入 draft_id extras');
        self::assertSame(0, $row['auto_use'] ?? null);
        self::assertSame('0', $row['auto_public_authorized'] ?? null);
        self::assertArrayNotHasKey('species', $row, '未提交物种时不得写入 species extras');
    }

    /**
     * GET 显式带 method 时不得用会话快照 method 覆盖（&&→|| 变异会在
     * GET+method 下误触发快照恢复）。
     */
    public function testGetExplicitMethodIsNotOverriddenBySessionSnapshot(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260728123000abcdef44',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $this->replaceGet(['checkout_id' => $checkoutId, 'method' => 'wechat_native']);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('wechat_native', $result->data['activeMethod'] ?? null);
    }

    /**
     * GET 命中 awaiting（provider handoff 已锁）时 409 必须携带 recoveryData：
     * amount 取会话金额、method 为空标签兜底。
     */
    public function testAwaitingCheckoutErrorCarriesRecoveryAmount(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260721123000abcdef45',
            '13800138000',
            55.5,
            'standard',
            ['method' => 'alipay']
        );
        self::assertTrue($this->lockCheckout($checkoutId));
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(409, $result->status);
        self::assertSame(55.5, $result->data['amount'] ?? null);
        self::assertSame('', $result->data['method'] ?? null);
        self::assertIsString($result->data['methodLabel'] ?? null);
        self::assertSame($checkoutId, $result->data['checkoutId'] ?? null);
    }

    /**
     * checkout_id 首尾空白必须 trim 后再解析：GET 带空格的有效 id 仍走正常流程。
     */
    public function testPaddedCheckoutIdIsTrimmedBeforeSessionLookup(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260728123000abcdef46',
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $this->replaceGet(['checkout_id' => '  ' . $checkoutId . '  ']);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertNotSame(400, $result->status, '合法 checkout_id 的空白必须先 trim');
        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('alipay', $result->data['activeMethod'] ?? null);
    }


    /**
     * 纯空白 checkout_id trim 后为空串：不得进入「显式无效 id」400 分支，
     * 必须按「无 checkout_id」流程回落 /app/buy。
     */
    public function testWhitespaceOnlyCheckoutIdFallsThroughToBuyRedirect(): void
    {
        $this->replaceGet(['checkout_id' => '   ']);

        $result = (new CheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame('/app/buy', $result->location);
    }

    /**
     * invalidCsrf 对带空白 checkout_id 同样先 trim：命中存活会话必须 303 回跳。
     */
    public function testInvalidCsrfTrimsPaddedCheckoutIdBeforeRedirect(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260728123000abcdef47',
            '13800138000',
            138.0,
            'standard',
            []
        );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost(['checkout_id' => ' ' . $checkoutId . ' ']);

        $result = (new CheckoutHandoff())->invalidCsrf(new Request());

        self::assertSame(CheckoutHandoffResult::REDIRECT, $result->kind);
        self::assertSame(303, $result->status);
        self::assertSame('/app/payment/checkout?checkout_id=' . $checkoutId, $result->location);
    }

    /**
     * provider payload 构建失败时，error/status 必须原样透出：
     * 非 500 状态码与字符串 error 不得被吞掉。
     */
    public function testGatewayErrorStatusAndMessagePropagateToResult(): void
    {
        $orderNumber = '20260721123000abcdef48';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'pay_method' => 'alipay',
        ]);

        $handoff = new ErrorGatewayCheckoutHandoff();
        $handoff->built = ['error' => '网关签名失败', 'status' => '502'];
        $result = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(502, $result->status, '字符串状态码必须经 (int) 归一化');
        self::assertSame('网关签名失败', $result->message);
    }

    /**
     * gateway build 缺省 status 时必须回落 500。
     */
    public function testGatewayErrorWithoutStatusDefaultsTo500(): void
    {
        $orderNumber = '20260721123000abcdef49';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => CheckoutGuard::issue($orderNumber, $phone, $price),
            'pay_method' => 'alipay',
        ]);

        $handoff = new ErrorGatewayCheckoutHandoff();
        $handoff->built = ['error' => '渠道暂不可用'];
        $result = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::ERROR, $result->kind);
        self::assertSame(500, $result->status);
        self::assertSame('渠道暂不可用', $result->message);
    }

    /**
     * GET 流程绝不记录支付意图/交付快照（&&→|| 变异会让 GET 也触发持久化）。
     */
    public function testGetNeverRecordsIntentOrDelivery(): void
    {
        $orderNumber = '20260721123000abcdef50';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'method' => 'alipay',
        ]);

        $handoff = new GatewayProbeCheckoutHandoff();
        $result = $handoff->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame([], $handoff->events, 'GET 不得触发 intent/delivery/gateway 持久化路径');
    }

    /**
     * 付款主体解析：session 残留空白 openid 必须 trim 后视为匿名；
     * auth 异常与 session 存在时必须 fail closed 为 unavailable。
     */
    public function testPaymentIntentOwnerResolutionStates(): void
    {
        $handoff = new OwnerProbeCheckoutHandoff();

        $handoff->authOpenid = '  oABC  ';
        $state = $handoff->ownerState();
        self::assertSame('active', $state['state']);
        self::assertSame('oABC', $state['openid'], '认证 openid 必须 trim');

        $handoff->authOpenid = null;
        $_SESSION['OPENID'] = '   ';
        $state = $handoff->ownerState();
        self::assertSame('anonymous', $state['state'], 'session 空白 openid trim 后视为匿名');
        self::assertSame('', $state['openid']);

        $_SESSION['OPENID'] = 'oSESSION';
        $state = $handoff->ownerState();
        self::assertSame('unavailable', $state['state'], '有 session openid 但认证缺失时必须 fail closed');
        self::assertSame('', $state['openid']);

        unset($_SESSION['OPENID']);
        $handoff->authThrows = true;
        $state = $handoff->ownerState();
        self::assertSame('unavailable', $state['state'], '认证解析异常必须 fail closed');
        self::assertSame('', $state['openid']);
    }

    /**
     * GRACE（刚过期）收银页必须把会话事实逐项投影：手机号/token/autoUse/
     * species/plan 字段与 prefill 摘要一个都不能丢。
     */
    public function testGracePageProjectsSessionFactsAndSummaryFields(): void
    {
        $orderNumber = '20260721123000abcdef51';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            [
                'method' => 'alipay',
                'auto_use' => 1,
                'species' => 'DOG',
                'summary' => [
                    'contact_name' => '李四',
                    'species' => 'cat',
                    'pet_name' => '咪咪',
                    'breed' => '英短',
                    'gender' => '母',
                    'color' => '灰',
                    'size' => '小型',
                    'lost_date' => '2026-07-01',
                    'lost_area' => '海淀区',
                    'lost_location' => '小区门口',
                    'description' => '戴红项圈',
                    'photos' => ['a.jpg', ['not-scalar'], false, 'b.jpg'],
                ],
            ]
        );
        $expiredAt = time() - 10;
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = $expiredAt;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = $expiredAt;
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame($orderNumber, $result->data['orderNumber'] ?? null);
        self::assertSame($expiredAt, $result->data['checkoutExpiresAt'] ?? null, '过期行 expires_at 必须原样进入 facts');
        self::assertSame(
            $expiredAt + CheckoutWindow::restartGraceSeconds(),
            $result->data['checkoutRestartExpiresAt'] ?? null,
            '重启宽限截止必须 = expires_at + restartGraceSeconds'
        );
        self::assertSame(
            (string) ($_SESSION['wxc_checkout_entries'][$checkoutId]['agreement_token'] ?? ''),
            $result->data['agreementToken'] ?? null,
            'grace 页 agreementToken 必须来自会话行'
        );
        self::assertSame('standard', $result->data['planType'] ?? null);
        self::assertSame('13800138000', $result->data['phone'] ?? null);
        self::assertSame($checkoutId, $result->data['checkoutId'] ?? null);
        self::assertSame(1, $result->data['autoUse'] ?? null);
        self::assertSame('DOG', $result->data['species'] ?? null, '会话物种归一化后进入 facts');
        self::assertSame(0, $result->data['remainingSeconds'] ?? null);
        $summary = $result->data['summary'] ?? [];
        self::assertSame('standard', $summary['planType'] ?? null);
        self::assertSame((string) ConfigLoader::getPlans('standard')['name'], $summary['planName'] ?? null);
        self::assertSame(3, $summary['validDays'] ?? null);
        self::assertSame(138.0, $summary['price'] ?? null);
        self::assertSame('13800138000', $summary['phone'] ?? null);
        self::assertSame('138****8000', $summary['maskedPhone'] ?? null);
        self::assertSame('李四', $summary['contactName'] ?? null);
        self::assertSame('CAT', $summary['species'] ?? null, 'prefill 物种优先于 input 物种');
        self::assertSame('猫咪', $summary['speciesLabel'] ?? null);
        self::assertSame('咪咪', $summary['petName'] ?? null);
        self::assertSame('英短', $summary['breed'] ?? null);
        self::assertSame('母', $summary['gender'] ?? null);
        self::assertSame('灰', $summary['color'] ?? null);
        self::assertSame('小型', $summary['size'] ?? null);
        self::assertSame('2026-07-01', $summary['lostDate'] ?? null);
        self::assertSame('海淀区', $summary['lostArea'] ?? null);
        self::assertSame('小区门口', $summary['lostLocation'] ?? null);
        self::assertSame('戴红项圈', $summary['description'] ?? null);
        self::assertSame(2, $summary['photoCount'] ?? null, '非标量照片必须过滤');
        self::assertSame(1, $summary['autoUse'] ?? null);
    }

    /**
     * prefill 物种非法时必须回落 input 物种；!in_array 反相或
     * '' ?? 短路都会把非法值透出或丢掉合法回落。
     */
    public function testGracePageFallsBackToInputSpeciesWhenPrefillSpeciesInvalid(): void
    {
        $orderNumber = '20260721123000abcdef52';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            [
                'method' => 'alipay',
                'species' => 'DOG',
                'summary' => ['species' => 'fish', 'pet_name' => '未知'],
            ]
        );
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        $summary = $result->data['summary'] ?? [];
        self::assertSame('DOG', $summary['species'] ?? null, 'prefill 物种非法 → 必须回落 input 物种');
        self::assertSame('狗狗', $summary['speciesLabel'] ?? null);
    }

    /**
     * 无 checkout 会话时摘要 prefill 必须来自 HomePrefillService::getRaw()：
     * `[] ?? getRaw()` 或三元分支交换都会把首页预填弄丢。
     */
    public function testCheckoutSummaryUsesHomePrefillWhenNoCheckoutSession(): void
    {
        $orderNumber = '20260721123000abcdef53';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SESSION['wxc_home_publish_prefill'] = [
            'captured_at' => time(),
            'species' => 'cat',
            'pet_name' => '花花',
        ];
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
        ]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        $summary = $result->data['summary'] ?? [];
        self::assertSame('CAT', $summary['species'] ?? null, '空会话时 prefill 必须取 getRaw()');
        self::assertSame('花花', $summary['petName'] ?? null);
    }

    /**
     * grace 页必须保留会话行 plan_type：'standard' ?? $row 短路会把
     * enhanced 会话降级成标准套餐价。
     */
    public function testGracePageWithEnhancedPlanKeepsPlanAndPrice(): void
    {
        $orderNumber = '20260721123000abcdef54';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            198.0,
            'enhanced',
            ['method' => 'alipay']
        );
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('enhanced', $result->data['planType'] ?? null, 'grace 页必须保留会话套餐');
        self::assertSame(198.0, $result->data['price'] ?? null);
        $summary = $result->data['summary'] ?? [];
        self::assertSame('enhanced', $summary['planType'] ?? null);
        self::assertSame(7, $summary['validDays'] ?? null);
    }

    /**
     * 非标准小写 method（如裸 HTTP 客户端 'get'）也必须按安全只读处理：
     * strtoupper 归一化被剥掉后小写 get 会落入 400 订单号分支。
     */
    public function testLowercaseGetMethodStillTreatedAsSafeRead(): void
    {
        $orderNumber = '20260721123000abcdef55';
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800138000',
            138.0,
            'standard',
            ['method' => 'alipay']
        );
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;
        $_SERVER['REQUEST_METHOD'] = 'get';
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $result = (new AnonymousCheckoutHandoff())->checkout(new Request());

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind, '小写 get 必须归一化为安全方法走 grace 页');
        self::assertSame($orderNumber, $result->data['orderNumber'] ?? null);
    }

    /**
     * POST 签发后页面 facts 的 agreementToken 必须取签发会话行，
     * '' ?? $token 短路会把新签 token 吞成空串。
     */
    public function testPostPageCarriesIssuedAgreementToken(): void
    {
        $orderNumber = '20260721123000abcdef56';
        $phone = '13800138000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => 'alipay',
        ]);

        $handoff = new GatewayProbeCheckoutHandoff();
        $result = $handoff->checkout(new Request());
        $checkoutId = (string) ($result->data['checkoutId'] ?? '');
        $row = $_SESSION['wxc_checkout_entries'][$checkoutId] ?? [];

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertNotSame('', (string) ($row['agreement_token'] ?? ''));
        self::assertSame(
            (string) ($row['agreement_token'] ?? ''),
            $result->data['agreementToken'] ?? null,
            '页面 agreementToken 必须等于新签发会话行的 agreement_token'
        );
    }

    /**
     * isTruthy 必须 trim+strtolower：' 1 '、'TRUE' 都是真值；
     * 去掉 trim 或 strtolower 会把 auto_public_authorized 误判为 false。
     */
    public function testTruthyAutoPublicAuthorizedAcceptsPaddedAndUppercaseTokens(): void
    {
        foreach ([' 1 ', 'TRUE', 'Yes'] as $idx => $posted) {
            $this->resetRequestGlobals();
            $orderNumber = '20260721123000abc' . sprintf('%05d', 570 + $idx);
            $phone = '13800138000';
            $price = (float) ConfigLoader::getPlans()['standard']['price'];
            $token = CheckoutGuard::issue($orderNumber, $phone, $price);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $this->replacePost([
                'order_number' => $orderNumber,
                'phone' => $phone,
                'plan_type' => 'standard',
                'agreement_token' => $token,
                'pay_method' => 'alipay',
                'auto_public_authorized' => $posted,
            ]);

            $handoff = new GatewayProbeCheckoutHandoff();
            $result = $handoff->checkout(new Request());

            self::assertSame(CheckoutHandoffResult::PAGE, $result->kind, "POST {$posted} 必须完成签发流程");
            self::assertSame(
                true,
                $handoff->lastAutoPublicAuthorized,
                "auto_public_authorized={$posted} 必须判真并透传 delivery"
            );
        }
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }

    private function replaceGet(array $query): void
    {
        $GLOBALS['_GET'] = $query;
    }

    private function replacePost(array $post): void
    {
        $GLOBALS['_POST'] = $post;
    }

    private function resetEnvDetectorCache(): void
    {
        $property = wxc_test_accessible((new ReflectionClass(EnvDetector::class))->getProperty('cached'));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, null);
    }

    private function mustCheckoutId(string $raw): CheckoutId
    {
        $id = CheckoutId::parse($raw);
        self::assertInstanceOf(CheckoutId::class, $id);

        return $id;
    }

    private function lockCheckout(string $raw): bool
    {
        $id = CheckoutId::parse($raw);

        return $id instanceof CheckoutId && CheckoutWindow::lockForProvider($id);
    }

    private function isCheckoutAwaiting(string $raw): bool
    {
        $id = CheckoutId::parse($raw);

        return $id instanceof CheckoutId && CheckoutWindow::inspectGet($id)->kind === BrowserCheckout::AWAITING;
    }

    /**
     * 续付驱动的最小订单行：未支付、未取消、窗口内、手机号合法。
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function resumeOrderRow(array $overrides = []): array
    {
        return array_merge([
            'order_number' => '20260721123000abcdef01',
            'pay_number' => '13800138000',
            'pay_plan' => '138',
            'vip_days' => 3,
            'pay_time_stamp' => null,
            'submit_time' => date('Y-m-d H:i:s', time() - 60),
            'order_state' => '',
            'trade_state' => '',
            'pay_name' => '张三',
            'pay_species' => 'dog',
            'pay_petname' => '豆豆',
            'pay_pettype' => '金毛',
            'pay_petsex' => '公',
            'pay_petsize' => '大型',
            'pay_furcolor' => '黄色',
            'pay_losttime' => '2026-07-20 12:00:00',
            'pay_lostarea' => '朝阳区',
            'pay_lostlocation' => '公园东门',
            'pay_content' => '走失时戴蓝色项圈',
            'pay_photos' => '["a.jpg","b.jpg"]',
        ], $overrides);
    }

    /**
     * 经 GET /app/payment/checkout?order_number=… 驱动续付决策：
     * 无 agreement_token → CheckoutGuard::verify 失败 → buildResumeResult。
     * @param array<string,mixed> $order
     */
    private function driveResumeCheckout(array $order, string $orderNumber = '20260721123000abcdef01'): CheckoutHandoffResult
    {
        $this->setDatabaseInstance(new ResumeOrderDatabaseStub($order));
        $this->replaceGet([
            'order_number' => $orderNumber,
            'plan_type' => 'standard',
            'method' => 'alipay',
        ]);

        return (new ResumingCheckoutHandoff('oRESUME_OPENID'))->checkout(new Request());
    }

    private function checkoutIdFromLocation(string $location): string
    {
        $parts = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $parts);
        $id = CheckoutId::parse((string) ($parts['checkout_id'] ?? ''));
        self::assertInstanceOf(CheckoutId::class, $id, '续付重定向必须携带合法 checkout_id');

        return $id->value();
    }

    private function setDatabaseInstance($db): void
    {
        wxc_test_database_instance_property()->setValue(null, $db);
    }

}

/**
 * 带登录态的续付接缝：仅覆盖 openid 来源，其余走生产路径。
 * Internal/CheckoutResumeService 由 CheckoutHandoff 内部构造，
 * 测试只能通过本根接缝驱动续付决策。
 */
final class ResumingCheckoutHandoff extends CheckoutHandoff
{
    private string $openid;

    public function __construct(string $openid)
    {
        $this->openid = $openid;
    }

    protected function getAuthenticatedOpenId(): ?string
    {
        return $this->openid;
    }
}

/** 续付订单快照 stub：wx_submitted_info 查询返回受控订单行。 */
final class ResumeOrderDatabaseStub extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    private ?array $order;

    /** @var array<string,mixed>|null 模拟 wx_payment_intents 中的 provider 进行中意图 */
    public ?array $intent = null;

    /** @param array<string,mixed>|null $order */
    public function __construct(?array $order)
    {
        $this->order = $order;
    }

    public function getRow($sql, $params = [])
    {
        if (strpos((string) $sql, 'FROM wx_submitted_info') !== false) {
            $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
            return $this->order;
        }
        if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
            $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
            return $this->intent;
        }
        return parent::getRow($sql, $params);
    }
}

final class AnonymousCheckoutHandoff extends CheckoutHandoff
{
    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }
}

class GatewayProbeCheckoutHandoff extends CheckoutHandoff
{
    /** @var string[] */
    public array $events = [];

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        $this->events[] = 'intent';
        return true;
    }

    /** @var bool|null 最近一次 delivery 收到的 autoPublicAuthorized 标志 */
    public ?bool $lastAutoPublicAuthorized = null;

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        $this->events[] = 'delivery';
        $this->lastAutoPublicAuthorized = $autoPublicAuthorized;
        return true;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        $this->events[] = 'gateway:' . $method;
        return new CheckoutHandoffFakeGateway();
    }
}

final class GatewayForbiddenCheckoutHandoff extends CheckoutHandoff
{
    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        throw new LogicException('HEAD must not create a provider gateway');
    }
}

final class FactoryProbeCheckoutHandoff extends CheckoutHandoff
{
    public function gatewayFor(string $method): ?PaymentGateway
    {
        return $this->createGateway($method);
    }
}

final class DeliveryFailureCheckoutHandoff extends CheckoutHandoff
{
    /** @var string[] */
    public array $events = [];

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        $this->events[] = 'intent';
        return true;
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        $this->events[] = 'delivery';
        return false;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        $this->events[] = 'gateway:' . $method;
        return new CheckoutHandoffFakeGateway();
    }
}

final class JsapiAuthFailureCheckoutHandoff extends CheckoutHandoff
{
    /** @var string[] */
    public array $events = [];

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        unset($context);
        $this->events[] = 'auth';
        return null;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        throw new LogicException('OAuth failure must stop before provider gateway creation');
    }
}

final class GatewayFailureCheckoutHandoff extends CheckoutHandoff
{
    /** @var string[] */
    public array $events = [];

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        unset($context);
        return 'openid-gateway-failure-test';
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        $this->events[] = 'intent';
        return true;
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        $this->events[] = 'delivery';
        return true;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        $this->events[] = 'gateway:' . $method;
        return new CheckoutHandoffFailingGateway();
    }
}

final class JsapiPayloadProbeCheckoutHandoff extends CheckoutHandoff
{
    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        unset($context);
        return 'openid-jsapi-probe';
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        return true;
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        return true;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        return new CheckoutHandoffJsapiProbeGateway();
    }
}

final class CheckoutHandoffJsapiProbeGateway implements PaymentGateway
{
    public function build(CheckoutContext $ctx): array
    {
        unset($ctx);
        return [
            'type' => 'wechat_jsapi',
            'theme' => 'wechat',
            'gateway' => ['note' => 'no jsApiParameters in payload'],
            'extraJs' => [],
        ];
    }
}

final class CheckoutHandoffFailingGateway implements PaymentGateway
{
    public function build(CheckoutContext $ctx): array
    {
        unset($ctx);
        return ['error' => '支付渠道暂时不可用', 'status' => 503];
    }
}

final class CheckoutHandoffFakeGateway implements PaymentGateway
{
    public function build(CheckoutContext $ctx): array
    {
        return [
            'type' => 'alipay',
            'theme' => 'alipay',
            'gateway' => ['mode' => 'pc', 'payForm' => '<form></form>'],
            'extraJs' => ['js/pages/payment-alipay.js'],
        ];
    }
}

/** 可控 draft 接缝：测试签发 extras 中 draft_id 边界（0/正数）。 */
final class DraftSeamCheckoutHandoff extends GatewayProbeCheckoutHandoff
{
    public ?int $draftId = null;

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        unset($ownerOpenid);
        return $this->draftId;
    }
}

/** 付款主体解析探针：暴露 protected resolvePaymentIntentOwner 供状态断言。 */
final class OwnerProbeCheckoutHandoff extends CheckoutHandoff
{
    /** @var string|null */
    public $authOpenid = null;

    public bool $authThrows = false;

    protected function getAuthenticatedOpenId(): ?string
    {
        if ($this->authThrows) {
            throw new RuntimeException('auth boom');
        }
        return $this->authOpenid;
    }

    /** @return array{state:string,openid:string} */
    public function ownerState(): array
    {
        return $this->resolvePaymentIntentOwner();
    }
}

/** 可配置 gateway build 结果：测试 error/status 透出与缺省回落。 */
final class ErrorGatewayCheckoutHandoff extends GatewayProbeCheckoutHandoff
{
    /** @var array<string,mixed> */
    public array $built = ['error' => '支付渠道暂时不可用', 'status' => 503];

    protected function createGateway(string $method): ?PaymentGateway
    {
        $this->events[] = 'gateway:' . $method;
        return new CheckoutHandoffConfigurableGateway($this->built);
    }
}

final class CheckoutHandoffConfigurableGateway implements PaymentGateway
{
    /** @var array<string,mixed> */
    private array $built;

    /** @param array<string,mixed> $built */
    public function __construct(array $built)
    {
        $this->built = $built;
    }

    public function build(CheckoutContext $ctx): array
    {
        unset($ctx);
        return $this->built;
    }
}

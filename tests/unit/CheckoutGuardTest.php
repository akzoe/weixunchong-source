<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutWindow.php';

/**
 * CheckoutGuard 单元测试
 * - 纯 session 操作，无需 DB
 * - 覆盖：issue/verify/consume/TTL 过期/手机号绑定
 */
final class CheckoutGuardTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_SESSION'] = [];
    }

    public function testIssueReturnsHexToken(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
    }

    public function testVerifyAcceptsCorrectToken(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertTrue(CheckoutGuard::verify('ORDER123', $token, '13800000000'));
    }

    public function testVerifyRejectsWrongToken(): void
    {
        CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertFalse(CheckoutGuard::verify('ORDER123', 'deadbeef', '13800000000'));
    }

    public function testVerifyRejectsWrongPhone(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertFalse(CheckoutGuard::verify('ORDER123', $token, '13900000000'));
    }

    public function testVerifyRejectsWrongOrder(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertFalse(CheckoutGuard::verify('ORDER999', $token, '13800000000'));
    }

    public function testVerifyRejectsEmptyInput(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertFalse(CheckoutGuard::verify('', $token, '13800000000'));
        self::assertFalse(CheckoutGuard::verify('ORDER123', '', '13800000000'));
    }

    public function testVerifyIsReusableBeforeConsume(): void
    {
        // checkStatus 轮询期间会多次 verify()，故设计上允许重复调用
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertTrue(CheckoutGuard::verify('ORDER123', $token, '13800000000'));
        self::assertTrue(CheckoutGuard::verify('ORDER123', $token, '13800000000'));
        self::assertTrue(CheckoutGuard::verify('ORDER123', $token, '13800000000'));
    }

    public function testConsumeInvalidatesToken(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertTrue(CheckoutGuard::verify('ORDER123', $token, '13800000000'));

        CheckoutGuard::consume('ORDER123');
        self::assertFalse(CheckoutGuard::verify('ORDER123', $token, '13800000000'));
    }

    public function testConsumeIsIdempotent(): void
    {
        CheckoutGuard::issue('ORDER123', '13800000000');
        CheckoutGuard::consume('ORDER123');
        CheckoutGuard::consume('ORDER123'); // 再次 consume 不应抛异常
        self::assertFalse(CheckoutGuard::verify('ORDER123', 'x', '13800000000'));
    }

    public function testGetPhoneReturnsBoundPhone(): void
    {
        CheckoutGuard::issue('ORDER123', '13800000000');
        self::assertSame('13800000000', CheckoutGuard::getPhone('ORDER123'));
    }

    public function testGetPhoneReturnsEmptyAfterConsume(): void
    {
        CheckoutGuard::issue('ORDER123', '13800000000');
        CheckoutGuard::consume('ORDER123');
        self::assertSame('', CheckoutGuard::getPhone('ORDER123'));
    }

    public function testGetPhoneReturnsEmptyForUnknownOrder(): void
    {
        self::assertSame('', CheckoutGuard::getPhone('UNKNOWN'));
    }

    public function testIssueCheckoutResolvesOpaquePayload(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef12', '13800000000', 138.0, 'standard', [
            'method' => 'wechat_native',
        ]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $checkoutId);
        $entry = CheckoutWindow::liveSessionRow($checkoutId);
        self::assertIsArray($entry);
        self::assertSame('20260606123456abcdef12', $entry['order_number']);
        self::assertSame('13800000000', $entry['phone']);
        self::assertSame('wechat_native', $entry['method']);
        self::assertArrayHasKey('agreement_token', $entry);
    }

    public function testResolveCheckoutForRestartAllowsRecentlyExpiredEntryOnly(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef12', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;

        self::assertNull(CheckoutWindow::liveSessionRow($checkoutId));

        $entry = $this->graceCheckoutRow($checkoutId);
        self::assertIsArray($entry);
        self::assertSame('20260606123456abcdef12', $entry['order_number']);

        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);
        self::assertNull($this->graceCheckoutRow($checkoutId));
    }

    public function testExtendCheckoutPaymentWindowRestoresRecentlyExpiredCheckout(): void
    {
        $orderNumber = '20260606123456abcdef13';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800000000', 138.0, 'standard', []);
        $token = (string) ($_SESSION['wxc_checkout_entries'][$checkoutId]['agreement_token'] ?? '');
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 10;
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time() - 10;

        self::assertNull(CheckoutWindow::liveSessionRow($checkoutId));
        self::assertSame(0, CheckoutGuard::remainingSeconds($orderNumber));

        $id = $this->mustCheckoutId($checkoutId);
        $decision = CheckoutWindow::resume($id);
        self::assertSame(ResumeDecision::EXTENDED, $decision->kind);
        $extended = CheckoutWindow::openForPay($id);

        self::assertInstanceOf(PayAccess::class, $extended);
        self::assertSame($checkoutId, CheckoutWindow::liveSessionRow($checkoutId)['checkout_id'] ?? null);
        self::assertGreaterThan(290, CheckoutGuard::remainingSeconds($orderNumber));
        self::assertLessThanOrEqual(CheckoutWindow::payTtlSeconds(), CheckoutGuard::remainingSeconds($orderNumber));
        self::assertTrue(CheckoutGuard::verify($orderNumber, $token, '13800000000', 138.0));
    }

    public function testExtendCheckoutPaymentWindowRejectsAwaitingConfirmationAndBeyondGrace(): void
    {
        $pendingId = CheckoutGuard::issueCheckout('20260606123456abcdef17', '13800000000', 138.0, 'standard', []);
        self::assertTrue($this->lockCheckout($pendingId));
        $_SESSION['wxc_checkout_entries'][$pendingId]['expires_at'] = time() - 10;
        $pending = $this->mustCheckoutId($pendingId);
        self::assertSame(ResumeDecision::AWAITING, CheckoutWindow::resume($pending)->kind);

        $staleId = CheckoutGuard::issueCheckout('20260606123456abcdef18', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$staleId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);
        $stale = $this->mustCheckoutId($staleId);
        self::assertSame(ResumeDecision::EXPIRED, CheckoutWindow::resume($stale)->kind);
        self::assertNull(CheckoutId::parse(''));
    }

    public function testRestartResolutionDoesNotDiscardLiveStatusProof(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef14', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['status_check_expires_at'] = time() + 600;

        self::assertNull($this->graceCheckoutRow($checkoutId));
        self::assertIsArray($this->statusCheckoutRow($checkoutId));
    }

    public function testRestartResolutionDoesNotDiscardLiveManagedClaimProof(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef15', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['managed_claim_expires_at'] = time() + 600;

        self::assertNull($this->graceCheckoutRow($checkoutId));
        self::assertIsArray($this->claimCheckoutRow($checkoutId));
    }

    public function testExpiredManagedClaimResolutionDoesNotDiscardLiveStatusProof(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef16', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['managed_claim_expires_at'] = time() - 1;
        $_SESSION['wxc_checkout_entries'][$checkoutId]['status_check_expires_at'] = time() + 600;

        self::assertNull($this->claimCheckoutRow($checkoutId));
        self::assertIsArray($this->statusCheckoutRow($checkoutId));
    }

    public function testManagedClaimKeepsPaidCheckoutAfterNormalPaymentProofExpires(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef12', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 1;
        $_SESSION['wxc_checkout_entries'][$checkoutId]['managed_claim_expires_at'] = time() + 600;

        self::assertNull(CheckoutWindow::liveSessionRow($checkoutId));
        $claim = $this->claimCheckoutRow($checkoutId);
        self::assertIsArray($claim);
        self::assertSame('20260606123456abcdef12', $claim['order_number']);
    }

    public function testConsumeCheckoutOnlyConsumesItsExactOpaqueProof(): void
    {
        $first = CheckoutGuard::issueCheckout('20260606123456abcdef12', '13800000000', 138.0, 'standard', []);
        $second = CheckoutGuard::issueCheckout('20260606123456abcdef12', '13800000000', 138.0, 'standard', []);

        CheckoutGuard::consumeCheckout($first, '20260606123456abcdef12');

        self::assertNull(CheckoutWindow::liveSessionRow($first));
        self::assertIsArray(CheckoutWindow::liveSessionRow($second));
        self::assertSame('13800000000', CheckoutGuard::getPhone('20260606123456abcdef12'));
    }

    public function testRemainingSecondsReflectsSessionExpiry(): void
    {
        CheckoutGuard::issue('ORDER123', '13800000000');
        $_SESSION['wxc_checkout_agreements']['ORDER123']['expires_at'] = time() + 90;

        $remaining = CheckoutGuard::remainingSeconds('ORDER123');
        self::assertGreaterThanOrEqual(89, $remaining);
        self::assertLessThanOrEqual(90, $remaining);
        self::assertSame(0, CheckoutGuard::remainingSeconds('UNKNOWN'));
    }

    public function testExpiredCheckoutStaysAvailableForReadOnlyStatusCheck(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef12', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 1;

        self::assertNull(CheckoutWindow::liveSessionRow($checkoutId));
        $entry = $this->statusCheckoutRow($checkoutId);
        self::assertIsArray($entry);
        self::assertSame('20260606123456abcdef12', $entry['order_number']);
        self::assertFalse($this->isCheckoutAwaiting($checkoutId));
    }

    public function testExpiredCheckoutResolutionDoesNotDiscardLiveStatusProof(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout('20260606123456abcdef13', '13800000000', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - (CheckoutWindow::restartGraceSeconds() + 1);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['status_check_expires_at'] = time() + 600;

        self::assertNull(CheckoutWindow::liveSessionRow($checkoutId));
        self::assertIsArray($this->statusCheckoutRow($checkoutId));
    }

    public function testPaymentConfirmationPendingIsBoundToItsOrder(): void
    {
        $waitingCheckout = CheckoutGuard::issueCheckout('20260813123456abcdef14', '13800000000', 138.0, 'standard', []);
        $otherCheckout = CheckoutGuard::issueCheckout('20260813123456abcdef15', '13900000000', 138.0, 'standard', []);
        self::assertTrue($this->lockCheckout($waitingCheckout));

        self::assertTrue(CheckoutWindow::pendingForOrder('20260813123456abcdef14'));
        self::assertFalse(CheckoutWindow::pendingForOrder('20260813123456abcdef15'));
        self::assertFalse(CheckoutWindow::pendingForOrder('unknown-order'));
        self::assertIsArray(CheckoutWindow::liveSessionRow($otherCheckout));
    }

    public function testPaymentCheckStatusRequiresCheckoutBoundProof(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/PaymentController.php');
        $start = strpos($source, 'public function checkStatus()');
        $end = strpos($source, 'protected function getAuthenticatedOpenId');
        self::assertIsInt($start);
        self::assertIsInt($end);
        $method = substr($source, $start, $end - $start);

        self::assertStringNotContainsString('CheckoutGuard::consume', $method);
        self::assertStringNotContainsString('UPDATE wx_voucher SET user_phone', $method);
        self::assertStringContainsString("if (\$checkoutId === '')", $method);
        self::assertStringContainsString('CheckoutWindow::openForStatus($id)', $method);
        self::assertStringContainsString("(\$checkoutSession['order_number'] ?? '')", $method);
        self::assertStringNotContainsString("query('order_number')", $method);
        self::assertStringNotContainsString("query('phone')", $method);
        self::assertStringNotContainsString("query('agreement_token')", $method);
        self::assertStringNotContainsString('queryOrder(', $method);
        self::assertStringNotContainsString('请先登录后查询订单', $method);
        self::assertStringContainsString('$openid !== null && $openid !== \'\' && $voucherOpenId !== \'\' && $voucherOpenId !== $openid', $method);
    }

    public function testPaymentStatusPollingViewsUseOpaqueCheckoutId(): void
    {
        foreach ([
            'views/pages/payment/partials/gateway_wechat.php',
            'views/pages/payment/partials/gateway_jsapi.php',
        ] as $relative) {
            $source = (string) file_get_contents(APP_ROOT . '/' . $relative);
            self::assertStringContainsString('checkout_id', $source, $relative);
            self::assertStringNotContainsString("'phone' =>", $this->extractPaymentDataBlock($source), $relative);
            self::assertStringNotContainsString("'agreement_token' =>", $this->extractPaymentDataBlock($source), $relative);
        }
    }

    private function extractPaymentDataBlock(string $source): string
    {
        $start = strpos($source, '$paymentData = [');
        if ($start === false) {
            $start = strpos($source, "'checkStatusParams' =>");
        }
        if ($start === false) {
            return $source;
        }
        $end = strpos($source, '];', $start);
        return $end === false ? substr($source, $start) : substr($source, $start, $end - $start + 2);
    }

    /**
     * H-05：JSAPI openid 解析的降级 catch 不得静默——吞异常可保留（有意降级），
     * 但 return null 前必须走 Logger::channel('payment')->error，否则授权链路
     * 真实异常（Config 缺失/Auth 内部错误）对运维完全不可见。
     */
    public function testResolveWechatJsapiOpenIdCatchLogsBeforeDegrading(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        $start = strpos($source, 'protected function resolveWechatJsapiOpenId');
        self::assertIsInt($start, 'resolveWechatJsapiOpenId 应存在');
        $end = strpos($source, 'private function resolveCheckoutSession', $start);
        self::assertIsInt($end);
        $method = substr($source, $start, $end - $start);

        $catchPos = strpos($method, 'catch (Throwable');
        self::assertIsInt($catchPos, '降级 catch 应存在');
        $catchBlock = substr($method, $catchPos);
        self::assertStringContainsString(
            "Logger::channel('payment')->error",
            $catchBlock,
            'JSAPI openid 解析降级前必须记录 payment 频道错误日志（H-05）'
        );
    }

    public function testExpiredTokenIsRejected(): void
    {
        $token = CheckoutGuard::issue('ORDER123', '13800000000');
        // 人为把过期时间改到过去
        $_SESSION['wxc_checkout_agreements']['ORDER123']['expires_at'] = time() - 10;

        self::assertFalse(CheckoutGuard::verify('ORDER123', $token, '13800000000'));
    }

    public function testPruneRemovesExpiredEntries(): void
    {
        CheckoutGuard::issue('ORDER_OLD', '13800000000');
        $_SESSION['wxc_checkout_agreements']['ORDER_OLD']['expires_at'] = time() - 10;

        // 新 issue 会触发 prune()
        CheckoutGuard::issue('ORDER_NEW', '13900000000');

        self::assertArrayNotHasKey(
            'ORDER_OLD',
            $_SESSION['wxc_checkout_agreements'],
            '过期条目应被 prune 清理'
        );
        self::assertArrayHasKey('ORDER_NEW', $_SESSION['wxc_checkout_agreements']);
    }

    public function testMultipleOrdersAreIndependent(): void
    {
        $t1 = CheckoutGuard::issue('ORDER1', '13800000000');
        $t2 = CheckoutGuard::issue('ORDER2', '13900000000');

        self::assertTrue(CheckoutGuard::verify('ORDER1', $t1, '13800000000'));
        self::assertTrue(CheckoutGuard::verify('ORDER2', $t2, '13900000000'));
        self::assertFalse(CheckoutGuard::verify('ORDER1', $t2, '13800000000'));

        CheckoutGuard::consume('ORDER1');
        self::assertFalse(CheckoutGuard::verify('ORDER1', $t1, '13800000000'));
        self::assertTrue(CheckoutGuard::verify('ORDER2', $t2, '13900000000'));
    }

    public function testIssueCheckoutBindsCheckoutIdToAgreement(): void
    {
        // bindCheckout 必须把 opaque checkout_id 回绑到协议行——
        // consumeCheckout/consumeBoundAgreement 靠它定位要消费的那份同意证明。
        $orderNumber = '20260606123456abcdef51';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800000000', 138.0, 'standard', []);

        self::assertSame(
            $checkoutId,
            $_SESSION['wxc_checkout_agreements'][$orderNumber]['checkout_id'] ?? null,
            '协议行必须记录其签发的 checkout_id'
        );
    }

    public function testRenewExpiryPreservesExistingTokenAndPhoneWithEmptyWindowRow(): void
    {
        // restart 续期只更新 expires_at；windowRow 为空时 token/phone 必须原样保留。
        $orderNumber = 'ORDER_RENEW';
        $token = CheckoutGuard::issue($orderNumber, '13800000000');

        CheckoutGuard::renewExpiry($orderNumber, time() + 600, []);

        self::assertTrue(
            CheckoutGuard::verify($orderNumber, $token, '13800000000'),
            '空 windowRow 续期不得清空 token/phone'
        );
        self::assertSame('13800000000', CheckoutGuard::getPhone($orderNumber));
    }

    public function testRenewExpiryPrefersWindowRowFactsOverStoredAgreement(): void
    {
        // restart 后以 window row（agreement_token/phone/checkout_id）为准刷新协议行，
        // 否则协议行滞留旧事实，verify/getPhone 与新会话脱节。
        $orderNumber = 'ORDER_RENEW2';
        CheckoutGuard::issue($orderNumber, '13800000000');

        CheckoutGuard::renewExpiry($orderNumber, time() + 600, [
            'agreement_token' => 'window-token-2',
            'phone' => '13900000000',
            'checkout_id' => 'deadbeefdeadbeefdeadbeefdeadbeef',
        ]);

        $row = $_SESSION['wxc_checkout_agreements'][$orderNumber];
        self::assertSame('window-token-2', $row['token']);
        self::assertSame('13900000000', $row['phone']);
        self::assertSame('deadbeefdeadbeefdeadbeefdeadbeef', $row['checkout_id']);
    }

    public function testRenewExpiryKeepsBoundCheckoutIdWhenWindowRowOmitsIt(): void
    {
        // windowRow 缺 checkout_id 时必须保留已绑定的值，否则续期后
        // consume()/consumeCheckout 失去定位凭证、协议行无法销毁。
        $orderNumber = 'ORDER_RENEW3';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800000000', 138.0, 'standard', []);
        self::assertNotSame('', $checkoutId);

        CheckoutGuard::renewExpiry($orderNumber, time() + 600, ['phone' => '13900000000']);

        self::assertSame(
            $checkoutId,
            $_SESSION['wxc_checkout_agreements'][$orderNumber]['checkout_id'] ?? null,
            'windowRow 缺省字段必须保留既有 checkout_id 绑定'
        );
    }

    public function testConsumeBoundAgreementTrimsPaddedOrderNumber(): void
    {
        // 支付完成路径传入的单号可能带空白；必须 trim 后定位绑定行，否则协议残留可重放。
        $orderNumber = '20260606123456abcdef52';
        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, '13800000000', 138.0, 'standard', []);
        $id = CheckoutId::parse($checkoutId);
        self::assertInstanceOf(CheckoutId::class, $id);

        CheckoutGuard::consumeBoundAgreement($id, ' ' . $orderNumber . ' ');

        self::assertArrayNotHasKey($orderNumber, $_SESSION['wxc_checkout_agreements'] ?? []);
    }

    public function testVerifyRejectsTokenAtExactExpiryBoundary(): void
    {
        // expires_at == now → 协议已过期，不得放行。
        $orderNumber = 'ORDER_BOUNDARY';
        $token = CheckoutGuard::issue($orderNumber, '13800000000');
        $_SESSION['wxc_checkout_agreements'][$orderNumber]['expires_at'] = time();

        self::assertFalse(CheckoutGuard::verify($orderNumber, $token, '13800000000'));
    }

    public function testVerifyRejectsAmountOffByExactlyOneCent(): void
    {
        // 金额绑定必须按整数分比较：abs()<0.01 的浮点容差会把恰好差 1 分的
        // 篡改金额误判放行（138.01-138.0≈0.009999999999991）。
        $orderNumber = 'ORDER_CENT';
        $token = CheckoutGuard::issue($orderNumber, '13800000000', 138.0);

        self::assertFalse(CheckoutGuard::verify($orderNumber, $token, '13800000000', 138.01));
        self::assertFalse(CheckoutGuard::verify($orderNumber, $token, '13800000000', 137.99));
        self::assertTrue(CheckoutGuard::verify($orderNumber, $token, '13800000000', 138.0));
    }

    public function testConsumeAfterIssueCheckoutInvalidatesAgreement(): void
    {
        // issueCheckout 流程支付完成后 consume() 必须同时销毁协议行，
        // 否则一次性同意证明可被重放（消费语义缺口）。
        $orderNumber = '20260606123456abcdef53';
        CheckoutGuard::issueCheckout($orderNumber, '13800000000', 138.0, 'standard', []);
        $token = (string) ($_SESSION['wxc_checkout_agreements'][$orderNumber]['token'] ?? '');
        self::assertNotSame('', $token);

        CheckoutGuard::consume($orderNumber);

        self::assertFalse(CheckoutGuard::verify($orderNumber, $token, '13800000000'));
        self::assertArrayNotHasKey($orderNumber, $_SESSION['wxc_checkout_agreements'] ?? []);
    }

    /**
     * 唯一遮罩实现属于 ViewHelper；PaymentOperations 只消费它的输出。
     */
    public function testPaymentOperationsDoesNotKeepPrivatePhoneMaskCopy(): void
    {
        $module = APP_ROOT . '/core/modules/PaymentOperations';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($module, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            self::assertDoesNotMatchRegularExpression(
                '/function\s+maskPhone\s*\(/',
                (string) file_get_contents($file->getPathname()),
                $file->getPathname() . ' 不得自带 maskPhone 私有副本（唯一实现在 ViewHelper）'
            );
        }
    }

    private function mustCheckoutId(string $raw): CheckoutId
    {
        $id = CheckoutId::parse($raw);
        self::assertInstanceOf(CheckoutId::class, $id);

        return $id;
    }

    /** @return array<string,mixed>|null */
    private function graceCheckoutRow(string $raw): ?array
    {
        $id = CheckoutId::parse($raw);
        if (!$id instanceof CheckoutId) {
            return null;
        }
        $view = CheckoutWindow::inspectGet($id);

        return $view->kind === BrowserCheckout::GRACE ? $view->graceAccess()->toArray() : null;
    }

    /** @return array<string,mixed>|null */
    private function statusCheckoutRow(string $raw): ?array
    {
        $id = CheckoutId::parse($raw);
        if (!$id instanceof CheckoutId) {
            return null;
        }
        $proof = CheckoutWindow::openForStatus($id);

        return $proof instanceof StatusProof ? $proof->toArray() : null;
    }

    /** @return array<string,mixed>|null */
    private function claimCheckoutRow(string $raw): ?array
    {
        $id = CheckoutId::parse($raw);
        if (!$id instanceof CheckoutId) {
            return null;
        }
        $proof = CheckoutWindow::openForClaim($id);

        return $proof instanceof ClaimProof ? $proof->toArray() : null;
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
}

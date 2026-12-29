<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/ConfigLoader.php';
require_once APP_ROOT . '/core/modules/Logging/Logger.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutWindow.php';

final class CheckoutWindowTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_SESSION'] = [];
    }

    public function testResumeExtendsRecentlyExpiredWindowAndIsIdempotent(): void
    {
        $id = $this->mintCheckout('20260911123456abcdef12');
        $_SESSION['wxc_checkout_entries'][$id->value()]['expires_at'] = time() - 10;

        $first = CheckoutWindow::resume($id);
        $second = CheckoutWindow::resume($id);

        self::assertSame(ResumeDecision::EXTENDED, $first->kind);
        $firstId = $first->redirectId();
        $secondId = $second->redirectId();
        self::assertInstanceOf(CheckoutId::class, $firstId);
        self::assertInstanceOf(CheckoutId::class, $secondId);
        self::assertTrue($id->equals($firstId));
        self::assertTrue($id->equals($secondId));
        self::assertNotNull(CheckoutWindow::openForPay($id));
        self::assertSame(1, $this->checkoutCountForOrder('20260911123456abcdef12'));
    }

    public function testReleaseProviderLockClearsAwaitingSoPayCanResume(): void
    {
        $id = $this->mintCheckout('20260911123456abcdef29');
        self::assertTrue(CheckoutWindow::lockForProvider($id));
        self::assertTrue(CheckoutWindow::pendingForOrder('20260911123456abcdef29'));
        self::assertSame(BrowserCheckout::AWAITING, CheckoutWindow::inspectGet($id)->kind);

        self::assertTrue(CheckoutWindow::releaseProviderLock($id));
        self::assertFalse(CheckoutWindow::pendingForOrder('20260911123456abcdef29'));
        self::assertSame(BrowserCheckout::PAY, CheckoutWindow::inspectGet($id)->kind);
        self::assertNotNull(CheckoutWindow::openForPay($id));
        self::assertFalse(CheckoutWindow::releaseProviderLock($id));
    }

    public function testResumeDoesNotReopenAwaitingConfirmation(): void
    {
        $id = $this->mintCheckout('20260911123456abcdef13');
        self::assertTrue(CheckoutWindow::lockForProvider($id));

        $decision = CheckoutWindow::resume($id);

        self::assertSame(ResumeDecision::AWAITING, $decision->kind);
        self::assertTrue($decision->isAwaitingConfirmation());
        self::assertNull(CheckoutWindow::openForPay($id));
        self::assertSame(BrowserCheckout::AWAITING, CheckoutWindow::inspectGet($id)->kind);
    }

    public function testInspectGetOmitsGraceWhileLatchedAfterPayExpiry(): void
    {
        $id = $this->mintCheckout('20260911123456abcdef14');
        self::assertTrue(CheckoutWindow::lockForProvider($id));
        $_SESSION['wxc_checkout_entries'][$id->value()]['expires_at'] = time() - 10;

        $view = CheckoutWindow::inspectGet($id);

        self::assertSame(BrowserCheckout::AWAITING, $view->kind);
        self::assertTrue(CheckoutWindow::resume($id)->isAwaitingConfirmation());
    }

    public function testInspectGetGraceOffersRestartWhileAwaitingDoesNot(): void
    {
        $graceId = $this->mintCheckout('20260911123456abcdef15');
        $_SESSION['wxc_checkout_entries'][$graceId->value()]['expires_at'] = time() - 10;

        $awaitingId = $this->mintCheckout('20260911123456abcdef16');
        self::assertTrue(CheckoutWindow::lockForProvider($awaitingId));
        $_SESSION['wxc_checkout_entries'][$awaitingId->value()]['expires_at'] = time() - 10;

        $grace = CheckoutWindow::inspectGet($graceId);
        $awaiting = CheckoutWindow::inspectGet($awaitingId);

        self::assertSame(BrowserCheckout::GRACE, $grace->kind);
        self::assertSame(BrowserCheckout::AWAITING, $awaiting->kind);
        self::assertNull(CheckoutWindow::openForPay($graceId));
        self::assertNull(CheckoutWindow::openForPay($awaitingId));

        $graceResume = CheckoutWindow::resume($graceId);
        $awaitingResume = CheckoutWindow::resume($awaitingId);

        self::assertSame(ResumeDecision::EXTENDED, $graceResume->kind);
        $graceRedirect = $graceResume->redirectId();
        self::assertInstanceOf(CheckoutId::class, $graceRedirect);
        self::assertTrue($graceId->equals($graceRedirect));
        self::assertNotNull(CheckoutWindow::openForPay($graceId));
        self::assertSame(ResumeDecision::AWAITING, $awaitingResume->kind);
        self::assertNull(CheckoutWindow::openForPay($awaitingId));
    }

    public function testResumeFollowsSuccessorInsteadOfAbandonedId(): void
    {
        $abandoned = $this->mintCheckout('20260911123456abcdef17');
        $successor = $this->mintCheckout('20260911123456abcdef18');
        $row = $_SESSION['wxc_checkout_entries'][$abandoned->value()] ?? [];
        $row['restarted_checkout_id'] = $successor->value();
        $row['expires_at'] = time();
        $_SESSION['wxc_checkout_entries'][$abandoned->value()] = $row;

        $decision = CheckoutWindow::resume($abandoned);
        $view = CheckoutWindow::inspectGet($abandoned);

        self::assertSame(ResumeDecision::FOLLOW, $decision->kind);
        $followId = $decision->redirectId();
        self::assertInstanceOf(CheckoutId::class, $followId);
        self::assertTrue($successor->equals($followId));
        self::assertSame(BrowserCheckout::FOLLOW, $view->kind);
        self::assertTrue($successor->equals($view->followId()));
        self::assertNull(CheckoutWindow::openForPay($abandoned));
        self::assertNotNull(CheckoutWindow::openForPay($successor));
    }

    public function testResumeOfLivePayableWindowKeepsSameId(): void
    {
        $id = $this->mintCheckout('20260911123456abcdef19');

        $first = CheckoutWindow::resume($id);
        $second = CheckoutWindow::resume($id);

        self::assertSame(ResumeDecision::EXTENDED, $first->kind);
        $redirect = $first->redirectId();
        self::assertInstanceOf(CheckoutId::class, $redirect);
        self::assertTrue($id->equals($redirect));
        self::assertNotNull(CheckoutWindow::openForPay($id));
        self::assertSame(1, $this->checkoutCountForOrder('20260911123456abcdef19'));
    }

    public function testResumeMissingCheckoutIsExpired(): void
    {
        $id = CheckoutId::generate();

        self::assertSame(ResumeDecision::EXPIRED, CheckoutWindow::resume($id)->kind);
        self::assertSame(BrowserCheckout::MISSING, CheckoutWindow::inspectGet($id)->kind);
        self::assertNull(CheckoutWindow::openForPay($id));
    }

    public function testFollowIdOnMissingCheckoutThrowsRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BrowserCheckout has no successor');
        BrowserCheckout::missing()->followId();
    }

    public function testGraceAccessOnMissingCheckoutThrowsRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BrowserCheckout is not in grace');
        BrowserCheckout::missing()->graceAccess();
    }

    public function testLockForProviderRejectsGraceWindow(): void
    {
        // grace（刚过期待重启）会话不得被打上 provider awaiting 锁，
        // 否则同订单会被 pendingForOrder 误判为"支付确认中"。
        $id = $this->mintCheckout('20260911123456abcdef20');
        $_SESSION['wxc_checkout_entries'][$id->value()]['expires_at'] = time() - 10;

        self::assertFalse(CheckoutWindow::lockForProvider($id));
        $row = $_SESSION['wxc_checkout_entries'][$id->value()] ?? [];
        self::assertNotSame('awaiting_confirmation', $row['payment_attempt_state'] ?? null);
    }

    public function testPendingForOrderTrimsPaddedOrderNumber(): void
    {
        $orderNumber = '20260911123456abcdef21';
        $id = $this->mintCheckout($orderNumber);
        self::assertTrue(CheckoutWindow::lockForProvider($id));

        self::assertTrue(CheckoutWindow::pendingForOrder(' ' . $orderNumber . ' '));
    }

    public function testPendingForOrderPrunesFullyStaleAwaitingEntry(): void
    {
        // 过期超出 grace/status/claim 三个窗口的 awaiting 残留必须被 prune 清除，
        // 否则陈年死会话会让同单号续付永远停在"付款确认中"。
        $orderNumber = '20260911123456abcdef22';
        $id = $this->mintCheckout($orderNumber);
        $past = time() - 7200;
        $_SESSION['wxc_checkout_entries'][$id->value()] = array_merge(
            $_SESSION['wxc_checkout_entries'][$id->value()],
            [
                'payment_attempt_state' => 'awaiting_confirmation',
                'expires_at' => $past,
                'status_check_expires_at' => $past,
                'managed_claim_expires_at' => $past,
            ]
        );

        self::assertFalse(CheckoutWindow::pendingForOrder($orderNumber));
        self::assertArrayNotHasKey($id->value(), $_SESSION['wxc_checkout_entries']);
    }

    public function testConsumeClearsBoundAgreement(): void
    {
        // consume 必须同时清掉订单号绑定的协议会话，否则一次性 agreement 可被重放。
        $orderNumber = '20260911123456abcdef23';
        $id = $this->mintCheckout($orderNumber);
        $token = (string) ($_SESSION['wxc_checkout_agreements'][$orderNumber]['token'] ?? '');
        self::assertNotSame('', $token);

        CheckoutWindow::consume($id, $orderNumber);

        self::assertArrayNotHasKey($orderNumber, $_SESSION['wxc_checkout_agreements'] ?? []);
        self::assertFalse(CheckoutGuard::verify($orderNumber, $token, '13800000000', 138.0));
    }

    public function testSuccessorToDeadCheckoutIsGoneNotFollow(): void
    {
        // restarted_checkout_id 指向已死会话时原会话是 GONE，不得伪装成 FOLLOW 活链。
        $abandoned = $this->mintCheckout('20260911123456abcdef24');
        $deadSuccessor = $this->mintCheckout('20260911123456abcdef25');
        $_SESSION['wxc_checkout_entries'][$deadSuccessor->value()] = array_merge(
            $_SESSION['wxc_checkout_entries'][$deadSuccessor->value()],
            [
                'expires_at' => time() - 7200,
                'status_check_expires_at' => time() - 7200,
                'managed_claim_expires_at' => time() - 7200,
            ]
        );
        $row = $_SESSION['wxc_checkout_entries'][$abandoned->value()];
        $row['restarted_checkout_id'] = $deadSuccessor->value();
        $_SESSION['wxc_checkout_entries'][$abandoned->value()] = $row;

        self::assertSame(BrowserCheckout::MISSING, CheckoutWindow::inspectGet($abandoned)->kind);
        self::assertSame(ResumeDecision::EXPIRED, CheckoutWindow::resume($abandoned)->kind);
    }

    public function testAwaitingClassificationRequiresLiveStatusWindow(): void
    {
        // status_check_expires_at 恰为当前时刻 → 状态查询窗口已闭合，latched 不得再归 AWAITING。
        $id = $this->mintCheckout('20260911123456abcdef26');
        $now = time();
        $_SESSION['wxc_checkout_entries'][$id->value()] = array_merge(
            $_SESSION['wxc_checkout_entries'][$id->value()],
            [
                'payment_attempt_state' => 'awaiting_confirmation',
                'status_check_expires_at' => $now,
                'expires_at' => $now - 10,
            ]
        );

        self::assertSame(BrowserCheckout::MISSING, CheckoutWindow::inspectGet($id)->kind);
    }

    public function testGraceClassificationEndsAtExactGraceBoundary(): void
    {
        // expires_at + restartGraceSeconds() == now → 超出可重启边界，必须 GONE。
        $id = $this->mintCheckout('20260911123456abcdef27');
        $_SESSION['wxc_checkout_entries'][$id->value()]['expires_at'] =
            time() - CheckoutWindow::restartGraceSeconds();

        self::assertSame(BrowserCheckout::MISSING, CheckoutWindow::inspectGet($id)->kind);
    }

    public function testParseRejectsNonCanonicalCheckoutIds(): void
    {
        self::assertNull(CheckoutId::parse(''));
        self::assertNull(CheckoutId::parse(str_repeat('a', 31)));
        self::assertNull(CheckoutId::parse(str_repeat('a', 33)));
        self::assertNull(CheckoutId::parse(str_repeat('g', 32)));
        $id = CheckoutId::parse(strtoupper(str_repeat('ab', 16)));
        self::assertInstanceOf(CheckoutId::class, $id);
        self::assertSame(str_repeat('ab', 16), $id->value());
    }

    public function testOpenForClaimRejectsAtClaimExpiryBoundary(): void
    {
        // managed_claim_expires_at == now → 认领窗口已闭合，不得再发 ClaimProof。
        $id = $this->mintCheckout('20260911123456abcdef28');
        $_SESSION['wxc_checkout_entries'][$id->value()]['managed_claim_expires_at'] = time();

        self::assertNull(CheckoutWindow::openForClaim($id));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPayTtlSecondsIsClampedToSessionLifetime(): void
    {
        $dir = APP_ROOT . '/tmp/' . date('Ymd_His') . '_checkout_config_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        try {
            file_put_contents(
                $dir . '/timeouts.php',
                "<?php\nreturn ['session.frontend_lifetime' => 60, 'payment.checkout_guard_ttl' => 600];\n"
            );
            ConfigLoader::init($dir);
            ConfigLoader::clear('timeouts');
            Logger::setLogDir($dir);

            self::assertSame([60, 60], [CheckoutWindow::payTtlSeconds(), CheckoutWindow::payTtlSeconds()]);
        } finally {
            Logger::reset();
            ConfigLoader::init();
            ConfigLoader::clear('timeouts');
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                rmdir($dir);
            }
        }
    }

    private function mintCheckout(string $orderNumber): CheckoutId
    {
        $raw = CheckoutGuard::issueCheckout($orderNumber, '13800000000', 138.0, 'standard', []);
        $id = CheckoutId::parse($raw);
        self::assertInstanceOf(CheckoutId::class, $id);

        return $id;
    }

    private function checkoutCountForOrder(string $orderNumber): int
    {
        $count = 0;
        foreach ($_SESSION['wxc_checkout_entries'] ?? [] as $entry) {
            if (is_array($entry) && (string) ($entry['order_number'] ?? '') === $orderNumber) {
                $count++;
            }
        }

        return $count;
    }
}

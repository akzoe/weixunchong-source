<?php
declare(strict_types=1);

require_once __DIR__ . '/CheckoutGuard.php';
require_once __DIR__ . '/CheckoutWindow.php';
require_once __DIR__ . '/../../model/PaymentIntentStatus.php';
require_once __DIR__ . '/PendingVoucherStatus.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherClaimService.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';

final class PaymentReturn
{
    private const ANONYMOUS_CLAIM_SESSION_KEY = 'wxc_anonymous_claim_tokens';
    private const LEGACY_FAILURE_RECOVERY_SESSION_KEY = 'wxc_legacy_payment_recoveries';

    private Database $db;
    private VoucherRepository $vouchers;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->vouchers = new VoucherRepository($this->db);
    }

    /** @return array<string,mixed> */
    public function resolve(string $voucherCode, string $orderNumber, string $sessionOpenid): array
    {
        $voucherCode = trim($voucherCode);
        $orderNumber = trim($orderNumber);
        $sessionOpenid = trim($sessionOpenid);

        $voucher = null;
        if ($voucherCode === '' && $orderNumber !== '') {
            $voucher = $this->vouchers->findSuccessPayloadByOutTradeNoForPaymentReturn($orderNumber);
            $voucherCode = trim((string) ($voucher['voucher_code'] ?? ''));
        } elseif ($voucherCode !== '') {
            $voucher = $this->vouchers->findSuccessPayloadByCodeForPaymentReturn($voucherCode);
            if ($voucher && $orderNumber === '') {
                $orderNumber = trim((string) ($voucher['out_trade_no'] ?? ''));
            }
        }

        if (!$voucher && $orderNumber !== '') {
            if (!$this->hasCheckoutProof($orderNumber)) {
                return $this->recovery(
                    '暂时无法确认支付结果',
                    '请回到刚才付款的页面，稍后再查看结果。',
                    'missing_checkout_proof'
                );
            }
            return ['kind' => 'processing', 'order_number' => $orderNumber];
        }

        if ($voucher) {
            $voucherOpenid = trim((string) ($voucher['user_openid'] ?? ''));
            if ($voucherOpenid !== '' && ($sessionOpenid === '' || !hash_equals($voucherOpenid, $sessionOpenid))) {
                return $this->recovery(
                    '暂时无法确认支付结果',
                    '请回到刚才付款的页面，稍后再查看结果。',
                    'subject_mismatch'
                );
            }
        }

        if ($voucher && ($voucher['user_openid'] ?? null) === null) {
            if (!$this->canRevealAnonymousClaim($voucher, $orderNumber)) {
                return $this->recovery(
                    '请从原支付页面进入',
                    '请回到原来的付款成功页领取凭证。若已付款，请勿重复付款。',
                    'anonymous_proof_missing'
                );
            }

            $token = $this->storedAnonymousClaimToken((string) $voucher['voucher_code'], $orderNumber);
            return [
                'kind' => 'anonymous',
                'voucher' => $voucher,
                'claim_token' => $token,
                'can_request_claim_token' => $token === '' && CheckoutGuard::getPhone($orderNumber) !== '',
            ];
        }

        $voucherStatus = (string) ($voucher['status'] ?? '');
        if ($voucherStatus === VoucherStatus::USED && !empty($voucher['order_id'])) {
            $submitted = $this->db->getRow(
                'SELECT order_number FROM wx_submitted_info WHERE id = ? AND openid = ? LIMIT 1',
                [(int) $voucher['order_id'], $sessionOpenid]
            );
            $submittedOrderNumber = trim((string) ($submitted['order_number'] ?? ''));
            if ($submittedOrderNumber !== '') {
                return $this->redirect('/app/order?n=' . rawurlencode($submittedOrderNumber));
            }
        }

        if ($voucherStatus !== VoucherStatus::PENDING) {
            return $this->redirect('/app/orders');
        }

        return $this->redirect('/app/orders?status=pending_use');
    }

    /** @return array{kind:string,recovery_id?:string} */
    public function legacyClaimStatus(string $checkoutId, string $recoveryId = ''): array
    {
        $orderNumber = $this->legacyRecoveryOrderNumber($recoveryId);
        if ($orderNumber === '') {
            $checkout = CheckoutWindow::liveSessionRow(trim($checkoutId));
            if (!is_array($checkout)) {
                return ['kind' => 'denied'];
            }
            $orderNumber = trim((string) ($checkout['order_number'] ?? ''));
            if (!InputFilter::validateOrderNumber($orderNumber)) {
                return ['kind' => 'denied'];
            }
            $recoveryId = $this->issueLegacyFailureRecoverySeed($checkoutId);
        }

        if ($this->vouchers->findSuccessPayloadByOutTradeNoForPaymentReturn($orderNumber)) {
            return ['kind' => 'ready'];
        }
        if ($this->isLegacyTerminalFailure($orderNumber)) {
            $recoveryId = $this->storeLegacyFailureRecovery($orderNumber, true);
            return $recoveryId !== ''
                ? ['kind' => 'failed', 'recovery_id' => $recoveryId]
                : ['kind' => 'denied'];
        }
        return ['kind' => 'pending'];
    }

    /**
     * Seeds a session-bound opaque route while the checkout proof is valid.
     * It grants no payment, retry, claim or data-read authority on its own.
     */
    public function issueLegacyFailureRecoverySeed(string $checkoutId): string
    {
        $checkout = CheckoutWindow::liveSessionRow($checkoutId);
        if (!is_array($checkout)) {
            return '';
        }
        $orderNumber = trim((string) ($checkout['order_number'] ?? ''));
        if (!InputFilter::validateOrderNumber($orderNumber)) {
            return '';
        }

        return $this->storeLegacyFailureRecovery($orderNumber);
    }

    /** @return array{kind:string,order_number?:string} */
    public function legacyRecovery(string $recoveryId): array
    {
        $recoveryId = trim($recoveryId);
        if (!preg_match('/^[a-f0-9]{32}$/', $recoveryId)) {
            return ['kind' => 'denied'];
        }
        $entry = $_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY][$recoveryId] ?? null;
        if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) <= time()) {
            unset($_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY][$recoveryId]);
            return ['kind' => 'denied'];
        }
        $orderNumber = trim((string) ($entry['order_number'] ?? ''));
        if (!InputFilter::validateOrderNumber($orderNumber)) {
            return ['kind' => 'denied'];
        }
        if ($this->vouchers->findSuccessPayloadByOutTradeNoForPaymentReturn($orderNumber)) {
            return ['kind' => 'resolved'];
        }
        return $this->isLegacyTerminalFailure($orderNumber)
            ? ['kind' => 'needs_manual_review', 'order_number' => $orderNumber]
            : ['kind' => 'processing'];
    }

    private function isLegacyTerminalFailure(string $orderNumber): bool
    {
        $intent = $this->db->getRow(
            'SELECT id FROM wx_payment_intents WHERE out_trade_no = ? AND status = ? LIMIT 1',
            [$orderNumber, PaymentIntentStatus::MATCHED]
        );
        if (!is_array($intent)) {
            return false;
        }
        $pending = $this->db->getRow(
            'SELECT status FROM wx_pending_vouchers WHERE out_trade_no = ? ORDER BY id DESC LIMIT 1',
            [$orderNumber]
        );
        return is_array($pending)
            && (string) ($pending['status'] ?? '') === PendingVoucherStatus::FAILED;
    }

    private function legacyRecoveryOrderNumber(string $recoveryId): string
    {
        $entry = $_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY][trim($recoveryId)] ?? null;
        if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) <= time()) {
            return '';
        }

        $orderNumber = trim((string) ($entry['order_number'] ?? ''));
        return InputFilter::validateOrderNumber($orderNumber) ? $orderNumber : '';
    }

    private function storeLegacyFailureRecovery(string $orderNumber, bool $refreshTtl = false): string
    {
        $ttl = min(
            ConfigLoader::getTimeout('payment.legacy_failure_recovery_ttl', 7200),
            ConfigLoader::getTimeout('session.frontend_lifetime', 7200)
        );
        if ($ttl <= 0) {
            return '';
        }
        $all = $_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY] ?? [];
        if (is_array($all)) {
            foreach ($all as $recoveryId => $entry) {
                if (is_array($entry)
                    && (int) ($entry['expires_at'] ?? 0) > time()
                    && hash_equals($orderNumber, (string) ($entry['order_number'] ?? ''))
                ) {
                    if ($refreshTtl && empty($entry['terminal_failure_seen_at'])) {
                        $_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY][$recoveryId]['expires_at'] = time() + $ttl;
                        $_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY][$recoveryId]['terminal_failure_seen_at'] = time();
                    }
                    return (string) $recoveryId;
                }
            }
        }

        $recoveryId = bin2hex(random_bytes(16));
        $_SESSION[self::LEGACY_FAILURE_RECOVERY_SESSION_KEY][$recoveryId] = [
            'order_number' => $orderNumber,
            'expires_at' => time() + $ttl,
        ];
        return $recoveryId;
    }

    /** @return array<string,mixed> */
    public function issueClaim(string $voucherCode, string $orderNumber): array
    {
        $voucherCode = trim($voucherCode);
        $orderNumber = trim($orderNumber);
        if ($voucherCode === '' || $orderNumber === '' || !InputFilter::validateOrderNumber($orderNumber)) {
            return $this->claimError(400, '参数无效');
        }

        $voucher = $this->vouchers->findClaimPayloadByCodeForAnonymousClaim($voucherCode);
        if (!$voucher || ($voucher['user_openid'] ?? null) !== null) {
            return $this->claimError(404, '领取入口不可用');
        }
        if ((string) ($voucher['status'] ?? '') !== VoucherStatus::PENDING) {
            return $this->claimError(409, '该凭证当前状态不支持领取，请返回原支付页面重新进入');
        }
        if (!$this->canRevealAnonymousClaim($voucher, $orderNumber)) {
            return $this->claimError(403, '请从原支付页面领取');
        }

        $checkoutPhone = CheckoutGuard::getPhone($orderNumber);
        if ($checkoutPhone !== '') {
            $this->vouchers->attachUserPhoneIfEmpty($voucherCode, $checkoutPhone);
        }

        $token = $this->anonymousClaimToken($voucherCode, $orderNumber);
        if ($token === '') {
            return $this->claimError(409, '领取入口生成失败');
        }
        if ($checkoutPhone !== '') {
            CheckoutGuard::consume($orderNumber);
        }

        return [
            'kind' => 'claim',
            'status' => 200,
            'claim_url' => VoucherClaimService::buildClaimUrl($voucherCode, $token),
        ];
    }

    private function hasCheckoutProof(string $orderNumber): bool
    {
        return InputFilter::validateOrderNumber($orderNumber)
            && CheckoutGuard::getPhone($orderNumber) !== '';
    }

    /** @param array<string,mixed> $voucher */
    private function canRevealAnonymousClaim(array $voucher, string $orderNumber): bool
    {
        if ($orderNumber === '' || (string) ($voucher['out_trade_no'] ?? '') !== $orderNumber) {
            return false;
        }
        if (CheckoutGuard::getPhone($orderNumber) !== '') {
            return true;
        }
        return $this->storedAnonymousClaimToken((string) ($voucher['voucher_code'] ?? ''), $orderNumber) !== '';
    }

    private function anonymousClaimToken(string $voucherCode, string $orderNumber): string
    {
        $stored = $this->storedAnonymousClaimToken($voucherCode, $orderNumber);
        if ($stored !== '') {
            return $stored;
        }

        $token = VoucherClaimService::issueClaimToken($voucherCode);
        if ($token !== '') {
            $this->storeAnonymousClaimToken($voucherCode, $orderNumber, $token);
        }
        return $token;
    }

    private function storedAnonymousClaimToken(string $voucherCode, string $orderNumber): string
    {
        if ($voucherCode === '' || $orderNumber === '') {
            return '';
        }

        $all = $_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY] ?? [];
        $orderTokens = is_array($all) ? ($all[$orderNumber] ?? null) : null;
        if (!is_array($orderTokens)) {
            return '';
        }

        $token = (string) ($orderTokens[$voucherCode] ?? '');
        if ($token !== '' && VoucherClaimService::verifyClaimToken($voucherCode, $token)) {
            return $token;
        }
        if ($token !== '') {
            unset($_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY][$orderNumber][$voucherCode]);
        }
        return '';
    }

    private function storeAnonymousClaimToken(string $voucherCode, string $orderNumber, string $token): void
    {
        if (!isset($_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY]) || !is_array($_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY])) {
            $_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY] = [];
        }
        if (!isset($_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY][$orderNumber]) || !is_array($_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY][$orderNumber])) {
            $_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY][$orderNumber] = [];
        }
        $_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY][$orderNumber][$voucherCode] = $token;
    }

    /** @return array<string,mixed> */
    private function recovery(string $title, string $description, string $reason): array
    {
        return ['kind' => 'recovery', 'title' => $title, 'description' => $description, 'reason' => $reason];
    }

    /** @return array<string,mixed> */
    private function redirect(string $location): array
    {
        return ['kind' => 'redirect', 'location' => $location];
    }

    /** @return array<string,mixed> */
    private function claimError(int $status, string $message): array
    {
        return ['kind' => 'error', 'status' => $status, 'message' => $message];
    }
}

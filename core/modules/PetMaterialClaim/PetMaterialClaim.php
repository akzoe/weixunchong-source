<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../PaymentOperations/CheckoutGuard.php';
require_once __DIR__ . '/../PaymentOperations/CheckoutWindow.php';
require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';

/**
 * Owns a one-time, WeChat-bound claim of an anonymous paid material delivery.
 *
 * An order number and phone only locate a candidate. The durable owner changes
 * only after a ten-minute OTP is consumed by the current WeChat identity.
 */
final class PetMaterialClaim
{
    private const PURPOSE = 'managed_delivery_claim';
    private const OTP_TTL_SECONDS = 600;
    private const MAX_ATTEMPTS = 5;
    private const CHECKOUT_FACTS_SESSION_KEY = 'wxc_managed_delivery_claim_facts';
    private const RECOVERY_SESSION_KEY = 'wxc_managed_delivery_claim_recoveries';
    /** @var string[] */
    private const CLAIMABLE_STATUSES = [
        PetMaterialDelivery::GENERATING,
        PetMaterialDelivery::READY_PRIVATE,
        PetMaterialDelivery::GENERATION_FAILED,
        PetMaterialDelivery::PUBLIC,
        PetMaterialDelivery::CONTACT_HIDDEN,
        PetMaterialDelivery::RECOVERED,
        PetMaterialDelivery::CLOSED,
        PetMaterialDelivery::EXPIRED,
    ];

    private Database $db;

    /** @var callable|null */
    private $smsSender;

    private string $claimSecret;

    public function __construct(?Database $db = null, ?callable $smsSender = null, ?string $claimSecret = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->smsSender = $smsSender;
        $this->claimSecret = trim((string) ($claimSecret ?? EnvConfig::get('PET_MATERIAL_CLAIM_SECRET', '')));
        if ($this->claimSecret === '') {
            throw new InvalidArgumentException('pet material claim secret is unavailable');
        }
    }

    /**
     * Issues a short-lived, same-session recovery proof while the paid managed
     * delivery checkout is still valid. It contains no order or phone fact and
     * lets this session request an OTP after checkout expiry.
     */
    public function issueRecoveryFromCheckout(string $checkoutId): string
    {
        $checkout = $this->proofFromCheckoutId(trim($checkoutId));
        if (!is_array($checkout)) {
            return '';
        }
        $facts = $this->claimFactsFromCheckout($checkout);
        if ($facts === null || !$this->isClaimableCheckout($facts['order_number'], $facts['phone'])) {
            return '';
        }

        $recoveryId = bin2hex(random_bytes(16));
        $_SESSION[self::RECOVERY_SESSION_KEY][$recoveryId] = $facts + [
            'issued_at' => time(),
            'expires_at' => time() + ConfigLoader::getTimeout('payment.managed_claim_recovery_ttl', 3600),
        ];
        return $recoveryId;
    }

    /**
     * Returns the newest still-valid opaque recovery proof for this PHP session.
     * The caller never receives its order or phone facts.
     */
    public function activeRecoveryId(): string
    {
        $recoveries = $_SESSION[self::RECOVERY_SESSION_KEY] ?? [];
        if (!is_array($recoveries)) {
            return '';
        }

        $activeId = '';
        $issuedAt = -1;
        foreach ($recoveries as $recoveryId => $facts) {
            if (!is_string($recoveryId) || !is_array($facts) || $this->recoveryFacts($recoveryId) === null) {
                continue;
            }
            $candidateIssuedAt = (int) ($facts['issued_at'] ?? 0);
            if ($candidateIssuedAt >= $issuedAt) {
                $activeId = $recoveryId;
                $issuedAt = $candidateIssuedAt;
            }
        }
        return $activeId;
    }

    /**
     * Starts an OTP claim from the recovery proof. Current WeChat identity,
     * session, IP binding, rate limits and owner CAS remain enforced by the
     * existing OTP claim path.
     *
     * @return array{kind:string,candidate_id?:int}
     */
    public function requestOtpFromRecovery(
        string $recoveryId,
        string $openid,
        string $sessionId,
        string $requestIp
    ): array {
        $facts = $this->recoveryFacts($recoveryId);
        if ($facts === null) {
            return ['kind' => 'unavailable'];
        }
        return $this->requestOtp(
            $facts['order_number'],
            $facts['phone'],
            $openid,
            $sessionId,
            $requestIp
        );
    }

    /**
     * Completes an OTP claim from a recovery proof. It consumes only that proof
     * after the existing claim root has atomically bound the delivery owner.
     *
     * @return array{kind:string}
     */
    public function claimFromRecovery(
        string $recoveryId,
        string $otp,
        string $openid,
        string $sessionId,
        string $requestIp
    ): array {
        $recoveryId = trim($recoveryId);
        $facts = $this->recoveryFacts($recoveryId);
        if ($facts === null) {
            return ['kind' => 'unavailable'];
        }
        $result = $this->claim(
            $facts['order_number'],
            $facts['phone'],
            $otp,
            $openid,
            $sessionId,
            $requestIp
        );
        if (($result['kind'] ?? '') === 'claimed') {
            unset($_SESSION[self::RECOVERY_SESSION_KEY][$recoveryId]);
        }
        return $result;
    }

    /**
     * Requests an OTP from an opaque checkout proof. The order and phone never
     * leave the current session, so the post-payment return does not need to
     * disclose either one just to continue the claim journey.
     *
     * @return array{kind:string,candidate_id?:int}
     */
    public function requestOtpFromCheckout(
        string $checkoutId,
        string $openid,
        string $sessionId,
        string $requestIp
    ): array {
        $checkoutId = trim($checkoutId);
        $checkout = $this->proofFromCheckoutId($checkoutId);
        if (!is_array($checkout)) {
            return ['kind' => 'unavailable'];
        }
        $this->rememberCheckoutFacts($checkoutId, $checkout);
        return $this->requestOtp(
            (string) ($checkout['order_number'] ?? ''),
            (string) ($checkout['phone'] ?? ''),
            $openid,
            $sessionId,
            $requestIp
        );
    }

    /**
     * Consumes an OTP from the same opaque checkout proof. The existing claim
     * path remains the sole place that binds the WeChat owner and consumes OTP.
     *
     * @return array{kind:string}
     */
    public function claimFromCheckout(
        string $checkoutId,
        string $otp,
        string $openid,
        string $sessionId,
        string $requestIp
    ): array {
        $checkoutId = trim($checkoutId);
        $checkout = $this->proofFromCheckoutId($checkoutId);
        if (!is_array($checkout)) {
            $checkout = $this->rememberedCheckoutFacts($checkoutId);
        }
        if (!is_array($checkout)) {
            return ['kind' => 'unavailable'];
        }
        $result = $this->claim(
            (string) ($checkout['order_number'] ?? ''),
            (string) ($checkout['phone'] ?? ''),
            $otp,
            $openid,
            $sessionId,
            $requestIp
        );
        if (($result['kind'] ?? '') === 'claimed') {
            $this->forgetCheckoutFacts($checkoutId);
            CheckoutGuard::consumeCheckout($checkoutId, (string) ($checkout['order_number'] ?? ''));
        }
        return $result;
    }

    /** @param array<string,mixed> $checkout */
    private function claimFactsFromCheckout(array $checkout): ?array
    {
        $orderNumber = trim((string) ($checkout['order_number'] ?? ''));
        $phone = trim((string) ($checkout['phone'] ?? ''));
        if (!InputFilter::validateOrderNumber($orderNumber) || !InputFilter::validatePhone($phone)) {
            return null;
        }
        return ['order_number' => $orderNumber, 'phone' => $phone];
    }

    /** @return array{order_number:string,phone:string}|null */
    private function recoveryFacts(string $recoveryId): ?array
    {
        $recoveryId = trim($recoveryId);
        if (!preg_match('/^[a-f0-9]{32}$/', $recoveryId)) {
            return null;
        }
        $facts = $_SESSION[self::RECOVERY_SESSION_KEY][$recoveryId] ?? null;
        if (!is_array($facts) || (int) ($facts['expires_at'] ?? 0) <= time()) {
            unset($_SESSION[self::RECOVERY_SESSION_KEY][$recoveryId]);
            return null;
        }
        $normalized = $this->claimFactsFromCheckout($facts);
        if ($normalized === null) {
            unset($_SESSION[self::RECOVERY_SESSION_KEY][$recoveryId]);
        }
        return $normalized;
    }

    /** @param array<string,mixed> $checkout */
    private function rememberCheckoutFacts(string $checkoutId, array $checkout): void
    {
        $orderNumber = trim((string) ($checkout['order_number'] ?? ''));
        $phone = trim((string) ($checkout['phone'] ?? ''));
        if ($checkoutId === '' || !InputFilter::validateOrderNumber($orderNumber) || !InputFilter::validatePhone($phone)) {
            return;
        }
        $_SESSION[self::CHECKOUT_FACTS_SESSION_KEY][$checkoutId] = [
            'order_number' => $orderNumber,
            'phone' => $phone,
            'expires_at' => time() + self::OTP_TTL_SECONDS,
        ];
    }

    /** @return array<string,mixed>|null */
    private function rememberedCheckoutFacts(string $checkoutId): ?array
    {
        $facts = $_SESSION[self::CHECKOUT_FACTS_SESSION_KEY][$checkoutId] ?? null;
        if (!is_array($facts) || (int) ($facts['expires_at'] ?? 0) < time()) {
            $this->forgetCheckoutFacts($checkoutId);
            return null;
        }
        return $facts;
    }

    private function forgetCheckoutFacts(string $checkoutId): void
    {
        unset($_SESSION[self::CHECKOUT_FACTS_SESSION_KEY][$checkoutId]);
    }

    /**
     * @return array{kind:string,candidate_id?:int}
     */
    public function requestOtp(
        string $outTradeNo,
        string $phone,
        string $openid,
        string $sessionId,
        string $requestIp
    ): array {
        $facts = $this->normalizeFacts($outTradeNo, $phone, $openid, $sessionId, $requestIp);
        if ($facts === null) {
            return ['kind' => 'unavailable'];
        }

        $otp = (string) random_int(100000, 999999);
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + self::OTP_TTL_SECONDS);

        try {
            $result = $this->db->runInTransaction(function () use ($facts, $otp, $now, $expiresAt): array {
                if (!$this->lockClaimAccount($facts['openid'])) {
                    return ['kind' => 'unavailable'];
                }
                $delivery = $this->findEligibleDeliveryForUpdate($facts['out_trade_no'], $facts['phone']);
                if ($delivery === null) {
                    return ['kind' => 'unavailable'];
                }
                $deliveryId = (int) ($delivery['id'] ?? 0);
                if ($deliveryId <= 0 || !$this->allowRequestForLockedDelivery($deliveryId, $now)
                    || !$this->consumeRequestLimits($deliveryId, $facts)) {
                    return ['kind' => 'unavailable'];
                }

                $this->db->update(
                    'wx_pet_delivery_binding_candidates',
                    ['invalidated_at' => $now],
                    'delivery_id = ? AND purpose = ? AND consumed_at IS NULL AND invalidated_at IS NULL',
                    [$deliveryId, self::PURPOSE]
                );
                $id = $this->db->insert('wx_pet_delivery_binding_candidates', [
                    'delivery_id' => $deliveryId,
                    'token_hash' => hash_hmac('sha256', bin2hex(random_bytes(32)), $this->secret()),
                    'purpose' => self::PURPOSE,
                    'session_hash' => $this->hashContext($facts['session_id']),
                    'candidate_openid_hash' => $this->hashContext($facts['openid']),
                    'otp_hash' => $this->hashOtp($deliveryId, $facts, $otp),
                    'sent_at' => null,
                    'expires_at' => $expiresAt,
                    'attempt_count' => 0,
                    'request_ip_hash' => $this->hashContext($facts['request_ip']),
                ]);
                if ((int) $id <= 0) {
                    throw new RuntimeException('pet material claim candidate insert failed');
                }
                return ['kind' => 'pending_send', 'candidate_id' => (int) $id];
            });
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[PetMaterialClaim] claim request unavailable: ' . $e->getMessage());
            return ['kind' => 'unavailable'];
        }

        if ($result['kind'] !== 'pending_send') {
            return ['kind' => 'unavailable'];
        }
        $sent = $this->sendOtp($facts['phone'], $otp);
        if (empty($sent['success']) || !$this->markCandidateSent((int) ($result['candidate_id'] ?? 0))) {
            $this->invalidateCandidate((int) ($result['candidate_id'] ?? 0));
            return [
                'kind' => (string) ($sent['reason'] ?? '') === 'template_not_configured'
                    ? 'sms_unavailable'
                    : 'unavailable',
            ];
        }

        return ['kind' => 'otp_sent'];
    }

    /**
     * @return array{kind:string}
     */
    public function claim(
        string $outTradeNo,
        string $phone,
        string $otp,
        string $openid,
        string $sessionId,
        string $requestIp
    ): array {
        $facts = $this->normalizeFacts($outTradeNo, $phone, $openid, $sessionId, $requestIp);
        $otp = trim($otp);
        if ($facts === null || preg_match('/^\d{6}$/', $otp) !== 1) {
            return ['kind' => 'unavailable'];
        }

        try {
            return $this->db->runInTransaction(function () use ($facts, $otp): array {
                if (!$this->lockClaimAccount($facts['openid'])) {
                    return ['kind' => 'unavailable'];
                }
                $delivery = $this->findEligibleDeliveryForUpdate($facts['out_trade_no'], $facts['phone']);
                if ($delivery === null) {
                    return ['kind' => 'unavailable'];
                }
                $deliveryId = (int) ($delivery['id'] ?? 0);
                $candidate = $this->db->getRowStrict(
                    'SELECT id, otp_hash, attempt_count, expires_at, consumed_at, invalidated_at, session_hash, candidate_openid_hash, request_ip_hash, sent_at '
                    . 'FROM wx_pet_delivery_binding_candidates WHERE delivery_id = ? AND purpose = ? '
                    . 'ORDER BY id DESC LIMIT 1 FOR UPDATE',
                    [$deliveryId, self::PURPOSE]
                );
                if (!is_array($candidate) || !$this->candidateMatches($candidate, $deliveryId, $facts, $otp)) {
                    $this->recordFailedAttempt($candidate);
                    return ['kind' => 'unavailable'];
                }

                $claimed = $this->db->update(
                    'wx_pet_deliveries',
                    ['owner_openid' => $facts['openid']],
                    'id = ? AND owner_openid IS NULL',
                    [$deliveryId]
                );
                if ($claimed !== 1) {
                    return ['kind' => 'unavailable'];
                }
                $consumed = $this->db->update(
                    'wx_pet_delivery_binding_candidates',
                    ['consumed_at' => date('Y-m-d H:i:s'), 'consumed_openid' => $facts['openid']],
                    'id = ? AND consumed_at IS NULL AND invalidated_at IS NULL',
                    [(int) $candidate['id']]
                );
                if ($consumed !== 1) {
                    throw new RuntimeException('pet material claim consumption lost');
                }
                return ['kind' => 'claimed'];
            });
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[PetMaterialClaim] claim unavailable: ' . $e->getMessage());
            return ['kind' => 'unavailable'];
        }
    }

    /** @return array{out_trade_no:string,phone:string,openid:string,session_id:string,request_ip:string}|null */
    private function normalizeFacts(string $outTradeNo, string $phone, string $openid, string $sessionId, string $requestIp): ?array
    {
        $outTradeNo = trim($outTradeNo);
        $phone = trim($phone);
        $openid = trim($openid);
        $sessionId = trim($sessionId);
        $requestIp = trim($requestIp);
        if ($outTradeNo === '' || !InputFilter::validateOrderNumber($outTradeNo)
            || !InputFilter::validatePhone($phone) || $openid === '' || $sessionId === '' || $requestIp === '') {
            return null;
        }
        return compact('outTradeNo', 'phone', 'openid', 'sessionId', 'requestIp') + [
            'out_trade_no' => $outTradeNo,
            'session_id' => $sessionId,
            'request_ip' => $requestIp,
        ];
    }

    private function lockClaimAccount(string $openid): bool
    {
        $account = $this->db->getRowStrict(
            'SELECT id FROM wx_users WHERE openid = ? AND username <> ? LIMIT 1 FOR UPDATE',
            [$openid, '已注销']
        );
        return is_array($account) && (int) ($account['id'] ?? 0) > 0;
    }

    /** @return array<string,mixed>|null */
    private function findEligibleDeliveryForUpdate(string $outTradeNo, string $phone): ?array
    {
        $placeholders = implode(',', array_fill(0, count(self::CLAIMABLE_STATUSES), '?'));
        $row = $this->db->getRowStrict(
            'SELECT id, owner_openid FROM wx_pet_deliveries '
            . 'WHERE out_trade_no = ? AND contact_phone = ? AND owner_openid IS NULL '
            . 'AND status IN (' . $placeholders . ') LIMIT 1 FOR UPDATE',
            array_merge([$outTradeNo, $phone], self::CLAIMABLE_STATUSES)
        );
        return is_array($row) ? $row : null;
    }

    private function isClaimableCheckout(string $outTradeNo, string $phone): bool
    {
        $row = $this->db->getRowStrict(
            'SELECT id FROM wx_pet_deliveries WHERE out_trade_no = ? AND contact_phone = ? '
            . 'AND owner_openid IS NULL AND status IN ('
            . implode(',', array_fill(0, count(self::CLAIMABLE_STATUSES), '?')) . ') LIMIT 1',
            array_merge([$outTradeNo, $phone], self::CLAIMABLE_STATUSES)
        );
        return is_array($row) && (int) ($row['id'] ?? 0) > 0;
    }

    private function allowRequestForLockedDelivery(int $deliveryId, string $now): bool
    {
        $recent = $this->db->getRowStrict(
            'SELECT id FROM wx_pet_delivery_binding_candidates WHERE delivery_id = ? AND purpose = ? '
            . 'AND sent_at >= DATE_SUB(?, INTERVAL 60 SECOND) LIMIT 1 FOR UPDATE',
            [$deliveryId, self::PURPOSE, $now]
        );
        return !is_array($recent);
    }

    /**
     * Consumes three independent, ten-minute request budgets while the delivery
     * lock is held. Database trouble rejects the request because an unmetered
     * OTP endpoint would become a public SMS relay.
     *
     * @param array{out_trade_no:string,phone:string,openid:string,session_id:string,request_ip:string} $facts
     */
    private function consumeRequestLimits(int $deliveryId, array $facts): bool
    {
        $windowStart = date('Y-m-d H:i:s', (int) (floor(time() / 600) * 600));
        $scopes = [
            'delivery:' . $deliveryId,
            'openid:' . $facts['openid'],
            'ip:' . $facts['request_ip'],
        ];
        foreach ($scopes as $scope) {
            $scopeHash = $this->hashContext($scope);
            $row = $this->db->getRowStrict(
                'SELECT id, request_count FROM wx_pet_delivery_claim_limits '
                . 'WHERE scope_hash = ? AND window_started_at = ? LIMIT 1 FOR UPDATE',
                [$scopeHash, $windowStart]
            );
            if (!is_array($row)) {
                $id = $this->db->insert('wx_pet_delivery_claim_limits', [
                    'scope_hash' => $scopeHash,
                    'window_started_at' => $windowStart,
                    'request_count' => 1,
                ]);
                if ((int) $id <= 0) {
                    return false;
                }
                continue;
            }
            $count = (int) ($row['request_count'] ?? 0);
            if ($count >= 3) {
                return false;
            }
            $updated = $this->db->update(
                'wx_pet_delivery_claim_limits',
                ['request_count' => $count + 1],
                'id = ? AND request_count = ?',
                [(int) $row['id'], $count]
            );
            if ($updated !== 1) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed>|null $candidate */
    private function recordFailedAttempt(?array $candidate): void
    {
        if (!is_array($candidate) || (int) ($candidate['id'] ?? 0) <= 0) {
            return;
        }
        $attempts = (int) ($candidate['attempt_count'] ?? 0) + 1;
        $data = ['attempt_count' => $attempts];
        if ($attempts >= self::MAX_ATTEMPTS) {
            $data['invalidated_at'] = date('Y-m-d H:i:s');
        }
        $this->db->update(
            'wx_pet_delivery_binding_candidates',
            $data,
            'id = ? AND consumed_at IS NULL AND invalidated_at IS NULL',
            [(int) $candidate['id']]
        );
    }

    /** @param array<string,mixed> $candidate
     * @param array{out_trade_no:string,phone:string,openid:string,session_id:string,request_ip:string} $facts */
    private function candidateMatches(array $candidate, int $deliveryId, array $facts, string $otp): bool
    {
        if ((int) ($candidate['attempt_count'] ?? self::MAX_ATTEMPTS) >= self::MAX_ATTEMPTS
            || empty($candidate['sent_at']) || !empty($candidate['consumed_at']) || !empty($candidate['invalidated_at'])
            || strtotime((string) ($candidate['expires_at'] ?? '')) <= time()) {
            return false;
        }
        return hash_equals((string) ($candidate['session_hash'] ?? ''), $this->hashContext($facts['session_id']))
            && hash_equals((string) ($candidate['candidate_openid_hash'] ?? ''), $this->hashContext($facts['openid']))
            && hash_equals((string) ($candidate['request_ip_hash'] ?? ''), $this->hashContext($facts['request_ip']))
            && hash_equals((string) ($candidate['otp_hash'] ?? ''), $this->hashOtp($deliveryId, $facts, $otp));
    }

    /** @param array{out_trade_no:string,phone:string,openid:string,session_id:string,request_ip:string} $facts */
    private function hashOtp(int $deliveryId, array $facts, string $otp): string
    {
        return hash_hmac('sha256', implode('|', [self::PURPOSE, $deliveryId, $facts['out_trade_no'], $facts['phone'], $facts['openid'], $facts['session_id'], $otp]), $this->secret());
    }

    private function hashContext(string $value): string
    {
        return hash_hmac('sha256', $value, $this->secret());
    }

    private function secret(): string
    {
        return $this->claimSecret;
    }

    /** @return array{skipped:bool,success?:bool,reason?:string,provider_code?:string} */
    private function sendOtp(string $phone, string $otp): array
    {
        if ($this->smsSender !== null) {
            $result = call_user_func($this->smsSender, $phone, $otp);
            return is_array($result) ? $result : ['skipped' => false, 'success' => false, 'reason' => 'sender_invalid'];
        }
        return SmsDelivery::sendForVerifiedDeliveryClaim($phone, $otp);
    }

    private function markCandidateSent(int $candidateId): bool
    {
        if ($candidateId <= 0) {
            return false;
        }
        try {
            return $this->db->update(
                'wx_pet_delivery_binding_candidates',
                ['sent_at' => date('Y-m-d H:i:s')],
                'id = ? AND sent_at IS NULL AND consumed_at IS NULL AND invalidated_at IS NULL',
                [$candidateId]
            ) === 1;
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[PetMaterialClaim] candidate send confirmation unavailable: ' . $e->getMessage());
            return false;
        }
    }

    private function invalidateCandidate(int $candidateId): void
    {
        if ($candidateId <= 0) {
            return;
        }
        try {
            $updated = $this->db->update(
                'wx_pet_delivery_binding_candidates',
                ['invalidated_at' => date('Y-m-d H:i:s')],
                'id = ? AND consumed_at IS NULL AND invalidated_at IS NULL',
                [$candidateId]
            );
            if ($updated !== 1) {
                Logger::channel('default')->warning('[PetMaterialClaim] candidate invalidation lost');
            }
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[PetMaterialClaim] candidate invalidation unavailable: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function proofFromCheckoutId(string $checkoutId): ?array
    {
        $row = CheckoutWindow::liveSessionRow($checkoutId);
        if (is_array($row)) {
            return $row;
        }
        $id = CheckoutId::parse($checkoutId);
        if (!$id instanceof CheckoutId) {
            return null;
        }
        $claim = CheckoutWindow::openForClaim($id);

        return $claim instanceof ClaimProof ? $claim->toArray() : null;
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/../Logging/Logger.php';

final class CheckoutId
{
    /** @var string */
    private $value;

    private function __construct(string $value)
    {
        $this->value = $value;
    }

    public static function parse($raw): ?self
    {
        $id = trim((string) $raw);
        if ($id === '' || strlen($id) !== 32 || !ctype_xdigit($id)) {
            return null;
        }

        return new self(strtolower($id));
    }

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }

    public function value(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }
}

final class BrowserCheckout
{
    public const FOLLOW = 'follow';
    public const PAY = 'pay';
    public const AWAITING = 'awaiting_confirmation';
    public const GRACE = 'grace';
    public const MISSING = 'missing';

    /** @var string */
    public $kind;

    /** @var CheckoutId|null */
    private $followId;

    /** @var GraceAccess|null */
    private $graceAccess;

    private function __construct(
        string $kind,
        $followId = null,
        $graceAccess = null
    ) {
        $this->kind = $kind;
        $this->followId = $followId;
        $this->graceAccess = $graceAccess;
    }

    public static function follow(CheckoutId $successor): self
    {
        return new self(self::FOLLOW, $successor);
    }

    public static function payable(): self
    {
        return new self(self::PAY);
    }

    public static function awaiting(): self
    {
        return new self(self::AWAITING);
    }

    public static function inGrace(GraceAccess $access): self
    {
        return new self(self::GRACE, null, $access);
    }

    public static function missing(): self
    {
        return new self(self::MISSING);
    }

    public function followId(): CheckoutId
    {
        if (!$this->followId instanceof CheckoutId) {
            throw new RuntimeException('BrowserCheckout has no successor');
        }

        return $this->followId;
    }

    public function graceAccess(): GraceAccess
    {
        if (!$this->graceAccess instanceof GraceAccess) {
            throw new RuntimeException('BrowserCheckout is not in grace');
        }

        return $this->graceAccess;
    }
}

final class PayAccess
{
}

final class GraceAccess
{
    /** @var array<string,mixed> */
    private $row;

    /** @param array<string,mixed> $row */
    public function __construct(array $row)
    {
        $this->row = $row;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->row;
    }
}

final class StatusProof
{
    /** @var array<string,mixed> */
    private $row;

    /** @param array<string,mixed> $row */
    public function __construct(array $row)
    {
        $this->row = $row;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->row;
    }
}

final class ClaimProof
{
    /** @var array<string,mixed> */
    private $row;

    /** @param array<string,mixed> $row */
    public function __construct(array $row)
    {
        $this->row = $row;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->row;
    }
}

final class ResumeDecision
{
    public const FOLLOW = 'follow';
    public const EXTENDED = 'extended';
    public const AWAITING = 'awaiting_confirmation';
    public const EXPIRED = 'expired';

    /** @var string */
    public $kind;

    /** @var CheckoutId|null */
    private $redirectId;

    private function __construct(string $kind, $redirectId = null)
    {
        $this->kind = $kind;
        $this->redirectId = $redirectId;
    }

    public static function follow(CheckoutId $successor): self
    {
        return new self(self::FOLLOW, $successor);
    }

    public static function extended(CheckoutId $same): self
    {
        return new self(self::EXTENDED, $same);
    }

    public static function awaitingConfirmation(): self
    {
        return new self(self::AWAITING, null);
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED, null);
    }

    public function redirectId(): ?CheckoutId
    {
        return $this->redirectId;
    }

    public function isAwaitingConfirmation(): bool
    {
        return $this->kind === self::AWAITING;
    }
}

final class CheckoutWindow
{
    private const SESSION_KEY = 'wxc_checkout_entries';
    private const ATTEMPT_AWAITING = 'awaiting_confirmation';

    private const CLASS_MISSING = 'missing';
    private const CLASS_FOLLOW = 'follow';
    private const CLASS_AWAITING = 'awaiting';
    private const CLASS_PAY = 'pay';
    private const CLASS_GRACE = 'grace';
    private const CLASS_GONE = 'gone';

    private static bool $ttlClampLogged = false;

    /**
     * @param array<string,mixed> $extras
     */
    public static function registerEntry(
        string $orderNumber,
        string $phone,
        ?float $amount,
        string $planType,
        string $agreementToken,
        int $agreementExpiresAt,
        array $extras = []
    ): CheckoutId {
        $id = CheckoutId::generate();
        $payload = array_merge($extras, [
            'checkout_id' => $id->value(),
            'order_number' => $orderNumber,
            'plan_type' => $planType,
            'phone' => $phone,
            'agreement_token' => $agreementToken,
            'amount' => $amount,
            'expires_at' => $agreementExpiresAt,
            'status_check_expires_at' => time()
                + ConfigLoader::getTimeout('payment.status_check_ttl', 1800),
            'managed_claim_expires_at' => time() + ConfigLoader::getTimeout('payment.managed_claim_ttl', 1800),
        ]);
        self::write($id, $payload);

        return $id;
    }

    public static function inspectGet(CheckoutId $id): BrowserCheckout
    {
        $now = time();
        $row = self::readRaw($id);
        $class = self::classify($row, $now);
        if ($class === self::CLASS_FOLLOW) {
            $successor = CheckoutId::parse((string) ($row['restarted_checkout_id'] ?? ''));
            if ($successor instanceof CheckoutId) {
                return BrowserCheckout::follow($successor);
            }
        }
        if ($class === self::CLASS_AWAITING) {
            return BrowserCheckout::awaiting();
        }
        if ($class === self::CLASS_PAY && is_array($row)) {
            return BrowserCheckout::payable();
        }
        if ($class === self::CLASS_GRACE && is_array($row)) {
            return BrowserCheckout::inGrace(new GraceAccess($row));
        }

        return BrowserCheckout::missing();
    }

    public static function resume(CheckoutId $id): ResumeDecision
    {
        $now = time();
        $row = self::readRaw($id);
        $class = self::classify($row, $now);
        if ($class === self::CLASS_FOLLOW) {
            $successor = CheckoutId::parse((string) ($row['restarted_checkout_id'] ?? ''));
            if ($successor instanceof CheckoutId) {
                return ResumeDecision::follow($successor);
            }
        }
        if ($class === self::CLASS_AWAITING) {
            return ResumeDecision::awaitingConfirmation();
        }
        if (($class === self::CLASS_PAY || $class === self::CLASS_GRACE) && is_array($row)) {
            if (!empty($row['restarted_checkout_id'])) {
                return ResumeDecision::expired();
            }
            $newExpiresAt = $now + self::payTtlSeconds();
            $row['expires_at'] = $newExpiresAt;
            self::write($id, $row);
            CheckoutGuard::renewExpiry(
                (string) ($row['order_number'] ?? ''),
                $newExpiresAt,
                $row
            );

            return ResumeDecision::extended($id);
        }

        return ResumeDecision::expired();
    }

    /**
     * Pay TTL still live. Latch does not hide the row from checkout GET/POST session resolve.
     *
     * @return array<string,mixed>|null
     */
    public static function liveSessionRow(string $checkoutId): ?array
    {
        $id = CheckoutId::parse($checkoutId);
        if ($id === null) {
            return null;
        }
        $row = self::readRaw($id);
        if (!is_array($row) || (int) ($row['expires_at'] ?? 0) <= time()) {
            return null;
        }
        if (CheckoutId::parse((string) ($row['restarted_checkout_id'] ?? '')) instanceof CheckoutId) {
            return null;
        }

        return $row;
    }

    public static function openForPay(CheckoutId $id): ?PayAccess
    {
        $row = self::readRaw($id);
        if (self::classify($row, time()) !== self::CLASS_PAY || !is_array($row)) {
            return null;
        }

        return new PayAccess();
    }

    public static function openForStatus(CheckoutId $id): ?StatusProof
    {
        $row = self::readRaw($id);
        if (!is_array($row)) {
            return null;
        }
        $statusCheckExpiresAt = (int) ($row['status_check_expires_at'] ?? 0);
        if ($statusCheckExpiresAt <= time()) {
            return null;
        }

        return new StatusProof($row);
    }

    public static function openForClaim(CheckoutId $id): ?ClaimProof
    {
        $row = self::readRaw($id);
        if (!is_array($row)) {
            return null;
        }
        $claimExpiresAt = (int) ($row['managed_claim_expires_at'] ?? 0);
        if ($claimExpiresAt <= time()) {
            return null;
        }

        return new ClaimProof($row);
    }

    public static function lockForProvider(CheckoutId $id): bool
    {
        $row = self::readRaw($id);
        if (self::classify($row, time()) !== self::CLASS_PAY || !is_array($row)) {
            return false;
        }
        $row['payment_attempt_state'] = self::ATTEMPT_AWAITING;
        self::write($id, $row);

        return true;
    }

    /**
     * User-visible cancel (JSAPI cancel / leave checkout) clears the awaiting latch
     * so the same unpaid order can reopen checkout instead of a confirmation dead-end.
     */
    public static function releaseProviderLock(CheckoutId $id): bool
    {
        $row = self::readRaw($id);
        if (!is_array($row)) {
            return false;
        }
        if ((string) ($row['payment_attempt_state'] ?? '') !== self::ATTEMPT_AWAITING) {
            return false;
        }
        unset($row['payment_attempt_state']);
        self::write($id, $row);

        return true;
    }

    public static function orderNumberFor(CheckoutId $id): string
    {
        $row = self::readRaw($id);

        return is_array($row) ? trim((string) ($row['order_number'] ?? '')) : '';
    }

    public static function pendingForOrder(string $orderNumber): bool
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return false;
        }
        self::prune();
        $entries = $_SESSION[self::SESSION_KEY] ?? [];
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (
                (string) ($entry['order_number'] ?? '') === $orderNumber
                && (string) ($entry['payment_attempt_state'] ?? '') === self::ATTEMPT_AWAITING
            ) {
                return true;
            }
        }

        return false;
    }

    public static function consume(CheckoutId $id, string $orderNumber = ''): void
    {
        self::delete($id);
        CheckoutGuard::consumeBoundAgreement($id, $orderNumber);
    }

    public static function restartGraceSeconds(): int
    {
        return ConfigLoader::getTimeout('payment.checkout_restart_grace', 300);
    }

    public static function payTtlSeconds(): int
    {
        $ttl = (int) ConfigLoader::getTimeout('payment.checkout_guard_ttl', 1800);
        $sessionLifetime = (int) ConfigLoader::getTimeout('session.frontend_lifetime', 7200);
        if ($ttl > $sessionLifetime && !self::$ttlClampLogged) {
            self::$ttlClampLogged = true;
            Logger::channel('payment')->warning(
                '[CheckoutWindow] checkout_guard_ttl(' . $ttl . 's) > session.frontend_lifetime(' . $sessionLifetime . 's) — token 可能在 session 过期后仍显示有效，已强制截断为 session lifetime'
            );
        }

        return min($ttl, $sessionLifetime);
    }

    /**
     * @param array<string,mixed>|null $row
     */
    private static function classify(?array $row, int $now): string
    {
        if (!is_array($row)) {
            return self::CLASS_MISSING;
        }
        $successor = CheckoutId::parse((string) ($row['restarted_checkout_id'] ?? ''));
        if ($successor instanceof CheckoutId) {
            $successorPay = self::openForPay($successor);
            if ($successorPay instanceof PayAccess) {
                return self::CLASS_FOLLOW;
            }

            return self::CLASS_GONE;
        }
        $latched = (string) ($row['payment_attempt_state'] ?? '') === self::ATTEMPT_AWAITING;
        $statusLive = (int) ($row['status_check_expires_at'] ?? 0) > $now;
        if ($latched && $statusLive) {
            return self::CLASS_AWAITING;
        }
        $expiresAt = (int) ($row['expires_at'] ?? 0);
        if ($expiresAt > $now && !$latched) {
            return self::CLASS_PAY;
        }
        if (
            $expiresAt > 0
            && ($expiresAt + self::restartGraceSeconds()) > $now
            && !$latched
        ) {
            return self::CLASS_GRACE;
        }

        return self::CLASS_GONE;
    }

    /** @return array<string,mixed>|null */
    private static function readRaw(CheckoutId $id): ?array
    {
        self::prune();
        $entry = $_SESSION[self::SESSION_KEY][$id->value()] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /** @param array<string,mixed> $row */
    private static function write(CheckoutId $id, array $row): void
    {
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = [];
        }
        $_SESSION[self::SESSION_KEY][$id->value()] = $row;
    }

    private static function delete(CheckoutId $id): void
    {
        unset($_SESSION[self::SESSION_KEY][$id->value()]);
    }

    private static function prune(): void
    {
        $entries = $_SESSION[self::SESSION_KEY] ?? [];
        if (!is_array($entries)) {
            $_SESSION[self::SESSION_KEY] = [];
            return;
        }
        $now = time();
        foreach ($entries as $checkoutId => $entry) {
            $expiresAt = is_array($entry) ? (int) ($entry['expires_at'] ?? 0) : 0;
            $statusCheckExpiresAt = is_array($entry) ? (int) ($entry['status_check_expires_at'] ?? 0) : 0;
            $managedClaimExpiresAt = is_array($entry) ? (int) ($entry['managed_claim_expires_at'] ?? 0) : 0;
            if (!is_array($entry) || $expiresAt <= 0 || max(
                $expiresAt + self::restartGraceSeconds(),
                $statusCheckExpiresAt,
                $managedClaimExpiresAt
            ) <= $now) {
                unset($entries[$checkoutId]);
            }
        }
        $_SESSION[self::SESSION_KEY] = $entries;
    }
}

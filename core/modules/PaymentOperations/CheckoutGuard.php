<?php

/**
 * Checkout 协议同意守卫
 *
 * 通过一次性 token 绑定订单号与手机号，避免仅靠 URL 参数绕过同意门槛。
 */
class CheckoutGuard
{
    private const SESSION_KEY = 'wxc_checkout_agreements';

    public static function issue(string $orderNumber, string $phone, ?float $amount = null): string
    {
        require_once __DIR__ . '/CheckoutWindow.php';
        self::prune();

        $ttl = CheckoutWindow::payTtlSeconds();
        $token = bin2hex(random_bytes(16));
        $entry = [
            'token' => $token,
            'phone' => $phone,
            'expires_at' => time() + $ttl,
        ];
        if ($amount !== null) {
            $entry['amount'] = (float) $amount;
        }

        $_SESSION[self::SESSION_KEY][$orderNumber] = $entry;

        return $token;
    }

    /**
     * 签发一次性收银台入口 ID；URL 只携带 checkout_id，敏感手机号/token 留在 session。
     *
     * @param array<string,mixed> $extras
     */
    public static function issueCheckout(string $orderNumber, string $phone, ?float $amount, string $planType, array $extras = []): string
    {
        require_once __DIR__ . '/CheckoutWindow.php';
        $token = self::issue($orderNumber, $phone, $amount);
        $agreement = $_SESSION[self::SESSION_KEY][$orderNumber] ?? [];
        if ($token === '' || !is_array($agreement)) {
            return '';
        }
        $expiresAt = (int) ($agreement['expires_at'] ?? 0);
        if ($expiresAt <= 0) {
            return '';
        }
        try {
            $id = CheckoutWindow::registerEntry(
                $orderNumber,
                $phone,
                $amount,
                $planType,
                $token,
                $expiresAt,
                $extras
            );
        } catch (RuntimeException $e) {
            return '';
        }
        self::bindCheckout($orderNumber, $id);

        return $id->value();
    }

    private static function bindCheckout(string $orderNumber, CheckoutId $id): void
    {
        if ($orderNumber === '' || !isset($_SESSION[self::SESSION_KEY][$orderNumber]) || !is_array($_SESSION[self::SESSION_KEY][$orderNumber])) {
            return;
        }
        $_SESSION[self::SESSION_KEY][$orderNumber]['checkout_id'] = $id->value();
    }

    public static function renewExpiry(string $orderNumber, int $expiresAt, array $windowRow = []): void
    {
        if ($orderNumber === '') {
            return;
        }
        $row = $_SESSION[self::SESSION_KEY][$orderNumber] ?? [];
        if (!is_array($row)) {
            $row = [];
        }
        if ($windowRow !== []) {
            $row['token'] = (string) ($windowRow['agreement_token'] ?? $row['token'] ?? '');
            $row['phone'] = (string) ($windowRow['phone'] ?? $row['phone'] ?? '');
            $row['checkout_id'] = (string) ($windowRow['checkout_id'] ?? $row['checkout_id'] ?? '');
            if (array_key_exists('amount', $windowRow) && is_numeric($windowRow['amount'])) {
                $row['amount'] = (float) $windowRow['amount'];
            }
        }
        $row['expires_at'] = $expiresAt;
        $_SESSION[self::SESSION_KEY][$orderNumber] = $row;
    }

    public static function consumeBoundAgreement(CheckoutId $id, string $orderNumber = ''): void
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber !== '' && (string) ($_SESSION[self::SESSION_KEY][$orderNumber]['checkout_id'] ?? '') === $id->value()) {
            unset($_SESSION[self::SESSION_KEY][$orderNumber]);
        }
    }

    public static function verify(string $orderNumber, string $token, string $phone, ?float $amount = null): bool
    {
        self::prune();

        if ($orderNumber === '' || $token === '') {
            return false;
        }

        $all = $_SESSION[self::SESSION_KEY] ?? [];
        if (!is_array($all) || !isset($all[$orderNumber]) || !is_array($all[$orderNumber])) {
            return false;
        }

        $entry = $all[$orderNumber];
        $savedToken = (string)($entry['token'] ?? '');
        $savedPhone = (string)($entry['phone'] ?? '');
        $expiresAt = (int)($entry['expires_at'] ?? 0);

        if ($savedToken === '' || $savedPhone === '' || $expiresAt <= time()) {
            return false;
        }

        // 不在 verify 时消费 token：checkout 流程中 BuyController → PaymentController → checkStatus
        // 多次调用 verify()，若此处消费则后续校验全部失败。
        // 防重放由配置的 checkout_guard_ttl + session 绑定 + orderNumber+phone 绑定共同保证。
        if (!hash_equals($savedToken, $token) || !hash_equals($savedPhone, $phone)) {
            return false;
        }

        if ($amount === null) {
            return true;
        }

        if (!array_key_exists('amount', $entry) || !is_numeric($entry['amount'])) {
            return false;
        }

        // 金额比对走整数分：abs(...)<0.01 会因浮点表示误差把恰好差 1 分的
        // 篡改金额（138.01-138.0≈0.009999999999991）误判为容差内而放行。
        return (int) round((float) $entry['amount'] * 100) === (int) round($amount * 100);
    }

    /**
     * Consumes the exact checkout proof that completed a post-payment action.
     * A newer checkout for the same order must never leave an older proof alive.
     */
    public static function consumeCheckout(string $checkoutId, string $orderNumber = ''): void
    {
        require_once __DIR__ . '/CheckoutWindow.php';
        $checkoutId = trim($checkoutId);
        $orderNumber = trim($orderNumber);
        $id = CheckoutId::parse($checkoutId);
        if ($id instanceof CheckoutId) {
            CheckoutWindow::consume($id, $orderNumber);
        }
        if ($orderNumber !== '' && (string) ($_SESSION[self::SESSION_KEY][$orderNumber]['checkout_id'] ?? '') === $checkoutId) {
            unset($_SESSION[self::SESSION_KEY][$orderNumber]);
        }
    }

    /**
     * Payment-success compatibility seam. New post-payment flows must consume
     * their exact opaque checkout ID through consumeCheckout().
     */
    public static function consume(string $orderNumber): void
    {
        $checkoutId = (string) ($_SESSION[self::SESSION_KEY][$orderNumber]['checkout_id'] ?? '');
        self::consumeCheckout($checkoutId, $orderNumber);
    }

    /**
     * 获取绑定的手机号（在 consume 之前调用）
     */
    public static function getPhone(string $orderNumber): string
    {
        self::prune();
        $entry = $_SESSION[self::SESSION_KEY][$orderNumber] ?? null;
        if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) <= time()) {
            return '';
        }
        return (string)($entry['phone'] ?? '');
    }

    public static function remainingSeconds(string $orderNumber): int
    {
        self::prune();

        $entry = $_SESSION[self::SESSION_KEY][$orderNumber] ?? null;
        if (!is_array($entry)) {
            return 0;
        }

        return max(0, (int)($entry['expires_at'] ?? 0) - time());
    }

    private static function prune(): void
    {
        $all = $_SESSION[self::SESSION_KEY] ?? [];
        if (!is_array($all)) {
            $_SESSION[self::SESSION_KEY] = [];
            return;
        }

        $now = time();
        foreach ($all as $orderNumber => $entry) {
            if (!is_array($entry) || (int)($entry['expires_at'] ?? 0) <= $now) {
                unset($all[$orderNumber]);
            }
        }

        $_SESSION[self::SESSION_KEY] = $all;
    }
}

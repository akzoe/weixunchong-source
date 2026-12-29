<?php

class CsrfProtection
{
    private const TOKEN_NAME = 'CSRF_TOKEN';
    private const TOKEN_TIME = 'CSRF_TOKEN_TIME';
    private const TOKEN_LENGTH = 32;
    private const DEFAULT_MAX_AGE = 7200;

    private static function getMaxAge(): int
    {
        if (class_exists('ConfigLoader', false)) {
            return (int) ConfigLoader::getTimeout('csrf.max_age', self::DEFAULT_MAX_AGE);
        }
        return self::DEFAULT_MAX_AGE;
    }

    private static function ensureSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    private static function isExpired(): bool
    {
        return !isset($_SESSION[self::TOKEN_TIME])
            || (time() - $_SESSION[self::TOKEN_TIME]) > self::getMaxAge();
    }

    /**
     * 获取或生成 per-session CSRF token（7200s 有效期内可重复使用）。
     *
     * QXS F2-8 (LOW · Reviewed 2026-04-26): per-session token 是 Django / Laravel
     *   默认模式，行业普遍接受。微信公众号 H5 场景下 Referer 泄漏风险极低
     *   （非搜索引擎可抓取页面）。如需单次消费 (one-time token)，调用方在
     *   `verifyOrDie()` 成功返回后手动调 `refreshToken()` 销毁旧 token。
     */
    public static function getToken(): string
    {
        self::ensureSession();

        if (!isset($_SESSION[self::TOKEN_NAME]) || self::isExpired()) {
            $_SESSION[self::TOKEN_NAME] = bin2hex(random_bytes(self::TOKEN_LENGTH));
            $_SESSION[self::TOKEN_TIME] = time();
        }

        return $_SESSION[self::TOKEN_NAME];
    }

    public static function verify(?string $token = null): bool
    {
        self::ensureSession();

        $token ??= $_POST['csrf_token']
            ?? $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? null;

        // Do not coerce arrays or fall back to a valid header after a malformed
        // POST token. Reject at the boundary, before hash_equals can warn/throw.
        if (!is_string($token) || !isset($_SESSION[self::TOKEN_NAME])
            || !is_string($_SESSION[self::TOKEN_NAME])) {
            return false;
        }

        if (self::isExpired()) {
            unset($_SESSION[self::TOKEN_NAME], $_SESSION[self::TOKEN_TIME]);
            return false;
        }

        return hash_equals($_SESSION[self::TOKEN_NAME], $token);
    }

    public static function verifyOrDie(string $errorMessage = 'CSRF验证失败，请刷新页面重试', bool $jsonResponse = true): void
    {
        if (self::verify()) {
            return;
        }

        self::logFailure();

        http_response_code(403);
        if ($jsonResponse) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errorMessage, 'error_code' => 'CSRF_INVALID']);
        } else {
            echo $errorMessage;
        }
        exit;
    }

    public static function reportFailure(): void
    {
        self::logFailure();
    }

    public static function refreshToken(): string
    {
        self::ensureSession();
        $_SESSION[self::TOKEN_NAME] = bin2hex(random_bytes(self::TOKEN_LENGTH));
        $_SESSION[self::TOKEN_TIME] = time();
        return $_SESSION[self::TOKEN_NAME];
    }

    public static function getHiddenField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(self::getToken()) . '">';
    }

    public static function getMetaTag(): string
    {
        return '<meta name="csrf-token" content="' . htmlspecialchars(self::getToken()) . '">';
    }

    private static function logFailure(): void
    {
        if (!class_exists('Logger')) {
            return;
        }

        Logger::channel('default')->warning('[CSRF] 验证失败 - ' . self::failureLogContext());
    }

    private static function failureLogContext(): string
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN'));
        if (!preg_match('/^[A-Z]{1,12}$/', $method)) {
            $method = 'UNKNOWN';
        }

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }
        $path = preg_replace('/[\x00-\x1f\x7f]/', '', $path) ?? '/';
        if (strlen($path) > 160) {
            $path = substr($path, 0, 160) . '...';
        }

        return 'method=' . $method
            . ' path=' . $path
            . ' ua_hash=' . self::hashForLog($_SERVER['HTTP_USER_AGENT'] ?? '')
            . ' ip_hash=' . self::hashForLog($_SERVER['REMOTE_ADDR'] ?? '')
            . ' token_present=' . (self::requestTokenPresent() ? 'yes' : 'no');
    }

    private static function requestTokenPresent(): bool
    {
        return isset($_POST['csrf_token']) || isset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    private static function hashForLog($value): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        if ($value === '') {
            return '[empty]';
        }
        return substr(hash('sha256', $value), 0, 12);
    }
}

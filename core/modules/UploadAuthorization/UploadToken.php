<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/EnvConfig.php';
require_once dirname(__DIR__, 2) . '/ConfigLoader.php';

final class UploadToken
{
    private const SESSION_KEY = 'h5_upload_token_hash';
    private const SESSION_EXPIRES = 'h5_upload_token_expires';

    public static function issueH5Token(): string
    {
        self::ensureSession();

        $now = time();
        $existingExpires = (int) ($_SESSION[self::SESSION_EXPIRES] ?? 0);
        $existingToken = (string) ($_SESSION['h5_upload_token_plain'] ?? '');
        if ($existingToken !== '' && $existingExpires > $now + 60 && self::verifyH5Token($existingToken)) {
            return $existingToken;
        }

        $nonce = self::base64Url(random_bytes(18));
        $expires = $now + self::ttl();
        $payload = $nonce . '.' . $expires;
        $signature = hash_hmac('sha256', $payload . '|' . session_id(), self::secret());
        $token = $payload . '.' . $signature;

        $_SESSION[self::SESSION_KEY] = hash('sha256', $token);
        $_SESSION[self::SESSION_EXPIRES] = $expires;
        $_SESSION['h5_upload_token_plain'] = $token;

        return $token;
    }

    public static function verifyH5Token(string $token): bool
    {
        self::ensureSession();

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }

        [$nonce, $expires, $signature] = $parts;
        if ($nonce === '' || !ctype_digit($expires) || $signature === '') {
            return false;
        }

        $expiresAt = (int) $expires;
        if ($expiresAt < time() || $expiresAt !== (int) ($_SESSION[self::SESSION_EXPIRES] ?? 0)) {
            return false;
        }

        $expectedHash = (string) ($_SESSION[self::SESSION_KEY] ?? '');
        if ($expectedHash === '' || !hash_equals($expectedHash, hash('sha256', $token))) {
            return false;
        }

        $payload = $nonce . '.' . $expires;
        $expectedSignature = hash_hmac('sha256', $payload . '|' . session_id(), self::secret());
        return hash_equals($expectedSignature, $signature);
    }

    private static function ttl(): int
    {
        return max(300, min(7200, (int) ConfigLoader::getTimeout('upload.token_ttl', 3600)));
    }

    private static function secret(): string
    {
        $secret = (string) (EnvConfig::get('UPLOAD_TOKEN_SECRET', '') ?: EnvConfig::get('DASHBOARD_TICKET_SECRET', '') ?: EnvConfig::get('WECHAT_APP_SECRET', ''));
        if ($secret !== '') {
            return $secret;
        }

        return hash('sha256', (string) ($_SESSION['CSRF_TOKEN'] ?? session_id()));
    }

    private static function ensureSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

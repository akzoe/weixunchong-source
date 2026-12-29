<?php
/**
 * Admin Operation Service — 敏感操作验证与审计日志
 */

require_once __DIR__ . '/DashboardConfig.php';
require_once __DIR__ . '/AdminActor.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';

class AdminOpService {

    private const PROOF_MAX_TTL_SECONDS = 300;

    /**
     * Issue a session-bound, purpose-bound secondary authorization proof.
     * The raw secondary password is never retained.
     *
     * @return array{proof:string,purpose:string,expires_at:int}
     */
    public static function issueAuthorizationProof(string $purpose, int $ttlSeconds = 120, ?int $now = null): array
    {
        $purpose = self::normalizePurpose($purpose);
        $now = $now ?? time();
        $ttlSeconds = max(1, min($ttlSeconds, self::PROOF_MAX_TTL_SECONDS));
        $nonce = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $expiresAt = $now + $ttlSeconds;
        $payload = implode('|', [$purpose, (string) $expiresAt, $nonce, self::proofSubject()]);
        $signature = hash_hmac('sha256', $payload, self::proofSecret());
        $proof = rtrim(strtr(base64_encode($payload . '|' . $signature), '+/', '-_'), '=');
        $_SESSION['admin_authorization_proofs'][$nonce] = [
            'purpose' => $purpose,
            'expires_at' => $expiresAt,
        ];

        return ['proof' => $proof, 'purpose' => $purpose, 'expires_at' => $expiresAt];
    }

    /** @return array{valid:bool,reason:string} */
    public static function consumeAuthorizationProof(string $proof, string $purpose, ?int $now = null): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{2,63}$/', $purpose)) {
            return ['valid' => false, 'reason' => 'purpose_invalid'];
        }
        $purpose = self::normalizePurpose($purpose);
        $decoded = base64_decode(strtr($proof, '-_', '+/'), true);
        if (!is_string($decoded)) {
            return ['valid' => false, 'reason' => 'proof_invalid'];
        }
        $parts = explode('|', $decoded);
        if (count($parts) !== 5) {
            return ['valid' => false, 'reason' => 'proof_invalid'];
        }
        [$proofPurpose, $expiresAtText, $nonce, $subject, $signature] = $parts;
        if ($proofPurpose !== $purpose) {
            return ['valid' => false, 'reason' => 'purpose_mismatch'];
        }
        $payload = implode('|', [$proofPurpose, $expiresAtText, $nonce, $subject]);
        if (!hash_equals(hash_hmac('sha256', $payload, self::proofSecret()), $signature)
            || !hash_equals(self::proofSubject(), $subject)
        ) {
            return ['valid' => false, 'reason' => 'proof_invalid'];
        }
        $stored = $_SESSION['admin_authorization_proofs'][$nonce] ?? null;
        if (!is_array($stored)) {
            return ['valid' => false, 'reason' => 'proof_replayed'];
        }
        unset($_SESSION['admin_authorization_proofs'][$nonce]);
        $now = $now ?? time();
        $expiresAt = ctype_digit($expiresAtText) ? (int) $expiresAtText : 0;
        if ($expiresAt < $now || (int) ($stored['expires_at'] ?? 0) !== $expiresAt) {
            return ['valid' => false, 'reason' => 'proof_expired'];
        }
        if (($stored['purpose'] ?? '') !== $purpose) {
            return ['valid' => false, 'reason' => 'purpose_mismatch'];
        }

        return ['valid' => true, 'reason' => 'authorized'];
    }

    private static function normalizePurpose(string $purpose): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{2,63}$/', $purpose)) {
            throw new InvalidArgumentException('invalid authorization proof purpose');
        }
        return $purpose;
    }

    private static function proofSubject(): string
    {
        return hash('sha256', AdminActor::current() . '|'
            . (string) ($_SESSION['admin_role'] ?? ''));
    }

    private static function proofSecret(): string
    {
        $config = DashboardConfig::reload();
        $secret = (string) ($config['auth']['secondary_password_hash'] ?? '');
        if ($secret === '') {
            throw new RuntimeException('secondary authorization proof secret unavailable');
        }
        return hash('sha256', 'admin-proof|' . $secret, true);
    }

    /** @param mixed $inputPassword @return bool */
    public static function verifySecondaryPassword($inputPassword) {
        if (!is_string($inputPassword) || $inputPassword === '') {
            return false;
        }
        $config = DashboardConfig::reload();
        $hash = $config['auth']['secondary_password_hash'] ?? null;
        return $hash ? password_verify($inputPassword, $hash) : false;
    }

    /**
     * @param string $action 操作类型 (refund / verify …)
     * @param string $target 目标标识 (订单号 / 卡券码)
     * @param string|null $admin 稳定脱敏的管理员 actor
     */
    public static function log($action, $target, $admin = null) {
        $admin = $admin ?? AdminActor::current();
        $ip    = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $ipHash = LogSanitizer::stableHash((string) $ip);
        $adminHash = LogSanitizer::stableHash((string) $admin);
        $target = self::sanitizeTarget((string) $target);

        // 过滤换行符防止日志注入
        $clean = function ($v) { return str_replace(["\r", "\n", "\t"], '', $v); };

        $logEntry = sprintf(
            "[%s] IP:%s USER:%s ACTION:%s TARGET:%s\n",
            date('Y-m-d H:i:s'),
            $clean($ipHash),
            $clean($adminHash),
            $clean($action),
            $clean($target)
        );

        $logDir = dirname(__DIR__, 3) . '/logs';
        if (!is_dir($logDir) && !mkdir($logDir, 0755, true) && !is_dir($logDir)) {
            throw new RuntimeException('admin audit directory is unavailable');
        }

        $logFile = $logDir . '/admin_audit_' . date('Y-m-d') . '.log';
        $written = file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
        if ($written === false || $written !== strlen($logEntry)) {
            throw new RuntimeException('admin audit log is unavailable');
        }

        // 每日首次写入时清理 90 天以上的旧日志
        static $cleaned = false;
        if (!$cleaned) {
            $cleaned = true;
            self::cleanOldLogs($logDir, 90);
        }
    }

    private static function sanitizeTarget(string $text): string
    {
        $text = preg_replace('/([?&](?:dt_k|dt_t|dt_s)=)[^&\s]+/i', '$1[redacted]', $text) ?? $text;
        $text = preg_replace('/\b((?:[A-Za-z0-9]+_)*(?:password|token|secret|key)(?:_hash)?)\s*[:=]\s*([^&\s]+)/i', '$1=[redacted]', $text) ?? $text;
        $text = preg_replace_callback('/(?<!\d)1[3-9]\d{9}(?!\d)/', static function (array $match): string {
            return LogSanitizer::phone($match[0]);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\bo[A-Za-z0-9_-]{10,}\b/', static function (array $match): string {
            return LogSanitizer::openid($match[0]);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\b420\d{8,30}\b/', static function (array $match): string {
            return LogSanitizer::transactionId($match[0]);
        }, $text) ?? $text;

        return $text;
    }

    private static function cleanOldLogs(string $logDir, int $retainDays): void
    {
        $cutoff = time() - ($retainDays * 86400);
        $files = glob($logDir . '/admin_audit_*.log');
        if (!$files) return;
        foreach ($files as $f) {
            if (filemtime($f) < $cutoff) {
                @unlink($f);
            }
        }
    }
}

<?php
require_once dirname(__DIR__, 2) . '/Request.php';
/**
 * HTTP 安全响应头 SSOT —— /app/ 域全部入口共用。
 *
 * 接线点：core/Response.php（前台）、admin/index.php、admin/health.php。
 * CSP 不在此处：前台/admin 的 CSP 策略不同，由各入口自持。
 * 应用层实现而非 nginx，避免污染站点根（Site Root Isolation）。
 * Guard: tests/unit/SecurityHeadersContractTest.php
 */
class SecurityHeaders
{
    /** @return array<string,string> */
    public static function headers(bool $isHttps): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-XSS-Protection' => '1; mode=block',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];

        if ($isHttps) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        return $headers;
    }

    public static function isHttpsRequest(): bool
    {
        // One trusted transport decision for HSTS and every session cookie.
        // A caller-supplied X-Forwarded-Proto is not TLS proof on its own.
        return (new Request())->isHttps();
    }

    public static function send(): void
    {
        foreach (self::headers(self::isHttpsRequest()) as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}

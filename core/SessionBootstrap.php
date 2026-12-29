<?php

declare(strict_types=1);

final class SessionBootstrap
{
    public static function start(array $appConfig, array $sessionConfig, ?int $gcMaxLifetime = null): void
    {
        if ($gcMaxLifetime !== null) {
            ini_set('session.gc_maxlifetime', (string) $gcMaxLifetime);
        }
        $cookieSecure = $sessionConfig['cookie_secure'] ?? 'auto';
        if ($cookieSecure === 'auto') {
            require_once __DIR__ . '/modules/HttpSecurityHeaders/SecurityHeaders.php';
            $cookieSecure = SecurityHeaders::isHttpsRequest() ? '1' : '0';
        }
        ini_set('session.cookie_secure', (string) $cookieSecure);
        ini_set('session.cookie_httponly', (string) ($sessionConfig['cookie_httponly'] ?? 1));
        ini_set('session.cookie_samesite', (string) ($sessionConfig['cookie_samesite'] ?? 'Lax'));
        ini_set('session.use_strict_mode', '1');
        session_name($appConfig['session']['name'] ?? 'WEIXUNCHONG');
        session_start();
    }
}

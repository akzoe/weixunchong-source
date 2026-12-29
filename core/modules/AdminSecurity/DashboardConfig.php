<?php

class DashboardConfig
{
    private static ?array $cached = null;

    public static function load(): array
    {
        if (self::$cached === null) {
            self::reload();
        }

        return self::$cached;
    }

    /** Password login is opt-in. Old configuration keys never enable it. */
    public static function passwordLoginMatches(string $username, string $password): bool
    {
        $auth = self::load()['auth'] ?? [];
        $expectedUsername = trim((string) ($auth['username'] ?? ''));
        $passwordHash = (string) ($auth['password_hash'] ?? '');

        return $expectedUsername !== ''
            && $passwordHash !== ''
            && hash_equals($expectedUsername, $username)
            && password_verify($password, $passwordHash);
    }

    /**
     * Session-bound fingerprint for password-mode admin sessions.
     * Changes when the configured password hash rotates.
     */
    public static function passwordHashFingerprint(): string
    {
        $passwordHash = (string) (self::load()['auth']['password_hash'] ?? '');
        if ($passwordHash === '') {
            return '';
        }

        return hash('sha256', $passwordHash);
    }

    public static function reload(): array
    {
        $path = getenv('DASHBOARD_CONFIG_PATH');
        $raw = [];
        if (is_string($path) && $path !== '' && is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $raw = $loaded;
            }
        }

        self::$cached = self::normalize($raw);
        return self::$cached;
    }

    private const AUTH_KEY_ALIASES = [
        'secondary_password_hash' => 'DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH',
    ];

    private static function normalize(array $config): array
    {
        if (isset($config['DASHBOARD_BASE_PATH']) && !isset($config['base_path'])) {
            $config['base_path'] = (string) $config['DASHBOARD_BASE_PATH'];
        }

        $auth = isset($config['auth']) && is_array($config['auth']) ? $config['auth'] : [];
        // Only secondary confirmation retains its configuration aliases.
        $auth = self::overlayAuthAliases($auth, $config);
        $login = $config['snapshot_password_login'] ?? null;
        unset($config['snapshot_password_login']);
        $auth['username'] = '';
        $auth['password_hash'] = '';
        if (is_array($login) && ($login['enabled'] ?? null) === true
            && is_string($login['username'] ?? null) && is_string($login['password_hash'] ?? null)) {
            $username = trim($login['username']);
            $hash = $login['password_hash'];
            if (!in_array($username, ['', 'your_admin_username', 'disabled-admin'], true)
                && !in_array($hash, ['', 'your_admin_password_hash', 'disabled-password-hash'], true)
                && password_get_info($hash)['algoName'] !== 'unknown') {
                $auth['username'] = $username;
                $auth['password_hash'] = $hash;
            }
        }
        $config['auth'] = self::rejectPlaceholderAuth($auth);
        if (!isset($config['base_path']) || !is_string($config['base_path']) || $config['base_path'] === '') {
            $config['base_path'] = '/app/admin';
        }

        return $config;
    }

    /**
     * @param array<string,mixed> $auth
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private static function overlayAuthAliases(array $auth, array $config): array
    {
        if (!class_exists('EnvConfig') && is_file(__DIR__ . '/../../EnvConfig.php')) {
            require_once __DIR__ . '/../../EnvConfig.php';
        }
        $envConfig = class_exists('EnvConfig') ? EnvConfig::all() : [];
        foreach (self::AUTH_KEY_ALIASES as $authKey => $alias) {
            if (isset($auth[$authKey])) {
                continue;
            }
            if (isset($config[$alias])) {
                $auth[$authKey] = (string) $config[$alias];
                continue;
            }
            if (isset($envConfig[$alias])) {
                $auth[$authKey] = (string) $envConfig[$alias];
            }
        }
        return $auth;
    }

    /** @param array<string,mixed> $auth @return array<string,mixed> */
    private static function rejectPlaceholderAuth(array $auth): array
    {
        $auth['secondary_password_hash'] = $auth['secondary_password_hash'] ?? '';
        if ((string) $auth['secondary_password_hash'] === 'your_admin_secondary_password_hash') {
            $auth['secondary_password_hash'] = '';
        }

        return $auth;
    }
}

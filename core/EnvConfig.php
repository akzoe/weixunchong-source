<?php
/**
 * 运行时配置加载器
 *
 * 加载优先级（高 → 低）：
 * 1) APP_CONFIG_PATH    — 显式指定的配置文件路径
 * 2) APP_CONFIG_DIR     — 显式指定的配置目录（在其下查找 .env.php / env.php）
 * 3) XDG / HOME         — 用户受管配置目录（~/.config/weixunchong/...）
 * 4) APP_ROOT           — 项目树内 /.env.php 或 /env.php（兑底 fallback）
 *
 * 显式环境变量（见 ENV_KEYS）始终覆盖文件配置，便于生产环境走密钥管理/注入。
 *
 * 2026-04-25 R6：取消 APP_ALLOW_IN_TREE_CONFIG 伪开关。原设计采纳周期内 8 个入口均强制 putenv(...=1)，
 * 从未被“关闭”过，其安全语义名存实亡，反而增加了样板代码。现在 in-tree config 始终可用。
 */
class EnvConfig
{
    private static ?array $config = null;
    private static ?string $sourcePath = null;

    private const ENV_KEYS = [
        'ENV',
        'DB_HOST',
        'DB_USERNAME',
        'DB_PASSWORD',
        'DB_NAME',
        'DB_PORT',
        'DB_CHARSET',
        'DB_CONNECT_TIMEOUT',
        'SUPABASE_URL_HTTP',
        'SUPABASE_URL_HTTPS',
        'SUPABASE_HOST',
        'SUPABASE_PORT',
        'SUPABASE_USERNAME',
        'SUPABASE_PASSWORD',
        'SUPABASE_DB_NAME',
        'WECHAT_APP_ID',
        'WECHAT_APP_SECRET',
        'MCHID',
        'API_KEY',
        'API_V3_KEY',
        'WECHAT_H5_WAP_URL',
        'WECHAT_H5_WAP_NAME',
        'WECHAT_CERT_PATH',
        'WECHAT_CERT_KEY_PATH',
        'WECHAT_PLATFORM_PUBLIC_KEY_PATH',
        'WECHAT_CERT_SERIAL_NO',
        'WECHAT_REFUND_URL',
        'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED',
        'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED',
        'ALIPAY_APP_ID',
        'ALIPAY_PRIVATE_KEY',
        'ALIPAY_PUBLIC_KEY',
        'ALIPAY_NOTIFY_URL',
        'ALIPAY_RETURN_URL',
        'ALIPAY_GATEWAY',
        'SITE_NAME',
        'SITE_URL',
        'DEBUG_MODE',
        'DEBUG_AUTO_LOGIN',
        'TEST_OPENID',
        'TEST_USER_ID',
        'TIMEZONE',
        'LOG_PATH',
        'SESSION_TIMEOUT',
        'CSRF_TOKEN_LIFETIME',
        'UPLOAD_TOKEN_SECRET',
        'ALLOWED_DOMAINS',
        'VOUCHER_EXPIRE_DAYS',
        'ORDER_ID_PREFIX',
        'PAYMENT_TIMEOUT',
        'CALLBACK_URL',
        'NOTIFY_URL',
        'WXPAY_NOTIFY_URL',
        'SSH_HOST',
        'SSH_USER',
        'SSH_AUTH_METHOD',
        'SSH_KEY_PATH',
        'SSH_REMOTE_PATH',
        'DASHBOARD_ADMIN_USERNAME',
        'DASHBOARD_ADMIN_PASSWORD_HASH',
        'DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH',
        'DASHBOARD_TICKET_SECRET',
        'DASHBOARD_TEMP_ADMIN_OPENID',
        // ==================== AI 润色服务 ====================
        'AI_ENABLED',
        'AI_API_BASE',
        'AI_API_KEY',
        'AI_MODEL',
        'AI_TIMEOUT',
        'AI_POLISH_PENDING_STALE_SECONDS',
        'AI_POLISH_FAILED_RETRY_SECONDS',
        // ==================== 腾讯地图（同城领取逆地理编码） ====================
        'TENCENT_MAP_KEY',
        'CUSTOMER_WECHAT_ID',
        'CUSTOMER_SUPPORT_EMAIL',
        // ==================== 搜索引擎 URL 提交 ====================
        'BAIDU_SUBMIT_SITE',
        'BAIDU_SUBMIT_TOKEN',
        'TOUTIAO_PUSH_TOKEN',
        // ==================== 积压告警 Webhook ====================
        'BACKLOG_ALERT_WEBHOOK_URL',
        'BACKLOG_ALERT_WEBHOOK_TYPE',
        'BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS',
        // ==================== 短信通知 ====================
        'SMS_PROVIDER',
        'SMS_SERVICE_NOTICES_ENABLED',
        'SMS_TENCENT_SECRET_ID',
        'SMS_TENCENT_SECRET_KEY',
        'SMS_TENCENT_SDK_APP_ID',
        'SMS_TENCENT_SIGN_NAME',
        'SMS_TENCENT_REGION',
        'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP',
        'SMS_TENCENT_TEMPLATE_DELIVERY_PUBLIC_EXPIRY_REMINDER',
        'PET_MATERIAL_CLAIM_SECRET',
        'PET_MATERIAL_COS_SECRET_ID',
        'PET_MATERIAL_COS_SECRET_KEY',
        'PET_MATERIAL_COS_REGION',
        'PET_MATERIAL_COS_BUCKET',
        'PET_MATERIAL_COS_TIMEOUT',
        'PET_MATERIAL_RENDERER_BIN',
        'PET_MATERIAL_DOWNLOAD_SECRET',
        'PET_MATERIAL_PUBLIC_ACTION_SECRET',
        'HEALTH_DISK_FREE_MIN_MB',
        'HEALTH_PENDING_QUEUE_MAX',
        'ADMIN_HEALTH_TOKEN',
        'DEPLOY_HEALTH_TOKEN',
        'TRUSTED_PROXIES',
        'TRUSTED_HEADERS',
    ];

    private const PATH_KEYS = [
        'WECHAT_CERT_PATH',
        'WECHAT_CERT_KEY_PATH',
        'WECHAT_PLATFORM_PUBLIC_KEY_PATH',
        'SSH_KEY_PATH',
        'LOG_PATH',
    ];

    public static function all(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $primary = [];
        $fallback = [];

        foreach (self::candidatePaths() as $candidate) {
            $loaded = self::loadPhpArray($candidate);
            if (empty($loaded)) {
                continue;
            }
            if (empty($primary)) {
                $primary = $loaded;
                self::$sourcePath = $candidate;
                continue;
            }

            $fallback = $loaded;
            break;
        }

        $config = self::mergePreferValid($primary, $fallback);
        $config = self::applyEnvOverrides($config);
        $config = self::normalizePaths($config, self::configBaseDir());

        self::$config = $config;
        return self::$config;
    }

    public static function reload(): array
    {
        self::$config = null;
        self::$sourcePath = null;
        self::resetDependentCaches();
        return self::all();
    }

    public static function sourcePath(): ?string
    {
        self::all();
        return self::$sourcePath;
    }

    public static function get(string $key, $default = null)
    {
        $config = self::all();
        return $config[$key] ?? $default;
    }

    /**
     * 运行时覆盖单个配置项（不写入文件）
     */
    public static function override(string $key, $value): void
    {
        $config = self::all();
        self::$config[$key] = $value;
        self::resetDependentCaches();
    }

    /**
     * 清空配置缓存但不立刻重载（下次 get/all 时才从磁盘读）
     *
     * @internal 仅供单元测试使用；生产路径调用会记录警告并拒绝。
     * @codeCoverageIgnore
     */
    public static function resetForTesting(): void
    {
        if (PHP_SAPI !== 'cli' && !defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
            self::logGuardWarning('[EnvConfig] resetForTesting refused in non-CLI/non-test context');
            return;
        }
        self::$config = null;
        self::$sourcePath = null;
        self::resetDependentCaches();
    }

    /**
     * 直接注入配置数组，绕过磁盘加载（单元测试隔离）
     *
     * @internal 仅供单元测试使用；生产路径调用会记录警告并拒绝。
     * @codeCoverageIgnore
     */
    public static function setForTesting(array $config): void
    {
        if (PHP_SAPI !== 'cli' && !defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
            self::logGuardWarning('[EnvConfig] setForTesting refused in non-CLI/non-test context');
            return;
        }
        self::$config = $config;
        self::$sourcePath = '__injected__';
        self::resetDependentCaches();
    }

    private static function resetDependentCaches(): void
    {
        if (class_exists('Config', false) && method_exists('Config', 'reload')) {
            Config::reload();
        }
    }

    private static function appRoot(): string
    {
        if (defined('APP_ROOT')) {
            return APP_ROOT;
        }
        return dirname(__DIR__);
    }

    /**
     * @return string[]
     */
    private static function candidatePaths(): array
    {
        $paths = [];
        $appRoot = self::appRoot();
        $appName = basename($appRoot);

        $pushDir = static function (string $dir) use (&$paths): void {
            $dir = rtrim($dir, '/\\');
            if ($dir === '') {
                return;
            }

            $paths[] = $dir . '/.env.php';
            $paths[] = $dir . '/env.php';
        };

        $explicitPath = getenv('APP_CONFIG_PATH');
        if (is_string($explicitPath) && trim($explicitPath) !== '') {
            $paths[] = trim($explicitPath);
        }

        $explicitDir = getenv('APP_CONFIG_DIR');
        if (is_string($explicitDir) && trim($explicitDir) !== '') {
            $pushDir(trim($explicitDir));
        }

        $xdgConfig = getenv('XDG_CONFIG_HOME');
        if (is_string($xdgConfig) && trim($xdgConfig) !== '') {
            $base = rtrim(trim($xdgConfig), '/\\') . '/weixunchong';
            $pushDir($base . '/' . $appName);
            $pushDir($base);
        }

        $home = getenv('HOME');
        if (is_string($home) && trim($home) !== '') {
            $base = rtrim(trim($home), '/\\') . '/.config/weixunchong';
            $pushDir($base . '/' . $appName);
            $pushDir($base);
        }

        // 项目树内 .env.php / env.php 作为兜底（最低优先级）。
        // 如需禁用此 fallback，使用 APP_CONFIG_PATH / APP_CONFIG_DIR 显式指定外部配置。
        $pushDir($appRoot);

        return array_values(array_unique($paths));
    }

    private static function loadPhpArray(string $path): array
    {
        if (!self::pathAllowedByOpenBaseDir($path)) {
            return [];
        }

        if (!is_file($path)) {
            return [];
        }

        if (!is_readable($path)) {
            return [];
        }

        $config = require $path;
        return is_array($config) ? $config : [];
    }

    private static function pathAllowedByOpenBaseDir(string $path): bool
    {
        $openBaseDir = (string) ini_get('open_basedir');
        if (trim($openBaseDir) === '') {
            return true;
        }

        return self::pathIsUnderOpenBaseDir($path, $openBaseDir);
    }

    private static function pathIsUnderOpenBaseDir(string $path, string $openBaseDir): bool
    {
        $normalizedPath = self::normalizePathForCompare($path);
        foreach (explode(PATH_SEPARATOR, $openBaseDir) as $base) {
            $base = trim($base);
            if ($base === '') {
                continue;
            }
            if ($base === '.') {
                $base = getcwd() ?: self::appRoot();
            }
            $normalizedBase = rtrim(self::normalizePathForCompare($base), '/');
            if ($normalizedBase === '') {
                continue;
            }
            if ($normalizedPath === $normalizedBase || strpos($normalizedPath, $normalizedBase . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    private static function normalizePathForCompare(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path !== '' && $path[0] !== '/') {
            $path = (getcwd() ?: self::appRoot()) . '/' . $path;
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return '/' . implode('/', $parts);
    }

    private static function logGuardWarning(string $message): void
    {
        if (!class_exists('Logger', false)) {
            $loggerFile = __DIR__ . '/modules/Logging/Logger.php';
            if (is_file($loggerFile)) {
                require_once $loggerFile;
            }
        }

        if (class_exists('Logger', false)) {
            Logger::channel('default')->warning($message);
            return;
        }

        error_log($message);
    }

    private static function applyEnvOverrides(array $config): array
    {
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            if ($value === false) {
                continue;
            }

            $config[$key] = self::castEnvValue($key, $value);
        }

        return $config;
    }

    private static function castEnvValue(string $key, string $value)
    {
        $booleanKeys = [
            'SMS_SERVICE_NOTICES_ENABLED',
            'DEBUG_MODE',
            'DEBUG_AUTO_LOGIN',
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED',
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED',
            'AI_ENABLED',
        ];

        $integerKeys = [
            'SUPABASE_PORT',
            'DB_PORT',
            'DB_CONNECT_TIMEOUT',
            'TEST_USER_ID',
            'SESSION_TIMEOUT',
            'CSRF_TOKEN_LIFETIME',
            'VOUCHER_EXPIRE_DAYS',
            'PAYMENT_TIMEOUT',
        ];

        if (in_array($key, $booleanKeys, true)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if (in_array($key, $integerKeys, true)) {
            return (int) $value;
        }

        if ($key === 'ALLOWED_DOMAINS') {
            return self::parseAllowedDomains($value);
        }

        return $value;
    }

    private static function parseAllowedDomains(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $value)), static function ($item) {
            return $item !== '';
        }));
    }

    private static function configBaseDir(): ?string
    {
        if (self::$sourcePath !== null) {
            return dirname(self::$sourcePath);
        }

        $explicitDir = getenv('APP_CONFIG_DIR');
        if (is_string($explicitDir) && trim($explicitDir) !== '') {
            return rtrim(trim($explicitDir), '/\\');
        }

        $explicitPath = getenv('APP_CONFIG_PATH');
        if (is_string($explicitPath) && trim($explicitPath) !== '') {
            return dirname(trim($explicitPath));
        }

        return null;
    }

    private static function normalizePaths(array $config, ?string $baseDir): array
    {
        if ($baseDir === null) {
            return $config;
        }

        foreach (self::PATH_KEYS as $key) {
            if (!isset($config[$key]) || !is_string($config[$key])) {
                continue;
            }

            $value = trim($config[$key]);
            if ($value === '' || self::isAbsolutePath($value) || self::looksLikeUrl($value)) {
                continue;
            }

            $config[$key] = rtrim($baseDir, '/\\') . '/' . ltrim($value, '/\\');
        }

        return $config;
    }

    private static function isAbsolutePath(string $path): bool
    {
        // 单引号字面量中 [\\/] 实际生成正则 [\/]（仅匹配 /）；
        // 需要 [\\\\/] 才能让正则引擎看到 \\（反斜杠）与 / 两个分隔符。
        return strpos($path, '/') === 0 || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    }

    private static function looksLikeUrl(string $value): bool
    {
        return preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $value) === 1;
    }

    private static function mergePreferValid(array $primary, array $fallback): array
    {
        if (empty($primary)) {
            return $fallback;
        }
        if (empty($fallback)) {
            return $primary;
        }

        $merged = $primary;
        foreach ($fallback as $key => $fallbackValue) {
            // DEBUG/测试键：仅在 primary 中未显式设置时才从 fallback 取值，
            // 防止 fallback 的 DEBUG_MODE=true 意外覆盖生产配置
            if (in_array($key, ['DEBUG_MODE', 'TEST_OPENID', 'TEST_USER_ID'], true)) {
                if (!array_key_exists($key, $merged)) {
                    $merged[$key] = $fallbackValue;
                }
                continue;
            }

            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $fallbackValue;
                continue;
            }

            $primaryValue = $merged[$key];
            if (!self::isUsableValue($key, $primaryValue) && self::isUsableValue($key, $fallbackValue)) {
                $merged[$key] = $fallbackValue;
            }
        }

        return $merged;
    }

    private static function isUsableValue(string $key, $value): bool
    {
        if (!is_scalar($value) && $value !== null) {
            return true;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return false;
        }
        if (self::looksLikePlaceholder($text)) {
            return false;
        }

        return self::validateConfigValue($key, $text);
    }

    private static function validateConfigValue(string $key, string $text): bool
    {
        $validators = [
            'MCHID' => fn($t) => preg_match('/^\d{10}$/', $t) === 1,
            'API_KEY' => fn($t) => strlen($t) === 32,
            'API_V3_KEY' => fn($t) => strlen($t) === 32,
            'WECHAT_APP_ID' => fn($t) => preg_match('/^wx[a-zA-Z0-9]{16}$/', $t) === 1,
            'WECHAT_APP_SECRET' => fn($t) => strlen($t) === 32,
            'ALIPAY_APP_ID' => fn($t) => preg_match('/^\d{16}$/', $t) === 1,
            'ALIPAY_PRIVATE_KEY' => fn($t) => strlen(preg_replace('/\s+/', '', $t)) >= 512,
            'ALIPAY_PUBLIC_KEY' => fn($t) => strlen(preg_replace('/\s+/', '', $t)) >= 256,
            'ALIPAY_NOTIFY_URL' => fn($t) => filter_var($t, FILTER_VALIDATE_URL) !== false,
            'ALIPAY_RETURN_URL' => fn($t) => filter_var($t, FILTER_VALIDATE_URL) !== false,
            'NOTIFY_URL' => fn($t) => filter_var($t, FILTER_VALIDATE_URL) !== false,
            'WXPAY_NOTIFY_URL' => fn($t) => filter_var($t, FILTER_VALIDATE_URL) !== false,
            'SITE_URL' => fn($t) => filter_var($t, FILTER_VALIDATE_URL) !== false,
        ];

        if (isset($validators[$key])) {
            return $validators[$key]($text);
        }

        return true;
    }

    private static function looksLikePlaceholder(string $value): bool
    {
        if (preg_match('/^(your_|your-|example_|example-|replace_|replace-|changeme|placeholder|test_)/i', $value) === 1) {
            return true;
        }

        $lower = strtolower($value);
        return strpos($lower, 'your_domain') !== false
            || strpos($lower, 'your-db') !== false
            || strpos($lower, 'your_db') !== false
            || strpos($lower, 'example.com') !== false;
    }
}

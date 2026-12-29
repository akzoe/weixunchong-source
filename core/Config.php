<?php
/**
 * 配置管理类 — 集中管理应用配置，避免硬编码
 */
class Config
{
    private static $config = null;

    private static function getConfig(): array
    {
        if (self::$config === null) {
            self::$config = EnvConfig::all();
        }
        return self::$config;
    }

    public static function reload(): void
    {
        self::$config = null;
    }

    public static function get(string $key, $default = null)
    {
        return self::getConfig()[$key] ?? $default;
    }

    public static function getSiteDomain(): string
    {
        return self::get('SITE_DOMAIN', 'www.weixunchong.com');
    }

    public static function getSiteUrl(string $path = ''): string
    {
        $siteUrl = rtrim((string) self::get('SITE_URL', ''), '/');
        if ($siteUrl !== '' && filter_var($siteUrl, FILTER_VALIDATE_URL) !== false) {
            $base = $siteUrl;
        } else {
            $base = self::get('SITE_PROTOCOL', 'https') . '://' . self::getSiteDomain();
        }
        if ($path === '') {
            return $base;
        }
        return $base . ('/' === $path[0] ? $path : '/' . $path);
    }

    public static function toAbsoluteUrl(string $url): string
    {
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        if (isset($url[0]) && $url[0] === '/') {
            return self::getSiteUrl($url);
        }

        return $url;
    }

    public static function getWxpayNotifyUrl(): string
    {
        return self::get(
            'WXPAY_NOTIFY_URL',
            self::get('NOTIFY_URL', self::getSiteUrl('/app/notify/wechat'))
        );
    }

    public static function isProduction(): bool
    {
        return self::get('ENV', 'production') === 'production';
    }
}

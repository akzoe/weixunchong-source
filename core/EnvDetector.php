<?php
/**
 * 环境检测器
 * core/EnvDetector.php
 */

class EnvDetector
{
    private static ?string $cached = null;

    public static function detect(): string
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

        if (strpos($ua, 'MicroMessenger') !== false) {
            self::$cached = 'wechat';
        } elseif (strpos($ua, 'AlipayClient') !== false) {
            self::$cached = 'alipay';
        } elseif (preg_match('/Mobile|Android|iPhone|iPad/i', $ua)) {
            self::$cached = 'h5';
        } else {
            self::$cached = 'browser';
        }

        return self::$cached;
    }

    public static function isWechat(): bool
    {
        return self::detect() === 'wechat';
    }

    public static function isAlipay(): bool
    {
        return self::detect() === 'alipay';
    }

    public static function isH5(): bool
    {
        return self::detect() === 'h5';
    }

    public static function isMobile(): bool
    {
        return in_array(self::detect(), ['wechat', 'alipay', 'h5']);
    }
}

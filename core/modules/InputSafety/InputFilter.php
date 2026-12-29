<?php
/**
 * 输入过滤工具类 — 替代 PHP 8.1+ 已废弃的 FILTER_SANITIZE_STRING
 */

class InputFilter
{
    private const MAX_STRING_LENGTH = 10000;
    private const DEFAULT_KEY_MAX_LENGTHS = [
        'aftersales_contact_phone' => 32,
        'aftersales_description' => 2000,
        'aftersales_request_amount' => 32,
        'aftersales_request_type' => 32,
        'breed' => 64,
        'city' => 64,
        'code' => 64,
        'color' => 64,
        'contact_name' => 64,
        'contact_phone' => 32,
        'description' => 2000,
        'gender' => 16,
        'lost_area' => 128,
        'lost_date' => 64,
        'lost_location' => 256,
        'lost_time' => 64,
        'name' => 64,
        'order_number' => 64,
        'openid' => 128,
        'pet_feature' => 2000,
        'pet_name' => 64,
        'pet_type' => 16,
        'phone' => 32,
        'refund_reason' => 1000,
        'refund_type' => 32,
        'size' => 32,
        'species' => 16,
        'template_id' => 64,
        'voucher_code' => 64,
    ];

    /**
     * 从 $_GET 获取并清理字符串
     */
    public static function get(string $key, string $default = '', int $maxLength = 0): string
    {
        return self::getString($_GET, $key, $default, $maxLength);
    }

    /**
     * 从 $_POST 获取并清理字符串
     */
    public static function post(string $key, string $default = '', int $maxLength = 0): string
    {
        return self::getString($_POST, $key, $default, $maxLength);
    }

    private static function getString(array $source, string $key, string $default = '', int $maxLength = 0): string
    {
        if (!isset($source[$key]) || is_array($source[$key])) {
            return $default;
        }

        $limit = $maxLength > 0 ? $maxLength : self::defaultMaxLengthForKey($key);
        return self::sanitizeString($source[$key], $limit);
    }

    /**
     * 清理字符串：移除标签、NULL 字节，限制长度
     *
     * @param mixed $value 输入值
     * @param int $maxLength 最大长度（0 表示使用默认限制）
     * @return string
     */
    public static function sanitizeString($value, int $maxLength = 0): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = (string)$value;
        if ($value === '') {
            return '';
        }

        if (mb_strlen($value, 'UTF-8') > self::MAX_STRING_LENGTH) {
            $value = mb_substr($value, 0, self::MAX_STRING_LENGTH, 'UTF-8');
        }

        $value = str_replace(chr(0), '', $value);
        $value = trim(strip_tags($value));

        $limit = $maxLength > 0 ? $maxLength : self::MAX_STRING_LENGTH;
        if (mb_strlen($value, 'UTF-8') > $limit) {
            $value = mb_substr($value, 0, $limit, 'UTF-8');
        }

        return $value;
    }

    private static function defaultMaxLengthForKey(string $key): int
    {
        $normalized = strtolower($key);
        return self::DEFAULT_KEY_MAX_LENGTHS[$normalized] ?? self::MAX_STRING_LENGTH;
    }

    /**
     * 验证手机号格式（中国大陆 11 位）
     */
    public static function validatePhone(string $phone): bool
    {
        if (strlen($phone) !== 11) {
            return false;
        }
        return preg_match('/^1[3-9]\d{9}$/', $phone) === 1;
    }

    /**
     * 验证订单号格式
     * 兼容格式：
     * 1) 18位纯数字（旧版订单号）
     * 2) 14位日期 + 8位hex（当前卡券订单号）
     * 3) 退款单号：RF 前缀 + 14位日期 + 8位hex
     * 4) 红包充值单号：RP 前缀 + 14位日期 + 8位hex（Phase 11 · 转发领红包）
     */
    public static function validateOrderNumber(string $orderNumber): bool
    {
        // 当前格式 14位日期 + 16hex（8字节随机，2026-06 加宽）；保留历史 8hex（4字节）与 18位纯数字兼容。
        return preg_match('/^(?:\d{18}|(?:RF|RP)?\d{14}[0-9a-fA-F]{8}(?:[0-9a-fA-F]{8})?)$/', $orderNumber) === 1;
    }

    /**
     * 校验照片 URL 是否属于允许的域名
     */
    public static function isAllowedPhotoUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if ($parsed === false || empty($parsed['scheme']) || empty($parsed['host'])) {
            return false;
        }
        if (!in_array($parsed['scheme'], ['https', 'http'], true)) {
            return false;
        }
        $allowedHosts = ['img.weixunchong.com', 'www.weixunchong.com', 'weixunchong.com'];
        $cosHost = EnvConfig::get('COS_BUCKET', '') . '.cos.' . EnvConfig::get('COS_REGION', '') . '.myqcloud.com';
        if ($cosHost !== '.cos..myqcloud.com') {
            $allowedHosts[] = $cosHost;
        }
        return in_array($parsed['host'], $allowedHosts, true);
    }
}

<?php
/**
 * 日志 PII 脱敏工具
 */
class LogSanitizer
{
    /**
     * 通用脱敏入口，按类型分发到具体方法
     * @param string|null $val  原始值
    * @param string      $type 类型标识: openid|phone|voucher|transaction|order|refund
     */
    public static function mask(?string $val, string $type = 'openid'): string
    {
        switch ($type) {
            case 'openid':      return self::openid($val);
            case 'phone':       return self::phone($val);
            case 'voucher':     return self::voucherCode($val);
            case 'transaction': return self::transactionId($val);
            case 'order':       return self::orderNumber($val);
            case 'refund':      return self::refundNo($val);
            default:            return self::openid($val);
        }
    }

    /** oX4a5bCdEfGh... → openid#稳定短标识 */
    public static function openid(?string $val): string
    {
        if (empty($val)) return '[empty]';
        return 'openid#' . self::stableHash($val, 12);
    }

    public static function stableHash(?string $val, int $length = 12): string
    {
        if (empty($val)) return '[empty]';
        $length = max(6, min(32, $length));
        return substr(hash('sha256', $val), 0, $length);
    }

    /** 13812340001 → 138****0001 */
    public static function phone(?string $val): string
    {
        if (empty($val) || strlen($val) < 7) return '[empty]';
        return substr($val, 0, 3) . '****' . substr($val, -4);
    }

    /** ABCD1234 → ABC***** */
    public static function voucherCode(?string $val): string
    {
        if (empty($val)) return '[empty]';
        return substr($val, 0, 3) . str_repeat('*', max(0, strlen($val) - 3));
    }

    /** 4200001234567890 → 420000*** */
    public static function transactionId(?string $val): string
    {
        if (empty($val)) return '[empty]';
        return substr($val, 0, 6) . '***';
    }

    /** WXC20260415123456 → WXC202*** */
    public static function orderNumber(?string $val): string
    {
        if (empty($val)) return '[empty]';
        return substr($val, 0, 6) . '***';
    }

    public static function refundNo(?string $val): string
    {
        if (empty($val)) return '[empty]';
        return substr($val, 0, 6) . '***';
    }
}

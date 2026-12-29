<?php

require_once __DIR__ . '/../../../EnvConfig.php';

/**
 * 退款网关人工审核阀门：开启后阻断自动调用微信/支付宝退款 API。
 *
 * 配置项（.env.php / 环境变量，默认 false）：
 *   WECHAT_REFUND_MANUAL_REVIEW_REQUIRED
 *   ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED
 *
 * 仅拦截 execute() 发起的主动网关退款；支付平台退款回调（NOTIFY_COMPLETE）不受影响。
 */
final class RefundManualReviewGate
{
    public static function isWechatManualReviewRequired(): bool
    {
        return self::envBool('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', false);
    }

    public static function isAlipayManualReviewRequired(): bool
    {
        return self::envBool('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', false);
    }

    /**
     * @param array<string, mixed> $voucher
     */
    public static function blockedMessageForVoucher(array $voucher): ?string
    {
        $channel = (string) ($voucher['payment_channel'] ?? '');
        if ($channel === 'alipay' && self::isAlipayManualReviewRequired()) {
            return '支付宝退款人工审核阀门已开启：本单不会自动调用退款 API，请在支付宝商户平台人工处理，完成后依赖退款回调或对账同步。';
        }

        if ($channel === 'wechat' && self::isWechatManualReviewRequired()) {
            return '微信退款人工审核阀门已开启：本单不会自动调用退款 API，请在微信支付商户平台人工处理，完成后依赖退款回调或对账同步。';
        }

        return null;
    }

    private static function envBool(string $key, bool $default): bool
    {
        $value = EnvConfig::get($key, $default);
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }
        if (!is_string($value)) {
            return $default;
        }

        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return $default;
        }
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $default;
    }
}

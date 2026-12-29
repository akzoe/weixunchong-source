<?php

declare(strict_types=1);

/**
 * 微信支付回调的传输版本判定：所有入口共用同一组请求头规则。
 */
final class WechatNotifyRequest
{
    public static function isV3(): bool
    {
        foreach ($_SERVER as $key => $value) {
            if (strpos((string) $key, 'HTTP_WECHATPAY_') === 0 && trim((string) $value) !== '') {
                return true;
            }
        }

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $key => $value) {
                    if (stripos((string) $key, 'Wechatpay-') === 0 && trim((string) $value) !== '') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public static function version(): string
    {
        return self::isV3() ? 'v3' : 'v2';
    }
}

<?php
/**
 * WechatRefundNotifyParser — 微信退款回调报文解析
 *
 * 背景：
 * - `WechatRefundService::refund()` 目前使用微信支付 V2 XML/mTLS 退款接口
 *   （`https://api.mch.weixin.qq.com/secapi/pay/refund`），微信只会按 V2 XML
 *   下发退款通知。
 * - `PaymentNotifyController::notifyWechatRefund()` 原实现强制按 V3 JSON +
 *   Wechatpay headers 校验，导致 V2 回调永远无法落库、请求长期停留在
 *   `refunding`。
 *
 * 本类用请求特征（Wechatpay-Signature 头是否存在）区分 V2/V3：
 * - V3：委托给 `WxpayNotifyService::getInstance('v3')` 走 RSA-SHA256 +
 *   AES-256-GCM 链路。
 * - V2：按微信文档用 md5(API_KEY) 作密钥对 `req_info` 做 AES-256-ECB 解密，
 *   再解析内层 XML。
 *
 * @return array{refund_status: string, out_refund_no: string, out_trade_no?: string, transaction_id?: string}|null
 */

declare(strict_types=1);

require_once __DIR__ . '/Internal/WxpayNotifyService.php';
require_once __DIR__ . '/WechatNotifyRequest.php';

final class WechatRefundNotifyParser
{
    /**
     * 根据请求特征自动分发 V2/V3。验签/解密失败返回 null。
     */
    public static function parse(string $rawBody): ?array
    {
        if ($rawBody === '') {
            return null;
        }

        if (WechatNotifyRequest::isV3()) {
            return self::parseV3();
        }
        return self::parseV2($rawBody);
    }

    /**
     * V2 回调报文结构：
     *   <xml>
     *     <return_code>SUCCESS</return_code>
     *     <appid>...</appid>
     *     <mch_id>...</mch_id>
     *     <nonce_str>...</nonce_str>
     *     <req_info>base64(AES-256-ECB(plain, md5(API_KEY)))</req_info>
     *     <sign>MD5(...)</sign>
     *   </xml>
     * 解密后的内层 XML 含 out_refund_no / refund_status / out_trade_no /
     * transaction_id 等字段。
     */
    public static function parseV2(string $rawBody, ?string $apiKey = null): ?array
    {
        $outer = self::xmlToArray($rawBody);
        if (empty($outer) || ($outer['return_code'] ?? '') !== 'SUCCESS') {
            return null;
        }

        $reqInfoB64 = $outer['req_info'] ?? '';
        if ($reqInfoB64 === '') {
            return null;
        }

        $cipher = base64_decode($reqInfoB64, true);
        if ($cipher === false || $cipher === '') {
            return null;
        }

        if ($apiKey === null) {
            $config = EnvConfig::all();
            $apiKey = (string) ($config['API_KEY'] ?? '');
        }
        if ($apiKey === '') {
            Logger::channel('refund')->error('[WechatRefundNotifyParser] V2 解密失败: API_KEY 未配置');
            return null;
        }

        // 签名验证（CRITICAL-02 fix）：解密前必须先验证外层签名，防止伪造回调
        if (!self::validateV2Signature($outer, $apiKey)) {
            Logger::channel('refund')->error('[WechatRefundNotifyParser] V2 签名验证失败', [
                'appid' => $outer['appid'] ?? '',
                'mch_id' => $outer['mch_id'] ?? '',
            ]);
            throw new Exception('微信退款回调签名验证失败');
        }

        $plain = @openssl_decrypt(
            $cipher,
            'aes-256-ecb',
            md5($apiKey),
            OPENSSL_RAW_DATA
        );
        if ($plain === false || $plain === '') {
            Logger::channel('refund')->warning('[WechatRefundNotifyParser] V2 req_info 解密失败');
            return null;
        }

        $inner = self::xmlToArray($plain);
        if (empty($inner)) {
            return null;
        }

        return self::normalize($inner);
    }

    /**
     * V3 回调由 `WxpayNotifyService` 做 RSA-SHA256 验签 + AES-256-GCM 解密。
     */
    public static function parseV3(): ?array
    {
        $wxPay = WxpayNotifyService::getInstance('v3');
        if (!$wxPay->validate()) {
            return null;
        }
        $result = $wxPay->notify();
        return is_array($result) ? self::normalize($result) : null;
    }

    /**
     * 验证 V2 回调外层签名（防止伪造回调攻击）
     *
     * 微信 V2 签名算法：
     * 1. 提取 sign 字段
     * 2. 剩余字段按 key 排序后拼接为 k1=v1&k2=v2&...&key=API_KEY
     * 3. MD5 后转大写
     *
     * @param array $data 外层 XML 解析后的数组（含 sign 字段）
     * @param string $apiKey 微信商户 API_KEY
     * @return bool 签名是否有效
     */
    private static function validateV2Signature(array $data, string $apiKey): bool
    {
        $receivedSign = $data['sign'] ?? '';
        if ($receivedSign === '') {
            return false;
        }

        $calculatedSign = self::getSign($data, $apiKey);

        return hash_equals($calculatedSign, $receivedSign);
    }

    private static function xmlToArray(string $xml): array
    {
        if (empty($xml)) {
            Logger::channel('payment')->warning('[WxpayBase] xmlToArray() 收到空 XML 字符串');
            return [];
        }
        if (PHP_VERSION_ID < 80000) {
            libxml_disable_entity_loader(true);
        }
        $previous = libxml_use_internal_errors(true);
        $element = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($element === false) {
            foreach ($errors as $error) {
                Logger::channel('payment')->error('[WxpayBase] XML 解析错误: ' . trim($error->message) . ' (行 ' . $error->line . ')');
            }
            return [];
        }
        $decoded = json_decode(json_encode($element), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string,mixed> $data */
    private static function getSign(array $data, string $apiKey): string
    {
        unset($data['sign']);
        ksort($data);
        $parts = [];
        foreach ($data as $name => $value) {
            if ($value !== '' && !is_array($value)) {
                $parts[] = $name . '=' . $value;
            }
        }
        return strtoupper(md5(implode('&', $parts) . '&key=' . $apiKey));
    }

    private static function normalize(array $data): array
    {
        $out = [];
        foreach (['refund_status', 'out_refund_no', 'out_trade_no', 'transaction_id', 'refund_id', 'success_time', 'refund_fee', 'settlement_refund_fee', 'total_fee'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $out[$key] = (string) $data[$key];
            }
        }
        return $out;
    }
}

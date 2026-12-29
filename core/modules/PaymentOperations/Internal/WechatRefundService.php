<?php
/**
 * WechatRefundService — 微信支付 V2 退款调用封装
 *
 * 由 2026-04-20 批次 B 从 `core/payment/weixinPay/refund.php` 的
 * `doWechatRefund()` 函数提升而来。职责与契约保持 100% 兼容：
 *
 *   WechatRefundService::refund(
 *       string $transactionId,
 *       string $refundNo,
 *       int    $totalFee,         // 分
 *       int    $refundFee,        // 分
 *       string $notifyUrl = ''
 *   ): array{success: bool, message: string, refund_id?: string}
 *
 * 依赖：
 *   · EnvConfig（WECHAT_APP_ID / MCHID / API_KEY / WECHAT_CERT_*）
 *   · 微信商户平台下发的 cert.pem + cert.key 文件
 *
 * 签名：V2 MD5（与原函数相同，未更改算法）
 * 端点：POST https://api.mch.weixin.qq.com/secapi/pay/refund
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../EnvConfig.php';
require_once __DIR__ . '/../../../ConfigLoader.php';
require_once __DIR__ . '/../../Logging/Logger.php';
require_once __DIR__ . '/../../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/WechatRefundResponseVerifier.php';

final class WechatRefundService
{
    /**
     * 发起微信 V2 退款请求。
     *
     * @return array{success: bool, message: string, refund_id?: string}
     */
    public static function refund(
        string $transactionId,
        string $refundNo,
        int    $totalFee,
        int    $refundFee,
        string $notifyUrl = ''
    ): array {
        $config = EnvConfig::all();
        if (empty($config)) {
            return [
                'success' => false,
                'message' => '配置文件不存在',
                'failure_type' => 'preflight_rejected',
            ];
        }

        $certPath = $config['WECHAT_CERT_PATH'] ?? '';
        $keyPath  = $config['WECHAT_CERT_KEY_PATH'] ?? '';
        if (!is_string($certPath) || !is_string($keyPath) || $certPath === '' || $keyPath === '' || !file_exists($certPath) || !file_exists($keyPath)) {
            return [
                'success' => false,
                'message' => '微信支付证书文件不存在',
                'failure_type' => 'preflight_rejected',
            ];
        }

        $apiKey = $config['API_KEY'] ?? '';
        if (empty($apiKey)) {
            Logger::channel('refund')->error('[WechatRefundService] API_KEY 未配置（V2退款必需）');
            return [
                'success' => false,
                'message' => '微信支付V2密钥未配置',
                'failure_type' => 'preflight_rejected',
            ];
        }

        $params = [
            'appid'          => $config['WECHAT_APP_ID'],
            'mch_id'         => $config['MCHID'],
            'nonce_str'      => bin2hex(random_bytes(8)),
            'transaction_id' => $transactionId,
            'out_refund_no'  => $refundNo,
            'total_fee'      => $totalFee,
            'refund_fee'     => $refundFee,
            'sign_type'      => 'MD5',
            'refund_desc'    => '管理员退款',
        ];

        if ($notifyUrl !== '') {
            $params['notify_url'] = $notifyUrl;
        }

        ksort($params);
        $signStr = '';
        foreach ($params as $k => $v) {
            if ($v !== '' && $v !== null) {
                $signStr .= "{$k}={$v}&";
            }
        }
        $params['sign'] = strtoupper(md5($signStr . "key={$apiKey}"));

        $xml = '<xml>';
        foreach ($params as $key => $val) {
            $xml .= "<{$key}><![CDATA[{$val}]]></{$key}>";
        }
        $xml .= '</xml>';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::refundUrl($config),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $xml,
            CURLOPT_TIMEOUT        => ConfigLoader::getTimeout('curl.wechat_refund_timeout', 15),
            CURLOPT_CONNECTTIMEOUT => ConfigLoader::getTimeout('curl.wechat_refund_connect', 10),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLCERTTYPE    => 'PEM',
            CURLOPT_SSLCERT        => $certPath,
            CURLOPT_SSLKEYTYPE     => 'PEM',
            CURLOPT_SSLKEY         => $keyPath,
        ]);

        $response = curl_exec($ch);
        $error    = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($error) {
            Logger::channel('refund')->error('[WechatRefundService] CURL 错误 - outRefundNo: ' . LogSanitizer::refundNo($refundNo) . ", error: {$error}");
            return ['success' => false, 'message' => "CURL错误: {$error}"];
        }
        if ($httpCode !== 200) {
            return ['success' => false, 'message' => "HTTP错误: {$httpCode}"];
        }

        return WechatRefundResponseVerifier::verify($response, [
            'appid' => (string) ($config['WECHAT_APP_ID'] ?? ''),
            'mch_id' => (string) ($config['MCHID'] ?? ''),
            'transaction_id' => $transactionId,
            'out_refund_no' => $refundNo,
            'total_fee' => $totalFee,
            'refund_fee' => $refundFee,
        ], $apiKey);
    }

    private static function refundUrl(array $config): string
    {
        $default = 'https://api.mch.weixin.qq.com/secapi/pay/refund';
        $url = (string) ($config['WECHAT_REFUND_URL'] ?? $default);
        if (preg_match('#^https://api\.mch\.weixin\.qq\.com/#', $url) !== 1) {
            Logger::channel('refund')->warning('[WechatRefundService] WECHAT_REFUND_URL 非法，已回退生产端点');
            return $default;
        }
        return $url;
    }
}

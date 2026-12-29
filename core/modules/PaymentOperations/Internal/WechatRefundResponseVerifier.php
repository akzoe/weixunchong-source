<?php
declare(strict_types=1);

require_once __DIR__ . '/WxpayBase.php';

final class WechatRefundResponseVerifier
{
    /**
     * @param array<string, mixed> $expected
     * @return array{success: bool, message: string, refund_id?: string}
     */
    public static function verify(string $xml, array $expected, string $apiKey): array
    {
        $result = WxpayBase::xmlToArray($xml);
        if (!$result) {
            return ['success' => false, 'message' => 'XML解析失败', 'failure_type' => 'unknown'];
        }

        if ((string) ($result['return_code'] ?? '') !== 'SUCCESS') {
            return [
                'success' => false,
                'message' => (string) ($result['return_msg'] ?? '微信退款返回失败'),
                'failure_type' => 'unknown',
            ];
        }

        if (!self::signatureMatches($result, $apiKey)) {
            return ['success' => false, 'message' => '微信退款响应签名验证失败', 'failure_type' => 'unknown'];
        }

        if ((string) ($result['result_code'] ?? '') !== 'SUCCESS') {
            $resultCode = (string) ($result['err_code'] ?? '');
            return [
                'success' => false,
                'message' => (string) ($result['err_code_des'] ?? ($resultCode !== '' ? $resultCode : '微信退款失败')),
                'failure_type' => $resultCode === 'REFUND_FEE_MISMATCH'
                    ? 'business_rejected'
                    : 'unknown',
                'provider_code' => $resultCode,
            ];
        }

        if (!self::contextMatches($result, $expected)) {
            return ['success' => false, 'message' => '微信退款响应上下文不匹配', 'failure_type' => 'unknown'];
        }

        return [
            'success' => true,
            'refund_id' => (string) ($result['refund_id'] ?? ''),
            'message' => '退款成功',
        ];
    }

    /** @param array<string, mixed> $result */
    private static function signatureMatches(array $result, string $apiKey): bool
    {
        $sign = (string) ($result['sign'] ?? '');
        if ($sign === '' || $apiKey === '') {
            return false;
        }

        $signed = $result;
        unset($signed['sign']);
        return hash_equals(WxpayBase::getSign($signed, $apiKey), $sign);
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $expected
     */
    private static function contextMatches(array $result, array $expected): bool
    {
        foreach (['appid', 'mch_id', 'transaction_id', 'out_refund_no'] as $field) {
            $expectedValue = trim((string) ($expected[$field] ?? ''));
            if ($expectedValue === '') {
                continue;
            }
            if (!isset($result[$field]) || !hash_equals($expectedValue, trim((string) $result[$field]))) {
                return false;
            }
        }

        foreach (['refund_fee', 'total_fee'] as $field) {
            if (!array_key_exists($field, $expected)) {
                continue;
            }
            if (!isset($result[$field]) || (int) $result[$field] !== (int) $expected[$field]) {
                return false;
            }
        }

        return true;
    }
}

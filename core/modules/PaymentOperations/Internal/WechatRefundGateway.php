<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../EnvConfig.php';
require_once __DIR__ . '/../RefundGateway.php';
require_once __DIR__ . '/WechatRefundService.php';
require_once __DIR__ . '/WxpayBase.php';
require_once __DIR__ . '/../../../ConfigLoader.php';

final class WechatRefundGateway implements RefundGateway
{
    /** @var callable|null */
    private $refundCaller;

    /** @param callable|null $refundCaller */
    public function __construct($refundCaller = null)
    {
        $this->refundCaller = $refundCaller;
    }

    public static function confirmedManagedRefundId(array $refund, ?callable $post = null): ?string
    {
        $key = (string) EnvConfig::get('API_KEY', '');
        $request = [
            'appid' => (string) EnvConfig::get('WECHAT_APP_ID', ''),
            'mch_id' => (string) EnvConfig::get('MCHID', ''),
            'out_refund_no' => (string) $refund['refund_no'],
            'nonce_str' => WxpayBase::createNonceStr(),
        ];
        if ($key === '' || in_array('', $request, true)) {
            return null;
        }
        $request['sign'] = WxpayBase::getSign($request, $key);
        $post = $post ?? [WxpayBase::class, 'curlPost'];
        $xml = $post('https://api.mch.weixin.qq.com/pay/refundquery', WxpayBase::arrayToXml($request));
        $reply = WxpayBase::xmlToArray($xml);
        if (!is_string($reply['sign'] ?? null) || !hash_equals(WxpayBase::getSign($reply, $key), $reply['sign'])) {
            return null;
        }
        $fen = (string) (int) round((float) $refund['refund_amount'] * 100);
        $expected = [
            'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
            'appid' => $request['appid'], 'mch_id' => $request['mch_id'],
            'out_trade_no' => $refund['out_trade_no'], 'transaction_id' => $refund['provider_transaction_id'],
            'total_fee' => $fen, 'refund_count' => '1', 'refund_status_0' => 'SUCCESS',
            'out_refund_no_0' => $request['out_refund_no'], 'refund_fee_0' => $fen,
        ];
        if (array_key_exists('settlement_refund_fee_0', $reply)) {
            $expected['settlement_refund_fee_0'] = $fen;
        }
        foreach ($expected as $field => $value) {
            if ($value === '' || ($reply[$field] ?? null) !== $value) {
                return null;
            }
        }
        $id = $reply['refund_id_0'] ?? null;
        $recorded = (string) ($refund['provider_refund_id'] ?? '');
        if (!is_string($id) || trim($id) === '' || ($recorded !== '' && !hash_equals($recorded, $id))) {
            return null;
        }
        return $id;
    }

    /** @return array<string, mixed> */
    public function refund(RefundIntent $intent): array
    {
        $voucher = $intent->voucher();
        $refundFen = (int) round($intent->refundAmount() * 100);
        $totalFen = (int) round(((float) ($voucher['price'] ?? 0)) * 100);

        if ($totalFen <= 0) {
            return $this->failure(
                $intent->name() === RefundIntent::REVIEW_APPROVE ? '原订单金额缺失，无法发起退款' : 'amount fen invalid',
                'preflight_rejected'
            );
        }
        if ($refundFen <= 0 || $refundFen > $totalFen) {
            return $this->failure(
                $intent->name() === RefundIntent::REVIEW_APPROVE ? '退款金额超过原订单金额' : 'amount fen invalid',
                'preflight_rejected'
            );
        }

        $transactionId = (string) ($voucher['wx_transaction_id'] ?? '');
        if ($transactionId === '') {
            return $this->failure(
                $intent->name() === RefundIntent::BATCH_REFUND ? '微信交易号缺失' : 'wx_transaction_id missing',
                'preflight_rejected'
            );
        }

        $notifyUrl = rtrim((string) EnvConfig::get('SITE_URL', 'https://www.weixunchong.com'), '/') . '/app/notify/wechat/refund';
        try {
            $caller = $this->refundCaller;
            $result = $caller !== null
                ? $caller($transactionId, $intent->refundNo(), $totalFen, $refundFen, $notifyUrl)
                : WechatRefundService::refund($transactionId, $intent->refundNo(), $totalFen, $refundFen, $notifyUrl);
        } catch (Throwable $e) {
            unset($e);
            return $this->failure('微信退款调用异常', 'exception');
        }

        return $this->normalize(is_array($result) ? $result : []);
    }

    /** @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function normalize(array $result): array
    {
        $success = !empty($result['success']);
        $message = (string) ($result['message'] ?? '');
        $failureType = $success
            ? 'none'
            : $this->failureType($result, $message);
        $normalized = [
            'success' => $success,
            'message' => $success
                ? ($message !== '' ? $message : '退款已提交，等待支付平台处理')
                : '微信退款失败',
            'provider' => 'wechat',
            'failure_type' => $failureType,
            'completion' => $success ? 'submitted' : 'none',
        ];

        foreach (['refund_id', 'provider_code', 'provider_sub_code'] as $field) {
            if (isset($result[$field])) {
                $normalized[$field] = (string) $result[$field];
            }
        }

        return $normalized;
    }

    /** @param array<string,mixed> $result */
    private function failureType(array $result, string $message): string
    {
        $failureType = (string) ($result['failure_type'] ?? 'unknown');
        if ($failureType === 'unknown' && preg_match('/(?:timeout|timed out|超时)/i', $message)) {
            return 'timeout';
        }

        return $failureType;
    }

    /** @return array<string,mixed> */
    private function failure(string $message, string $failureType = 'unknown'): array
    {
        return [
            'success' => false,
            'message' => $message,
            'provider' => 'wechat',
            'failure_type' => $failureType,
            'completion' => 'none',
        ];
    }
}

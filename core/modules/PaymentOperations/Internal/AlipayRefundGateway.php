<?php

declare(strict_types=1);

require_once __DIR__ . '/../RefundGateway.php';
require_once __DIR__ . '/AlipayService.php';

final class AlipayRefundGateway implements RefundGateway
{
    /** @var AlipayService */
    private $service;

    /** @param array<string,mixed> $configuration */
    public function __construct(?callable $transport = null, array $configuration = [])
    {
        $this->service = $transport === null
            ? new AlipayService()
            : new class($transport, $configuration) extends AlipayService {
                /** @var callable */
                private $controlledTransport;

                /** @var callable|null */
                private $controlledVerifier;

                /** @param callable $transport @param array<string,mixed> $configuration */
                public function __construct(callable $transport, array $configuration)
                {
                    $this->controlledTransport = $transport;
                    $verifier = $configuration['response_signature_verifier'] ?? null;
                    $this->controlledVerifier = is_callable($verifier) ? $verifier : null;
                    $this->config = ['ALIPAY_GATEWAY' => 'https://openapi.alipay.com/gateway.do'];
                    $this->appId = (string) ($configuration['app_id'] ?? 'controlled_app');
                    $this->rsaPrivateKey = 'controlled_private_key';
                    $this->alipayPublicKey = 'controlled_public_key';
                }

                protected function sign($data, $signType = 'RSA2')
                {
                    unset($data, $signType);
                    return 'controlled-request-signature';
                }

                protected function verifySign($data, $sign, $signType = 'RSA2')
                {
                    $verifier = $this->controlledVerifier;
                    return $verifier !== null
                        ? (bool) $verifier((string) $data, (string) $sign, (string) $signType)
                        : false;
                }

                protected function curlPost($url, $data)
                {
                    $transport = $this->controlledTransport;
                    return $transport((string) $url, (string) $data);
                }
            };
    }

    /** @return array<string, mixed> */
    public function refund(RefundIntent $intent): array
    {
        $voucher = $intent->voucher();
        $outTradeNo = (string) ($voucher['out_trade_no'] ?? '');
        if ($outTradeNo === '') {
            return $this->failure(
                $intent->name() === RefundIntent::BATCH_REFUND ? '支付宝交易号缺失' : 'out_trade_no missing',
                'preflight_rejected'
            );
        }

        try {
            $result = $this->service->doRefund(
                $outTradeNo,
                $intent->refundNo(),
                $intent->refundAmount(),
                $this->reason($intent)
            );
        } catch (Throwable $e) {
            unset($e);
            return $this->failure('支付宝退款调用异常', 'exception');
        }

        return $this->normalize($result);
    }

    private function reason(RefundIntent $intent): string
    {
        switch ($intent->name()) {
            case RefundIntent::REVIEW_APPROVE:
                return '用户申请退款';
            case RefundIntent::DIRECT_REFUND:
                return 'Admin manual refund';
            case RefundIntent::BATCH_REFUND:
                return '30天未使用自动退款';
            case RefundIntent::CRON_RETRY:
                return '退款补偿重试';
            default:
                return '退款';
        }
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
                ? ($message !== '' ? $message : '退款成功')
                : $this->safeFailureMessage($message),
            'provider' => 'alipay',
            'failure_type' => $failureType,
            'completion' => $success ? 'completed' : 'none',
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

    private function safeFailureMessage(string $message): string
    {
        $message = trim($message);
        if ($message === '' || preg_match('/(?:credential|private[_ -]?key|certificate|secret|token|api[_ -]?key|authorization|bearer|password|access[_ -]?key|\/|\\\\)/i', $message)) {
            return '支付宝退款失败';
        }

        return mb_substr($message, 0, 200);
    }

    /** @return array<string,mixed> */
    private function failure(string $message, string $failureType = 'unknown'): array
    {
        return [
            'success' => false,
            'message' => $message,
            'provider' => 'alipay',
            'failure_type' => $failureType,
            'completion' => 'none',
        ];
    }
}

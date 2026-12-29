<?php

require_once __DIR__ . '/PendingVoucherRepository.php';

/**
 * Persists a recoverable audit before a notification retry policy stops delivery.
 */
final class NotifyStopRetryAudit
{
    /** @param array<string,mixed> $postData */
    public function record(
        string $scope,
        string $gateway,
        Throwable $error,
        string $rawBody = '',
        array $postData = []
    ): void {
        $transactionId = $this->extractField('transaction_id', $rawBody, $postData)
            ?: $this->extractField('trade_no', $rawBody, $postData);
        $outTradeNo = $this->extractField('out_trade_no', $rawBody, $postData)
            ?: $this->extractField('out_biz_no', $rawBody, $postData)
            ?: $this->extractField('out_refund_no', $rawBody, $postData);
        if ($transactionId === '' && $outTradeNo === '' && $rawBody !== '') {
            $transactionId = 'notify_' . substr(hash('sha256', $scope . "\n" . $rawBody), 0, 57);
        }

        $context = [
            'transaction_id' => $transactionId,
            'out_trade_no' => $outTradeNo,
            'openid' => $this->extractField('openid', $rawBody, $postData),
            'amount' => (float) ($this->extractField('total_amount', $rawBody, $postData)
                ?: $this->extractField('total_fee', $rawBody, $postData)
                ?: $this->extractField('refund_fee', $rawBody, $postData)
                ?: 0),
            'callback_data' => $postData ?: $this->compactRawBody($rawBody),
        ];

        try {
            (new PendingVoucherRepository())->recordPaymentException(
                $context,
                $scope . '_stop_retry_circuit_open',
                $gateway . ' notify circuit-open ack: ' . $error->getMessage()
            );
        } catch (Throwable $auditError) {
            Logger::channel('payment')->emergency(
                '[NotifyStopRetryAudit] 熔断ACK审计落库失败: ' . $auditError->getMessage()
            );
            throw $auditError;
        }
    }

    /** @param array<string,mixed> $postData */
    private function extractField(string $field, string $rawBody, array $postData): string
    {
        if (isset($postData[$field]) && is_scalar($postData[$field])) {
            return trim((string) $postData[$field]);
        }
        if ($rawBody === '') {
            return '';
        }
        if (preg_match('/<' . preg_quote($field, '/') . '>\s*(?:<!\[CDATA\[)?([^<\]]+)/i', $rawBody, $matches)) {
            return trim($matches[1]);
        }

        $json = json_decode($rawBody, true);
        if (is_array($json) && isset($json[$field]) && is_scalar($json[$field])) {
            return trim((string) $json[$field]);
        }
        return '';
    }

    /** @return array<string,string> */
    private function compactRawBody(string $rawBody): array
    {
        if ($rawBody === '') {
            return [];
        }
        return [
            'raw_body_sha256' => hash('sha256', $rawBody),
            'raw_body_len' => (string) strlen($rawBody),
        ];
    }
}

<?php

require_once __DIR__ . '/PaymentIntentRepository.php';
require_once __DIR__ . '/PendingVoucherRepository.php';
require_once __DIR__ . '/../../Logging/Logger.php';
require_once __DIR__ . '/../../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/../../ProviderCircuit/CircuitBreaker.php';
require_once __DIR__ . '/../../RuntimeMetrics/MetricsCollector.php';

final class PaymentAmountGuard
{
    public static function acceptsCallback(array $payload, string $channel, ?float &$expectedAmount = null): bool
    {
        $expectedAmount = null;
        $outTradeNo = (string) ($payload['out_trade_no'] ?? '');
        if ($outTradeNo === '') {
            $message = 'payment callback out_trade_no missing';
            self::recordException($payload, $channel . '_amount_order_missing', $message, 'missing order');
            Logger::channel('payment')->error('[PaymentAmountGuard] ' . $message);
            return false;
        }

        try {
            // 金额校验不可用时禁止正常发券，改由补偿/人工复核路径处理。
            if (CircuitBreaker::isOpen('payment_amount_guard_db')) {
                $message = 'payment amount guard circuit open';
                self::recordException($payload, $channel . '_amount_guard_circuit_open', $message, 'circuit-open');
                MetricsCollector::recordCircuitBreakerTrip('payment_amount_guard_db');
                Logger::channel('payment')->critical('[PaymentAmountGuard] Circuit breaker OPEN - failing closed order={order_number} channel={channel}', [
                    'order_number' => LogSanitizer::orderNumber($outTradeNo),
                    'channel' => $channel,
                ]);
                return false;
            }

            // 签名验证后仍以服务端支付意图金额二次校验，形成纵深防御。
            $repo = new PaymentIntentRepository();
            $intent = $repo->findByOutTradeNo($outTradeNo);
            if (!$intent) {
                $message = 'payment intent missing for callback';
                (new PendingVoucherRepository())->recordPaymentException($payload, $channel . '_amount_intent_missing', $message);
                Logger::channel('payment')->error('[PaymentAmountGuard] ' . $message . ' order=' . LogSanitizer::orderNumber($outTradeNo));
                CircuitBreaker::recordSuccess('payment_amount_guard_db'); // DB 查询成功
                return false;
            }

            $intentChannel = (string) ($intent['channel'] ?? '');
            $isExpectedChannel = $channel === 'alipay'
                ? $intentChannel === 'alipay'
                : in_array($channel, ['wechat_pay', 'wxpay'], true)
                    && ($intentChannel === 'wechat_pay' || strpos($intentChannel, 'wechat_') === 0);
            if (!$isExpectedChannel) {
                $message = 'payment intent channel mismatch: expected=' . $intentChannel . ' actual=' . $channel;
                (new PendingVoucherRepository())->recordPaymentException($payload, $channel . '_channel_mismatch', $message);
                $repo->markMismatched($outTradeNo);
                Logger::channel('payment')->error('[PaymentAmountGuard] ' . $message . ' order=' . LogSanitizer::orderNumber($outTradeNo));
                CircuitBreaker::recordSuccess('payment_amount_guard_db');
                return false;
            }

            $expected = (float) ($intent['amount'] ?? 0);
            $actual = (float) ($payload['amount'] ?? 0);
            // 支付金额以分为最小单位；转为整数分既消除浮点表示误差，也禁止少付 1 分仍发券。
            if ((int) round($actual * 100) === (int) round($expected * 100)) {
                $repo->markStatus($outTradeNo, 'matched');
                $expectedAmount = $expected;
                CircuitBreaker::recordSuccess('payment_amount_guard_db'); // DB 查询成功
                return true;
            }

            $message = 'payment intent amount mismatch: expected=' . $expected . ' actual=' . $actual;
            (new PendingVoucherRepository())->recordPaymentException($payload, $channel . '_amount_mismatch', $message);
            $repo->markMismatched($outTradeNo);
            Logger::channel('payment')->error('[PaymentAmountGuard] ' . $message . ' order=' . LogSanitizer::orderNumber($outTradeNo));
            CircuitBreaker::recordSuccess('payment_amount_guard_db'); // DB 查询成功
            return false;
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure('payment_amount_guard_db'); // 记录 DB 故障
            $message = 'payment intent check failed: ' . $e->getMessage();
            self::recordException($payload, $channel . '_amount_guard_error', $message, 'exception');
            Logger::channel('payment')->error('[PaymentAmountGuard] ' . $message . ' order=' . LogSanitizer::orderNumber($outTradeNo));
            return false;
        }
    }

    /**
     * 记录支付异常审计；落库失败仅降级日志、不向上抛（不影响 fail-closed 决策）。
     * 注：intent_missing / amount_mismatch 两处审计落库刻意保持裸调用，由 acceptsCallback
     * 外层 try/catch 兜底——它们的 DB 故障须触发熔断 recordFailure，不能在此被吞掉。
     */
    private static function recordException(array $payload, string $reason, string $message, string $auditFailLabel): void
    {
        try {
            (new PendingVoucherRepository())->recordPaymentException($payload, $reason, $message);
        } catch (Throwable $recordError) {
            Logger::channel('payment')->error('[PaymentAmountGuard] ' . $auditFailLabel . ' audit failed: ' . $recordError->getMessage());
        }
    }
}

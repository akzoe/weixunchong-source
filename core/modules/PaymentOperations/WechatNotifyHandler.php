<?php
/**
 * WechatNotifyHandler —— 微信支付异步回调处理器（类化）
 *
 * 原支付回调闭包逻辑类化版本，供支付控制器直接调用。
 * 行为与原闭包完全一致（包括 RP 前缀分流、attach 解析、补偿队列入队、ob_start 输出兼容）。
 */

declare(strict_types=1);

require_once __DIR__ . '/Internal/WxpayNotifyService.php';
require_once __DIR__ . '/ManagedPaymentConfirmation.php';
require_once __DIR__ . '/WechatNotifyRequest.php';
require_once __DIR__ . '/PaymentMetadataCodec.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/../RuntimeMetrics/MetricsCollector.php';
require_once __DIR__ . '/Internal/PaymentAmountGuard.php';
require_once __DIR__ . '/Internal/NotifyStopRetryAudit.php';

class WechatNotifyHandler
{
    /** 永久性错误（不入补偿队列） */
    private const PERMANENT_ERRORS = ['金额无效', '参数缺失', '参数错误'];

    /**
     * 处理微信回调，返回应写入响应体的字符串（兼容原 handleWechatNotify 返回语义）。
     */
    public static function handle(): string
    {
        $start = microtime(true);
        $metricSuccess = false;

        try {
            $wxPay = WxpayNotifyService::getInstance(WechatNotifyRequest::version());

            if (!$wxPay->validate()) {
                return self::failResponse($wxPay, '签名错误');
            }

            if ($wxPay->isReplay()) {
                Logger::channel('payment')->info('[WechatNotifyHandler] V3 replay callback accepted without business replay');
                $metricSuccess = true;
                return self::successResponse($wxPay);
            }

            $result = $wxPay->notify();
            if ($result === false) {
                return self::failResponse($wxPay, '参数错误');
            }

            if (!self::isPaymentSuccess($result)) {
                // 非成功状态直接返回兼容微信的 success 响应，避免重试
                $wxPay->markV3ReplayProcessed();
                $metricSuccess = true;
                return self::successResponse($wxPay);
            }

            $payload = self::buildVoucherPayload($result);
            // 金额意图缺失/不匹配：返回 fail 触发微信重试；补偿由 wx_pending_vouchers + queue:process 闭环。
            // 与 isReplay() 分支区分：已处理回调仍 success，避免重试风暴。
            $intentAmount = null;
            if (!PaymentAmountGuard::acceptsCallback($payload, 'wechat_pay', $intentAmount)) {
                return self::failResponse($wxPay, '金额校验失败');
            }
            $payload['amount'] = $intentAmount;
            $payload['callback_data']['amount'] = $intentAmount;

            try {
                if (ManagedPaymentConfirmation::confirm($payload)) {
                    $wxPay->markV3ReplayProcessed();
                    $metricSuccess = true;
                    return self::successResponse($wxPay);
                }
            } catch (Throwable $e) {
                Logger::channel('payment')->error(
                    '[WechatNotifyHandler] pet material delivery confirmation failed; requesting retry: '
                    . $e->getMessage()
                    . ', order: ' . LogSanitizer::orderNumber((string) $payload['out_trade_no'])
                );
                return self::failResponse($wxPay, '交付确认失败');
            }

            $res = VoucherService::createVoucher(
                $payload['openid'],
                $payload['amount'],
                $payload['transaction_id'],
                'wechat_pay',
                $payload['out_trade_no'],
                null,
                $payload['user_phone'],
                $payload['options']
            );

            if (!$res['success']) {
                self::handleCreateFailure($res, $payload);
            }

            $wxPay->markV3ReplayProcessed();
            $metricSuccess = true;
            return self::successResponse($wxPay);
        } finally {
            self::recordNotifyMetrics('wechat_notify', $start, $metricSuccess);
        }
    }

    public static function recordStopRetryAudit(
        string $scope,
        Throwable $error,
        string $rawBody
    ): void {
        (new NotifyStopRetryAudit())->record($scope, 'wechat', $error, $rawBody);
    }

    private static function isPaymentSuccess(array $result): bool
    {
        if (isset($result['trade_state'])) {
            return (string) $result['trade_state'] === 'SUCCESS';
        }
        return (string) ($result['return_code'] ?? '') === 'SUCCESS'
            && (string) ($result['result_code'] ?? '') === 'SUCCESS';
    }

    private static function buildVoucherPayload(array $result): array
    {
        $attach = (string) ($result['attach'] ?? '');
        // ── 卡券购买：attach 解析（兼容新旧格式）──────────────
        $attachData = PaymentMetadataCodec::decode($attach);
        $amountTotal = (int) ($result['amount']['total'] ?? ($result['total_fee'] ?? 0));
        $openid = (string) ($result['payer']['openid'] ?? ($result['openid'] ?? ''));

        return [
            'openid' => $openid,
            'amount' => $amountTotal / 100,
            'transaction_id' => (string) ($result['transaction_id'] ?? ''),
            'out_trade_no' => (string) ($result['out_trade_no'] ?? ''),
            'user_phone' => $attachData['phone'],
            'options' => [
                'auto_use' => $attachData['auto_use'],
                'species' => $attachData['species'],
                'draft_id' => $attachData['draft_id'],
            ],
            'callback_data' => [
                'transaction_id' => (string) ($result['transaction_id'] ?? ''),
                'out_trade_no'   => (string) ($result['out_trade_no'] ?? ''),
                'openid'         => $openid,
                'amount'         => $amountTotal / 100,
                'amount_total'   => $amountTotal,
                'trade_state'    => $result['trade_state'] ?? ($result['result_code'] ?? ''),
                'attach'         => (string) ($result['attach'] ?? ''),
                'attach_data'    => [
                    'phone' => $attachData['phone'],
                    'auto_use' => $attachData['auto_use'],
                    'species' => $attachData['species'],
                    'draft_id' => $attachData['draft_id'],
                ],
            ],
        ];
    }

    /**
     * 处理创建卡券失败：永久错误直接吞掉，临时错误入补偿队列。
     */
    private static function handleCreateFailure(array $res, array $ctx): void
    {
        $msg = (string) ($res['msg'] ?? '');

        foreach (self::PERMANENT_ERRORS as $pe) {
            if (strpos($msg, $pe) !== false) {
                (new PendingVoucherRepository())->recordPaymentException($ctx, 'wechat_pay_permanent_error', $msg);
                Logger::channel('payment')->error('[WechatNotifyHandler] PERMANENT ERROR dead-lettered: ' . $msg . ' txn=' . LogSanitizer::transactionId((string) $ctx['transaction_id']));
                return;
            }
        }

        Logger::channel('payment')->critical("[WechatNotifyHandler] Voucher creation failed, queuing for retry: {$msg}");

        try {
            (new PendingVoucherRepository())->enqueueRetry($ctx, 'wechat_pay', $msg);
            Logger::channel('payment')->info('[WechatNotifyHandler] Queued for retry: transaction_id=' . LogSanitizer::transactionId((string) $ctx['transaction_id']));
        } catch (Exception $e) {
            // 补偿队列入队失败：由调用方（PaymentController）捕获并决定是否让微信重试
            Logger::channel('payment')->emergency('[WechatNotifyHandler] Failed to queue: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 调用 WxpayNotifyService::success() 并捕获输出（原 notify-voucher.php 的 ob_start 行为）。
     */
    private static function successResponse($wxPay): string
    {
        ob_start();
        $wxPay->success();
        return (string) ob_get_clean();
    }

    private static function failResponse($wxPay, string $message): string
    {
        ob_start();
        $wxPay->fail($message);
        return (string) ob_get_clean();
    }

    private static function recordNotifyMetrics(string $service, float $start, bool $success): void
    {
        MetricsCollector::recordPaymentLatency($service, (microtime(true) - $start) * 1000);
        MetricsCollector::recordPaymentSuccess($service, $success);
    }
}

<?php
/**
 * AlipayNotifyHandler —— 支付宝异步回调处理器（类化）
 *
 * 原支付回调闭包逻辑类化版本。
 * 行为与原闭包完全一致（RP 前缀分流、passback_params 解析、补偿队列入队）。
 */

declare(strict_types=1);

require_once __DIR__ . '/Internal/AlipayService.php';
require_once __DIR__ . '/PaymentMetadataCodec.php';
require_once __DIR__ . '/ManagedPaymentConfirmation.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../RuntimeMetrics/MetricsCollector.php';
require_once __DIR__ . '/Internal/PaymentAmountGuard.php';
require_once __DIR__ . '/Internal/NotifyStopRetryAudit.php';

class AlipayNotifyHandler
{
    private const PERMANENT_ERRORS = ['金额无效', '参数缺失', '参数错误'];
    private const REPRINT_AMOUNT_OK = 'ok';
    private const REPRINT_AMOUNT_MISMATCH = 'mismatch';
    private const REPRINT_AMOUNT_REVIEW = 'review';

    /**
     * @return string 'success' | 'fail'（支付宝回调约定）
     */
    public static function handle(array $params): string
    {
        $start = microtime(true);
        $metricSuccess = false;

        try {
            if (!(new AlipayService())->verifyNotify($params)) {
                return 'fail';
            }

            if (!self::validateTimestamp($params)) {
                return 'fail';
            }

            $status = (string) ($params['trade_status'] ?? '');
            if ($status !== 'TRADE_SUCCESS' && $status !== 'TRADE_FINISHED') {
                $metricSuccess = true;
                return 'success';
            }

            $payload = self::buildVoucherPayload($params);
            // 首个回调尚无 wx_voucher：PaymentIntent 是发券前金额 SSOT；重复回调再以 wx_voucher 二次校验。
            $intentAmount = null;
            if (!PaymentAmountGuard::acceptsCallback($payload, 'alipay', $intentAmount)) {
                return 'fail';
            }
            $payload['amount'] = $intentAmount;
            $payload['callback_data']['amount'] = $intentAmount;

            try {
                if (ManagedPaymentConfirmation::confirm($payload)) {
                    $metricSuccess = true;
                    return 'success';
                }
            } catch (Throwable $e) {
                Logger::channel('payment')->error(
                    '[AlipayNotifyHandler] pet material delivery confirmation failed; requesting retry: '
                    . $e->getMessage()
                    . ', order: ' . LogSanitizer::orderNumber((string) $payload['out_trade_no'])
                );
                return 'fail';
            }

            $res = VoucherService::createVoucher(
                $payload['openid'],
                $payload['amount'],
                $payload['transaction_id'],
                'alipay',
                $payload['out_trade_no'],
                null,
                $payload['user_phone'],
                $payload['options']
            );
            if ($res['success']) {
                $reprintAmountResult = self::reprintAmountCheck($res, $payload);
                if ($reprintAmountResult === self::REPRINT_AMOUNT_MISMATCH) {
                    return 'fail';
                }
                if ($reprintAmountResult !== self::REPRINT_AMOUNT_OK) {
                    return 'fail';
                }

                $metricSuccess = true;
                return 'success';
            }

            $result = self::handleCreateFailure($res, $payload);
            $metricSuccess = $result === 'success';
            return $result;
        } finally {
            self::recordNotifyMetrics('alipay_notify', $start, $metricSuccess);
        }
    }

    public static function verifyRefundNotify(array $params): bool
    {
        if (!(new AlipayService())->verifyNotify($params)) {
            return false;
        }

        return self::validateTimestamp($params);
    }

    /** @param array<string,mixed> $postData */
    public static function recordStopRetryAudit(
        string $scope,
        Throwable $error,
        array $postData
    ): void {
        (new NotifyStopRetryAudit())->record($scope, 'alipay', $error, '', $postData);
    }

    private static function validateTimestamp(array $params): bool
    {
        $timestamp = (string) ($params['timestamp'] ?? $params['notify_time'] ?? $params['gmt_create'] ?? '');

        if ($timestamp === '') {
            Logger::channel('payment')->error('[AlipayNotifyHandler] 回调缺少时间戳字段，拒绝（防重放）');
            return false;
        }

        $notifyTime = strtotime($timestamp);
        if ($notifyTime === false) {
            Logger::channel('payment')->error('[AlipayNotifyHandler] 时间戳格式无法解析，拒绝: ' . $timestamp);
            return false;
        }

        $age = time() - $notifyTime;
        if ($age < -300) {
            Logger::channel('payment')->error(
                '[AlipayNotifyHandler] 回调时间戳超出未来5分钟窗口 - 时间差: ' . abs($age) . 's, 时间戳: ' . $timestamp
            );
            return false;
        }
        if ($age > 86400) {
            Logger::channel('payment')->error(
                '[AlipayNotifyHandler] 回调时间戳超出24小时窗口 - 时间差: ' . $age . 's, 时间戳: ' . $timestamp
            );
            return false;
        }

        return true;
    }

    private static function buildVoucherPayload(array $params): array
    {
        $passback = (string) ($params['passback_params'] ?? '');
        // ── 卡券购买：passback_params 解析 ───────────────────
        $attachData = PaymentMetadataCodec::decode(urldecode($passback));

        return [
            // 支付宝用户没有微信 openid；user_openid 留空（NULL），通过 payment_channel='alipay'
            // + user_phone 关联用户。后续微信内绑定手机号时把 phone_bound_openid 写入。
            'openid' => '',
            'amount' => (float) ($params['total_amount'] ?? 0),
            'transaction_id' => (string) ($params['trade_no'] ?? ''),
            'out_trade_no' => (string) ($params['out_trade_no'] ?? ''),
            'user_phone' => $attachData['phone'],
            'options' => [
                'auto_use' => $attachData['auto_use'],
                'species' => $attachData['species'],
                'draft_id' => $attachData['draft_id'],
            ],
            'callback_data' => array_merge($params, ['attach_data' => $attachData]),
        ];
    }

    private static function reprintAmountCheck(array $res, array $payload): string
    {
        if (empty($res['is_reprint'])) {
            return self::REPRINT_AMOUNT_OK;
        }

        // BLOCKED-2 修复：voucher_code 为空的防御性检查
        $voucherCode = (string) ($res['voucher_code'] ?? '');
        if ($voucherCode === '') {
            $message = 'alipay reprint amount guard failed: missing voucher_code on idempotent replay';
            Logger::channel('payment')->error(
                '[AlipayNotifyHandler] 幂等场景但 voucher_code 为空，拒绝并请求重试'
                . ', order: ' . LogSanitizer::orderNumber((string) ($payload['out_trade_no'] ?? ''))
            );
            try {
                (new PendingVoucherRepository())->recordPaymentException(
                    $payload,
                    'alipay_reprint_missing_voucher_code',
                    $message
                );
            } catch (Throwable $recordError) {
                Logger::channel('payment')->error(
                    '[AlipayNotifyHandler] 幂等缺券码异常持久化失败: ' . $recordError->getMessage()
                );
            }

            return self::REPRINT_AMOUNT_MISMATCH;
        }

        $callbackAmount = (float) ($payload['amount'] ?? 0);

        // BLOCKED-3 修复：数据库查询异常处理
        try {
            $db = Database::getInstance();
            $existing = $db->getRow(
                'SELECT price FROM wx_voucher WHERE voucher_code = ?',
                [$voucherCode]
            );
        } catch (Exception $e) {
            $message = 'alipay reprint amount guard failed: ' . $e->getMessage();
            Logger::channel('payment')->error(
                '[AlipayNotifyHandler] 金额校验查询失败: ' . $e->getMessage()
                . ', order: ' . LogSanitizer::orderNumber((string) ($payload['out_trade_no'] ?? ''))
            );
            try {
                (new PendingVoucherRepository())->recordPaymentException($payload, 'alipay_reprint_amount_guard_error', $message);
            } catch (Throwable $recordError) {
                Logger::channel('payment')->error('[AlipayNotifyHandler] 金额校验异常持久化失败: ' . $recordError->getMessage());
            }
            return self::REPRINT_AMOUNT_REVIEW;
        }

        if (!$existing) {
            return self::REPRINT_AMOUNT_OK;
        }

        $dbAmount = (float) $existing['price'];
        if ((int) round($callbackAmount * 100) !== (int) round($dbAmount * 100)) {
            $message = 'alipay reprint amount mismatch: callback=' . $callbackAmount . ' db=' . $dbAmount;
            Logger::channel('payment')->error(
                '[AlipayNotifyHandler] 金额不一致 - 回调: ' . $callbackAmount
                . ', DB: ' . $dbAmount
                . ', order: ' . LogSanitizer::orderNumber((string) ($payload['out_trade_no'] ?? ''))
            );
            try {
                (new PendingVoucherRepository())->recordPaymentException($payload, 'alipay_amount_mismatch', $message);
            } catch (Throwable $e) {
                Logger::channel('payment')->error('[AlipayNotifyHandler] 金额异常持久化失败: ' . $e->getMessage());
            }
            return self::REPRINT_AMOUNT_MISMATCH;
        }

        return self::REPRINT_AMOUNT_OK;
    }

    private static function handleCreateFailure(array $res, array $payload): string
    {
        Logger::channel('payment')->error('[AlipayNotifyHandler] Error: ' . ($res['msg'] ?? ''));
        $msg = (string) ($res['msg'] ?? '');
        $transId = (string) ($payload['transaction_id'] ?? '');

        foreach (self::PERMANENT_ERRORS as $pe) {
            if (strpos($msg, $pe) !== false) {
                try {
                    (new PendingVoucherRepository())->recordPaymentException($payload, 'alipay_permanent_error', $msg);
                } catch (Throwable $e) {
                    Logger::channel('payment')->error('[AlipayNotifyHandler] PERMANENT ERROR dead-letter failed: ' . $e->getMessage());
                    return 'fail';
                }
                Logger::channel('payment')->error('[AlipayNotifyHandler] PERMANENT ERROR dead-lettered: ' . $msg . ' txn=' . LogSanitizer::transactionId($transId));
                return 'success';
            }
        }

        try {
            // pending_vouchers.openid 仍存原始 openid（这里是空字符串），与 wx_voucher 一致
            (new PendingVoucherRepository())->enqueueRetry(
                [
                    'transaction_id' => $transId,
                    'out_trade_no'   => (string) ($payload['out_trade_no'] ?? ''),
                    'openid'         => (string) ($payload['openid'] ?? ''),
                    'amount'         => (float) ($payload['amount'] ?? 0),
                    'callback_data'  => $payload['callback_data'] ?? [],
                ],
                'alipay',
                $msg
            );
            Logger::channel('payment')->info('[AlipayNotifyHandler] Added to pending_vouchers queue');
            return 'success';
        } catch (Exception $e) {
            Logger::channel('payment')->error('[AlipayNotifyHandler] Failed to add to pending queue: ' . $e->getMessage());
            return 'fail';
        }
    }

    private static function recordNotifyMetrics(string $service, float $start, bool $success): void
    {
        MetricsCollector::recordPaymentLatency($service, (microtime(true) - $start) * 1000);
        MetricsCollector::recordPaymentSuccess($service, $success);
    }
}

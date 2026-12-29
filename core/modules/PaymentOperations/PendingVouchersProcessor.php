<?php
/**
 * 补偿队列处理器 — 处理支付回调失败的待发卡券
 * 
 * 从 wx_pending_vouchers 表中读取 status='pending' 的记录，
 * 调用 VoucherService::createVoucher() 补发，支持指数退避重试。
 */

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/PaymentMetadataCodec.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';

class PendingVouchersProcessor
{
    private const MAX_RETRIES = 5;

    /**
     * 处理待发卡券队列
     * @param int $batchSize 每批处理数量
     * @return array ['processed', 'success', 'failed', 'exhausted']
     */
    public static function run(int $batchSize = 50): array
    {
        // 进程级互斥锁，防止 crontab CLI 并发执行（QXS F-2）
        $lockDir = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3)) . '/tmp';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }
        $lockFp = @fopen($lockDir . '/pending_vouchers_processor.lock', 'c');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp) { fclose($lockFp); }
            return ['processed' => 0, 'success' => 0, 'failed' => 0, 'exhausted' => 0, 'skipped' => 'another instance running'];
        }

        try {
            $db = Database::getInstance();
            $stats = ['processed' => 0, 'success' => 0, 'failed' => 0, 'exhausted' => 0];

            // Strict read: a prepare/execute failure must not look like an empty queue.
            $rows = $db->getAllStrict(
                "SELECT id, openid, amount, transaction_id, source, out_trade_no, retry_count, callback_data FROM wx_pending_vouchers WHERE status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= NOW()) ORDER BY created_at ASC LIMIT ?",
                [$batchSize]
            );

            foreach ($rows as $row) {
                $stats['processed']++;
                self::processOne($db, $row, $stats);
            }

            return $stats;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    private static function processOne(Database $db, array $row, array &$stats): void
    {
        $txnDisplay = LogSanitizer::transactionId((string) ($row['transaction_id'] ?? ''));
        $replayContext = self::extractReplayContext($row);

        $result = VoucherService::createVoucher(
            $row['openid'] ?? '',
            floatval($row['amount'] ?? 0),
            $row['transaction_id'] ?? '',
            $row['source'] ?? 'wechat_pay',
            $row['out_trade_no'] ?? '',
            '0.0.0.0',
            $replayContext['user_phone'],
            $replayContext['options']
        );

        if (!empty($result['success']) || !empty($result['is_reprint'])) {
            $db->update('wx_pending_vouchers', [
                'status' => 'processed',
                'processed_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$row['id']]);
            $stats['success']++;
            Logger::channel('voucher')->info("[PendingVouchers] 补发成功: txn={$txnDisplay}");
            return;
        }

        $retryCount = ((int) ($row['retry_count'] ?? 0)) + 1;

        if ($retryCount >= self::MAX_RETRIES) {
            $db->update('wx_pending_vouchers', [
                'status' => 'failed',
                'retry_count' => $retryCount,
                'last_error' => mb_substr($result['msg'] ?? 'unknown', 0, 512),
            ], 'id = ?', [$row['id']]);
            $stats['exhausted']++;
            Logger::channel('voucher')->error("[PendingVouchers] 重试耗尽: txn={$txnDisplay}, retries={$retryCount}");
            return;
        }

        // 指数退避 + 抖动（#T.04.1 反馈增益 + #T.09.1 随机输入）
        // 抖动范围：±20%，避免并发重试惊群效应
        $backoffTable = ConfigLoader::getTimeout('voucher.retry_backoff', [60, 300, 900, 3600, 86400]);
        $baseBackoff = $backoffTable[$retryCount - 1] ?? 86400;
        $backoff = self::withJitter((int) $baseBackoff);
        $nextRetry = date('Y-m-d H:i:s', time() + $backoff);
        $db->update('wx_pending_vouchers', [
            'retry_count' => $retryCount,
            'next_retry_at' => $nextRetry,
            'last_error' => mb_substr($result['msg'] ?? 'unknown', 0, 512),
        ], 'id = ?', [$row['id']]);
        $stats['failed']++;
        Logger::channel('voucher')->warning("[PendingVouchers] 将在 {$nextRetry} 重试: txn={$txnDisplay}, attempt={$retryCount}");
    }

    private static function extractReplayContext(array $row): array
    {
        $context = ['user_phone' => '', 'options' => []];
        $callbackData = json_decode((string) ($row['callback_data'] ?? ''), true);
        if (!is_array($callbackData)) {
            return $context;
        }

        $attachData = null;
        if (isset($callbackData['attach_data']) && is_array($callbackData['attach_data'])) {
            $attachData = $callbackData['attach_data'];
        } elseif (isset($callbackData['passback_params']) && is_string($callbackData['passback_params'])) {
            $attachData = PaymentMetadataCodec::decode(urldecode($callbackData['passback_params']));
        } elseif (isset($callbackData['attach']) && is_string($callbackData['attach'])) {
            $attachData = PaymentMetadataCodec::decode($callbackData['attach']);
        } elseif (
            isset($callbackData['user_phone'])
            || isset($callbackData['phone'])
            || isset($callbackData['auto_use'])
            || isset($callbackData['species'])
            || isset($callbackData['draft_id'])
        ) {
            $attachData = [
                'phone' => (string) ($callbackData['user_phone'] ?? ($callbackData['phone'] ?? '')),
                'auto_use' => !empty($callbackData['auto_use']) ? 1 : 0,
                'species' => (string) ($callbackData['species'] ?? ''),
                'draft_id' => !empty($callbackData['draft_id']) ? (int) $callbackData['draft_id'] : null,
            ];
        }

        if (!is_array($attachData)) {
            return $context;
        }

        $context['user_phone'] = (string) ($attachData['phone'] ?? '');
        $context['options'] = [
            'auto_use' => !empty($attachData['auto_use']) ? 1 : 0,
            'species' => (string) ($attachData['species'] ?? ''),
            'draft_id' => !empty($attachData['draft_id']) ? (int) $attachData['draft_id'] : null,
        ];

        return $context;
    }

    private static function withJitter(int $baseBackoff): int
    {
        $baseBackoff = max(1, $baseBackoff);
        $jitter = (int) round($baseBackoff * random_int(-20, 20) / 100);
        return max(1, $baseBackoff + $jitter);
    }
}

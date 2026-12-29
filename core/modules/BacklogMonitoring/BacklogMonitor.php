<?php
/**
 * 积压监控器 — 检查三类业务队列是否异常积压并写告警日志
 *
 * 来源：原 tasks/monitor_backlog.php 顶层脚本抽取，供 CLI cron 复用。
 */

require_once dirname(__DIR__, 2) . '/Database.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/../AlertFiltering/AlertFilter.php';
require_once __DIR__ . '/../RuntimeHealth/RuntimeHealthSnapshot.php';
require_once __DIR__ . '/AlertWebhook.php';

class BacklogMonitor
{
    public const PENDING_VOUCHER_THRESHOLD_MIN     = 30;

    /**
     * @return array{issues: array<int,array>, timestamp: string}
     */
    public static function run(?RuntimeHealthSnapshot $snapshot = null, ?Database $db = null): array
    {
        $db = $db ?? Database::getInstance();
        $issues = [];
        $snapshot = $snapshot ?? RuntimeHealthSnapshot::captureDefault();
        self::appendManagedDeliveryIssues($issues, $snapshot->managedDeliveryOperations());

        // 支付补偿队列积压
        try {
            $rows = $db->getAll(
                "SELECT transaction_id, out_trade_no, retry_count, last_error, created_at,
                        TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age_min
                 FROM wx_pending_vouchers
                 WHERE status = 'pending'
                   AND created_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)
                 ORDER BY created_at ASC
                 LIMIT 50",
                [self::PENDING_VOUCHER_THRESHOLD_MIN]
            );
            if ($rows) {
                $issues[] = [
                    'type'      => 'pending_vouchers_overdue',
                    'count'     => count($rows),
                    'threshold' => self::PENDING_VOUCHER_THRESHOLD_MIN . 'm',
                    'samples'   => array_slice($rows, 0, 5),
                ];
            }
        } catch (\Throwable $e) {
            $issues[] = ['type' => 'pending_vouchers_overdue', 'error' => $e->getMessage()];
        }

        // 重试耗尽（failed）的卡券 — 死信告警（QXS F-1）
        try {
            $failedRows = $db->getAll(
                "SELECT transaction_id, out_trade_no, retry_count, last_error, created_at
                 FROM wx_pending_vouchers
                 WHERE status = 'failed'
                 ORDER BY created_at DESC
                 LIMIT 50"
            );
            if ($failedRows) {
                $issues[] = [
                    'type'      => 'pending_vouchers_failed',
                    'count'     => count($failedRows),
                    'threshold' => 'retry_exhausted',
                    'samples'   => array_slice($failedRows, 0, 5),
                ];
            }
        } catch (\Throwable $e) {
            $issues[] = ['type' => 'pending_vouchers_failed', 'error' => $e->getMessage()];
        }

        // 告警分发
        $timestamp = date('Y-m-d H:i:s');
        $alertIssues = [];
        foreach ($issues as $issue) {
            $safeIssue = self::sanitizeIssueForLog($issue);
            $summary = sprintf(
                '[%s] [ALERT] %s count=%s threshold=%s%s',
                $timestamp,
                $safeIssue['type'],
                $safeIssue['count'] ?? '-',
                $safeIssue['threshold'] ?? '-',
                isset($safeIssue['error']) ? " error={$safeIssue['error']}" : ''
            );
            Logger::channel('default')->warning('[monitor_backlog] ' . $summary);
            Logger::channel('default')->warning('[monitor_backlog][detail] ' . json_encode($safeIssue, JSON_UNESCAPED_UNICODE));
            if (AlertFilter::shouldAlert('backlog_' . (string) ($issue['type'] ?? 'unknown'), true)) {
                $alertIssues[] = $safeIssue;
            }
        }

        // Webhook 通知（2026-04-24）：仅在有 issues 时触发；未配置 URL 时 AlertWebhook::send 自身会静默
        if ($alertIssues) {
            AlertWebhook::send(self::formatAlertText($alertIssues, $timestamp));
        }

        return ['issues' => $issues, 'timestamp' => $timestamp];
    }

    /**
     * @param array<int,array<string,mixed>> $issues
     */
    private static function appendManagedDeliveryIssues(array &$issues, RuntimeHealthFact $fact): void
    {
        if (!$fact->isAvailable() || !is_array($fact->value())) {
            $issues[] = [
                'type' => 'managed_delivery_health_unavailable',
                'error' => RuntimeHealthFact::UNAVAILABLE_MESSAGE,
            ];
            return;
        }
        $labels = [
            'generation_failed' => 'managed_delivery_generation_failed',
            'stale_jobs' => 'managed_delivery_stale_jobs',
            'escalations_pending' => 'managed_delivery_escalations_pending',
            'reminders_attention' => 'managed_delivery_reminders_attention',
            'purges_attention' => 'managed_delivery_purges_attention',
            'managed_refund_pending' => 'managed_refund_pending',
            'managed_refunds_attention' => 'managed_refunds_attention',
            'payments_attention' => 'payments_attention',
        ];
        foreach ($labels as $key => $type) {
            $count = (int) ($fact->value()[$key] ?? 0);
            if ($count > 0) {
                $issues[] = [
                    'type' => $type,
                    'count' => $count,
                    'threshold' => 'runtime_health',
                ];
            }
        }
    }

    /**
     * 构造人类可读的告警文本（webhook 使用）。public static 便于单测。
     *
     * @param array<int,array<string,mixed>> $issues
     */
    public static function formatAlertText(array $issues, string $timestamp): string
    {
        $lines = ["[微寻宠] 积压告警 @ {$timestamp}"];
        foreach ($issues as $issue) {
            $type      = (string) ($issue['type'] ?? 'unknown');
            $count     = (string) ($issue['count'] ?? '-');
            $threshold = (string) ($issue['threshold'] ?? '-');
            $lines[] = "  - {$type}: {$count} 条超 {$threshold}";
            if (!empty($issue['error'])) {
                $lines[] = "    错误：{$issue['error']}";
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string,mixed> $issue
     * @return array<string,mixed>
     */
    public static function sanitizeIssueForLog(array $issue): array
    {
        $safe = $issue;
        if (isset($safe['error'])) {
            $safe['error'] = self::sanitizeErrorText((string) $safe['error']);
        }
        if (!empty($safe['samples']) && is_array($safe['samples'])) {
            $safe['samples'] = array_map([self::class, 'sanitizeSampleForLog'], $safe['samples']);
        }
        return $safe;
    }

    /**
     * @param mixed $sample
     * @return mixed
     */
    private static function sanitizeSampleForLog($sample)
    {
        if (!is_array($sample)) {
            return $sample;
        }

        $fieldTypes = [
            'transaction_id' => 'transaction',
            'out_trade_no' => 'order',
            'refund_no' => 'refund',
            'order_number' => 'order',
            'voucher_code' => 'voucher',
            'user_phone' => 'phone',
            'phone' => 'phone',
            'openid' => 'openid',
            'user_openid' => 'openid',
        ];
        foreach ($fieldTypes as $field => $type) {
            if (isset($sample[$field])) {
                $sample[$field] = LogSanitizer::mask((string) $sample[$field], $type);
            }
        }
        if (isset($sample['last_error'])) {
            $sample['last_error'] = self::sanitizeErrorText((string) $sample['last_error']);
        }

        return $sample;
    }

    private static function sanitizeErrorText(string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?: '';
        return mb_substr($text, 0, 180, 'UTF-8');
    }
}

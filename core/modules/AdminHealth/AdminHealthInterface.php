<?php

require_once __DIR__ . '/../RuntimeHealth/HealthCheck.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../Logging/Logger.php';

/** Health signal interface with summary/detail adapters. */
final class AdminHealthInterface
{
    private const PAYMENT_PAGE_SIZE = 50;
    private const QUEUE_QUERIES = [
        'queue_pending' => "SELECT id, created_at AS event_time FROM wx_pending_vouchers WHERE status = 'pending'",
        'queue_failed' => "SELECT id, updated_at AS event_time, source FROM wx_pending_vouchers WHERE status = 'failed'",
        'generation_failed' => 'SELECT id, updated_at AS event_time FROM wx_pet_deliveries d WHERE ' . HealthCheck::GENERATION_FAILURE,
        'escalations_pending' => "SELECT id, requested_at AS event_time FROM wx_pet_delivery_escalations
            WHERE status IN ('pending', 'processing') AND requested_by_openid IS NOT NULL",
        'legacy_contact' => "SELECT id, aftersales_apply_time AS event_time FROM wx_submitted_info s
            WHERE aftersales_request = '尽快与我联系' AND aftersales_state IN ('APPLIED','IN_PROCESS')
            AND aftersales_response_time IS NULL AND NOT EXISTS (
                SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = s.order_number)",
        'legacy_expiry' => "SELECT id, expire_time AS event_time FROM wx_voucher v
            WHERE (status = 'expired' OR (status = 'pending' AND expire_time < NOW() - INTERVAL "
            . VoucherService::EXPIRE_GRACE_SECONDS . " SECOND)) AND use_time IS NULL AND order_id IS NULL
            AND refund_time IS NULL AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = v.out_trade_no)
            AND NOT EXISTS (SELECT 1 FROM wx_refund_requests r WHERE r.voucher_id = v.id AND r.status <> 'rejected')",
    ];

    public static function reviewQueue(Database $db, string $key, int $before): ?array
    {
        if (!isset(self::QUEUE_QUERIES[$key])) {
            return null;
        }
        try {
            $rows = $db->getAllStrict(
                self::QUEUE_QUERIES[$key] . ($before > 0 ? ' AND id < ?' : '') . ' ORDER BY id DESC LIMIT 51',
                $before > 0 ? [$before] : []
            );
        } catch (Throwable $error) {
            Logger::channel('admin')->warning('[AdminHealthInterface] Review queue unavailable: ' . $key);
            return null;
        }
        $items = [];
        foreach (array_slice($rows, 0, 50) as $row) {
            $item = ['id' => (int) $row['id'], 'event_time' => (string) $row['event_time']];
            if ($key === 'queue_failed') {
                $item['category'] = in_array($row['source'] ?? '', ['wechat_pay', 'alipay'], true)
                    ? '凭证补发失败' : '支付异常，需核对回执';
            }
            $items[] = $item;
        }
        return ['items' => $items, 'next' => count($rows) > 50 ? end($items)['id'] : null];
    }

    private array $signals;

    private function __construct(array $signals) { $this->signals = $signals; }

    public static function collect(Database $db, ?int $diskFreeMb = null, ?string $generatedAt = null): self
    {
        $capturedAt = null;
        if ($generatedAt !== null && trim($generatedAt) !== '') {
            $parsed = strtotime($generatedAt);
            $capturedAt = $parsed === false ? null : $parsed;
        }

        return self::fromSnapshot(RuntimeHealthSnapshot::capture(
            HealthCheck::databaseCollector($db, $diskFreeMb, $capturedAt)
        ));
    }

    /**
     * Admin home board: today's confirmed gross purchases (refunds not deducted) plus shared health signals.
     *
     * @return array{gmv_today:string,gmv_today_raw:float|null,health_signals:array,tasks:array,generated_at:string}
     */
    public static function homeBoard(Database $db, ?int $diskFreeMb = null, ?string $generatedAt = null): array
    {
        try {
            $gmvToday = self::todayPaidGmv($db);
        } catch (Throwable $error) {
            $gmvToday = null;
            Logger::channel('admin')->warning('[AdminHealthInterface] Paid purchase statistics unavailable');
        }
        $health = self::collect($db, $diskFreeMb, $generatedAt);
        $healthSignals = $health->details();
        $tasks = $health->tasks();

        return [
            'gmv_today' => $gmvToday !== null ? number_format($gmvToday, 2) : '未采集',
            'gmv_today_raw' => $gmvToday,
            'health_signals' => $healthSignals,
            'tasks' => $tasks,
            'generated_at' => (string) ($healthSignals['queue_pending']['updated_at'] ?? '未采集'),
        ];
    }

    /** @return array{items:array,next:?int}|null */
    public static function paymentAttention(Database $db, int $before = 0): ?array
    {
        $scope = HealthCheck::PAYMENT_REVIEW_SCOPE;
        $cursor = $before > 0 ? ' AND i.id < ?' : '';
        $limit = self::PAYMENT_PAGE_SIZE + 1;
        try {
            $rows = $db->getAllStrict(
                "SELECT i.id, CASE WHEN LENGTH(i.out_trade_no) > 4 THEN SUBSTR(i.out_trade_no, -4) ELSE '' END AS order_tail,
                        i.channel, i.amount, i.status, i.created_at
                 $scope$cursor ORDER BY i.id DESC LIMIT $limit",
                $before > 0 ? [$before] : []
            );
        } catch (Throwable $error) {
            Logger::channel('admin')->warning('[AdminHealthInterface] Payment review unavailable');
            return null;
        }

        $reasons = [
            'created' => '已满一小时，仍未确认',
            'mismatched' => '金额或渠道不符',
            'matched' => '金额匹配，渠道凭据不全，交付仍在等待付款',
        ];
        $items = [];
        foreach (array_slice($rows, 0, self::PAYMENT_PAGE_SIZE) as $row) {
            $channel = (string) $row['channel'];
            $items[] = [
                'id' => (int) $row['id'],
                'order_tail' => (string) $row['order_tail'],
                'channel' => $channel === 'alipay' ? '支付宝' : (strpos($channel, 'wechat_') === 0 ? '微信支付' : '其他渠道'),
                'amount' => (string) $row['amount'],
                'created_at' => (string) $row['created_at'],
                'reason' => $reasons[$row['status']],
            ];
        }
        return ['items' => $items, 'next' => count($rows) > self::PAYMENT_PAGE_SIZE ? end($items)['id'] : null];
    }

    /** Gross purchases confirmed today across the two isolated business lines. */
    public static function todayPaidGmv(Database $db, ?string $todayStart = null): float
    {
        $since = $todayStart !== null && trim($todayStart) !== '' ? $todayStart : date('Y-m-d 00:00:00');
        $row = $db->getRowStrict(
            "SELECT COALESCE(SUM(amount), 0) AS gmv FROM (
                SELECT v.price AS amount FROM wx_voucher v WHERE v.purchase_time >= ?
                AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = v.out_trade_no)
                UNION ALL
                SELECT i.amount FROM wx_payment_intents i WHERE i.payment_confirmed_at >= ?
                AND i.status = 'matched' AND i.provider_transaction_id IS NOT NULL AND i.provider_transaction_id <> ''
                AND EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.payment_intent_id = i.id AND d.out_trade_no = i.out_trade_no)
             ) paid_purchases",
            [$since, $since]
        );
        if (!is_array($row) || !array_key_exists('gmv', $row)) {
            throw new RuntimeException('Paid purchase statistics unavailable');
        }
        return (float) $row['gmv'];
    }

    public static function todayVoucherGmv(Database $db, ?string $todayStart = null): float
    {
        $since = $todayStart !== null && trim($todayStart) !== ''
            ? $todayStart
            : date('Y-m-d 00:00:00');
        $gmvRow = $db->getRow(
            'SELECT SUM(price) AS gmv FROM wx_voucher WHERE purchase_time >= ?',
            [$since]
        );

        return (float) ($gmvRow['gmv'] ?? 0);
    }

    /**
     * @return array<string,mixed>
     */
    public static function voucherIndexStatus(Database $db): array
    {
        $expected = [
            'idx_wx_transaction_id' => ['columns' => ['wx_transaction_id'], 'unique' => true],
            'idx_out_trade_no' => ['columns' => ['out_trade_no'], 'unique' => true],
        ];
        try {
            $indexes = self::voucherIndexes($db);
            $status = ['total_indexes' => count($indexes)];
            $hasAll = true;
            foreach ($expected as $key => $spec) {
                $present = self::hasIndexOnColumns($indexes, $spec['columns'], $spec['unique']);
                $status[$key] = $present;
                $hasAll = $hasAll && $present;
            }
            $status['status'] = $hasAll ? 'ok' : 'needs_migration';

            return $status;
        } catch (Exception $e) {
            Logger::channel('admin')->warning('[AdminHealthInterface::voucherIndexStatus] ' . $e->getMessage());
            return ['status' => 'error', 'message' => '数据库索引状态暂时无法读取，请稍后重试或查看日志。'];
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function runtimeEnvironment(Database $db): array
    {
        $versionRow = $db->getRow('SELECT VERSION() as version');

        return [
            'php_version' => PHP_VERSION,
            'mysql_version' => is_array($versionRow) ? (string) ($versionRow['version'] ?? 'Unknown') : 'Unknown',
            'server_time' => date('Y-m-d H:i:s'),
            'disk_free' => disk_free_space('/'),
            'disk_total' => disk_total_space('/'),
        ];
    }

    /**
     * @return array<string,array{unique:bool,columns:array<int,string>}>
     */
    private static function voucherIndexes(Database $db): array
    {
        $rows = $db->getAll('SHOW INDEX FROM wx_voucher');
        $indexes = [];
        foreach ($rows as $row) {
            $name = (string) ($row['Key_name'] ?? '');
            if ($name === '') {
                continue;
            }
            $indexes[$name]['unique'] = ((int) ($row['Non_unique'] ?? 1)) === 0;
            $indexes[$name]['columns'][(int) ($row['Seq_in_index'] ?? 0)] = (string) ($row['Column_name'] ?? '');
        }
        foreach ($indexes as &$index) {
            ksort($index['columns']);
            $index['columns'] = array_values($index['columns']);
        }
        unset($index);

        return $indexes;
    }

    /**
     * @param array<string,array{unique?:bool,columns?:array<int,string>}> $indexes
     * @param array<int,string> $columns
     */
    private static function hasIndexOnColumns(array $indexes, array $columns, ?bool $unique): bool
    {
        foreach ($indexes as $index) {
            if (($index['columns'] ?? []) !== $columns) {
                continue;
            }
            if ($unique === null || (bool) ($index['unique'] ?? false) === $unique) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int,array<string,string>>
     */
    public static function recentAdminLogs(string $logDir, int $limit): array
    {
        $files = [];
        $adminLog = $logDir . '/admin.log';
        if (file_exists($adminLog)) {
            $files[] = $adminLog;
        }

        $auditFiles = glob($logDir . '/admin_audit_*.log') ?: [];
        rsort($auditFiles);
        $files = array_merge($files, array_slice($auditFiles, 0, 7));

        $entries = [];
        foreach ($files as $file) {
            $lines = array_reverse(self::readRecentLogLines($logDir, $file, max(50, $limit * 5)));
            foreach ($lines as $line) {
                $entries[] = self::parseSystemLogLine($line);
            }
        }

        usort($entries, static function ($a, $b) {
            return strtotime($b['timestamp'] ?? '') <=> strtotime($a['timestamp'] ?? '');
        });

        return array_slice($entries, 0, $limit);
    }

    /**
     * @return array<int,string>
     */
    public static function readRecentLogLines(string $logDir, string $file, int $maxLines): array
    {
        $allowed = realpath($logDir);
        if ($allowed === false || realpath($file) === false || strpos((string) realpath($file), $allowed) !== 0) {
            return [];
        }

        try {
            $reader = new SplFileObject($file, 'r');
            $reader->seek(PHP_INT_MAX);
            $lastLine = $reader->key();
            while ($lastLine > 0) {
                $reader->seek($lastLine);
                if (trim((string) $reader->current()) !== '') {
                    break;
                }
                $lastLine--;
            }
            $start = max(0, $lastLine - $maxLines + 1);
            $lines = [];
            for ($lineNo = $start; $lineNo <= $lastLine; $lineNo++) {
                $reader->seek($lineNo);
                $line = trim((string) $reader->current());
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
            return $lines;
        } catch (Exception $e) {
            Logger::channel('admin')->warning('[AdminHealthInterface::readRecentLogLines] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param mixed $line
     * @return array<string,string>
     */
    public static function parseSystemLogLine($line): array
    {
        $line = (string) $line;
        if (preg_match('/^\[(.*?)\]\s+IP:(.*?)\s+USER:(.*?)\s+ACTION:(.*?)\s+TARGET:(.*)$/', $line, $m)) {
            return [
                'timestamp' => $m[1],
                'status' => 'AUDIT',
                'operation' => self::sanitizeAdminLogText($m[4]),
                'details' => self::sanitizeAdminLogText($m[5]),
                'user' => self::sanitizeAdminLogText($m[3]),
            ];
        }

        if (preg_match('/^\[(.*?)\]\[(.*?)\]\[(.*?)\]\s+(.*?)\s+req_id=([a-f0-9]+)$/', $line, $m)) {
            $message = $m[4];
            if (preg_match('/^\[SystemController\]\s+(\S+)\s+\|\s+(.*?)\s+\|\s+User:\s+(.*?)\s+\|\s+(.*)$/', $message, $mm)) {
                return [
                    'timestamp' => $m[1],
                    'status' => self::sanitizeAdminLogText($mm[1]),
                    'operation' => self::sanitizeAdminLogText($mm[2]),
                    'details' => self::sanitizeAdminLogText($mm[4]),
                    'user' => self::sanitizeAdminLogText($mm[3]),
                ];
            }
            return [
                'timestamp' => $m[1],
                'status' => self::sanitizeAdminLogText($m[2]),
                'operation' => self::sanitizeAdminLogText($m[3]),
                'details' => self::sanitizeAdminLogText($message),
                'user' => '',
            ];
        }

        return [
            'timestamp' => '',
            'status' => 'RAW',
            'operation' => 'raw',
            'details' => self::sanitizeAdminLogText($line),
            'user' => '',
        ];
    }

    public static function sanitizeAdminLogText(string $text): string
    {
        $text = preg_replace('/([?&](?:dt_k|dt_t|dt_s)=)[^&\s]+/i', '$1[redacted]', $text) ?? $text;
        $text = preg_replace('/\b(password|sec_password|token|secret|key)=([^&\s]+)/i', '$1=[redacted]', $text) ?? $text;
        $text = preg_replace_callback('/(?<!\d)1[3-9]\d{9}(?!\d)/', static function (array $m): string {
            return LogSanitizer::phone($m[0]);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\bo[A-Za-z0-9_-]{10,}\b/', static function (array $m): string {
            return LogSanitizer::openid($m[0]);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\b420\d{8,30}\b/', static function (array $m): string {
            return LogSanitizer::transactionId($m[0]);
        }, $text) ?? $text;

        return function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500);
    }

    public static function fromSnapshot(RuntimeHealthSnapshot $snapshot): self
    {
        self::logUnavailableFacts($snapshot);
        $signals = self::extractSnapshotSignals($snapshot);
        return self::fromSignals($signals);
    }

    private static function extractSnapshotSignals(RuntimeHealthSnapshot $snapshot): array
    {
        $queue = self::extractQueueSignal($snapshot);
        $deliveryOperations = self::extractDeliveryOperationsSignal($snapshot);
        
        return [
            'queue_pending' => $queue['pending'],
            'queue_failed' => $queue['failed'],
            'refund_pending' => self::extractSingleValue($snapshot->refundPending()),
            'managed_aftersales_pending' => self::extractSingleValue($snapshot->managedAfterSalesPending()),
            'generation_failed' => $deliveryOperations['generation_failed'],
            'stale_jobs' => $deliveryOperations['stale_jobs'],
            'escalations_pending' => $deliveryOperations['escalations_pending'],
            'reminders_attention' => $deliveryOperations['reminders_attention'],
            'purges_attention' => $deliveryOperations['purges_attention'],
            'managed_refund_pending' => $deliveryOperations['managed_refund_pending'],
            'managed_refunds_attention' => $deliveryOperations['managed_refunds_attention'],
            'payments_attention' => $deliveryOperations['payments_attention'],

            'disk_free_mb' => self::extractSingleValue($snapshot->diskFreeMb()),
            'generated_at' => self::formatTimestamp($snapshot->capturedAt()),
        ];
    }

    private static function extractQueueSignal(RuntimeHealthSnapshot $snapshot): array
    {
        $queueFact = $snapshot->queue();
        $queue = $queueFact->isAvailable() && is_array($queueFact->value())
            ? $queueFact->value()
            : null;
        
        return [
            'pending' => $queue !== null ? (int) ($queue['pending'] ?? 0) : null,
            'failed' => $queue !== null ? (int) ($queue['failed'] ?? 0) : null,
        ];
    }

    private static function extractDeliveryOperationsSignal(RuntimeHealthSnapshot $snapshot): array
    {
        $fact = $snapshot->managedDeliveryOperations();
        $operations = $fact->isAvailable() && is_array($fact->value())
            ? $fact->value()
            : null;
        
        return [
            'generation_failed' => $operations !== null ? (int) ($operations['generation_failed'] ?? 0) : null,
            'stale_jobs' => $operations !== null ? (int) ($operations['stale_jobs'] ?? 0) : null,
            'escalations_pending' => $operations !== null ? (int) ($operations['escalations_pending'] ?? 0) : null,
            'reminders_attention' => $operations !== null ? (int) ($operations['reminders_attention'] ?? 0) : null,
            'purges_attention' => $operations !== null ? (int) ($operations['purges_attention'] ?? 0) : null,
            'managed_refund_pending' => $operations !== null ? (int) ($operations['managed_refund_pending'] ?? 0) : null,
            'managed_refunds_attention' => $operations !== null ? (int) ($operations['managed_refunds_attention'] ?? 0) : null,
            'payments_attention' => $operations !== null ? (int) ($operations['payments_attention'] ?? 0) : null,

        ];
    }

    private static function extractSingleValue($fact): ?int
    {
        return $fact->isAvailable() ? (int) $fact->value() : null;
    }

    private static function formatTimestamp($fact): ?string
    {
        return $fact->isAvailable()
            ? date('Y-m-d H:i:s', (int) $fact->value())
            : null;
    }

    public static function fromSignals(array $values): self
    {
        $updated = isset($values['generated_at']) && trim((string) $values['generated_at']) !== ''
            ? (string) $values['generated_at']
            : '未采集';
        $aftersales = self::adminDeepLink('aftersales', ['status' => 'pending']);
        $runtime = self::adminDeepLink('system', ['task' => 'runtime']);

        return new self([
            'queue_pending' => self::thresholdCountSignal(self::nullableInt($values, 'queue_pending'), 50, 'danger', '补偿队列待处理', $updated, self::adminDeepLink('system', ['task' => 'queue_pending']), '检查凭证补发进度', '无需处理', '凭证补发可能积压', '立即检查补偿队列', 10),
            'queue_failed' => self::thresholdCountSignal(self::nullableInt($values, 'queue_failed'), 0, 'warning', '补偿队列失败', $updated, self::adminDeepLink('system', ['task' => 'queue_failed']), '核对支付异常和补发记录', '无需处理', '支付异常或凭证补发失败', '检查失败记录', 30),
            'refund_pending' => self::thresholdCountSignal(self::nullableInt($values, 'refund_pending'), 0, 'warning', '退款待审核', $updated, self::adminDeepLink('refund', ['status' => 'pending']), '进入退款审核队列', '无需处理', '用户退款仍待人工决定', '开始逐条审核', 41),
            'managed_aftersales_pending' => self::thresholdCountSignal(self::nullableInt($values, 'managed_aftersales_pending'), 0, 'warning', '素材售后待接单', $updated, $aftersales, '进入素材售后队列逐条接单', '无需处理', '用户人工诉求仍未接单', '开始逐条接单', 35),
            'generation_failed' => self::thresholdCountSignal(self::nullableInt($values, 'generation_failed'), 0, 'warning', '素材生成失败', $updated, self::adminDeepLink('system', ['task' => 'generation_failed']), '核对失败素材和生成任务', '无需处理', '用户尚未拿到完整素材', '处理失败素材', 36),
            'stale_jobs' => self::thresholdCountSignal(self::nullableInt($values, 'stale_jobs'), 0, 'warning', '素材作业停滞', $updated, $runtime, '检查交付 worker 与过期租约', '无需处理', '素材作业可能未被继续处理', '检查交付 worker', 37),
            'escalations_pending' => self::thresholdCountSignal(self::nullableInt($values, 'escalations_pending'), 0, 'warning', '素材人工恢复待处理', $updated, self::adminDeepLink('system', ['task' => 'escalations_pending']), '核对催促记录和恢复任务', '无需处理', '素材生成失败后仍待人工恢复', '处理人工恢复', 38),
            'reminders_attention' => self::thresholdCountSignal(self::nullableInt($values, 'reminders_attention'), 0, 'warning', '公开到期提醒待处理', $updated, $runtime, '检查提醒 worker；到期链接仍会自动关闭', '无需处理', '公开到期提醒尚未完成', '检查提醒队列', 39),
            'purges_attention' => self::thresholdCountSignal(self::nullableInt($values, 'purges_attention'), 0, 'warning', '私有素材清理待处理', $updated, $runtime, '检查素材清理 worker', '无需处理', '已注销账号的私有素材等待清理', '检查清理队列', 40),
            'managed_refund_pending' => self::thresholdCountSignal(self::nullableInt($values, 'managed_refund_pending'), 0, 'warning', '素材退款待审批', $updated, self::adminDeepLink('managed-refunds', ['status' => 'pending_approval']), '逐笔审核已授权的素材退款', '无需处理', '已授权退款尚未批准', '审核素材退款', 42),
            'managed_refunds_attention' => self::thresholdCountSignal(self::nullableInt($values, 'managed_refunds_attention'), 0, 'warning', '素材退款待核对', $updated, self::adminDeepLink('managed-refunds', ['status' => 'attention']), '核对渠道结果，禁止盲目再次退款', '无需处理', '退款结果需要人工核对', '核对素材退款', 31),
            'payments_attention' => self::thresholdCountSignal(self::nullableInt($values, 'payments_attention'), 0, 'warning', '支付结果待核对', $updated, self::adminDeepLink('system', ['task' => 'payments_attention']), '查看待核对支付明细', '无需处理', '金额或渠道不符、确认超时或渠道凭据不全', '核对支付结果', 32),
            'disk' => self::diskSignal(self::nullableInt($values, 'disk_free_mb'), $updated, $runtime),
        ]);
    }

    public function details(): array { return $this->signals; }
    public function summary(): array { return array_filter($this->signals, static function (array $signal): bool { return $signal['severity'] !== 'normal'; }); }

    /** @return array<int,array<string,mixed>> */
    public function tasks(): array
    {
        $tasks = [];
        foreach ($this->signals as $key => $signal) {
            if ($signal['count'] === null) {
                $tasks[] = [
                    'key' => $key,
                    'name' => $signal['name'],
                    'priority' => 'medium',
                    'impact' => '健康信号未采集，不能判定正常',
                    'count' => null,
                    'value' => $signal['value'],
                    'route' => $signal['route'],
                    'primary_action' => $signal['primary_action'],
                    'updated_at' => $signal['updated_at'],
                    'sort_order' => $signal['sort_order'],
                ];
                continue;
            }
            if ((int) $signal['count'] <= 0) {
                continue;
            }
            $tasks[] = [
                'key' => $key,
                'name' => $signal['name'],
                'priority' => $signal['severity'] === 'danger' ? 'high' : ($signal['severity'] === 'warning' ? 'medium' : 'low'),
                'impact' => $signal['impact'],
                'count' => $signal['count'],
                'value' => $signal['value'],
                'route' => $signal['route'],
                'primary_action' => $signal['primary_action'],
                'updated_at' => $signal['updated_at'],
                'sort_order' => $signal['sort_order'],
            ];
        }
        usort($tasks, static function (array $left, array $right): int {
            $priority = ['high' => 0, 'medium' => 1, 'low' => 2];
            return [$priority[$left['priority']], $left['sort_order']] <=> [$priority[$right['priority']], $right['sort_order']];
        });
        return array_map(static function (array $task): array {
            unset($task['sort_order']);
            return $task;
        }, $tasks);
    }


    private static function adminDeepLink(string $page, array $query = []): string
    {
        $params = array_merge(['page' => $page], $query);
        return '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private static function nullableInt(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $int = (int) $value;
        // Guard against overflow: if cast produced negative from positive input, clamp to max
        if ($value > 0 && $int < 0) {
            return PHP_INT_MAX;
        }
        return $int;
    }

    private static function logUnavailableFacts(RuntimeHealthSnapshot $snapshot): void
    {
        foreach ([
            'database' => $snapshot->database(),
            'disk' => $snapshot->diskFreeMb(),
            'queue' => $snapshot->queue(),
            'refund' => $snapshot->refundPending(),
            'managed_aftersales' => $snapshot->managedAfterSalesPending(),
            'managed_delivery_operations' => $snapshot->managedDeliveryOperations(),
            'timestamp' => $snapshot->capturedAt(),
        ] as $name => $fact) {
            $error = $fact->error();
            if ($fact->isAvailable() || $error === null) {
                continue;
            }
            Logger::channel('admin')->warning(
                '[AdminHealthInterface] health fact unavailable fact={fact} exception={exception} message={message}',
                [
                    'fact' => $name,
                    'exception' => $error['exception'],
                    'message' => $error['message'],
                ]
            );
        }
    }

    private static function thresholdCountSignal(
        ?int $count,
        int $threshold,
        string $highSeverity,
        string $name,
        string $updated,
        string $route,
        string $highNext,
        string $okNext,
        string $impact,
        string $primaryAction,
        int $sortOrder
    ): array {
        $high = $count !== null && $count > $threshold;
        return self::countSignal(
            $name,
            $count,
            $high ? $highSeverity : 'normal',
            $updated,
            $route,
            $high ? $highNext : $okNext,
            $impact,
            $primaryAction,
            $sortOrder
        );
    }

    private static function diskSignal(?int $disk, string $updated, string $route): array
    {
        if ($disk === null) {
            return self::signal('磁盘可用空间', '未采集', 'unknown', $updated, $route, '检查运行环境采集状态', null, '运行空间不足可能中断服务', '检查运行环境', 20);
        }
        $severity = 'normal';
        if ($disk <= 100) {
            $severity = 'danger';
        } elseif ($disk <= 500) {
            $severity = 'warning';
        }
        $tight = $disk <= 500;
        return self::signal(
            '磁盘可用空间',
            $disk . ' MB',
            $severity,
            $updated,
            $route,
            $tight ? '清理日志或临时文件' : '持续观察',
            $tight ? 1 : 0,
            '运行空间不足可能中断服务',
            '检查运行环境',
            20
        );
    }

    private static function countSignal(string $name, ?int $count, string $severity, string $updated, string $route, string $nextStep, string $impact, string $primaryAction, int $sortOrder): array
    {
        if ($count === null) {
            return self::signal($name, '未采集', 'unknown', $updated, $route, '检查健康采集状态', null, $impact, '检查采集状态', $sortOrder);
        }
        return self::signal($name, $count . ' 条', $severity, $updated, $route, $nextStep, $count, $impact, $primaryAction, $sortOrder);
    }

    private static function signal(string $name, string $value, string $severity, string $updated, string $route, string $nextStep, ?int $count, string $impact, string $primaryAction, int $sortOrder): array
    {
        return ['name' => $name, 'value' => $value, 'severity' => $severity, 'updated_at' => $updated, 'route' => $route, 'next_step' => $nextStep, 'count' => $count, 'impact' => $impact, 'primary_action' => $primaryAction, 'sort_order' => $sortOrder];
    }
}

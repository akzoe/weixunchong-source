<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * 仅覆盖 BacklogMonitor::formatAlertText（纯函数）；run() 依赖 DB，放 integration。
 */
final class BacklogMonitorFormatTest extends TestCase
{
    public function testFormatSingleIssue(): void
    {
        $text = BacklogMonitor::formatAlertText([
            ['type' => 'pending_vouchers_overdue', 'count' => 7, 'threshold' => '30m'],
        ], '2026-04-24 18:00:00');

        $this->assertStringContainsString('[微寻宠] 积压告警 @ 2026-04-24 18:00:00', $text);
        $this->assertStringContainsString('pending_vouchers_overdue: 7 条超 30m', $text);
    }

    public function testFormatMultipleIssues(): void
    {
        $text = BacklogMonitor::formatAlertText([
            ['type' => 'pending_vouchers_overdue', 'count' => 3, 'threshold' => '30m'],
            ['type' => 'refund_retries_stuck',     'count' => 5, 'threshold' => '60m'],
        ], '2026-04-24 18:00:00');

        $this->assertStringContainsString('pending_vouchers_overdue: 3 条超 30m', $text);
        $this->assertStringContainsString('refund_retries_stuck: 5 条超 60m', $text);
        // 标题 + 2 条目 = 3 行，implode("\n",...) 产生 2 个换行
        $this->assertSame(3, count(explode("\n", $text)));
    }

    public function testFormatIssueWithErrorAddsErrorLine(): void
    {
        $text = BacklogMonitor::formatAlertText([
            ['type' => 'pending_vouchers_overdue', 'error' => 'SQLSTATE[HY000]'],
        ], '2026-04-24 18:00:00');

        $this->assertStringContainsString('pending_vouchers_overdue: - 条超 -', $text);
        $this->assertStringContainsString('错误：SQLSTATE[HY000]', $text);
    }

    public function testManagedDeliveryCountsUseSharedSnapshotWithoutIdentitySamples(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 1000; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 2, 'stale_jobs' => 0, 'escalations_pending' => 1, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 2, 'managed_refunds_attention' => 3, 'payments_attention' => 4];
            }
            public function capturedAt(): int { return 1784635200; }
        };
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });

        $result = BacklogMonitor::run(RuntimeHealthSnapshot::capture($collector), $db);

        self::assertSame([
            'managed_delivery_generation_failed',
            'managed_delivery_escalations_pending',
            'managed_refund_pending', 'managed_refunds_attention', 'payments_attention',
        ], array_column($result['issues'], 'type'));
        self::assertSame([2, 1, 2, 3, 4], array_column($result['issues'], 'count'));
        self::assertArrayNotHasKey('samples', $result['issues'][0]);
    }

    public function testUnavailableManagedDeliverySnapshotRaisesVisibleIssue(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 1000; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array { throw new RuntimeException('internal order=private'); }
            public function capturedAt(): int { return 1784635200; }
        };
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });

        $result = BacklogMonitor::run(RuntimeHealthSnapshot::capture($collector), $db);

        self::assertSame('managed_delivery_health_unavailable', $result['issues'][0]['type']);
        self::assertSame('runtime health probe unavailable', $result['issues'][0]['error']);
    }

    public function testFormatUnknownTypeFallback(): void
    {
        $text = BacklogMonitor::formatAlertText([
            ['count' => 1, 'threshold' => '10m'], // missing type
        ], '2026-04-24 18:00:00');

        $this->assertStringContainsString('unknown: 1 条超 10m', $text);
    }

    private static function zeroCollector(): RuntimeHealthCollector
    {
        return new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 1000; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array
            {
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            public function capturedAt(): int { return 1784635200; }
        };
    }

    private static function voucherRows(int $n): array
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['transaction_id' => 'tx' . $i, 'out_trade_no' => 'o' . $i, 'retry_count' => $i, 'last_error' => 'e', 'created_at' => '2026-04-24'];
        }
        return $rows;
    }

    public function testPendingVouchersIssueShapeAndThresholdParam(): void
    {
        $rows = self::voucherRows(6);
        $db = new RecordingFakeDatabase(null, static function (string $sql) use ($rows): array {
            return strpos($sql, "status = 'pending'") !== false ? $rows : [];
        });

        $result = BacklogMonitor::run(RuntimeHealthSnapshot::capture(self::zeroCollector()), $db);

        self::assertSame([30], $result === null ? [] : $db->queries[0]['params']);
        $issue = null;
        foreach ($result['issues'] as $candidate) {
            if (($candidate['type'] ?? '') === 'pending_vouchers_overdue') {
                $issue = $candidate;
            }
        }
        self::assertNotNull($issue, 'expected pending_vouchers_overdue issue');
        self::assertSame(6, $issue['count']);
        self::assertSame('30m', $issue['threshold']);
        self::assertSame(array_slice($rows, 0, 5), $issue['samples']);
    }

    public function testFailedVouchersIssueShape(): void
    {
        $rows = self::voucherRows(6);
        $db = new RecordingFakeDatabase(null, static function (string $sql) use ($rows): array {
            return strpos($sql, "status = 'failed'") !== false ? $rows : [];
        });

        $result = BacklogMonitor::run(RuntimeHealthSnapshot::capture(self::zeroCollector()), $db);

        $issue = null;
        foreach ($result['issues'] as $candidate) {
            if (($candidate['type'] ?? '') === 'pending_vouchers_failed') {
                $issue = $candidate;
            }
        }
        self::assertNotNull($issue, 'expected pending_vouchers_failed issue');
        self::assertSame(6, $issue['count']);
        self::assertSame('retry_exhausted', $issue['threshold']);
        self::assertSame(array_slice($rows, 0, 5), $issue['samples']);
    }

    public function testRunIncrementsAlertCountersKeyedByIssueType(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        foreach (glob($dir . '/counter_backlog_*') ?: [] as $f) {
            @unlink($f);
        }
        try {
            $db = new RecordingFakeDatabase(null, static function (string $sql): array {
                return strpos($sql, "status = 'pending'") !== false ? [['transaction_id' => 't']] : [];
            });
            BacklogMonitor::run(RuntimeHealthSnapshot::capture(self::zeroCollector()), $db);

            self::assertFileExists($dir . '/counter_backlog_pending_vouchers_overdue.json');
            $state = json_decode((string) file_get_contents($dir . '/counter_backlog_pending_vouchers_overdue.json'), true);
            self::assertSame(1, $state['count']);
        } finally {
            foreach (glob($dir . '/counter_backlog_*') ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    public function testAlertIssuesReachWebhookSendWhenThresholdMet(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        foreach (glob($dir . '/*backlog_*') ?: [] as $f) {
            @unlink($f);
        }
        $logDir = sys_get_temp_dir() . '/backlog-monitor-log-' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        EnvConfig::setForTesting([
            'BACKLOG_ALERT_WEBHOOK_URL' => 'http://alerts.example.com/webhook',
            'BACKLOG_ALERT_WEBHOOK_TYPE' => 'generic',
        ]);
        try {
            $db = new RecordingFakeDatabase(null, static function (string $sql): array {
                return strpos($sql, "status = 'pending'") !== false ? [['transaction_id' => 't']] : [];
            });
            $snapshot = RuntimeHealthSnapshot::capture(self::zeroCollector());
            BacklogMonitor::run($snapshot, $db);
            BacklogMonitor::run($snapshot, $db);
            BacklogMonitor::run($snapshot, $db);

            $log = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringContainsString('AlertWebhook URL rejected', $log);
        } finally {
            EnvConfig::resetForTesting();
            foreach (glob($dir . '/*backlog_*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($logDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($logDir);
        }
    }

    public function testRunWritesSummaryAndDetailLogLines(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        foreach (glob($dir . '/counter_backlog_*') ?: [] as $f) {
            @unlink($f);
        }
        $logDir = sys_get_temp_dir() . '/backlog-monitor-log-' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $rows = self::voucherRows(6);
            $db = new RecordingFakeDatabase(null, static function (string $sql) use ($rows): array {
                return strpos($sql, "status = 'pending'") !== false ? $rows : [];
            });
            BacklogMonitor::run(RuntimeHealthSnapshot::capture(self::zeroCollector()), $db);

            $log = (string) file_get_contents($logDir . '/default.log');
            self::assertStringContainsString('[monitor_backlog] [', $log);
            self::assertStringContainsString('count=6', $log);
            self::assertStringContainsString('threshold=30m', $log);
            self::assertStringContainsString('[monitor_backlog][detail] {', $log);
            self::assertStringContainsString('pending_vouchers_overdue', $log);
        } finally {
            foreach (glob($dir . '/counter_backlog_*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($logDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($logDir);
        }
    }

    public function testSanitizeErrorTextStripsControls(): void
    {
        $safe = BacklogMonitor::sanitizeIssueForLog(['type' => 'x', 'error' => "\x00abc\x1F"]);

        self::assertSame(' abc ', $safe['error']);
    }

    public function testSanitizeErrorTextTruncatesFromStartTo180(): void
    {
        $safe = BacklogMonitor::sanitizeIssueForLog(['type' => 'x', 'error' => 'a' . str_repeat('b', 300)]);

        self::assertSame('a' . str_repeat('b', 179), $safe['error']);
    }

    public function testSanitizeErrorTextTruncatesMultibyteByCharacters(): void
    {
        $safe = BacklogMonitor::sanitizeIssueForLog(['type' => 'x', 'error' => str_repeat('错', 70)]);

        self::assertSame(str_repeat('错', 70), $safe['error']);
    }
}

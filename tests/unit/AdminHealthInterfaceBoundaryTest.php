<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class AdminHealthInterfaceBoundaryTest extends TestCase
{
    public function testMissingPurchaseMetricIsExplicitlyUnavailable(): void
    {
        $board = AdminHealthInterface::homeBoard(new RecordingFakeDatabase(null, []), 1000);
        self::assertSame('未采集', $board['gmv_today']);
        self::assertNull($board['gmv_today_raw']);
        self::assertNotEmpty($board['tasks']);
    }

    public function testFinancialAttentionSignalsPointToReadOnlyReviewQueues(): void
    {
        $signals = AdminHealthInterface::fromSignals([
            'managed_refund_pending' => 2, 'managed_refunds_attention' => 3, 'payments_attention' => 4,
        ])->details();
        foreach (['managed_refund_pending' => 2, 'managed_refunds_attention' => 3, 'payments_attention' => 4] as $key => $count) {
            self::assertSame($count, $signals[$key]['count']);
            self::assertSame('warning', $signals[$key]['severity']);
        }
        self::assertSame('?page=managed-refunds&status=pending_approval', $signals['managed_refund_pending']['route']);
        self::assertSame('?page=managed-refunds&status=attention', $signals['managed_refunds_attention']['route']);
        self::assertSame('?page=system&task=payments_attention', $signals['payments_attention']['route']);
    }

    public function testPaymentAttentionPaginatesWithoutLeakingTheLookaheadRow(): void
    {
        $rows = [];
        foreach (range(51, 1) as $id) {
            $rows[] = [
                'id' => $id, 'order_tail' => '5678', 'channel' => 'alipay', 'amount' => '138.00',
                'status' => $id === 51 ? 'created' : 'mismatched', 'created_at' => '2026-12-01 10:00:00',
            ];
        }
        $db = new RecordingFakeDatabase(null, $rows);
        $page = AdminHealthInterface::paymentAttention($db);
        self::assertSame(range(51, 2), array_column($page['items'], 'id'));
        self::assertSame(2, $page['next']);
        self::assertStringContainsString('一小时', $page['items'][0]['reason']);
        self::assertStringContainsString('金额或渠道不符', $page['items'][1]['reason']);

        $db->setAllProvider([end($rows)]);
        $last = AdminHealthInterface::paymentAttention($db, $page['next']);
        self::assertSame([2], $db->queries[1]['params']);
        self::assertStringContainsString('i.id < ?', $db->queries[1]['sql']);
        self::assertSame([1], array_column($last['items'], 'id'));
        self::assertNull($last['next']);
    }

    public function testBlankAndMissingCountsSurfaceAsUncollected(): void
    {
        foreach ([[], ['queue_pending' => null], ['queue_pending' => ''], ['queue_pending' => '   ']] as $values) {
            $details = AdminHealthInterface::fromSignals($values)->details();
            self::assertSame('unknown', $details['queue_pending']['severity']);
            self::assertSame('未采集', $details['queue_pending']['value']);
            self::assertNull($details['queue_pending']['count']);
        }
    }

    public function testQueuePendingCrossesDangerOnlyAboveThreshold(): void
    {
        $atThreshold = AdminHealthInterface::fromSignals(['queue_pending' => 50])->details();
        self::assertSame('normal', $atThreshold['queue_pending']['severity']);
        self::assertSame(50, $atThreshold['queue_pending']['count']);

        $over = AdminHealthInterface::fromSignals(['queue_pending' => 51])->details();
        self::assertSame('danger', $over['queue_pending']['severity']);
        self::assertSame(51, $over['queue_pending']['count']);
        self::assertSame('?page=system&task=queue_pending', $over['queue_pending']['route']);
    }

    public function testOverflowingPositiveCountClampsToIntMax(): void
    {
        $details = AdminHealthInterface::fromSignals([
            'queue_pending' => (string) (PHP_INT_MAX + 1),
        ])->details();
        self::assertSame(PHP_INT_MAX, $details['queue_pending']['count']);
        self::assertSame('danger', $details['queue_pending']['severity']);
    }

    public function testZeroAndWhitespaceGeneratedAtFallBackToUncollectedLabel(): void
    {
        $empty = AdminHealthInterface::fromSignals(['generated_at' => ''])->details();
        self::assertSame('未采集', $empty['queue_pending']['updated_at']);

        $spaces = AdminHealthInterface::fromSignals(['generated_at' => '   '])->details();
        self::assertSame('未采集', $spaces['queue_pending']['updated_at']);
    }

    public function testDiskSeverityFollowsPublicThresholds(): void
    {
        self::assertSame('unknown', AdminHealthInterface::fromSignals(['disk_free_mb' => null])->details()['disk']['severity']);
        self::assertSame('danger', AdminHealthInterface::fromSignals(['disk_free_mb' => 0])->details()['disk']['severity']);
        self::assertSame('danger', AdminHealthInterface::fromSignals(['disk_free_mb' => 100])->details()['disk']['severity']);
        self::assertSame('warning', AdminHealthInterface::fromSignals(['disk_free_mb' => 500])->details()['disk']['severity']);
        self::assertSame('normal', AdminHealthInterface::fromSignals(['disk_free_mb' => 501])->details()['disk']['severity']);
        self::assertSame('?page=system&task=runtime', AdminHealthInterface::fromSignals(['disk_free_mb' => 1000])->details()['disk']['route']);
        self::assertSame(20, AdminHealthInterface::fromSignals(['disk_free_mb' => null])->details()['disk']['sort_order']);
    }

    public function testCollectParsesGeneratedAtIntoFormattedTimestamp(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pending_vouchers') !== false) {
                return ['pending_count' => 5, 'failed_count' => 2];
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return ['n' => 3];
            }
            if ((strpos($sql, 'wx_pet_delivery_aftersales') !== false && strpos($sql, 'AS generation_failed') === false)) {
                return ['n' => 4];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [
                    'generation_failed' => 6,
                    'stale_jobs' => 7,
                    'escalations_pending' => 8,
                    'reminders_attention' => 9,
                    'purges_attention' => 10, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }
            return null;
        });

        $details = AdminHealthInterface::collect($db, 900, '2026-01-02 03:04:05')->details();
        self::assertSame(5, $details['queue_pending']['count']);
        self::assertSame(2, $details['queue_failed']['count']);
        self::assertSame(3, $details['refund_pending']['count']);
        self::assertSame(4, $details['managed_aftersales_pending']['count']);
        self::assertSame(6, $details['generation_failed']['count']);
        self::assertSame(7, $details['stale_jobs']['count']);
        self::assertSame(8, $details['escalations_pending']['count']);
        self::assertSame(9, $details['reminders_attention']['count']);
        self::assertSame(10, $details['purges_attention']['count']);
        self::assertSame('900 MB', $details['disk']['value']);
        self::assertSame(0, $details['disk']['count']);
        self::assertSame('2026-01-02 03:04:05', $details['queue_pending']['updated_at']);

        // 非法时间 → capturedAt 回退到采集时刻（不得落入 epoch 1970）
        $bad = AdminHealthInterface::collect($db, 900, 'not a date at all')->details();
        self::assertStringStartsWith(date('Y'), $bad['queue_pending']['updated_at']);
    }

    public function testTodayVoucherGmvSumsPurchaseTimeWithoutStatusFilter(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'SUM(price) AS gmv') !== false) {
                self::assertSame(['2026-09-30 00:00:00'], $params);
                self::assertStringNotContainsString('status', $sql);
                return ['gmv' => '12.5'];
            }
            return null;
        });

        self::assertSame(12.5, AdminHealthInterface::todayVoucherGmv($db, '2026-09-30 00:00:00'));
    }

    public function testVoucherIndexStatusRequiresUniqueTransactionIndexes(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'VERSION()') !== false) {
                    return ['version' => '8.0.36-test'];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'SHOW INDEX FROM wx_voucher') !== false) {
                    return [
                        ['Key_name' => 'idx_wx_transaction_id', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'wx_transaction_id'],
                        ['Key_name' => 'idx_out_trade_no', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'out_trade_no'],
                    ];
                }
                return [];
            }
        );

        $status = AdminHealthInterface::voucherIndexStatus($db);
        self::assertSame('ok', $status['status']);
        self::assertTrue($status['idx_wx_transaction_id']);
        self::assertTrue($status['idx_out_trade_no']);

        $env = AdminHealthInterface::runtimeEnvironment($db);
        self::assertSame('8.0.36-test', $env['mysql_version']);
        self::assertSame(PHP_VERSION, $env['php_version']);
    }

    public function testFromSnapshotMapsAllCollectorSignals(): void
    {
        $collector = new class implements RuntimeHealthCollector {
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 900; }
            public function queueCounts(): array { return ['pending' => 5, 'failed' => 2]; }
            public function refundPending(): int { return 3; }
            public function managedAfterSalesPending(): int { return 4; }
            public function managedDeliveryOperations(): array
            {
                return [
                    'generation_failed' => 6,
                    'stale_jobs' => 7,
                    'escalations_pending' => 8,
                    'reminders_attention' => 9,
                    'purges_attention' => 10, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }
            public function capturedAt(): int { return 1784635200; }
        };

        $details = AdminHealthInterface::fromSnapshot(RuntimeHealthSnapshot::capture($collector))->details();
        self::assertSame(5, $details['queue_pending']['count']);
        self::assertSame(2, $details['queue_failed']['count']);
        self::assertSame(3, $details['refund_pending']['count']);
        self::assertSame(4, $details['managed_aftersales_pending']['count']);
        self::assertSame(6, $details['generation_failed']['count']);
        self::assertSame(7, $details['stale_jobs']['count']);
        self::assertSame(8, $details['escalations_pending']['count']);
        self::assertSame(9, $details['reminders_attention']['count']);
        self::assertSame(10, $details['purges_attention']['count']);
        self::assertSame(date('Y-m-d H:i:s', 1784635200), $details['queue_pending']['updated_at']);
    }

    public function testSignalThresholdsAndMessagingPerSignal(): void
    {
        $details = AdminHealthInterface::fromSignals([
            'queue_pending' => 51,
            'queue_failed' => 1,
            'refund_pending' => 0,
            'managed_aftersales_pending' => 1,
            'generation_failed' => 1,
            'stale_jobs' => 1,
            'escalations_pending' => 1,
            'reminders_attention' => 1,
            'purges_attention' => 1, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
            'disk_free_mb' => 500,
            'generated_at' => '2024-01-01 00:00:00',
        ])->details();

        self::assertSame('danger', $details['queue_pending']['severity']);
        self::assertSame('检查凭证补发进度', $details['queue_pending']['next_step']);
        self::assertSame('warning', $details['queue_failed']['severity']);
        self::assertSame('核对支付异常和补发记录', $details['queue_failed']['next_step']);
        // 阈值边界：refund 0 不越线，1 越线
        self::assertSame('normal', $details['refund_pending']['severity']);
        self::assertSame('无需处理', $details['refund_pending']['next_step']);
        $pendingRefund = AdminHealthInterface::fromSignals(['refund_pending' => 1])->details()['refund_pending'];
        self::assertSame('warning', $pendingRefund['severity']);
        self::assertSame('进入退款审核队列', $pendingRefund['next_step']);
        self::assertSame('warning', $details['managed_aftersales_pending']['severity']);
        self::assertSame('warning', $details['generation_failed']['severity']);
        self::assertSame('warning', $details['stale_jobs']['severity']);
        self::assertSame('warning', $details['escalations_pending']['severity']);
        self::assertSame('warning', $details['reminders_attention']['severity']);
        self::assertSame('warning', $details['purges_attention']['severity']);
        // disk 500 → tight：进入任务队列 + 清理建议
        self::assertSame('warning', $details['disk']['severity']);
        self::assertSame(1, $details['disk']['count']);
        self::assertSame('清理日志或临时文件', $details['disk']['next_step']);
        self::assertSame('持续观察', AdminHealthInterface::fromSignals(['disk_free_mb' => 501])->details()['disk']['next_step']);
    }

    public function testFractionalPositiveStringCountIsNotOverflow(): void
    {
        // '0.5' → (int) 0：value>0 但 int==0 不是溢出回绕
        $details = AdminHealthInterface::fromSignals(['queue_pending' => '0.5'])->details();
        self::assertSame(0, $details['queue_pending']['count']);
    }

    public function testZeroAndNegativeCountsStayNormalAndUnclamped(): void
    {
        // 0 计数 → 阈值 0 信号保持 normal（>0 才越线）
        foreach (['generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention', 'purges_attention', 'refund_pending'] as $key) {
            self::assertSame('normal', AdminHealthInterface::fromSignals([$key => 0])->details()[$key]['severity'], $key);
        }
        // 负数字符串 → 原样返回 -5（绝不被溢出钳到 PHP_INT_MAX）
        self::assertSame(-5, AdminHealthInterface::fromSignals(['queue_pending' => '-5'])->details()['queue_pending']['count']);
    }

    public function testTasksSortByPriorityThenSortOrder(): void
    {
        $tasks = AdminHealthInterface::fromSignals([
            'queue_pending' => 51,
            'queue_failed' => 1,
            'refund_pending' => 20,
            'managed_aftersales_pending' => 1,
            'generation_failed' => 1,
            'stale_jobs' => 1,
            'escalations_pending' => 1,
            'reminders_attention' => 1,
            'purges_attention' => 1, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
            'disk_free_mb' => 500,
            'generated_at' => '2024-01-01 00:00:00',
        ])->tasks();

        self::assertSame([
            'queue_pending',            // high
            'disk',                     // medium, sort 20
            'queue_failed',             // medium, sort 30
            'managed_aftersales_pending',
            'generation_failed',
            'stale_jobs',
            'escalations_pending',
            'reminders_attention',
            'purges_attention',
            'refund_pending',           // medium, sort 41
        ], array_column($tasks, 'key'));
        self::assertSame('high', $tasks[0]['priority']);
        self::assertSame('medium', $tasks[1]['priority']);
        self::assertSame('medium', $tasks[9]['priority']);
        self::assertArrayNotHasKey('sort_order', $tasks[0]);
        self::assertSame(1, $tasks[1]['count']);
    }

    public function testUnavailableFactsAreLoggedWithNameAndException(): void
    {
        $logDir = sys_get_temp_dir() . '/admin-health-test-' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $collector = new class implements RuntimeHealthCollector {
                public function database(): bool { throw new RuntimeException('db down'); }
                public function diskFreeMb(): int { return 900; }
                public function queueCounts(): array { throw new RuntimeException('queue down'); }
                public function refundPending(): int { return 0; }
                public function managedAfterSalesPending(): int { return 0; }
                public function managedDeliveryOperations(): array
                {
                    return [
                        'generation_failed' => 0,
                        'stale_jobs' => 0,
                        'escalations_pending' => 0,
                        'reminders_attention' => 0,
                        'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                    ];
                }
                public function capturedAt(): int { return 1784635200; }
            };

            AdminHealthInterface::fromSnapshot(RuntimeHealthSnapshot::capture($collector))->details();

            $log = (string) file_get_contents($logDir . '/admin.log');
            self::assertStringContainsString('health fact unavailable fact=database', $log);
            self::assertStringContainsString('health fact unavailable fact=queue', $log);
            self::assertStringContainsString('exception=RuntimeException', $log);
            self::assertStringNotContainsString('fact=disk', $log);
        } finally {
            foreach ((array) glob($logDir . '/*.log') as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($logDir);
        }
    }

    public function testUncollectedTasksKeepSignalSortOrder(): void
    {
        $tasks = AdminHealthInterface::fromSignals([])->tasks();
        self::assertSame([
            'queue_pending',
            'disk',
            'queue_failed',
            'managed_refunds_attention',
            'payments_attention',
            'managed_aftersales_pending',
            'generation_failed',
            'stale_jobs',
            'escalations_pending',
            'reminders_attention',
            'purges_attention',
            'refund_pending',
            'managed_refund_pending',
        ], array_column($tasks, 'key'));
    }

    public function testNonStringGeneratedAtIsCoerced(): void
    {
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $details = AdminHealthInterface::fromSignals(['generated_at' => ['x']])->details();
        } finally {
            restore_error_handler();
        }
        self::assertSame('Array', $details['queue_pending']['updated_at']);
    }

    public function testArrayCountValueIsCoercedToZero(): void
    {
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $details = AdminHealthInterface::fromSignals(['queue_pending' => [5]])->details();
        } finally {
            restore_error_handler();
        }
        self::assertSame(1, $details['queue_pending']['count']);
        self::assertSame('normal', $details['queue_pending']['severity']);
    }

    public function testTasksDropNonPositiveCountsAndKeepUncollected(): void
    {
        $uncollected = AdminHealthInterface::fromSignals([])->tasks();
        self::assertCount(13, $uncollected);

        $quiet = AdminHealthInterface::fromSignals([
            'queue_pending' => 0,
            'queue_failed' => 0,
            'refund_pending' => 0,
            'managed_aftersales_pending' => 0,
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
            'disk_free_mb' => 1000,
            'generated_at' => '2024-01-01 00:00:00',
        ])->tasks();
        self::assertSame([], $quiet);

        $one = AdminHealthInterface::fromSignals([
            'queue_pending' => 1,
            'queue_failed' => 0,
            'refund_pending' => 0,
            'managed_aftersales_pending' => 0,
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
            'disk_free_mb' => 1000,
            'generated_at' => '2024-01-01 00:00:00',
        ])->tasks();
        self::assertCount(1, $one);
        self::assertSame(1, $one[0]['count']);
    }
}

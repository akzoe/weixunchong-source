<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminOperationsWorkspaceContractTest extends TestCase
{
    public function testAdminAdapterMapsAvailableSnapshotZeroesWithoutRecollectingFacts(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $capturedAt = strtotime('2026-07-12 11:00:00');
        self::assertIsInt($capturedAt);
        $collector = new class((int) $capturedAt) implements RuntimeHealthCollector {
            private int $capturedAt;

            public function __construct(int $capturedAt) { $this->capturedAt = $capturedAt; }
            public function database(): bool { return true; }
            public function diskFreeMb(): int { return 800; }
            public function queueCounts(): array { return ['pending' => 0, 'failed' => 0]; }
            public function refundPending(): int { return 0; }
            public function managedAfterSalesPending(): int { return 0; }
            public function managedDeliveryOperations(): array { return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0]; }
            public function capturedAt(): int { return $this->capturedAt; }
        };

        $snapshot = RuntimeHealthSnapshot::capture($collector);
        $signals = AdminHealthInterface::fromSnapshot($snapshot)->details();

        foreach (['queue_pending', 'queue_failed', 'refund_pending', 'managed_aftersales_pending'] as $key) {
            self::assertSame('normal', $signals[$key]['severity']);
            self::assertSame('0 条', $signals[$key]['value']);
            self::assertSame(0, $signals[$key]['count']);
            self::assertSame('2026-07-12 11:00:00', $signals[$key]['updated_at']);
        }
        self::assertSame('normal', $signals['disk']['severity']);
        self::assertSame('800 MB', $signals['disk']['value']);
    }

    public function testManagedDeliverySignalsAreAggregatedAndNeverExposeDeliveryIdentity(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $detail = AdminHealthInterface::fromSignals([
            'generation_failed' => 2,
            'stale_jobs' => 1,
            'escalations_pending' => 3,
            'reminders_attention' => 4,
            'purges_attention' => 5, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
            'generated_at' => '2026-08-14 12:00:00',
        ])->details();

        foreach ([
            'generation_failed' => '素材生成失败',
            'stale_jobs' => '素材作业停滞',
            'escalations_pending' => '素材人工恢复待处理',
            'reminders_attention' => '公开到期提醒待处理',
            'purges_attention' => '私有素材清理待处理',
        ] as $key => $name) {
            self::assertSame($name, $detail[$key]['name']);
            self::assertSame('warning', $detail[$key]['severity']);
            self::assertNotSame('', $detail[$key]['route']);
            self::assertSame('2026-08-14 12:00:00', $detail[$key]['updated_at']);
        }

        self::assertStringNotContainsString('openid', json_encode($detail, JSON_UNESCAPED_UNICODE));
        self::assertStringNotContainsString('public_id', json_encode($detail, JSON_UNESCAPED_UNICODE));
    }

    public function testHealthInterfaceSupportsSummaryAndDetailAdapters(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $health = AdminHealthInterface::fromSignals([
            'queue_pending' => 51,
            'queue_failed' => 2,
            'refund_pending' => 0,
            'disk_free_mb' => 420,
            'generated_at' => '2026-07-11 12:00:00',
        ]);
        $summary = $health->summary();
        $detail = $health->details();
        foreach ($detail as $signal) {
            foreach (['name', 'value', 'severity', 'updated_at', 'route', 'next_step'] as $field) {
                self::assertArrayHasKey($field, $signal);
            }
        }
        self::assertLessThan(count($detail), count($summary));
        self::assertSame('danger', $detail['queue_pending']['severity']);
        self::assertStringContainsString('task=queue_pending', $detail['queue_pending']['route']);
        self::assertSame('warning', $detail['disk']['severity']);
    }

    public function testMissingHealthSignalsAreUnknownInsteadOfHealthyZeroes(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $detail = AdminHealthInterface::fromSignals(['generated_at' => null])->details();

        foreach (['queue_pending', 'queue_failed', 'refund_pending', 'managed_aftersales_pending', 'generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention', 'purges_attention', 'disk'] as $key) {
            self::assertSame('unknown', $detail[$key]['severity']);
            self::assertSame('未采集', $detail[$key]['value']);
            self::assertNull($detail[$key]['count']);
        }
        self::assertSame('未采集', $detail['queue_pending']['updated_at']);
        self::assertCount(13, AdminHealthInterface::fromSignals([])->summary());
    }

    public function testUnavailableHealthQueriesRemainUnknownInsteadOfHealthyZeroes(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        require_once __DIR__ . '/support/RecordingFakeDatabase.php';
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = []) { return false; }
            public function getAll($sql, $params = []) { return false; }
        };

        $signals = AdminHealthInterface::collect($db, 800, '2026-07-12 10:45:00')->details();

        foreach (['queue_pending', 'queue_failed', 'refund_pending', 'managed_aftersales_pending'] as $key) {
            self::assertSame('unknown', $signals[$key]['severity']);
            self::assertSame('未采集', $signals[$key]['value']);
            self::assertNull($signals[$key]['count']);
        }
    }

    public function testSuccessfulEmptyQueueAggregateIsAHealthyZero(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        require_once __DIR__ . '/support/RecordingFakeDatabase.php';
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                return strpos((string) $sql, 'wx_pending_vouchers') !== false
                    ? ['pending_count' => null, 'failed_count' => null]
                    : ['n' => 0];
            }

            public function getAll($sql, $params = [])
            {
                throw new RuntimeException('queue health must use an unambiguous aggregate row');
            }
        };

        $signals = AdminHealthInterface::collect($db, 800, '2026-07-12 11:00:00')->details();

        foreach (['queue_pending', 'queue_failed'] as $key) {
            self::assertSame('normal', $signals[$key]['severity']);
            self::assertSame('0 条', $signals[$key]['value']);
            self::assertSame(0, $signals[$key]['count']);
        }
    }

    public function testHomeAndOperationsExposeTheSameCoreHealthContract(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $fixture = [
            'queue_pending' => 51, 'queue_failed' => 2, 'refund_pending' => 3,
            'managed_aftersales_pending' => 0,
            'disk_free_mb' => 420, 'generated_at' => '2026-07-11 12:00:00',
        ];
        $home = AdminHealthInterface::fromSignals($fixture)->details();
        $operations = AdminHealthInterface::fromSignals($fixture)->details();

        foreach (['queue_pending', 'queue_failed', 'refund_pending', 'managed_aftersales_pending', 'disk'] as $key) {
            self::assertSame($home[$key]['value'], $operations[$key]['value']);
            self::assertSame($home[$key]['severity'], $operations[$key]['severity']);
            self::assertSame($home[$key]['updated_at'], $operations[$key]['updated_at']);
        }
    }

    public function testHomeAndOperationsRenderTheSameCoreHealthSnapshot(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $health = AdminHealthInterface::fromSignals([
            'queue_pending' => 51,
            'queue_failed' => 2,
            'refund_pending' => 3,
            'disk_free_mb' => 420,
            'generated_at' => '2026-07-12 10:30:00',
        ]);

        $homeRows = $this->renderedHealthRows('home', $health);
        $operationsRows = $this->renderedHealthRows('system', $health);

        foreach (['补偿队列待处理', '补偿队列失败', '退款待审核', '素材售后待接单', '磁盘可用空间'] as $name) {
            self::assertArrayHasKey($name, $homeRows);
            self::assertArrayHasKey($name, $operationsRows);
            self::assertSame($homeRows[$name], $operationsRows[$name]);
        }
    }

    public function testHomeAndOperationsRenderUnknownSignalsAsUncollected(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $health = AdminHealthInterface::fromSignals([]);
        $homeRows = $this->renderedHealthRows('home', $health);
        $operationsRows = $this->renderedHealthRows('system', $health);

        foreach (['补偿队列待处理', '补偿队列失败', '退款待审核', '素材售后待接单', '磁盘可用空间'] as $name) {
            self::assertSame($homeRows[$name], $operationsRows[$name]);
            self::assertStringNotContainsString('unknown', $homeRows[$name]);
            self::assertStringContainsString('未采集', $homeRows[$name]);
            self::assertStringContainsString('更新时间 未采集', $homeRows[$name]);
        }
    }

    public function testTaskQueueProvidesOnePrioritizedInterfaceForTodayWork(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $health = AdminHealthInterface::fromSignals([
            'queue_pending' => 64,
            'queue_failed' => 2,
            'refund_pending' => 7,
            'managed_aftersales_pending' => 0,
            'disk_free_mb' => 420,
            'generated_at' => '2026-07-12 09:00:00',
        ]);

        $tasks = $health->tasks();
        self::assertNotEmpty($tasks);
        self::assertSame('queue_pending', $tasks[0]['key']);
        foreach ($tasks as $task) {
            foreach (['key', 'name', 'priority', 'impact', 'count', 'route', 'primary_action', 'updated_at'] as $field) {
                self::assertArrayHasKey($field, $task);
            }
            self::assertNotSame('normal', $task['priority']);
        }
        self::assertSame('立即检查补偿队列', $tasks[0]['primary_action']);
        self::assertStringContainsString('task=queue_pending', $tasks[0]['route']);
    }

    public function testHealthTaskRoutesDeepLinkToRefundAndOrdersCollections(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $detail = AdminHealthInterface::fromSignals([
            'queue_pending' => 12,
            'queue_failed' => 1,
            'refund_pending' => 4,
            'managed_aftersales_pending' => 3,
            'disk_free_mb' => 900,
            'generated_at' => '2026-07-12 12:00:00',
        ])->details();

        self::assertSame('?page=refund&status=pending', $detail['refund_pending']['route']);
        self::assertSame('?page=aftersales&status=pending', $detail['managed_aftersales_pending']['route']);
        self::assertStringContainsString('page=system&task=queue_pending', $detail['queue_pending']['route']);
        self::assertStringContainsString('page=system&task=queue_failed', $detail['queue_failed']['route']);

        $refundTask = null;
        foreach (AdminHealthInterface::fromSignals([
            'refund_pending' => 2,
            'generated_at' => '2026-07-12 12:00:00',
        ])->tasks() as $task) {
            if ($task['key'] === 'refund_pending') {
                $refundTask = $task;
                break;
            }
        }
        self::assertNotNull($refundTask);
        self::assertSame('?page=refund&status=pending', $refundTask['route']);
    }

    public function testTaskQueueDoesNotRepeatTheSameOperationalEvent(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $tasks = AdminHealthInterface::fromSignals([
            'queue_pending' => 60,
            'queue_failed' => 3,
            'refund_pending' => 9,
            'managed_aftersales_pending' => 0,
            'disk_free_mb' => 80,
        ])->tasks();

        $keys = array_column($tasks, 'key');
        self::assertSame($keys, array_values(array_unique($keys)));
        self::assertSame(['queue_pending', 'disk', 'queue_failed', 'managed_refunds_attention', 'payments_attention', 'generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention', 'purges_attention', 'refund_pending', 'managed_refund_pending'], $keys);
    }

    public function testHomeAndOperationsConsumeSharedHealthInterface(): void
    {
        $home = (string) file_get_contents(APP_ROOT . '/admin/controllers/HomeController.php');
        $system = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        self::assertStringContainsString('AdminHealthInterface::homeBoard', $home);
        self::assertStringContainsString('AdminHealthInterface::collect', $system);
    }

    public function testHealthProviderOwnsDiskAndTimestampCollectionForBothPages(): void
    {
        $home = (string) file_get_contents(APP_ROOT . '/admin/controllers/HomeController.php');
        $system = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');

        self::assertStringContainsString('AdminHealthInterface::homeBoard($this->db)', $home);
        self::assertStringContainsString('AdminHealthInterface::collect($this->db)->summary()', $system);
        self::assertStringNotContainsString('AdminHealthInterface::collect($this->db,', $system);
    }

    public function testOperationsWorkspaceSeparatesTasksAndFeedbackOwnership(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        foreach (['资金补偿', '审计日志', '运行诊断'] as $task) self::assertStringContainsString($task, $controller);
        foreach (['compensationFeedback', 'statsFeedback', 'logsFeedback'] as $owner) self::assertStringContainsString('id="' . $owner . '"', $view);
        self::assertStringContainsString('id="operationsTasks"', $view);
        self::assertStringContainsString('aria-current="location"', $view);
        self::assertStringNotContainsString('aria-current="false"', $view);
        self::assertStringContainsString('先刷新统计，确认资金补偿范围。', $controller);
    }

    public function testOperationsTaskIsAValidatedControllerInterface(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        self::assertStringContainsString('OPERATIONS_TASKS', $controller);
        self::assertStringContainsString("'overview'", $controller);
        self::assertStringContainsString("'compensation'", $controller);
        self::assertStringContainsString("'logs'", $controller);
        self::assertStringContainsString("'runtime'", $controller);
        self::assertStringContainsString("\$operationsTask", $controller);
        self::assertStringContainsString("'operationsWorkspace'", $controller);
    }

    public function testOperationsViewRendersOnlyTheCurrentTaskWorkspace(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');
        self::assertStringContainsString("\$operationsWorkspace['key']", $view);
        self::assertStringContainsString('data-operations-workspace=', $view);
        self::assertStringNotContainsString("\$_GET['task']", $view);
        self::assertSame(1, substr_count($view, '<section class="admin-panel weui-panel"'));
        self::assertStringContainsString('返回异常概览', $view);
    }

    public function testOperationsWorkspaceNamesLoadingEmptyFailureAndPermissionStates(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');
        foreach (['尚未加载', '当前没有需要处理的运行异常', '检查失败', '需二级密码'] as $state) {
            self::assertStringContainsString($state, $view);
        }
    }

    public function testOperationsOverviewUsesSharedHealthCollector(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        $adapter = (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php');
        self::assertStringContainsString('AdminHealthInterface::collect', $controller);
        self::assertStringContainsString('HealthCheck::databaseCollector', $adapter);
        self::assertStringContainsString('RuntimeHealthSnapshot::capture', $adapter);
        self::assertStringContainsString("AdminHealthInterface::collect(\$this->db)->summary()", $controller);
    }

    public function testOperationsSkipsHealthCollectionOutsideOverview(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        self::assertStringContainsString(<<<'PHP'
$healthSignals = $operationsTask === 'overview'
            ? AdminHealthInterface::collect($this->db)->summary()
            : [];
PHP
        , $controller);
    }

    public function testReadonlyFailuresCannotOverwriteCompensationFeedback(): void
    {
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/system.js');
        self::assertStringContainsString("getElementById('statsFeedback')", $js);
        self::assertStringContainsString("getElementById('logsFeedback')", $js);
        self::assertStringContainsString("getElementById('compensationFeedback')", $js);
        self::assertStringNotContainsString("getElementById('refundResult')", $js);
    }

    public function testCompensationOutcomeRequiringReviewStaysLockedUntilManualStatsRefresh(): void
    {
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/system.js');

        self::assertStringContainsString('const reviewCount = Number(resultStats.failed || 0) + Number(resultStats.skipped || 0)', $js);
        self::assertMatchesRegularExpression(
            '/await loadRefundStats\(\);\s*if \(reviewCount > 0\) \{\s*setCompensationEnabled\(false\);/',
            $js
        );
        self::assertStringContainsString('请勿重复执行。先刷新退款统计，再查审计日志', $js);
        self::assertStringContainsString('不要立即重复执行；先查看审计日志并核对逐笔结果，再手动刷新退款统计', $js);
        self::assertStringContainsString('批次含需复核结果；执行保持禁用，请核对后手动刷新退款统计', $js);
        self::assertStringContainsString('let keepCompensationLocked = true', $js);
        self::assertStringContainsString('if (keepCompensationLocked) setCompensationEnabled(false)', $js);
        self::assertStringNotContainsString('setCompensationEnabled(compensationScopeReady)', $js);
    }

    /**
     * @return array<string,string>
     * @phpstan-ignore-next-line 运行时视图通过局部变量接收 fixture。
     */
    private function renderedHealthRows(string $page, AdminHealthInterface $health): array
    {
        require_once APP_ROOT . '/admin/views/layout/_ticket-helper.php';
        $healthSignals = $health->details();
        ob_start();
        try {
            if ($page === 'home') {
                $this->renderFixtureView(APP_ROOT . '/admin/views/home/index.php', [
                    'viewData' => [
                        'gmv_today' => '0.00',
                        'generated_at' => '2026-07-12 10:30:00',
                        'tasks' => $health->tasks(),
                        'health_signals' => $healthSignals,
                    ],
                ]);
            } else {
                $this->renderFixtureView(APP_ROOT . '/admin/views/system/index.php', [
                    'systemInfo' => ['disk_free' => false, 'disk_total' => false],
                    'indexStatus' => [],
                    'operationsWorkspace' => ['key' => 'overview', 'title' => '运维总览', 'description' => 'fixture', 'status' => 'fixture'],
                    'operationsTasks' => [
                        'overview' => ['label' => '异常'],
                        'compensation' => ['label' => '资金补偿'],
                        'logs' => ['label' => '审计日志'],
                        'runtime' => ['label' => '运行诊断'],
                    ],
                    'healthSignals' => $healthSignals,
                ]);
            }
        } finally {
            $html = (string) ob_get_clean();
        }

        preg_match_all(
            '/<div class="weui-cell">.*?<div class="weui-cell__bd">\s*<p>(.*?)<\/p>\s*<p class="weui-cell__desc">(.*?)<\/p>.*?<div class="weui-cell__ft">(.*?)<\/div>/s',
            $html,
            $matches,
            PREG_SET_ORDER
        );
        $rows = [];
        foreach ($matches as $match) {
            $name = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES));
            $body = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($match[2] . ' ' . $match[3]), ENT_QUOTES));
            $rows[$name] = trim((string) $body);
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $variables
     */
    private function renderFixtureView(string $view, array $variables): void
    {
        extract($variables, EXTR_SKIP);
        require $view;
    }
}

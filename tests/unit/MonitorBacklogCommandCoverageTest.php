<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * MonitorBacklogCommandCoverageTest — backlog:monitor 输出契约刻画。
 *
 * BacklogMonitor::run() 依赖两个数据源：
 *   - RuntimeHealthSnapshot::captureDefault() → DatabaseRuntimeHealthCollector
 *     → Database::getInstance()->getRow(...)（反射注入 fake）；
 *   - 两条 wx_pending_vouchers 积压查询 → getAll(...)。
 *
 * 契约：
 *   - 无 issues → `[{ts}] [OK] no backlog`，exit 0；
 *   - 有 issues → 每条 `[{ts}] [ALERT] {type} count=N threshold=T[ error=...]`，exit 1；
 *   - 顶层异常 → `[{ts}] [ERROR] {message}`，exit 1。
 *
 * 副作用：AlertFilter 计数器文件落 tmp/alert_filter/（backlog_ 前缀），tearDown 清理。
 */
final class MonitorBacklogCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        // webhook 未配置时 AlertWebhook::send 静默；显式钉死避免环境漂移
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'BACKLOG_ALERT_WEBHOOK_URL' => '',
        ]));
        $this->trackGlob(APP_ROOT . '/tmp/alert_filter/*backlog_*.json');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    /**
     * 健康快照路由：五个 RuntimeHealthCollector 探针都返回合法形状。
     *
     * @param array<string,mixed>|null $managedOverride managedDeliveryOperations 行覆盖
     */
    private function healthyRowProvider(?array $managedOverride = null): callable
    {
        $managed = $managedOverride === null ? [
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ] : $managedOverride;

        return static function (string $sql) use ($managed) {
            if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                return ['ping' => 1];
            }
            if (strpos($sql, 'pending_count') !== false) {
                return ['pending_count' => 0, 'failed_count' => 0];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return ['n' => 0];
            }
            if ((strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false && strpos($sql, 'AS generation_failed') === false)) {
                return ['n' => 0];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return $managed;
            }
            return null;
        };
    }

    private function command(): MonitorBacklogCommand
    {
        return new MonitorBacklogCommand();
    }

    public function testNoBacklogOutputsOkAndSuccess(): void
    {
        $db = new RecordingFakeDatabase($this->healthyRowProvider(), []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code, '无积压必须 exit 0');
        self::assertMatchesRegularExpression('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] \[OK\] no backlog/', $display);
        self::assertStringNotContainsString('[ALERT]', $display);
    }

    public function testOverduePendingVouchersProduceAlertAndFailure(): void
    {
        $db = new RecordingFakeDatabase(
            $this->healthyRowProvider(),
            static function (string $sql): array {
                if (strpos($sql, "status = 'pending'") !== false) {
                    return [
                        ['transaction_id' => '4200000001', 'out_trade_no' => 'WXC1', 'retry_count' => 0, 'last_error' => null, 'created_at' => '2026-01-01 00:00:00', 'age_min' => 45],
                        ['transaction_id' => '4200000002', 'out_trade_no' => 'WXC2', 'retry_count' => 1, 'last_error' => 'x', 'created_at' => '2026-01-01 00:10:00', 'age_min' => 35],
                    ];
                }
                return [];
            }
        );
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code, '有积压必须 exit 1（供 cron 识别）');
        self::assertStringContainsString('[ALERT] pending_vouchers_overdue count=2 threshold=30m', $display);
        // 样本明细不出现在命令行输出（仅在 logger detail 中，且已脱敏）
        self::assertStringNotContainsString('4200000001', $display);
    }

    public function testFailedPendingVouchersProduceRetryExhaustedAlert(): void
    {
        $db = new RecordingFakeDatabase(
            $this->healthyRowProvider(),
            static function (string $sql): array {
                if (strpos($sql, "status = 'failed'") !== false) {
                    return [['transaction_id' => '4200000009', 'retry_count' => 5]];
                }
                return [];
            }
        );
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ALERT] pending_vouchers_failed count=1 threshold=retry_exhausted', $display);
    }

    public function testManagedDeliveryHealthCountsBecomeAlerts(): void
    {
        $db = new RecordingFakeDatabase(
            $this->healthyRowProvider([
                'generation_failed' => 3,
                'stale_jobs' => 0,
                'escalations_pending' => 2,
                'reminders_attention' => 0,
                'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
            ]),
            []
        );
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ALERT] managed_delivery_generation_failed count=3 threshold=runtime_health', $display);
        self::assertStringContainsString('[ALERT] managed_delivery_escalations_pending count=2 threshold=runtime_health', $display);
        self::assertStringNotContainsString('stale_jobs', $display, '零计数项不得告警');
    }

    public function testManagedDeliveryHealthUnavailableProducesErrorIssue(): void
    {
        $provider = $this->healthyRowProvider();
        $db = new RecordingFakeDatabase(static function (string $sql) use ($provider) {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return null; // 探针查询无行 → fact unavailable
            }
            return $provider($sql);
        }, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ALERT] managed_delivery_health_unavailable', $display);
        self::assertStringContainsString('error=runtime health probe unavailable', $display);
    }

    public function testIssueQueryFailureProducesErrorAlertAndFailure(): void
    {
        $db = new RecordingFakeDatabase(
            $this->healthyRowProvider(),
            static function (): array {
                throw new RuntimeException('table gone');
            }
        );
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        // 两条积压查询各自降级为 error issue
        self::assertStringContainsString('[ALERT] pending_vouchers_overdue count=- threshold=- error=table gone', $display);
        self::assertStringContainsString('[ALERT] pending_vouchers_failed count=- threshold=- error=table gone', $display);
    }
}

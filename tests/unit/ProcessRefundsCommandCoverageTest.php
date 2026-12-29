<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * ProcessRefundsCommandCoverageTest — refund:process 薄封装刻画。
 *
 * 契约：
 *   - 锁被占 → `[SKIP] Another instance is running.`，exit 0，不触 DB；
 *   - 正常 → `{ts} [DONE] {json stats} ({elapsed}s)`，exit 0；
 *     --batch ≤0 → 回落 50；>1 → managed 通道先吃一半预算；
 *   - 处理器抛错 → `[ERROR] {message}`，exit 1。
 *
 * RefundsRetryProcessor 内部锁文件 refunds_retry_processor.lock（与本命令
 * refund_retries.lock 不冲突）；fake DB 全空时 stats 全零。
 * 副作用：MetricsCollector 写 tmp/metrics/refund_retry_processor*，tearDown 清理。
 */
final class ProcessRefundsCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackCommandLock('refund_retries');
        $this->trackPath(APP_ROOT . '/tmp/refunds_retry_processor.lock');
        $this->trackPath(APP_ROOT . '/tmp/refunds_retry_single_slot_lane');
        $this->trackGlob(APP_ROOT . '/tmp/metrics/refund_retry_processor*');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    private function command(): ProcessRefundsCommand
    {
        return new ProcessRefundsCommand();
    }

    public function testLockContentionSkipsCleanly(): void
    {
        $this->blockCommandLock('refund_retries');
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code, '重入保护必须 exit 0');
        self::assertStringContainsString('[SKIP] Another instance is running.', $display);
        self::assertSame([], $db->queries, '锁冲突时不得触 DB');
    }

    public function testEmptyQueueOutputsDoneWithZeroStats(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertMatchesRegularExpression(
            '/\[DONE\] \{.*"processed":0.*\} \(\d+(\.\d+)?s\)/',
            $display,
            'DONE 行必须含 JSON stats 与耗时'
        );
        foreach (['initiated', 'retried', 'exhausted', 'reconciled', 'blocked'] as $key) {
            self::assertStringContainsString('"' . $key . '":0', $display, "stats 必须含 {$key}");
        }
    }

    public function testBatchOptionSplitsBudgetBetweenManagedAndLegacyLanes(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code] = $this->runCommand($this->command(), ['--batch' => '7']);

        self::assertSame(0, $code);
        // batch=7 → managedFirst：managed 预算 ceil(7/2)=4，retryDue 再切一半给 closure → LIMIT 2
        $managedClosure = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], "status = 'reconciliation_required'") !== false;
        }));
        self::assertNotEmpty($managedClosure);
        self::assertSame([2], $managedClosure[0]['params'], 'managed 通道必须先拿预算（retryDue 内 closure 再取半）');

        // legacy 通道：LIMIT 参数 = batch - managed processed（空队列 → 7）
        $legacy = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_refund_requests r') !== false
                && strpos($q['sql'], 'INNER JOIN wx_voucher') !== false;
        }));
        self::assertNotEmpty($legacy);
        $legacyParams = $legacy[0]['params'];
        self::assertSame(7, end($legacyParams), 'legacy 通道 LIMIT 必须等于剩余预算');
    }

    /**
     * @dataProvider invalidBatchProvider
     */
    public function testInvalidBatchFallsBackToFifty(string $raw): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code] = $this->runCommand($this->command(), ['--batch' => $raw]);

        self::assertSame(0, $code);
        $managedClosure = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], "status = 'reconciliation_required'") !== false;
        }));
        // 回落 50 → managed 预算 ceil(50/2)=25 → closure 再取半 → LIMIT 12
        self::assertSame([12], $managedClosure[0]['params'], "batch='{$raw}' 必须回落默认 50");
    }

    public function invalidBatchProvider(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-3'],
            'non-numeric' => ['abc'],
        ];
    }

    public function testProcessorFailureReturnsErrorAndFailureCode(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            throw new RuntimeException('refund table missing');
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code, '处理器异常必须 exit 1');
        self::assertStringContainsString('[ERROR] refund table missing', $display);
        self::assertStringNotContainsString('[DONE]', $display);
    }
}

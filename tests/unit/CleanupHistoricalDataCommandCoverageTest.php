<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/** delete 恒抛错的 fake —— 模拟清理 SQL 层故障。 */
final class CleanupDenyingFakeDatabase extends RecordingFakeDatabase
{
    public function delete($table, $where, $params = [])
    {
        throw new RuntimeException('cleanup denied by dba');
    }
}

/**
 * CleanupHistoricalDataCommandCoverageTest — db:cleanup 薄封装刻画。
 *
 * 契约：
 *   - 正常 → `[START] Cleaning records older than {cutoff}` +
 *     `[DONE] pending_vouchers:N refund_requests:N alert_filter_files:N`，exit 0；
 *     附带责任：AlertFilter::cleanup() 清除 tmp/alert_filter 中 >24h 未更新的状态文件；
 *   - 清理器抛错 → `[ERROR] {message}`，exit 1。
 */
final class CleanupHistoricalDataCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackGlob(APP_ROOT . '/tmp/alert_filter/*cleanup_cov*');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    private function command(): CleanupHistoricalDataCommand
    {
        return new CleanupHistoricalDataCommand();
    }

    public function testSuccessfulRunReportsCountsAndCutoff(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertMatchesRegularExpression(
            '/\[START\] Cleaning records older than \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/',
            $display
        );
        // RecordingFakeDatabase::delete 恒返回 1 → 两类清理各报 1
        self::assertStringContainsString('[DONE] pending_vouchers:1 refund_requests:1 alert_filter_files:0', $display);

        // 删除必须落在白名单表上，where 带 cutoff 绑定参数
        $tables = array_map(static function (array $d): string {
            return $d['table'];
        }, $db->deletes);
        self::assertContains('wx_pending_vouchers', $tables);
        self::assertContains('wx_refund_requests', $tables);
        foreach ($db->deletes as $d) {
            self::assertCount($d['table'] === 'wx_pending_vouchers' ? 2 : 1, $d['params']);
            foreach ($d['params'] as $cutoff) {
                self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $cutoff);
            }
        }
    }

    public function testStaleAlertFilterFilesAreCollected(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $stale = $dir . '/counter_cleanup_cov_stale.json';
        file_put_contents($stale, '{}');
        touch($stale, time() - 90000); // >24h 未更新
        $fresh = $dir . '/counter_cleanup_cov_fresh.json';
        file_put_contents($fresh, '{}');
        $this->trackPath($stale);
        $this->trackPath($fresh);

        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertStringContainsString('alert_filter_files:1', $display, '只有 >24h 的状态文件应被清理');
        self::assertFileDoesNotExist($stale);
        self::assertFileExists($fresh, '活跃告警状态文件必须保留');
    }

    public function testCleanerFailureReturnsErrorAndFailureCode(): void
    {
        $this->injectDb(new CleanupDenyingFakeDatabase(null, []));

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] cleanup denied by dba', $display);
        self::assertStringNotContainsString('[DONE]', $display);
    }
}

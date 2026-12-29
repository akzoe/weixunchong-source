<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * SearchStatusCommandCoverageTest — search:status 诊断输出刻画。
 *
 * 契约：
 *   - 聚合查询失败 → `<error>查询失败：{msg}</error>` + 迁移提示，exit 1；
 *   - 近 7 天无提交 → `（近 7 天无提交记录）` + `（无可抽样数据，跳过）`，exit 0；
 *   - 有提交 → 按日 `  {day}  {cnt} 条` + `  合计       {total} 条`；
 *   - 抽样 URL 健康检查经 curl HEAD 真实外呼 www.weixunchong.com —— 单测不打外网，
 *     用 order_number='' 的样本走 `continue` 短路覆盖汇总行（hit/miss 分支留集成层）。
 *   - --sample 钳制 [1,50]，抽样 SQL LIMIT 由 OrderRepository 明文拼接，单测经 FakeDatabase 可观测。
 */
final class SearchStatusCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    private function command(): SearchStatusCommand
    {
        return new SearchStatusCommand();
    }

    public function testQueryFailurePrintsMigrationHintAndFails(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            throw new RuntimeException("Unknown column 'search_submitted_at'");
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('查询失败', $display);
        self::assertStringContainsString('Unknown column', $display);
        self::assertStringContainsString('run_migration.php', $display, '必须给出迁移提示');
    }

    public function testEmptyHistoryAndEmptySamples(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertStringContainsString('[search:status]', $display);
        self::assertStringContainsString('（近 7 天无提交记录）', $display);
        self::assertStringContainsString('（无可抽样数据，跳过）', $display);
    }

    public function testDailyAggregationPrintsTotalLine(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'GROUP BY day') !== false) {
                return [
                    ['day' => '2026-09-21', 'cnt' => 3],
                    ['day' => '2026-09-22', 'cnt' => 2],
                ];
            }
            return []; // samples 空
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertStringContainsString('2026-09-21     3 条', $display);
        self::assertStringContainsString('2026-09-22     2 条', $display);
        self::assertStringContainsString('合计       ', $display);
        self::assertStringContainsString('5 条', $display);
        self::assertStringContainsString('抽样 10 条已提交 URL', $display);
    }

    public function testEmptyOrderNumberSamplesSkipProbeAndReportZeroOfZero(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'GROUP BY day') !== false) {
                return [['day' => '2026-09-22', 'cnt' => 1]];
            }
            if (strpos($sql, 'ORDER BY RAND()') !== false) {
                return [['order_number' => ''], ['order_number' => null]];
            }
            return [];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code, '空样本不得触发外呼，exit 0');
        self::assertStringContainsString('结果：0/0 可达（0%）', $display);
    }

    public function testSampleOptionIsClampedIntoSqlLimit(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'GROUP BY day') !== false) {
                return [['day' => '2026-09-22', 'cnt' => 1]];
            }
            return [];
        });
        $this->injectDb($db);

        [$code] = $this->runCommand($this->command(), ['--sample' => '999']);

        self::assertSame(0, $code);
        $sampleQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'ORDER BY RAND()') !== false;
        }));
        self::assertNotEmpty($sampleQueries);
        self::assertStringContainsString('LIMIT 50', $sampleQueries[0]['sql'], '--sample=999 必须钳到 50');
    }

    public function testSampleOptionZeroClampsToOne(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command(), ['--sample' => '0']);

        self::assertSame(0, $code);
        self::assertStringContainsString('抽样 1 条已提交 URL', $display, '--sample=0 必须钳到 1');
    }
}

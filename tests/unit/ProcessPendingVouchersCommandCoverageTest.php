<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * ProcessPendingVouchersCommandCoverageTest — queue:process 薄封装刻画。
 *
 * 契约：
 *   - 锁被占 → `[SKIP] Another instance is running.`，exit 0，不触 DB；
 *   - 正常 → `{ts} [DONE] {json stats} ({elapsed}s)`，exit 0；
 *     --batch ≤0 → 回落 50；>0 → 透传为 PendingVouchersProcessor LIMIT；
 *   - 处理器抛错 → `[ERROR] {message}`，exit 1。
 *
 * PendingVouchersProcessor 内部使用独立锁文件 pending_vouchers_processor.lock，
 * 与本命令的 pending_vouchers.lock 不冲突；空队列时返回全零 stats。
 */
final class ProcessPendingVouchersCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackCommandLock('pending_vouchers');
        $this->trackPath(APP_ROOT . '/tmp/pending_vouchers_processor.lock');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    private function command(): ProcessPendingVouchersCommand
    {
        return new ProcessPendingVouchersCommand();
    }

    public function testLockContentionSkipsCleanly(): void
    {
        $this->blockCommandLock('pending_vouchers');
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code, '重入保护是正常路径，必须 exit 0');
        self::assertStringContainsString('[SKIP] Another instance is running.', $display);
        self::assertSame([], $db->queries, '锁冲突时不得触 DB');
    }

    public function testEmptyQueueOutputsDoneWithZeroStats(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertMatchesRegularExpression(
            '/\[DONE\] \{"processed":0,"success":0,"failed":0,"exhausted":0\} \(\d+(\.\d+)?s\)/',
            $display,
            'DONE 行必须含 JSON stats 与耗时'
        );
    }

    public function testBatchOptionIsPassedToProcessorLimit(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code] = $this->runCommand($this->command(), ['--batch' => '7']);

        self::assertSame(0, $code);
        $selects = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_pending_vouchers') !== false
                && strpos($q['sql'], "status = 'pending'") !== false;
        }));
        self::assertNotEmpty($selects, '处理器必须查询 pending 队列');
        self::assertSame([7], $selects[0]['params'], '--batch 必须透传为 LIMIT 参数');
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
        $selects = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_pending_vouchers') !== false;
        }));
        self::assertSame([50], $selects[0]['params'], "batch='{$raw}' 必须回落默认 50");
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
            throw new RuntimeException('queue table missing');
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code, '处理器异常必须 exit 1');
        self::assertStringContainsString('[ERROR] queue table missing', $display);
        self::assertStringNotContainsString('[DONE]', $display);
    }

    public function testQueueReadFailureCannotLookLikeEmptySuccess(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getAll($sql, $params = [])
            {
                parent::getAll($sql, $params);
                return [];
            }

            public function getAllStrict($sql, $params = [])
            {
                parent::getAll($sql, $params);
                throw new RuntimeException('pending voucher queue unavailable');
            }
        };
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] pending voucher queue unavailable', $display);
        self::assertStringNotContainsString('[DONE]', $display);
        self::assertStringNotContainsString('"processed":0', $display);
    }

    public function testSuccessfulRowIsReportedInStatsJson(): void
    {
        // 一行 pending + 金额合法 → VoucherService 真实路径补发成功 → success=1
        $db = new RecordingFakeDatabase(null, [[
            'id' => 1,
            'openid' => 'oPENDING_CLI',
            'amount' => '138.00',
            'transaction_id' => '4200000CLI1',
            'source' => 'wechat_pay',
            'out_trade_no' => 'WXC_CLI_1',
            'retry_count' => 0,
            'callback_data' => '',
        ]]);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertStringContainsString('"processed":1', $display);
        self::assertStringContainsString('"success":1', $display);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * SubmitSearchCommandCoverageTest — search:submit 薄封装刻画。
 *
 * 契约：
 *   - `[SEARCH_SUBMIT] {ts} total=N baidu_ok=N toutiao_ok=N skipped=N`，exit 0；
 *   - 百度/头条 token 未配置时渠道返回 skipped → 订单计入 skipped 而非失败；
 *   - 本命令无 try/catch：处理器异常交给 Symfony Application 兜底（契约与 cron 语义一致）。
 *
 * 网络面：配置缺失路径不触 curl（isEndpointAllowed + token 检查先行短路）。
 */
final class SubmitSearchCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        // 钉死渠道未配置，保证不触网络
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'BAIDU_SUBMIT_SITE' => '',
            'BAIDU_SUBMIT_TOKEN' => '',
            'TOUTIAO_PUSH_TOKEN' => '',
        ]));
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    private function command(): SubmitSearchCommand
    {
        return new SubmitSearchCommand();
    }

    public function testNoDueOrdersOutputsZeroStats(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code);
        self::assertMatchesRegularExpression(
            '/\[SEARCH_SUBMIT\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} total=0 baidu_ok=0 toutiao_ok=0 skipped=0/',
            $display
        );
        // 24h 窗口 + 未提交过滤的 SQL 契约
        self::assertNotEmpty($db->queries);
        self::assertStringContainsString('wx_submitted_info', $db->queries[0]['sql']);
        self::assertStringContainsString('search_submitted_at', $db->queries[0]['sql']);
    }

    public function testUnconfiguredChannelsCountAsSkipped(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'FROM wx_submitted_info') !== false) {
                return [['order_number' => 'WXC_A'], ['order_number' => 'WXC_B']];
            }
            return [];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code, '渠道未配置是正常路径（静默跳过），必须 exit 0');
        self::assertStringContainsString('total=2 baidu_ok=0 toutiao_ok=0 skipped=2', $display);
        self::assertSame([], $db->updates, '全部跳过时不得写 search_submitted_at');
    }
}

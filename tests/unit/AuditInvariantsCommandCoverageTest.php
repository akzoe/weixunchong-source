<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * AuditInvariantsCommandCoverageTest — 资金安全状态机巡检刻画。
 *
 * 契约：
 *   - 历史与现行产线的只读检查全部空集 → `[OK] all invariants hold`，exit 0；
 *   - 任一检查返回违规行 → `[VIOLATION] {name} count=N sample_ids=id1,id2,...`（截断 5 个），
 *     汇总 `[FAIL] M invariant(s) violated`，exit 1；
 *   - DB 异常 → `[ERROR] {message}`，exit 1（日志走 Logger::channel('cli')）。
 *
 * DB 注入：Database::getInstance() 反射替换为 RecordingFakeDatabase，
 * allProvider callable 按 SQL 文本路由违规行。
 */
final class AuditInvariantsCommandCoverageTest extends TestCase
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

    private function command(): AuditInvariantsCommand
    {
        return new AuditInvariantsCommand();
    }

    public function testAllInvariantsHoldReturnsSuccess(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(0, $code, '无违规必须 exit 0');
        self::assertStringContainsString('[START] audit:invariants', $display);
        self::assertStringContainsString('[OK] all invariants hold', $display);
        self::assertStringNotContainsString('[VIOLATION]', $display);
        self::assertStringNotContainsString('[FAIL]', $display);
        self::assertCount(19, $db->queries, '必须执行历史与现行产线检查');
    }

    public function testChecksCoverVoucherRefundAndOrderStateDomains(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        $this->runCommand($this->command());

        $sql = implode("\n---\n", array_map(static function (array $q): string {
            return $q['sql'];
        }, $db->queries));

        // 不变量域覆盖契约：券枚举 / 退款单 / 订单态 + 在途宽限窗口
        self::assertStringContainsString('FROM wx_voucher', $sql);
        self::assertStringContainsString('FROM wx_refund_requests', $sql);
        self::assertStringContainsString('FROM wx_submitted_info', $sql);
        self::assertStringContainsString('INTERVAL 15 MINUTE', $sql, 'completed 退款与券态必须留 15 分钟在途宽限');
        self::assertStringContainsString('refund_amount <= 0', $sql, '金额越界检查必须在巡检集内');
        self::assertStringContainsString('wx_transaction_id IS NULL', $sql, '券支付引用缺失检查必须在巡检集内（收编 verify-data-consistency INV1）');
        self::assertStringContainsString('LEFT JOIN wx_voucher', $sql, '退款单孤儿券检查必须在巡检集内（收编 verify-data-consistency INV7）');
        self::assertStringContainsString('FROM wx_pet_deliveries', $sql);
        self::assertStringContainsString('JOIN wx_payment_intents', $sql);
        self::assertStringContainsString('FROM wx_pet_delivery_refunds', $sql);
        self::assertStringContainsString('FROM wx_pet_delivery_version_actions', $sql);
        self::assertSame(19, substr_count($sql, 'LIMIT 200'), '每项检查都必须 LIMIT 200 封顶');
    }

    public function testViolationPrintsNameCountAndSampleIds(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'FROM wx_voucher') !== false && strpos($sql, 'NOT IN') !== false) {
                return [['id' => 7], ['id' => 9]];
            }
            return [];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code, '有违规必须 exit 1');
        self::assertStringContainsString('[VIOLATION] voucher_status_illegal count=2 sample_ids=7,9', $display);
        self::assertStringContainsString('[FAIL] 1 invariant(s) violated', $display);
        self::assertStringNotContainsString('[OK]', $display);
    }

    public function testSampleIdsAreCappedAtFive(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'use_time IS NULL') !== false) {
                $rows = [];
                for ($i = 1; $i <= 7; $i++) {
                    $rows[] = ['id' => 100 + $i];
                }
                return $rows;
            }
            return [];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString(
            '[VIOLATION] voucher_used_missing_use_time count=7 sample_ids=101,102,103,104,105',
            $display,
            'sample_ids 必须只展示前 5 个 id，count 仍是真实违规总数'
        );
    }

    public function testMultipleViolationsAreCountedIndependently(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'use_time IS NULL') !== false) {
                return [['id' => 11]];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false && strpos($sql, 'WHERE status NOT IN') !== false) {
                return [['id' => 21], ['id' => 22], ['id' => 23]];
            }
            return [];
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code);
        self::assertStringContainsString('[VIOLATION] voucher_used_missing_use_time count=1 sample_ids=11', $display);
        self::assertStringContainsString('[VIOLATION] refund_status_illegal count=3 sample_ids=21,22,23', $display);
        self::assertStringContainsString('[FAIL] 2 invariant(s) violated', $display);
    }

    public function testDatabaseFailureReturnsErrorWithFailureCode(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            throw new RuntimeException('connection refused');
        });
        $this->injectDb($db);

        [$code, $display] = $this->runCommand($this->command());

        self::assertSame(1, $code, 'DB 故障必须 exit 1');
        self::assertStringContainsString('[START] audit:invariants', $display);
        self::assertStringContainsString('[ERROR] connection refused', $display);
    }

    public function testLenientReadFallbackCannotTurnQueryFailureIntoSuccess(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getAll($sql, $params = []) { return []; }
            public function getAllStrict($sql, $params = []) { throw new RuntimeException('strict read failed'); }
        };
        $this->injectDb($db);
        [$code, $display] = $this->runCommand($this->command());
        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] strict read failed', $display);
        self::assertStringNotContainsString('[OK]', $display);
    }
}

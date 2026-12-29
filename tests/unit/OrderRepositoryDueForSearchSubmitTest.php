<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

/**
 * OrderRepository::findDueForSearchSubmit / markSearchSubmitted 守护测试。
 *
 * 测试意图（自 SearchSubmitServiceTest 迁移而来，W5 Phase 7）：
 * - SQL 与公开 /page/{order}.html 页面资格一致（trade_state=SUCCESS 且 order_state=USING）
 * - 主查询带 search_submitted_at 过滤；降级查询去掉过滤但仍按公开页资格筛选
 * - LIMIT 受 1..200 约束（防止误传大数字打挂 DB）
 * - 仅当异常确实是 search_submitted_at 列不存在时才走降级
 */
final class OrderRepositoryDueForSearchSubmitTest extends TestCase
{
    public function testDueOrdersSqlMatchesPublicPosterEligibility(): void
    {
        $ref = new ReflectionClass(OrderRepository::class);
        $method = $ref->getMethod('buildDueForSearchSubmitSql');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $sql = $method->invoke(null, 50, true);

        $this->assertStringContainsString("trade_state = 'SUCCESS'", $sql);
        $this->assertStringContainsString("order_state = 'USING'", $sql);
        $this->assertStringContainsString('NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = wx_submitted_info.order_number COLLATE utf8mb4_unicode_ci)', $sql);
        $this->assertStringNotContainsString('order_state IN', $sql);
        $this->assertStringNotContainsString('WHERE status IN', $sql);
        $this->assertStringContainsString('search_submitted_at', $sql);
    }

    public function testDueOrdersFallbackSqlStillMatchesPublicPosterEligibility(): void
    {
        $ref = new ReflectionClass(OrderRepository::class);
        $method = $ref->getMethod('buildDueForSearchSubmitSql');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $sql = $method->invoke(null, 500, false);

        $this->assertStringContainsString("trade_state = 'SUCCESS'", $sql);
        $this->assertStringContainsString("order_state = 'USING'", $sql);
        $this->assertStringContainsString('NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = wx_submitted_info.order_number COLLATE utf8mb4_unicode_ci)', $sql);
        $this->assertStringNotContainsString('order_state IN', $sql);
        $this->assertStringNotContainsString('WHERE status IN', $sql);
        $this->assertStringNotContainsString('search_submitted_at', $sql);
        $this->assertStringContainsString('LIMIT 200', $sql);
    }

    public function testOnlyMissingSearchSubmittedAtColumnTriggersFallback(): void
    {
        $ref = new ReflectionClass(OrderRepository::class);
        $method = $ref->getMethod('isMissingSearchSubmittedAtColumn');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->assertTrue($method->invoke(null, new RuntimeException(
            "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'search_submitted_at' in 'where clause'"
        )));
        $this->assertFalse($method->invoke(null, new RuntimeException(
            "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'order_state' in 'where clause'"
        )));
    }

    public function testDueOrdersSqlStartsWithSelectAndBoundsLimitToMinimumOne(): void
    {
        $method = wxc_test_accessible(
            (new ReflectionClass(OrderRepository::class))->getMethod('buildDueForSearchSubmitSql')
        );

        $sql = $method->invoke(null, 0, true);

        // 'SELECT' 必须位于最前（concat 变异体会把 WHERE 挪到头部）
        $this->assertStringStartsWith('SELECT ', $sql);
        // limit=0 必须抬升到 1，不得原样拼进 SQL
        $this->assertStringContainsString('LIMIT 1', $sql);
        $this->assertStringNotContainsString('LIMIT 0', $sql);
    }

    public function testMissingColumnDetectionRequiresKnownMissingColumnPhrases(): void
    {
        $method = wxc_test_accessible(
            (new ReflectionClass(OrderRepository::class))->getMethod('isMissingSearchSubmittedAtColumn')
        );

        // 仅含列名但没有缺列措辞的错误不得走静默降级
        $this->assertFalse($method->invoke(null, new RuntimeException(
            "deadlock on index idx_search_submitted_at"
        )));
        // 'no such column'（无 'Unknown column' 措辞）同样是缺列信号
        $this->assertTrue($method->invoke(null, new RuntimeException(
            "SQLSTATE[HY000]: no such column: search_submitted_at"
        )));
    }

    public function testMarkSearchSubmittedSkipsEmptyOrderNumber(): void
    {
        $db = new RecordingFakeDatabase();
        (new OrderRepository($db))->markSearchSubmitted('');
        $this->assertSame([], $db->updates);
    }

    public function testMarkSearchSubmittedWritesUnixTimestampForOrderNumber(): void
    {
        $db = new RecordingFakeDatabase();
        $before = time();
        (new OrderRepository($db))->markSearchSubmitted('20260416150813abcdef12');
        $after = time();

        $this->assertCount(1, $db->updates);
        $this->assertSame('wx_submitted_info', $db->updates[0]['table']);
        $this->assertSame('order_number = ?', $db->updates[0]['where']);
        $this->assertSame(['20260416150813abcdef12'], $db->updates[0]['params']);
        $ts = (int) $db->updates[0]['data']['search_submitted_at'];
        $this->assertGreaterThanOrEqual($before, $ts);
        $this->assertLessThanOrEqual($after, $ts);
    }

    public function testMarkSearchSubmittedIgnoresMissingSearchSubmittedAtColumn(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                throw new RuntimeException(
                    "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'search_submitted_at' in 'field list'"
                );
            }
        };
        (new OrderRepository($db))->markSearchSubmitted('20260416150813abcdef12');
        $this->assertSame([], $db->updates);
    }

    public function testMarkSearchSubmittedLogsNonMissingColumnFailures(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc_mark_search_' . bin2hex(random_bytes(4));
        mkdir($logDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($logDir);

        $db = new class extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                throw new RuntimeException('deadlock');
            }
        };
        (new OrderRepository($db))->markSearchSubmitted('20260416150813abcdef12');

        $log = (string) file_get_contents($logDir . '/default.log');
        $this->assertStringContainsString('[OrderRepository] markSearchSubmitted failed: deadlock', $log);
        Logger::reset();
    }
}

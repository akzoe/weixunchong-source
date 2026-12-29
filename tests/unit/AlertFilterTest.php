<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AlertFiltering/AlertFilter.php';

/**
 * AlertFilter::shouldAlert 噪声/去重状态机契约守护。
 *
 * 背景：AlertFilter 是活代码（BacklogMonitor / HealthCheck 用它决定是否真正告警），
 * 但此前只被 ObservabilityContractTest 以「源码含某字符串」方式 smoke，核心状态机零行为测试。
 * 一旦阈值或去重逻辑被改坏：要么告警风暴（每次抖动都报），要么静默故障（连续失败不报）。
 * 本测试钉死：连续 N 次才告警 + 去重窗口内不重复 + 成功重置计数。
 *
 * 状态文件落在 APP_ROOT/tmp/alert_filter/；每例用独立 key 隔离并在 tearDown 清理。
 */
final class AlertFilterTest extends TestCase
{
    /** @var string[] */
    private array $keys = [];

    private function uniqueKey(string $tag): string
    {
        $key = 'phpunit_' . $tag . '_' . bin2hex(random_bytes(4));
        $this->keys[] = $key;
        return $key;
    }

    protected function tearDown(): void
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        foreach ($this->keys as $key) {
            @unlink($root . '/tmp/alert_filter/counter_' . $key . '.json');
            @unlink($root . '/tmp/alert_filter/alert_' . $key . '.json');
        }
        // 清理边界测试创建的特殊文件
        @unlink($root . '/tmp/alert_filter/counter_.json');
        $this->keys = [];
        parent::tearDown();
    }

    public function testSuccessNeverAlertsAndKeepsCounterClear(): void
    {
        $key = $this->uniqueKey('ok');
        $this->assertFalse(AlertFilter::shouldAlert($key, false));
        $this->assertFalse(AlertFilter::shouldAlert($key, false));
    }

    public function testBelowThresholdDoesNotAlert(): void
    {
        $key = $this->uniqueKey('below');
        // 阈值为 3：前两次连续失败不应告警（过滤偶发抖动）
        $this->assertFalse(AlertFilter::shouldAlert($key, true), '第 1 次失败不应告警');
        $this->assertFalse(AlertFilter::shouldAlert($key, true), '第 2 次失败不应告警');
    }

    public function testThirdConsecutiveFailureAlerts(): void
    {
        $key = $this->uniqueKey('threshold');
        AlertFilter::shouldAlert($key, true);
        AlertFilter::shouldAlert($key, true);
        $this->assertTrue(AlertFilter::shouldAlert($key, true), '第 3 次连续失败应触发告警');
    }

    public function testDedupWindowSuppressesImmediateRepeatAlert(): void
    {
        $key = $this->uniqueKey('dedup');
        AlertFilter::shouldAlert($key, true);
        AlertFilter::shouldAlert($key, true);
        $this->assertTrue(AlertFilter::shouldAlert($key, true), '首次达阈值应告警');
        // 紧接着的失败仍在 5 分钟去重窗口内 → 不重复告警
        $this->assertFalse(AlertFilter::shouldAlert($key, true), '去重窗口内不应重复告警');
        $this->assertFalse(AlertFilter::shouldAlert($key, true));
    }

    public function testSuccessResetsConsecutiveCounter(): void
    {
        $key = $this->uniqueKey('reset');
        AlertFilter::shouldAlert($key, true);   // count 1
        AlertFilter::shouldAlert($key, true);   // count 2
        $this->assertFalse(AlertFilter::shouldAlert($key, false), '成功应重置计数器且不告警');
        // 重置后需要重新累计 3 次连续失败才告警
        $this->assertFalse(AlertFilter::shouldAlert($key, true), '重置后第 1 次失败不应告警');
        $this->assertFalse(AlertFilter::shouldAlert($key, true), '重置后第 2 次失败不应告警');
        $this->assertTrue(AlertFilter::shouldAlert($key, true), '重置后第 3 次失败应告警');
    }

    public function testAlertKeysAreIsolatedFromEachOther(): void
    {
        $a = $this->uniqueKey('iso_a');
        $b = $this->uniqueKey('iso_b');
        // a 连续失败到阈值，不应影响 b 的独立计数
        AlertFilter::shouldAlert($a, true);
        AlertFilter::shouldAlert($a, true);
        AlertFilter::shouldAlert($a, true);
        $this->assertFalse(AlertFilter::shouldAlert($b, true), 'b 的计数应独立，第 1 次失败不告警');
    }

    public function testGetAllAlertsIncludesRecordedAlert(): void
    {
        $key = $this->uniqueKey('listed');
        AlertFilter::shouldAlert($key, true);
        AlertFilter::shouldAlert($key, true);
        AlertFilter::shouldAlert($key, true); // 触发并记录告警
        $all = AlertFilter::getAllAlerts();
        $this->assertArrayHasKey($key, $all, '已触发的告警应出现在 getAllAlerts');
        $this->assertArrayHasKey('last_alert_at', $all[$key]);
    }

    public function testCleanupDeletesStaleStateAndIgnoresFreshFiles(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stale = $dir . '/phpunit_cleanup_stale_' . bin2hex(random_bytes(4)) . '.json';
        $fresh = $dir . '/phpunit_cleanup_fresh_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($stale, '{}');
        file_put_contents($fresh, '{}');
        touch($stale, time() - 90000);
        touch($fresh, time());
        try {
            $deleted = AlertFilter::cleanup();
            self::assertGreaterThanOrEqual(1, $deleted);
            self::assertFileDoesNotExist($stale);
            self::assertFileExists($fresh);
        } finally {
            @unlink($stale);
            @unlink($fresh);
        }
    }

    public function testCleanupReturnsZeroWhenDirectoryMissing(): void
    {
        $root = APP_ROOT . '/tmp/alert_filter';
        $previous = is_dir($root);
        if ($previous) {
            self::assertGreaterThanOrEqual(0, AlertFilter::cleanup());
            return;
        }
        self::assertSame(0, AlertFilter::cleanup());
    }

    public function testEmptyKeyReturnsFalseAndDoesNotCreateFile(): void
    {
        $root = APP_ROOT . '/tmp/alert_filter';
        $this->assertFalse(AlertFilter::shouldAlert('', true));
        // 空 key 的「失败」调用同样不得创建计数器文件（短路验证，不等成功路径清理）
        $this->assertFileDoesNotExist($root . '/counter_.json');
        $this->assertFalse(AlertFilter::shouldAlert('', false));
        $this->assertFileDoesNotExist($root . '/counter_.json');
    }

    public function testTooLongKeyReturnsFalse(): void
    {
        $longKey = str_repeat('a', 101);
        $this->assertFalse(AlertFilter::shouldAlert($longKey, true));
    }

    public function testCounterOverflowProtection(): void
    {
        $key = $this->uniqueKey('overflow');
        $file = APP_ROOT . '/tmp/alert_filter/counter_' . $key . '.json';
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // 模拟计数器接近上限
        $state = [
            'count' => PHP_INT_MAX,
            'first_error_at' => time(),
            'last_error_at' => time(),
        ];
        file_put_contents($file, json_encode($state));

        // 再次失败不应溢出，应保持 PHP_INT_MAX
        // 此时 count > threshold，会触发告警（这是正确行为）
        AlertFilter::shouldAlert($key, true);

        $content = file_get_contents($file);
        $newState = json_decode($content, true);
        // 验证计数器没有溢出（变成负数或0）
        $this->assertSame(PHP_INT_MAX, $newState['count']);
    }

    public function testCorruptedTimeFieldResetsToValidValue(): void
    {
        $key = $this->uniqueKey('corrupt_time');
        $file = APP_ROOT . '/tmp/alert_filter/counter_' . $key . '.json';
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // 模拟非法时间值
        $state = [
            'count' => 1,
            'first_error_at' => -1,
            'last_error_at' => 0,
        ];
        file_put_contents($file, json_encode($state));

        // 再次失败应重置时间为有效值
        AlertFilter::shouldAlert($key, true);

        $content = file_get_contents($file);
        $newState = json_decode($content, true);
        $this->assertGreaterThan(0, $newState['first_error_at']);
        $this->assertGreaterThan(0, $newState['last_error_at']);
    }

    public function testCorruptedJsonResetsToInitialState(): void
    {
        $key = $this->uniqueKey('corrupt_json');
        $file = APP_ROOT . '/tmp/alert_filter/counter_' . $key . '.json';
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // 写入损坏的 JSON
        file_put_contents($file, 'invalid json {');

        // 应从初始状态开始
        $this->assertFalse(AlertFilter::shouldAlert($key, true));
        $this->assertFalse(AlertFilter::shouldAlert($key, true));
        $this->assertTrue(AlertFilter::shouldAlert($key, true));
    }

    public function testNegativeAlertTimeIgnoresDedupWindow(): void
    {
        $key = $this->uniqueKey('negative_time');
        $file = APP_ROOT . '/tmp/alert_filter/alert_' . $key . '.json';
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // 写入非法时间值
        $state = [
            'last_alert_at' => -100,
            'alert_count' => 1,
        ];
        file_put_contents($file, json_encode($state));

        // 应忽略去重窗口，允许告警
        AlertFilter::shouldAlert($key, true);
        AlertFilter::shouldAlert($key, true);
        $this->assertTrue(AlertFilter::shouldAlert($key, true));
    }

    private function counterPath(string $key): string
    {
        return APP_ROOT . '/tmp/alert_filter/counter_' . $key . '.json';
    }

    private function alertPath(string $key): string
    {
        return APP_ROOT . '/tmp/alert_filter/alert_' . $key . '.json';
    }

    /** @return array<string,mixed> */
    private function readJsonFile(string $file): array
    {
        $state = json_decode((string) @file_get_contents($file), true);
        self::assertIsArray($state, 'state file must contain valid JSON: ' . basename($file));
        return $state;
    }

    private function seedCounter(string $key, int $count): void
    {
        $file = $this->counterPath($key);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, json_encode([
            'count' => $count,
            'first_error_at' => time(),
            'last_error_at' => time(),
        ]));
    }

    public function testKeyOfExactly100CharsIsAccepted(): void
    {
        $key = str_repeat('a', 100);
        $this->keys[] = $key;
        $this->assertFalse(AlertFilter::shouldAlert($key, true), '首次失败不告警但应累计');
        $this->assertFileExists($this->counterPath($key), '100 字符 key 应被接受并写入计数器');
    }

    public function testCounterDirectoryIsCreatedWhenMissing(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        $bak = $dir . '.phpunit_bak';
        $moved = is_dir($dir) && @rename($dir, $bak);
        $key = $this->uniqueKey('mkdir_counter');
        try {
            AlertFilter::shouldAlert($key, true);
            $this->assertFileExists($this->counterPath($key));
        } finally {
            @unlink($this->counterPath($key));
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            if ($moved) {
                @rename($bak, $dir);
            }
        }
    }

    public function testAlertDirectoryIsCreatedWhenMissing(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        $bak = $dir . '.phpunit_bak';
        $moved = is_dir($dir) && @rename($dir, $bak);
        $key = $this->uniqueKey('mkdir_alert');
        try {
            AlertFilter::shouldAlert($key, true);
            AlertFilter::shouldAlert($key, true);
            $this->assertTrue(AlertFilter::shouldAlert($key, true));
            $this->assertFileExists($this->alertPath($key));
        } finally {
            @unlink($this->counterPath($key));
            @unlink($this->alertPath($key));
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            if ($moved) {
                @rename($bak, $dir);
            }
        }
    }

    public function testCorruptCounterFileIsRewrittenAsCleanState(): void
    {
        $key = $this->uniqueKey('corrupt_shape');
        $file = $this->counterPath($key);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        // 长于正常 JSON 的垃圾：验证 ftruncate 真正截断，不留尾巴
        file_put_contents($file, 'invalid json {' . str_repeat('x', 300));

        AlertFilter::shouldAlert($key, true);

        $state = $this->readJsonFile($file);
        $this->assertSame(['count', 'first_error_at', 'last_error_at'], array_keys($state));
        $this->assertSame(1, $state['count']);
    }

    public function testValidFirstErrorAtIsPreserved(): void
    {
        $key = $this->uniqueKey('keep_time');
        $file = $this->counterPath($key);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, json_encode([
            'count' => 1,
            'first_error_at' => 1111111111,
            'last_error_at' => time(),
        ]));

        AlertFilter::shouldAlert($key, true);

        $state = $this->readJsonFile($file);
        $this->assertSame(1111111111, $state['first_error_at'], '合法 first_error_at 不应被重置');
    }

    public function testZeroFirstErrorAtIsReset(): void
    {
        $key = $this->uniqueKey('zero_time');
        $file = $this->counterPath($key);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, json_encode([
            'count' => 1,
            'first_error_at' => 0,
            'last_error_at' => time(),
        ]));

        AlertFilter::shouldAlert($key, true);

        $state = $this->readJsonFile($file);
        $this->assertGreaterThan(0, $state['first_error_at'], 'first_error_at=0 应被重置为当前时间');
    }

    public function testDedupWindowBoundaryAt300Seconds(): void
    {
        $key = $this->uniqueKey('dedup_edge');
        $alertFile = $this->alertPath($key);
        if (!is_dir(dirname($alertFile))) {
            mkdir(dirname($alertFile), 0755, true);
        }
        // 距上次告警恰好 300 秒 → 已出窗口，应允许再次告警
        file_put_contents($alertFile, json_encode(['last_alert_at' => time() - 300, 'alert_count' => 1]));
        $this->seedCounter($key, 2);

        $this->assertTrue(AlertFilter::shouldAlert($key, true), '300 秒边界应视为已出去重窗口');
    }

    public function testAlertCountIncrementsAcrossAlerts(): void
    {
        $key = $this->uniqueKey('alert_count');
        $alertFile = $this->alertPath($key);
        if (!is_dir(dirname($alertFile))) {
            mkdir(dirname($alertFile), 0755, true);
        }
        // 上次告警在 400 秒前（已出去重窗口），历史告警数为 5
        file_put_contents($alertFile, json_encode(['last_alert_at' => time() - 400, 'alert_count' => 5]));
        $this->seedCounter($key, 2);

        $this->assertTrue(AlertFilter::shouldAlert($key, true));

        $state = $this->readJsonFile($alertFile);
        $this->assertSame(6, $state['alert_count'], '告警次数应在历史值基础上 +1');
    }

    public function testAlertCountIsOneAfterFirstAlert(): void
    {
        $key = $this->uniqueKey('first_count');
        $this->seedCounter($key, 2);

        $this->assertTrue(AlertFilter::shouldAlert($key, true));

        $state = $this->readJsonFile($this->alertPath($key));
        $this->assertSame(1, $state['alert_count']);
    }

    public function testCorruptAlertFileCountsAsZeroHistory(): void
    {
        $key = $this->uniqueKey('corrupt_alert');
        $alertFile = $this->alertPath($key);
        if (!is_dir(dirname($alertFile))) {
            mkdir(dirname($alertFile), 0755, true);
        }
        file_put_contents($alertFile, 'garbage{{{');
        $this->seedCounter($key, 2);

        $this->assertTrue(AlertFilter::shouldAlert($key, true));

        $state = $this->readJsonFile($alertFile);
        $this->assertSame(1, $state['alert_count'], '损坏的告警文件应按 0 历史计数');
    }

    public function testCleanupBoundaryAtExactly24Hours(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $edge = $dir . '/phpunit_cleanup_edge_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($edge, '{}');
        // 恰好 86400 秒 → 未超过 24 小时，应保留
        touch($edge, time() - 86400);
        clearstatcache();
        try {
            AlertFilter::cleanup();
            self::assertFileExists($edge, 'mtime 恰好 24h 的文件应保留（>86400 才删）');
        } finally {
            @unlink($edge);
        }
    }

    /** 告警文件缺少 last_alert_at 时必须视为「不在去重窗口」而非继续读缺失键。 */
    public function testAlertFileMissingTimestampIsNotDeduped(): void
    {
        $key = $this->uniqueKey('missing_ts');
        $alertFile = $this->alertPath($key);
        if (!is_dir(dirname($alertFile))) {
            mkdir(dirname($alertFile), 0755, true);
        }
        file_put_contents($alertFile, json_encode(['other' => 1]));
        $this->seedCounter($key, 2);

        $this->assertTrue(
            AlertFilter::shouldAlert($key, true),
            '缺少 last_alert_at 的告警文件不应进入去重窗口，第 3 次失败必须告警'
        );
    }

    /** 告警文件含非良构数值 last_alert_at 时必须经 (int) 归一，不得直接进比较/减法。 */
    public function testNonNumericAlertTimestampIsNotDeduped(): void
    {
        $key = $this->uniqueKey('nonnumeric_ts');
        $alertFile = $this->alertPath($key);
        if (!is_dir(dirname($alertFile))) {
            mkdir(dirname($alertFile), 0755, true);
        }
        // '5abc'：(int) 归一为 5 → 超出窗口 → 正常告警；去掉强转会触发非良构数值减法
        file_put_contents($alertFile, json_encode(['last_alert_at' => '5abc']));
        $this->seedCounter($key, 2);

        $this->assertTrue(
            AlertFilter::shouldAlert($key, true),
            '非良构数值 last_alert_at 必须强转 int 后再比较（不告警才是回归）'
        );
    }

    /** 告警文件含非数值 alert_count 时必须按 0 历史计数而不是直接返回字符串。 */
    public function testNonNumericAlertCountReadsAsZero(): void
    {
        $key = $this->uniqueKey('nonnumeric_count');
        $alertFile = $this->alertPath($key);
        if (!is_dir(dirname($alertFile))) {
            mkdir(dirname($alertFile), 0755, true);
        }
        file_put_contents($alertFile, json_encode(['last_alert_at' => 1, 'alert_count' => 'abc']));
        $this->seedCounter($key, 2);

        $this->assertTrue(AlertFilter::shouldAlert($key, true));

        $state = $this->readJsonFile($alertFile);
        $this->assertSame(1, $state['alert_count'], '非数值 alert_count 应按 0 计数后 +1');
    }

    /** mtime 读取失败的目录项必须跳过而不是被当作「过期」删除。 */
    public function testCleanupSkipsEntriesWhoseMtimeCannotBeRead(): void
    {
        $dir = APP_ROOT . '/tmp/alert_filter';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $link = $dir . '/phpunit_cleanup_link_' . bin2hex(random_bytes(4)) . '.json';
        $target = $dir . '/phpunit_cleanup_gone_' . bin2hex(random_bytes(4)) . '.json';
        try {
            self::assertTrue(@symlink($target, $link), '需要能创建悬空符号链接以模拟 mtime 读取失败');
            clearstatcache();
            AlertFilter::cleanup();
            self::assertTrue(is_link($link), 'mtime 不可读的目录项必须跳过，不得删除');
        } finally {
            @unlink($link);
            @unlink($target);
        }
    }
}

<?php

use PHPUnit\Framework\TestCase;

/**
 * RateLimiter 文件后端 fail-close 契约。
 */
final class RateLimiterBackendTest extends TestCase
{
    private string $tmpDir = '';
    private string $originalStorageDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = APP_ROOT . '/tmp/rate_limiter_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir . '/logs');

        $this->originalStorageDir = $this->getRateLimiterStatic('storageDir');
        $this->setRateLimiterStatic('backendFailureCount', 0);
        $this->setRateLimiterStatic('lastCleanupAt', 0);
    }

    protected function tearDown(): void
    {
        $this->setRateLimiterStatic('storageDir', $this->originalStorageDir);
        $this->setRateLimiterStatic('backendFailureCount', 0);
        $this->setRateLimiterStatic('lastCleanupAt', 0);
        Logger::reset();

        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->removeTree($this->tmpDir);
        }
    }

    public function testFileBackendFailsClosedAfterConsecutiveOpenFailures(): void
    {
        $blocker = $this->tmpDir . '/not_a_directory';
        file_put_contents($blocker, 'block');
        $this->setRateLimiterStatic('storageDir', $blocker . '/');

        $this->assertTrue(RateLimiter::check('blocked-backend', 5, 60));
        $this->assertTrue(RateLimiter::check('blocked-backend', 5, 60));
        $this->assertFalse(RateLimiter::check('blocked-backend', 5, 60));
        $this->assertFalse(RateLimiter::check('blocked-backend', 5, 60));
    }

    public function testBackendFailureCounterResetsAfterSuccessfulFileAccess(): void
    {
        $blocker = $this->tmpDir . '/reset_blocker';
        file_put_contents($blocker, 'block');
        $this->setRateLimiterStatic('storageDir', $blocker . '/');

        $this->assertTrue(RateLimiter::check('reset-backend-fail-1', 5, 60));
        $this->assertTrue(RateLimiter::check('reset-backend-fail-2', 5, 60));

        $workingDir = $this->tmpDir . '/rate_limit/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $this->assertTrue(RateLimiter::check('reset-backend-success', 5, 60));

        $this->setRateLimiterStatic('storageDir', $blocker . '/');
        $this->assertTrue(RateLimiter::check('reset-backend-fail-3', 5, 60));
    }

    public function testCleanupIsThrottledByLastCleanupTime(): void
    {
        $workingDir = $this->tmpDir . '/cleanup/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);

        $oldFile = $workingDir . str_repeat('a', 32) . '.txt';
        file_put_contents($oldFile, '1|1');
        touch($oldFile, time() - 90000);
        $this->assertTrue(RateLimiter::check('cleanup-due', 5, 60));
        $this->assertFileDoesNotExist($oldFile);

        $throttledOldFile = $workingDir . str_repeat('b', 32) . '.txt';
        file_put_contents($throttledOldFile, '1|1');
        touch($throttledOldFile, time() - 90000);
        $this->setRateLimiterStatic('lastCleanupAt', time());
        $this->assertTrue(RateLimiter::check('cleanup-throttled', 5, 60));
        $this->assertFileExists($throttledOldFile);
    }

    public function testRetryAfterReportsTheRemainingFixedWindowWithoutChangingIt(): void
    {
        $workingDir = $this->tmpDir . '/retry_after/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $key = 'retry-after-window';
        $initial = (time() - 50) . '|20';
        file_put_contents($workingDir . md5($key) . '.txt', $initial);

        $wait = RateLimiter::retryAfterSeconds($key, 60);

        self::assertGreaterThanOrEqual(1, $wait);
        self::assertLessThanOrEqual(11, $wait);
        self::assertSame($initial, (string) file_get_contents($workingDir . md5($key) . '.txt'));
    }

    public function testFileBackendCleanupNoLongerUsesRandomChance(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/RateLimit/RateLimiter.php');

        $this->assertStringContainsString('fail-open', $source);
        $this->assertStringContainsString('fail-close', $source);
        $this->assertStringContainsString('cleanupIfDue', $source);
        $this->assertStringNotContainsString('random_int', $source);
    }

    // ── 变异测试补缺（2026-09-22 ledger core_modules_RateLimit_RateLimiter）──

    /**
     * 存储目录权限是安全基线：0750（属组可读进入、其他人全禁）。
     * 0751/0747 漂移会让限流状态文件可被其他用户遍历。
     */
    public function testCheckCreatesStorageDirectoryWithOwnerOnlyPermissions(): void
    {
        $newDir = $this->tmpDir . '/fresh_rate_limit/';
        $this->setRateLimiterStatic('storageDir', $newDir);
        $oldUmask = umask(0);
        try {
            $this->assertTrue(RateLimiter::check('perm-check', 5, 60));
        } finally {
            umask($oldUmask);
        }
        $this->assertSame(0750, fileperms($newDir) & 0777, '限流目录权限须为 0750');
    }

    /**
     * retryAfterSeconds 必须先 trim key 再定位文件——裸 key 与带空白 key
     * 指向同一限流桶；去掉 trim 会让前后带空格的调用静默穿透到空文件。
     */
    public function testRetryAfterTrimsKeyBeforeLocatingBucket(): void
    {
        $workingDir = $this->tmpDir . '/trim_key/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        file_put_contents($workingDir . md5('pad-key') . '.txt', time() . '|9');

        $wait = RateLimiter::retryAfterSeconds('  pad-key  ', 60);
        self::assertGreaterThanOrEqual(1, $wait, '带空白的 key 须 trim 后命中同一限流桶');
    }

    /**
     * window 下限钳位：window=0 须按 1s 窗口计算 retry-after，
     * `max(1, ...)` 漂移成 0/2 会让 wait 直接减 1 或加 1。
     */
    public function testRetryAfterClampsWindowToMinimumOneSecond(): void
    {
        $workingDir = $this->tmpDir . '/win_min/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $key = 'win-min';

        for ($i = 0; $i < 8; $i++) {
            $start = time();
            file_put_contents($workingDir . md5($key) . '.txt', $start . '|3');
            $wait = RateLimiter::retryAfterSeconds($key, 0);
            if (time() === $start) {
                self::assertSame(2, $wait, 'window=0 须钳到 1：wait = start+1+1-now = 2');
                return;
            }
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    /**
     * 不存在的限流文件返回 0 而非异常：fopen 失败后不得继续 flock(false)。
     */
    public function testRetryAfterReturnsZeroForMissingBucketFile(): void
    {
        $workingDir = $this->tmpDir . '/missing/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);

        self::assertSame(0, RateLimiter::retryAfterSeconds('no-such-key', 60));
    }

    /**
     * 单段损坏文件（无 `|` 分隔符）的容错路径：`isset($data[0])` 取首段
     * 当 startTime；改成 `isset($data[1])` 会把合法时间戳误判为 0。
     */
    public function testRetryAfterParsesSingleSegmentLegacyContent(): void
    {
        $workingDir = $this->tmpDir . '/single_seg/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $key = 'single-seg';

        for ($i = 0; $i < 8; $i++) {
            $start = time();
            file_put_contents($workingDir . md5($key) . '.txt', (string) $start);
            $wait = RateLimiter::retryAfterSeconds($key, 60);
            if (time() === $start) {
                self::assertSame(61, $wait, '单段时间戳内容须按 startTime=首段 解析');
                return;
            }
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    /**
     * 未来 startTime 容忍窗边界：+60s 内视为时钟漂移正常放行；
     * +61s 及以上视为异常数据返回 0。`> now+60` 边界与 `||` 短路都是契约。
     */
    public function testRetryAfterFutureStartTimeToleranceBoundary(): void
    {
        $workingDir = $this->tmpDir . '/future_ts/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $file = $workingDir . md5('future') . '.txt';

        for ($i = 0; $i < 8; $i++) {
            $now = time();
            file_put_contents($file, ($now + 60) . '|9');
            $wait = RateLimiter::retryAfterSeconds('future', 60);
            if (time() === $now) {
                self::assertSame(121, $wait, 'startTime=now+60 须放行（容忍时钟漂移）');
                file_put_contents($file, ($now + 61) . '|9');
                self::assertSame(0, RateLimiter::retryAfterSeconds('future', 60),
                    'startTime=now+61 须视为异常数据返回 0');
                return;
            }
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    /**
     * 已过期窗口的状态文件 wait 恒为 0：`max(0, ...)` 下限是契约，
     * 漂移成 -1/1 会返回负值或虚构 1s 等待。
     */
    public function testRetryAfterReturnsZeroWhenWindowFullyElapsed(): void
    {
        $workingDir = $this->tmpDir . '/elapsed/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $key = 'elapsed';
        file_put_contents($workingDir . md5($key) . '.txt', (time() - 65) . '|9');

        self::assertSame(0, RateLimiter::retryAfterSeconds($key, 60));
    }

    /**
     * wait 公式是 `startTime + window + 1 - now`：窗口尾部下一秒解禁。
     * `+1`→`-1` 会让 wait 缩短 2s。
     */
    public function testRetryAfterWaitFormulaIncludesBoundarySecond(): void
    {
        $workingDir = $this->tmpDir . '/formula/';
        mkdir($workingDir, 0775, true);
        $this->setRateLimiterStatic('storageDir', $workingDir);
        $key = 'formula';

        for ($i = 0; $i < 8; $i++) {
            $start = time();
            file_put_contents($workingDir . md5($key) . '.txt', $start . '|9');
            $wait = RateLimiter::retryAfterSeconds($key, 60);
            if (time() === $start) {
                self::assertSame(61, $wait, 'wait = start+window+1-now');
                return;
            }
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    /**
     * 后端失败日志是安全可观测契约：必须带 [RateLimiter] 前缀、
     * fail-open/fail-close 模式标记与连续失败计数。前两次 fail-open，
     * 第三次起 fail-close。
     */
    public function testBackendFailureLogRecordsModeAndConsecutiveCount(): void
    {
        $blocker = $this->tmpDir . '/log_blocker';
        file_put_contents($blocker, 'block');
        $this->setRateLimiterStatic('storageDir', $blocker . '/');

        RateLimiter::check('log-fail', 5, 60);
        $content = (string) file_get_contents($this->tmpDir . '/logs/security.log');
        $this->assertStringContainsString('[RateLimiter]', $content);
        $this->assertStringContainsString('fail-open', $content);
        $this->assertStringContainsString('consecutive_failures=1', $content);

        RateLimiter::check('log-fail', 5, 60);
        RateLimiter::check('log-fail', 5, 60);
        $content = (string) file_get_contents($this->tmpDir . '/logs/security.log');
        $this->assertStringContainsString('fail-close', $content);
        $this->assertStringContainsString('consecutive_failures=3', $content);
    }

    private function setRateLimiterStatic(string $name, $value): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, $name));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, $value);
    }

    private function getRateLimiterStatic(string $name)
    {
        $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, $name));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        return $property->getValue();
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                $this->removeTree($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }
}

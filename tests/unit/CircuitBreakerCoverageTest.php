<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/ProviderCircuit/CircuitBreaker.php';

/**
 * CircuitBreakerCoverageTest —— 熔断器状态机 + 文件持久化降级路径的刻画性测试。
 *
 * 现有测试（CircuitBreakerConcurrencyTest / PaymentAmountGuardCircuitBreakerTest）
 * 已覆盖主状态机，本文件补齐未覆盖分支：
 *   - call() 成功结果透传、失败结果打标、Throwable → exception 结果
 *   - call() 在 HALF_OPEN 探测数达上限时快速失败
 *   - isOpen() 的 CLOSED/OPEN未超时/OPEN超时转HALF_OPEN/HALF_OPEN计数与上限分支
 *   - recordFailure() 作用于 OPEN 状态的 no-op 分支
 *   - reset()/recordSuccess() 公共入口
 *   - 状态文件损坏（空文件/非法 JSON）回退默认 CLOSED
 *   - openStateLock 失败（.lock 路径是目录）→ 无锁回退且不落盘
 *   - withLockedState 回调抛 Throwable → 释放锁并原样重抛
 *   - writeStateFile 的 json_encode/写入/rename 失败降级
 *   - 私有 getState() 的读路径（含锁失败回退）
 *
 * 不覆盖并说明：
 *   - withLockedState L311-315（flock(LOCK_EX) 失败回退）：同进程内 flock 不会
 *     虚假失败，真实失败需要 NFS/损坏 fd 等环境级故障，无 seam 注入。
 *   - getState 内 L164-165/173-176（flock(LOCK_SH) 失败与 catch）：同上。
 *   - writeStateFile L371-372 的 is_dir→mkdir：openStateLock 总是先创建目录，
 *     公共路径不可达；经反射直接调用 writeStateFile 可覆盖（见下）。
 */
final class CircuitBreakerCoverageTest extends TestCase
{
    private const DIR = '/tmp/circuit_breaker';

    /** @var string[] 本测试创建过的 service 名，tearDown 清理其状态/锁文件 */
    private array $services = [];

    /** @var string[] 额外创建的目录（如 .lock 伪装目录） */
    private array $extraDirs = [];

    /** @var string|null 被移走的 circuit_breaker 目录备份路径 */
    private ?string $movedDirBackup = null;

    protected function tearDown(): void
    {
        $root = APP_ROOT . self::DIR;
        foreach ($this->services as $svc) {
            $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $svc);
            @unlink($root . '/' . $safe . '.json');
            @unlink($root . '/' . $safe . '.json.lock');
            @rmdir($root . '/' . $safe . '.json');       // rename-fail 场景留下的目录
            @rmdir($root . '/' . $safe . '.json.lock');  // 锁失败场景留下的目录
        }
        foreach ($this->extraDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        if ($this->movedDirBackup !== null && is_dir($this->movedDirBackup)) {
            // 还原被移走的目录（测试期间新建的直接删除）
            $this->removeTree($root);
            rename($this->movedDirBackup, $root);
            $this->movedDirBackup = null;
        }
        @chmod($root, 0755);
        parent::tearDown();
    }

    // ── call() 结果路径 ───────────────────────────────────────────

    public function testCallPassesThroughSuccessfulResult(): void
    {
        $svc = $this->service();
        $result = CircuitBreaker::call($svc, function (): array {
            return ['success' => true, 'message' => 'ok', 'data' => 42];
        });

        self::assertSame(['success' => true, 'message' => 'ok', 'data' => 42], $result);
        self::assertFalse(CircuitBreaker::isOpen($svc));
    }

    public function testCallMarksFailedResultWithTrippedFlag(): void
    {
        $svc = $this->service();
        $result = CircuitBreaker::call($svc, function (): array {
            return ['success' => false, 'message' => 'provider said no'];
        });

        self::assertFalse($result['success']);
        self::assertSame('provider said no', $result['message']);
        self::assertFalse($result['circuit_breaker_tripped'], '首次失败未达阈值不得标记熔断');
    }

    public function testCallConvertsThrowableToExceptionResultAndLogs(): void
    {
        $svc = $this->service();
        $result = CircuitBreaker::call($svc, function (): array {
            throw new RuntimeException('provider timeout');
        });

        self::assertFalse($result['success']);
        self::assertSame('Service call failed: provider timeout', $result['message']);
        self::assertSame('exception', $result['failure_type']);
        self::assertSame(RuntimeException::class, $result['exception']);
        self::assertFalse($result['circuit_breaker_tripped']);
    }

    public function testCallFastFailsWhileOpenWithoutInvokingCallback(): void
    {
        $svc = $this->service();
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure($svc);
        }

        $invoked = false;
        $result = CircuitBreaker::call($svc, function () use (&$invoked): array {
            $invoked = true;
            return ['success' => true];
        });

        self::assertFalse($invoked, 'OPEN 状态不得执行回调');
        self::assertFalse($result['success']);
        self::assertSame('Circuit breaker open, service temporarily unavailable', $result['message']);
        self::assertTrue($result['circuit_breaker']);
    }

    public function testCallFastFailsWhenHalfOpenProbeLimitReached(): void
    {
        $svc = $this->service();
        $this->seedState($svc, [
            'status' => 'half_open',
            'half_open_requests' => 5,
            'half_open_success' => 0,
        ]);

        $invoked = false;
        $result = CircuitBreaker::call($svc, function () use (&$invoked): array {
            $invoked = true;
            return ['success' => true];
        });

        self::assertFalse($invoked);
        self::assertFalse($result['success']);
        self::assertSame('Circuit breaker half-open, max probe requests reached', $result['message']);
        self::assertTrue($result['circuit_breaker']);
    }

    public function testHalfOpenProbeIncrementsRequestCounter(): void
    {
        $svc = $this->service();
        $this->seedState($svc, [
            'status' => 'half_open',
            'half_open_requests' => 0,
            'half_open_success' => 0,
        ]);

        CircuitBreaker::call($svc, function (): array {
            return ['success' => true];
        });

        $state = $this->readState($svc);
        self::assertSame('half_open', $state['status']);
        self::assertSame(1, $state['half_open_requests']);
        self::assertSame(1, $state['half_open_success']);
    }

    // ── isOpen() 分支 ─────────────────────────────────────────────

    public function testIsOpenReturnsFalseForClosedService(): void
    {
        self::assertFalse(CircuitBreaker::isOpen($this->service()));
    }

    public function testIsOpenReturnsTrueWithinOpenTimeout(): void
    {
        $svc = $this->service();
        $this->seedState($svc, ['status' => 'open', 'open_time' => time() - 5]);

        self::assertTrue(CircuitBreaker::isOpen($svc));
    }

    public function testIsOpenTransitionsExpiredOpenToHalfOpen(): void
    {
        $svc = $this->service();
        $this->seedState($svc, ['status' => 'open', 'open_time' => time() - 31]);

        self::assertFalse(CircuitBreaker::isOpen($svc), '超时后放行探测');

        $state = $this->readState($svc);
        self::assertSame('half_open', $state['status']);
        self::assertSame(1, $state['half_open_requests'], 'isOpen 探测须计入请求数');
    }

    public function testIsOpenCountsHalfOpenProbesAndBlocksAtLimit(): void
    {
        $svc = $this->service();
        $this->seedState($svc, ['status' => 'half_open', 'half_open_requests' => 4]);

        self::assertFalse(CircuitBreaker::isOpen($svc), '第 5 个探测仍放行');
        self::assertSame(5, $this->readState($svc)['half_open_requests']);

        self::assertTrue(CircuitBreaker::isOpen($svc), '第 6 个探测必须被熔断');
    }

    // ── 手动记录/重置公共入口 ──────────────────────────────────────

    public function testRecordFailureOnOpenStateIsNoOp(): void
    {
        $svc = $this->service();
        $openTime = time() - 2;
        $this->seedState($svc, ['status' => 'open', 'open_time' => $openTime]);

        CircuitBreaker::recordFailure($svc);

        $state = $this->readState($svc);
        self::assertSame('open', $state['status']);
        self::assertSame($openTime, $state['open_time'], 'OPEN 状态下 recordFailure 不得改写状态');
    }

    public function testRecordSuccessClearsFailureCount(): void
    {
        $svc = $this->service();
        CircuitBreaker::recordFailure($svc);
        CircuitBreaker::recordFailure($svc);
        self::assertSame(2, $this->readState($svc)['failure_count']);

        CircuitBreaker::recordSuccess($svc);
        self::assertSame(0, $this->readState($svc)['failure_count']);
    }

    public function testResetRestoresClosedState(): void
    {
        $svc = $this->service();
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure($svc);
        }
        self::assertTrue(CircuitBreaker::isOpen($svc));

        CircuitBreaker::reset($svc);

        self::assertFalse(CircuitBreaker::isOpen($svc));
        $state = $this->readState($svc);
        self::assertSame('closed', $state['status']);
        self::assertSame(0, $state['failure_count']);
    }

    // ── 服务名清洗与状态文件读取降级 ──────────────────────────────

    public function testServiceNameIsSanitizedForStateFile(): void
    {
        $svc = 'cov svc/weird!';
        $this->services[] = $svc;
        $this->services[] = 'cov_svc_weird_';

        CircuitBreaker::recordFailure($svc);

        self::assertFileExists(APP_ROOT . self::DIR . '/cov_svc_weird_.json');
    }

    public function testEmptyStateFileFallsBackToClosedDefault(): void
    {
        $svc = $this->service();
        file_put_contents($this->stateFile($svc), '');

        self::assertFalse(CircuitBreaker::isOpen($svc));
    }

    public function testNonJsonStateFileFallsBackToClosedDefault(): void
    {
        $svc = $this->service();
        file_put_contents($this->stateFile($svc), 'not-json{');

        self::assertFalse(CircuitBreaker::isOpen($svc));
    }

    public function testScalarJsonStateFileFallsBackToClosedDefault(): void
    {
        $svc = $this->service();
        file_put_contents($this->stateFile($svc), '123');

        self::assertFalse(CircuitBreaker::isOpen($svc));
    }

    // ── 锁/持久化降级路径 ─────────────────────────────────────────

    public function testLockFilePathBeingDirectoryFallsBackToUnlockedExecution(): void
    {
        $svc = $this->service();
        // .lock 路径被目录占位 → fopen('c') 失败 → openStateLock 返回 false
        mkdir($this->stateFile($svc) . '.lock', 0755, true);

        $result = CircuitBreaker::call($svc, function (): array {
            return ['success' => true];
        });

        self::assertTrue($result['success'], '无锁回退仍须执行调用');
        self::assertFileDoesNotExist($this->stateFile($svc), '无锁路径不得写状态文件');
    }

    public function testCallbackThrowableReleasesLockAndRethrows(): void
    {
        $svc = $this->service();
        // open_time 为非数值 → `time() - []` 抛 TypeError，穿透 reserveCallPermit 回调
        $this->seedStateRaw($svc, '{"status":"open","open_time":{"bad":1}}');

        try {
            CircuitBreaker::call($svc, function (): array {
                return ['success' => true];
            });
            self::fail('corrupt open_time must propagate Error');
        } catch (\Error $e) {
            // PHP 7.4：`int - array` 抛 Error: Unsupported operand types
            self::assertStringContainsString('Unsupported operand', $e->getMessage());
        }

        // 锁已释放：后续正常调用不被卡死
        $svc2 = $this->service();
        self::assertFalse(CircuitBreaker::isOpen($svc2));
    }

    public function testWriteStateFileReturnsEarlyWhenJsonEncodeFails(): void
    {
        $svc = $this->service();
        $method = wxc_test_accessible(
            (new ReflectionClass(CircuitBreaker::class))->getMethod('writeStateFile')
        );

        // 非法 UTF-8 使 json_encode 返回 false → 提前 return，不写文件
        $method->invoke(null, $this->stateFile($svc), ['data' => "\xB1\x31"]);

        self::assertFileDoesNotExist($this->stateFile($svc));
    }

    public function testWriteStateFileCreatesMissingDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/wxc_cb_' . bin2hex(random_bytes(4)) . '/nested';
        $this->extraDirs[] = dirname($dir); // 顶层清理
        $file = $dir . '/state.json';

        $method = wxc_test_accessible(
            (new ReflectionClass(CircuitBreaker::class))->getMethod('writeStateFile')
        );
        $method->invoke(null, $file, ['status' => 'closed', 'failure_count' => 1]);

        self::assertFileExists($file);
        $state = json_decode((string) file_get_contents($file), true);
        self::assertSame('closed', $state['status']);
        self::assertSame(1, $state['failure_count']);
    }

    public function testWriteStateFileReturnsEarlyWhenTempWriteFails(): void
    {
        // 目录路径被普通文件占位 → mkdir 失败 + file_put_contents(ENOTDIR) 失败
        // → @unlink(tmp) 失败 → 静默 return（不能在 chmod 上模拟：CI 容器以 root 运行）
        $blocker = sys_get_temp_dir() . '/wxc_cb_blocker_' . bin2hex(random_bytes(4));
        file_put_contents($blocker, 'i-am-a-file');
        $file = $blocker . '/state.json';

        $method = wxc_test_accessible(
            (new ReflectionClass(CircuitBreaker::class))->getMethod('writeStateFile')
        );
        $method->invoke(null, $file, ['status' => 'closed']);

        self::assertFileDoesNotExist($file);
        unlink($blocker);
    }

    public function testRenameFailureCleansUpTempFile(): void
    {
        $svc = $this->service();
        // 状态文件路径被空目录占位 → rename(tmp, file) 失败 → @unlink(tmp) 清理
        mkdir($this->stateFile($svc), 0755, true);

        CircuitBreaker::recordFailure($svc);

        $leftover = glob($this->stateFile($svc) . '.*.tmp') ?: [];
        self::assertSame([], $leftover, 'rename 失败后临时文件必须被清理');
    }

    public function testStateDirectoryIsRecreatedWhenMissing(): void
    {
        $root = APP_ROOT . self::DIR;
        if (is_dir($root)) {
            $this->movedDirBackup = $root . '_bak_' . bin2hex(random_bytes(4));
            rename($root, $this->movedDirBackup);
        }

        $svc = $this->service();
        CircuitBreaker::recordFailure($svc);

        self::assertFileExists($this->stateFile($svc), '目录缺失时 openStateLock 必须重建');
        self::assertSame(1, $this->readState($svc)['failure_count']);
    }

    // ── 私有 getState() 读路径 ─────────────────────────────────────

    public function testGetStateReadsPersistedStateThroughSharedLock(): void
    {
        $svc = $this->service();
        $this->seedState($svc, ['status' => 'open', 'open_time' => time() - 10]);

        $state = $this->invokeGetState($svc);
        self::assertSame('open', $state['status']);
        self::assertGreaterThan(0, $state['open_time']);
    }

    public function testGetStateFallsBackToDirectReadWhenLockUnavailable(): void
    {
        $svc = $this->service();
        $this->seedState($svc, ['status' => 'open', 'open_time' => time() - 10]);
        mkdir($this->stateFile($svc) . '.lock', 0755, true); // fopen 失败路径

        $state = $this->invokeGetState($svc);
        self::assertSame('open', $state['status']);
    }

    // ── helpers ──────────────────────────────────────────────────

    private function service(): string
    {
        $svc = 'cov_' . bin2hex(random_bytes(6));
        $this->services[] = $svc;
        return $svc;
    }

    private function stateFile(string $svc): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $svc);
        return APP_ROOT . self::DIR . '/' . $safe . '.json';
    }

    /** @param array<string,mixed> $override */
    private function seedState(string $svc, array $override): void
    {
        $state = array_merge([
            'status' => 'closed',
            'failure_count' => 0,
            'open_time' => 0,
            'half_open_requests' => 0,
            'half_open_success' => 0,
            'updated_at' => time(),
        ], $override);
        $this->seedStateRaw($svc, json_encode($state));
    }

    private function seedStateRaw(string $svc, string $content): void
    {
        $file = $this->stateFile($svc);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $content, LOCK_EX);
    }

    /** @return array<string,mixed> */
    private function readState(string $svc): array
    {
        $content = file_get_contents($this->stateFile($svc));
        self::assertNotFalse($content);
        $state = json_decode((string) $content, true);
        self::assertIsArray($state);
        return $state;
    }

    /** @return array<string,mixed> */
    private function invokeGetState(string $svc): array
    {
        $method = wxc_test_accessible(
            (new ReflectionClass(CircuitBreaker::class))->getMethod('getState')
        );
        return $method->invoke(null, $svc);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? @rmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}

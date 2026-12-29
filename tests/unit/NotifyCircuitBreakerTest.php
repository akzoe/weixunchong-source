<?php

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/NotifyCircuit/NotifyCircuitBreaker.php';
require_once APP_ROOT . '/tests/support/InMemoryCircuitStateStore.php';

final class NotifyCircuitBreakerTest extends TestCase
{
    private const SCOPE = 'test_wechat_pay';

    protected function setUp(): void
    {
        parent::setUp();
        InMemoryCircuitStateStore::resetAll();
    }

    // ── recordTemporaryError ──

    public function testRecordTemporaryErrorReturnsFalseOnFirstCall(): void
    {
        $breaker = new NotifyCircuitBreaker(new InMemoryCircuitStateStore());
        $triggered = $breaker->recordTemporaryError(self::SCOPE);
        // count=1, threshold=10 → 1 < 10 → not triggered yet
        $this->assertFalse($triggered);
        $this->assertSame(1, $breaker->readState(self::SCOPE)['count']);
    }

    public function testRecordTemporaryErrorIncrementsCount(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        for ($i = 1; $i <= 9; $i++) {
            $triggered = $breaker->recordTemporaryError(self::SCOPE);
            $this->assertFalse($triggered);
            $this->assertSame($i, $breaker->readState(self::SCOPE)['count']);
        }
    }

    public function testRecordTemporaryErrorTriggersOnTenth(): void
    {
        $breaker = new NotifyCircuitBreaker(new InMemoryCircuitStateStore());
        for ($i = 1; $i <= 9; $i++) {
            $breaker->recordTemporaryError(self::SCOPE);
        }
        $triggered = $breaker->recordTemporaryError(self::SCOPE);
        $this->assertTrue($triggered);
        $this->assertSame(10, $breaker->readState(self::SCOPE)['count']);
    }

    public function testConcurrentTemporaryErrorsDoNotLoseAnIncrement(): void
    {
        $store = new InterleavingCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);

        $this->assertFalse($breaker->recordTemporaryError(self::SCOPE));
        $this->assertFalse($breaker->recordTemporaryError(self::SCOPE));

        $this->assertSame(2, $breaker->readState(self::SCOPE)['count']);
    }

    // ── shouldBreak ──

    public function testShouldBreakFalseWhenNoErrors(): void
    {
        $breaker = new NotifyCircuitBreaker(new InMemoryCircuitStateStore());
        $this->assertFalse($breaker->shouldBreak(self::SCOPE));
    }

    public function testShouldBreakTrueWhenCountAtThreshold(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        for ($i = 0; $i < 10; $i++) {
            $breaker->recordTemporaryError(self::SCOPE);
        }
        $this->assertTrue($breaker->shouldBreak(self::SCOPE));
    }

    public function testShouldBreakFalseWhenCountBelowThreshold(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        for ($i = 0; $i < 9; $i++) {
            $breaker->recordTemporaryError(self::SCOPE);
        }
        $this->assertFalse($breaker->shouldBreak(self::SCOPE));
    }

    // ── reset ──

    public function testResetClearsCountToZero(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        for ($i = 0; $i < 10; $i++) {
            $breaker->recordTemporaryError(self::SCOPE);
        }
        $this->assertTrue($breaker->shouldBreak(self::SCOPE));

        $breaker->reset(self::SCOPE);
        $this->assertFalse($breaker->shouldBreak(self::SCOPE));
        $this->assertSame(0, $breaker->readState(self::SCOPE)['count']);
    }

    // ── readState ──

    public function testReadStateReturnsDefaultOnFreshScope(): void
    {
        $breaker = new NotifyCircuitBreaker(new InMemoryCircuitStateStore());
        $state = $breaker->readState('brand_new_scope');
        $this->assertArrayHasKey('count', $state);
        $this->assertArrayHasKey('window_start', $state);
        $this->assertSame(0, $state['count']);
    }

    public function testReadStateReflectsCurrentCount(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        $breaker->recordTemporaryError(self::SCOPE);
        $breaker->recordTemporaryError(self::SCOPE);
        $breaker->recordTemporaryError(self::SCOPE);
        $state = $breaker->readState(self::SCOPE);
        $this->assertSame(3, $state['count']);
    }

    public function testShouldBreakDoesNotUpdateCurrentState(): void
    {
        $store = new CountingCircuitStateStore(['count' => 9, 'window_start' => time()]);

        self::assertFalse((new NotifyCircuitBreaker($store))->shouldBreak(self::SCOPE));
        self::assertSame(0, $store->updateCount());
    }

    public function testShouldBreakResetsExpiredStateWithOneUpdate(): void
    {
        $store = new CountingCircuitStateStore(['count' => 10, 'window_start' => time() - 301]);

        self::assertFalse((new NotifyCircuitBreaker($store))->shouldBreak(self::SCOPE));
        self::assertSame(1, $store->updateCount());
        self::assertSame(0, $store->read(self::SCOPE)['count']);
    }

    // ── scope isolation ──

    public function testScopesAreIndependent(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        for ($i = 0; $i < 10; $i++) {
            $breaker->recordTemporaryError('scope_a');
        }
        $breaker->recordTemporaryError('scope_b');
        $this->assertTrue($breaker->shouldBreak('scope_a'));
        $this->assertFalse($breaker->shouldBreak('scope_b'));
    }

    // ── integration: 4 scopes used in PaymentNotifyController ──

    public function testAllFourControllerScopesWork(): void
    {
        $store = new InMemoryCircuitStateStore();
        $breaker = new NotifyCircuitBreaker($store);
        $scopes = ['wechat_pay', 'alipay_pay', 'wechat_refund', 'alipay_refund'];
        foreach ($scopes as $scope) {
            $this->assertFalse($breaker->shouldBreak($scope));
            $breaker->recordTemporaryError($scope);
            $this->assertSame(1, $breaker->readState($scope)['count']);
        }
    }

    public function testFileAdapterCountsConcurrentTemporaryErrorsExactly(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl and posix are required for the concurrency regression test.');
        }

        $root = sys_get_temp_dir() . '/wxc_notify_circuit_' . bin2hex(random_bytes(4));
        $scope = 'notify_concurrency';
        $stateFile = $root . '/tmp/notify_circuit_breaker_' . $scope . '.json';
        $startFile = $root . '/start.flag';
        $errorFile = $root . '/workers.log';
        $workers = 20;
        $children = [];
        $statuses = [];
        $forkError = '';
        self::assertTrue(mkdir($root, 0755, true));

        try {
            for ($i = 0; $i < $workers; $i++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $forkError = 'pcntl_fork failed';
                    break;
                }
                if ($pid === 0) {
                    try {
                        $deadline = microtime(true) + 5.0;
                        while (!is_file($startFile)) {
                            if (microtime(true) > $deadline) {
                                throw new RuntimeException('Timed out waiting for start flag.');
                            }
                            usleep(1000);
                        }
                        NotifyCircuitBreaker::forStateRoot($root)->recordTemporaryError($scope);
                        exit(0);
                    } catch (Throwable $e) {
                        file_put_contents($errorFile, get_class($e) . ': ' . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
                        exit(1);
                    }
                }
                $children[] = $pid;
            }

            file_put_contents($startFile, 'go', LOCK_EX);
            $deadline = microtime(true) + 10.0;
            foreach ($children as $index => $pid) {
                $status = 0;
                if (!$this->waitForChild($pid, $status, $deadline)) {
                    $forkError = 'Timed out waiting for worker ' . $pid;
                    break;
                }
                $statuses[] = $status;
                unset($children[$index]);
            }

            self::assertSame('', $forkError);
            self::assertCount($workers, $statuses);
            foreach ($statuses as $status) {
                self::assertTrue(pcntl_wifexited($status));
                self::assertSame(0, pcntl_wexitstatus($status), (string) @file_get_contents($errorFile));
            }

            $state = NotifyCircuitBreaker::forStateRoot($root)->readState($scope);
            self::assertSame($workers, $state['count']);
            self::assertIsArray(json_decode((string) file_get_contents($stateFile), true));
        } finally {
            if (!is_file($startFile)) {
                @file_put_contents($startFile, 'stop', LOCK_EX);
            }
            foreach ($children as $pid) {
                $status = 0;
                if (!$this->waitForChild($pid, $status, microtime(true) + 2.0)) {
                    $this->terminateChild($pid);
                    $this->waitForChild($pid, $status, microtime(true) + 2.0);
                }
            }
            $this->removeDirectory($root);
        }
    }

    public function testFileAdapterRepairsCorruptStateDuringReset(): void
    {
        $root = sys_get_temp_dir() . '/wxc_notify_circuit_' . bin2hex(random_bytes(4));
        $scope = 'notify_corrupt_state';
        $statePath = $root . '/tmp/notify_circuit_breaker_' . $scope . '.json';
        self::assertTrue(mkdir(dirname($statePath), 0755, true));
        file_put_contents($statePath, '{broken');

        try {
            NotifyCircuitBreaker::forStateRoot($root)->reset($scope);

            $state = NotifyCircuitBreaker::forStateRoot($root)->readState($scope);
            $persisted = json_decode((string) file_get_contents($statePath), true);
            self::assertIsArray($persisted);
            self::assertSame(0, $persisted['count']);
            self::assertSame($state['window_start'], $persisted['window_start']);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testFileAdapterFailsClosedWhenAtomicRenameCannotPersist(): void
    {
        $root = sys_get_temp_dir() . '/wxc_notify_circuit_' . bin2hex(random_bytes(4));
        $scope = 'notify_write_failure';
        $statePath = $root . '/tmp/notify_circuit_breaker_' . $scope . '.json';
        self::assertTrue(mkdir($statePath, 0755, true));

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Notify circuit state persistence failed');
            NotifyCircuitBreaker::forStateRoot($root)->recordTemporaryError($scope);
        } finally {
            $this->removeDirectory($root);
        }
    }

    private function waitForChild(int $pid, int &$status, float $deadline): bool
    {
        do {
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid) {
                return true;
            }
            if ($waited === -1 && pcntl_get_last_error() !== PCNTL_EINTR) {
                return false;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function terminateChild(int $pid): void
    {
        @posix_kill($pid, SIGTERM);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            $item->isDir() ? @rmdir($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}

final class CountingCircuitStateStore implements CircuitStateStore
{
    /** @var array{count:int,window_start:int} */
    private array $state;
    private int $updates = 0;

    /** @param array{count:int,window_start:int} $state */
    public function __construct(array $state)
    {
        $this->state = $state;
    }

    public function read(string $scope): array
    {
        unset($scope);
        return $this->state;
    }

    public function update(string $scope, callable $mutator): array
    {
        unset($scope);
        $this->updates++;
        $this->state = $mutator($this->state);
        return $this->state;
    }

    public function updateCount(): int
    {
        return $this->updates;
    }
}

final class InterleavingCircuitStateStore implements CircuitStateStore
{
    /** @var array{count:int,window_start:int} */
    private array $state;
    /** @var array{count:int,window_start:int} */
    private array $initialSnapshot;
    private int $readCount = 0;

    public function __construct()
    {
        $this->state = ['count' => 0, 'window_start' => time()];
        $this->initialSnapshot = $this->state;
    }

    public function read(string $scope): array
    {
        unset($scope);
        $this->readCount++;
        return $this->readCount <= 2 ? $this->initialSnapshot : $this->state;
    }

    /** @return array{count:int,window_start:int} */
    public function update(string $scope, callable $mutator): array
    {
        unset($scope);
        $this->state = $mutator($this->state);
        $this->readCount = 2;
        return $this->state;
    }
}

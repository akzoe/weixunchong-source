<?php

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/ProviderCircuit/CircuitBreaker.php';

final class CircuitBreakerConcurrencyTest extends TestCase
{
    private const SERVICE = 'phpunit_half_open_concurrency';
    private const WORKERS = 20;
    private const HALF_OPEN_MAX_REQUESTS = 5;

    /** @var string */
    private $probeFile;

    /** @var string */
    private $startFile;

    /** @var string */
    private $errorFile;

    protected function setUp(): void
    {
        parent::setUp();

        $token = bin2hex(random_bytes(4));
        $this->probeFile = APP_ROOT . '/tmp/circuit_breaker_probe_' . $token . '.log';
        $this->startFile = APP_ROOT . '/tmp/circuit_breaker_start_' . $token . '.flag';
        $this->errorFile = APP_ROOT . '/tmp/circuit_breaker_error_' . $token . '.log';

        $this->cleanupRuntimeFiles();
        @unlink($this->stateFile());
        @unlink($this->stateFile() . '.lock');
    }

    protected function tearDown(): void
    {
        $this->cleanupRuntimeFiles();
        @unlink($this->stateFile());
        @unlink($this->stateFile() . '.lock');

        parent::tearDown();
    }

    public function testConcurrentHalfOpenCallsDoNotAdmitMoreThanProbeLimitAndKeepValidJson(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            self::markTestSkipped('pcntl is required for the concurrency regression test.');
        }

        $this->seedExpiredOpenState();

        $children = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'pcntl_fork failed');

            if ($pid === 0) {
                $this->runProbeWorker();
                exit(0);
            }

            $children[] = $pid;
        }

        file_put_contents($this->startFile, 'go', LOCK_EX);

        foreach ($children as $pid) {
            $status = 0;
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status), 'worker did not exit normally');
            $this->assertSame(0, pcntl_wexitstatus($status), $this->workerErrors());
        }

        $admitted = is_file($this->probeFile)
            ? count(file($this->probeFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))
            : 0;

        $this->assertLessThanOrEqual(
            self::HALF_OPEN_MAX_REQUESTS,
            $admitted,
            'Concurrent half-open callers must not execute more probes than the configured limit.'
        );

        $content = file_get_contents($this->stateFile());
        $this->assertNotFalse($content);

        $decoded = json_decode($content, true);
        $this->assertSame(JSON_ERROR_NONE, json_last_error(), 'Circuit breaker state file must remain valid JSON.');
        $this->assertIsArray($decoded);
    }

    /**
     * OPEN 状态在 elapsed == TIMEOUT_SECONDS(30) 边界即转入 HALF_OPEN——
     * `>=` 是契约：变异成 `>` 会让恰好 30s 的请求仍被熔断。
     */
    public function testOpenStateTransitionsToHalfOpenAtExactTimeoutBoundary(): void
    {
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE);
        }

        $state = json_decode((string) file_get_contents($this->stateFile()), true);
        $this->assertIsArray($state);
        $this->assertSame('open', $state['status']);

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $openTime = time() - 30;
            $state['open_time'] = $openTime;
            file_put_contents($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
            $isOpen = CircuitBreaker::isOpen(self::SERVICE);
            if (time() - $openTime === 30) {
                self::assertFalse($isOpen, 'elapsed==30 必须转入 HALF_OPEN 放行首个探测');
                $after = json_decode((string) file_get_contents($this->stateFile()), true);
                self::assertSame('half_open', $after['status'], '边界时刻状态须写入 half_open');
                return;
            }
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    private function seedExpiredOpenState(): void
    {
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure(self::SERVICE);
        }

        $state = json_decode((string) file_get_contents($this->stateFile()), true);
        $this->assertIsArray($state);
        $state['open_time'] = time() - 31;

        file_put_contents($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private function runProbeWorker(): void
    {
        try {
            $deadline = microtime(true) + 5.0;
            while (!is_file($this->startFile)) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Timed out waiting for start flag.');
                }
                usleep(1000);
            }

            CircuitBreaker::call(self::SERVICE, function (): array {
                file_put_contents($this->probeFile, getmypid() . "\n", FILE_APPEND | LOCK_EX);
                usleep(500000);

                return ['success' => true];
            });
        } catch (Throwable $e) {
            file_put_contents($this->errorFile, $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
            exit(1);
        }
    }

    private function workerErrors(): string
    {
        return is_file($this->errorFile) ? (string) file_get_contents($this->errorFile) : '';
    }

    private function stateFile(): string
    {
        return APP_ROOT . '/tmp/circuit_breaker/' . self::SERVICE . '.json';
    }

    private function cleanupRuntimeFiles(): void
    {
        foreach ([$this->probeFile, $this->startFile, $this->errorFile] as $file) {
            if (is_string($file) && $file !== '') {
                @unlink($file);
            }
        }
    }
}

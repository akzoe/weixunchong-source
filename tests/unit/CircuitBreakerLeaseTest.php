<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/ProviderCircuit/CircuitBreaker.php';

final class CircuitBreakerLeaseTest extends TestCase
{
    private string $service;

    protected function setUp(): void
    {
        $this->service = 'lease_' . bin2hex(random_bytes(8));
        CircuitBreaker::reset($this->service);
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure($this->service);
        }
        $state = $this->state();
        $state['open_time'] = time() - 31;
        $this->writeState($state);
    }

    protected function tearDown(): void
    {
        @unlink($this->file());
        @unlink($this->file() . '.lock');
        @unlink($this->file() . '.start');
        @unlink($this->file() . '.probes');
    }

    public function testConcurrentRenewalKeepsFiveProbeLimit(): void
    {
        $this->writeState([
            'status' => 'half_open',
            'half_open_requests' => 5,
            'half_open_success' => 0,
            'updated_at' => time() - 31,
        ]);
        $code = 'require ' . var_export(APP_ROOT . '/tests/bootstrap.php', true) . ';'
            . '$start = ' . var_export($this->file() . '.start', true) . ';'
            . '$deadline = microtime(true) + 10;'
            . 'while (!is_file($start)) { if (microtime(true) > $deadline) { exit(76); } usleep(1000); }'
            . 'CircuitBreaker::call(' . var_export($this->service, true) . ', static function (): array {'
            . 'file_put_contents(' . var_export($this->file() . '.probes', true)
            . ', "probe\n", FILE_APPEND | LOCK_EX); exit(75); });';
        $processes = [];
        try {
            for ($i = 0; $i < 20; $i++) {
                $process = proc_open([PHP_BINARY, '-r', $code], [
                    ['file', '/dev/null', 'r'],
                    ['file', '/dev/null', 'w'],
                    ['file', '/dev/null', 'w'],
                ], $pipes);
                self::assertIsResource($process);
                $processes[] = $process;
            }
            file_put_contents($this->file() . '.start', 'go');
            foreach ($processes as $index => $process) {
                $status = proc_close($process);
                unset($processes[$index]);
                self::assertContains($status, [0, 75]);
            }
            self::assertFileExists($this->file() . '.probes');
            self::assertCount(5, file($this->file() . '.probes'));
            self::assertSame(5, $this->state()['half_open_requests']);
        } finally {
            foreach ($processes as $process) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testAbandonedProbeProcessesRecoverAfterLeaseExpires(): void
    {
        $code = 'require ' . var_export(APP_ROOT . '/tests/bootstrap.php', true) . ';'
            . 'CircuitBreaker::call(' . var_export($this->service, true)
            . ', static function (): array { exit(75); }); exit(76);';
        for ($i = 0; $i < 5; $i++) {
            $process = proc_open([PHP_BINARY, '-r', $code], [
                ['file', '/dev/null', 'r'],
                ['file', '/dev/null', 'w'],
                ['file', '/dev/null', 'w'],
            ], $pipes);
            self::assertIsResource($process);
            self::assertSame(75, proc_close($process));
        }

        self::assertSame(5, $this->state()['half_open_requests']);
        $result = CircuitBreaker::call($this->service, static function (): array {
            self::fail('有效探测达到五次时不得再放行');
        });
        self::assertTrue($result['circuit_breaker']);

        $this->expireLease();
        for ($i = 0; $i < 3; $i++) {
            $result = CircuitBreaker::call($this->service, static function (): array {
                return ['success' => true];
            });
            self::assertTrue($result['success'], '进程退出留下的探测额度必须到期回收');
        }
        self::assertSame('closed', $this->state()['status']);
    }

    /** @dataProvider lateResults */
    public function testLateResultCannotChangeRenewedRound(string $outcome, bool $recover): void
    {
        $afterRenewal = [];
        $result = CircuitBreaker::call($this->service, function () use ($outcome, $recover, &$afterRenewal): array {
            $this->expireLease();
            for ($i = 0; $i < ($recover ? 3 : 1); $i++) {
                CircuitBreaker::call($this->service, static function (): array {
                    return ['success' => true];
                });
            }
            $afterRenewal = $this->state();
            if ($outcome === 'exception') {
                throw new RuntimeException('old probe timeout');
            }
            return ['success' => $outcome === 'success'];
        });

        self::assertSame($afterRenewal, $this->state(), '旧一轮结果不得改写新一轮状态');
        self::assertSame($outcome === 'success', $result['success']);
        if ($outcome !== 'success') {
            self::assertFalse($result['circuit_breaker_tripped']);
        }
    }

    public static function lateResults(): array
    {
        return [
            ['success', false],
            ['failure', false],
            ['exception', false],
            ['success', true],
            ['failure', true],
            ['exception', true],
        ];
    }

    public function testExpiredSuccessCannotCloseRoundBeforeAnotherCallRenewsIt(): void
    {
        CircuitBreaker::call($this->service, function (): array {
            $this->expireLease();
            return ['success' => true];
        });
        self::assertSame(0, $this->state()['half_open_success']);
    }

    public function testManualProbeRecoversAndIgnoresItsOldResult(): void
    {
        self::assertFalse(CircuitBreaker::isOpen($this->service));
        $this->expireLease();
        CircuitBreaker::call($this->service, static function (): array {
            return ['success' => true];
        });
        $renewed = $this->state();
        CircuitBreaker::recordFailure($this->service);
        self::assertSame($renewed, $this->state());

        $this->expireLease();
        for ($i = 0; $i < 3; $i++) {
            self::assertFalse(CircuitBreaker::isOpen($this->service));
            CircuitBreaker::recordSuccess($this->service);
        }
        self::assertSame('closed', $this->state()['status']);
    }

    public function testLegacyHalfOpenStateExpiresUsingItsPersistedUpdateTime(): void
    {
        $this->writeState([
            'status' => 'half_open',
            'failure_count' => 0,
            'open_time' => 0,
            'half_open_requests' => 5,
            'half_open_success' => 0,
            'updated_at' => time() - 31,
        ]);
        $result = CircuitBreaker::call($this->service, static function (): array {
            return ['success' => false];
        });
        self::assertFalse($result['success']);
        self::assertArrayHasKey('circuit_breaker_tripped', $result);
        self::assertTrue($result['circuit_breaker_tripped']);
        self::assertSame('open', $this->state()['status']);
    }

    public function testSuccessfulProbeDoesNotExtendRoundDeadline(): void
    {
        CircuitBreaker::call($this->service, static function (): array {
            return ['success' => true];
        });
        $state = $this->state();
        $state['half_open_started_at'] = time() - 20;
        $this->writeState($state);
        CircuitBreaker::call($this->service, static function (): array {
            return ['success' => true];
        });
        self::assertSame($state['half_open_started_at'], $this->state()['half_open_started_at']);
        self::assertSame(2, $this->state()['half_open_success']);
    }

    private function expireLease(): void
    {
        $state = $this->state();
        $state['half_open_started_at'] = time() - 31;
        $state['updated_at'] = time() - 31;
        $this->writeState($state);
    }

    private function state(): array
    {
        return json_decode((string) file_get_contents($this->file()), true);
    }

    private function writeState(array $state): void
    {
        file_put_contents($this->file(), json_encode($state), LOCK_EX);
    }

    private function file(): string
    {
        return APP_ROOT . '/tmp/circuit_breaker/' . $this->service . '.json';
    }
}

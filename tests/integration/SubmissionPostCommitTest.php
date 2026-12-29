<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

final class SubmissionPostCommitTest extends IntegrationTestCase
{
    private string $openid;
    private string $capturePath;
    /** @var resource|null */
    private $serverProcess = null;
    /** @var array<int,resource> */
    private array $serverPipes = [];
    private int $serverPort = 0;
    /** @var array<int,string> */
    private array $smsRateLimitPaths = [];
    /** @var array<int,array{process:resource,pipes:array<int,resource>,config:string}> */
    private array $activeWorkers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openid = 'oPOST_' . bin2hex(random_bytes(6));
        $this->capturePath = (string) tempnam(sys_get_temp_dir(), 'wxc-ai-capture-');
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '后处理测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $this->startAiServer();
    }

    protected function tearDown(): void
    {
        foreach ($this->activeWorkers as $worker) {
            $this->cleanupWorker($worker);
        }
        $this->stopAiServer();
        if (isset($this->db)) {
            $this->db->executeTestSql('DELETE FROM wx_voucher WHERE user_openid = ?', [$this->openid]);
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE openid = ?', [$this->openid]);
            $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
        }
        if (isset($this->capturePath) && is_file($this->capturePath)) {
            unlink($this->capturePath);
        }
        foreach ($this->smsRateLimitPaths as $rateLimitPath) {
            if (is_file($rateLimitPath)) {
                unlink($rateLimitPath);
            }
        }
        parent::tearDown();
    }

    public function testDisabledPostCommitWorkNeverBlocksVoucherRedemption(): void
    {
        $voucherCode = $this->makePendingVoucher();
        $worker = $this->runWorker($voucherCode, 'success', '', false);

        self::assertTrue($worker['success']);
        self::assertCount(0, $this->captures());
        $row = $this->orderRow((string) $worker['result']['order_number']);
        self::assertNull($row['ai_polish_status']);
    }

    public function testDisabledSmsProviderDoesNotTouchRateLimiterThroughRedemption(): void
    {
        $phone = '139' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $rateLimitPath = wxc_test_rate_limit_dir() . md5('sms_send_' . md5($phone)) . '.txt';
        $this->smsRateLimitPaths[] = $rateLimitPath;
        if (is_file($rateLimitPath)) {
            unlink($rateLimitPath);
        }

        $disabled = $this->runSmsWorker($this->makePendingVoucher(), $phone, '');

        self::assertTrue($disabled['success']);
        self::assertFileDoesNotExist($rateLimitPath);

        $enabled = $this->runSmsWorker($this->makePendingVoucher(), $phone, 'unsupported-test');

        self::assertTrue($enabled['success']);
        self::assertFileExists($rateLimitPath, 'enabled provider must reach the SMS rate limiter');
    }

    public function testPostCommitAiUsesFactsOnlyAndPersistsSanitizedOutput(): void
    {
        $voucherCode = $this->makePendingVoucher();
        $worker = $this->runWorker($voucherCode, 'sanitize');

        self::assertTrue($worker['success']);
        $row = $this->orderRow((string) $worker['result']['order_number']);
        self::assertSame('done', $row['ai_polish_status']);
        self::assertSame(500, mb_strlen((string) $row['ai_polished_text'], 'UTF-8'));
        self::assertStringNotContainsString('```', (string) $row['ai_polished_text']);
        self::assertStringNotContainsString("\n\n\n", (string) $row['ai_polished_text']);

        $captures = $this->captures();
        self::assertCount(1, $captures);
        $requestBody = (string) $captures[0]['body'];
        foreach (['小花', '橘猫', '世纪公园南门', '13800138000', '胆小亲人'] as $fact) {
            self::assertStringContainsString($fact, $requestBody);
        }
        self::assertStringNotContainsString($this->openid, $requestBody);
        self::assertStringNotContainsString($voucherCode, $requestBody);
        self::assertStringContainsString('Bearer integration-key', json_encode($captures[0]['headers']));
    }

    /** @dataProvider failedResponseProvider */
    public function testAiTransportAndResponseFailuresRemainPostCommit(string $mode): void
    {
        $worker = $this->runWorker($this->makePendingVoucher(), $mode);

        self::assertTrue($worker['success'], 'voucher redemption must remain committed');
        $row = $this->orderRow((string) $worker['result']['order_number']);
        self::assertSame('failed', $row['ai_polish_status']);
        self::assertCount(1, $this->captures());
    }

    /** @return array<string,array{0:string}> */
    public static function failedResponseProvider(): array
    {
        return [
            'invalid JSON' => ['invalid_json'],
            'empty choices' => ['empty_choices'],
            'null choice' => ['null_choice'],
            'non-string content' => ['numeric_content'],
            'HTTP error' => ['http_500'],
        ];
    }

    public function testFreshPendingClaimDoesNotDuplicateAiRequest(): void
    {
        $worker = $this->runWorker($this->makePendingVoucher(), 'success', 'fresh_pending');

        $row = $this->orderRow((string) $worker['result']['order_number']);
        self::assertSame('pending', $row['ai_polish_status']);
        self::assertCount(0, $this->captures());
    }

    /** @dataProvider staleClaimProvider */
    public function testStaleClaimsAreRecoveredOnce(string $preState): void
    {
        $worker = $this->runWorker($this->makePendingVoucher(), 'success', $preState);

        $row = $this->orderRow((string) $worker['result']['order_number']);
        self::assertSame('done', $row['ai_polish_status']);
        self::assertCount(1, $this->captures());
    }

    /** @return array<string,array{0:string}> */
    public static function staleClaimProvider(): array
    {
        return [
            'stale pending' => ['stale_pending'],
            'stale failed' => ['stale_failed'],
        ];
    }

    public function testRecentFailureIsThrottled(): void
    {
        $worker = $this->runWorker($this->makePendingVoucher(), 'success', 'recent_failed');

        $row = $this->orderRow((string) $worker['result']['order_number']);
        self::assertSame('failed', $row['ai_polish_status']);
        self::assertCount(0, $this->captures());
    }

    public function testConcurrentRedemptionCreatesOneOrderAndOnePostCommitRequest(): void
    {
        $voucherCode = $this->makePendingVoucher();
        $first = $this->startWorker($voucherCode, 'success', '', true);
        $second = $this->startWorker($voucherCode, 'success', '', true);

        try {
            self::assertSame('READY', $this->waitForWorkerReady($first));
            self::assertSame('READY', $this->waitForWorkerReady($second));
            fwrite($first['pipes'][0], "CONTINUE\n");
            fwrite($second['pipes'][0], "CONTINUE\n");
            fflush($first['pipes'][0]);
            fflush($second['pipes'][0]);

            $results = [$this->finishWorker($first), $this->finishWorker($second)];
        } finally {
            $this->cleanupWorker($first);
            $this->cleanupWorker($second);
        }
        $successes = array_values(array_filter($results, static function (array $result): bool {
            return $result['success'] === true;
        }));

        self::assertCount(1, $successes);
        self::assertCount(1, $this->captures());
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_submitted_info WHERE openid = ?', [$this->openid]);
        self::assertSame(1, (int) ($count['c'] ?? 0));
    }

    private function makePendingVoucher(): string
    {
        $result = VoucherService::createVoucher(
            $this->openid,
            138.0,
            'POST_' . bin2hex(random_bytes(8)),
            'wechat_pay',
            date('YmdHis') . bin2hex(random_bytes(8)),
            '127.0.0.1'
        );
        self::assertTrue($result['success']);
        return (string) $result['voucher_code'];
    }

    /** @return array<string,mixed> */
    private function runWorker(string $voucherCode, string $mode, string $preState = '', bool $aiEnabled = true): array
    {
        return $this->finishWorker($this->startWorker($voucherCode, $mode, $preState, false, $aiEnabled));
    }

    /** @return array<string,mixed> */
    private function runSmsWorker(string $voucherCode, string $phone, string $provider): array
    {
        return $this->finishWorker(
            $this->startWorker($voucherCode, 'success', '', false, false, $phone, $provider)
        );
    }

    /** @return array{process:resource,pipes:array<int,resource>,config:string} */
    private function startWorker(
        string $voucherCode,
        string $mode,
        string $preState,
        bool $barrier,
        bool $aiEnabled = true,
        string $phone = '13800138000',
        string $smsProvider = ''
    ): array
    {
        $configPath = (string) tempnam(sys_get_temp_dir(), 'wxc-submit-worker-');
        file_put_contents($configPath, json_encode([
            'openid' => $this->openid,
            'voucher_code' => $voucherCode,
            'ai_enabled' => $aiEnabled,
            'ai_url' => $this->aiUrl($mode),
            'pre_state' => $preState,
            'barrier' => $barrier,
            'phone' => $phone,
            'sms_provider' => $smsProvider,
        ], JSON_UNESCAPED_UNICODE));
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open([
            PHP_BINARY,
            APP_ROOT . '/tests/tools/submission-post-commit-worker.php',
            $configPath,
        ], $descriptors, $pipes, APP_ROOT);
        self::assertIsResource($process);

        $worker = ['process' => $process, 'pipes' => $pipes, 'config' => $configPath];
        $this->activeWorkers[(int) $process] = $worker;
        return $worker;
    }

    /** @param array{process:resource,pipes:array<int,resource>,config:string} $worker */
    private function finishWorker(array $worker): array
    {
        $workerId = (int) $worker['process'];
        fclose($worker['pipes'][0]);
        stream_set_blocking($worker['pipes'][1], false);
        stream_set_blocking($worker['pipes'][2], false);
        $stdout = '';
        $stderr = '';
        $status = null;
        $deadline = microtime(true) + 10.0;
        do {
            $stdout .= (string) stream_get_contents($worker['pipes'][1]);
            $stderr .= (string) stream_get_contents($worker['pipes'][2]);
            $status = proc_get_status($worker['process']);
            if (!$status['running']) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        $timedOut = is_array($status) && $status['running'];
        if ($timedOut) {
            proc_terminate($worker['process']);
        }
        $stdout .= (string) stream_get_contents($worker['pipes'][1]);
        $stderr .= (string) stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        $closeExit = proc_close($worker['process']);
        $exit = is_array($status) && $status['exitcode'] >= 0 ? $status['exitcode'] : $closeExit;
        if (is_file($worker['config'])) {
            unlink($worker['config']);
        }
        unset($this->activeWorkers[$workerId]);
        self::assertFalse($timedOut, "worker timed out\n" . trim($stderr) . "\n" . trim($stdout));
        self::assertSame(0, $exit, $stderr . "\n" . $stdout);
        $stdout = trim($stdout);
        $stderr = trim($stderr);
        $lines = array_values(array_filter(explode("\n", $stdout), static function (string $line): bool {
            return trim($line) !== '' && trim($line) !== 'READY';
        }));
        $payload = json_decode((string) end($lines), true);
        self::assertIsArray($payload, $stderr . "\n" . $stdout);
        return $payload;
    }

    /** @param array{process:resource,pipes:array<int,resource>,config:string} $worker */
    private function waitForWorkerReady(array $worker): string
    {
        stream_set_blocking($worker['pipes'][1], false);
        $deadline = microtime(true) + 5.0;
        do {
            $line = fgets($worker['pipes'][1]);
            if ($line !== false) {
                stream_set_blocking($worker['pipes'][1], true);
                return trim($line);
            }
            $status = proc_get_status($worker['process']);
            if (!$status['running']) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        stream_set_blocking($worker['pipes'][1], true);
        return '';
    }

    /** @param array{process:resource,pipes:array<int,resource>,config:string} $worker */
    private function cleanupWorker(array $worker): void
    {
        $workerId = (int) $worker['process'];
        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($worker['process'])) {
            $status = proc_get_status($worker['process']);
            if ($status['running']) {
                proc_terminate($worker['process']);
            }
            proc_close($worker['process']);
        }
        if (is_file($worker['config'])) {
            unlink($worker['config']);
        }
        unset($this->activeWorkers[$workerId]);
    }

    private function startAiServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->serverPort = (int) substr(strrchr($address, ':'), 1);
        $errLog = sys_get_temp_dir() . '/wxc-ai-php-s-err-' . getmypid() . '.log';
        $this->serverProcess = proc_open([
            PHP_BINARY,
            '-S',
            '127.0.0.1:' . $this->serverPort,
            APP_ROOT . '/tests/fixtures/ai-polish-router.php',
        ], [
            0 => ['pipe', 'r'],
            1 => ['file', sys_get_temp_dir() . '/wxc-ai-php-s-out-' . getmypid() . '.log', 'a'],
            2 => ['file', $errLog, 'a'],
        ], $this->serverPipes, APP_ROOT);
        self::assertIsResource($this->serverProcess);

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $this->serverPort . '/?__ping',
            'ai-polish-php-s',
            $errLog
        );
        if ($error !== '') {
            self::fail($error);
        }
    }

    private function stopAiServer(): void
    {
        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($this->serverProcess)) {
            proc_terminate($this->serverProcess);
            proc_close($this->serverProcess);
        }
        $this->serverProcess = null;
        $this->serverPipes = [];
    }

    private function aiUrl(string $mode): string
    {
        return 'http://127.0.0.1:' . $this->serverPort
            . '/?mode=' . rawurlencode($mode)
            . '&capture=' . rawurlencode($this->capturePath);
    }

    /** @return array<int,array<string,mixed>> */
    private function captures(): array
    {
        $lines = file($this->capturePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_map(static function (string $line): array {
            $entry = json_decode($line, true);
            return is_array($entry) ? $entry : [];
        }, $lines));
    }

    /** @return array<string,mixed> */
    private function orderRow(string $orderNumber): array
    {
        $row = $this->db->getRow(
            'SELECT ai_polish_status, ai_polished_text FROM wx_submitted_info WHERE order_number = ?',
            [$orderNumber]
        );
        self::assertIsArray($row);
        return $row;
    }
}

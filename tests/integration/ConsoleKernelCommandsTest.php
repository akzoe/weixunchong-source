<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * bin/console 入口层端到端：真实 CLI 子进程（非 in-process CommandTester），
 * 验证命令注册齐全、退出码语义、异常不静默。
 *
 * 子进程通过 APP_CONFIG_PATH 指向 .env.php.test，全部命令只打测试库。
 */
final class ConsoleKernelCommandsTest extends IntegrationTestCase
{
    /** @return array{0:int,1:string,2:string} exitCode + stdout + stderr */
    private function runConsole(string ...$args): array
    {
        $cmd = array_merge([PHP_BINARY, APP_ROOT . '/bin/console'], $args);
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = array_merge($_ENV, [
            'APP_CONFIG_PATH' => APP_ROOT . '/.env.php.test',
            'DB_PORT' => (string) EnvConfig::get('DB_PORT', 3306),
            'PATH' => (string) getenv('PATH'),
        ]);

        $proc = proc_open($cmd, $spec, $pipes, APP_ROOT, $env);
        self::assertIsResource($proc, 'proc_open bin/console 失败');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $stdout, $stderr];
    }

    public function testListRegistersAllCronAndManualCommands(): void
    {
        [$exit, $stdout] = $this->runConsole('list', '--raw');

        self::assertSame(0, $exit);
        foreach ([
            'queue:process',
            'delivery:process',
            'delivery:expire-public',
            'delivery:purge-artifacts',
            'delivery:recover-expedited',
            'sms:process',
            'refund:process',
            'backlog:monitor',
            'db:cleanup',
            'search:submit',
            'search:status',
            'audit:invariants',
        ] as $command) {
            self::assertStringContainsString($command, $stdout, "bin/console 缺少命令注册：$command");
        }
    }

    public function testUnknownCommandFailsLoudly(): void
    {
        [$exit, , $stderr] = $this->runConsole('no:such:command');

        self::assertNotSame(0, $exit, '未知命令必须非零退出');
        self::assertStringContainsString('no:such', $stderr, '异常必须可见，不得静默');
    }

    public function testSearchStatusExitsCleanlyAgainstTestDb(): void
    {
        [$exit, $stdout] = $this->runConsole('search:status', '--sample=1');

        self::assertSame(0, $exit, "search:status 对空测试库应 exit 0：\n$stdout");
        self::assertStringContainsString('search:status', $stdout);
    }

    public function testAuditInvariantsExitsZeroOnCleanDb(): void
    {
        $this->truncate('wx_refund_requests');
        $this->truncate('wx_voucher');
        $this->truncate('wx_submitted_info');

        [$exit, $stdout] = $this->runConsole('audit:invariants');

        self::assertSame(0, $exit, "干净库巡检应 exit 0：\n$stdout");
        self::assertStringContainsString('[OK] all invariants hold', $stdout);
    }

    public function testAuditInvariantsExitsOneWhenViolationSeeded(): void
    {
        $this->truncate('wx_refund_requests');
        $this->truncate('wx_voucher');
        $this->db->insert('wx_voucher', [
            'voucher_code' => 'XCCLIE2E01',
            'user_openid' => 'oCLI_e2e',
            'plan_type' => 'standard',
            'price' => 138.00,
            'status' => 'used',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 86400 * 30),
            // use_time 缺失 = 违规
        ]);

        [$exit, $stdout] = $this->runConsole('audit:invariants');

        self::assertSame(1, $exit, '有违规必须 exit 1（cron 告警语义）');
        self::assertStringContainsString('voucher_used_missing_use_time', $stdout);

        $this->truncate('wx_voucher');
    }

    public function testDbCleanupRunsAndReportsAlertFilterCleanup(): void
    {
        [$exit, $stdout] = $this->runConsole('db:cleanup');

        self::assertSame(0, $exit, "db:cleanup 对测试库应 exit 0：\n$stdout");
        self::assertStringContainsString('alert_filter_files:', $stdout, 'AlertFilter::cleanup 计数必须出现在输出（防回潮）');
    }
}

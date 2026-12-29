<?php

use PHPUnit\Framework\TestCase;

final class TestHarnessContractTest extends TestCase
{
    public function testDevE2eRefusesAnOccupiedPortBeforeSeeding(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, $error);
        $address = (string) stream_socket_get_name($server, false);
        $port = substr($address, strrpos($address, ':') + 1);
        $dir = APP_ROOT . '/tmp/e2e_busy_port_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        copy(APP_ROOT . '/tools/run-dev-e2e.sh', $dir . '/tools/run-dev-e2e.sh');
        file_put_contents($dir . '/tools/php74-exec.sh', "#!/bin/sh\nexit 3\n");
        try {
            $process = proc_open(['/bin/bash', $dir . '/tools/run-dev-e2e.sh'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir,
                array_merge(getenv(), ['WXC_TEST_DB_LOCK_HELD' => '1', 'WXC_DEV_PORT' => $port,
                    'WXC_DEV_HOST' => '127.0.0.1', 'WXC_DEV_START_MYSQL' => '0',
                    'DASHBOARD_ADMIN_PASSWORD_HASH' => 'unused', 'DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH' => 'unused']));
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(2, proc_close($process), $output);
            self::assertStringContainsString('port is already in use', $output);
        } finally {
            fclose($server);
            unlink($dir . '/tools/run-dev-e2e.sh');
            unlink($dir . '/tools/php74-exec.sh');
            rmdir($dir . '/tools');
            rmdir($dir);
        }
    }

    public function testA11yAndInteractionRefuseAnOccupiedPortBeforeSeeding(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, $error);
        $address = (string) stream_socket_get_name($server, false);
        $port = substr($address, strrpos($address, ':') + 1);
        try {
            foreach ([
                'run-a11y-e2e.sh' => ['WXC_A11Y_PORT', 'WXC_A11Y_LOGIN_PORT'],
                'run-interaction-e2e.sh' => ['WXC_IX_PORT', 'WXC_IX_LOGIN_PORT'],
            ] as $script => [$portVar, $loginVar]) {
                $dir = APP_ROOT . '/tmp/e2e_busy_' . $script . '_' . bin2hex(random_bytes(5));
                mkdir($dir . '/tools', 0700, true);
                copy(APP_ROOT . '/tools/' . $script, $dir . '/tools/' . $script);
                file_put_contents($dir . '/tools/php74-exec.sh', "#!/bin/sh\nexit 3\n");
                try {
                    $process = proc_open(['/bin/bash', $dir . '/tools/' . $script],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir,
                        array_merge(getenv(), ['WXC_TEST_DB_LOCK_HELD' => '1', $portVar => $port,
                            $loginVar => (string) ((int) $port + 1), 'WXC_DEV_START_MYSQL' => '0']));
                    self::assertIsResource($process);
                    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    self::assertSame(2, proc_close($process), $output);
                    self::assertStringContainsString('port is already in use', $output);
                } finally {
                    exec('rm -rf ' . escapeshellarg($dir));
                }
            }
        } finally {
            fclose($server);
        }
    }

    public function testFundPathRejectsSuccessfulRunWithOnlyTheFirstClass(): void
    {
        $dir = APP_ROOT . '/tmp/fund_path_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        copy(APP_ROOT . '/tools/run-fund-path-tests.sh', $dir . '/tools/run-fund-path-tests.sh');
        // PHPUnit 9 accepts several positional paths but runs only the first one.
        file_put_contents($dir . '/tools/run-phpunit.sh', <<<'SH'
#!/bin/bash
while [ "$#" -gt 0 ]; do
    if [ "$1" = --log-junit ]; then
        echo '<testsuites><testsuite tests="1"><testcase class="BuySuccessPageGateContractTest" name="testFirst"/></testsuite></testsuites>' > "$2"
        break
    fi
    shift
done
exit 0
SH
        );
        try {
            exec('bash ' . escapeshellarg($dir . '/tools/run-fund-path-tests.sh') . ' 2>&1', $lines, $exit);
            $output = implode("\n", $lines);
            self::assertSame(1, $exit, $output);
            foreach ([
                'AccountSubjectWriteGuardTest',
                'VoucherRefundControllerRepositoryBoundaryTest',
                'PageErrorRenderingContractTest',
                'BusinessFlowDocumentationContractTest',
                'RouterContractTest',
                'WxpreviewBootstrapParityContractTest',
            ] as $missing) {
                self::assertStringContainsString($missing, $output);
            }
            self::assertStringNotContainsString('BuySuccessPageGateContractTest', $output);
        } finally {
            unlink($dir . '/tools/run-phpunit.sh');
            unlink($dir . '/tools/run-fund-path-tests.sh');
            rmdir($dir . '/tools');
            if (is_dir($dir . '/tmp')) {
                rmdir($dir . '/tmp');
            }
            rmdir($dir);
        }
    }

    public function testIntegrationRunnerRequiresFinalizedReportWithNoSkippedDatabaseTests(): void
    {
        $dir = APP_ROOT . '/tmp/wxc_integration_receipt_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        copy(dirname(__DIR__, 2) . '/tools/run-integration-db.sh', $dir . '/tools/run-integration-db.sh');
        file_put_contents($dir . '/tools/prepare-integration-db.sh', "#!/bin/sh\nexit 0\n");
        file_put_contents($dir . '/tools/run-phpunit.sh', <<<'SH'
#!/bin/sh
if [ "$FAKE_FINISHED" != 1 ]; then exit 0; fi
previous=''
for arg in "$@"; do
    if [ "$previous" = --log-junit ]; then report="$arg"; fi
    previous="$arg"
done
printf '<testsuites><testsuite tests="1" errors="0" failures="0" skipped="%s"/></testsuites>' "$FAKE_SKIPPED" > "$report"
SH
        );
        try {
            foreach ([['0','0',1], ['1','1',1], ['1','0',0]] as [$finished, $skipped, $expected]) {
                $process = proc_open(['/bin/bash', $dir . '/tools/run-integration-db.sh'],
                    [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, $dir,
                    ['PATH' => (string) getenv('PATH'), 'HOME' => $dir, 'WXC_TEST_DB_LOCK_HELD' => '1',
                        'FAKE_FINISHED' => $finished, 'FAKE_SKIPPED' => $skipped]);
                self::assertIsResource($process);
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                self::assertSame($expected, proc_close($process), $output);
            }
        } finally {
            foreach (glob($dir . '/tmp/*') ?: [] as $file) { unlink($file); }
            foreach (glob($dir . '/tools/*') ?: [] as $file) { unlink($file); }
            rmdir($dir . '/tmp'); rmdir($dir . '/tools'); rmdir($dir);
        }
    }

    public function testPhp74DockerForwardsRequiredDatabaseAndCiFlags(): void
    {
        $dir = APP_ROOT . '/tmp/wxc_php74_flags_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        mkdir($dir . '/bin', 0700);
        copy(dirname(__DIR__, 2) . '/tools/php74-exec.sh', $dir . '/tools/php74-exec.sh');
        file_put_contents($dir . '/bin/php', "#!/bin/sh\nexit 1\n");
        file_put_contents($dir . '/bin/docker', <<<'SH'
#!/bin/sh
if [ "$1" != run ]; then exit 0; fi
shift
while [ "$#" -gt 0 ]; do
    if [ "$1" = --env ]; then
        case "$2" in
            WXC_REQUIRE_INTEGRATION_DB) printf 'required=%s\n' "$WXC_REQUIRE_INTEGRATION_DB" ;;
            CI) printf 'ci=%s\n' "$CI" ;;
        esac
    fi
    if [ "$1" = -ec ]; then printf '%s\n' "$2"; fi
    shift
done
SH
        );
        chmod($dir . '/bin/php', 0700);
        chmod($dir . '/bin/docker', 0700);
        try {
            $process = proc_open(['/bin/bash', $dir . '/tools/php74-exec.sh', '-r', 'unused'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir,
                ['PATH' => $dir . '/bin:/usr/bin:/bin', 'WXC_REQUIRE_INTEGRATION_DB' => '1', 'CI' => '1']);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output);
            self::assertStringContainsString('required=1', $output);
            self::assertStringContainsString('ci=1', $output);
            self::assertStringContainsString('git config --global --add safe.directory /workspace; exec php "$@"', $output);
        } finally {
            foreach (['tools/php74-exec.sh', 'bin/php', 'bin/docker'] as $file) { unlink($dir . '/' . $file); }
            rmdir($dir . '/tools');
            rmdir($dir . '/bin');
            rmdir($dir);
        }
    }

    public function testPhp74DockerSharesLinkedWorktreeGitMetadataReadOnly(): void
    {
        $this->assertGitMountLifetime('php74-exec.sh', ['-r', 'unused']);
    }

    private function assertGitMountLifetime(string $script, array $args): void
    {
        $dir = APP_ROOT . '/tmp/' . date('Ymd_His') . '_git_mount_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        mkdir($dir . '/bin', 0700);
        mkdir($dir . '/vendor', 0700);
        touch($dir . '/composer.phar');
        touch($dir . '/vendor/autoload.php');
        copy(APP_ROOT . '/tools/' . $script, $dir . '/tools/' . $script);
        file_put_contents($dir . '/.git', "gitdir: /sandbox/repo.git/worktrees/branch\n");
        file_put_contents($dir . '/bin/php', "#!/bin/sh\nexit 1\n");
        file_put_contents($dir . '/bin/git', <<<'SH'
#!/bin/sh
case "$*" in
    *--absolute-git-dir*) echo /sandbox/repo.git/worktrees/branch ;;
    *--git-common-dir*) echo /sandbox/repo.git ;;
    *) exit 2 ;;
esac
SH
        );
        file_put_contents($dir . '/bin/docker', <<<'SH'
#!/bin/sh
if [ "$1" != run ]; then exit 0; fi
shift
while [ "$#" -gt 1 ]; do
    case "$1" in
        --env|--volume)
            printf '%s %s\n' "$1" "$2"
            case "$2" in *:/workspace/.git:ro) cat "${2%:/workspace/.git:ro}" ;; esac
            shift 2
            ;;
        *) shift ;;
    esac
done
exit "$DOCKER_EXIT"
SH
        );
        chmod($dir . '/bin/php', 0700);
        chmod($dir . '/bin/git', 0700);
        chmod($dir . '/bin/docker', 0700);
        try {
            foreach ([0, 17] as $exitCode) {
                $process = proc_open(['/bin/bash', $dir . '/tools/' . $script, ...$args],
                    [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir,
                    ['PATH' => $dir . '/bin:/usr/bin:/bin', 'TMPDIR' => $dir, 'DOCKER_EXIT' => (string) $exitCode]);
                self::assertIsResource($process);
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                self::assertSame($exitCode, proc_close($process), $output);
                self::assertStringContainsString('--volume /sandbox/repo.git:/opt/wxc-git:ro', $output);
                self::assertMatchesRegularExpression('~--volume (\S+):/workspace/\.git:ro~', $output);
                self::assertStringContainsString('gitdir: /opt/wxc-git/worktrees/branch', $output);
                self::assertStringNotContainsString('--env GIT_DIR=', $output);
                self::assertStringNotContainsString('--env GIT_WORK_TREE=', $output);
                self::assertSame([], glob($dir . '/wxc-php74-gitfile.*'), "$script exit $exitCode");
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testPhp74DockerUsesSelectedTestConfigPath(): void
    {
        $dir = APP_ROOT . '/tmp/wxc_php74_config_' . bin2hex(random_bytes(5));
        $outside = APP_ROOT . '/tmp/wxc_php74_outside_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        mkdir($dir . '/bin', 0700);
        mkdir($dir . '/config', 0700);
        mkdir($outside, 0700);
        copy(dirname(__DIR__, 2) . '/tools/php74-exec.sh', $dir . '/tools/php74-exec.sh');
        file_put_contents($dir . '/config/.env.php.test', "<?php return ['ENV' => 'testing', 'DB_NAME' => 'custom_test'];\n");
        file_put_contents($dir . '/config/.env.php.prod', "<?php return ['ENV' => 'production', 'DB_NAME' => 'production'];\n");
        file_put_contents($outside . '/.env.php.test', "<?php return ['ENV' => 'testing', 'DB_NAME' => 'outside_test'];\n");
        file_put_contents($dir . '/bin/php', <<<'SH'
#!/bin/sh
case "$*" in
    *PHP_VERSION*) exit 1 ;;
esac
for last; do :; done
grep -q "_test" "$last" 2>/dev/null && realpath "$last"
SH
        );
        file_put_contents($dir . '/bin/docker', <<<'SH'
#!/bin/sh
if [ "$1" != run ]; then exit 0; fi
shift
while [ "$#" -gt 0 ]; do
    case "$1" in
        --env) case "$2" in APP_CONFIG_PATH=*) printf 'app_config=%s\n' "${2#APP_CONFIG_PATH=}" ;; esac; shift ;;
        --volume) printf 'volume=%s\n' "$2"; shift ;;
    esac
    shift
done
SH
        );
        chmod($dir . '/bin/php', 0700);
        chmod($dir . '/bin/docker', 0700);
        try {
            $run = static function (array $env, ?string $cwd = null) use ($dir): string {
                $process = proc_open(['/bin/bash', $dir . '/tools/php74-exec.sh', '-r', 'unused'],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? $dir,
                    $env + ['PATH' => $dir . '/bin:/usr/bin:/bin', 'HOME' => $dir]);
                self::assertIsResource($process);
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $output);
                return $output;
            };

            self::assertStringContainsString(
                "app_config=/workspace/config/.env.php.test\n",
                $run(['APP_CONFIG_PATH' => $dir . '/config/.env.php.test'])
            );
            self::assertStringContainsString(
                "app_config=/workspace/config/.env.php.test\n",
                $run(['APP_CONFIG_PATH' => '.env.php.test'], $dir . '/config')
            );
            self::assertStringNotContainsString(
                'app_config=',
                $run(['APP_CONFIG_PATH' => $dir . '/config/.env.php.prod'])
            );
            self::assertStringNotContainsString('app_config=', $run([]));

            symlink($outside . '/.env.php.test', $dir . '/config/linked.php');
            $outsideOutput = $run(['APP_CONFIG_PATH' => 'linked.php'], $dir . '/config');
            self::assertSame($outsideOutput, $run(['APP_CONFIG_PATH' => $outside . '/.env.php.test']));
            self::assertStringContainsString('app_config=/workspace/.env.php.test', $outsideOutput);
            self::assertStringContainsString('volume=' . $outside . '/.env.php.test:/workspace/.env.php.test:ro', $outsideOutput);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir) . ' ' . escapeshellarg($outside));
        }
    }

    public function testPhp74LocalPhpRunsFromRepoRoot(): void
    {
        $dir = APP_ROOT . '/tmp/wxc_php74_cwd_' . bin2hex(random_bytes(5));
        mkdir($dir . '/tools', 0700, true);
        mkdir($dir . '/bin', 0700);
        mkdir($dir . '/sub', 0700);
        copy(dirname(__DIR__, 2) . '/tools/php74-exec.sh', $dir . '/tools/php74-exec.sh');
        file_put_contents($dir . '/bin/php', <<<'SH'
#!/bin/sh
case "$*" in
    *PHP_VERSION*) exit 0 ;;
esac
pwd
SH
        );
        chmod($dir . '/bin/php', 0700);
        try {
            $process = proc_open(['/bin/bash', $dir . '/tools/php74-exec.sh', 'relative-script.php'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir . '/sub',
                ['PATH' => $dir . '/bin:/usr/bin:/bin', 'HOME' => $dir]);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output);
            self::assertSame(realpath($dir), realpath(trim($output)), 'php74-exec must run in the repo root for local PHP too');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testDeepModuleGateSharesLinkedWorktreeGitMetadataInDocker(): void
    {
        $this->assertGitMountLifetime('ci-php74-deep-modules.sh', []);
    }

    public function testVerifyLaunchCleansUpServersBeforeReleasingDbLockOnFailure(): void
    {
        $this->assertFailedLaunchCleansUp(['WXC_TEST_FAKE_FAIL_SCHEMA' => '1']);
        $this->assertFailedLaunchCleansUp(['WXC_TEST_LOGIN_OFFLINE' => '1']);
    }

    private function assertFailedLaunchCleansUp(array $failure): void
    {
        $dir = $this->createFakeVerifyRepo();
        $pidDir = $dir . '/pids';
        mkdir($pidDir, 0700);
        $port = random_int(18000, 19800);
        $loginPort = $port + 1;
        try {
            $process = proc_open(
                ['/bin/bash', $dir . '/.cursor/skills/verify-weixunchong/scripts/launch.sh', '--with-login-gate'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                APP_ROOT . '/tmp',
                $this->fakeVerifyEnv($dir, $pidDir, $port, $loginPort) + $failure
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertNotSame(0, proc_close($process), $output);
            if (isset($failure['WXC_TEST_LOGIN_OFFLINE'])) {
                self::assertSame(str_repeat('x', 10), file_get_contents($pidDir . '/login-attempts'));
                self::assertStringContainsString('login-gate server did not answer', $output);
            }

            self::assertFalse(self::pidAlive($this->fakePid($pidDir, 'server-' . $port)), $output);
            self::assertFalse(self::pidAlive($this->fakePid($pidDir, 'server-' . $loginPort)), $output);
            self::assertFalse(self::pidAlive($this->fakePid($pidDir, 'lock')), $output);
            self::assertFileExists($pidDir . '/lock-term.txt');
            self::assertSame('0', trim((string) file_get_contents($pidDir . '/lock-term.txt')), 'servers must stop before the DB lock is released');
            self::assertSame([], glob($dir . '/tmp/*_verify_*/*.pid'));
            self::assertFileDoesNotExist($dir . '/.cursor/skills/verify-weixunchong/run/current.json');
        } finally {
            $this->killFakeVerifyProcesses($pidDir);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testVerifyLaunchBackgroundKeepsServersAndLockRunning(): void
    {
        $dir = $this->createFakeVerifyRepo();
        $pidDir = $dir . '/pids';
        mkdir($pidDir, 0700);
        $port = random_int(22000, 23800);
        $loginPort = $port + 1;
        try {
            $process = proc_open(
                ['/bin/bash', $dir . '/.cursor/skills/verify-weixunchong/scripts/launch.sh', '--with-login-gate'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                APP_ROOT . '/tmp',
                $this->fakeVerifyEnv($dir, $pidDir, $port, $loginPort) + ['WXC_TEST_LOGIN_DELAYED' => '1']
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output);
            self::assertFileExists($pidDir . '/login-ready');
            self::assertSame('xx', file_get_contents($pidDir . '/login-attempts'));
            self::assertStringContainsString('verify server ready', $output);
            self::assertFileExists($dir . '/.cursor/skills/verify-weixunchong/run/current.json');
            self::assertTrue(self::pidAlive($this->fakePid($pidDir, 'server-' . $port)), $output);
            self::assertTrue(self::pidAlive($this->fakePid($pidDir, 'server-' . $loginPort)), $output);
            self::assertTrue(self::pidAlive($this->fakePid($pidDir, 'lock')), $output);
        } finally {
            $this->killFakeVerifyProcesses($pidDir);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testVerifyCleanupKeepsLockUntilBothServersStop(): void
    {
        $dir = APP_ROOT . '/tmp/' . gmdate('Ymd_His') . '_verify_cleanup_' . bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        try {
            copy(APP_ROOT . '/.cursor/skills/verify-weixunchong/scripts/cleanup.sh', $dir . '/cleanup.sh');
            file_put_contents($dir . '/lib.sh', <<<'SH'
VERIFY_RUN_FILE="$SCRIPT_DIR/current.json"
json_get() {
    case "$2" in
        run_id) echo run-1 ;;
        server_pid|login_server_pid|lock_pid) echo "$2" ;;
    esac
}
pid_alive() { return 0; }
is_our_php_server() { return 0; }
stop_pid() {
    echo "$1" >> "$SCRIPT_DIR/stops"
    [ "$1" != "${FAIL_STOP:-}" ]
}
stop_verify_stack() {
    local server_pid="$1" login_pid="$2" lock_pid="$3" failed=0
    stop_pid "$server_pid" "verify php -S" || failed=1
    stop_pid "$login_pid" "login-gate php -S" || failed=1
    if [ "$failed" = 1 ]; then
        return 1
    fi
    stop_pid "$lock_pid" "test-db lock"
}
remove_current_run() {
    rm -f "$VERIFY_RUN_FILE"
}
SH
            );
            touch($dir . '/current.json');
            foreach (['server_pid', 'login_server_pid', 'lock_pid', ''] as $failStop) {
                file_put_contents($dir . '/stops', '');
                $process = proc_open(['/bin/bash', $dir . '/cleanup.sh'],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['FAIL_STOP' => $failStop]);
                self::assertIsResource($process);
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($process);
                $stops = file($dir . '/stops', FILE_IGNORE_NEW_LINES);
                if ($failStop !== '') {
                    self::assertNotSame(0, $exit, $output);
                    self::assertContains($failStop, $stops);
                    self::assertFileExists($dir . '/current.json');
                    if ($failStop !== 'lock_pid') {
                        self::assertNotContains('lock_pid', $stops, '服务停止失败时不能释放测试库锁');
                        continue;
                    }
                } else {
                    self::assertSame(0, $exit, $output);
                    self::assertFileDoesNotExist($dir . '/current.json');
                }
                self::assertSame('lock_pid', array_pop($stops), '两个服务都停止后才能释放测试库锁');
                self::assertEqualsCanonicalizing(['server_pid', 'login_server_pid'], $stops);
            }
        } finally {
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testVerifyLaunchForegroundExitStopsServersAndReleasesDbLock(): void
    {
        $this->checkForegroundExit(false);
        $this->checkForegroundExit(true);
    }

    public function testVerifyLaunchForegroundKeepsRecoveryRecordsOnStopFailure(): void
    {
        foreach (['server', 'login', 'lock'] as $failStop) {
            $this->checkForegroundExit(false, $failStop);
        }
    }

    private function checkForegroundExit(bool $stopLoginServer, string $failStop = ''): void
    {
        $dir = $this->createFakeVerifyRepo();
        $pidDir = $dir . '/pids';
        mkdir($pidDir, 0700);
        $port = random_int(20000, 21800);
        $loginPort = $port + 1;
        $process = null;
        try {
            $scripts = $dir . '/.cursor/skills/verify-weixunchong/scripts';
            $env = $this->fakeVerifyEnv($dir, $pidDir, $port, $loginPort);
            $processNames = ['server' => 'server-' . $port, 'login' => 'server-' . $loginPort, 'lock' => 'lock'];
            if ($failStop !== '') {
                $env['FAIL_PID_FILE'] = $pidDir . '/' . $processNames[$failStop] . '.pid';
                $stopStub = <<<'SH'

stop_pid() {
    echo "$1" >> "$WXC_TEST_FAKE_PID_DIR/stops"
    [ "$1" != "$(cat "$FAIL_PID_FILE")" ]
}
SH;
                file_put_contents($scripts . '/lib.sh', $stopStub, FILE_APPEND);
            }
            $process = proc_open(
                ['/bin/bash', $scripts . '/launch.sh', '--foreground', '--with-login-gate'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                APP_ROOT . '/tmp',
                $env
            );
            self::assertIsResource($process);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $output = '';
            $ready = false;
            $deadline = microtime(true) + 15;
            while (microtime(true) < $deadline) {
                $output .= (string) stream_get_contents($pipes[1]);
                $output .= (string) stream_get_contents($pipes[2]);
                if (strpos($output, 'verify server ready') !== false) {
                    $ready = true;
                    break;
                }
                if (!proc_get_status($process)['running']) {
                    break;
                }
                usleep(50000);
            }
            self::assertTrue($ready, $output);
            if ($stopLoginServer) {
                $pid = $this->fakePid($pidDir, 'server-' . $loginPort);
                self::assertGreaterThan(1, $pid);
                exec('kill -TERM ' . $pid, $unused, $exit);
                self::assertSame(0, $exit);
            } else {
                proc_terminate($process, 15);
            }
            $exitCode = null;
            $waitUntil = microtime(true) + 20;
            while (microtime(true) < $waitUntil) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }
                usleep(50000);
            }
            self::assertNotNull($exitCode, '启动器未在子进程退出后结束');
            $output .= (string) stream_get_contents($pipes[1]);
            $output .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $process = null;
            if ($failStop !== '') {
                $stops = file($pidDir . '/stops', FILE_IGNORE_NEW_LINES);
                $pids = array_map(fn(string $name): string => (string) $this->fakePid($pidDir, $name), $processNames);
                self::assertContains($pids[$failStop], $stops, $failStop);
                if ($failStop !== 'lock') {
                    self::assertNotContains($pids['lock'], $stops, $failStop . ' 停止失败时不能释放测试库锁');
                }
                self::assertSame(1, $exitCode, $failStop . ' 停止失败应报告清理错误');
                self::assertFileExists($dir . '/.cursor/skills/verify-weixunchong/run/current.json');
                $records = glob($dir . '/tmp/*_verify_*/*.pid');
                self::assertIsArray($records);
                $saved = array_map(static fn(string $file): string => trim((string) file_get_contents($file)), $records);
                self::assertEqualsCanonicalizing(array_values($pids), $saved, '应保留本次运行的进程号，供后续清理');
                return;
            }
            self::assertSame(143, $exitCode, $output);

            self::assertFalse(self::pidAlive($this->fakePid($pidDir, 'server-' . $port)), $output);
            self::assertFalse(self::pidAlive($this->fakePid($pidDir, 'server-' . $loginPort)), $output);
            self::assertFalse(self::pidAlive($this->fakePid($pidDir, 'lock')), $output);
            self::assertFileExists($pidDir . '/lock-term.txt');
            self::assertSame('0', trim((string) file_get_contents($pidDir . '/lock-term.txt')), 'servers must stop before the DB lock is released');
            self::assertFileDoesNotExist($dir . '/.cursor/skills/verify-weixunchong/run/current.json');
            self::assertSame([], glob($dir . '/tmp/*_verify_*/*.pid'));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
            $this->killFakeVerifyProcesses($pidDir);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testVerifyCleanupChecksBothOwnersBeforeStoppingEitherServer(): void
    {
        $this->checkVerifyCleanup('foreign', 2, []);
    }

    public function testVerifyCleanupKeepsRecordsAndLockUntilBothServersStop(): void
    {
        $this->checkVerifyCleanup('stuck-11', 1, [11, 12]);
        $this->checkVerifyCleanup('stuck-12', 1, [11, 12]);
        $this->checkVerifyCleanup('stuck-13', 1, [11, 12, 13]);
    }

    public function testVerifyCleanupIsRepeatableAndPreservesANewerRun(): void
    {
        $this->checkVerifyCleanup('normal', 0, [11, 12, 13]);
        $this->checkVerifyCleanup('replaced', 0, [11, 12, 13]);
    }

    private function checkVerifyCleanup(string $scenario, int $expectedExit, array $expectedStops): void
    {
        $dir = $this->createFakeVerifyRepo();
        $skill = $dir . '/.cursor/skills/verify-weixunchong';
        $current = $skill . '/run/current.json';
        mkdir($skill . '/run', 0700);
        $record = ['run_id' => 'first', 'server_pid' => 11, 'login_server_pid' => 12, 'lock_pid' => 13];
        foreach (['pid_file', 'login_pid_file', 'lock_pid_file'] as $key) {
            $record[$key] = $dir . '/' . $key . '.pid';
            touch($record[$key]);
        }
        $env = ['PATH' => '/usr/bin:/bin', 'SCENARIO' => $scenario, 'TEST_RECORD' => json_encode($record)];
        foreach ($record as $key => $value) {
            $env['FIELD_' . $key] = (string) $value;
        }
        file_put_contents($current, $env['TEST_RECORD']);
        file_put_contents($skill . '/scripts/lib.sh', <<<'SH'

json_get() {
    local record key="FIELD_$2"
    record="$(<"$1")" || return 1
    if [ "$record" = "$TEST_RECORD" ]; then
        printf '%s' "${!key-}"
    elif [ "$record" = '{"run_id":"next"}' ] && [ "$2" = run_id ]; then
        printf next
    else
        return 1
    fi
}
pid_alive() { [ -n "$1" ]; }
is_our_php_server() { [ "$SCENARIO-$1" != foreign-12 ]; }
stop_pid() {
    echo "$1" >> "$VERIFY_ROOT/stops"
    if [ "$SCENARIO-$1" = replaced-13 ]; then
        echo '{"run_id":"next"}' > "$VERIFY_RUN_FILE"
    fi
    [ "$SCENARIO" != "stuck-$1" ]
}
SH
            , FILE_APPEND);
        try {
            $runs = $scenario === 'normal' ? 2 : 1;
            for ($i = 0; $i < $runs; $i++) {
                $process = proc_open(['/bin/bash', $skill . '/scripts/cleanup.sh'],
                    [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir,
                    $env);
                self::assertIsResource($process);
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                self::assertSame($expectedExit, proc_close($process), $scenario . ' ' . $output);
            }
            $stops = is_file($dir . '/stops') ? file($dir . '/stops', FILE_IGNORE_NEW_LINES) : [];
            self::assertSame($expectedStops, array_map('intval', $stops), $scenario);
            self::assertCount($expectedExit === 0 ? 0 : 3, glob($dir . '/*.pid'), $scenario);
            if ($scenario === 'normal') {
                self::assertFileDoesNotExist($current);
            } else {
                self::assertFileExists($current);
                self::assertSame($scenario === 'replaced' ? 'next' : 'first', json_decode(file_get_contents($current), true)['run_id']);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private function createFakeVerifyRepo(): string
    {
        $dir = APP_ROOT . '/tmp/' . date('Ymd_His') . '_verify_fixture_' . bin2hex(random_bytes(5));
        $scripts = $dir . '/.cursor/skills/verify-weixunchong/scripts';
        mkdir($dir . '/tools', 0700, true);
        mkdir($scripts, 0700, true);
        mkdir($dir . '/bin', 0700);
        file_put_contents($dir . '/README.md', '');
        file_put_contents($dir . '/index.php', "<?php\n");
        file_put_contents($dir . '/tools/php-dev-router.php', "<?php\n");
        file_put_contents($dir . '/.env.php.test', "<?php return ['DB_NAME' => 'weixunchong_test'];\n");
        foreach (['launch.sh', 'cleanup.sh', 'lib.sh', 'daemonize.py', 'hold-test-db-lock.php'] as $file) {
            copy(dirname(__DIR__, 2) . '/.cursor/skills/verify-weixunchong/scripts/' . $file, $scripts . '/' . $file);
        }
        file_put_contents($dir . '/tools/prepare-integration-db.sh', "#!/bin/sh\nexit 1\n");
        file_put_contents($dir . '/tools/php74-exec.sh', "#!/bin/sh\nexit 0\n");
        file_put_contents($dir . '/tools/php74-serve.sh', <<<'SH'
#!/bin/sh
port="${1##*:}"
mkdir -p "$WXC_TEST_FAKE_PID_DIR"
printf '%s\n' "$$" > "${WXC_TEST_FAKE_PID_DIR}/server-${port}.pid"
exec sleep 300
SH
        );
        file_put_contents($dir . '/bin/php', <<<'SH'
#!/bin/sh
record_lock_term() {
    alive=0
    for f in "$WXC_TEST_FAKE_PID_DIR"/server-*.pid; do
        [ -e "$f" ] || continue
        p="$(cat "$f")"
        state=""
        if [ -r "/proc/$p/stat" ]; then
            state="$(sed -n 's/^[0-9]* (.*) \([A-Za-z]\).*/\1/p' "/proc/$p/stat")"
        elif command -v ps >/dev/null 2>&1; then
            state="$(ps -p "$p" -o stat= 2>/dev/null)"
        fi
        if kill -0 "$p" 2>/dev/null && [ "${state#*Z}" = "$state" ]; then
            alive=1
        fi
    done
    printf '%s\n' "$alive" > "$WXC_TEST_FAKE_PID_DIR/lock-term.txt"
    exit 0
}
case "$*" in
    *hold-test-db-lock.php*)
        trap record_lock_term TERM
        printf '%s\n' "$$" > "${WXC_TEST_FAKE_PID_DIR}/lock.pid"
        while :; do /bin/sleep 0.1; done
        ;;
esac
printf 'weixunchong_test\n'
SH
        );
        file_put_contents($dir . '/bin/python3', <<<'SH'
#!/bin/bash
case "$1" in
    */daemonize.py)
        shift
        pid_file=""
        log_file=""
        while [ "$#" -gt 0 ]; do
            case "$1" in
                --pid-file) pid_file="$2"; shift 2 ;;
                --log-file) log_file="$2"; shift 2 ;;
                --) shift; break ;;
                *) shift ;;
            esac
        done
        : > "$log_file"
        "$@" >> "$log_file" 2>&1 < /dev/null &
        child=$!
        case "$*" in
            *hold-test-db-lock.php*) ready="$WXC_TEST_FAKE_PID_DIR/lock.pid" ;;
            *) address="${!#}"; ready="$WXC_TEST_FAKE_PID_DIR/server-${address##*:}.pid" ;;
        esac
        for attempt in {1..200}; do
            [ -s "$ready" ] && break
            kill -0 "$child" 2>/dev/null || exit 1
            /bin/sleep 0.01
        done
        [ -s "$ready" ] || { kill "$child" 2>/dev/null; exit 1; }
        printf '%s\n' "$child" > "$pid_file"
        printf '%s\n' "$child"
        ;;
    -c)
        case "${2:-}" in
            *VERIFY_CURRENT_JSON*) printf '{}\n' > "${3:-/dev/null}" ;;
            *'json.load(open('*) printf '%s\n' "$RUN_ID" ;;
            *'"schema"'*)
                if [ "${WXC_TEST_FAKE_FAIL_SCHEMA:-0}" = "1" ]; then exit 1; fi
                printf '{}\n'
                ;;
            *) printf '\n' ;;
        esac
        ;;
    *) exit 1 ;;
esac
SH
        );
        file_put_contents($dir . '/bin/curl', <<<'SH'
#!/bin/sh
case "$*" in
    */app/login*)
        printf x >> "$WXC_TEST_FAKE_PID_DIR/login-attempts"
        if [ "${WXC_TEST_LOGIN_OFFLINE:-0}" = 1 ]; then exit 7; fi
        if [ "${WXC_TEST_LOGIN_DELAYED:-0}" = 1 ] && [ ! -f "$WXC_TEST_FAKE_PID_DIR/login-probed" ]; then
            touch "$WXC_TEST_FAKE_PID_DIR/login-probed"
            exit 7
        fi
        touch "$WXC_TEST_FAKE_PID_DIR/login-ready"
        ;;
esac
exit 0
SH
        );
        file_put_contents($dir . '/bin/lsof', "#!/bin/sh\nexit 0\n");
        chmod($dir . '/bin/php', 0700);
        chmod($dir . '/bin/python3', 0700);
        file_put_contents($dir . '/bin/sleep', <<<'SH'
#!/bin/sh
case "$1" in
    0.4|0.3) exit 0 ;;
    *) exec /bin/sleep "$@" ;;
esac
SH
        );
        chmod($dir . '/bin/sleep', 0700);
        chmod($dir . '/bin/curl', 0700);
        chmod($dir . '/bin/lsof', 0700);
        chmod($dir . '/tools/php74-serve.sh', 0700);
        return $dir;
    }

    private function fakeVerifyEnv(string $dir, string $pidDir, int $port, int $loginPort): array
    {
        return [
            'PATH' => $dir . '/bin:/usr/bin:/bin',
            'HOME' => $dir,
            'WXC_VERIFY_PORT' => (string) $port,
            'WXC_VERIFY_LOGIN_PORT' => (string) $loginPort,
            'WXC_TEST_FAKE_PID_DIR' => $pidDir,
            'DASHBOARD_ADMIN_PASSWORD_HASH' => 'test-hash',
        ];
    }

    private function fakePid(string $pidDir, string $name): int
    {
        $file = $pidDir . '/' . $name . '.pid';
        return is_file($file) ? (int) trim((string) file_get_contents($file)) : 0;
    }

    private static function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        exec('kill -0 ' . $pid . ' 2>/dev/null', $output, $code);
        if ($code !== 0) {
            return false;
        }
        $stat = is_readable('/proc/' . $pid . '/stat') ? (string) file_get_contents('/proc/' . $pid . '/stat') : '';
        if ($stat !== '' && preg_match('/\)\s+([A-Za-z])/', $stat, $matches)) {
            return $matches[1] !== 'Z';
        }
        exec('ps -p ' . $pid . ' -o stat= 2>/dev/null', $state, $stateCode);
        return $stateCode === 0 && strpos(implode('', $state), 'Z') === false;
    }

    private function killFakeVerifyProcesses(string $pidDir): void
    {
        foreach (glob($pidDir . '/*.pid') ?: [] as $file) {
            $pid = (int) trim((string) file_get_contents($file));
            if ($pid > 0 && self::pidAlive($pid)) {
                exec('kill -9 ' . $pid . ' 2>/dev/null');
            }
        }
    }

    /**
     * Q-03（2026-07-03 热核审查）：单测 fake Database 的 canonical 基建是
     * tests/unit/support/RecordingFakeDatabase.php——顶层测试文件不得再直接
     * `extends Database` 繁殖近亲 fake（改策略/补记录面时 6 处漏改 5 处）。
     * 领域行为请子类化 RecordingFakeDatabase。
     */
    public function testUnitTestsUseCanonicalFakeDatabase(): void
    {
        $offenders = [];
        foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            if (preg_match('/class\s+\w+\s+extends\s+Database\b/', $src)) {
                $offenders[] = basename($file);
            }
        }

        self::assertSame(
            [],
            $offenders,
            '以下测试内嵌了裸 extends Database 的 fake，请改用/子类化 tests/unit/support/RecordingFakeDatabase：'
            . implode(', ', $offenders)
        );
        self::assertFileExists(__DIR__ . '/support/RecordingFakeDatabase.php');
    }

    public function testIntegrationTestsFailLoudlyWhenCiDatabaseIsMissing(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents($root . '/tests/integration/IntegrationTestCase.php');
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $databasePrep = (string) file_get_contents($root . '/tools/prepare-integration-db.sh');
        $integrationRunner = (string) file_get_contents($root . '/tools/run-integration-db.sh');
        $phpunitRunner = (string) file_get_contents($root . '/tools/run-phpunit.sh');

        self::assertStringContainsString('WXC_REQUIRE_INTEGRATION_DB', $source);
        self::assertStringContainsString("getenv('CI')", $source);
        self::assertStringContainsString('failIntegrationDatabaseUnavailable', $source);
        self::assertStringContainsString('$this->fail($message)', $source);
        self::assertIsArray($composer);
        self::assertSame('bash tools/run-integration-db.sh', $composer['scripts']['test:integration'] ?? null);
        self::assertStringContainsString('prepare-integration-db.sh', $integrationRunner);
        self::assertStringContainsString('WXC_REQUIRE_INTEGRATION_DB=1 bash "$ROOT/tools/run-phpunit.sh" --testsuite integration --exclude-group flaky', $integrationRunner);
        self::assertStringContainsString('php74-exec.sh', $phpunitRunner);
        self::assertStringContainsString('install --working-dir="$PHPUNIT_ROOT"', $phpunitRunner);
        self::assertStringContainsString('tests/unit/photo-uploader-behavior.js', $phpunitRunner);
        self::assertStringContainsString('tests/unit/photo-preview-lifecycle.js', $phpunitRunner);
        self::assertStringContainsString('tests/unit/publish-city-picker-behavior.js', $phpunitRunner);
        self::assertStringContainsString('tests/e2e/run-all.preflight.test.js', $phpunitRunner);
        self::assertStringContainsString('run_js_behavior_tests_if_needed', $phpunitRunner);
        self::assertStringContainsString('exec "$PHP74" "$PHPUNIT_BIN" "$@"', $phpunitRunner);
        self::assertFileExists($root . '/tests/unit/photo-uploader-behavior.js');
        self::assertFileExists($root . '/tests/unit/photo-preview-lifecycle.js');
        self::assertFileExists($root . '/tests/unit/publish-city-picker-behavior.js');
        self::assertStringNotContainsString('WXC_TEST_DB_LOCK_HELD', $phpunitRunner, '纯 PHPUnit 不应持有共享 DB 生命周期锁');
        self::assertContains('@test:integration', $composer['scripts']['ci:checks'] ?? []);
        self::assertNotContains('bash tools/prepare-integration-db.sh', $composer['scripts']['ci:checks'] ?? []);
        self::assertStringContainsString('start-mysql-test-docker.sh', $databasePrep);
        self::assertStringContainsString('tests/tools/reset-db.sh', $databasePrep);
    }

    public function testSharedTestDatabaseLifecycleRunnersHoldTheCommonLock(): void
    {
        $root = dirname(__DIR__, 2);
        $lock = (string) file_get_contents($root . '/tools/with-test-db-lock.php');

        foreach ([
            'tools/run-integration-db.sh',
            'tools/run-dev-e2e.sh',
            'tools/run-interaction-e2e.sh',
            'tools/run-a11y-e2e.sh',
            'tools/run-p02-p38-screenshots.sh',
        ] as $path) {
            self::assertStringContainsString('WXC_TEST_DB_LOCK_HELD', (string) file_get_contents($root . '/' . $path), $path);
        }
        self::assertStringContainsString("'rev-parse', '--git-common-dir'", $lock);
        self::assertStringContainsString('flock($lock, LOCK_EX)', $lock);
        self::assertStringContainsString('posix_setpgid($childPid, $childPid)', $lock);
        self::assertStringContainsString('posix_kill(-$childPid, $received)', $lock);
        self::assertStringContainsString('proc_terminate($process, $received)', $lock);
        self::assertStringContainsString('array_slice($argv, 1)', $lock);
    }

    public function testIntegrationMySqlContractMatchesProductionBaseline(): void
    {
        $root = dirname(__DIR__, 2);
        $example = include $root . '/tests/.env.php.test.example';
        $launcher = (string) file_get_contents($root . '/tools/start-mysql-test-docker.sh');
        $prepare = (string) file_get_contents($root . '/tools/prepare-integration-db.sh');
        $reset = (string) file_get_contents($root . '/tests/tools/reset-db.sh');
        $base = (string) file_get_contents($root . '/tests/integration/IntegrationTestCase.php');

        self::assertSame('127.0.0.1', $example['DB_HOST'] ?? null);
        self::assertSame(13306, $example['DB_PORT'] ?? null);
        self::assertSame('wxc_test', $example['DB_USERNAME'] ?? null);
        self::assertSame('weixunchong_test', $example['DB_NAME'] ?? null);
        self::assertStringContainsString('IMAGE="${WXC_TEST_MYSQL_IMAGE:-mysql:5.7.44}"', $launcher);
        self::assertStringContainsString('SELECT VERSION()', $launcher);
        self::assertStringContainsString("^5\\.7\\.44", $launcher);
        self::assertStringContainsString('DB_NAME="weixunchong_test"', $launcher);
        self::assertStringContainsString('HOST_PORT="${WXC_TEST_MYSQL_PORT:-13306}"', $launcher);
        self::assertStringContainsString('APP_USER="${WXC_TEST_MYSQL_USER:-wxc_test}"', $launcher);
        self::assertStringContainsString('--character-set-server=utf8mb4', $launcher);
        self::assertStringContainsString('--collation-server=utf8mb4_unicode_ci', $launcher);
        self::assertStringContainsString('--performance-schema=OFF', $launcher);
        self::assertStringContainsString('--innodb-buffer-pool-size=64M', $launcher);
        self::assertStringNotContainsString('--max-connections=', $launcher);
        self::assertStringNotContainsString('--table-open-cache', $launcher);
        self::assertStringNotContainsString('--innodb-flush-log-at-trx-commit', $launcher);
        self::assertStringContainsString('--memory="${MEMORY}"', $launcher);
        self::assertStringContainsString('127.0.0.1:${HOST_PORT}:3306', $launcher);
        self::assertStringContainsString('container_needs_recreate() {', $launcher);
        self::assertStringContainsString('if container_needs_recreate; then', $launcher);
        self::assertStringContainsString('[ "$cmd" != "${MYSQLD_ARGS[*]}" ] && return 0', $launcher);
        self::assertStringContainsString('[ "${memory:-0}" -eq 0 ] && return 0', $launcher);
        self::assertStringContainsString('start-mysql-test-docker.sh', $prepare);
        self::assertStringContainsString('= "13306" ]', $prepare);
        self::assertStringContainsString('ENV_FILE="${1:-${PROJECT_ROOT}/.env.php.test}"', $reset);
        self::assertStringContainsString('DB_NAME="$(_php_get DB_NAME)"', $reset);
        self::assertStringContainsString('MySQL 5.7.44', $base);
    }

    public function testIntegrationFixturesUseConstrainedTestSqlCapability(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = array_merge(
            glob($root . '/tests/integration/*.php') ?: [],
            glob($root . '/tests/tools/*.php') ?: []
        );

        foreach ($paths as $path) {
            $source = (string) file_get_contents($path);
            self::assertDoesNotMatchRegularExpression('/(?:\$this->db|\$db)->query\(/', $source, basename($path));
            self::assertDoesNotMatchRegularExpression('/(?:\$this->db|\$db)->getConnection\(/', $source, basename($path));
        }

        $database = (string) file_get_contents($root . '/core/Database.php');
        self::assertStringContainsString('function executeTestSql', $database);
        self::assertStringContainsString("'DB_NAME'] ?? '')", $database);
        self::assertStringContainsString("/_test$/", $database);
    }

    public function testSubprocessRunnerUsesCliPhpNotPhpdbgBinary(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/support/subprocess.php');
        require_once __DIR__ . '/support/subprocess.php';

        self::assertStringContainsString('function wxc_test_php_cli', $source);
        self::assertStringContainsString("PHP_BINDIR . '/php'", $source);
        self::assertStringContainsString('[wxc_test_php_cli(), $file]', $source);
        self::assertStringNotContainsString('[PHP_BINARY, $file]', $source);
        self::assertSame(
            is_file(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : PHP_BINARY,
            wxc_test_php_cli()
        );

        $moments = (string) file_get_contents(__DIR__ . '/MomentsStudioServiceCoverageTest.php');
        self::assertStringContainsString('wxc_test_php_cli(), \'-S\'', $moments);
        self::assertStringNotContainsString('PHP_BINARY, \'-S\'', $moments);

        $sms = (string) file_get_contents(__DIR__ . '/SmsServiceCoverageTest.php');
        self::assertStringContainsString('wxc_test_php_cli(),', $sms);
        self::assertStringNotContainsString('PHP_BINARY,', $sms);
    }

    public function testPhpUnitCoverageIncludesHttpEntrypointsAndRoutes(): void
    {
        $xml = (string) file_get_contents(dirname(__DIR__, 2) . '/phpunit.xml');

        foreach ([
            '<directory suffix=".php">controllers</directory>',
            '<directory suffix=".php">admin/controllers</directory>',
            '<directory suffix=".php">config/routes</directory>',
            '<file>index.php</file>',
            '<file>admin/index.php</file>',
            '<file>admin/health.php</file>',
            '<file>config/routes.php</file>',
        ] as $needle) {
            self::assertStringContainsString($needle, $xml);
        }
    }

    public function testGovernanceDocsListStandaloneTrackEntrypoint(): void
    {
        $root = dirname(__DIR__, 2);
        $project = (string) file_get_contents($root . '/README.md');

        self::assertFileDoesNotExist($root . '/CLAUDE.md', 'CLAUDE.md 已退役，公开说明见 README.md');
        self::assertStringContainsString('`track.php` PV pixel', $project);
    }

    public function testReadmeIsTheOnlyLongTermHandoffEntrypoint(): void
    {
        $root = dirname(__DIR__, 2);
        $readme = (string) file_get_contents($root . '/README.md');
        $project = (string) file_get_contents($root . '/README.md');

        self::assertFileDoesNotExist($root . '/HANDOFF.md', 'HANDOFF.md is retired; keep durable handoff guidance in README.md');
        self::assertStringContainsString('长期交接入口统一在 `README.md`', $readme);
        self::assertStringContainsString('`README.md` / `LEGAL.md` / `CONTEXT.md`', $project);
        self::assertStringNotContainsString('`README.md` / `HANDOFF.md`', $project);
    }

    public function testResetDbHelpDoesNotReferenceMissingDocs(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/tools/reset-db.sh');

        self::assertStringNotContainsString('docs/TESTS.md', $script);
        self::assertStringContainsString('WXC_DEV_START_MYSQL=1 bash tools/run-dev-e2e.sh', $script);
    }

    public function testComposerProcessTimeoutCoversFullIntegrationSuite(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);

        self::assertIsArray($composer);
        self::assertGreaterThanOrEqual(
            900,
            (int) ($composer['config']['process-timeout'] ?? 0),
            'composer ci and deploy must not terminate the measured integration suite at the 300s default'
        );
    }

    public function testCsrfGuardHonorsEarlyMethodScanLimit(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/unit/CsrfCoverageGuardTest.php');

        self::assertStringContainsString('testLateCsrfVerificationDoesNotSatisfyPostRouteGuard', $source);
        self::assertStringContainsString('methodHasCsrfGuard($fixture, \'late\', 30)', $source);
        self::assertStringContainsString('assertFalse', $source);
    }

    public function testViewEscapingToolScansFrontAndAdminViews(): void
    {
        $root = dirname(__DIR__, 2);
        $tool = (string) file_get_contents($root . '/tools/check-view-escaping.php');

        self::assertStringContainsString("'views'", $tool);
        self::assertStringContainsString("'admin/views'", $tool);
        self::assertStringContainsString('isSafeEchoExpression', $tool);

        exec('php ' . escapeshellarg($root . '/tools/check-view-escaping.php'), $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
    }

    public function testForbiddenLegalCopyScannerIsWiredIntoLintAndPasses(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $tool = (string) file_get_contents($root . '/tools/check_forbidden_words.php');

        self::assertIsArray($composer);
        self::assertSame(
            'php tools/check_forbidden_words.php',
            $composer['scripts']['check-forbidden-words'] ?? null
        );
        self::assertContains(
            '@check-forbidden-words',
            $composer['scripts']['lint'] ?? [],
            'LEGAL.md 禁用表述必须进入 composer lint，不能只挂在 package.json lint:legal'
        );
        self::assertStringContainsString("'保证找回'", $tool);
        self::assertStringContainsString("'/views/'", $tool);
        self::assertStringContainsString("'/assets/js/'", $tool);

        exec('php ' . escapeshellarg($root . '/tools/check_forbidden_words.php'), $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
    }

    public function testPaymentE2eUsesConfiguredFrontSessionCookieName(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['buy-traditional.js', 'buy-auto-use.js', 'h5-non-wechat.js'] as $file) {
            $source = (string) file_get_contents($root . '/tests/e2e/' . $file);
            self::assertStringContainsString("jar.get('WEIXUNCHONG_SESSION')", $source, $file);
            self::assertStringNotContainsString("jar.get('PHPSESSID')", $source, $file);
        }
    }

    public function testTraditionalBuyUsesSameSessionCheckoutProofForPendingClaimStatus(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/e2e/buy-traditional.js');
        self::assertStringContainsString('ctx.checkoutId = checkoutId;', $source);
        self::assertStringContainsString('/app/buy/claim-status?checkout_id=', $source);
        self::assertStringNotContainsString('ctx.orderNumber = checkoutOrderNumber;', $source);
        self::assertLessThan(strpos($source, "await runTest('Step 1.5"), strpos($source, 'ctx.checkoutId = checkoutId;'));
    }

    public function testA11yRunnerAuditsLoginThroughAnonymousAdapter(): void
    {
        $root = dirname(__DIR__, 2);
        $runner = (string) file_get_contents($root . '/tools/run-a11y-e2e.sh');
        $audit = (string) file_get_contents($root . '/tests/a11y/axe-audit.js');

        self::assertStringContainsString('WXC_A11Y_LOGIN_PORT', $runner);
        self::assertStringContainsString('DEBUG_AUTO_LOGIN=0', $runner);
        self::assertStringContainsString('TEST_LOGIN_BASE_URL', $runner);
        self::assertStringContainsString('LOGIN_BASE', $audit);
        self::assertStringContainsString("expectedPath: '/app/login'", $audit);
        self::assertStringContainsString('finalPath', $audit);
        self::assertStringContainsString("['127.0.0.1', 'localhost', '::1']", $audit);
        self::assertStringContainsString("cookie.name === 'WEIXUNCHONG_SESSION'", $audit);
        self::assertStringContainsString('authenticatedSession.value === anonymousSession.value', $audit);
        self::assertStringContainsString('if (out.status !== 200)', $audit);
        self::assertStringContainsString("label: 'voucher-legacy-redirect'", $audit);
        self::assertStringContainsString("expectedPath: '/app/voucher/refund'", $audit);
        self::assertStringContainsString("label: 'materials'", $audit);
        self::assertStringContainsString("label: 'public-delivery'", $audit);
        self::assertStringContainsString("label: 'admin-login'", $audit);
        self::assertStringContainsString('totalBrandExceptions', $audit);
    }

    public function testFormerBusinessBoundaryPlaceholdersDoNotSkip(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            'tests/unit/VoucherServiceValidationTest.php',
            'tests/unit/SubmissionServiceValidationTest.php',
            'tests/integration/PaymentNotifyRefundStateTest.php',
        ] as $file) {
            $source = (string) file_get_contents($root . '/' . $file);
            self::assertStringNotContainsString('markTestSkipped', $source, $file . ' 不得保留固定业务边界 skip');
        }
    }

    public function testFullE2eRunnerDoesNotAbortAfterFirstPriorityOneFailure(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/e2e/run-all.js');
        self::assertStringNotContainsString('if (!shouldContinue) break;', $source);
        self::assertStringNotContainsString('shouldContinue = false;', $source);
        self::assertStringNotContainsString('优先级 1 测试失败，跳过后续测试', $source);
    }

    public function testTrackedMarkdownMatchesGovernanceAllowlist(): void
    {
        $root = dirname(__DIR__, 2);
        $output = [];
        $exitCode = 0;
        exec(
            'git -C ' . escapeshellarg($root) . " ls-files '*.md'",
            $output,
            $exitCode
        );
        self::assertSame(0, $exitCode);

        $allowedExact = ['CONTEXT.md', 'LEGAL.md', 'README.md',
            '.cursor/skills/verify-weixunchong/features/payment-checkout.md'];
        foreach ($output as $path) {
            if (in_array($path, $allowedExact, true)) {
                continue;
            }
            self::fail('unregistered tracked markdown: ' . $path);
        }
    }
}

<?php
/**
 * 为共享 *_test 数据库的完整本地测试生命周期提供跨 worktree 互斥。
 *
 * 用法：php tools/with-test-db-lock.php <command> [args...]
 */

declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "用法：php tools/with-test-db-lock.php <command> [args...]\n");
    exit(64);
}

$root = dirname(__DIR__);
$command = ['git', '-C', $root, 'rev-parse', '--git-common-dir'];
$descriptorSpec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$git = proc_open($command, $descriptorSpec, $pipes, $root);
if (!is_resource($git)) {
    fwrite(STDERR, "无法定位 Git common directory，拒绝运行共享测试库命令。\n");
    exit(1);
}
$commonDir = trim((string) stream_get_contents($pipes[1]));
$error = trim((string) stream_get_contents($pipes[2]));
foreach ($pipes as $pipe) {
    fclose($pipe);
}
if (proc_close($git) !== 0 || $commonDir === '') {
    fwrite(STDERR, "无法定位 Git common directory，拒绝运行共享测试库命令：{$error}\n");
    exit(1);
}
if ($commonDir[0] !== '/') {
    $commonDir = $root . '/' . $commonDir;
}
$commonDir = realpath($commonDir) ?: '';
if ($commonDir === '' || !is_dir($commonDir)) {
    fwrite(STDERR, "Git common directory 不可用，拒绝运行共享测试库命令。\n");
    exit(1);
}

$lockPath = $commonDir . '/wxc-weixunchong-test.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    fwrite(STDERR, "无法创建测试库锁文件：{$lockPath}\n");
    exit(1);
}

fwrite(STDERR, "等待共享测试库锁：{$lockPath}\n");
if (!flock($lock, LOCK_EX)) {
    fclose($lock);
    fwrite(STDERR, "无法获取共享测试库锁：{$lockPath}\n");
    exit(1);
}
fwrite(STDERR, "已获取共享测试库锁：{$lockPath}\n");

$environment = getenv();
if (!is_array($environment)) {
    $environment = [];
}
$environment['WXC_TEST_DB_LOCK_HELD'] = '1';
$terminationSignal = 0;
$process = proc_open(
    array_slice($argv, 1),
    [0 => STDIN, 1 => STDOUT, 2 => STDERR],
    $childPipes,
    $root,
    $environment
);
if (!is_resource($process)) {
    flock($lock, LOCK_UN);
    fclose($lock);
    fwrite(STDERR, "无法启动受保护的测试命令。\n");
    exit(1);
}

$childStatus = proc_get_status($process);
$childPid = is_array($childStatus) ? (int) ($childStatus['pid'] ?? 0) : 0;
$childProcessGroup = false;
if ($childPid > 0 && function_exists('posix_setpgid') && posix_setpgid($childPid, $childPid)) {
    $childProcessGroup = true;
}

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
        pcntl_signal($signal, static function (int $received) use (
            &$terminationSignal,
            $process,
            $childPid,
            $childProcessGroup
        ): void {
            $terminationSignal = $received;
            if ($childProcessGroup && function_exists('posix_kill')) {
                posix_kill(-$childPid, $received);
                return;
            }
            proc_terminate($process, $received);
        });
    }
} else {
    fwrite(STDERR, "警告：pcntl 不可用，无法向受保护命令转发终止信号。\n");
}

$lastProcessStatus = null;
do {
    $lastProcessStatus = proc_get_status($process);
    if (!is_array($lastProcessStatus) || !$lastProcessStatus['running']) {
        break;
    }
    usleep(100000);
} while (true);

$status = proc_close($process);
if (
    $status === -1
    && is_array($lastProcessStatus)
    && isset($lastProcessStatus['exitcode'])
    && $lastProcessStatus['exitcode'] >= 0
) {
    $status = (int) $lastProcessStatus['exitcode'];
}
flock($lock, LOCK_UN);
fclose($lock);
if ($terminationSignal > 0) {
    exit(128 + $terminationSignal);
}
exit(is_int($status) ? $status : 1);

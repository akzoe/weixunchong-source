<?php
declare(strict_types=1);

if ($argc < 3) {
    fwrite(STDERR, "usage: php hold-test-db-lock.php <repo-root> <pid-file>\n");
    exit(64);
}

$root = realpath($argv[1]) ?: '';
$pidFile = $argv[2];
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "repo root is not a directory\n");
    exit(1);
}

$command = ['git', '-C', $root, 'rev-parse', '--git-common-dir'];
$descriptorSpec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$git = proc_open($command, $descriptorSpec, $pipes, $root);
if (!is_resource($git)) {
    fwrite(STDERR, "unable to locate git common directory\n");
    exit(1);
}
$commonDir = trim((string) stream_get_contents($pipes[1]));
$error = trim((string) stream_get_contents($pipes[2]));
foreach ($pipes as $pipe) {
    fclose($pipe);
}
if (proc_close($git) !== 0 || $commonDir === '') {
    fwrite(STDERR, "unable to locate git common directory: {$error}\n");
    exit(1);
}
if ($commonDir[0] !== '/') {
    $commonDir = $root . '/' . $commonDir;
}
$commonDir = realpath($commonDir) ?: '';
if ($commonDir === '' || !is_dir($commonDir)) {
    fwrite(STDERR, "git common directory is unusable\n");
    exit(1);
}

$lockPath = $commonDir . '/wxc-weixunchong-test.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    fwrite(STDERR, "unable to open lock file: {$lockPath}\n");
    exit(1);
}

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "shared test DB lock is held: {$lockPath}\n");
    exit(2);
}

$dir = dirname($pidFile);
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
    fwrite(STDERR, "unable to create pid directory: {$dir}\n");
    exit(1);
}
file_put_contents($pidFile, (string) getmypid());
fwrite(STDERR, "holding shared test DB lock: {$lockPath}\n");

while (true) {
    sleep(3600);
}

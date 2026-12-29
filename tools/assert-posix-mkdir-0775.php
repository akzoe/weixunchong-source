<?php
/**
 * POSIX mkdir(0775) 契约：在非绑定挂载路径上断言 mode 不被归一化。
 * 由 tools/ci-php74-docker.sh 在容器内 /tmp（tmpfs）执行。
 */
declare(strict_types=1);

$root = getenv('WXC_POSIX_MKDIR_ROOT');
if (!is_string($root) || $root === '' || !is_dir($root)) {
    fwrite(STDERR, "assert-posix-mkdir-0775: WXC_POSIX_MKDIR_ROOT must be an existing directory\n");
    exit(2);
}

$probe = rtrim($root, '/') . '/wxc_mkdir_0775_' . bin2hex(random_bytes(4));
$oldUmask = umask(0);
$ok = false;
try {
    if (!@mkdir($probe, 0775)) {
        fwrite(STDERR, "assert-posix-mkdir-0775: mkdir failed for {$probe}\n");
        exit(1);
    }
    clearstatcache(true, $probe);
    $mode = fileperms($probe) & 0777;
    if ($mode !== 0775) {
        fwrite(STDERR, sprintf("assert-posix-mkdir-0775: expected 0775 got %04o (%s)\n", $mode, $probe));
        exit(1);
    }
    fwrite(STDOUT, "assert-posix-mkdir-0775: ok {$probe} mode=0775\n");
    $ok = true;
} finally {
    umask($oldUmask);
    if (is_dir($probe)) {
        @rmdir($probe);
    }
}

exit($ok ? 0 : 1);

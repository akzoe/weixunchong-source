<?php
/**
 * Legacy shim — 转发到 bin/console queue:process。
 *
 * 保留此文件是为了 cron 配置的向后兼容；新逻辑在 core/cli/commands/ProcessPendingVouchersCommand.php。
 * 观察期（通过 cron 日志确认生效）之后可以把 crontab 切到 bin/console 并删除本文件。
 */

$args = array_slice($_SERVER['argv'] ?? $GLOBALS['argv'] ?? [], 1);
$cmd = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/console') . ' queue:process';
foreach ($args as $a) {
    $cmd .= ' ' . escapeshellarg($a);
}
passthru($cmd, $code);
exit($code);

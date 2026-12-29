<?php
/**
 * Legacy shim — 转发到 bin/console search:submit。
 *
 * 业务逻辑在 core/cli/commands/SubmitSearchCommand.php（调 core/service/SearchSubmitService.php）。
 * 保留此文件仅为 cron 向后兼容。
 */

$args = array_slice($_SERVER['argv'] ?? $GLOBALS['argv'] ?? [], 1);
$cmd = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/console') . ' search:submit';
foreach ($args as $a) {
    $cmd .= ' ' . escapeshellarg($a);
}
passthru($cmd, $code);
exit($code);

<?php
/**
 * tools/alert-webhook.php — bash → AlertWebhook 桥接脚本（Wave 4 W4-3）
 *
 * 用法：
 *   echo "告警文本" | php tools/alert-webhook.php
 *   php tools/alert-webhook.php "告警文本"
 *
 * 由 tools/health-poll.sh 在 STOP 阈值越界时调用。
 *
 * 行为：
 *   - 复用 BacklogMonitoring 告警根接口，频控（5min）/ 静默配置缺失 / 失败容错全继承
 *   - 未配置 BACKLOG_ALERT_WEBHOOK_URL 时静默 exit 0
 *   - 失败也 exit 0（告警失败不应让监控脚本退出非零）
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php';
require_once APP_ROOT . '/core/EnvConfig.php';

// 读 stdin 或 argv[1]
$text = '';
if ($argc > 1) {
    $text = (string) $argv[1];
} else {
    $text = stream_get_contents(STDIN) ?: '';
}
$text = trim($text);

if ($text === '') {
    fwrite(STDERR, "usage: echo 'msg' | php tools/alert-webhook.php  OR  php tools/alert-webhook.php 'msg'\n");
    exit(0);
}

// 加 host 前缀，让多机告警可分辨
$prefix = '[' . gethostname() . '] ';
AlertWebhook::send($prefix . $text);
exit(0);

<?php
/**
 * 埋点最小集 - PV 统计
 *
 * 用法：<img src="/track.php?page=home&t=<?=time()?>" class="is-tracking-pixel" alt="">
 *
 * 日志格式：timestamp|page|ip|ua
 * 日志路径：logs/pageview-YYYYMMDD.log
 *
 * 安全（W7-6）：
 *   - UA 写入前 strip CR/LF，防止日志注入伪造行
 *   - 每 IP 60 秒最多 60 次（约 1 PV/秒），防止磁盘填充 DoS
 */

// 禁止直接访问（必须有 page 参数）
if (!isset($_GET['page']) || trim($_GET['page']) === '') {
    http_response_code(204);
    exit;
}

$page = preg_replace('/[^a-z0-9_-]/i', '', trim($_GET['page']));
if ($page === '') {
    http_response_code(204);
    exit;
}

$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

// W7-6：每 IP 60s 最多 60 次（约 1 PV/秒），fail-open 防止限流自身故障阻断埋点
require_once __DIR__ . '/core/modules/Logging/Logger.php';
require_once __DIR__ . '/core/modules/RateLimit/RateLimiter.php';
if (!RateLimiter::check('track_' . $ip, 60, 60)) {
    http_response_code(429);
    exit;
}

$timestamp = date('Y-m-d H:i:s');
$ua = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
// W7-6：strip CR/LF 防日志注入（攻击者用换行伪造整行日志）
$ua = str_replace(["\r", "\n"], ' ', $ua);
// 控制单行长度，避免超长 UA 撑爆磁盘
if (strlen($ua) > 512) {
    $ua = substr($ua, 0, 512);
}

// 日志目录
$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}

$logFile = $logDir . '/pageview-' . date('Ymd') . '.log';
$logLine = sprintf("%s|%s|%s|%s\n", $timestamp, $page, $ip, $ua);

// 异步写入（不阻塞页面）
@file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);

// 返回 1x1 透明 GIF
http_response_code(200);
header('Content-Type: image/gif');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

// 1x1 透明 GIF（43 字节）
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

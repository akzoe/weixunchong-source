<?php

/**
 * RateLimiter — 文件型固定窗口限流（flock 互斥）。
 *
 * 存储：`core/rate_limit/<md5(key)>.txt`，每次 `check()` 开 flock(LOCK_EX)，
 *       truncate-rewind-write 更新状态。
 *
 * ⚠️ 窗口类型（2026-04-26 明确）：
 *   本实现为**固定窗口**计数器（窗口过期后重置），非滑动窗口。
 *   窗口边界处瞬时吞吐量可达 2×limit。当前业务场景可接受。
 *
 * ⚠️ 单机约束（2026-04-24 明确）：
 *   flock 仅在**同一文件系统内**的进程间互斥。多台 PHP-FPM / 容器实例
 *   挂不同本地盘时，每实例独立计数——实际生效阈值 ≈ N × 配置 limit。
 *
 * 部署建议：
 *   - 单机生产：本类作为唯一限流层足够
 *   - 多机生产：必须叠加以下之一作为第一道防线：
 *     · Nginx `limit_req_zone` / `limit_conn_zone`（单机共享内存，零代码）
 *     · 网关层限流（ALB / API Gateway / CDN WAF）
 *     · 共享后端（Redis INCR / MySQL UPSERT）——当前未实现；如需新建
 *       `RateLimiterRedis` 并通过依赖倒置切换
 *
 * 语义：
 *   - 文件打开 / flock / 状态写入连续失败达到阈值后 fail-close
 *   - 按上次清理时间限频清理 1 天以上旧文件，无 GC 线程
 *   - key 至少应包含 openid（或 md5(openid)）避免 NAT 穿透，见 AGENTS.md
 *
 * @see AGENTS.md Local Rules
 */
class RateLimiter
{
    private static $storageDir = __DIR__ . '/../../rate_limit/';
    private const BACKEND_FAILURE_FAIL_CLOSE_THRESHOLD = 3;
    private const CLEANUP_INTERVAL_SECONDS = 3600;
    private static $backendFailureCount = 0;
    private static $lastCleanupAt = 0;

    /**
     * @param string $key  唯一标识（如 IP + 动作名）
     * @param int    $limit  窗口内最大请求数
     * @param int    $window 时间窗口（秒）
     * @return bool 允许返回 true，超限返回 false；文件/锁连续异常后 fail-close
     */
    public static function check($key, $limit, $window)
    {
        $limit  = max(1, min(10000, (int)$limit));
        $window = max(1, min(86400, (int)$window));
        $key    = (string)$key;
        if ($key === '') {
            return true;
        }

        if (!file_exists(self::$storageDir)) {
            @mkdir(self::$storageDir, 0750, true);
        }

        $file = self::$storageDir . md5($key) . '.txt';
        $now  = time();

        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return self::handleBackendFailure('无法打开限流文件', $file);
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return self::handleBackendFailure('无法获取文件锁', $file);
        }

        $allowed = self::checkRateLimit($fp, $now, $limit, $window, $file);
        flock($fp, LOCK_UN);
        fclose($fp);

        self::cleanupIfDue($now);

        return $allowed;
    }

    /**
     * Inspect a failure budget before verifying a sensitive credential. Unlike
     * check(), this does not consume successful-operation quota. An unavailable
     * store blocks the operation immediately; the legacy check policy is intact.
     */
    public static function isBlocked(string $key, int $limit, int $window): bool
    {
        if ($key === '') { return true; }
        $limit = max(1, min(10000, $limit));
        $window = max(1, min(86400, $window));
        if (!file_exists(self::$storageDir)) {
            @mkdir(self::$storageDir, 0750, true);
        }
        $fp = @fopen(self::$storageDir . md5($key) . '.txt', 'c+');
        if (!$fp) {
            Logger::channel('security')->warning('[RateLimiter] Sensitive preflight unavailable: fail-closed');
            return true;
        }
        try {
            if (!flock($fp, LOCK_SH)) { return true; }
            $content = fread($fp, 1024);
            if ($content === false) { return true; }
            $now = time();
            return !self::calculateAllowed(self::parseRateLimitData($content, $now), $now, $limit, $window);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private static function checkRateLimit($fp, int $now, int $limit, int $window, string $file): bool
    {
        $content = fread($fp, 1024);
        if ($content === false) {
            return self::handleBackendFailure('无法读取限流文件', $file);
        }

        $data = self::parseRateLimitData($content, $now);
        $allowed = self::calculateAllowed($data, $now, $limit, $window);
        $writeOk = self::updateRateLimitState($fp, $data, $now, $limit, $window, $allowed);

        if ($writeOk) {
            self::resetBackendFailure();
            return $allowed;
        }

        return self::handleBackendFailure('无法写入限流状态', $file);
    }

    private static function parseRateLimitData(string $content, int $now): array
    {
        $data = $content ? explode('|', $content) : [];
        $startTime = isset($data[0]) ? (int)$data[0] : 0;
        $count = isset($data[1]) ? (int)$data[1] : 0;

        // 防御异常数据
        if ($count < 0 || $count > 1000000) { 
            $count = 0; 
        }
        if ($startTime < 0 || $startTime > $now + 60) { 
            $startTime = 0; 
        }

        return ['startTime' => $startTime, 'count' => $count];
    }

    private static function calculateAllowed(array $data, int $now, int $limit, int $window): bool
    {
        if ($now - $data['startTime'] > $window) {
            return true; // 窗口过期，重置
        }
        
        return $data['count'] < $limit;
    }

    private static function updateRateLimitState($fp, array $data, int $now, int $limit, int $window, bool $allowed): bool
    {
        if ($now - $data['startTime'] > $window) {
            return self::writeState($fp, $now, 1);
        }
        
        if ($allowed) {
            return self::writeState($fp, $data['startTime'], $data['count'] + 1);
        }
        
        return true; // 不需要写入，但状态有效
    }

    /**
     * Returns the remaining fixed-window wait without changing the counter.
     * A read failure returns zero: the server remains the rate-limit authority.
     */
    public static function retryAfterSeconds(string $key, int $window): int
    {
        $key = trim($key);
        $window = max(1, min(86400, $window));
        if ($key === '') {
            return 0;
        }

        $file = self::$storageDir . md5($key) . '.txt';
        $fp = @fopen($file, 'r');
        if (!$fp || !flock($fp, LOCK_SH)) {
            if ($fp) {
                fclose($fp);
            }
            return 0;
        }
        $content = fread($fp, 1024);
        flock($fp, LOCK_UN);
        fclose($fp);
        if ($content === false || $content === '') {
            return 0;
        }
        $data = explode('|', $content);
        $startTime = isset($data[0]) ? (int) $data[0] : 0;
        $now = time();
        if ($startTime <= 0 || $startTime > $now + 60) {
            return 0;
        }
        return max(0, ($startTime + $window + 1) - $now);
    }

    /** 原子写入状态 */
    private static function writeState($fp, int $startTime, int $count): bool
    {
        $payload = $startTime . '|' . $count;
        if (!ftruncate($fp, 0)) {
            return false;
        }
        if (!rewind($fp)) {
            return false;
        }
        return fwrite($fp, $payload) === strlen($payload);
    }

    private static function handleBackendFailure(string $message, string $file): bool
    {
        self::$backendFailureCount++;
        $failClosed = self::$backendFailureCount >= self::BACKEND_FAILURE_FAIL_CLOSE_THRESHOLD;
        $mode = $failClosed ? 'fail-close' : 'fail-open';
        Logger::channel('security')->warning("[RateLimiter] {$message}: {$file} - {$mode} consecutive_failures=" . self::$backendFailureCount);
        return !$failClosed;
    }

    private static function resetBackendFailure(): void
    {
        self::$backendFailureCount = 0;
    }

    private static function cleanupIfDue(int $now): void
    {
        if (self::$lastCleanupAt > 0 && ($now - self::$lastCleanupAt) < self::CLEANUP_INTERVAL_SECONDS) {
            return;
        }
        self::$lastCleanupAt = $now;
        self::cleanup($now);
    }

    private static function cleanup(?int $now = null): void
    {
        $dir = self::$storageDir;
        if (!is_dir($dir)) return;
        $now = $now ?? time();
        foreach (glob($dir . '*.txt') as $file) {
            if ($now - filemtime($file) > 86400) {
                @unlink($file);
            }
        }
    }
}

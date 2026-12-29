<?php
/**
 * 告警过滤器 — 基于 QXS 噪声过滤原理（#T.16.1-#T.16.8）
 *
 * 功能：
 *   - 过滤偶发性噪声（如网络抖动导致的单次失败）
 *   - 连续失败阈值：连续 N 次失败才触发告警
 *   - 告警去重：相同告警在时间窗口内只触发一次
 *
 * QXS 理论映射：
 *   - #T.16.1-#T.16.8 噪声过滤原理：使用低通滤波器过滤高频噪声
 *   - #T.09.1 随机输入原理：区分系统性故障和随机扰动
 *
 * 使用示例：
 *   if (AlertFilter::shouldAlert('wxpay_query_failed', $isError)) {
 *       Logger::channel('alert')->error('微信支付查询连续失败');
 *       // 发送告警通知
 *   }
 *
 * 存储：使用文件系统存储状态（tmp/alert_filter/），避免引入 Redis 依赖
 */

class AlertFilter
{
    /** 连续失败阈值：连续 3 次失败才告警（#T.16.1 噪声过滤） */
    private const NOISE_THRESHOLD = 3;

    /** 告警去重窗口：相同告警在 5 分钟内只触发一次 */
    private const DEDUP_WINDOW_SECONDS = 300;

    /**
     * 判断是否应该触发告警
     *
     * @param string $key 告警键（如 'wxpay_query_failed'）
     * @param bool $isError 当前是否为错误状态
     * @return bool 是否应该触发告警
     */
    public static function shouldAlert(string $key, bool $isError): bool
    {
        // 边界验证：key 非空且长度不超过 100 字符
        if ($key === '' || strlen($key) > 100) {
            return false;
        }

        if (!$isError) {
            // 成功 → 重置计数器
            self::resetCounter($key);
            return false;
        }

        // 失败 → 增加计数器
        $count = self::incrementCounter($key);

        // 未达到阈值 → 不告警
        if ($count < self::NOISE_THRESHOLD) {
            return false;
        }

        // 达到阈值 → 检查去重窗口
        if (self::isInDedupWindow($key)) {
            return false; // 去重窗口内，不重复告警
        }

        // 触发告警，记录告警时间
        self::recordAlert($key);
        return true;
    }

    /**
     * 重置计数器（成功时调用）
     */
    private static function resetCounter(string $key): void
    {
        $file = self::getCounterFile($key);
        @unlink($file);
    }

    /**
     * 增加计数器（失败时调用）
     */
    private static function incrementCounter(string $key): int
    {
        $file = self::getCounterFile($key);
        $dir = dirname($file);

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return 1;
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return 1;
        }

        $content = stream_get_contents($fp);
        $state = $content ? json_decode($content, true) : null;

        // 边界保护：JSON 解析失败或数据损坏时重置
        if (!is_array($state)) {
            $state = ['count' => 0, 'first_error_at' => time()];
        }

        // 边界保护：时间值必须是正整数
        if (!isset($state['first_error_at']) || $state['first_error_at'] <= 0) {
            $state['first_error_at'] = time();
        }

        // 边界保护：计数器上限防止溢出（PHP_INT_MAX 安全）
        if ($state['count'] < PHP_INT_MAX) {
            $state['count']++;
        }
        $state['last_error_at'] = time();

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($state));
        flock($fp, LOCK_UN);
        fclose($fp);

        return $state['count'];
    }

    /**
     * 检查是否在去重窗口内
     */
    private static function isInDedupWindow(string $key): bool
    {
        $file = self::getAlertFile($key);
        if (!file_exists($file)) {
            return false;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return false;
        }

        $state = json_decode($content, true);
        if (!is_array($state) || !isset($state['last_alert_at'])) {
            return false;
        }

        // 边界保护：时间值必须为正整数
        $lastAlert = (int) $state['last_alert_at'];
        if ($lastAlert <= 0) {
            return false;
        }

        $elapsed = time() - $lastAlert;
        return $elapsed < self::DEDUP_WINDOW_SECONDS;
    }

    /**
     * 记录告警时间
     */
    private static function recordAlert(string $key): void
    {
        $file = self::getAlertFile($key);
        $dir = dirname($file);

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $state = [
            'last_alert_at' => time(),
            'alert_count' => self::getAlertCount($key) + 1,
        ];

        @file_put_contents($file, json_encode($state), LOCK_EX);
    }

    /**
     * 获取告警次数
     */
    private static function getAlertCount(string $key): int
    {
        $file = self::getAlertFile($key);
        if (!file_exists($file)) {
            return 0;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return 0;
        }

        $state = json_decode($content, true);
        return is_array($state) && isset($state['alert_count']) ? (int) $state['alert_count'] : 0;
    }

    /**
     * 获取计数器文件路径
     */
    private static function getCounterFile(string $key): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $key);
        return $root . '/tmp/alert_filter/counter_' . $safeKey . '.json';
    }

    /**
     * 获取告警文件路径
     */
    private static function getAlertFile(string $key): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $key);
        return $root . '/tmp/alert_filter/alert_' . $safeKey . '.json';
    }

    /**
     * 获取所有告警状态（用于监控面板）
     */
    public static function getAllAlerts(): array
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $dir = $root . '/tmp/alert_filter';

        if (!is_dir($dir)) {
            return [];
        }

        $alerts = [];
        $files = glob($dir . '/alert_*.json');

        foreach ($files as $file) {
            $key = preg_replace('/^alert_|\.json$/', '', basename($file));
            // 边界保护：跳过空 key
            if ($key === '') {
                continue;
            }
            $content = @file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $state = json_decode($content, true);
            if (is_array($state)) {
                $alerts[$key] = $state;
            }
        }

        return $alerts;
    }

    /**
     * 清理过期状态（超过 24 小时未更新的计数器和告警）
     */
    public static function cleanup(): int
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $dir = $root . '/tmp/alert_filter';

        if (!is_dir($dir)) {
            return 0;
        }

        $deleted = 0;
        $files = glob($dir . '/*.json');
        $now = time();

        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false) {
                continue;
            }

            // 超过 24 小时未更新 → 删除
            if (($now - $mtime) > 86400) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }
}

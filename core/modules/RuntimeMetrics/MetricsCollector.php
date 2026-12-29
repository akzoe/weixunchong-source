<?php
/**
 * 指标采集器 — 基于 QXS 采样伺服机制原理（#T.07.1）
 *
 * 功能：
 *   - 记录支付响应时间、成功率、重试次数等关键指标
 *   - 聚合指标：p50/p95/p99、平均值、成功率
 *   - 支持时间窗口采样（默认 60 秒）
 *
 * QXS 理论映射：
 *   - #T.07.1 离散控制公理：指标采样仅在离散时刻进行，不依赖连续值
 *   - #T.07.4 采样系统稳定性准则：采样频率必须满足 Nyquist 准则，避免混叠
 *   - #T.16.1-#T.16.8 噪声过滤原理：使用滑动窗口平滑噪声
 *
 * 使用示例：
 *   $start = microtime(true);
 *   $result = $wxPay->createJsBizPackage(...);
 *   $latency = (microtime(true) - $start) * 1000; // ms
 *   MetricsCollector::recordPaymentLatency('wxpay', $latency);
 *   MetricsCollector::recordPaymentSuccess('wxpay', !empty($result['success']));
 *
 * 存储：使用文件系统存储指标（tmp/metrics/），避免引入 Redis 依赖
 */

class MetricsCollector
{
    /** 采样窗口：60 秒（#T.07.1 离散控制公理） */
    private const SAMPLE_WINDOW_SECONDS = 60;

    /** 指标类型 */
    private const METRIC_LATENCY = 'latency';
    private const METRIC_SUCCESS = 'success';
    private const METRIC_RETRY = 'retry';
    private const METRIC_CIRCUIT_BREAKER = 'circuit_breaker';

    /**
     * 记录支付响应时间（毫秒）
     *
     * @param string $service 服务名称（如 'wxpay', 'alipay'）
     * @param float $latency 响应时间（毫秒）
     */
    public static function recordPaymentLatency(string $service, float $latency): void
    {
        self::pushMetric($service, self::METRIC_LATENCY, $latency);
    }

    /**
     * 记录支付成功/失败
     *
     * @param string $service 服务名称
     * @param bool $success 是否成功
     */
    public static function recordPaymentSuccess(string $service, bool $success): void
    {
        self::pushMetric($service, self::METRIC_SUCCESS, $success ? 1 : 0);
    }

    /**
     * 记录重试次数
     *
     * @param string $service 服务名称
     * @param int $retryCount 重试次数
     */
    public static function recordRetryCount(string $service, int $retryCount): void
    {
        self::pushMetric($service, self::METRIC_RETRY, $retryCount);
    }

    /**
     * 记录熔断器触发。
     *
     * @param string $service 服务名称
     * @param int $count 本批真实 CLOSED/HALF_OPEN → OPEN 转换次数
     */
    public static function recordCircuitBreakerTrip(string $service, int $count = 1): void
    {
        $count = max(0, $count);
        for ($i = 0; $i < $count; $i++) {
            self::pushMetric($service, self::METRIC_CIRCUIT_BREAKER, 1);
        }
    }

    /**
     * 聚合指标：计算 p50/p95/p99、平均值、成功率
     *
     * @param string $service 服务名称
     * @param int $windowCount 聚合窗口数（默认 5，即最近 5 分钟）
     * @return array 聚合结果
     */
    public static function aggregate(string $service, int $windowCount = 5): array
    {
        $windows = self::loadRecentWindows($service, $windowCount);
        if (empty($windows)) {
            return self::getEmptyAggregation();
        }

        // 提取所有指标值
        $latencies = [];
        $successes = [];
        $retries = [];
        $circuitBreakers = 0;

        foreach ($windows as $window) {
            if (isset($window['metrics'][self::METRIC_LATENCY])) {
                $latencies = array_merge($latencies, $window['metrics'][self::METRIC_LATENCY]);
            }
            if (isset($window['metrics'][self::METRIC_SUCCESS])) {
                $successes = array_merge($successes, $window['metrics'][self::METRIC_SUCCESS]);
            }
            if (isset($window['metrics'][self::METRIC_RETRY])) {
                $retries = array_merge($retries, $window['metrics'][self::METRIC_RETRY]);
            }
            if (isset($window['metrics'][self::METRIC_CIRCUIT_BREAKER])) {
                $circuitBreakers += array_sum($window['metrics'][self::METRIC_CIRCUIT_BREAKER]);
            }
        }

        return [
            'latency' => [
                'p50' => self::percentile($latencies, 50),
                'p95' => self::percentile($latencies, 95),
                'p99' => self::percentile($latencies, 99),
                'avg' => self::average($latencies),
                'count' => count($latencies),
            ],
            'success_rate' => self::average($successes),
            'retry' => [
                'avg' => self::average($retries),
                'max' => empty($retries) ? 0 : max($retries),
                'count' => count($retries),
            ],
            'circuit_breaker_trips' => $circuitBreakers,
            'window_count' => count($windows),
            'time_range' => [
                'start' => $windows[0]['window_start'] ?? null,
                'end' => end($windows)['window_end'] ?? null,
            ],
        ];
    }

    /**
     * 获取所有服务的聚合指标（用于监控面板）
     *
     * @param int $windowCount 聚合窗口数
     * @return array 所有服务的聚合结果
     */
    public static function aggregateAll(int $windowCount = 5): array
    {
        $services = self::getAllServices();
        $result = [];

        foreach ($services as $service) {
            $result[$service] = self::aggregate($service, $windowCount);
        }

        return $result;
    }

    /**
     * 推送指标到当前窗口
     */
    private static function pushMetric(string $service, string $metricType, $value): void
    {
        $windowId = self::getCurrentWindowId();
        $file = self::getWindowFile($service, $windowId);
        $dir = dirname($file);

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // 加锁读取当前窗口
        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return;
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return;
        }

        $content = stream_get_contents($fp);
        $window = $content ? json_decode($content, true) : null;

        if (!is_array($window)) {
            $window = [
                'window_id' => $windowId,
                'window_start' => date('Y-m-d H:i:s', $windowId),
                'window_end' => date('Y-m-d H:i:s', $windowId + self::SAMPLE_WINDOW_SECONDS),
                'metrics' => [],
            ];
        }

        // 追加指标值
        if (!isset($window['metrics'][$metricType])) {
            $window['metrics'][$metricType] = [];
        }
        $window['metrics'][$metricType][] = $value;

        // 写回文件
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($window, JSON_PRETTY_PRINT));
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /**
     * 加载最近 N 个窗口的数据
     */
    private static function loadRecentWindows(string $service, int $count): array
    {
        $currentWindowId = self::getCurrentWindowId();
        $windows = [];

        for ($i = 0; $i < $count; $i++) {
            $windowId = $currentWindowId - ($i * self::SAMPLE_WINDOW_SECONDS);
            $file = self::getWindowFile($service, $windowId);

            if (!file_exists($file)) {
                continue;
            }

            $content = @file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $window = json_decode($content, true);
            if (is_array($window)) {
                $windows[] = $window;
            }
        }

        return array_reverse($windows); // 按时间正序返回
    }

    /**
     * 获取当前窗口 ID（Unix 时间戳，向下取整到窗口边界）
     */
    private static function getCurrentWindowId(): int
    {
        return (int) (floor(time() / self::SAMPLE_WINDOW_SECONDS) * self::SAMPLE_WINDOW_SECONDS);
    }

    /**
     * 获取窗口文件路径
     */
    private static function getWindowFile(string $service, int $windowId): string
    {
        return self::getServiceDir($service) . '/' . $windowId . '.json';
    }

    /**
     * 获取服务目录
     */
    private static function getServiceDir(string $service): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $safeService = preg_replace('/[^a-zA-Z0-9_-]/', '_', $service);
        return $root . '/tmp/metrics/' . $safeService;
    }

    /**
     * 获取所有服务列表
     */
    private static function getAllServices(): array
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $dir = $root . '/tmp/metrics';

        if (!is_dir($dir)) {
            return [];
        }

        $services = [];
        $entries = scandir($dir);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $services[] = $entry;
            }
        }

        return $services;
    }

    /**
     * 计算百分位数
     */
    private static function percentile(array $values, float $percentile): ?float
    {
        if (empty($values)) {
            return null;
        }

        sort($values);
        $index = (int) ceil((count($values) * $percentile / 100)) - 1;
        $index = max(0, min($index, count($values) - 1));

        return $values[$index];
    }

    /**
     * 计算平均值
     */
    private static function average(array $values): ?float
    {
        if (empty($values)) {
            return null;
        }

        return array_sum($values) / count($values);
    }

    /**
     * 获取空聚合结果
     */
    private static function getEmptyAggregation(): array
    {
        return [
            'latency' => [
                'p50' => null,
                'p95' => null,
                'p99' => null,
                'avg' => null,
                'count' => 0,
            ],
            'success_rate' => null,
            'retry' => [
                'avg' => null,
                'max' => 0,
                'count' => 0,
            ],
            'circuit_breaker_trips' => 0,
            'window_count' => 0,
            'time_range' => [
                'start' => null,
                'end' => null,
            ],
        ];
    }
}

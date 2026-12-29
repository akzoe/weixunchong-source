<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/RuntimeMetrics/MetricsCollector.php';

/**
 * MetricsCollector record→aggregate 行为契约守护。
 *
 * 背景：MetricsCollector 是活代码（微信/支付宝回调记录支付时延、RefundsRetryProcessor 记录重试、
 * HealthCheck 聚合展示），但此前仅被源码 grep smoke，聚合算法（p50/p95/p99 最近秩百分位 + 成功率 + 重试）
 * 零行为测试。本测试通过公有 API 钉死聚合数值，防止百分位/平均口径被改坏。
 *
 * 状态文件落在 APP_ROOT/tmp/metrics/<service>/；用独立 service 名隔离并在 tearDown 清理。
 */
final class MetricsCollectorTest extends TestCase
{
    /** @var string[] */
    private array $services = [];

    private function uniqueService(string $tag): string
    {
        $svc = 'phpunit_' . $tag . '_' . bin2hex(random_bytes(4));
        $this->services[] = $svc;
        return $svc;
    }

    protected function tearDown(): void
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        foreach ($this->services as $svc) {
            $dir = $root . '/tmp/metrics/' . $svc;
            foreach (glob($dir . '/*.json') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->services = [];
        parent::tearDown();
    }

    public function testAggregateComputesNearestRankPercentilesAndAverage(): void
    {
        $svc = $this->uniqueService('latency');
        foreach ([10, 20, 30, 40, 50, 60, 70, 80, 90, 100] as $ms) {
            MetricsCollector::recordPaymentLatency($svc, (float) $ms);
        }

        $agg = MetricsCollector::aggregate($svc);

        $this->assertSame(10, $agg['latency']['count']);
        $this->assertEqualsWithDelta(55.0, $agg['latency']['avg'], 0.0001);
        // 最近秩：p50 → ceil(10*0.5)=5 → 第 5 个（50）；p95 → ceil(9.5)=10 → 第 10 个（100）
        $this->assertEqualsWithDelta(50.0, $agg['latency']['p50'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $agg['latency']['p95'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $agg['latency']['p99'], 0.0001);
    }

    public function testAggregateComputesSuccessRateAndRetryStats(): void
    {
        $svc = $this->uniqueService('rate');
        foreach ([true, true, true, true, true, true, true, true, false, false] as $ok) {
            MetricsCollector::recordPaymentSuccess($svc, $ok);
        }
        foreach ([1, 2, 3] as $r) {
            MetricsCollector::recordRetryCount($svc, $r);
        }

        $agg = MetricsCollector::aggregate($svc);

        $this->assertEqualsWithDelta(0.8, $agg['success_rate'], 0.0001, '成功率应为 8/10');
        $this->assertEqualsWithDelta(2.0, $agg['retry']['avg'], 0.0001);
        $this->assertSame(3, $agg['retry']['max']);
        $this->assertSame(3, $agg['retry']['count']);
    }

    public function testAggregateOfUnknownServiceReturnsEmptyShape(): void
    {
        $svc = $this->uniqueService('empty'); // 未写入任何指标
        $agg = MetricsCollector::aggregate($svc);

        $this->assertSame([
            'latency' => ['p50' => null, 'p95' => null, 'p99' => null, 'avg' => null, 'count' => 0],
            'success_rate' => null,
            'retry' => ['avg' => null, 'max' => 0, 'count' => 0],
            'circuit_breaker_trips' => 0,
            'window_count' => 0,
            'time_range' => ['start' => null, 'end' => null],
        ], $agg);
    }

    public function testCircuitBreakerTripsAreCounted(): void
    {
        $svc = $this->uniqueService('cb');
        MetricsCollector::recordCircuitBreakerTrip($svc);
        MetricsCollector::recordCircuitBreakerTrip($svc);

        $agg = MetricsCollector::aggregate($svc);
        $this->assertSame(2, $agg['circuit_breaker_trips']);
    }

    /** @param array<string,array<int,mixed>> $metrics */
    private function writeWindow(string $svc, int $windowId, array $metrics): void
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $dir = $root . '/tmp/metrics/' . $svc;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $window = [
            'window_id' => $windowId,
            'window_start' => date('Y-m-d H:i:s', $windowId),
            'window_end' => date('Y-m-d H:i:s', $windowId + 60),
            'metrics' => $metrics,
        ];
        file_put_contents($dir . '/' . $windowId . '.json', json_encode($window));
    }

    private function currentWindowId(): int
    {
        return (int) (floor(time() / 60) * 60);
    }

    public function testAggregateMergesMetricValuesAcrossWindows(): void
    {
        $svc = $this->uniqueService('multiwindow');
        $now = $this->currentWindowId();
        $this->writeWindow($svc, $now, ['latency' => [10.0]]);
        $this->writeWindow($svc, $now - 60, ['latency' => [20.0]]);

        $agg = MetricsCollector::aggregate($svc);

        $this->assertSame(2, $agg['window_count']);
        $this->assertSame(2, $agg['latency']['count']);
        $this->assertEqualsWithDelta(15.0, $agg['latency']['avg'], 0.0001);
    }

    public function testAggregateAllEnumeratesServiceDirectoriesAndDefaultsToFiveWindows(): void
    {
        $svcA = $this->uniqueService('alla');
        $svcB = $this->uniqueService('allb');
        $now = $this->currentWindowId();
        for ($i = 0; $i < 6; $i++) {
            $this->writeWindow($svcA, $now - 60 * $i, ['latency' => [1.0]]);
        }
        $this->writeWindow($svcB, $now, ['success' => [1]]);

        $all = MetricsCollector::aggregateAll();

        $this->assertArrayHasKey($svcA, $all);
        $this->assertArrayHasKey($svcB, $all);
        $this->assertSame(5, $all[$svcA]['window_count'], 'aggregateAll 默认聚合最近 5 个窗口');
        foreach (['.', '..'] as $dot) {
            $this->assertArrayNotHasKey($dot, $all, 'scandir 点目录不得进入服务列表');
        }
    }

    public function testPercentileSortsValuesBeforePickingRank(): void
    {
        $svc = $this->uniqueService('unsorted');
        $this->writeWindow($svc, $this->currentWindowId(), ['latency' => [100.0, 1.0, 50.0]]);

        $agg = MetricsCollector::aggregate($svc);

        $this->assertSame(50.0, $agg['latency']['p50']);
        $this->assertSame(100.0, $agg['latency']['p95']);
    }

    public function testPercentileCeilRankAndZeroClampOnEdgeSizes(): void
    {
        $svc = $this->uniqueService('rank');
        $values = [];
        for ($i = 1; $i <= 51; $i++) {
            $values[] = (float) $i;
        }
        $this->writeWindow($svc, $this->currentWindowId(), ['latency' => $values]);

        $agg = MetricsCollector::aggregate($svc);

        // ceil(51*99/100)=51 → 第 51 个元素（51.0）；round 或 /101 都会错取第 50 个
        $this->assertSame(51.0, $agg['latency']['p99']);

        $single = $this->uniqueService('single');
        $this->writeWindow($single, $this->currentWindowId(), ['latency' => [7.0]]);
        $aggSingle = MetricsCollector::aggregate($single);
        $this->assertSame(7.0, $aggSingle['latency']['p50']);
        $this->assertSame(7.0, $aggSingle['latency']['p99']);
    }
}

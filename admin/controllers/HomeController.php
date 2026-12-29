<?php

require_once __DIR__ . '/../DashboardController.php';
require_once __DIR__ . '/../../core/modules/AdminHealth/AdminHealthInterface.php';

/**
 * Admin 首页（MVP 收敛 · 2026-05-11）
 *
 * 4 个核心运营数字 + 异常时健康告警条：
 *   1. 今日 GMV
 *   2. 待审退款数（wx_refund_requests.status='pending'）
 *   3. 补偿队列待处理（wx_pending_vouchers.status='pending'）
 *   4. 补偿队列失败（wx_pending_vouchers.status='failed'）
 *
 * 删除：套餐分布 / 支付渠道 / 7 天趋势 / 草稿 donut / 6 KPI / expiring-banner（已合并到健康告警）
 *
 * 缓存：60s 文件缓存（admin 高频访问，但 SQL 数量从 9 降到 4，缓存压力小）
 */
class DashboardHomeController extends DashboardController {

    public function index() {
        $cacheFile = __DIR__ . '/../../tmp/dashboard_stats.cache';
        $stats = null;

        if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 60)) {
            $json = file_get_contents($cacheFile);
            if ($json) {
                $stats = json_decode($json, true);
            }
        }

        if (!$stats) {
            $stats = $this->collectStats();

            $cacheDir = dirname($cacheFile);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0755, true);
            }
            $payload = json_encode($stats, JSON_UNESCAPED_UNICODE);
            $bytes = @file_put_contents($cacheFile, $payload, LOCK_EX);
            if ($bytes === false || $bytes < strlen($payload)) {
                Logger::channel('admin')->warning(sprintf(
                    '[DashboardHomeController] failed to persist stats cache: file=%s bytes=%s expected=%d',
                    $cacheFile, var_export($bytes, true), strlen($payload)
                ));
            }
        }

        $viewData = $stats;
        if ($this->renderWorkspace('home', $viewData)) {
            return;
        }
        require __DIR__ . '/../views/home/index.php';
    }

    private function collectStats(): array
    {
        return AdminHealthInterface::homeBoard($this->db);
    }
}

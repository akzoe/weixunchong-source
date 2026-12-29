<?php
/**
 * db:cleanup — 历史数据清理（cron 主调度）。
 *
 * 对应旧脚本：tasks/cleanup_historical_data.php
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CleanupHistoricalDataCommand extends WxcCommand
{
    protected static $defaultName = 'db:cleanup';
    protected static $defaultDescription = '历史数据清理（pending_vouchers + refund_requests 过期行）';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            require_once APP_ROOT . '/core/modules/HistoricalMaintenance/HistoricalDataCleaner.php';
            require_once APP_ROOT . '/core/modules/AlertFiltering/AlertFilter.php';

            $start = $this->timestamp();
            $result = HistoricalDataCleaner::run();
            // 告警状态文件同窗清理：>24h 未更新的 counter/alert 会永久滞留 tmp/alert_filter，
            // 污染 HealthCheck 面板的 getAllAlerts()；AlertFilter::cleanup 此前无任何调用方。
            $alertFilesDeleted = AlertFilter::cleanup();

            $output->writeln(sprintf(
                "%s [START] Cleaning records older than %s",
                $start,
                $result['cutoff'] ?? '-'
            ));
            $output->writeln(sprintf(
                "%s [DONE] pending_vouchers:%s refund_requests:%s alert_filter_files:%d",
                $this->timestamp(),
                $result['pending_vouchers'] ?? 0,
                $result['refund_requests'] ?? 0,
                $alertFilesDeleted
            ));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Logger::channel('cli')->error('[CleanupHistoricalDataCommand] 执行失败: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $output->writeln(sprintf(
                '%s [ERROR] %s',
                $this->timestamp(),
                $e->getMessage()
            ));
            return Command::FAILURE;
        }
    }
}

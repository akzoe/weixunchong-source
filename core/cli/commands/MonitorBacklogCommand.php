<?php
/**
 * backlog:monitor — 积压告警监控（cron 主调度）。
 *
 * 对应旧脚本：tasks/monitor_backlog.php
 * 退出码：0 = 正常；1 = 有积压（便于 cron/监控识别）。
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class MonitorBacklogCommand extends WxcCommand
{
    protected static $defaultName = 'backlog:monitor';
    protected static $defaultDescription = '积压告警监控（有积压时以非零退出码返回）';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            require_once APP_ROOT . '/core/modules/BacklogMonitoring/BacklogMonitor.php';
            $result = BacklogMonitor::run();

            if (empty($result['issues'])) {
                $output->writeln(sprintf('[%s] [OK] no backlog', $result['timestamp']));
                return Command::SUCCESS;
            }

            foreach ($result['issues'] as $issue) {
                $safeIssue = BacklogMonitor::sanitizeIssueForLog($issue);
                $output->writeln(sprintf(
                    '[%s] [ALERT] %s count=%s threshold=%s%s',
                    $result['timestamp'],
                    $safeIssue['type'],
                    $safeIssue['count'] ?? '-',
                    $safeIssue['threshold'] ?? '-',
                    isset($safeIssue['error']) ? " error={$safeIssue['error']}" : ''
                ));
            }
            return Command::FAILURE;
        } catch (\Throwable $e) {
            Logger::channel('cli')->error('[MonitorBacklogCommand] 执行失败: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $output->writeln(sprintf(
                '[%s] [ERROR] %s',
                date('Y-m-d H:i:s'),
                $e->getMessage()
            ));
            return Command::FAILURE;
        }
    }
}

<?php
/**
 * queue:process — 处理待发卡券补偿队列（每 5 分钟 cron）。
 *
 * 对应旧脚本：tasks/process_pending_vouchers.php
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ProcessPendingVouchersCommand extends WxcCommand
{
    protected static $defaultName = 'queue:process';
    protected static $defaultDescription = '处理待发卡券补偿队列（每 5 分钟 cron；flock 防重入）';

    protected function configure(): void
    {
        $this->addOption(
            'batch',
            'b',
            InputOption::VALUE_REQUIRED,
            '一次处理的最大条数',
            '50'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runJsonWorker(
            'pending_vouchers',
            $output,
            static function (): void {
                require_once APP_ROOT . '/core/modules/PaymentOperations/PendingVouchersProcessor.php';
            },
            function () use ($input): array {
                return PendingVouchersProcessor::run($this->batchLimit($input, 50));
            },
            static function (Throwable $e): string {
                return $e->getMessage();
            }
        );
    }

}

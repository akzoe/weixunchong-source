<?php
/**
 * refund:process — 处理 admin 已批准但网关未完成的退款补偿队列（每 5 分钟 cron）
 *
 * 替代 Next.js 的 /next/api/cron/process-refunds（2026-05-06 起 PHP 单通道）。
 * 业务核心见 core/modules/PaymentOperations/RefundsRetryProcessor。
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ProcessRefundsCommand extends WxcCommand
{
    protected static $defaultName = 'refund:process';
    protected static $defaultDescription = '处理已批准退款补偿队列（每 5 分钟 cron；flock 防重入）';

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
            'refund_retries',
            $output,
            static function (): void {
                require_once APP_ROOT . '/core/modules/PaymentOperations/RefundsRetryProcessor.php';
            },
            function () use ($input): array {
                return RefundsRetryProcessor::run($this->batchLimit($input, 50));
            },
            static function (Throwable $e): string {
                return $e->getMessage();
            }
        );
    }

}

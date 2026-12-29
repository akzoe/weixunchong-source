<?php

declare(strict_types=1);

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ProcessSmsNoticesCommand extends WxcCommand
{
    protected static $defaultName = 'sms:process';
    protected static $defaultDescription = '核验并发送已入队的微寻宠服务短信';

    protected function configure(): void
    {
        $this->addOption('batch', 'b', InputOption::VALUE_REQUIRED, '一次处理的最大通知数', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runLocked('sms_notices', $output, function () use ($input, $output): int {
            $stats = SmsDelivery::processNotices($this->boundedBatchLimit($input));
            $output->writeln($this->timestamp() . ' [SMS] ' . json_encode($stats));
            return empty($stats['unknown']) && empty($stats['failed']) ? Command::SUCCESS : Command::FAILURE;
        }, static function (Throwable $error): string {
            return 'SMS worker unavailable';
        });
    }
}

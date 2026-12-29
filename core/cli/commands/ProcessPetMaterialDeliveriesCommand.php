<?php

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ProcessPetMaterialDeliveriesCommand extends WxcCommand
{
    protected static $defaultName = 'delivery:process';
    protected static $defaultDescription = '生成受控寻宠素材并写入可信回执（每分钟 cron；flock 防重入）';

    protected function configure(): void
    {
        $this->addOption('batch', 'b', InputOption::VALUE_REQUIRED, '一次处理的最大作业数', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runLocked('pet_material_delivery', $output, function () use ($input, $output): int {
            require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
            $stats = (new PetMaterialDelivery())->runGenerationWorker($this->boundedBatchLimit($input));
            $output->writeln($this->timestamp() . ' [DONE] ' . json_encode($stats, JSON_UNESCAPED_UNICODE));
            return Command::SUCCESS;
        }, static function (Throwable $e): string {
            return 'delivery processor unavailable';
        });
    }
}

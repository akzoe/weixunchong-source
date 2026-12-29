<?php

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class RecoverExpeditedPetMaterialDeliveriesCommand extends WxcCommand
{
    protected static $defaultName = 'delivery:recover-expedited';
    protected static $defaultDescription = '重新排队已催促的失败寻宠素材（每分钟 cron；flock 防重入）';

    protected function configure(): void
    {
        $this->addOption('batch', 'b', InputOption::VALUE_REQUIRED, '一次处理的最大交付数', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runLocked('pet_material_delivery_expedite', $output, function () use ($input, $output): int {
            require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
            $stats = (new PetMaterialDelivery())->recoverPendingExpedites($this->boundedBatchLimit($input));
            $output->writeln($this->timestamp() . ' [DONE] ' . json_encode($stats, JSON_UNESCAPED_UNICODE));
            return Command::SUCCESS;
        }, static function (Throwable $e): string {
            return 'expedited delivery recovery unavailable';
        });
    }
}

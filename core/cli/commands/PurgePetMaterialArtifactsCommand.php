<?php

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PurgePetMaterialArtifactsCommand extends WxcCommand
{
    protected static $defaultName = 'delivery:purge-artifacts';
    protected static $defaultDescription = '删除注销账号遗留的 managed 私有 COS 素材（每分钟 cron；flock 防重入）';

    protected function configure(): void
    {
        $this->addOption('batch', 'b', InputOption::VALUE_REQUIRED, '一次处理的最大素材数', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runLocked('pet_material_artifact_purge', $output, function () use ($input, $output): int {
            require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PrivateArtifactPurge.php';
            $stats = (new PrivateArtifactPurge())->purgeTerminatedArtifacts($this->boundedBatchLimit($input));
            $output->writeln($this->timestamp() . ' [DONE] ' . json_encode($stats, JSON_UNESCAPED_UNICODE));
            return Command::SUCCESS;
        }, static function (Throwable $e): string {
            return 'artifact purge unavailable';
        });
    }
}

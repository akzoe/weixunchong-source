<?php

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ExpirePublicPetMaterialDeliveriesCommand extends WxcCommand
{
    protected static $defaultName = 'delivery:expire-public';
    protected static $defaultDescription = '关闭到期的 managed 寻宠公开页（每小时 cron；flock 防重入）';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runLocked('pet_material_public_expiry', $output, function () use ($output): int {
            require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';
            $failed = [];
            try {
                $delivery = new PublicExpiryMaintenance();
                $queued = $delivery->queueDuePublicExpiryReminders();
                $reminders = $delivery->processPublicExpiryReminders();
                if ($reminders['failed'] > 0 || $reminders['retried'] > 0) {
                    $failed[] = 'reminders';
                }
            } catch (Throwable $e) {
                $failed[] = 'reminders';
            }

            try {
                $expired = (new PublicExpiryMaintenance())->expireDueDeliveries();
            } catch (Throwable $e) {
                $failed[] = 'expiry';
            }

            try {
                require_once APP_ROOT . '/core/modules/PetMaterialClues/PetMaterialClues.php';
                $anonymized = (new PetMaterialClues())->anonymizeFinderContactsAfterRecovery();
            } catch (Throwable $e) {
                $failed[] = 'contacts';
            }

            $summary = 'reminders_queued=' . ($queued ?? 'unknown') . ' reminders_sent=' . ($reminders['sent'] ?? 'unknown')
                . ' expired=' . ($expired ?? 'unknown') . ' clue_contacts_cleared=' . ($anonymized ?? 'unknown')
                . ' reminders_retried=' . ($reminders['retried'] ?? 'unknown') . ' reminders_failed=' . ($reminders['failed'] ?? 'unknown');
            if ($failed !== []) {
                $error = 'public delivery expiry unavailable failed_steps=' . implode(',', $failed) . ' ' . $summary;
                Logger::channel('cli')->error($error);
                $output->writeln($this->timestamp() . ' [ERROR] ' . $error);
                return Command::FAILURE;
            }
            $output->writeln($this->timestamp() . ' [DONE] ' . $summary);
            return Command::SUCCESS;
        }, static function (Throwable $e): string {
            return 'public delivery expiry unavailable';
        });
    }
}

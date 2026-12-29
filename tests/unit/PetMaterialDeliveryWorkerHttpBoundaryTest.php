<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PetMaterialDeliveryWorkerHttpBoundaryTest extends TestCase
{
    public function testGenerationHasCliAdapterButNoHttpWorkerRoute(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = (string) file_get_contents($root . '/config/routes.php');
        $accountRoutes = (string) file_get_contents($root . '/config/routes/account.php');
        $command = (string) file_get_contents($root . '/core/cli/commands/ProcessPetMaterialDeliveriesCommand.php');
        $console = (string) file_get_contents($root . '/bin/console');
        $delivery = (string) file_get_contents($root . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php');

        self::assertStringContainsString("protected static \$defaultName = 'delivery:process'", $command);
        self::assertStringContainsString('runGenerationWorker($this->boundedBatchLimit($input))', $command);
        self::assertStringContainsString('new ProcessPetMaterialDeliveriesCommand()', $console);
        self::assertStringNotContainsString('delivery:process', $routes);
        self::assertStringNotContainsString('runGenerationWorker', $accountRoutes);
        self::assertStringNotContainsString('recordJobReceipt', $accountRoutes);
        self::assertStringNotContainsString('function recordJobReceipt', $delivery);
    }

    public function testPrivateArtifactAccessIsRootScopedAndNeverExposesStorageFacts(): void
    {
        $root = dirname(__DIR__, 2);
        $accountRoutes = (string) file_get_contents($root . '/config/routes/account.php');
        $controller = (string) file_get_contents($root . '/controllers/AccountController.php');
        $delivery = (string) file_get_contents($root . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php');
        $view = (string) file_get_contents($root . '/views/pages/account/materials.php');

        self::assertStringContainsString('materials/download', $accountRoutes);
        self::assertStringContainsString('redeemPrivateArtifactToken(', $controller);
        self::assertStringNotContainsString("query('m'", $controller);
        self::assertStringNotContainsString("query('n'", (string) substr($controller, strpos($controller, 'public function downloadMaterial(): Response')));
        self::assertStringContainsString('issueWorkspaceDownloadToken', $delivery);
        self::assertStringContainsString('d.owner_openid = ?', $delivery);
        self::assertStringContainsString('j.version_number = d.current_version', $delivery);
        self::assertStringContainsString("j.status = 'succeeded'", $delivery);
        foreach (['artifact_ref', 'artifact_checksum', 'artifact_bytes', 'receipt_json'] as $field) {
            self::assertStringNotContainsString($field, $view);
        }
    }
}

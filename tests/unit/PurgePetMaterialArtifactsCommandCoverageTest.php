<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * PurgePetMaterialArtifactsCommandCoverageTest — delivery:purge-artifacts 刻画。
 *
 * 契约：
 *   - 锁被占 → `[SKIP] Another instance is running.`，exit 0；
 *   - 空队列 → `[DONE] {"claimed":0,"succeeded":0,"retried":0,"failed":0}`，exit 0；
 *   - 异常 → `[ERROR] artifact purge unavailable`，exit 1。
 */
final class PurgePetMaterialArtifactsCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackCommandLock('pet_material_artifact_purge');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    public function testLockContentionSkipsCleanly(): void
    {
        $this->blockCommandLock('pet_material_artifact_purge');
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new PurgePetMaterialArtifactsCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString('[SKIP] Another instance is running.', $display);
        self::assertSame([], $db->queries);
    }

    public function testEmptyQueueOutputsDoneWithZeroStats(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code, $display] = $this->runCommand(new PurgePetMaterialArtifactsCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString(
            '[DONE] {"claimed":0,"succeeded":0,"retried":0,"failed":0}',
            $display
        );
    }

    public function testBatchOptionIsAccepted(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code] = $this->runCommand(new PurgePetMaterialArtifactsCommand(), ['--batch' => '5']);

        self::assertSame(0, $code);
    }

    public function testFailureReturnsGenericErrorAndFailureCode(): void
    {
        $db = new RecordingFakeDatabase(static function (): void {
            throw new RuntimeException('sensitive bucket detail');
        }, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new PurgePetMaterialArtifactsCommand());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] artifact purge unavailable', $display);
        self::assertStringNotContainsString('sensitive bucket detail', $display);
    }
}

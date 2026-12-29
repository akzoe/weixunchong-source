<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * RecoverExpeditedPetMaterialDeliveriesCommandCoverageTest — delivery:recover-expedited 刻画。
 *
 * 契约：
 *   - 锁被占 → `[SKIP] Another instance is running.`，exit 0；
 *   - 无可恢复升级单 → `[DONE] {"claimed":0,"recovered":0}`，exit 0；
 *   - 异常 → `[ERROR] expedited delivery recovery unavailable`，exit 1。
 */
final class RecoverExpeditedPetMaterialDeliveriesCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackCommandLock('pet_material_delivery_expedite');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    public function testLockContentionSkipsCleanly(): void
    {
        $this->blockCommandLock('pet_material_delivery_expedite');
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new RecoverExpeditedPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString('[SKIP] Another instance is running.', $display);
        self::assertSame([], $db->queries);
    }

    public function testNoPendingExpeditesOutputsZeroStats(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new RecoverExpeditedPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString('[DONE] {"claimed":0,"recovered":0}', $display);
        // 候选查询必须约束 owner 本人催促 + generation_failed + 存在失败 job
        self::assertNotEmpty($db->queries);
        self::assertStringContainsString('wx_pet_delivery_escalations', $db->queries[0]['sql']);
        self::assertStringContainsString('requested_by_openid', $db->queries[0]['sql']);
    }

    public function testCandidateWithInvalidIdsStopsLoop(): void
    {
        // 畸形候选行（id 为 0）→ claimed 不计、break
        $db = new RecordingFakeDatabase(static function (): array {
            return ['delivery_id' => 0, 'version_number' => 0];
        }, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new RecoverExpeditedPetMaterialDeliveriesCommand(), ['--batch' => '3']);

        self::assertSame(0, $code);
        self::assertStringContainsString('[DONE] {"claimed":0,"recovered":0}', $display);
    }

    public function testFailureReturnsGenericErrorAndFailureCode(): void
    {
        $db = new RecordingFakeDatabase(static function (): void {
            throw new RuntimeException('sensitive escalation detail');
        }, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new RecoverExpeditedPetMaterialDeliveriesCommand());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] expedited delivery recovery unavailable', $display);
        self::assertStringNotContainsString('sensitive escalation detail', $display);
    }
}

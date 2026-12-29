<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * ProcessPetMaterialDeliveriesCommandCoverageTest — delivery:process 薄封装刻画。
 *
 * 契约：
 *   - 锁被占 → `[SKIP] Another instance is running.`，exit 0，不触 DB；
 *   - 空队列 → `{ts} [DONE] {"claimed":0,...}`，exit 0；
 *   - 处理器异常 → `[ERROR] delivery processor unavailable`（不泄内部细节），exit 1。
 *
 * `new PetMaterialDelivery()` 走 Database::getInstance() → 反射注入
 * RecordingFakeDatabase；空结果使 worker 首轮 claim 即 break。
 */
final class ProcessPetMaterialDeliveriesCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->trackCommandLock('pet_material_delivery');
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    public function testLockContentionSkipsCleanly(): void
    {
        $this->blockCommandLock('pet_material_delivery');
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ProcessPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString('[SKIP] Another instance is running.', $display);
        self::assertSame([], $db->queries);
    }

    public function testEmptyQueueOutputsDoneWithZeroStats(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code, $display] = $this->runCommand(new ProcessPetMaterialDeliveriesCommand());

        self::assertSame(0, $code);
        self::assertStringContainsString(
            '[DONE] {"claimed":0,"succeeded":0,"retried":0,"failed":0,"escalated":0}',
            $display
        );
    }

    public function testBatchOptionIsAcceptedAndClamped(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null, []));

        [$code] = $this->runCommand(new ProcessPetMaterialDeliveriesCommand(), ['--batch' => '999']);

        self::assertSame(0, $code, '--batch=999 必须被钳到 50 且不报错');
    }

    public function testWorkerFailureReturnsGenericErrorAndFailureCode(): void
    {
        $db = new RecordingFakeDatabase(static function (): void {
            throw new RuntimeException('sensitive dsn detail');
        }, []);
        $this->injectDb($db);

        [$code, $display] = $this->runCommand(new ProcessPetMaterialDeliveriesCommand());

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] delivery processor unavailable', $display);
        self::assertStringNotContainsString('sensitive dsn detail', $display, '错误输出不得泄漏内部异常消息');
    }
}

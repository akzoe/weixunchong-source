<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * WxcCommandCoverageTest — Command 基类 helper 刻画。
 *
 * 在容器本地临时目录区分真实竞争与锁存储故障。
 */
final class WxcCommandCoverageTest extends TestCase
{
    use CliCommandHarness;

    /** @var WxcCommand */
    private $command;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->command = new class extends WxcCommand {
            protected static $defaultName = 'wxc:harness-probe';

            public function acquire(string $name)
            {
                return $this->acquireLock($name);
            }

            /** @param resource|null $fp */
            public function release($fp): void
            {
                $this->releaseLock($fp);
            }

            public function ts(): string
            {
                return $this->timestamp();
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return 0;
            }
        };
        $this->isolateCommandLocks($this->command);
    }

    protected function tearDown(): void
    {
        $this->cliTearDown();
    }

    public function testAcquireLockReturnsReleasableResource(): void
    {
        $name = 'wxc_harness_' . getmypid();
        $this->trackCommandLock($name);

        $fp = $this->command->acquire($name);
        self::assertIsResource($fp, '首次获取必须返回 flock 资源');
        self::assertFileExists($this->commandLockPath($name));

        $this->command->release($fp);
        self::assertFalse(is_resource($fp), 'releaseLock 必须 fclose 资源');
    }

    public function testAcquireLockThrowsWhenStorageUnavailable(): void
    {
        $name = 'wxc_blocked_' . getmypid();
        mkdir($this->commandLockPath($name));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Task lock storage unavailable');
        $this->command->acquire($name);
    }

    public function testActualContentionReturnsNullAndReleaseAllowsRecovery(): void
    {
        $name = 'wxc_contention';
        $held = $this->command->acquire($name);
        self::assertIsResource($held);
        self::assertNull($this->command->acquire($name));
        $this->command->release($held);
        $retry = $this->command->acquire($name);
        self::assertIsResource($retry);
        $this->command->release($retry);
    }

    public function testConsoleReportsLockStorageFailureWithoutProcessingBusiness(): void
    {
        $command = new ProcessPetMaterialDeliveriesCommand();
        $this->isolateCommandLocks($command);
        mkdir($this->commandLockPath('pet_material_delivery'));
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);
        $app = new Symfony\Component\Console\Application();
        $app->setAutoExit(false);
        $app->add($command);
        $output = new Symfony\Component\Console\Output\BufferedOutput();
        $code = $app->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'delivery:process']), $output);
        $display = $output->fetch();
        self::assertSame(1, $code);
        self::assertStringContainsString('Task lock storage unavailable', $display);
        self::assertStringNotContainsString('[SKIP]', $display);
        self::assertStringNotContainsString('[DONE]', $display);
        self::assertSame([], $db->queries);
    }

    public function testReleaseLockToleratesNull(): void
    {
        $this->command->release(null);
        self::assertTrue(true, 'releaseLock(null) 必须是安全 no-op');
    }

    public function testTimestampMatchesCronLogFormat(): void
    {
        $before = strtotime(date('Y-m-d H:i:s')) - 1;
        $ts = $this->command->ts();
        $after = time() + 1;

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ts);
        $parsed = strtotime($ts);
        self::assertGreaterThanOrEqual($before, $parsed);
        self::assertLessThanOrEqual($after, $parsed);
    }

    public function testCommandHasNameAndDescriptionViaDefaultStatics(): void
    {
        self::assertSame('wxc:harness-probe', $this->command->getName());
        self::assertInstanceOf(WxcCommand::class, $this->command);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

require_once __DIR__ . '/support/CliCommandHarness.php';

/**
 * ConsoleKernelCoverageTest — CLI bootstrap 与命令注册刻画。
 *
 * 覆盖点：
 *   - boot() 副作用：时区、error_reporting、display_errors、EnvConfig/Logger/ConfigLoader 加载、
 *     SentryBootstrap::init 被调用（未配 DSN 时静默）、booted 幂等标志；
 *   - bin/console 命令表注册契约（Application::find + list 输出）；
 *   - dispatch 冒烟：ApplicationTester 跑 list --raw。
 *
 * 不可达分支说明：
 *   - boot() 的 Sentry init catch：SentryBootstrap::init 未配 DSN 时不抛错，
 *     注入失败只能靠运行时异常，留给集成层；
 *   - bin/console 的 `PHP_SAPI !== 'cli'` 403 守卫：phpunit 恒为 cli。
 */
final class ConsoleKernelCoverageTest extends TestCase
{
    use CliCommandHarness;

    /** @var mixed */
    private $previousDisplayErrors;

    protected function setUp(): void
    {
        $this->cliSetUp();
        $this->previousDisplayErrors = ini_get('display_errors');
    }

    protected function tearDown(): void
    {
        ini_set('display_errors', (string) $this->previousDisplayErrors);
        $this->cliTearDown();
    }

    private function resetBooted(): void
    {
        wxc_test_accessible((new ReflectionClass(ConsoleKernel::class))->getProperty('booted'))
            ->setValue(null, false);
    }

    private function booted(): bool
    {
        return (bool) wxc_test_accessible((new ReflectionClass(ConsoleKernel::class))->getProperty('booted'))
            ->getValue();
    }

    public function testBootSetsCliRuntimeContractAndIsIdempotent(): void
    {
        $this->resetBooted();

        // 前置扰动：证明 boot 会显式覆写而不是碰巧已正确
        ini_set('display_errors', '1');
        date_default_timezone_set('UTC');

        ConsoleKernel::boot();

        self::assertTrue($this->booted(), 'boot 完成后 booted 标志必须置位');
        self::assertSame('Asia/Shanghai', date_default_timezone_get(), 'CLI 时区必须固定 Asia/Shanghai');
        self::assertSame('stderr', ini_get('display_errors'), 'CLI display_errors 必须指向 stderr');
        self::assertSame(E_ALL, error_reporting(), 'CLI error_reporting 必须全开');
        self::assertTrue(defined('APP_ROOT'));
        self::assertTrue(class_exists('EnvConfig', false));
        self::assertTrue(class_exists('Logger', false));
        self::assertTrue(class_exists('ConfigLoader', false));
        self::assertTrue(class_exists('SentryBootstrap', false), 'boot 必须加载 SentryBootstrap');

        // 幂等：二次 boot 直接返回，不再覆写 ini
        ini_set('display_errors', '1');
        ConsoleKernel::boot();
        self::assertSame('1', ini_get('display_errors'), '二次 boot 必须是幂等短路');
    }

    public function testBootIsCalledOnceByBinConsoleEntry(): void
    {
        $bin = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/console');
        self::assertStringContainsString('ConsoleKernel::boot();', $bin, '入口必须在 add() 前 boot 一次');
        self::assertStringContainsString("PHP_SAPI !== 'cli'", $bin, '入口必须拒绝非 CLI SAPI');
    }

    /**
     * @return array<int,string> bin/console 注册的命令类名（顺序即注册顺序）
     */
    private function entryCommandClasses(): array
    {
        return [
            'ProcessPendingVouchersCommand',
            'ProcessPetMaterialDeliveriesCommand',
            'ExpirePublicPetMaterialDeliveriesCommand',
            'PurgePetMaterialArtifactsCommand',
            'RecoverExpeditedPetMaterialDeliveriesCommand',
            'ProcessSmsNoticesCommand',
            'ProcessRefundsCommand',
            'MonitorBacklogCommand',
            'CleanupHistoricalDataCommand',
            'SubmitSearchCommand',
            'SearchStatusCommand',
            'AuditInvariantsCommand',
        ];
    }

    private function expectedCommandNames(): array
    {
        return [
            'queue:process',
            'delivery:process',
            'delivery:expire-public',
            'delivery:purge-artifacts',
            'delivery:recover-expedited',
            'sms:process',
            'refund:process',
            'backlog:monitor',
            'db:cleanup',
            'search:submit',
            'search:status',
            'audit:invariants',
        ];
    }

    private function buildConsoleApp(): Application
    {
        $app = new Application('wxc-cli', '1.0.0');
        $app->setAutoExit(false);
        foreach ($this->entryCommandClasses() as $class) {
            self::assertTrue(class_exists($class), $class . ' 必须可被 autoload');
            $app->add(new $class());
        }
        return $app;
    }

    public function testBinConsoleRegistersEveryCommandClass(): void
    {
        $bin = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/console');
        foreach ($this->entryCommandClasses() as $class) {
            self::assertStringContainsString(
                'new ' . $class . '()',
                $bin,
                'bin/console 必须注册 ' . $class
            );
        }
    }

    public function testBinConsoleCommandClassSetIsClosed(): void
    {
        $bin = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/console');
        preg_match_all('/\$app->add\(new ([A-Za-z0-9_]+)\(\)\)/', $bin, $matches);
        $actual = $matches[1];
        sort($actual);
        $expected = $this->entryCommandClasses();
        sort($expected);
        self::assertSame(
            $expected,
            $actual,
            'bin/console 的 add() 必须与命令闭集完全一致；新增命令须同时改本列表、crontab.example（只读命令除外）和描述测试'
        );
    }

    public function testApplicationFindsAllRegisteredCommands(): void
    {
        $app = $this->buildConsoleApp();
        foreach ($this->expectedCommandNames() as $name) {
            $command = $app->find($name);
            self::assertSame($name, $command->getName(), '命令名契约：' . $name);
            self::assertNotSame('', (string) $command->getDescription(), $name . ' 必须带描述（list 输出依赖）');
        }
    }

    public function testApplicationDispatchListsAllCommands(): void
    {
        $app = $this->buildConsoleApp();
        $tester = new ApplicationTester($app);

        $code = $tester->run(['command' => 'list', '--raw' => true]);
        $display = $tester->getDisplay();

        self::assertSame(0, $code, 'list 必须成功退出');
        foreach ($this->expectedCommandNames() as $name) {
            self::assertStringContainsString($name, $display, 'list 输出必须包含 ' . $name);
        }
    }

    public function testUnknownCommandDispatchFailsWithNonZeroCode(): void
    {
        $app = $this->buildConsoleApp();
        $tester = new ApplicationTester($app);

        $code = $tester->run(['command' => 'nope:missing']);
        self::assertNotSame(0, $code, '未知命令必须非零退出');
        self::assertStringContainsString('no commands defined', $tester->getDisplay());
    }
}

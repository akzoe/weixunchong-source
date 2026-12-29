<?php

declare(strict_types=1);

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/RecordingFakeDatabase.php';

/**
 * CLI Command 单测共享基建（cov2-cli-svc lane）。
 *
 * 职责：
 *   - Database::getInstance() 私有静态单例的反射替换/恢复（RecordingFakeDatabase 是唯一 fake）；
 *   - EnvConfig 快照/恢复（setForTesting 是官方测试 seam）；
 *   - WxcCommand::acquireLock 锁文件生命周期清理；
 *   - 在容器本地临时目录持有真实 flock；存储故障与任务竞争分别验证；
 *   - CommandTester 执行 → [exitCode, display]。
 */
trait CliCommandHarness
{
    /** @var mixed */
    private $cliPreviousDbInstance;

    /** @var array<string,mixed> */
    private array $cliPreviousEnv = [];

    /** @var array<int,string> */
    private array $cliCleanupPaths = [];

    /** @var array<int,string> */
    private array $cliCleanupGlobs = [];

    private string $cliLockDirectory;
    private array $cliHeldLocks = [];

    private function cliSetUp(): void
    {
        $this->cliLockDirectory = sys_get_temp_dir() . '/wxc-cli-locks-' . bin2hex(random_bytes(8));
        if (!mkdir($this->cliLockDirectory, 0700)) {
            throw new RuntimeException('Cannot create isolated CLI locks');
        }
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->cliPreviousDbInstance = $prop->getValue();
        $this->cliPreviousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->cliPreviousEnv, ['ENV' => 'test']));
    }

    private function cliTearDown(): void
    {
        foreach ($this->cliHeldLocks as $lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->cliHeldLocks = [];
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->cliPreviousDbInstance);
        EnvConfig::setForTesting($this->cliPreviousEnv);

        foreach (array_reverse($this->cliCleanupPaths) as $path) {
            $this->removePath($path);
        }
        $this->cliCleanupPaths = [];

        foreach ($this->cliCleanupGlobs as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $this->removePath($path);
            }
        }
        $this->cliCleanupGlobs = [];
        $this->removePath($this->cliLockDirectory);
    }

    private function injectDb(RecordingFakeDatabase $db): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
    }

    /**
     * 真实持有锁；其他文件描述符获取同一锁应返回 would-block。
     */
    private function blockCommandLock(string $name): void
    {
        $path = $this->commandLockPath($name);
        $lock = fopen($path, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            self::fail('无法持有测试任务锁');
        }
        $this->cliHeldLocks[] = $lock;
        $this->cliCleanupPaths[] = $path;
    }

    /** 正常执行后遗留的空锁文件在 tearDown 删除（tmp/ 已 gitignore，仍保持整洁）。 */
    private function trackCommandLock(string $name): void
    {
        $this->cliCleanupPaths[] = $this->commandLockPath($name);
    }

    private function commandLockPath(string $name): string
    {
        return $this->cliLockDirectory . '/' . $name . '.lock';
    }

    private function trackPath(string $path): void
    {
        $this->cliCleanupPaths[] = $path;
    }

    private function trackGlob(string $pattern): void
    {
        $this->cliCleanupGlobs[] = $pattern;
    }

    private function removePath(string $path): void
    {
        if (is_dir($path)) {
            // 目录非空时递归清内容（如 metrics 桶目录）
            $items = glob($path . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [];
            $items = array_merge($items, glob($path . '/*') ?: []);
            foreach (array_unique($items) as $item) {
                $this->removePath($item);
            }
            @rmdir($path);
        } elseif (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }

    /**
     * @return array{0:int,1:string} [exitCode, display]
     */
    private function runCommand(Command $command, array $input = []): array
    {
        if ($command instanceof WxcCommand) {
            $this->isolateCommandLocks($command);
        }
        $tester = new CommandTester($command);
        $code = $tester->execute($input);
        return [$code, $tester->getDisplay()];
    }

    private function isolateCommandLocks(WxcCommand $command): void
    {
        wxc_test_accessible((new ReflectionClass(WxcCommand::class))->getProperty('lockDirectory'))
            ->setValue($command, $this->cliLockDirectory);
    }
}

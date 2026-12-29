<?php
/**
 * 本项目 Command 基类 — 共享文件锁、格式化输出等 helper。
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class WxcCommand extends Command
{
    /** @var string|null Test harnesses may isolate locks without changing runtime configuration. */
    private ?string $lockDirectory = null;

    /**
     * 非阻塞获取文件锁。重入时返回 null，调用方应 skip-and-exit 0。
     *
     * @param string $name 锁名（对应 tmp/{name}.lock）
     * @return resource|null
     */
    protected function acquireLock(string $name)
    {
        $lockDir = $this->lockDirectory ?? APP_ROOT . '/tmp';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }
        $lockFile = $lockDir . '/' . $name . '.lock';
        $fp = @fopen($lockFile, 'c');
        if ($fp === false) {
            throw new RuntimeException('Task lock storage unavailable');
        }
        $wouldBlock = 0;
        if (!@flock($fp, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($fp);
            if ($wouldBlock === 1) {
                return null;
            }
            throw new RuntimeException('Task lock operation unavailable');
        }
        return $fp;
    }

    /** @param resource|null $fp */
    protected function releaseLock($fp): void
    {
        if ($fp) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * Run one cron task body under its re-entry lock.
     *
     * @param callable():int $work
     * @param callable(Throwable):string $failureMessage
     */
    protected function runLocked(string $lockName, OutputInterface $output, callable $work, callable $failureMessage): int
    {
        $lock = $this->acquireLock($lockName);
        if ($lock === null) {
            $output->writeln($this->timestamp() . ' [SKIP] Another instance is running.');
            return Command::SUCCESS;
        }

        try {
            return $work();
        } catch (Throwable $e) {
            Logger::channel('cli')->error('[' . static::class . '] execution failed: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $output->writeln($this->timestamp() . ' [ERROR] ' . $failureMessage($e));
            return Command::FAILURE;
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Run one cron worker under its re-entry lock and print the standard JSON receipt.
     *
     * @param callable():void $prepare
     * @param callable():array<string,mixed> $work
     * @param callable(Throwable):string $failureMessage
     */
    protected function runJsonWorker(
        string $lockName,
        OutputInterface $output,
        callable $prepare,
        callable $work,
        callable $failureMessage
    ): int {
        return $this->runLocked($lockName, $output, function () use ($prepare, $work, $output): int {
            $prepare();
            $start = microtime(true);
            $stats = $work();
            $elapsed = round(microtime(true) - $start, 2);

            $output->writeln(sprintf(
                '%s [DONE] %s (%ss)',
                $this->timestamp(),
                json_encode($stats, JSON_UNESCAPED_UNICODE),
                $elapsed
            ));
            return Command::SUCCESS;
        }, $failureMessage);
    }

    protected function batchLimit(InputInterface $input, int $fallback): int
    {
        $batch = (int) $input->getOption('batch');
        return $batch > 0 ? $batch : $fallback;
    }

    protected function boundedBatchLimit(InputInterface $input, int $max = 50): int
    {
        return max(1, min($max, (int) $input->getOption('batch')));
    }

    /** 生产环境友好的时间戳前缀（兼容旧 tasks/*.php 输出格式，便于 cron/告警规则复用）。 */
    protected function timestamp(): string
    {
        return date('Y-m-d H:i:s');
    }
}

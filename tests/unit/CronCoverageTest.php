<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护 PHP cron 单通道契约：关键后台任务必须在 tasks/crontab.example 中
 * 明确注册为 Symfony Console 命令，不再依赖请求级后台调度。
 */
final class CronCoverageTest extends TestCase
{
    private const REQUIRED_CRON_COMMANDS = [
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
        'audit:invariants',
    ];

    public function testCriticalCommandsAreRegisteredInCrontabExample(): void
    {
        $crontabPath = dirname(__DIR__, 2) . '/tasks/crontab.example';
        $this->assertFileExists($crontabPath, 'tasks/crontab.example 是 cron 契约的 SSOT，不得删除');

        $crontab = (string) file_get_contents($crontabPath);

        foreach (self::REQUIRED_CRON_COMMANDS as $expectedCommand) {
            $this->assertStringContainsString(
                $expectedCommand,
                $crontab,
                sprintf("关键 cron 命令 '%s' 未在 crontab.example 注册。", $expectedCommand)
            );
        }
    }

    public function testCrontabExampleDeclaresUnifiedConsoleEntry(): void
    {
        $crontabPath = dirname(__DIR__, 2) . '/tasks/crontab.example';
        $crontab = (string) file_get_contents($crontabPath);

        // 一键识别：crontab 必须使用统一的 bin/console 入口，不得散落直接调 tasks/*.php
        $this->assertStringContainsString(
            'bin/console',
            $crontab,
            'crontab.example 必须统一走 bin/console；旧式 tasks/*.php 仅作 shim'
        );
    }

    public function testRequestDrivenSchedulerIsRetired(): void
    {
        $root = dirname(__DIR__, 2);
        $crontab = (string) file_get_contents($root . '/tasks/crontab.example');

        $this->assertFileDoesNotExist($root . '/core/maintenance/LazyCron.php');
        $this->assertStringNotContainsString('LazyCron', $crontab);
    }

    public function testCrontabCommandsAreExactlyTheScheduledConsoleSet(): void
    {
        $root = dirname(__DIR__, 2);
        $crontab = (string) file_get_contents($root . '/tasks/crontab.example');
        preg_match_all('/bin\/console\s+([a-z]+:[a-z0-9-]+)/', $crontab, $matches);
        $fromCron = $matches[1];
        sort($fromCron);

        $scheduled = self::REQUIRED_CRON_COMMANDS;
        sort($scheduled);
        self::assertSame(
            $scheduled,
            $fromCron,
            'crontab.example 里的 console 命令必须与 REQUIRED_CRON_COMMANDS 闭集一致；search:status 只读、不进 cron'
        );
        self::assertNotContains('search:status', $fromCron);
    }
}

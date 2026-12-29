<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RepoScanPathFilter.php';

/**
 * 守护：APP_ALLOW_IN_TREE_CONFIG 伪开关已永久取消（2026-04-25 R6）。
 *
 * 历史背景：原设计意在区分"生产受管 secrets"vs"项目内 .env.php"，但采纳周期内
 * 8 个入口（index.php / admin/index.php / admin/health.php /
 * core/cli/ConsoleKernel.php / tests/bootstrap.php / tests/tools/mock-notify.php /
 * tests/tools/simulate-callback.php / controllers/fetch_top_info.php）以及
 * database/run_migration.php 均强制 putenv(...=1)，从未被"关闭"过；其安全语义
 * 名存实亡，反而徒增样板代码。
 *
 * R6 决策：直接 always 把项目树作为 EnvConfig fallback；如需禁用，使用
 * `APP_CONFIG_PATH` / `APP_CONFIG_DIR` 显式指定外部配置（优先级更高）。
 *
 * 本测试守护任何 putenv('APP_ALLOW_IN_TREE_CONFIG=...') 不再回潮代码。
 * 唯一允许出现处：本守护测试自身 + EnvConfig.php 文档注释。
 */
final class EnvConfigPseudoSwitchGuardTest extends TestCase
{
    public function testNoCodePathPutsBackTheRetiredSwitch(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];

        $iterator = RepoScanPathFilter::phpFiles($root);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $ext = strtolower($file->getExtension());
            // 仅扫可执行代码文件；markdown 治理文档允许描述性提及历史决策。
            if (!in_array($ext, ['php', 'sh'], true)) {
                continue;
            }

            $rel = ltrim(str_replace($root, '', (string) $file->getPathname()), '/');

            // 允许出现：本测试自身 + EnvConfig.php 文档注释
            if ($rel === 'tests/unit/EnvConfigPseudoSwitchGuardTest.php') {
                continue;
            }

            $content = (string) file_get_contents((string) $file->getPathname());
            if (strpos($content, 'APP_ALLOW_IN_TREE_CONFIG') === false) {
                continue;
            }

            $lineNo = 0;
            foreach (explode("\n", $content) as $line) {
                $lineNo++;
                if (strpos($line, 'APP_ALLOW_IN_TREE_CONFIG') === false) {
                    continue;
                }

                // EnvConfig.php 文档注释中允许提及历史决策
                if ($rel === 'core/EnvConfig.php') {
                    $trimmed = ltrim($line);
                    if (strpos($trimmed, '*') === 0 || strpos($trimmed, '//') === 0
                        || strpos($trimmed, '/*') === 0) {
                        continue;
                    }
                }

                $violations[] = "{$rel}:{$lineNo}  — APP_ALLOW_IN_TREE_CONFIG 已永久取消（R6 2026-04-25）；不得回潮";
            }
        }

        $this->assertSame(
            [],
            $violations,
            "检出 APP_ALLOW_IN_TREE_CONFIG 伪开关回潮：\n" . implode("\n", $violations)
            . "\n\nin-tree config 已 always 可用；如需禁用 fallback 行为，"
            . "改用 APP_CONFIG_PATH / APP_CONFIG_DIR 显式指定外部配置。"
        );
    }
}

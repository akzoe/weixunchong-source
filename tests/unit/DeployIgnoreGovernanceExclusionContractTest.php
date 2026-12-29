<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * .deployignore 治理/测试/文档排除契约（部署边界兜底）。
 *
 * 覆盖盲区：AGENTS.md「Server/Deploy」强制 .deployignore 排除治理文档 / 测试 / 工具 / 文档 /
 * 本地 agent 目录 / 生成清单 / 锁文件。DeploymentScriptContractTest 已守 secrets、缓存、weui、
 * tasks、tests_list.txt，但未显式钉死这批治理/文档排除。风险实在：AGENTS.md/README.md
 * 等在 app 根目录，nginx 源目录封锁（^/app/(core|config|database|tests|...)/）只挡子目录、不挡
 * 根级 .md；.deployignore 是「根级治理文档不泄进公开 webroot」的唯一防线。若有人误删某条排除，
 * 测试代码 / 内部架构规则 / 交接文档会被 rsync 到生产且可被公网直读，且当前无任何测试能拦。
 */
final class DeployIgnoreGovernanceExclusionContractTest extends TestCase
{
    /** @return string[] 去空/注释后的 .deployignore 模式 */
    private static function patterns(): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2) . '/.deployignore');
        return array_values(array_filter(array_map('trim', explode("\n", $raw)), static function (string $l): bool {
            return $l !== '' && strpos($l, '#') !== 0;
        }));
    }

    /** rsync/gitignore 风格的「路径是否被某模式排除」判定（精确 / 目录前缀 / 通配 / 无斜杠匹 basename）。 */
    private static function isIgnored(array $patterns, string $path): bool
    {
        foreach ($patterns as $p) {
            $anchored = ($p[0] ?? '') === '/';
            $pp = ltrim($p, '/');
            if ($pp === '') {
                continue;
            }
            if (substr($pp, -1) === '/') {
                $dir = rtrim($pp, '/');
                if ($path === $dir || strpos($path, $dir . '/') === 0) {
                    return true;
                }
                if (!$anchored && in_array($dir, explode('/', $path), true)) {
                    return true;
                }
                continue;
            }
            if ($path === $pp) {
                return true;
            }
            if (fnmatch($pp, $path, FNM_PATHNAME)) {
                return true;
            }
            if (!$anchored && fnmatch($pp, basename($path))) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,array{0:string,1:string}> path => [path, reason] */
    public static function mustBeIgnoredProvider(): array
    {
        return [
            // 治理文档（app 根 .md，nginx 不挡根级）
            'AGENTS.md'     => ['AGENTS.md', '治理文档不得进公开 webroot'],
            'CLAUDE.md'     => ['CLAUDE.md', '治理文档不得进公开 webroot'],
            'README.md'     => ['README.md', '治理文档不得进公开 webroot'],
            'LEGAL.md'      => ['LEGAL.md', '治理文档不得进公开 webroot'],
            'implementation notes' => ['implementation-notes.html', '内部实施证据不得进公开 webroot'],
            // 设计 SSOT / 文档目录
            'docs/architecture.mmd' => ['docs/architecture.mmd', '设计 SSOT 不部署'],
            'docs/flow-business.mmd' => ['docs/flow-business.mmd', '业务流程图不部署'],
            'docs/robots.txt.snapshot' => ['docs/robots.txt.snapshot', '文档快照不部署'],
            // 生成清单
            'filemap.tsv'   => ['filemap.tsv', '生成的文件清单不部署'],
            // 测试体系
            'tests dir'     => ['tests/unit/DeployIgnoreGovernanceExclusionContractTest.php', '测试代码不部署'],
            'tests e2e'     => ['tests/e2e/run-all.js', '测试代码不部署'],
            'phpunit.xml'   => ['phpunit.xml', '测试配置不部署'],
            'phpunit result cache' => ['.phpunit.result.cache', '本地 PHPUnit 根目录缓存不部署'],
            'phpunit cache directory' => ['.phpunit.cache/result', '本地 PHPUnit 缓存目录不部署'],
            // 工具 / 脚本
            'tools dir'     => ['tools/deploy-preflight.sh', '运维/本地工具不部署'],
            'scripts dir'   => ['scripts/x.py', '本地脚本不部署'],
            // 本地 agent 目录
            '.github'       => ['.github/workflows/ci.yml', '本地 agent 配置不部署'],
            '.cursor'       => ['.cursor/rules/x.mdc', '本地 agent 目录不部署'],
            '.cursorignore' => ['.cursorignore', '本地 agent 索引配置不部署'],
            '.claude'       => ['.claude/settings.json', '本地 agent 目录不部署'],
            '.hermes'       => ['.hermes/plans/local.md', '本地 agent 状态不部署'],
            '.mcp.json'     => ['.mcp.json', '本地 MCP 配置不部署'],
            '.understand'   => ['.understand-anything/x.json', '本地 agent 目录不部署'],
            '.wf-improve-loop' => ['.wf-improve-loop/state.json', '本地架构改进循环状态不部署'],
            // 过程文档 / 临时
            'task-docs'     => ['task-docs/plan-x.md', '过程文档不部署'],
            'tmp'           => ['tmp/20260701_x.txt', '临时目录不部署'],
            // 依赖/构建描述与测试环境配置
            'composer.json' => ['composer.json', '依赖描述不部署'],
            'composer.lock' => ['composer.lock', '依赖锁不部署'],
            'phpstan.neon'  => ['phpstan.neon', '静态分析配置不部署'],
            '.wf-dune'      => ['.wf-dune/check-map.py', '本地功能地图和检查工具不部署'],
            'wf-dune.json'  => ['wf-dune.json', '本地检查清单不部署'],
            'review-pr585'  => ['review-pr585/index.php', '独立审查工作区不部署'],
            'env.php.test'  => ['.env.php.test', '测试环境配置不部署'],
            'env.php.example' => ['.env.php.example', '示例配置不部署'],
            // development-only Admin fixture
        ];
    }

    /**
     * @dataProvider mustBeIgnoredProvider
     */
    public function testGovernanceAndTestArtifactsAreDeployIgnored(string $path, string $reason): void
    {
        self::assertTrue(
            self::isIgnored(self::patterns(), $path),
            ".deployignore 必须排除 {$path}（{$reason}），否则会 rsync 到生产 webroot"
        );
    }

    /** @return array<string,array{0:string}> 必须能部署的运行时文件（防匹配器过宽导致假绿） */
    public static function mustDeployProvider(): array
    {
        return [
            'front view'   => ['views/pages/home/index.php'],
            'runtime css'  => ['assets/css/common.css'],
            'weui css'     => ['assets/weui/css/weui.css'],
            'controller'   => ['controllers/HomeController.php'],
            'core class'   => ['core/Database.php'],
            'entrypoint'   => ['index.php'],
        ];
    }

    /**
     * @dataProvider mustDeployProvider
     */
    public function testRuntimeFilesAreNotDeployIgnored(string $path): void
    {
        self::assertFalse(
            self::isIgnored(self::patterns(), $path),
            "运行时文件 {$path} 不应被 .deployignore 排除（否则生产缺文件）——也用于防匹配器过宽的假绿"
        );
    }
}

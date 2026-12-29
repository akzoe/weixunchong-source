<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 生产 PHP 不得回潮使用 error_log（AGENTS.md 日志铁律）。
 *
 * 唯一豁免：core/EnvConfig.php —— Logger 目录解析依赖配置加载，bootstrap 允许保留
 * error_log($message)。其余 core/controllers/admin/bin/database 与薄入口一律禁止。
 */
final class LoggerMigrationGuardTest extends TestCase
{
    private const EXEMPT_RELATIVE = [
        'core/EnvConfig.php' => true,
    ];

    /** @var string[] */
    private const SCAN_DIRECTORIES = [
        'core',
        'controllers',
        'admin',
        'bin',
        'database',
    ];

    /** @var string[] */
    private const SCAN_FILES = [
        'index.php',
        'track.php',
    ];

    public function testProductionPhpHasNoErrorLogExceptEnvConfig(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        $exemptHits = [];

        foreach ($this->productionPhpFiles($root) as $relPath) {
            $content = (string) file_get_contents($root . '/' . $relPath);
            $hits = $this->errorLogCallLines($content);
            if ($hits === []) {
                continue;
            }
            if (isset(self::EXEMPT_RELATIVE[$relPath])) {
                $exemptHits[$relPath] = $hits;
                continue;
            }
            foreach ($hits as $lineNo) {
                $violations[] = $relPath . ':' . $lineNo . '  — 生产代码禁止 error_log；改用 Logger::channel';
            }
        }

        self::assertSame(
            [],
            $violations,
            "检出 error_log：\n" . implode("\n", $violations)
            . "\n\n请改用 Logger::channel('sms'|'default'|'payment'|'voucher'|'refund')，"
            . "PII 经 LogSanitizer::phone/openid/transactionId 脱敏。"
            . "\n仅 core/EnvConfig.php 可作为已文档化 bootstrap 豁免。"
        );
        self::assertNotEmpty(
            $exemptHits['core/EnvConfig.php'] ?? [],
            'EnvConfig 豁免必须仍含 error_log($message)；若已迁到 Logger，删掉本测试豁免而不是留空名单'
        );
    }

    /**
     * @return list<string>
     */
    private function productionPhpFiles(string $root): array
    {
        $files = [];
        foreach (self::SCAN_FILES as $relative) {
            $path = $root . '/' . $relative;
            self::assertFileExists($path, $relative . ' 必须存在于扫描清单');
            $files[] = $relative;
        }
        foreach (self::SCAN_DIRECTORIES as $dir) {
            $directory = $root . '/' . $dir;
            self::assertDirectoryExists($directory);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($fileInfo->getPathname(), strlen($root) + 1);
                $files[] = $relative;
            }
        }
        $files = array_values(array_unique($files));
        sort($files);
        return $files;
    }

    /**
     * @return list<int>
     */
    private function errorLogCallLines(string $content): array
    {
        $hits = [];
        $lineNo = 0;
        foreach (explode("\n", $content) as $line) {
            $lineNo++;
            $trimmed = ltrim($line);
            if (strpos($trimmed, '//') === 0 || strpos($trimmed, '*') === 0 || strpos($trimmed, '/*') === 0) {
                continue;
            }
            if (preg_match('/\berror_log\s*\(/', $line) === 1) {
                $hits[] = $lineNo;
            }
        }
        return $hits;
    }
}

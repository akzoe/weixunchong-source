<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SqlArchitectureContractTest extends TestCase
{
    public function testProductionCodeDoesNotUseRawWriteQueries(): void
    {
        foreach ($this->productionPhpFiles() as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(
                '/->query\s*\(\s*[\'\"]\s*(UPDATE|DELETE|INSERT|ALTER|DROP)\b/i',
                $source,
                self::relativePath($file) . ' must use Database write helpers or migrations for writes'
            );
        }
    }

    public function testProductionCodeDoesNotUseSelectStar(): void
    {
        foreach ($this->productionPhpFiles() as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(
                '/SELECT\s+(?:[a-z_]\.)?\*/i',
                $source,
                self::relativePath($file) . ' must list selected columns explicitly'
            );
        }
    }

    public function testServiceLayerRawSqlExceptionsAreExplicitlyAllowlisted(): void
    {
        $allowed = [
            'core/modules/Submission/Internal/AiPolishService.php',
            'core/modules/OrderBenefits/OrderBenefitService.php',
            'core/modules/SmsDelivery/Internal/SmsService.php',
            'core/modules/Submission/SubmissionService.php',
            // Coordinates one transaction across repositories and AccountSubjectWriteGuard; no raw SQL.
            'core/modules/VoucherLifecycle/VoucherClaimService.php',
            'core/modules/VoucherLifecycle/VoucherService.php',
            // Owner-bound paid USING lookup; adapters must not own this SELECT.
            'core/modules/MomentsStudio/MomentsStudioService.php',
        ];

        $offenders = [];
        foreach ($this->servicePhpFiles() as $file) {
            $source = (string) file_get_contents($file);
            if (!preg_match('/Database::getInstance\s*\(|->(?:getRowStrict|getAllStrict|getRow|getAll|insert|update|delete|query)\s*\(/', $source)) {
                continue;
            }
            $relative = self::relativePath($file);
            if (!in_array($relative, $allowed, true)) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, 'Move new service SQL behind repositories or add a reviewed allowlist entry.');
    }

    /** @return string[] */
    private function productionPhpFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach (['controllers', 'admin/controllers', 'core'] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }
                $files[] = $fileInfo->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    /** @return string[] */
    private function servicePhpFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        $directories = [
            'core/modules/HomePrefill',
            'core/modules/VoucherLifecycle',
            'core/modules/Submission',
            'core/modules/MomentsStudio',
            'core/modules/OrderBenefits',
            'core/modules/DraftPreview',
        ];
        foreach ($directories as $directory) {
            $path = $root . '/' . $directory;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path));
            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                    $files[] = $fileInfo->getPathname();
                }
            }
        }
        sort($files);
        return $files;
    }

    private static function relativePath(string $path): string
    {
        return ltrim(str_replace(dirname(__DIR__, 2), '', $path), '/');
    }
}

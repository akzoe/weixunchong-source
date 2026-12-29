<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RepoScanPathFilter.php';

final class RepoScanPathFilterTest extends TestCase
{
    public function testScansCurrentCheckoutButNotNestedRepositories(): void
    {
        $root = APP_ROOT . '/tmp/repo-scan-' . bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        try {
            foreach (['.git', 'core', 'review-copy/core', 'clone/.git', 'clone/core', 'ordinary', 'vendor'] as $directory) {
                mkdir($root . '/' . $directory, 0700, true);
            }
            file_put_contents($root . '/review-copy/.git', "gitdir: /separate/worktree\n");
            foreach (['core/Current.php', 'ordinary/Untracked.php', 'review-copy/core/Other.php', 'clone/core/Other.php', 'vendor/Dependency.php'] as $file) {
                file_put_contents($root . '/' . $file, "<?php\n");
            }

            $paths = [];
            foreach (RepoScanPathFilter::phpFiles($root) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $paths[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
            sort($paths);
            self::assertSame(['core/Current.php', 'ordinary/Untracked.php'], $paths);
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($root);
        }
    }
}

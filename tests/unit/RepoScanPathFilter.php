<?php
declare(strict_types=1);

final class RepoScanPathFilter
{
    /** @var array<string, true> */
    private const IGNORED_DIR_NAMES = [
        '.git' => true,
        '.worktrees' => true,
        'vendor' => true,
        'tmp' => true,
        'node_modules' => true,
        'logs' => true,
        '.omc' => true,
        '.sisyphus' => true,
        '.task' => true,
        '.claude' => true,
        '.cursor' => true,
        '.understand-anything' => true,
        '.playwright-mcp' => true,
        '.playwright-cli' => true,
        '.codegraph' => true,
        '.phpunit.cache' => true,
        '.venv' => true,
    ];

    public static function accept(SplFileInfo $current): bool
    {
        if (isset(self::IGNORED_DIR_NAMES[$current->getFilename()])) {
            return false;
        }
        $git = $current->getPathname() . '/.git';
        return !$current->isDir() || (!is_file($git) && !is_dir($git));
    }

    public static function phpFiles(string $root): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
                [self::class, 'accept']
            )
        );
    }
}

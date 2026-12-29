<?php
declare(strict_types=1);

final class MigrationFileCatalog
{
    /** @return string[] */
    public static function orderedPaths(string $migrationDir): array
    {
        if (!is_dir($migrationDir)) {
            throw new RuntimeException('Migration directory not found: ' . $migrationDir);
        }

        $ordered = [];
        $addPaths = static function (array $paths) use (&$ordered): void {
            sort($paths, SORT_STRING);
            foreach ($paths as $path) {
                $ordered[$path] = $path;
            }
        };

        foreach (['create_*.sql', 'alter_*.sql'] as $pattern) {
            $addPaths(glob($migrationDir . '/' . $pattern) ?: []);
        }
        foreach (['add_pending_vouchers_next_retry_at.sql', 'add_user_phone_column.sql'] as $filename) {
            $path = $migrationDir . '/' . $filename;
            if (is_file($path)) {
                $ordered[$path] = $path;
            }
        }
        $addPaths(glob($migrationDir . '/[0-9]*.sql') ?: []);
        $addPaths(glob($migrationDir . '/add_*.sql') ?: []);

        return array_values($ordered);
    }
}

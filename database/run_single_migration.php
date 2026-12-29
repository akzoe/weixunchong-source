<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/MigrationRunner.php';

$filename = $argv[1] ?? '';
if ($filename === '') {
    fwrite(STDERR, "usage: php run_single_migration.php <filename.sql>\n");
    exit(1);
}

try {
    (new MigrationRunner())->applyOne($filename);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

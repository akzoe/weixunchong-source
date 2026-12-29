<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/MigrationRunner.php';

try {
    $result = (new MigrationRunner())->applyAll();
    echo "\nMigration completed: {$result['applied']} applied, {$result['skipped']} skipped.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

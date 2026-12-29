<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/EnvConfig.php';
require_once __DIR__ . '/MigrationConnection.php';
require_once __DIR__ . '/MigrationSession.php';
require_once __DIR__ . '/MigrationFileCatalog.php';
require_once __DIR__ . '/MigrationSqlParser.php';
require_once __DIR__ . '/MigrationTablePolicy.php';
require_once __DIR__ . '/MigrationStore.php';
require_once __DIR__ . '/MysqliMigrationStore.php';

/**
 * Deep migration module. Callers choose all migrations or one filename; this
 * module orchestrates preflight, lock, execute, and tracker bookkeeping.
 */
final class MigrationRunner
{
    private const BACKUP_WARNING = '! Ensure a fresh backup exists before applying production data/schema changes.';
    private const EMPTY_CHECKSUM_WARNING = '! applied migration has empty checksum; skipped pending controlled backfill: ';

    private string $migrationDir;

    /** @var callable(string):void */
    private $output;

    private MigrationSession $session;

    /** @var callable(mysqli):MigrationStore */
    private $storeFactory;

    public function __construct(
        ?string $migrationDir = null,
        ?callable $output = null,
        ?MigrationSession $session = null,
        ?callable $storeFactory = null
    ) {
        $this->migrationDir = $migrationDir ?? __DIR__ . '/migrations';
        $this->output = $output ?? static function (string $message): void {
            echo $message;
        };
        $this->session = $session ?? new MigrationSession();
        $this->storeFactory = $storeFactory ?? static function (mysqli $connection): MigrationStore {
            return new MysqliMigrationStore($connection);
        };
    }

    /** @return array{applied:int,skipped:int} */
    public function applyAll(): array
    {
        $paths = $this->migrationFilePaths();
        if ($paths === []) {
            throw new RuntimeException('No migration files found in ' . $this->migrationDir);
        }

        $migrations = [];
        foreach ($paths as $path) {
            $migrations[] = $this->loadMigration($path);
        }

        return $this->apply($migrations);
    }

    /** @return array{applied:int,skipped:int} */
    public function applyOne(string $filename): array
    {
        $filename = trim($filename);
        if ($filename === '' || basename($filename) !== $filename || substr($filename, -4) !== '.sql') {
            throw new InvalidArgumentException('Migration filename must be a .sql basename');
        }

        $path = $this->migrationDir . '/' . $filename;
        if (!is_file($path)) {
            throw new RuntimeException('Migration not found: ' . $path);
        }

        return $this->apply([$this->loadMigration($path)]);
    }

    /**
     * @param array<int,array{filename:string,checksum:string,statements:string[]}> $migrations
     * @return array{applied:int,skipped:int}
     */
    private function apply(array $migrations): array
    {
        $storeFactory = $this->storeFactory;
        return $this->session->run(function (mysqli $connection) use ($migrations, $storeFactory): array {
            $store = $storeFactory($connection);
            $store->ensureTracker();
            $applied = $store->applied();
            $this->write(self::BACKUP_WARNING . "\n");

            foreach ($applied as $filename => $checksum) {
                if ($checksum === MigrationStore::IN_PROGRESS) {
                    throw new RuntimeException('Incomplete migration requires manual review: ' . $filename);
                }
            }

            $result = ['applied' => 0, 'skipped' => 0];
            foreach ($migrations as $migration) {
                $filename = $migration['filename'];
                if (array_key_exists($filename, $applied)) {
                    $recordedChecksum = $applied[$filename];
                    if ($recordedChecksum === null || $recordedChecksum === '') {
                        $this->write(self::EMPTY_CHECKSUM_WARNING . $filename . "\n");
                        $result['skipped']++;
                        continue;
                    }
                    if (!hash_equals($recordedChecksum, $migration['checksum'])) {
                        throw new RuntimeException('Checksum mismatch for already applied migration: ' . $filename);
                    }

                    $this->write("↷ {$filename} already applied\n");
                    $result['skipped']++;
                    continue;
                }

                $this->write("→ {$filename}\n");
                $store->claim($filename);
                foreach ($migration['statements'] as $statement) {
                    $store->execute($statement);
                }
                $store->finish($filename, $migration['checksum']);
                $applied[$filename] = $migration['checksum'];
                $result['applied']++;
                $this->write("✓ {$filename} applied (" . count($migration['statements']) . " statements)\n");
            }

            return $result;
        });
    }

    /** @return string[] */
    private function migrationFilePaths(): array
    {
        return MigrationFileCatalog::orderedPaths($this->migrationDir);
    }

    /** @return array{filename:string,checksum:string,statements:string[]} */
    private function loadMigration(string $path): array
    {
        $sql = file_get_contents($path);
        if ($sql === false || $sql === '') {
            throw new RuntimeException('Empty or unreadable migration: ' . basename($path));
        }

        $statements = $this->parseSqlStatements($sql);
        foreach ($statements as $statement) {
            MigrationTablePolicy::assertOwned($statement, basename($path));
        }

        return [
            'filename' => basename($path),
            'checksum' => hash('sha256', $sql),
            'statements' => $statements,
        ];
    }

    /** @return string[] */
    private function parseSqlStatements(string $sql): array
    {
        return MigrationSqlParser::statements($sql);
    }

    private function write(string $message): void
    {
        ($this->output)($message);
    }
}

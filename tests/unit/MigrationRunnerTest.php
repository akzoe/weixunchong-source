<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/database/MigrationRunner.php';
require_once dirname(__DIR__, 2) . '/database/MigrationSession.php';
require_once __DIR__ . '/FakeMigrationStore.php';

final class MigrationRunnerTest extends TestCase
{
    private string $migrationDir;
    private string $outputLog = '';

    protected function setUp(): void
    {
        $this->outputLog = '';
        $this->migrationDir = dirname(__DIR__, 2) . '/tmp/' . date('Ymd_His') . '_migration_runner_' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($this->migrationDir, 0700, true));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->migrationDir . '/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($this->migrationDir)) {
            rmdir($this->migrationDir);
        }
    }

    public function testExternalInterfaceStaysAtApplyAllAndApplyOne(): void
    {
        $methods = array_values(array_filter(
            (new ReflectionClass(MigrationRunner::class))->getMethods(ReflectionMethod::IS_PUBLIC),
            static function (ReflectionMethod $method): bool {
                return $method->getDeclaringClass()->getName() === MigrationRunner::class;
            }
        ));

        self::assertSame(['__construct', 'applyAll', 'applyOne'], array_column($methods, 'name'));
    }

    /** @dataProvider foreignWriteProvider */
    public function testApplyOneRejectsForeignWriteBeforeOpeningDatabaseConnection(string $sql, string $target): void
    {
        file_put_contents($this->migrationDir . '/bad.sql', $sql);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Migration bad.sql targets non-owned table: ' . $target);
        (new MigrationRunner($this->migrationDir))->applyOne('bad.sql');
    }

    /** @return array<string,array{string,string}> */
    public static function foreignWriteProvider(): array
    {
        return [
            'procedure body' => [
                "CREATE PROCEDURE p()\nBEGIN\nALTER TABLE `weixunchong_users` ADD COLUMN x INT;\nEND;",
                'weixunchong_users',
            ],
            'qualified update' => ['UPDATE mysql.user SET x = 1', 'mysql.user'],
            'rename destination' => ['RENAME TABLE wx_owned TO chatgpt_owned', 'chatgpt_owned'],
            'second dropped table' => ['DROP TABLE IF EXISTS wx_owned, wxc_foreign', 'wxc_foreign'],
        ];
    }

    public function testApplyOneFailsClosedWhenWriteSyntaxHasNoParsableTarget(): void
    {
        file_put_contents($this->migrationDir . '/bad.sql', 'UPDATE (SELECT * FROM wx_owned) AS derived SET derived.value = 1;');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Migration bad.sql has an unrecognized write target');
        (new MigrationRunner($this->migrationDir))->applyOne('bad.sql');
    }

    public function testApplyAllPreflightsEveryFileBeforeOpeningDatabaseConnection(): void
    {
        file_put_contents($this->migrationDir . '/create_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        file_put_contents($this->migrationDir . '/alter_foreign.sql', 'ALTER TABLE mysql.user ADD COLUMN x INT;');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Migration alter_foreign.sql targets non-owned table: mysql.user');
        (new MigrationRunner($this->migrationDir))->applyAll();
    }

    public function testParserPreservesSemicolonsInsideQuotedStrings(): void
    {
        $statements = $this->executedStatements(
            'create_wx_quoted.sql',
            "CREATE TABLE `wx_owned` (`value` VARCHAR(10) DEFAULT 'a;b');\nSELECT \"c;d\";"
        );

        self::assertSame([
            "CREATE TABLE `wx_owned` (`value` VARCHAR(10) DEFAULT 'a;b')",
            'SELECT "c;d"',
        ], $statements);
    }

    public function testParserPreservesCustomDelimiterInsideQuotedStrings(): void
    {
        $sql = "DELIMITER //\nCREATE PROCEDURE p()\nBEGIN\n    SELECT 'https://example.test/a//b';\nEND//\nDELIMITER ;\nCALL p();";
        $statements = $this->executedStatements('create_wx_delim.sql', $sql);

        self::assertCount(2, $statements);
        self::assertStringContainsString("SELECT 'https://example.test/a//b';", $statements[0]);
        self::assertSame('CALL p()', $statements[1]);
    }

    public function testParserClearsCommentBufferBeforeDelimiter(): void
    {
        $sql = "-- comment before delimiter; with apostrophe's text\nDELIMITER //\nCREATE PROCEDURE p()\nBEGIN\n    SELECT 1;\nEND//\nDELIMITER ;\nCALL p();";
        $statements = $this->executedStatements('create_wx_comment.sql', $sql);

        self::assertCount(2, $statements);
        self::assertStringStartsWith('CREATE PROCEDURE p()', $statements[0]);
        self::assertSame('CALL p()', $statements[1]);
    }

    public function testApplyOneAcceptsOnlySqlBasename(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Migration filename must be a .sql basename');
        (new MigrationRunner($this->migrationDir))->applyOne('../not-a-migration.sql');
    }

    public function testAcquireFailureNeverTouchesStore(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        $runner = new MigrationRunner(
            $this->migrationDir,
            $this->logger(),
            new MigrationSession(
                static function () use ($connection): mysqli { return $connection; },
                static function (): void { throw new RuntimeException('lock held'); },
                static function (): void {},
                static function (): void {}
            ),
            static function () use ($store): MigrationStore { return $store; }
        );

        try {
            $runner->applyOne('create_wx_owned.sql');
            self::fail('expected lock failure');
        } catch (RuntimeException $error) {
            self::assertSame('lock held', $error->getMessage());
        }
        self::assertSame([], $store->events);
    }

    public function testStatementFailureRemainsPrimaryWhenReleaseFails(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->executeError = new RuntimeException('statement failed');
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        $runner = new MigrationRunner(
            $this->migrationDir,
            $this->logger(),
            new MigrationSession(
                static function () use ($connection): mysqli { return $connection; },
                static function (): void {},
                static function (): void { throw new RuntimeException('release failed'); },
                static function (): void {}
            ),
            static function () use ($store): MigrationStore { return $store; }
        );

        try {
            $runner->applyOne('create_wx_owned.sql');
            self::fail('expected statement failure');
        } catch (RuntimeException $error) {
            self::assertSame('statement failed', $error->getMessage());
        }
    }

    public function testFinishFailureIsRecordedAsPrimary(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->finishError = new RuntimeException('Unable to complete migration');
        try {
            $this->runner($store)->applyOne('create_wx_owned.sql');
            self::fail('expected record failure');
        } catch (RuntimeException $error) {
            self::assertSame('Unable to complete migration', $error->getMessage());
        }
        self::assertContains('execute', $store->events);
    }

    public function testInterruptedMigrationCannotBeSkippedOnRetry(): void
    {
        $file = 'create_wx_owned.sql';
        file_put_contents($this->migrationDir . '/' . $file, 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->executeError = new RuntimeException('statement failed');
        try {
            $this->runner($store)->applyOne($file);
            self::fail('Expected statement failure');
        } catch (RuntimeException $error) {
            self::assertSame('statement failed', $error->getMessage());
        }
        $store->executeError = null;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete migration requires manual review: ' . $file);
        $this->runner($store)->applyAll();
    }

    public function testEmptyChecksumSkipsWithSecurityWarning(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->appliedRows = ['create_wx_owned.sql' => null];
        $result = $this->runner($store)->applyOne('create_wx_owned.sql');

        self::assertSame(['applied' => 0, 'skipped' => 1], $result);
        self::assertStringContainsString('empty checksum', $this->outputLog);
        self::assertSame([], $store->executed);
    }

    public function testChecksumMismatchFailsClosed(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->appliedRows = ['create_wx_owned.sql' => str_repeat('a', 64)];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Checksum mismatch for already applied migration: create_wx_owned.sql');
        $this->runner($store)->applyOne('create_wx_owned.sql');
    }

    public function testHalfFinishedDuplicateIsSkippedWhenStoreRecovers(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->executeDuplicateRecovered = true;
        $result = $this->runner($store)->applyOne('create_wx_owned.sql');

        self::assertSame(['applied' => 1, 'skipped' => 0], $result);
        self::assertContains('duplicate-skip', $store->events);
        self::assertContains('finish:create_wx_owned.sql', $store->events);
    }

    public function testHalfFinishedDuplicateFailsClosedOnSchemaDrift(): void
    {
        file_put_contents($this->migrationDir . '/create_wx_owned.sql', 'CREATE TABLE `wx_owned` (`id` INT);');
        $store = new FakeMigrationStore();
        $store->executeError = new RuntimeException('Migration schema drift: column missing', 1050);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Migration schema drift');
        $this->runner($store)->applyOne('create_wx_owned.sql');
    }

    /** @return string[] */
    private function executedStatements(string $filename, string $sql): array
    {
        file_put_contents($this->migrationDir . '/' . $filename, $sql);
        $store = new FakeMigrationStore();
        $this->runner($store)->applyOne($filename);
        return $store->executed;
    }

    private function runner(FakeMigrationStore $store): MigrationRunner
    {
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        return new MigrationRunner(
            $this->migrationDir,
            $this->logger(),
            new MigrationSession(
                static function () use ($connection): mysqli { return $connection; },
                static function (): void {},
                static function (): void {},
                static function (): void {}
            ),
            static function () use ($store): MigrationStore { return $store; }
        );
    }

    /** @return callable(string):void */
    private function logger(): callable
    {
        return function (string $message): void {
            $this->outputLog .= $message;
        };
    }
}

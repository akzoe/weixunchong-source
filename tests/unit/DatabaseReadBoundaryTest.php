<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The four public read methods must reject writes before a driver sees SQL. */
final class DatabaseReadBoundaryTest extends TestCase
{
    private function databaseWithProbe(&$connection): Database
    {
        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        $connection = new class {
            public int $prepareCalls = 0;
            public function ping(): bool { return true; }
            public function prepare(string $sql) {
                $this->prepareCalls++;
                return new class {
                    public function execute(): bool { return true; }
                    public function close(): void {}
                    public function get_result() {
                        return new class {
                            public function fetch_assoc(): array { return ['id' => 1]; }
                            public function fetch_all(int $mode): array { return [['id' => 1]]; }
                        };
                    }
                };
            }
        };
        wxc_test_accessible(new ReflectionProperty(Database::class, 'conn'))->setValue($db, $connection);
        return $db;
    }

    /** @dataProvider unsafeReadProvider */
    public function testWriteCannotPassThroughReadApi(string $method, string $sql): void
    {
        $db = $this->databaseWithProbe($connection);
        try {
            $db->$method($sql);
            self::fail('read API admitted a write statement');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Read statement not allowed', $error->getMessage());
        } finally {
            self::assertSame(0, $connection->prepareCalls, 'unsafe SQL reached the database driver');
        }
    }

    public static function unsafeReadProvider(): array
    {
        $queries = [
            'update' => "UPDATE wx_users SET admin_role = 'admin' WHERE id = 1",
            'foreign update' => "UPDATE unrelated_table SET value = 'x' WHERE id = 1",
            'insert' => "INSERT INTO wx_users (openid) VALUES ('probe')",
            'replace' => "REPLACE INTO wx_users (id) VALUES (1)",
            'delete' => 'DELETE FROM wx_users WHERE id = 1',
            'ddl' => 'TRUNCATE TABLE wx_users',
            'call' => 'CALL some_procedure()',
            'session' => 'SET SESSION sql_mode = 0',
            'comment' => "/* SELECT */ UPDATE wx_users SET username = 'probe' WHERE id = 1",
            'executable comment' => "/*!50000 UPDATE wx_users SET username = 'probe' WHERE id = 1 */",
            'cte update' => "WITH unused AS (SELECT 1) UPDATE wx_users SET username = 'probe' WHERE id = 1",
            'cte delete' => 'WITH unused AS (SELECT 1) DELETE FROM wx_users WHERE id = 1',
            'analyzed update' => 'EXPLAIN ANALYZE UPDATE wx_users u JOIN wx_voucher v ON u.id = v.id SET u.id = 1',
            'analyzed delete' => 'EXPLAIN FORMAT=TREE ANALYZE DELETE u FROM wx_users u JOIN wx_voucher v ON u.id = v.id',
            'analyzed cte write' => 'EXPLAIN ANALYZE WITH unused AS (SELECT 1) UPDATE wx_users SET id = 1',
            'outfile' => "SELECT id INTO OUTFILE '/tmp/never-created' FROM wx_users",
            'dumpfile' => "SELECT id FROM wx_users INTO DUMPFILE '/tmp/never-created'",
        ];
        $cases = [];
        foreach (['getRow', 'getAll', 'getRowStrict', 'getAllStrict'] as $method) {
            foreach ($queries as $name => $sql) { $cases[$method . ' ' . $name] = [$method, $sql]; }
        }
        return $cases;
    }

    /** @dataProvider safeReadProvider */
    public function testExistingReadAndExplainContractsStillWork(string $method, string $sql): void
    {
        $db = $this->databaseWithProbe($connection);
        self::assertNotEmpty($db->$method($sql));
        self::assertSame(1, $connection->prepareCalls);
    }

    public static function safeReadProvider(): array
    {
        $queries = [
            'SELECT id FROM wx_users LIMIT 1 FOR UPDATE',
            'SHOW INDEX FROM wx_voucher',
            'EXPLAIN UPDATE wx_users SET id = 1 WHERE id = 1',
            'EXPLAIN ANALYZE FORMAT=TREE SELECT id FROM wx_users',
            'EXPLAIN FORMAT=TREE ANALYZE SELECT id FROM wx_users',
            "SELECT 'INTO OUTFILE' AS `INTO OUTFILE` FROM wx_users",
            'WITH unused AS (SELECT 1) SELECT id FROM wx_users',
            'WITH RECURSIVE `UPDATE` AS (SELECT (1)) SELECT id FROM wx_users',
        ];
        $cases = [];
        foreach (['getRow', 'getAll', 'getRowStrict', 'getAllStrict'] as $method) {
            foreach ($queries as $index => $sql) { $cases[$method . ' ' . $index] = [$method, $sql]; }
        }
        return $cases;
    }
}

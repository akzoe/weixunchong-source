<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/Database.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';

/**
 * Database 白名单校验单元测试
 *
 * 使用反射访问 private validate 方法 + newInstanceWithoutConstructor 跳过 DB 连接。
 * 目标：锁定 ALLOWED_TABLES 白名单 + 列名正则，防止 SQL 注入回归。
 */
final class DatabaseTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        // 跳过构造器避免真实 DB 连接
        $this->db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
    }

    private function invokeValidateTable(string $table): void
    {
        $m = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateTableName'));
        $m->invoke($this->db, $table);
    }

    private function invokeValidateColumns(array $cols): void
    {
        $m = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateColumns'));
        $m->invoke($this->db, $cols);
    }

    private function invokeGetParamTypes(array $params): string
    {
        $m = wxc_test_accessible(new ReflectionMethod(Database::class, 'getParamTypes'));
        if (PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }
        return (string) $m->invoke($this->db, $params);
    }

    private function setPrivateProperty(string $name, $value): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(Database::class, $name));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($this->db, $value);
    }

    // ------------------------ 表名白名单 ------------------------

    public static function allowedTablesProvider(): array
    {
        return [
            ['wx_users'],
            ['wx_voucher'],
            ['wx_submitted_info'],
            ['wx_drafts'],
            ['wx_payment_intents'],
            ['wx_pending_vouchers'],
            ['wx_refund_requests'],
            ['wx_order_status'],
            ['wx_sms_verifications'],
            ['wx_sms_notices'],
            ['wx_pet_deliveries'],
            ['wx_pet_delivery_versions'],
            ['wx_pet_delivery_jobs'],
            ['wx_pet_delivery_binding_candidates'],
            ['wx_pet_delivery_escalations'],
            ['wx_pet_delivery_aftersales'],
            ['wx_pet_delivery_clues'],
            ['wx_pet_delivery_version_actions'],
        ];
    }

    /** @dataProvider allowedTablesProvider */
    public function testAllowedTablesPass(string $table): void
    {
        $this->expectNotToPerformAssertions();
        $this->invokeValidateTable($table);
    }

    public static function rejectedTablesProvider(): array
    {
        return [
            'Not whitelisted legacy CMS table' => ['weixunchong_ecms_xunchong'],
            'SQL injection via quote'          => ["wx_users'; DROP TABLE wx_users;--"],
            'Case-sensitive mismatch'          => ['WX_VOUCHER'],
            'System schema'                    => ['information_schema.tables'],
            'Empty string'                     => [''],
            'Backtick escape'                  => ['`wx_voucher`'],
            'Typo'                             => ['wx_vouchers'],
            'Dashboard-only table not allowed' => ['admin_ops_log'],
        ];
    }

    /** @dataProvider rejectedTablesProvider */
    public function testRejectedTablesThrow(string $table): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Table name not allowed/');
        $this->invokeValidateTable($table);
    }

    // ------------------------ 列名正则 ------------------------

    public static function validColumnsProvider(): array
    {
        return [
            [['id']],
            [['user_openid']],
            [['status', 'price', 'expire_time']],
            [['_private_col']],           // 下划线开头允许
            [['col123']],
            [['a']],                      // 单字符
            [[str_repeat('a', 64)]],      // 64 字符上限
        ];
    }

    /** @dataProvider validColumnsProvider */
    public function testValidColumnsPass(array $cols): void
    {
        $this->expectNotToPerformAssertions();
        $this->invokeValidateColumns($cols);
    }

    public static function invalidColumnsProvider(): array
    {
        return [
            'SQL injection via quote' => [["id' OR '1'='1"]],
            'Backtick'                => [['`id`']],
            'Space'                   => [['user id']],
            'Semicolon'               => [['id;']],
            'Starts with digit'       => [['1col']],
            'Dash'                    => [['user-id']],
            'Dot qualified'           => [['table.col']],
            'Empty'                   => [['']],
            'Unicode (currently disallowed by [a-zA-Z_][a-zA-Z0-9_])' => [['用户']],
            'Comment attempt'         => [['id/**/']],
            'Over 64 chars'           => [[str_repeat('a', 65)]],
            'Mixed valid+invalid'     => [['id', 'col; DROP TABLE x']],
        ];
    }

    /** @dataProvider invalidColumnsProvider */
    public function testInvalidColumnsThrow(array $cols): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Invalid column name/');
        $this->invokeValidateColumns($cols);
    }

    public function testEmptyColumnsListPassesSilently(): void
    {
        // 空数组不应抛异常（由上游业务逻辑决定是否允许）
        $this->expectNotToPerformAssertions();
        $this->invokeValidateColumns([]);
    }

    public function testGetParamTypesAllowsOnlyScalarAndNullParams(): void
    {
        $this->assertSame('isdsi', $this->invokeGetParamTypes([1, 'two', 3.5, null, true]));
    }

    /** @return array<string, array{0:mixed}> */
    public static function nonScalarSqlParamsProvider(): array
    {
        $resource = fopen('php://memory', 'r');

        return [
            'array' => [[1, 2, 3]],
            'object' => [new stdClass()],
            'resource' => [$resource],
        ];
    }

    /** @dataProvider nonScalarSqlParamsProvider */
    public function testGetParamTypesThrowsForNonScalarParams($param): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SQL parameter must be scalar or null');

        $this->invokeGetParamTypes([$param]);
    }


    public function testReadQueriesRejectNonWxTablesByDefault(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SELECT id FROM weixunchong_ecms_xunchong WHERE id = ?');
    }

    public function testRuntimeDatabaseDoesNotExposeRawMysqliCapabilities(): void
    {
        $reflection = new ReflectionClass(Database::class);

        foreach (['getConnection', 'query', 'prepare'] as $method) {
            self::assertFalse(
                $reflection->hasMethod($method) && $reflection->getMethod($method)->isPublic(),
                "Runtime Database must not expose raw mysqli capability: {$method}"
            );
        }
    }

    public function testTestSqlIsUnavailableOutsideCliTestingDatabase(): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'production', 'DB_NAME' => 'weixunchong_com']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Test SQL is only available');

        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', ['outside-test']);
    }

    public function testEnsureConnectedReturnsWhenPingSucceeds(): void
    {
        $conn = new class {
            public function ping(): bool
            {
                return true;
            }
        };
        $this->setPrivateProperty('conn', $conn);
        $this->setPrivateProperty('transactionActive', false);
        $this->db->ensureConnected();
        self::assertTrue($conn->ping());
    }

    public function testEnsureConnectedRefusesReconnectDuringTransaction(): void
    {
        $this->setPrivateProperty('conn', null);
        $this->setPrivateProperty('transactionActive', true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Database connection lost during active transaction');
        $this->db->ensureConnected();
    }

    public function testEnsureConnectedThrowsAfterFailedReconnect(): void
    {
        $this->setPrivateProperty('conn', null);
        $this->setPrivateProperty('transactionActive', false);
        $this->setPrivateProperty('config', [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => 1,
            'DB_USERNAME' => 'wxc_no_such_user',
            'DB_PASSWORD' => 'x',
            'DB_NAME' => 'wxc_no_such_db',
            'DB_CONNECT_TIMEOUT' => 1,
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Database reconnect failed:');
        $this->db->ensureConnected();
    }

    public function testExtractTestSqlTablesFindsUpdateFromAndJoinTables(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'extractTestSqlTables'));
        $tables = $method->invoke(
            $this->db,
            'UPDATE wx_users u JOIN wx_voucher v ON v.user_openid = u.openid SET u.username = ? FROM wx_drafts'
        );
        self::assertContains('wx_users', $tables);
        self::assertContains('wx_voucher', $tables);
        self::assertContains('wx_drafts', $tables);
    }

    public function testTestSqlRejectsUnsafeStatementShapeBeforeDatabaseConnection(): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'testing', 'DB_NAME' => 'weixunchong_test']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Test SQL statement not allowed');

        $this->db->executeTestSql('DROP TABLE wx_users');
    }

    public function testTestSqlRejectsNonWhitelistedTableBeforeDatabaseConnection(): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'testing', 'DB_NAME' => 'weixunchong_test']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Table name not allowed');

        $this->db->executeTestSql('DELETE FROM weixunchong_ecms_xunchong WHERE id = ?', [1]);
    }

    public function testTestSqlAllowsMultipleUpsertAssignments(): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'testing', 'DB_NAME' => 'weixunchong_test']);
        $stmt = new class {
            public int $affected_rows = 1;
            public string $error = '';

            public function execute(): bool { return true; }
            public function close(): void {}
        };
        $conn = new class($stmt) {
            private $stmt;
            public string $error = '';

            public function __construct($stmt) { $this->stmt = $stmt; }
            public function ping(): bool { return true; }
            public function prepare(string $sql) { return $this->stmt; }
        };
        $this->setPrivateProperty('conn', $conn);

        self::assertSame(
            1,
            $this->db->executeTestSql(
                'INSERT INTO wx_users (openid, username) SELECT openid, username FROM wx_users ON DUPLICATE KEY UPDATE username = VALUES(username), admin_role = VALUES(admin_role)'
            )
        );
    }

    public function testTestSqlRejectsForeignJoinBeforeDatabaseConnection(): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'testing', 'DB_NAME' => 'weixunchong_test']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Table name not allowed');

        $this->db->executeTestSql(
            'DELETE rr FROM wx_refund_requests rr INNER JOIN weixunchong_ecms_xunchong foreign_row ON foreign_row.id = rr.id WHERE rr.id = ?',
            [1]
        );
    }

    /** @dataProvider foreignCommaJoinTestSqlProvider */
    public function testTestSqlRejectsForeignCommaJoinBeforeDatabaseConnection(string $sql, string $message = 'Table name not allowed'): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'testing', 'DB_NAME' => 'weixunchong_test']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->db->executeTestSql($sql);
    }

    public static function foreignCommaJoinTestSqlProvider(): array
    {
        return [
            'unqualified foreign table' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM wx_users seed, weixunchong_ecms_xunchong foreign_row',
            ],
            'schema-qualified foreign table' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM wx_users seed, foreign_schema.weixunchong_ecms_xunchong foreign_row',
            ],
            'parenthesized unqualified foreign table' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM (wx_users seed, weixunchong_ecms_xunchong foreign_row)',
            ],
            'parenthesized schema-qualified foreign table' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM (wx_users seed, foreign_schema.weixunchong_ecms_xunchong foreign_row)',
            ],
            'parenthesized foreign table after quoted alias containing opening parenthesis' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM (wx_users `seed(`, weixunchong_ecms_xunchong foreign_row)',
            ],
            'parenthesized schema-qualified foreign table after quoted alias containing opening parenthesis' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM (wx_users `seed(`, foreign_schema.weixunchong_ecms_xunchong foreign_row)',
            ],
            'parenthesized foreign table after quoted alias with escaped backtick and opening parenthesis' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM (wx_users `seed``(`, weixunchong_ecms_xunchong foreign_row)',
            ],
            'straight join foreign table' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM wx_users seed STRAIGHT_JOIN weixunchong_ecms_xunchong foreign_row ON foreign_row.id = seed.id',
            ],
            'straight join schema-qualified foreign table' => [
                'INSERT INTO wx_users (openid) SELECT foreign_row.openid FROM wx_users seed STRAIGHT_JOIN foreign_schema.weixunchong_ecms_xunchong foreign_row ON foreign_row.id = seed.id',
                'Schema-qualified table not allowed',
            ],
        ];
    }

    public function testUpdateRejectsForeignSchemaSubqueryBeforeDatabaseConnection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Schema-qualified table not allowed in write condition');

        $this->db->update(
            'wx_users',
            ['admin_role' => 'admin'],
            'id IN (SELECT id FROM foreign_schema.wx_users WHERE id = ?)',
            [1]
        );
    }

    public function testDeleteRejectsForeignSchemaSubqueryBeforeDatabaseConnection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Schema-qualified table not allowed in write condition');

        $this->db->delete(
            'wx_users',
            'EXISTS (SELECT 1 FROM foreign_schema.wx_voucher WHERE id = ?)',
            [1]
        );
    }

    /** @dataProvider schemaQualifiedTestSqlProvider */
    public function testTestSqlRejectsSchemaQualifiedWriteBeforeDatabaseConnection(string $sql): void
    {
        $this->setPrivateProperty('config', ['ENV' => 'testing', 'DB_NAME' => 'weixunchong_test']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Schema-qualified table not allowed in test SQL');

        $this->db->executeTestSql($sql, [1]);
    }

    public static function schemaQualifiedTestSqlProvider(): array
    {
        return [
            'insert' => ['INSERT INTO foreign_schema.wx_users (id) VALUES (?)'],
            'update' => ['UPDATE foreign_schema.wx_users SET admin_role = \'admin\' WHERE id = ?'],
            'delete' => ['DELETE FROM foreign_schema.wx_users WHERE id = ?'],
        ];
    }

    public static function commentPrefixedReadProvider(): array
    {
        return [
            'block comment' => ['/* audit */ SELECT id FROM weixunchong_ecms_xunchong WHERE id = ?'],
            'line comment' => ["-- audit\nSELECT id FROM weixunchong_ecms_xunchong WHERE id = 1"],
        ];
    }

    /** @dataProvider commentPrefixedReadProvider */
    public function testCommentPrefixedReadsAreRejectedBeforeDatabaseConnection(string $sql): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, $sql);
    }

    public static function guardedReadStatementsProvider(): array
    {
        return [
            'SHOW metadata read' => ['SHOW COLUMNS FROM weixunchong_ecms_xunchong'],
            'SHOW CREATE TABLE read' => ['SHOW CREATE TABLE weixunchong_ecms_xunchong'],
            'DESCRIBE table read' => ['DESCRIBE weixunchong_ecms_xunchong'],
            'EXPLAIN select read' => ['EXPLAIN SELECT id FROM weixunchong_ecms_xunchong'],
            'TABLE statement read' => ['TABLE weixunchong_ecms_xunchong'],
        ];
    }

    /** @dataProvider guardedReadStatementsProvider */
    public function testRuntimeReadValidationRejectsOtherReadFormsForNonWxTables(string $sql): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, $sql);
    }

    public static function unscopedShowProvider(): array
    {
        return [
            'all tables' => ['SHOW TABLES'],
            'all table status' => ['SHOW TABLE STATUS'],
        ];
    }

    /** @dataProvider unscopedShowProvider */
    public function testUnscopedShowMetadataIsRejectedBeforeConnection(string $sql): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read statement not allowed');

        $method->invoke($this->db, $sql);
    }

    public function testShowMetadataRejectsAnExplicitForeignSchema(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SHOW COLUMNS FROM wx_users FROM foreign_schema');
    }

    public function testSqlCommentMarkersInsideStringsCannotHideANonWxTable(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed: weixunchong_ecms_xunchong');
        $method->invoke($this->db, "SELECT '-- not a comment' AS marker FROM weixunchong_ecms_xunchong");
    }

    public function testTableNamesInsideStringsAreIgnored(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectNotToPerformAssertions();
        $method->invoke($this->db, "SELECT 'FROM weixunchong_ecms_xunchong' AS marker FROM wx_users");
    }

    public function testExplainOptionsAndOwnedDmlTargetsAreAllowed(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectNotToPerformAssertions();
        $method->invoke($this->db, 'EXPLAIN FORMAT=JSON SELECT id FROM wx_users');
        $method->invoke($this->db, 'EXPLAIN ANALYZE SELECT id FROM wx_users');
        $method->invoke($this->db, "EXPLAIN UPDATE wx_users SET admin_role = 'admin' WHERE id = 1");
        $method->invoke($this->db, 'EXPLAIN INSERT INTO wx_drafts (id) SELECT id FROM wx_users');
    }

    public function testExplainRejectsNonWxDmlTarget(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed: weixunchong_ecms_xunchong');
        $method->invoke($this->db, "EXPLAIN UPDATE weixunchong_ecms_xunchong SET title = 'x' WHERE id = 1");
    }

    public function testReadQueriesAllowWxTablesAndSchemaIntrospection(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectNotToPerformAssertions();
        $method->invoke($this->db, 'SELECT v.id FROM wx_voucher v LEFT JOIN wx_refund_requests r ON r.voucher_id = v.id WHERE v.id = ?');
        $method->invoke($this->db, 'SHOW INDEX FROM wx_voucher');
        $method->invoke($this->db, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        $method->invoke($this->db, 'SELECT 1 AS ping');
    }

    public function testReadQueriesRejectCommaJoinedNonWxTables(): void
    {
        // comma join（旧式逗号连接）的第 2+ 张表不能绕过读表白名单。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SELECT v.id FROM wx_voucher v, weixunchong_ecms_xunchong s WHERE s.id = v.id');
    }

    public function testReadQueriesRejectNestedCommaJoinedNonWxTables(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke(
            $this->db,
            'SELECT nested.id FROM (SELECT u.id FROM wx_users u, weixunchong_ecms_xunchong s) nested'
        );
    }

    public function testReadQueriesRejectSchemaQualifiedWxTableOutsideOwnedDatabase(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SELECT id FROM foreign_schema.wx_users WHERE id = ?');
    }

    public function testReadQueriesAllowCommaJoinedWxTables(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectNotToPerformAssertions();
        $method->invoke($this->db, 'SELECT v.id, u.openid FROM wx_voucher v, wx_users u WHERE v.user_openid = u.openid');
    }

    public function testReadQueriesAllowSubqueryTableFactorAlongsideCommaJoin(): void
    {
        // 子查询作为 table_factor 时，其别名（如 t）不得被误判成表名导致合法查询被拒。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectNotToPerformAssertions();
        $method->invoke($this->db, 'SELECT t.id FROM (SELECT id FROM wx_voucher) t, wx_users u WHERE u.id = t.id');
    }

    public function testReadQueriesRejectBlockCommentObfuscatedNonWxTables(): void
    {
        // 块注释 /**/ 被 MySQL 当作空白：FROM/**/tbl == FROM tbl，不得借此绕过读表白名单。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SELECT * FROM/**/weixunchong_ecms_xunchong');
    }

    public function testReadQueriesRejectLineCommentObfuscatedNonWxTables(): void
    {
        // 行注释 -- 到行尾：把非法表名藏到换行后（FROM-- x\ntbl）同样不得绕过白名单。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, "SELECT *\nFROM-- pick\nweixunchong_ecms_xunchong");
    }

    public function testReadQueriesStillDetectTablesInsideExecutableComment(): void
    {
        // 防回归：/*! ... */ 可执行注释内容会被 MySQL 执行，其表名必须照常校验，
        // 注释剥离不得吞掉可执行注释内容导致漏检。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SELECT id FROM wx_users /*! UNION SELECT id FROM weixunchong_ecms_xunchong */');
    }

    public function testReadQueriesAllowBlockCommentBetweenWxTables(): void
    {
        // 可用性守护：合法 wx 表 + 块注释作分隔不得被误拒（剥离后识别为 wx_voucher）。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectNotToPerformAssertions();
        $method->invoke($this->db, 'SELECT v.id FROM/**/wx_voucher v WHERE v.id = ?');
    }

    public function testReadQueriesRejectStraightJoinedNonWxTables(): void
    {
        // MySQL STRAIGHT_JOIN（下划线连写，无词边界）同属 JOIN 语义，其表名不得绕过白名单。
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $method->invoke($this->db, 'SELECT v.id FROM wx_voucher v STRAIGHT_JOIN weixunchong_ecms_xunchong s ON s.id = v.id');
    }

    public function testTransactionLifecycleTracksActiveState(): void
    {
        $conn = new class {
            public string $error = '';

            public function ping(): bool { return true; }
            public function begin_transaction(): bool { return true; }
            public function commit(): bool { return true; }
            public function rollback(): bool { return true; }
        };
        $this->setPrivateProperty('conn', $conn);

        $this->assertFalse($this->db->inTransaction());
        $this->db->beginTransaction();
        $this->assertTrue($this->db->inTransaction());
        $this->db->commit();
        $this->assertFalse($this->db->inTransaction());

        $this->db->beginTransaction();
        $this->assertTrue($this->db->inTransaction());
        $this->db->rollback();
        $this->assertFalse($this->db->inTransaction());
    }

    public function testRunInTransactionCommitsOwnedTransactionAndReturnsValue(): void
    {
        $conn = $this->workingTransactionConnection();
        $this->setPrivateProperty('conn', $conn);

        $result = $this->db->runInTransaction(static function (): string {
            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, $conn->beginCalls);
        self::assertSame(1, $conn->commitCalls);
        self::assertSame(0, $conn->rollbackCalls);
        self::assertFalse($this->db->inTransaction());
    }

    public function testRunInTransactionRollsBackOwnedTransactionOnFailure(): void
    {
        $conn = $this->workingTransactionConnection();
        $this->setPrivateProperty('conn', $conn);

        try {
            $this->db->runInTransaction(static function (): void {
                throw new RuntimeException('operation failed');
            });
            self::fail('transaction operation failure must escape');
        } catch (RuntimeException $e) {
            self::assertSame('operation failed', $e->getMessage());
        }

        self::assertSame(1, $conn->beginCalls);
        self::assertSame(0, $conn->commitCalls);
        self::assertSame(1, $conn->rollbackCalls);
        self::assertFalse($this->db->inTransaction());
    }

    public function testRunInTransactionLeavesCallerOwnedTransactionOpenOnSuccessAndFailure(): void
    {
        $conn = $this->workingTransactionConnection();
        $this->setPrivateProperty('conn', $conn);
        $this->db->beginTransaction();

        self::assertSame('joined', $this->db->runInTransaction(static function (): string {
            return 'joined';
        }));
        try {
            $this->db->runInTransaction(static function (): void {
                throw new RuntimeException('joined operation failed');
            });
            self::fail('joined transaction operation failure must escape');
        } catch (RuntimeException $e) {
            self::assertSame('joined operation failed', $e->getMessage());
        }

        self::assertSame(1, $conn->beginCalls);
        self::assertSame(0, $conn->commitCalls);
        self::assertSame(0, $conn->rollbackCalls);
        self::assertTrue($this->db->inTransaction());
        $this->db->rollback();
    }

    public function testBeginTransactionThrowsWhenAlreadyActive(): void
    {
        $this->setPrivateProperty('transactionActive', true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already active');

        $this->db->beginTransaction();
    }

    public function testCommitThrowsWhenNoTransactionIsActive(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no active');

        $this->db->commit();
    }

    public function testRollbackThrowsWhenNoTransactionIsActive(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no active');

        $this->db->rollback();
    }

    public function testBeginTransactionFailureThrowsRuntimeException(): void
    {
        $conn = new class {
            public string $error = 'begin denied';

            public function ping(): bool { return true; }
            public function begin_transaction(): bool { return false; }
        };
        $this->setPrivateProperty('conn', $conn);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Begin transaction failed');

        $this->db->beginTransaction();
    }

    private function workingTransactionConnection(): object
    {
        return new class {
            public string $error = '';
            public int $beginCalls = 0;
            public int $commitCalls = 0;
            public int $rollbackCalls = 0;

            public function ping(): bool { return true; }
            public function begin_transaction(): bool { $this->beginCalls++; return true; }
            public function commit(): bool { $this->commitCalls++; return true; }
            public function rollback(): bool { $this->rollbackCalls++; return true; }
        };
    }

    public function testStrictReadReturnsRowsAndClosesStatement(): void
    {
        $result = new class {
            public function fetch_assoc(): array { return ['username' => 'active']; }
            public function fetch_all(int $mode): array { return [['username' => 'active']]; }
        };
        $stmt = new class($result) {
            private $result;
            public bool $closed = false;
            public function __construct($result) { $this->result = $result; }
            public function bind_param(string $types, &...$params): bool { return true; }
            public function execute(): bool { return true; }
            public function get_result() { return $this->result; }
            public function close(): void { $this->closed = true; }
        };
        $conn = new class($stmt) {
            private $stmt;
            public string $error = '';
            public function __construct($stmt) { $this->stmt = $stmt; }
            public function ping(): bool { return true; }
            public function prepare(string $sql) { return $this->stmt; }
        };
        $this->setPrivateProperty('conn', $conn);

        self::assertSame(
            ['username' => 'active'],
            $this->db->getRowStrict('SELECT username FROM wx_users WHERE openid = ?', ['oStrict'])
        );
        self::assertTrue($stmt->closed);
    }

    public function testStrictReadThrowsInsteadOfCollapsingExecuteFailureToEmpty(): void
    {
        $stmt = new class {
            public bool $closed = false;
            public string $error = 'Lock wait timeout exceeded';
            public function bind_param(string $types, &...$params): bool { return true; }
            public function execute(): bool { return false; }
            public function close(): void { $this->closed = true; }
        };
        $conn = new class($stmt) {
            private $stmt;
            public string $error = '';
            public function __construct($stmt) { $this->stmt = $stmt; }
            public function ping(): bool { return true; }
            public function prepare(string $sql) { return $this->stmt; }
        };
        $this->setPrivateProperty('conn', $conn);

        try {
            $this->db->getAllStrict('SELECT id FROM wx_users WHERE openid = ?', ['oStrict']);
            self::fail('strict read must throw when execute fails');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('Strict read execute failed', $e->getMessage());
        }
        self::assertTrue($stmt->closed);
    }

    // ------------------------ 读 SQL 白名单加固（mutation coverage） ------------------------

    private function invokeValidateReadSql(string $sql): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'validateReadSql'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke($this->db, $sql);
    }

    public function testReadSqlDoesNotStopValidationAtInformationSchemaTable(): void
    {
        // information_schema 豁免是“跳过该表继续校验”，不是终止循环：
        // 列表中排在 information_schema 之后的非 wx_* 表仍必须被拒。
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed: weixunchong_ecms_xunchong');

        $this->invokeValidateReadSql('SELECT * FROM information_schema.TABLES, weixunchong_ecms_xunchong');
    }

    /** @dataProvider wxMetadataReadProvider */
    public function testWxMetadataReadsAreAllowed(string $sql): void
    {
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql($sql);
    }

    public static function wxMetadataReadProvider(): array
    {
        return [
            'DESCRIBE wx table' => ['DESCRIBE wx_users'],
            'DESC wx table' => ['DESC wx_voucher'],
            'TABLE wx table' => ['TABLE wx_users'],
            'SHOW CREATE TABLE wx' => ['SHOW CREATE TABLE wx_users'],
            'SHOW COLUMNS FROM wx' => ['SHOW COLUMNS FROM wx_users'],
            'SHOW KEYS IN wx' => ['SHOW KEYS IN wx_voucher'],
        ];
    }

    /** @dataProvider foreignMetadataReadProvider */
    public function testForeignMetadataReadsAreRejected(string $sql): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $this->invokeValidateReadSql($sql);
    }

    public static function foreignMetadataReadProvider(): array
    {
        return [
            'SHOW INDEX IN foreign' => ['SHOW INDEX IN weixunchong_ecms_xunchong'],
            'SHOW COLUMNS IN foreign' => ['SHOW COLUMNS IN weixunchong_ecms_xunchong'],
            'SHOW FIELDS FROM foreign' => ['SHOW FIELDS FROM weixunchong_ecms_xunchong'],
        ];
    }

    public function testExplainAnalyzeThenFormatOptionIsAllowed(): void
    {
        // ANALYZE 与 FORMAT=xxx 顺序任意时，EXPLAIN 前缀剥离必须循环到不动点，
        // 单趟剥离会把残留的 FORMAT=JSON 误当成表名。
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql('EXPLAIN ANALYZE FORMAT=JSON SELECT id FROM wx_users');
    }

    /** @dataProvider explainForConnectionProvider */
    public function testExplainForConnectionIsRejectedWithDedicatedMessage(string $sql): void
    {
        // FOR CONNECTION 必须走专属拒绝（而非降级成“FOR 是非法表”），
        // 否则大小写变体或计数比较弱化后会静默落到错误分支。
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read statement not allowed: EXPLAIN FOR CONNECTION');

        $this->invokeValidateReadSql($sql);
    }

    public static function explainForConnectionProvider(): array
    {
        return [
            'uppercase' => ['EXPLAIN FOR CONNECTION 5'],
            'lowercase' => ['explain for connection 5'],
        ];
    }

    public function testExplainAllowsBacktickIdentifierNamedForConnection(): void
    {
        // 反引号标识符 `FOR CONNECTION` 只是列名，不得被 EXPLAIN FOR CONNECTION 拦截误伤。
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql('EXPLAIN SELECT `FOR CONNECTION` FROM wx_users');
    }

    // EXPLAIN 目标为 DML 时仍须提取目标表校验；body 内出现 SELECT 子句不能当成“纯 SELECT”放行。
    public function testExplainUpdateWithSelectSubqueryOnForeignTableIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed: weixunchong_ecms_xunchong');

        $this->invokeValidateReadSql('EXPLAIN UPDATE weixunchong_ecms_xunchong SET c = (SELECT 1)');
    }

    public function testExplainLowercaseSelectIsAllowed(): void
    {
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql('explain select id FROM wx_users');
    }

    public function testExplainInsertIntoForeignTableIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed: weixunchong_ecms_xunchong');

        $this->invokeValidateReadSql('EXPLAIN INSERT INTO weixunchong_ecms_xunchong (id) VALUES (1)');
    }

    public function testSlashStarSlashOpensCommentUntilNextTerminator(): void
    {
        // '/*/' 中第三个字符 '/' 不构成结束符：注释延续到下一个 '*/'。
        // 若结束符搜索起点提前一位会把 '/*/' 误判为完整注释，导致尾随表名泄露进校验。
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql('SELECT * FROM wx_users /*/ , weixunchong_ecms_xunchong */ tail');
    }

    /** @dataProvider executableCommentSmugglingProvider */
    public function testExecutableCommentCannotSmuggleForeignTable(string $sql): void
    {
        // /*!...*/ 可执行注释体按 SQL 处理；version 前缀剥离与空白填充不得把
        // 关键字与表名粘连成不可识别 token。
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $this->invokeValidateReadSql($sql);
    }

    public static function executableCommentSmugglingProvider(): array
    {
        return [
            'version digits glued to FROM' => ['SELECT * FROM wx_users /*!12345FROM weixunchong_ecms_xunchong*/'],
            'bare FROM inside comment' => ['SELECT * FROM wx_users /*!FROM weixunchong_ecms_xunchong*/'],
            'comment glued between FROM and table' => ['SELECT * FROM/*!x*/weixunchong_ecms_xunchong'],
        ];
    }

    public function testLineCommentAtEndOfStatementIsAllowed(): void
    {
        // 行注释到 EOF 不应越界读取（变体会触发 Uninitialized string offset）。
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql('SELECT * FROM wx_users -- tail');
    }

    /** @dataProvider allowedParenthesizedReadsProvider */
    public function testParenthesizedReadFormsOnWxTablesAreAllowed(string $sql): void
    {
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql($sql);
    }

    public static function allowedParenthesizedReadsProvider(): array
    {
        return [
            'parenthesized wx table list' => ['SELECT * FROM (wx_users, wx_voucher) t'],
            'subquery with leading space' => ['SELECT * FROM ( SELECT id FROM wx_users ) t, wx_voucher'],
            'lowercase subquery' => ['SELECT * FROM (select id from wx_users) t, wx_voucher'],
            'identifier glued to backtick alias' => ['SELECT * FROM wx_users`x`, wx_voucher'],
            'unterminated backtick at eof' => ['SELECT * FROM `wx_users'],
            'backtick quoted table' => ['SELECT * FROM `wx_users`'],
            'wx table with trailing alias' => ['SELECT * FROM `wx_users` alias123'],
        ];
    }

    /** @dataProvider foreignCommaJoinAfterGroupProvider */
    public function testCommaJoinedForeignTableAfterGroupsIsRejected(string $sql): void
    {
        // comma join 切分在括号/引号边界弱化后不得漏掉后续表。
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $this->invokeValidateReadSql($sql);
    }

    public static function foreignCommaJoinAfterGroupProvider(): array
    {
        return [
            'subquery then foreign' => ['SELECT * FROM (SELECT 1) s, weixunchong_ecms_xunchong'],
            'paren list with inner subquery then foreign' => ['SELECT * FROM (wx_users, (SELECT 1) s, weixunchong_ecms_xunchong) t'],
            'paren list then foreign' => ['SELECT * FROM (wx_users), weixunchong_ecms_xunchong'],
            'nested parens then foreign' => ['SELECT * FROM wx_users,(wx_voucher,(wx_drafts)),weixunchong_ecms_xunchong'],
            'unbalanced close paren then foreign' => ['SELECT * FROM wx_users)x , weixunchong_ecms_xunchong'],
            'empty backtick identifier then foreign' => ['SELECT * FROM ``, weixunchong_ecms_xunchong`'],
        ];
    }

    public function testCommaJoinedForeignTableInsideNestedParensIsRejected(): void
    {
        // 嵌套括号组的顶层逗号切分依赖 '(' 深度 +1 / ')' 深度 -1 配对；
        // 弱化任一侧会把括号内表名漏出校验，造成非 wx_* 表白名单绕过。
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $this->invokeValidateReadSql(
            'SELECT * FROM wx_users, (weixunchong_ecms_xunchong, (wx_users), wx_voucher) t'
        );
    }

    public function testEscapedBacktickInsideIdentifierDoesNotExposeFollowingComment(): void
    {
        // `` 是标识符内的转义反引号；识别失败后注释会泄露为普通 SQL，
        // 注释里的 FROM 关键字会误伤后续合法表名（本例把无辜表名误判进校验）。
        $this->expectNotToPerformAssertions();
        $this->invokeValidateReadSql('SELECT * FROM wx_users `a``b` /* FROM weixunchong_ecms_xunchong */');
    }

    public function testSchemaAdjacentToInformationSchemaIsRejected(): void
    {
        // normalizeTableToken 对 information_schema 用 strcasecmp === 0 特判；
        // 弱化为 === -1 时，字母序恰差 1 的 schema（如 'h'）会被改写成
        // information_schema.* 绕过白名单。
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Read table not allowed');

        $this->invokeValidateReadSql('SELECT * FROM h.wx_users');
    }

    public function testUnterminatedBlockCommentDoesNotLoopForever(): void
    {
        // '/*' 未闭合时 stripSqlComments 必须终止（变体曾死循环耗尽内存）。
        // 子进程 + 低 memory_limit：变体下进程崩溃而非返回 OK。
        $root = APP_ROOT;
        $code = 'class Logger { public static function channel($n) { return new class { public function __call($m, $a) {} }; } }'
            . ' require ' . var_export($root . '/core/Database.php', true) . ';'
            . ' $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();'
            . ' $m = new ReflectionMethod(Database::class, ' . var_export('validateReadSql', true) . ');'
            . ' $m->setAccessible(true);'
            . ' try { $m->invoke($db, ' . var_export('SELECT * FROM wx_users /*/ , weixunchong_ecms_xunchong', true) . ');'
            . ' $m->invoke($db, ' . var_export('SELECT id FROM wx_users /* trailing', true) . '); echo "DONE-OK"; }'
            . ' catch (Throwable $e) { echo "EX:" . $e->getMessage(); }';

        $lines = [];
        $exit = 0;
        exec(
            escapeshellarg(wxc_test_php_cli()) . ' -d memory_limit=32M -r ' . escapeshellarg($code) . ' 2>&1',
            $lines,
            $exit
        );

        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertStringContainsString('DONE-OK', implode("\n", $lines));
    }

    public function testConnectFailureIsNotReportedAsInitializationFailure(): void
    {
        // mysqli_init() 成功而 real_connect() 失败时必须报连接失败；
        // 若初始化判断被反转，成功路径会提前抛 “initialization failed”。
        $this->setPrivateProperty('config', [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => 1,
            'DB_USERNAME' => 'wxc_no_such_user',
            'DB_PASSWORD' => 'x',
            'DB_NAME' => 'wxc_no_such_db',
            'DB_CONNECT_TIMEOUT' => 1,
        ]);

        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'connect'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        try {
            $method->invoke($this->db);
            self::fail('connect() must fail against an unreachable database');
        } catch (Throwable $e) {
            self::assertStringNotContainsString('initialization failed', $e->getMessage());
        }
    }

    public function testStrictReadPrepareFailureThrowsRuntimeException(): void
    {
        $stmt = new class {
            public function close(): void {}
        };
        $conn = new class {
            public string $error = 'prepare denied';
            public function ping(): bool { return true; }
            public function prepare(string $sql) { return false; }
        };
        $this->setPrivateProperty('conn', $conn);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Strict read prepare failed');

        $this->db->getRowStrict('SELECT id FROM wx_users WHERE openid = ?', ['oStrict']);
    }

    public function testStrictReadExecuteFailureIncludesMysqliError(): void
    {
        $stmt = new class {
            public string $error = 'Lock wait timeout exceeded';
            public function bind_param(string $types, &...$params): bool { return true; }
            public function execute(): bool { return false; }
            public function close(): void {}
        };
        $conn = new class($stmt) {
            private $stmt;
            public string $error = '';
            public function __construct($stmt) { $this->stmt = $stmt; }
            public function ping(): bool { return true; }
            public function prepare(string $sql) { return $this->stmt; }
        };
        $this->setPrivateProperty('conn', $conn);

        try {
            $this->db->getAllStrict('SELECT id FROM wx_users WHERE openid = ?', ['oStrict']);
            self::fail('strict read must throw when execute fails');
        } catch (RuntimeException $e) {
            self::assertSame('Strict read execute failed: Lock wait timeout exceeded', $e->getMessage());
        }
    }

    public function testInvalidTableNameMessageContainsTableNameAtEnd(): void
    {
        try {
            $this->invokeValidateTable('weixunchong_ecms_xunchong');
            self::fail('expected rejection');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Table name not allowed: weixunchong_ecms_xunchong', $e->getMessage());
        }
    }

    public function testInvalidColumnMessageContainsColumnNameAtEnd(): void
    {
        try {
            $this->invokeValidateColumns(['id;x']);
            self::fail('expected rejection');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid column name: id;x', $e->getMessage());
        }
    }

    public function testNonScalarParamMessageContainsTypeAtEnd(): void
    {
        try {
            $this->invokeGetParamTypes([[1, 2]]);
            self::fail('expected rejection');
        } catch (InvalidArgumentException $e) {
            self::assertSame('SQL parameter must be scalar or null, got array', $e->getMessage());
        }
    }

    public function testBeginTransactionFailureMessageEndsWithMysqliError(): void
    {
        $conn = new class {
            public string $error = 'begin denied';
            public function ping(): bool { return true; }
            public function begin_transaction(): bool { return false; }
        };
        $this->setPrivateProperty('conn', $conn);

        try {
            $this->db->beginTransaction();
            self::fail('expected failure');
        } catch (RuntimeException $e) {
            self::assertSame('Begin transaction failed: begin denied', $e->getMessage());
        }
    }

    public function testIsReadSqlAcceptsReadFormsAndRejectsWrites(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'isReadSql'));
        self::assertTrue($method->invoke($this->db, "  SELECT 1 FROM wx_users"));
        self::assertTrue($method->invoke($this->db, "WITH cte AS (SELECT 1 AS n) SELECT n FROM cte"));
        self::assertTrue($method->invoke($this->db, "EXPLAIN SELECT 1"));
        self::assertFalse($method->invoke($this->db, 'UPDATE wx_users SET username = ?'));
        self::assertFalse($method->invoke($this->db, 'INSERT INTO wx_users (openid) VALUES (?)'));
    }

    public function testNormalizeTableTokenKeepsTwoPartSchema(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'normalizeTableToken'));
        self::assertSame('otherdb.wx_users', $method->invoke($this->db, 'otherdb.wx_users'));
        self::assertSame('information_schema.TABLES', $method->invoke($this->db, 'information_schema.TABLES'));
        self::assertSame('wx_users', $method->invoke($this->db, 'wx_users'));
    }

    public function testLoadConfigRejectsEmptyEnvConfig(): void
    {
        $previous = EnvConfig::all();
        EnvConfig::setForTesting([]);
        $method = wxc_test_accessible(new ReflectionMethod(Database::class, 'loadConfig'));
        try {
            $method->invoke($this->db);
            self::fail('empty config must throw');
        } catch (Exception $e) {
            self::assertSame('Configuration file not found', $e->getMessage());
        } finally {
            if (is_array($previous) && $previous !== []) {
                EnvConfig::setForTesting($previous);
            } else {
                EnvConfig::resetForTesting();
            }
        }
    }

    public function testGetInstanceReturnsSameObject(): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'));
        $previous = $property->getValue();
        $property->setValue(null, null);
        try {
            try {
                $first = Database::getInstance();
            } catch (\Throwable $e) {
                self::markTestSkipped('unit 套件不依赖真实 DB：连接不可达（' . $e->getMessage() . '）');
            }
            $second = Database::getInstance();
            self::assertInstanceOf(Database::class, $first);
            self::assertSame($first, $second);
        } finally {
            $property->setValue(null, $previous);
        }
    }

    public function testEnsureConnectedLogsThreeCliReconnectAttempts(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc-db-reconnect-' . bin2hex(random_bytes(3));
        mkdir($logDir, 0755, true);
        Logger::setLogDir($logDir);
        $this->setPrivateProperty('conn', null);
        $this->setPrivateProperty('transactionActive', false);
        $this->setPrivateProperty('config', [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => 1,
            'DB_USERNAME' => 'wxc_no_such_user',
            'DB_PASSWORD' => 'x',
            'DB_NAME' => 'wxc_no_such_db',
            'DB_CONNECT_TIMEOUT' => 1,
        ]);
        try {
            $this->db->ensureConnected();
            self::fail('reconnect must fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Database reconnect failed:', $e->getMessage());
            $log = is_file($logDir . '/default.log') ? (string) file_get_contents($logDir . '/default.log') : '';
            self::assertSame(3, preg_match_all('/尝试重连/', $log));
        } finally {
            Logger::reset();
            foreach ((glob($logDir . '/*') ?: []) as $file) {
                @unlink($file);
            }
            @rmdir($logDir);
        }
    }

    public function testDeleteExpiredActiveDraftsClampsTtlDays(): void
    {
        $probe = new class extends Database {
            /** @var array<int,mixed> */
            public array $ttls = [];
            public function __construct()
            {
            }
            public function delete(string $table, string $where, array $params = [])
            {
                $this->ttls[] = $params[0] ?? null;
                return 0;
            }
        };
        $probe->deleteExpiredActiveDrafts(0);
        $probe->deleteExpiredActiveDrafts(9000);
        self::assertSame([1, 3650], $probe->ttls);
    }

    public function testDeleteTerminalPendingVouchersSkipsBlankCutoff(): void
    {
        $probe = new class extends Database {
            public int $deletes = 0;
            public function __construct()
            {
            }
            public function delete(string $table, string $where, array $params = [])
            {
                $this->deletes++;
                return 0;
            }
        };
        self::assertSame(0, $probe->deleteTerminalPendingVouchersBefore(''));
        self::assertSame(0, $probe->deletes);
        $probe->deleteTerminalPendingVouchersBefore('2020-01-01 00:00:00');
        self::assertSame(1, $probe->deletes);
    }
}

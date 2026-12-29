<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 迁移表边界契约（DB Boundary 兜底守卫）。
 *
 * 覆盖盲区：同一 MySQL 主机/vhost 同时托管站点根与 /app/，本仓库只允许写 wx_* 表；
 * 严禁触碰 weixunchong_* / chatgpt_* / wxc_* 等共存应用的表。运行时 Database::validateReadSql
 * 只拦「读」，而 database/migrations/*.sql 由 run_migration 直跑裸 DDL/DML，绕过该守卫——
 * 一条误 ALTER/DROP/UPDATE 外部表的迁移会破坏同主机其它应用且无任何测试能拦。
 * MigrationIndexContractTest 只逐个校具体迁移内容/顺序，没有「全量迁移仅碰 wx_*」的兜底。
 *
 * 本契约扫描每个迁移文件的写目标（CREATE/ALTER/DROP TABLE、INSERT/REPLACE INTO、UPDATE、
 * DELETE FROM、TRUNCATE、RENAME TABLE、CREATE INDEX ... ON），钉死目标表必须 wx_* 前缀；
 * 并负向禁止任何 weixunchong_ / chatgpt_ / wxc_ 表引用。information_schema 元数据查询与
 * CREATE VIEW(v_*) 不属表写目标，天然不在此正向检查内。
 */
final class MigrationTableBoundaryContractTest extends TestCase
{
    private const FORBIDDEN_PREFIXES = ['weixunchong_', 'chatgpt_', 'wxc_'];

    /** @return array<string,array{0:string}> */
    public static function migrationFileProvider(): array
    {
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $cases = [];
        foreach (glob($dir . '/*.sql') ?: [] as $path) {
            $cases[basename($path)] = [$path];
        }
        return $cases;
    }

    /**
     * @dataProvider migrationFileProvider
     */
    public function testMigrationWriteTargetsAreWxTablesOnly(string $path): void
    {
        $sql = self::stripSqlComments((string) file_get_contents($path));
        $rel = 'database/migrations/' . basename($path);

        // 负向：绝不出现共存应用表前缀
        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            self::assertDoesNotMatchRegularExpression(
                '/`?' . preg_quote($prefix, '/') . '[A-Za-z0-9_]+/i',
                $sql,
                $rel . ' 触碰了禁止的共存应用表前缀 ' . $prefix . '（DB Boundary：仅可写 wx_*）'
            );
        }

        // 正向：所有写目标表必须 wx_* 前缀
        foreach (self::extractWriteTargets($sql) as $table) {
            self::assertMatchesRegularExpression(
                '/^wx_[A-Za-z0-9_]+$/',
                $table,
                $rel . ' 的写目标表「' . $table . '」不是 wx_* 表（迁移只能改本仓库自有 wx_* 表）'
            );
        }
    }

    public function testAtLeastOneMigrationScannedAndSelfCheckCatchesForeignTable(): void
    {
        // 保证 provider 真的扫到了迁移（防 glob 失灵导致空跑假绿）
        self::assertNotEmpty(self::migrationFileProvider(), '必须扫到至少一个迁移文件');

        // 自检：提取器能从各类写语句里认出非 wx_ 外部表
        $bad = "ALTER TABLE `weixunchong_users` ADD COLUMN x INT;\n"
            . "UPDATE chatgpt_sessions SET a=1;\n"
            . "CREATE INDEX idx_x ON users (id);\n"
            . "INSERT INTO mysql.user (u) VALUES ('x');";
        $targets = self::extractWriteTargets(self::stripSqlComments($bad));
        foreach (['weixunchong_users', 'chatgpt_sessions', 'users', 'mysql.user'] as $expected) {
            self::assertContains($expected, $targets, "提取器须认出写目标 {$expected}");
        }
        // 且一个正常 wx_ 迁移片段不产生外部表
        $good = "ALTER TABLE `wx_voucher` ADD COLUMN y INT;\nCREATE INDEX idx_y ON `wx_voucher` (y);";
        foreach (self::extractWriteTargets(self::stripSqlComments($good)) as $t) {
            self::assertMatchesRegularExpression('/^wx_/', $t, "正常迁移不应产生非 wx_ 写目标：{$t}");
        }
    }

    /**
     * 提取写目标表名（已去注释的 SQL）。返回归一化（去反引号、小写）表名列表。
     * @return string[]
     */
    private static function extractWriteTargets(string $sql): array
    {
        $tables = [];

        $writeVerb = '/\b(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?'
            . '|ALTER\s+TABLE'
            . '|DROP\s+TABLE(?:\s+IF\s+EXISTS)?'
            . '|INSERT\s+(?:IGNORE\s+)?INTO'
            . '|REPLACE\s+INTO'
            . '|DELETE\s+FROM'
            . '|TRUNCATE(?:\s+TABLE)?'
            . '|RENAME\s+TABLE)\s+(`?[A-Za-z0-9_.]+`?)/i';
        if (preg_match_all($writeVerb, $sql, $m)) {
            foreach ($m[1] as $tok) {
                $tables[] = self::normalizeTable($tok);
            }
        }

        // UPDATE 单列处理：要求 UPDATE <表> SET，避开列定义里的 ON UPDATE CURRENT_TIMESTAMP 误命中
        if (preg_match_all('/\bUPDATE\s+(`?[A-Za-z0-9_.]+`?)\s+SET\b/i', $sql, $mu)) {
            foreach ($mu[1] as $tok) {
                $tables[] = self::normalizeTable($tok);
            }
        }

        // CREATE [UNIQUE] INDEX <name> ON <table> —— ON 单独出现有歧义(JOIN...ON)，故仅在 CREATE INDEX 语境提取
        if (preg_match_all('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+`?[A-Za-z0-9_]+`?\s+ON\s+(`?[A-Za-z0-9_.]+`?)/i', $sql, $mi)) {
            foreach ($mi[1] as $tok) {
                $tables[] = self::normalizeTable($tok);
            }
        }

        return array_values(array_unique(array_filter($tables, static function (string $t): bool {
            return $t !== '';
        })));
    }

    private static function normalizeTable(string $token): string
    {
        $token = strtolower(trim($token));
        $token = str_replace('`', '', $token);
        return $token;
    }

    private static function stripSqlComments(string $sql): string
    {
        $sql = (string) preg_replace('/--[^\n]*(\n|$)/', ' ', $sql);
        $sql = (string) preg_replace('#/\*.*?\*/#s', ' ', $sql);
        return $sql;
    }
}

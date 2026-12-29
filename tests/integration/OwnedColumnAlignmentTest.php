<?php
declare(strict_types=1);
require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/database/MigrationSqlParser.php';

final class OwnedColumnAlignmentTest extends IntegrationTestCase
{
    public function testGuardRejectsUnsafeValuesBeforeDdlAndValidRerunsPreserveFacts(): void
    {
        $previousReportMode = (new mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $connection = new mysqli(
            (string) EnvConfig::get('DB_HOST'), (string) (EnvConfig::get('DB_USERNAME') ?? EnvConfig::get('DB_USER') ?? 'root'),
            (string) (EnvConfig::get('DB_PASSWORD') ?? EnvConfig::get('DB_PASS') ?? ''), (string) EnvConfig::get('DB_NAME'),
            (int) (EnvConfig::get('DB_PORT') ?: 3306)
        );
        $connection->set_charset('utf8mb4');
        $sql = file_get_contents(APP_ROOT . '/database/migrations/20261018_align_owned_column_contracts.sql');
        $statements = MigrationSqlParser::statements($sql);
        $key = str_repeat('x', 33);
        $order = '20261018000000a11e' . bin2hex(random_bytes(4));
        try {
            $connection->query('ALTER TABLE wx_order_status MODIFY order_number VARCHAR(255) NULL');
            $connection->query("ALTER TABLE wx_submitted_info MODIFY order_number VARCHAR(64) NOT NULL, MODIFY pay_plan VARCHAR(255) NOT NULL, MODIFY trade_state VARCHAR(255) DEFAULT NULL, MODIFY order_state VARCHAR(255) DEFAULT '进行中'");
            $connection->query('ALTER TABLE wx_users MODIFY openid VARCHAR(50) NOT NULL');
            $connection->query("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
            $connection->query("INSERT INTO wx_submitted_info (order_number, openid, pay_plan, trade_state, order_state) VALUES ('$order', 'alignment_test', '00138.00', 'SUCCESS', 'PENDINGPAY')");
            $connection->query("INSERT INTO wx_order_status (order_number) VALUES ('$key')");
            try {
                $this->apply($connection, $statements);
                self::fail('Incompatible existing values must block alignment');
            } catch (mysqli_sql_exception $error) {
                self::assertSame(1644, $error->getCode());
                self::assertStringContainsString('no DDL applied', $error->getMessage());
            }
            $column = $connection->query("SHOW COLUMNS FROM wx_order_status LIKE 'order_number'")->fetch_assoc();
            self::assertSame('varchar(255)', $column['Type']);
            self::assertSame('YES', $column['Null']);
            $connection->query("DELETE FROM wx_order_status WHERE order_number = '$key'");
            $before = $connection->query('SELECT COUNT(*) n, CAST(COALESCE(SUM(CAST(pay_plan AS DECIMAL(10,2))), 0) AS DECIMAL(12,2)) total FROM wx_submitted_info')->fetch_assoc();
            $this->apply($connection, $statements);
            $this->apply($connection, $statements);
            $after = $connection->query('SELECT COUNT(*) n, CAST(COALESCE(SUM(CAST(pay_plan AS DECIMAL(10,2))), 0) AS DECIMAL(12,2)) total FROM wx_submitted_info')->fetch_assoc();
            self::assertSame($before, $after);
            $fact = $connection->query("SELECT order_number, trade_state, order_state, pay_plan FROM wx_submitted_info WHERE order_number = '$order'")->fetch_assoc();
            self::assertSame(['order_number'=>$order, 'trade_state'=>'SUCCESS', 'order_state'=>'PENDINGPAY', 'pay_plan'=>'138.00'], $fact);
            $column = $connection->query("SHOW COLUMNS FROM wx_order_status LIKE 'order_number'")->fetch_assoc();
            self::assertSame('varchar(32)', $column['Type']);
            self::assertSame('NO', $column['Null']);
            $column = $connection->query("SHOW COLUMNS FROM wx_submitted_info LIKE 'pay_plan'")->fetch_assoc();
            self::assertSame('decimal(10,2)', $column['Type']);
        } finally {
            $connection->query("DELETE FROM wx_submitted_info WHERE order_number = '$order'");
            $connection->query("DELETE FROM wx_order_status WHERE order_number = '$key'");
            $this->apply($connection, $statements);
            $connection->close();
            mysqli_report($previousReportMode);
        }
    }

    private function apply(mysqli $connection, array $statements): void
    {
        foreach ($statements as $statement) {
            $connection->query($statement);
            while ($connection->more_results() && $connection->next_result()) {
                $result = $connection->store_result();
                if ($result instanceof mysqli_result) { $result->free(); }
            }
        }
    }
}

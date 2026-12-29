<?php
declare(strict_types=1);

final class MysqliMigrationStore implements MigrationStore
{
    private mysqli $connection;

    public function __construct(mysqli $connection)
    {
        $this->connection = $connection;
    }

    public function ensureTracker(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS `wx_schema_migrations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `filename` VARCHAR(191) NOT NULL,
            `checksum` CHAR(64) NULL,
            `executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_filename` (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        if ($this->connection->query($sql) === false) {
            throw new RuntimeException('Unable to create migration table: ' . $this->connection->error);
        }
    }

    /** @return array<string,string|null> */
    public function applied(): array
    {
        $result = $this->connection->query('SELECT filename, checksum FROM `wx_schema_migrations`');
        if ($result === false) {
            throw new RuntimeException('Unable to read migration table: ' . $this->connection->error);
        }
        $applied = [];
        while ($row = $result->fetch_assoc()) {
            $applied[(string) $row['filename']] = $row['checksum'] === null ? null : (string) $row['checksum'];
        }
        $result->free();
        return $applied;
    }

    public function claim(string $filename): void
    {
        $statement = $this->connection->prepare('INSERT INTO `wx_schema_migrations` (`filename`, `checksum`) VALUES (?, ?)');
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare migration claim: ' . $this->connection->error);
        }
        $marker = self::IN_PROGRESS;
        $statement->bind_param('ss', $filename, $marker);
        if (!$statement->execute()) {
            $error = $statement->error;
            $statement->close();
            throw new RuntimeException('Unable to claim migration: ' . $error);
        }
        $statement->close();
    }

    public function finish(string $filename, string $checksum): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `wx_schema_migrations` SET `checksum` = ? WHERE `filename` = ? AND `checksum` = ?'
        );
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare migration completion: ' . $this->connection->error);
        }
        $marker = self::IN_PROGRESS;
        $statement->bind_param('sss', $checksum, $filename, $marker);
        if (!$statement->execute() || $statement->affected_rows !== 1) {
            $error = $statement->error;
            $statement->close();
            throw new RuntimeException('Unable to complete migration: ' . $error);
        }
        $statement->close();
    }

    public function execute(string $sql): void
    {
        try {
            $result = $this->connection->query($sql);
        } catch (mysqli_sql_exception $e) {
            $this->recoverDuplicateOrThrow($sql, (int) $e->getCode(), $e->getMessage(), $e);
            return;
        }

        if ($result === false) {
            $this->recoverDuplicateOrThrow($sql, (int) $this->connection->errno, (string) $this->connection->error);
            return;
        }
        if ($result instanceof mysqli_result) {
            $result->free();
        }
        $this->drainResults();
    }

    private function recoverDuplicateOrThrow(string $sql, int $errno, string $error, ?Throwable $previous = null): void
    {
        if (in_array($errno, [1050, 1060, 1061], true)) {
            $match = $this->duplicateMatchesSchema($sql, $errno);
            if ($match === true) {
                return;
            }
            if ($match === false) {
                throw new RuntimeException('Migration schema drift: ' . $error, $errno, $previous);
            }
        }
        throw new RuntimeException($error, $errno, $previous);
    }

    private function duplicateMatchesSchema(string $sql, int $errno): ?bool
    {
        if ($errno === 1050 && preg_match('/\bCREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?(wx_[a-z0-9_]+)`?/i', $sql, $match) === 1) {
            $table = strtolower($match[1]);
            if (!$this->tableExists($table)) {
                return false;
            }
            $declared = $this->declaredColumnNames($sql);
            if ($declared === []) {
                return null;
            }
            foreach ($declared as $column) {
                if (!$this->columnExists($table, $column)) {
                    return false;
                }
            }
            return true;
        }
        if ($errno === 1060 && preg_match('/\bALTER\s+TABLE\s+`?(wx_[a-z0-9_]+)`?\s+ADD\s+(?:COLUMN\s+)?`?([a-z0-9_]+)`?/i', $sql, $match) === 1) {
            return $this->columnExists(strtolower($match[1]), strtolower($match[2]));
        }
        if ($errno === 1061) {
            if (preg_match('/\bALTER\s+TABLE\s+`?(wx_[a-z0-9_]+)`?.*\bADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+`?([a-z0-9_]+)`?/is', $sql, $match) === 1) {
                return $this->indexExists(strtolower($match[1]), strtolower($match[2]));
            }
            if (preg_match('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+`?([a-z0-9_]+)`?\s+ON\s+`?(wx_[a-z0-9_]+)`?/i', $sql, $match) === 1) {
                return $this->indexExists(strtolower($match[2]), strtolower($match[1]));
            }
        }
        return null;
    }

    private function tableExists(string $table): bool
    {
        $escaped = $this->escapeLiteral($table);
        $result = $this->connection->query(
            "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$escaped}'"
        );
        return $this->hasRow($result);
    }

    private function columnExists(string $table, string $column): bool
    {
        $tableSql = $this->escapeLiteral($table);
        $columnSql = $this->escapeLiteral($column);
        $result = $this->connection->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tableSql}' AND COLUMN_NAME = '{$columnSql}'"
        );
        return $this->hasRow($result);
    }

    private function indexExists(string $table, string $index): bool
    {
        $tableSql = $this->escapeLiteral($table);
        $indexSql = $this->escapeLiteral($index);
        $result = $this->connection->query(
            "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tableSql}' AND INDEX_NAME = '{$indexSql}'"
        );
        return $this->hasRow($result);
    }

    /** @return string[] */
    private function declaredColumnNames(string $sql): array
    {
        // ponytail: type-token scan, not a full SQL parser. Upgrade if a CREATE TABLE duplicate skip misses a column type.
        if (preg_match_all('/`([a-z0-9_]+)`\s+(?:INT|BIGINT|TINYINT|SMALLINT|MEDIUMINT|VARCHAR|CHAR|TEXT|LONGTEXT|MEDIUMTEXT|DATETIME|TIMESTAMP|DATE|DECIMAL|FLOAT|DOUBLE|JSON|BLOB|ENUM|BOOLEAN|BOOL)/i', $sql, $matches) < 1) {
            return [];
        }
        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    private function hasRow($result): bool
    {
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('Unable to inspect schema: ' . $this->connection->error);
        }
        $row = $result->fetch_assoc();
        $result->free();
        return is_array($row);
    }

    private function escapeLiteral(string $value): string
    {
        return $this->connection->real_escape_string($value);
    }

    private function drainResults(): void
    {
        while ($this->connection->more_results()) {
            if (!$this->connection->next_result()) {
                throw new RuntimeException($this->connection->error, $this->connection->errno);
            }
            $result = $this->connection->store_result();
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        }
    }
}

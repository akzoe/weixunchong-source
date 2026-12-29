<?php
declare(strict_types=1);

/**
 * Migration-only MySQL connection. This implementation detail is loaded only
 * by MigrationRunner and is never exposed by the CLI adapters.
 */
final class MigrationConnection
{
    private const LOCK_TIMEOUT_SECONDS = 30;
    private const LOCK_NAME_SQL = "CONCAT('wxc:migrate:', LEFT(SHA2(DATABASE(), 256), 48))";

    public static function open(): mysqli
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Migration connection is CLI only');
        }

        $config = EnvConfig::all();
        if (empty($config)) {
            throw new RuntimeException('Database configuration is unavailable');
        }

        $connection = mysqli_init();
        if (!$connection) {
            throw new RuntimeException('Migration database initialization failed');
        }

        try {
            if (!$connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, self::connectTimeout($config))) {
                throw new RuntimeException('Migration database timeout configuration failed');
            }
            if (!$connection->real_connect(
                (string) ($config['DB_HOST'] ?? 'localhost'),
                (string) ($config['DB_USERNAME'] ?? $config['DB_USER'] ?? 'root'),
                (string) ($config['DB_PASSWORD'] ?? $config['DB_PASS'] ?? ''),
                (string) ($config['DB_NAME'] ?? ''),
                (int) ($config['DB_PORT'] ?? ini_get('mysqli.default_port') ?: 3306)
            )) {
                throw new RuntimeException('Migration database connection failed');
            }
            if (!$connection->set_charset((string) ($config['DB_CHARSET'] ?? 'utf8mb4'))) {
                throw new RuntimeException('Migration database charset configuration failed');
            }

            return $connection;
        } catch (Throwable $error) {
            $connection->close();
            throw $error;
        }
    }

    public static function acquireLock(mysqli $connection): void
    {
        $sql = 'SELECT GET_LOCK(' . self::LOCK_NAME_SQL . ', ' . self::LOCK_TIMEOUT_SECONDS . ') AS acquired';
        $result = $connection->query($sql);
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('Unable to acquire migration lock: ' . $connection->error);
        }

        $row = $result->fetch_assoc();
        $result->free();
        if (!is_array($row) || (int) ($row['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('Migration lock is held by another executor');
        }
    }

    public static function releaseLock(mysqli $connection): void
    {
        $result = $connection->query('SELECT RELEASE_LOCK(' . self::LOCK_NAME_SQL . ') AS released');
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('Unable to release migration lock: ' . $connection->error);
        }

        $row = $result->fetch_assoc();
        $result->free();
        if (!is_array($row) || (int) ($row['released'] ?? 0) !== 1) {
            throw new RuntimeException('Migration lock release was not confirmed');
        }
    }

    private static function connectTimeout(array $config): int
    {
        return max(1, min(30, (int) ($config['DB_CONNECT_TIMEOUT'] ?? 2)));
    }
}

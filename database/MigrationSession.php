<?php
declare(strict_types=1);

/**
 * Owns one migration connection, advisory lock, and cleanup lifecycle.
 * The operation error always remains the primary error.
 */
final class MigrationSession
{
    /** @var callable():mysqli */
    private $open;
    /** @var callable(mysqli):void */
    private $acquire;
    /** @var callable(mysqli):void */
    private $release;
    /** @var callable(mysqli):void */
    private $close;

    public function __construct(
        ?callable $open = null,
        ?callable $acquire = null,
        ?callable $release = null,
        ?callable $close = null
    ) {
        $this->open = $open ?? static function (): mysqli {
            return MigrationConnection::open();
        };
        $this->acquire = $acquire ?? static function (mysqli $connection): void {
            MigrationConnection::acquireLock($connection);
        };
        $this->release = $release ?? static function (mysqli $connection): void {
            MigrationConnection::releaseLock($connection);
        };
        $this->close = $close ?? static function (mysqli $connection): void {
            $connection->close();
        };
    }

    /**
     * @template T
     * @param callable(mysqli):T $operation
     * @return T
     */
    public function run(callable $operation)
    {
        $connection = null;
        $lockAcquired = false;
        $primary = null;
        $cleanup = null;
        $result = null;

        try {
            $connection = ($this->open)();
            ($this->acquire)($connection);
            $lockAcquired = true;
            $result = $operation($connection);
        } catch (Throwable $error) {
            $primary = $error;
        }

        if ($connection instanceof mysqli && $lockAcquired) {
            try {
                ($this->release)($connection);
            } catch (Throwable $error) {
                $cleanup = $error;
            }
        }
        if ($connection instanceof mysqli) {
            try {
                ($this->close)($connection);
            } catch (Throwable $error) {
                if ($cleanup === null) {
                    $cleanup = $error;
                }
            }
        }

        if ($primary instanceof Throwable) {
            throw $primary;
        }
        if ($cleanup instanceof Throwable) {
            throw $cleanup;
        }

        return $result;
    }
}

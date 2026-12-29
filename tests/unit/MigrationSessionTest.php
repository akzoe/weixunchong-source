<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/database/MigrationConnection.php';
require_once dirname(__DIR__, 2) . '/database/MigrationSession.php';

final class MigrationSessionTest extends TestCase
{
    public function testSuccessfulOperationReleasesThenCloses(): void
    {
        $events = [];
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        $session = $this->session($connection, $events);

        self::assertSame('complete', $session->run(static function () use (&$events): string {
            $events[] = 'work';
            return 'complete';
        }));
        self::assertSame(['open', 'acquire', 'work', 'release', 'close'], $events);
    }

    public function testOperationFailureRemainsPrimaryWhenCleanupFails(): void
    {
        $events = [];
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        $session = $this->session($connection, $events, static function () use (&$events): void {
            $events[] = 'release';
            throw new RuntimeException('release failed');
        });

        try {
            $session->run(static function () use (&$events): void {
                $events[] = 'work';
                throw new RuntimeException('migration failed');
            });
            self::fail('Expected the migration failure');
        } catch (RuntimeException $error) {
            self::assertSame('migration failed', $error->getMessage());
        }
        self::assertSame(['open', 'acquire', 'work', 'release', 'close'], $events);
    }

    public function testAcquireFailureClosesWithoutReleasing(): void
    {
        $events = [];
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        $session = new MigrationSession(
            static function () use ($connection, &$events): mysqli { $events[] = 'open'; return $connection; },
            static function () use (&$events): void { $events[] = 'acquire'; throw new RuntimeException('lock held'); },
            static function () use (&$events): void { $events[] = 'release'; },
            static function () use (&$events): void { $events[] = 'close'; }
        );

        $this->expectExceptionMessage('lock held');
        try {
            $session->run(static function (): void {});
        } finally {
            self::assertSame(['open', 'acquire', 'close'], $events);
        }
    }

    /** @param array<int,string> $events */
    private function session(mysqli $connection, array &$events, ?callable $release = null): MigrationSession
    {
        return new MigrationSession(
            static function () use ($connection, &$events): mysqli { $events[] = 'open'; return $connection; },
            static function () use (&$events): void { $events[] = 'acquire'; },
            $release ?? static function () use (&$events): void { $events[] = 'release'; },
            static function () use (&$events): void { $events[] = 'close'; }
        );
    }
}

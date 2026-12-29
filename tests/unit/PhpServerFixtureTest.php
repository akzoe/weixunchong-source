<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

final class PhpServerFixtureTest extends TestCase
{
    public function testWaitIncludesStderrTailWhenPingTokenMissing(): void
    {
        $err = sys_get_temp_dir() . '/php-s-ping-err-' . bin2hex(random_bytes(3));
        file_put_contents($err, "boom-stderr-line\n");
        $msg = PhpServerFixture::wait('http://127.0.0.1:1/?__ping', 'nope', $err, 0.05);
        self::assertNotSame('', $msg);
        self::assertStringContainsString('stderr tail', $msg);
        self::assertStringContainsString('boom-stderr-line', $msg);
        @unlink($err);
    }
}

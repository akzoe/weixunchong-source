<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/HttpErrorRecovery/ServerErrorRecovery.php';

final class ServerErrorRecoveryTest extends TestCase
{
    public function testMethodMatchingIsCaseInsensitive(): void
    {
        foreach (['get', 'Get', 'GET', 'head', 'Head', 'HEAD'] as $method) {
            $recovery = ServerErrorRecovery::forRequest($method, '/app/orders');
            self::assertTrue($recovery['retry'], "method {$method} must be treated as safe retry");
            self::assertSame('/app/orders', $recovery['url']);
            self::assertSame('再试一次', $recovery['label']);
        }
    }

    public function testLowercasePostStillUsesNoRetryRecovery(): void
    {
        $recovery = ServerErrorRecovery::forRequest('post', '/app/voucher');
        self::assertArrayHasKey('retry', $recovery);
        self::assertFalse($recovery['retry']);
        self::assertSame('/app/orders?status=pending_use', $recovery['url']);
    }

    public function testRequestUriOutsideAppRootFallsBackToAppHome(): void
    {
        foreach (['/en/app/orders', '//evil.example/app/x', 'https://evil.example/app/x', '/application'] as $uri) {
            $recovery = ServerErrorRecovery::forRequest('GET', $uri);
            self::assertTrue($recovery['retry']);
            self::assertSame('/app/', $recovery['url'], "uri {$uri} must not be echoed back");
        }

        $recovery = ServerErrorRecovery::forRequest('GET', '/app/orders?status=todo');
        self::assertSame('/app/orders?status=todo', $recovery['url']);
    }

    public function testPostRecoveryAlwaysDeclaresRetryFalse(): void
    {
        foreach (['/app/user/logout', '/app/payment/checkout', '/app/order/sync', '/app/aftersales/submit', '/app/voucher', '/app/login', '/app/api/unknown-write'] as $uri) {
            $recovery = ServerErrorRecovery::forRequest('POST', $uri);
            self::assertArrayHasKey('retry', $recovery, "POST {$uri} recovery must declare retry");
            self::assertFalse($recovery['retry'], "POST {$uri} must never be retried automatically");
        }
    }
}

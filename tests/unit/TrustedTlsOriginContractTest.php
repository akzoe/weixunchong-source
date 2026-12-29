<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/HttpSecurityHeaders/SecurityHeaders.php';

/**
 * The TLS signal used for HSTS and front/admin Secure cookies must be sourced
 * from the request socket or a configured trusted proxy, never a raw client header.
 */
final class TrustedTlsOriginContractTest extends TestCase
{
    private array $savedServer;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        EnvConfig::setForTesting(['TRUSTED_PROXIES' => ['127.0.0.1']]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.12';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        EnvConfig::setForTesting([]);
        parent::tearDown();
    }

    public function testUntrustedForwardedProtoDoesNotAssertHttps(): void
    {
        self::assertFalse((new Request())->isHttps(), 'request-level proxy validation is the reference');
        self::assertFalse(SecurityHeaders::isHttpsRequest(), 'an untrusted client must not trigger HSTS or Secure-cookie mode');
    }

    public function testConfiguredReverseProxyCanAssertHttps(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        self::assertTrue(SecurityHeaders::isHttpsRequest());
        self::assertArrayHasKey('Strict-Transport-Security', SecurityHeaders::headers(SecurityHeaders::isHttpsRequest()));
    }

    public function testRealHttpsIsStillHttpsWithoutTrustedProxy(): void
    {
        $_SERVER['HTTPS'] = 'on';
        self::assertTrue(SecurityHeaders::isHttpsRequest());
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
        self::assertTrue(SecurityHeaders::isHttpsRequest());
    }

    public function testFrontAndAdminUseTheSameTrustedTlsDecisionForCookies(): void
    {
        $front = (string) file_get_contents(APP_ROOT . '/index.php');
        $helper = (string) file_get_contents(APP_ROOT . '/core/SessionBootstrap.php');
        self::assertStringContainsString('SessionBootstrap::start(', $front);
        self::assertStringContainsString('SecurityHeaders::isHttpsRequest()', $helper, 'SessionBootstrap');
        self::assertStringNotContainsString('HTTP_X_FORWARDED_PROTO', $helper, 'SessionBootstrap');
        self::assertStringContainsString('session.cookie_secure', $helper, 'SessionBootstrap');

        $admin = (string) file_get_contents(APP_ROOT . '/admin/index.php');
        self::assertStringContainsString('SecurityHeaders::isHttpsRequest()', $admin, 'admin/index.php');
        self::assertStringNotContainsString('HTTP_X_FORWARDED_PROTO', $admin, 'admin/index.php');
        self::assertStringContainsString('session.cookie_secure', $admin, 'admin/index.php');
    }
}

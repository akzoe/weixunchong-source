<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminSecurity/AdminActor.php';
require_once APP_ROOT . '/core/modules/LogPrivacy/LogSanitizer.php';

final class AdminActorBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testEstablishPasswordWithEmptyString(): void
    {
        $result = AdminActor::establishPassword('');
        $this->assertSame('unknown', $result);
        $this->assertArrayNotHasKey('admin_actor', $_SESSION);
    }

    public function testEstablishPasswordWithWhitespaceOnly(): void
    {
        $result = AdminActor::establishPassword('   ');
        $this->assertSame('unknown', $result);
        $this->assertArrayNotHasKey('admin_actor', $_SESSION);
    }

    public function testEstablishPasswordWithNullByte(): void
    {
        $result = AdminActor::establishPassword("\0");
        $this->assertSame('unknown', $result);
    }

    public function testEstablishPasswordWithZeroString(): void
    {
        $result = AdminActor::establishPassword('0');
        $this->assertStringStartsWith('password:', $result);
        $this->assertMatchesRegularExpression('/^password:[a-f0-9]{24}$/', $result);
        $this->assertSame($result, $_SESSION['admin_actor']);
    }

    public function testEstablishTicketWithEmptyString(): void
    {
        $result = AdminActor::establishTicket('');
        $this->assertSame('unknown', $result);
        $this->assertArrayNotHasKey('admin_actor', $_SESSION);
    }

    public function testEstablishTicketWithWhitespaceOnly(): void
    {
        $result = AdminActor::establishTicket('   ');
        $this->assertSame('unknown', $result);
        $this->assertArrayNotHasKey('admin_actor', $_SESSION);
    }

    public function testEstablishTicketWithNullByte(): void
    {
        $result = AdminActor::establishTicket("\0");
        $this->assertSame('unknown', $result);
    }

    public function testEstablishTicketWithZeroString(): void
    {
        $result = AdminActor::establishTicket('0');
        $this->assertStringStartsWith('ticket:', $result);
        $this->assertMatchesRegularExpression('/^ticket:[a-f0-9]{24}$/', $result);
        $this->assertSame($result, $_SESSION['admin_actor']);
    }

    public function testEstablishPasswordWithVeryLongString(): void
    {
        $longString = str_repeat('a', 10000);
        $result = AdminActor::establishPassword($longString);
        $this->assertStringStartsWith('password:', $result);
        $this->assertMatchesRegularExpression('/^password:[a-f0-9]{24}$/', $result);
        $this->assertSame($result, $_SESSION['admin_actor']);
    }

    public function testEstablishTicketWithVeryLongString(): void
    {
        $longString = str_repeat('b', 10000);
        $result = AdminActor::establishTicket($longString);
        $this->assertStringStartsWith('ticket:', $result);
        $this->assertMatchesRegularExpression('/^ticket:[a-f0-9]{24}$/', $result);
        $this->assertSame($result, $_SESSION['admin_actor']);
    }

    public function testEstablishPasswordWithSpecialCharacters(): void
    {
        $specialChars = "admin\ntest\r\t\r\n\x00\x1b";
        $result = AdminActor::establishPassword($specialChars);
        $this->assertStringStartsWith('password:', $result);
        $this->assertMatchesRegularExpression('/^password:[a-f0-9]{24}$/', $result);
    }

    public function testEstablishTicketWithSpecialCharacters(): void
    {
        $specialChars = "openid\ntest\r\t\r\n\x00\x1b";
        $result = AdminActor::establishTicket($specialChars);
        $this->assertStringStartsWith('ticket:', $result);
        $this->assertMatchesRegularExpression('/^ticket:[a-f0-9]{24}$/', $result);
    }

    public function testCurrentWithEmptySession(): void
    {
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithInvalidAuthMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'invalid';
        $_SESSION['admin_username'] = '';
        $_SESSION['admin_openid'] = '';
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithEmptyUsernameAndPasswordMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = '';
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithEmptyOpenidAndTicketMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'ticket';
        $_SESSION['admin_openid'] = '';
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithValidPasswordMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = 'admin';
        $result = AdminActor::current();
        $this->assertStringStartsWith('password:', $result);
        $this->assertMatchesRegularExpression('/^password:[a-f0-9]{24}$/', $result);
    }

    public function testCurrentWithValidTicketMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'ticket';
        $_SESSION['admin_openid'] = 'test_openid';
        $result = AdminActor::current();
        $this->assertStringStartsWith('ticket:', $result);
        $this->assertMatchesRegularExpression('/^ticket:[a-f0-9]{24}$/', $result);
    }

    public function testCurrentWithWhitespaceUsernameAndPasswordMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'password';
        $_SESSION['admin_username'] = '   ';
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithWhitespaceOpenidAndTicketMode(): void
    {
        $_SESSION['admin_auth_mode'] = 'ticket';
        $_SESSION['admin_openid'] = '   ';
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithFallbackToUsername(): void
    {
        $_SESSION['admin_auth_mode'] = '';
        $_SESSION['admin_username'] = 'admin';
        $_SESSION['admin_openid'] = '';
        $result = AdminActor::current();
        $this->assertStringStartsWith('password:', $result);
    }

    public function testCurrentWithFallbackToOpenid(): void
    {
        $_SESSION['admin_auth_mode'] = '';
        $_SESSION['admin_username'] = '';
        $_SESSION['admin_openid'] = 'test_openid';
        $result = AdminActor::current();
        $this->assertStringStartsWith('ticket:', $result);
    }

    public function testCurrentWithInvalidActorFormat(): void
    {
        $_SESSION['admin_auth_mode'] = '';
        $_SESSION['admin_username'] = '';
        $_SESSION['admin_openid'] = '';
        $_SESSION['admin_actor'] = 'invalid:format';
        $result = AdminActor::current();
        $this->assertSame('unknown', $result);
    }

    public function testCurrentWithValidActorFormat(): void
    {
        $_SESSION['admin_auth_mode'] = '';
        $_SESSION['admin_username'] = '';
        $_SESSION['admin_openid'] = '';
        $_SESSION['admin_actor'] = 'password:1234567890abcdef12345678';
        $result = AdminActor::current();
        $this->assertSame('password:1234567890abcdef12345678', $result);
    }

    public function testActorHashIsConsistentForSameInput(): void
    {
        $username = 'test_admin';
        $result1 = AdminActor::establishPassword($username);
        $result2 = AdminActor::establishPassword($username);
        $this->assertSame($result1, $result2);
    }

    public function testActorHashDiffersForDifferentInputs(): void
    {
        $result1 = AdminActor::establishPassword('admin1');
        $result2 = AdminActor::establishPassword('admin2');
        $this->assertNotSame($result1, $result2);
    }

    public function testPasswordAndTicketHashesAreDifferentForSameString(): void
    {
        $input = 'same_string';
        $passwordResult = AdminActor::establishPassword($input);
        $ticketResult = AdminActor::establishTicket($input);
        $this->assertNotSame($passwordResult, $ticketResult);
    }

    public function testActorFormatMatchesExpectedPattern(): void
    {
        $result = AdminActor::establishPassword('test');
        $this->assertMatchesRegularExpression('/^password:[a-f0-9]{24}$/', $result);

        $result = AdminActor::establishTicket('test');
        $this->assertMatchesRegularExpression('/^ticket:[a-f0-9]{24}$/', $result);
    }

    public function testSessionIsClearedOnEmptySubject(): void
    {
        $_SESSION['admin_actor'] = 'password:1234567890abcdef12345678';
        AdminActor::establishPassword('');
        $this->assertArrayNotHasKey('admin_actor', $_SESSION);
    }

    public function testSessionIsSetOnValidSubject(): void
    {
        AdminActor::establishPassword('admin');
        $this->assertArrayHasKey('admin_actor', $_SESSION);
        $this->assertMatchesRegularExpression('/^password:[a-f0-9]{24}$/', $_SESSION['admin_actor']);
    }
}

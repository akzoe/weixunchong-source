<?php

require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';

/**
 * Stable, redacted identity for Admin operations.
 */
final class AdminActor
{
    private const HASH_LENGTH = 24;

    public static function establishPassword(string $username): string
    {
        return self::establish('password', trim($username));
    }

    public static function establishTicket(string $openid): string
    {
        return self::establish('ticket', trim($openid));
    }

    public static function current(): string
    {
        $authMode = (string) ($_SESSION['admin_auth_mode'] ?? '');
        $username = (string) ($_SESSION['admin_username'] ?? '');
        $openid = (string) ($_SESSION['admin_openid'] ?? '');
        if ($authMode === 'password') {
            return self::establishPassword($username);
        }
        if ($authMode === 'ticket') {
            return self::establishTicket($openid);
        }
        if ($username !== '') {
            return self::establishPassword($username);
        }
        if ($openid !== '') {
            return self::establishTicket($openid);
        }

        $actor = (string) ($_SESSION['admin_actor'] ?? '');
        return preg_match('/^(?:password|ticket):[a-f0-9]{24}$/', $actor) ? $actor : 'unknown';
    }

    private static function establish(string $kind, string $subject): string
    {
        if ($subject === '') {
            unset($_SESSION['admin_actor']);
            return 'unknown';
        }

        $actor = $kind . ':' . LogSanitizer::stableHash('admin-actor|' . $kind . '|' . $subject, self::HASH_LENGTH);
        $_SESSION['admin_actor'] = $actor;
        return $actor;
    }
}

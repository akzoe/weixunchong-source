<?php
declare(strict_types=1);

require_once __DIR__ . '/../Authentication/Auth.php';
require_once __DIR__ . '/../AdminTicket/DashboardTicket.php';

/** Only one live business identity may be linked to the WF administrator. */
final class WechatAdministrator
{
    public static function current(Database $db, int $rowId): string
    {
        $rows = $db->getAllStrict(
            "SELECT openid FROM wx_users WHERE admin_role = 'admin' AND (username IS NULL OR username <> '已注销') "
            . "AND openid IS NOT NULL AND openid <> '' " . ($rowId > 0 ? 'AND id = ? ' : '') . 'LIMIT 2',
            $rowId > 0 ? [$rowId] : []
        );
        return count($rows) === 1 ? (string) $rows[0]['openid'] : '';
    }

    public static function exchange(string $admin, string $verified, string $key): array
    {
        if ($admin === '' || !hash_equals($admin, $verified)) {
            return [];
        }
        $ticket = DashboardTicket::sign($admin);
        if ($ticket === '') {
            throw new RuntimeException('Admin ticket service unavailable');
        }
        return ['subject' => self::subject($admin, $key), 'ticket' => $ticket];
    }

    public static function subject(string $admin, string $key): string
    {
        return $admin === '' ? '' : hash_hmac('sha256', 'wf-wechat-admin|'.$admin, $key);
    }
}

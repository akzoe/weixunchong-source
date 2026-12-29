<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/AdminSecurity/WechatAdministrator.php';

final class WechatAdministratorTest extends TestCase
{
    public function testSelectOnlyOneCurrentAdministratorAndFailClosedOnAmbiguity(): void
    {
        $db = new RecordingFakeDatabase();
        self::assertSame('', WechatAdministrator::current($db, 0));
        $db->setAllProvider([['openid' => 'wx-a'], ['openid' => 'wx-b']]);
        self::assertSame('', WechatAdministrator::current($db, 0));
        $db->setAllProvider([['openid' => 'wx-a']]);
        self::assertSame('wx-a', WechatAdministrator::current($db, 0));
        self::assertSame('wx-a', WechatAdministrator::current($db, 8));
        self::assertSame([8], $db->queries[3]['params']);
        self::assertStringContainsString("admin_role = 'admin'", $db->queries[3]['sql']);
        self::assertStringContainsString("username <> '已注销'", $db->queries[3]['sql']);
    }

    public function testExchangeIssuesOnlyAnOpaqueOneTimeTicketForTheMatchedIdentity(): void
    {
        $prior = EnvConfig::get('DASHBOARD_TICKET_SECRET', '');
        try {
            EnvConfig::override('DASHBOARD_TICKET_SECRET', 'unit-dashboard-ticket-secret');
            self::assertSame([], WechatAdministrator::exchange('wx-a', 'wx-b', 'unit'));
            self::assertSame([], WechatAdministrator::exchange('', '', 'unit'));
            self::assertSame('', Auth::verifiedWechatAdmin(''));
            $result = WechatAdministrator::exchange('wx-a', 'wx-a', 'unit');
            self::assertStringNotContainsString('wx-a', (string) json_encode($result));
            self::assertNotSame(WechatAdministrator::subject('wx-b', 'unit'), $result['subject']);
            parse_str($result['ticket'], $ticket);
            self::assertSame('wx-a', DashboardTicket::verifyTicket($ticket['dt_k'], $ticket['dt_t'], $ticket['dt_s']));
            self::assertSame('', DashboardTicket::verifyTicket($ticket['dt_k'], $ticket['dt_t'], $ticket['dt_s']));
        } finally {
            EnvConfig::override('DASHBOARD_TICKET_SECRET', $prior);
        }
    }
}

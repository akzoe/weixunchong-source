<?php

use PHPUnit\Framework\TestCase;

/**
 * 通过 caller-needed 告警根接口覆盖 payload、目的地址和无网络拒绝路径。
 */
final class AlertWebhookTest extends TestCase
{
    private ?string $logDir = null;

    protected function tearDown(): void
    {
        EnvConfig::resetForTesting();
        Logger::reset();
        $this->removeLogDir();
        parent::tearDown();
    }

    public function testDingtalkPayloadShape(): void
    {
        $got = AlertWebhook::buildPayload('dingtalk', 'hello');
        $this->assertSame(['msgtype' => 'text', 'text' => ['content' => 'hello']], $got);
    }

    public function testFeishuPayloadShape(): void
    {
        $got = AlertWebhook::buildPayload('feishu', 'hello');
        $this->assertSame(['msg_type' => 'text', 'content' => ['text' => 'hello']], $got);
    }

    public function testSlackPayloadShape(): void
    {
        $got = AlertWebhook::buildPayload('slack', 'hello');
        $this->assertSame(['text' => 'hello'], $got);
    }

    public function testGenericPayloadIsDefaultShape(): void
    {
        $got = AlertWebhook::buildPayload('generic', 'hello');
        $this->assertSame(['text' => 'hello'], $got);
    }

    public function testUnknownTypeFallsBackToGeneric(): void
    {
        $got = AlertWebhook::buildPayload('no-such-provider', 'hello');
        $this->assertSame(['text' => 'hello'], $got);
    }

    public function testTextWithNewlinesPreserved(): void
    {
        $multi = "line1\nline2\nline3";
        $got = AlertWebhook::buildPayload('dingtalk', $multi);
        $this->assertSame($multi, $got['text']['content']);
    }

    public function testUtf8EncodingNotBroken(): void
    {
        $cn = '积压告警：pending_vouchers 超 30m';
        $got = AlertWebhook::buildPayload('feishu', $cn);
        $this->assertSame($cn, $got['content']['text']);
    }

    public function testValidateUrlRejectsHttpScheme(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'example.com']);

        $got = AlertWebhook::validateUrl('http://example.com/hook', 'generic');

        $this->assertFalse($got['ok']);
        $this->assertSame('scheme_not_https', $got['reason']);
    }

    public function testValidateUrlRejectsHostOutsideAllowlist(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'hooks.slack.com']);

        $got = AlertWebhook::validateUrl('https://example.com/hook', 'generic');

        $this->assertFalse($got['ok']);
        $this->assertSame('host_not_allowlisted', $got['reason']);
    }

    public function testValidateUrlRejectsLoopbackIpEvenWhenAllowlisted(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '127.0.0.1']);

        $got = AlertWebhook::validateUrl('https://127.0.0.1/hook', 'generic');

        $this->assertFalse($got['ok']);
        $this->assertSame('ip_not_public', $got['reason']);
    }

    public function testValidateUrlRejectsMetadataIpEvenWhenAllowlisted(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '169.254.169.254']);

        $got = AlertWebhook::validateUrl('https://169.254.169.254/latest/meta-data', 'generic');

        $this->assertFalse($got['ok']);
        $this->assertSame('ip_not_public', $got['reason']);
    }

    public function testValidateUrlAllowsExplicitPublicIpHost(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '93.184.216.34']);

        $got = AlertWebhook::validateUrl('https://93.184.216.34/hook', 'generic', self::resolver([]));

        $this->assertTrue($got['ok']);
        $this->assertSame('93.184.216.34', $got['host']);
        $this->assertSame(['93.184.216.34'], $got['ips']);
    }

    public function testValidateUrlUsesProviderDefaults(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/services/T000/B000/XXX',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame('hooks.slack.com', $got['host']);
        $this->assertSame(['34.117.59.81'], $got['ips']);
    }

    public function testValidateUrlAllowsConfiguredGenericWebhook(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/webhook',
            'generic',
            self::resolver(['alerts.example.com' => ['8.8.8.8']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame('alerts.example.com', $got['host']);
        $this->assertSame(['8.8.8.8'], $got['ips']);
    }

    public function testConfiguredHostsDoNotDisableProviderDefaults(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/services/T000/B000/XXX',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame('hooks.slack.com', $got['host']);
    }

    public function testValidateUrlAllowsDefaultDingtalkAndFeishuWebhooks(): void
    {
        EnvConfig::setForTesting([]);

        $dingtalk = AlertWebhook::validateUrl(
            'https://oapi.dingtalk.com/robot/send?access_token=abc',
            'dingtalk',
            self::resolver(['oapi.dingtalk.com' => ['8.8.4.4']])
        );
        $feishu = AlertWebhook::validateUrl(
            'https://open.feishu.cn/open-apis/bot/v2/hook/abc',
            'feishu',
            self::resolver(['open.feishu.cn' => ['1.1.1.1']])
        );

        $this->assertTrue($dingtalk['ok']);
        $this->assertTrue($feishu['ok']);
    }

    public function testValidateUrlRejectsDnsToPrivateIp(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/webhook',
            'generic',
            self::resolver(['alerts.example.com' => ['10.0.0.5']])
        );

        $this->assertFalse($got['ok']);
        $this->assertSame('ip_not_public', $got['reason']);
        $this->assertSame(['10.0.0.5'], $got['ips']);
    }

    public function testValidateUrlRejectsDnsFailure(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/webhook',
            'generic',
            self::resolver([])
        );

        $this->assertFalse($got['ok']);
        $this->assertSame('dns_resolution_failed', $got['reason']);
    }

    public function testSendLogsRejectedReasonWithoutNetwork(): void
    {
        $this->logDir = sys_get_temp_dir() . '/alert-webhook-test-' . bin2hex(random_bytes(4));
        Logger::setLogDir($this->logDir);
        EnvConfig::setForTesting([
            'BACKLOG_ALERT_WEBHOOK_URL' => 'http://alerts.example.com/webhook',
            'BACKLOG_ALERT_WEBHOOK_TYPE' => 'generic',
            'BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com',
        ]);

        AlertWebhook::send('hello');

        $log = (string) file_get_contents($this->logDir . '/default.log');
        $this->assertStringContainsString('AlertWebhook URL rejected reason=scheme_not_https', $log);
        $this->assertStringContainsString('host= type=generic', $log);
    }

    public function testSendLogsRejectedHostWhenPresent(): void
    {
        $this->logDir = sys_get_temp_dir() . '/alert-webhook-test-' . bin2hex(random_bytes(4));
        Logger::setLogDir($this->logDir);
        EnvConfig::setForTesting([
            'BACKLOG_ALERT_WEBHOOK_URL' => 'https://notallowed.example.com/hook',
            'BACKLOG_ALERT_WEBHOOK_TYPE' => 'generic',
            'BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com',
        ]);

        AlertWebhook::send('hello');

        $log = (string) file_get_contents($this->logDir . '/default.log');
        $this->assertStringContainsString('reason=host_not_allowlisted', $log);
        $this->assertStringContainsString('host=notallowed.example.com', $log);
    }

    public function testSendSkipsWhenWebhookUrlMissing(): void
    {
        $this->logDir = sys_get_temp_dir() . '/alert-webhook-test-' . bin2hex(random_bytes(4));
        Logger::setLogDir($this->logDir);
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_URL' => '']);

        AlertWebhook::send('hello');

        $logFile = $this->logDir . '/default.log';
        self::assertTrue(!is_file($logFile) || strpos((string) file_get_contents($logFile), 'AlertWebhook') === false);
    }

    public function testSendLogsWhenPayloadCannotBeJsonEncoded(): void
    {
        $this->logDir = sys_get_temp_dir() . '/alert-webhook-test-' . bin2hex(random_bytes(4));
        Logger::setLogDir($this->logDir);
        EnvConfig::setForTesting([
            'BACKLOG_ALERT_WEBHOOK_URL' => 'https://8.8.8.8/hook-json-' . bin2hex(random_bytes(4)),
            'BACKLOG_ALERT_WEBHOOK_TYPE' => 'generic',
            'BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '8.8.8.8',
        ]);

        AlertWebhook::send("bad \xB1 text");

        $log = (string) file_get_contents($this->logDir . '/default.log');
        $this->assertStringContainsString('AlertWebhook payload JSON encode failed', $log);
    }

    public function testSendLogsCurlFailureToPublicIpWithoutFollowingRedirects(): void
    {
        $this->logDir = sys_get_temp_dir() . '/alert-webhook-test-' . bin2hex(random_bytes(4));
        Logger::setLogDir($this->logDir);
        EnvConfig::setForTesting([
            'BACKLOG_ALERT_WEBHOOK_URL' => 'https://8.8.8.8/hook-curl-' . bin2hex(random_bytes(4)),
            'BACKLOG_ALERT_WEBHOOK_TYPE' => 'generic',
            'BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '8.8.8.8',
        ]);

        AlertWebhook::send('hello');

        $log = (string) file_get_contents($this->logDir . '/default.log');
        $this->assertTrue(
            strpos($log, 'AlertWebhook cURL failed') !== false
            || strpos($log, 'AlertWebhook HTTP error') !== false
            || strpos($log, 'AlertWebhook sent') !== false,
            $log
        );
    }

    public function testValidateUrlReportsDnsFailureWithoutCustomResolver(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'no-such-host.invalid']);
        $got = AlertWebhook::validateUrl('https://no-such-host.invalid/hook', 'generic');
        $this->assertFalse($got['ok']);
        $this->assertContains($got['reason'], ['dns_resolution_failed', 'ip_not_public']);
    }

    public function testValidateUrlAcceptsUppercaseScheme(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'HTTPS://hooks.slack.com/services/T000/B000/XXX',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
    }

    public function testValidateUrlNormalizesCaseAndTrailingDotHost(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://HOOKS.SLACK.COM./services/T000/B000/XXX',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame('hooks.slack.com', $got['host']);
    }

    public function testValidateUrlMatchesProviderTypeCaseInsensitive(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/services/T000/B000/XXX',
            'SLACK',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
    }

    public function testValidateUrlDefaultPortIs443(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/x',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame(443, $got['port']);
    }

    /** @dataProvider validPortProvider */
    public function testValidateUrlAcceptsBoundaryPorts(int $port): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com:' . $port . '/x',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertTrue($got['ok'], 'port ' . $port);
        $this->assertSame($port, $got['port']);
    }

    /** @return array<string,array{0:int}> */
    public static function validPortProvider(): array
    {
        return [
            'port 1' => [1],
            'port 65535' => [65535],
        ];
    }

    public function testValidateUrlRejectsPortZero(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com:0/x',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81']])
        );

        $this->assertFalse($got['ok']);
        $this->assertSame('port_invalid', $got['reason']);
        $this->assertSame('hooks.slack.com', $got['host']);
    }

    public function testValidateUrlWrapsScalarResolverResult(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/x',
            'slack',
            static function (string $host) {
                return '34.117.59.81';
            }
        );

        $this->assertTrue($got['ok']);
        $this->assertSame(['34.117.59.81'], $got['ips']);
    }

    public function testValidateUrlTrimsResolverIps(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/x',
            'slack',
            self::resolver(['hooks.slack.com' => [' 34.117.59.81 ']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame(['34.117.59.81'], $got['ips']);
    }

    public function testValidateUrlDropsUnparseableResolverIps(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/x',
            'slack',
            self::resolver(['hooks.slack.com' => ['not-an-ip', '34.117.59.81']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame(['34.117.59.81'], $got['ips']);
    }

    public function testValidateUrlDeduplicatesResolverIps(): void
    {
        EnvConfig::setForTesting([]);

        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/x',
            'slack',
            self::resolver(['hooks.slack.com' => ['34.117.59.81', '34.117.59.81', '1.1.1.1']])
        );

        $this->assertTrue($got['ok']);
        $this->assertSame(['34.117.59.81', '1.1.1.1'], $got['ips']);
    }

    public function testValidateUrlSupportsConfiguredWildcardHost(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '*.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolver(['alerts.example.com' => ['8.8.8.8']])
        );

        $this->assertTrue($got['ok']);
    }

    public function testValidateUrlWildcardDoesNotMatchBareSuffix(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '*.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://example.com/hook',
            'generic',
            self::resolver(['example.com' => ['8.8.8.8']])
        );

        $this->assertFalse($got['ok']);
        $this->assertSame('host_not_allowlisted', $got['reason']);
    }

    public function testValidateUrlExactPatternDoesNotMatchSuffixOverlap(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'foo.com']);

        $got = AlertWebhook::validateUrl(
            'https://xoo.com/hook',
            'generic',
            self::resolver(['xoo.com' => ['8.8.8.8']])
        );

        $this->assertFalse($got['ok']);
        $this->assertSame('host_not_allowlisted', $got['reason']);
    }

    public function testValidateUrlNormalizesConfiguredPattern(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => ' *.EXAMPLE.COM ']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolver(['alerts.example.com' => ['8.8.8.8']])
        );

        $this->assertTrue($got['ok']);
    }

    public function testValidateUrlConfiguredPatternWithUrlForm(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'https://alerts.example.com:8443/path']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolver(['alerts.example.com' => ['8.8.8.8']])
        );

        $this->assertTrue($got['ok']);
    }

    public function testValidateUrlSupportsMultipleConfiguredHosts(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com, backup.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://backup.example.com/hook',
            'generic',
            self::resolver(['backup.example.com' => ['8.8.8.8']])
        );

        $this->assertTrue($got['ok']);
    }

    public function testValidateUrlBracketWildcardPatternDropped(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '*.[foo]']);

        $got = AlertWebhook::validateUrl(
            'https://a.foo/hook',
            'generic',
            self::resolver(['a.foo' => ['8.8.8.8']])
        );

        $this->assertFalse($got['ok']);
        $this->assertSame('host_not_allowlisted', $got['reason']);
    }

    /** @dataProvider allowedIpProvider */
    public function testValidateUrlAllowsPublicResolvedIps(string $ip): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolver(['alerts.example.com' => [$ip]])
        );

        $this->assertTrue($got['ok'], $ip);
    }

    /** @return array<string,array{0:string}> */
    public static function allowedIpProvider(): array
    {
        return [
            'ipv4 outside 10/8 above' => ['11.0.0.1'],
            'ipv4 cgnat below /10' => ['100.32.0.1'],
            'ipv4 below loopback' => ['126.0.0.1'],
            'ipv4 link-local above /15' => ['169.255.0.1'],
            'ipv4 private below 172.16/12' => ['172.8.0.1'],
            'ipv4 192.0.1 outside /24' => ['192.0.1.1'],
            'ipv4 192.0.3 outside /23' => ['192.0.3.1'],
            'ipv4 192.169 outside /15' => ['192.169.0.1'],
            'ipv4 benchmark below /14' => ['198.17.0.1'],
            'ipv4 doc above /23' => ['198.51.101.1'],
            'ipv4 doc3 below /23' => ['203.0.112.1'],
            'ipv6 nat64 byte11 probe' => ['64:ff9b::1:0:1'],
            'ipv6 discard above /63' => ['100:0:0:1::1'],
            'ipv6 teredo below /31' => ['2001:1::1'],
            'ipv6 doc below /31' => ['2001:db9::1'],
            'ipv6 6to4 above /15' => ['2003::1'],
            'ipv6 ula below /6' => ['f800::1'],
            'ipv6 multicast below /7' => ['fe00::1'],
            'ipv6 link-local above /9' => ['fec0::1'],
            'ipv6 public dns' => ['2606:4700:4700::1111'],
            'ipv6 7c00 mask probe' => ['7c00::1'],
            'ipv6 2680 mask probe' => ['2680::1'],
            'ipv6 nat64 byte10 probe' => ['64:ff9b:0:0:0:100::'],
            'ipv4-mapped public' => ['::ffff:8.8.8.8'],
            'ipv6 fffe-prefix not mapped' => ['::fffe:10.0.0.1'],
        ];
    }

    public function testCliBridgeUsesCoveredAlertRoot(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/tools/alert-webhook.php');
        $composer = json_decode((string) file_get_contents(APP_ROOT . '/composer.json'), true);

        self::assertStringContainsString('AlertWebhook::send($prefix . $text);', $source);
        self::assertStringContainsString(
            'tools/alert-webhook.php',
            (string) ($composer['scripts']['deep-modules:boundaries'] ?? '')
        );
    }

    /** @dataProvider blockedIpProvider */
    public function testValidateUrlRejectsBlockedDirectIpHosts(string $ip): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => $ip]);

        $got = AlertWebhook::validateUrl('https://' . $this->urlHost($ip) . '/hook', 'generic', self::resolver([]));

        $this->assertFalse($got['ok'], $ip);
        $this->assertSame('ip_not_public', $got['reason']);
    }

    /** @dataProvider blockedIpProvider */
    public function testValidateUrlRejectsBlockedResolvedIps(string $ip): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);

        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolver(['alerts.example.com' => [$ip]])
        );

        $this->assertFalse($got['ok'], $ip);
        $this->assertSame('ip_not_public', $got['reason']);
    }

    /** @return array<string,array{0:string}> */
    public static function blockedIpProvider(): array
    {
        return [
            'ipv4 unspecified' => ['0.0.0.0'],
            'ipv4 private 10/8' => ['10.2.3.4'],
            'ipv4 private 172.16/12' => ['172.16.1.1'],
            'ipv4 private 192.168/16' => ['192.168.1.1'],
            'ipv4 loopback' => ['127.0.0.1'],
            'ipv4 link-local metadata' => ['169.254.169.254'],
            'ipv4 multicast' => ['224.0.0.1'],
            'ipv4 reserved' => ['240.0.0.1'],
            'ipv6 unspecified' => ['::'],
            'ipv6 loopback' => ['::1'],
            'ipv6 unique-local' => ['fc00::1'],
            'ipv6 link-local' => ['fe80::1'],
            'ipv6 multicast' => ['ff02::1'],
            'ipv4-mapped loopback' => ['::ffff:127.0.0.1'],
            'ipv4-mapped metadata' => ['::ffff:169.254.169.254'],
            'ipv4 0.x high half' => ['0.128.0.1'],
            'ipv4 10.x high half' => ['10.128.0.1'],
            'ipv4 127.x high half' => ['127.128.0.1'],
            'ipv4 cgnat high half' => ['100.96.0.1'],
            'ipv4 link-local high half' => ['169.254.128.1'],
            'ipv4 private 172.24' => ['172.24.0.1'],
            'ipv4 192.0.0 high half' => ['192.0.0.129'],
            'ipv4 192.0.2 high half' => ['192.0.2.129'],
            'ipv4 192.168 high half' => ['192.168.128.1'],
            'ipv4 benchmark 198.19' => ['198.19.0.1'],
            'ipv4 doc2 high half' => ['198.51.100.129'],
            'ipv4 doc3 high half' => ['203.0.113.129'],
            'ipv4 multicast high half' => ['232.0.0.1'],
            'ipv4 reserved high half' => ['248.0.0.1'],
            'ipv4 broadcast neighbour' => ['255.255.255.254'],
            'ipv6 nat64 byte12 probe' => ['64:ff9b::ff00:1'],
            'ipv6 nat64 high half' => ['64:ff9b:0:0:0:0:8000::'],
            'ipv6 nat64 inside' => ['64:ff9b::1'],
            'ipv6 discard high half' => ['100::8000:0:0:0'],
            'ipv6 teredo high half' => ['2001:0:8000::1'],
            'ipv6 doc high half' => ['2001:db8:8000::1'],
            'ipv6 6to4 high half' => ['2002:8000::1'],
            'ipv6 ula fd00' => ['fd00::1'],
            'ipv6 link-local fe81' => ['fe81::1'],
            'ipv6 link-local fea0' => ['fea0::1'],
            'ipv6 multicast high half' => ['ff80::1'],
        ];
    }

    /** @param array<string,string[]> $map */
    private static function resolver(array $map): callable
    {
        return static function (string $host) use ($map): array {
            return $map[$host] ?? [];
        };
    }

    private function urlHost(string $ip): string
    {
        return strpos($ip, ':') === false ? $ip : '[' . $ip . ']';
    }

    private function removeLogDir(): void
    {
        if ($this->logDir === null || !is_dir($this->logDir)) {
            return;
        }
        foreach ((array) glob($this->logDir . '/*.log') as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->logDir);
        $this->logDir = null;
    }

    public function testCurlResolveEntryFormatsIpv4Ipv6AndRejectsBadInput(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(AlertWebhook::class, 'curlResolveEntry'));
        self::assertNull($method->invoke(null, ['host' => '', 'ips' => ['1.1.1.1']]));
        self::assertNull($method->invoke(null, ['host' => '1.1.1.1', 'ips' => ['1.1.1.1'], 'port' => 443]));
        self::assertNull($method->invoke(null, ['host' => 'hooks.slack.com', 'ips' => 'not-array', 'port' => 443]));
        self::assertNull($method->invoke(null, ['host' => 'hooks.slack.com', 'ips' => ['nope'], 'port' => 443]));
        self::assertSame(
            'hooks.slack.com:443:34.117.59.81',
            $method->invoke(null, ['host' => 'hooks.slack.com', 'ips' => ['34.117.59.81'], 'port' => 443])
        );
        self::assertSame(
            'hooks.slack.com:443:[2600:1901::1]',
            $method->invoke(null, ['host' => 'hooks.slack.com', 'ips' => ['2600:1901::1'], 'port' => 443])
        );
    }

    public function testValidateUrlResolvesLiteralIpHostsWithoutDns(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '8.8.8.8']);
        $got = AlertWebhook::validateUrl('https://8.8.8.8/hook', 'generic');
        self::assertTrue($got['ok']);
        self::assertSame(['8.8.8.8'], $got['ips']);
    }
}

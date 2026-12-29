<?php

use PHPUnit\Framework\TestCase;

/**
 * AlertWebhook::validateUrl 边界契约——CIDR 封禁表的 ±1 前缀边界、
 * host 归一化（大小写/尾点/通配符）、resolver 返回值清洗、端口边界。
 * 全部经 resolver seam 注入 IP，不触真实 DNS/网络。
 */
final class AlertWebhookBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    private static function resolverFor(array $ips): callable
    {
        return static function (string $host) use ($ips): array {
            return $ips;
        };
    }

    private function checkIp(string $ip): array
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        return AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolverFor([$ip])
        );
    }

    /**
     * 每个 IPv4 封禁段的「内缘」（原行为封禁，前缀 +1 后放行）与
     * 「外缘」（原行为放行，前缀 -1 后封禁）。
     * @return array<string,array{0:string,1:bool}>
     */
    public static function ipv4EdgeProvider(): array
    {
        return [
            // [ip, 原行为是否公网可达]
            'narrow 0/8 to /9'       => ['0.128.0.1', false],
            'widen 10/8 to /7'       => ['11.0.0.1', true],
            'narrow 10/8 to /9'      => ['10.128.0.1', false],
            'widen 100.64/10 to /9'  => ['100.0.0.1', true],
            'narrow 100.64/10 /11'   => ['100.96.0.1', false],
            'widen 127/8 to /7'      => ['126.0.0.1', true],
            'narrow 127/8 to /9'     => ['127.128.0.1', false],
            'widen 169.254/16 /15'   => ['169.255.0.1', true],
            'widen 172.16/12 /11'    => ['172.0.0.1', true],
            'narrow 172.16/12 /13'   => ['172.24.0.1', false],
            'widen 192.0.0/24 /23'   => ['192.0.1.1', true],
            'narrow 192.0.0/24 /25'  => ['192.0.0.129', false],
            'widen 192.0.2/24 /23'   => ['192.0.3.1', true],
            'narrow 192.0.2/24 /25'  => ['192.0.2.129', false],
            'widen 192.168/16 /15'   => ['192.169.0.1', true],
            'narrow 192.168/16 /17'  => ['192.168.128.1', false],
            'widen 198.18/15 /14'    => ['198.16.0.1', true],
            'narrow 198.18/15 /16'   => ['198.19.0.1', false],
            'widen 198.51.100/24'    => ['198.51.101.1', true],
            'narrow 198.51.100/25'   => ['198.51.100.129', false],
            'widen 203.0.113/24'     => ['203.0.112.1', true],
            'narrow 203.0.113/25'    => ['203.0.113.129', false],
            'narrow 224/4 to /5'     => ['232.0.0.1', false],
            'narrow 240/4 to /5'     => ['248.0.0.1', false],
        ];
    }

    /** @dataProvider ipv4EdgeProvider */
    public function testIpv4BlockedRangeEdges(string $ip, bool $expectedPublic): void
    {
        $got = $this->checkIp($ip);
        self::assertSame($expectedPublic, $got['ok'], $ip);
    }

    /**
     * IPv6 封禁段边缘。
     * @return array<string,array{0:string,1:bool}>
     */
    public static function ipv6EdgeProvider(): array
    {
        return [
            // 相邻半字节差异（byte0 相同 / 剩余位差异）驱动 ipv6InCidr 内部逻辑
            'fe80 in-range'          => ['fe80::1', false],
            'fe81 still in fe80/10'  => ['fe81::1', false],
            'widen fe80/10 to /9'    => ['fec0::1', true],
            'narrow fe80/10 to /11'  => ['fea0::1', false],
            'widen ff00/8 to /7'     => ['fe00::1', true],
            'narrow ff00/8 to /9'    => ['ff80::1', false],
            'widen fc00/7 to /6'     => ['fe40::1', true],
            'narrow fc00/7 to /8'    => ['fd00::1', false],
            'widen 64:ff9b/96 /95'   => ['64:ff9b:0:0:0:1::1', true],
            'narrow 64:ff9b/96 /97'  => ['64:ff9b:0:0:0:0:8000:1', false],
            'widen 100::/64 to /63'  => ['100:0:0:1::1', true],
            'narrow 100::/64 /65'    => ['100::8000:0:0:1', false],
            'widen 2001::/32 /31'    => ['2001:1::1', true],
            'narrow 2001::/32 /33'   => ['2001:0:8000::1', false],
            'widen 2002::/16 /15'    => ['2003::1', true],
            'narrow 2002::/16 /17'   => ['2002:8000::1', false],
            // ::ffff 映射 v4 须经 ipv4FromMappedIpv6 正解后再查 v4 表
            'mapped public v4'       => ['::ffff:8.8.8.8', true],
            'mapped private v4'      => ['::ffff:10.0.0.1', false],
            // 头部非零但带 ffff 标记位的地址不得走映射解码（|| 语义）
            'non-mapped ffff tail'   => ['1:2:3:4:5:ffff:10.0.0.1', true],
        ];
    }

    /** @dataProvider ipv6EdgeProvider */
    public function testIpv6BlockedRangeEdges(string $ip, bool $expectedPublic): void
    {
        $got = $this->checkIp($ip);
        self::assertSame($expectedPublic, $got['ok'], $ip);
    }

    public function testUppercaseSchemeAndHostAreNormalized(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        $got = AlertWebhook::validateUrl(
            'HTTPS://ALERTS.EXAMPLE.COM/hook',
            'generic',
            self::resolverFor(['8.8.8.8'])
        );
        self::assertTrue($got['ok']);
        self::assertSame('alerts.example.com', $got['host']);
    }

    public function testTrailingDotHostIsNormalized(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com./hook',
            'generic',
            self::resolverFor(['8.8.8.8'])
        );
        self::assertTrue($got['ok']);
        self::assertSame('alerts.example.com', $got['host']);
    }

    public function testUppercaseConfiguredHostMatches(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'ALERTS.EXAMPLE.COM']);
        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolverFor(['8.8.8.8'])
        );
        self::assertTrue($got['ok']);
    }

    public function testWildcardPatternMatchesSubdomainOnly(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => '*.example.com']);
        $ok = AlertWebhook::validateUrl('https://a.example.com/hook', 'generic', self::resolverFor(['8.8.8.8']));
        self::assertTrue($ok['ok']);
        // 裸域不命中通配
        $bare = AlertWebhook::validateUrl('https://example.com/hook', 'generic', self::resolverFor(['8.8.8.8']));
        self::assertFalse($bare['ok']);
        // 非通配后缀不得伪装匹配（strpos===0 语义）
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'example.com']);
        $sub = AlertWebhook::validateUrl('https://sub.example.com/hook', 'generic', self::resolverFor(['8.8.8.8']));
        self::assertFalse($sub['ok']);
    }

    public function testUppercaseTypeStillResolvesProviderDefaults(): void
    {
        EnvConfig::setForTesting([]);
        $got = AlertWebhook::validateUrl(
            'https://hooks.slack.com/x',
            'SLACK',
            self::resolverFor(['34.117.59.81'])
        );
        self::assertTrue($got['ok']);
    }

    public function testPortBoundaries(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        $resolver = self::resolverFor(['8.8.8.8']);

        $ok = AlertWebhook::validateUrl('https://alerts.example.com:1/hook', 'generic', $resolver);
        self::assertTrue($ok['ok']);
        self::assertSame(1, $ok['port']);

        $ok = AlertWebhook::validateUrl('https://alerts.example.com:65535/hook', 'generic', $resolver);
        self::assertTrue($ok['ok']);
        self::assertSame(65535, $ok['port']);

        $bad = AlertWebhook::validateUrl('https://alerts.example.com:0/hook', 'generic', $resolver);
        self::assertFalse($bad['ok']);
        self::assertSame('port_invalid', $bad['reason']);
    }

    public function testDefaultPortIs443(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        $got = AlertWebhook::validateUrl('https://alerts.example.com/hook', 'generic', self::resolverFor(['8.8.8.8']));
        self::assertSame(443, $got['port']);
    }

    public function testResolverIpsAreTrimmedAndDeduplicated(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolverFor([' 8.8.8.8 ', '8.8.8.8', 'junk'])
        );
        self::assertTrue($got['ok']);
        self::assertSame(['8.8.8.8'], $got['ips']);
    }

    public function testBlankResolvedIpFallsToDnsFailure(): void
    {
        EnvConfig::setForTesting(['BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS' => 'alerts.example.com']);
        $got = AlertWebhook::validateUrl(
            'https://alerts.example.com/hook',
            'generic',
            self::resolverFor(['   '])
        );
        self::assertFalse($got['ok']);
        self::assertSame('dns_resolution_failed', $got['reason']);
    }
}

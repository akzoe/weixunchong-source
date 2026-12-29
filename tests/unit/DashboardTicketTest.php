<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminTicket/DashboardTicket.php';

final class DashboardTicketTest extends TestCase
{
    private string $storeDir;

    protected function setUp(): void
    {
        parent::setUp();
        EnvConfig::override('DASHBOARD_TICKET_SECRET', 'unit-dashboard-ticket-secret');
        $this->storeDir = wxc_test_rate_limit_dir() . 'dashboard_ticket';
        $this->clearStore();
    }

    protected function tearDown(): void
    {
        $this->clearStore();
        parent::tearDown();
    }

    public function testTicketCanOnlyBeVerifiedOnce(): void
    {
        $query = DashboardTicket::sign('oAdminReplay');
        parse_str($query, $ticket);

        self::assertArrayHasKey('dt_k', $ticket);
        self::assertArrayNotHasKey('dt_o', $ticket, 'opaque ticket URL must not expose raw openid');
        self::assertSame('oAdminReplay', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            (string) $ticket['dt_t'],
            (string) $ticket['dt_s']
        ));
        self::assertSame('', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            (string) $ticket['dt_t'],
            (string) $ticket['dt_s']
        ));
    }

    public function testInvalidSignatureDoesNotConsumeTicket(): void
    {
        $query = DashboardTicket::sign('oAdminReplay');
        parse_str($query, $ticket);

        self::assertSame('', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            (string) $ticket['dt_t'],
            str_repeat('0', 64)
        ));
        self::assertSame('oAdminReplay', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            (string) $ticket['dt_t'],
            (string) $ticket['dt_s']
        ));
    }

    public function testExpiredTicketFailsClosed(): void
    {
        $query = DashboardTicket::sign('oAdminExpired');
        parse_str($query, $ticket);

        $path = $this->storeDir . '/' . (string) $ticket['dt_k'] . '.json';
        $payload = json_decode((string) file_get_contents($path), true);
        $payload['expires_at'] = time() - 1;
        file_put_contents($path, json_encode($payload));

        self::assertSame('', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            (string) $ticket['dt_t'],
            (string) $ticket['dt_s']
        ));
    }

    public function testMissingNonceFailsClosed(): void
    {
        $query = DashboardTicket::sign('oAdminMissingNonce');
        parse_str($query, $ticket);
        @unlink($this->storeDir . '/' . (string) $ticket['dt_k'] . '.json');

        self::assertSame('', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            (string) $ticket['dt_t'],
            (string) $ticket['dt_s']
        ));
    }

    public function testExampleEnvDocumentsTicketSecret(): void
    {
        $example = (string) file_get_contents(APP_ROOT . '/.env.php.example');

        self::assertStringContainsString("'DASHBOARD_TICKET_SECRET'", $example);
        self::assertStringContainsString('your_dashboard_ticket_secret', $example);
    }

    /** 手工落盘一张 ticket 文件（绕过 sign），用于精确控制 ts/expires_at/payload */
    private function writeTicketFile(string $ticket, string $openid, string $ts, string $sig, $expiresAt): void
    {
        if (!is_dir($this->storeDir)) {
            mkdir($this->storeDir, 0775, true);
        }
        $payload = json_encode([
            'openid' => $openid,
            'ticket_hash' => hash('sha256', $ticket),
            'ts' => $ts,
            'sig_hash' => hash('sha256', $sig),
            'expires_at' => $expiresAt,
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents($this->storeDir . '/' . $ticket . '.json', $payload);
    }

    private function hmac(string $ticket, string $ts): string
    {
        return hash_hmac('sha256', $ticket . '|' . $ts, 'unit-dashboard-ticket-secret');
    }

    public function testSignatureFormulaIsHmacOverTicketAndTimestamp(): void
    {
        $query = DashboardTicket::sign('oAdminSig');
        parse_str($query, $ticket);

        self::assertSame(
            $this->hmac((string) $ticket['dt_k'], (string) $ticket['dt_t']),
            (string) $ticket['dt_s'],
            '签名必须是 HMAC-SHA256(ticket|ts, secret)'
        );
    }

    public function testTicketMustBeExactly32HexChars(): void
    {
        $good = str_repeat('a', 32);
        foreach (['zz' . $good, $good . 'zz', $good . ' '] as $bad) {
            $ts = (string) time();
            $sig = $this->hmac($bad, $ts);
            $this->writeTicketFile($bad, 'oAdminFormat', $ts, $sig, time() + 300);

            self::assertSame('', DashboardTicket::verifyTicket($bad, $ts, $sig), "畸形 ticket {$bad} 必须被拒");
        }
    }

    public function testTimestampWithLeadingZeroStillVerifies(): void
    {
        $query = DashboardTicket::sign('oAdminTs');
        parse_str($query, $ticket);

        self::assertSame('oAdminTs', DashboardTicket::verifyTicket(
            (string) $ticket['dt_k'],
            '0' . (string) $ticket['dt_t'],
            (string) $ticket['dt_s']
        ), '前导零时间戳必须按整数语义参与校验');
    }

    public function testTicketAtExactTtlBoundaryStillVerifies(): void
    {
        $ts = (string) (time() - 300); // 恰好 TTL 秒
        $ticket = str_repeat('b', 32);
        $sig = $this->hmac($ticket, $ts);
        $this->writeTicketFile($ticket, 'oAdminTtl', $ts, $sig, time() + 300);

        self::assertSame('oAdminTtl', DashboardTicket::verifyTicket($ticket, $ts, $sig), 'TTL 边界（恰好 300 秒）不得判过期');
    }

    public function testExpiredTimestampIsRejectedEvenWithValidSignature(): void
    {
        $ts = (string) (time() - 301);
        $ticket = str_repeat('d', 32);
        $sig = $this->hmac($ticket, $ts);
        $this->writeTicketFile($ticket, 'oAdminOld', $ts, $sig, time() + 300);

        self::assertSame('', DashboardTicket::verifyTicket($ticket, $ts, $sig));
    }

    public function testPayloadExpiresAtMustBeIntegerLike(): void
    {
        $ts = (string) time();
        $ticket = str_repeat('e', 32);
        $sig = $this->hmac($ticket, $ts);
        $this->writeTicketFile($ticket, 'oAdminExp', $ts, $sig, 'abc');

        self::assertSame('', DashboardTicket::verifyTicket($ticket, $ts, $sig), '非数值 expires_at 必须判过期');
    }

    public function testPayloadExpiresAtBoundaryNowIsAccepted(): void
    {
        $ts = (string) time();
        $ticket = str_repeat('f', 32);
        $sig = $this->hmac($ticket, $ts);
        $this->writeTicketFile($ticket, 'oAdminEdge', $ts, $sig, time());

        self::assertSame('oAdminEdge', DashboardTicket::verifyTicket($ticket, $ts, $sig), 'expires_at == now 仍应有效（仅严格小于才过期）');
    }

    public function testSignPrunesStaleTicketFiles(): void
    {
        if (!is_dir($this->storeDir)) {
            mkdir($this->storeDir, 0775, true);
        }
        $stale = $this->storeDir . '/stale_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($stale, '{}');
        touch($stale, time() - 400);

        $query = DashboardTicket::sign('oAdminPrune');

        self::assertNotSame('', $query);
        self::assertFileDoesNotExist($stale, '过期 ticket 文件必须在签发时被清理');
    }

    public function testStoreDirIsCreatedAndUsableWhenMissing(): void
    {
        $this->clearStore();
        if (is_dir($this->storeDir)) {
            foreach (glob($this->storeDir . '/.*') ?: [] as $dotfile) {
                if (is_file($dotfile)) {
                    @unlink($dotfile);
                }
            }
            @rmdir($this->storeDir);
        }
        $oldUmask = umask(0);
        try {
            // Docker Desktop 文件共享会把 mkdir 的 mode 归一化（0775 → 0755），
            // 该环境下 mode 断言恒红。先在同挂载点（APP_ROOT 下）探测，不支持则跳过。
            // POSIX 真值由 composer ci → tools/ci-php74-docker.sh 在容器 /tmp 跑
            // tools/assert-posix-mkdir-0775.php（不走本挂载点）。
            // POSIX 真路径由 composer ci → tools/ci-php74-docker.sh 在容器 /tmp 跑
            // tools/assert-posix-mkdir-0775.php，不依赖本测试在 Darwin 挂载上通过。
            $probe = wxc_test_rate_limit_dir() . '.perm_probe_' . bin2hex(random_bytes(4));
            @mkdir($probe, 0775);
            $modeHolds = is_dir($probe) && (fileperms($probe) & 0777) === 0775;
            @rmdir($probe);
            if (!$modeHolds) {
                self::markTestSkipped('当前挂载文件系统不保留 mkdir mode，无法断言 0775');
            }

            $query = DashboardTicket::sign('oAdminPerm');
            self::assertNotSame('', $query, 'store 目录缺失时 sign 必须自建目录并出票');
            self::assertDirectoryExists($this->storeDir);
            clearstatcache(true, $this->storeDir);
            self::assertSame(0775, fileperms($this->storeDir) & 0777);
        } finally {
            umask($oldUmask);
        }
    }

    private function clearStore(): void
    {
        if (!is_dir($this->storeDir)) {
            return;
        }
        foreach (glob($this->storeDir . '/*') ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}

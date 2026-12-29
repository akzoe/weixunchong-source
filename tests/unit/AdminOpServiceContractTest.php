<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminOpServiceContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    private string $sandbox = '';

    protected function setUp(): void
    {
        $this->sandbox = self::REPO_ROOT . '/tmp/admin-security-' . bin2hex(random_bytes(6));
        foreach ([
            $this->sandbox . '/core/modules/AdminSecurity',
            $this->sandbox . '/core/modules/LogPrivacy',
            $this->sandbox . '/logs',
        ] as $directory) {
            self::assertTrue(mkdir($directory, 0777, true) || is_dir($directory));
        }

        self::assertTrue(copy(
            self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php',
            $this->sandbox . '/core/modules/AdminSecurity/DashboardConfig.php'
        ));
        self::assertTrue(copy(
            self::REPO_ROOT . '/core/modules/AdminSecurity/AdminActor.php',
            $this->sandbox . '/core/modules/AdminSecurity/AdminActor.php'
        ));
        self::assertTrue(copy(
            self::REPO_ROOT . '/core/modules/AdminSecurity/AdminOpService.php',
            $this->sandbox . '/core/modules/AdminSecurity/AdminOpService.php'
        ));
        self::assertTrue(copy(
            self::REPO_ROOT . '/core/modules/LogPrivacy/LogSanitizer.php',
            $this->sandbox . '/core/modules/LogPrivacy/LogSanitizer.php'
        ));
    }

    protected function tearDown(): void
    {
        if ($this->sandbox !== '' && is_dir($this->sandbox)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->sandbox, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->sandbox);
        }
    }

    public function testLogWritesRedactedEntryAtTheApplicationRootAndPrunesExpiredAuditFiles(): void
    {
        $oldLog = $this->sandbox . '/logs/admin_audit_2000-01-01.log';
        file_put_contents($oldLog, "expired\n");
        touch($oldLog, time() - (91 * 86400));

        $target = "NOTE:first-line\r\nsecond-line\t PHONE:13800138000 openid=oAbCdEfGhIjKlMn0123 sec_password=hunter2 "
            . 'access_token=token-value api_key=key-value client_secret=secret-value '
            . 'password_hash=hash-value ?dt_k=abcdef12 tx=420000000020260528000001';
        $result = $this->runLogger('refund_review', $target, 'admin@example.com', '203.0.113.10');

        self::assertSame(0, $result['exit'], $result['output']);
        $currentLog = $this->currentLog();
        self::assertFileExists($currentLog, 'audit log must remain under the application-root logs directory');
        self::assertFileDoesNotExist($oldLog, 'audit logs older than 90 days must be pruned on the first write');

        $entry = (string) file_get_contents($currentLog);
        self::assertStringContainsString('ACTION:refund_review', $entry);
        self::assertSame(1, substr_count($entry, "\n"), 'control characters must not inject additional audit lines');
        self::assertStringNotContainsString("\r", $entry);
        self::assertStringNotContainsString("\t", $entry);
        foreach ([
            '13800138000',
            'oAbCdEfGhIjKlMn0123',
            'hunter2',
            'token-value',
            'key-value',
            'secret-value',
            'hash-value',
            'abcdef12',
            '420000000020260528000001',
            'admin@example.com',
            '203.0.113.10',
        ] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $entry, 'audit logs must not retain sensitive input');
        }
        foreach (['sec_password=[redacted]', 'access_token=[redacted]', 'api_key=[redacted]', 'client_secret=[redacted]', 'password_hash=[redacted]', 'dt_k=[redacted]'] as $redaction) {
            self::assertStringContainsString($redaction, $entry);
        }
    }

    public function testConcurrentAppendWaitsForTheAuditFileLock(): void
    {
        $logFile = $this->currentLog();
        $handle = fopen($logFile, 'c+');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX));

        $probeLines = [];
        $probeExit = 0;
        exec(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
                '$h=fopen(' . var_export($logFile, true) . ',"c+");'
                . 'echo flock($h, LOCK_EX | LOCK_NB) ? "got" : "blocked";'
                . 'fclose($h);'
            ),
            $probeLines,
            $probeExit
        );
        if ($probeExit !== 0 || implode('', $probeLines) !== 'blocked') {
            flock($handle, LOCK_UN);
            fclose($handle);
            self::markTestSkipped('filesystem does not serialize flock across processes');
        }

        $pipes = [];
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($this->loggerCode('locked_append', 'lock-marker', 'lock-admin', '198.51.100.4')),
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            self::REPO_ROOT
        );
        self::assertIsResource($process);

        try {
            usleep(200000);
            $status = proc_get_status($process);
            self::assertTrue($status['running'], 'AdminOpService::log must wait while another writer holds LOCK_EX');
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        }

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('TARGET:lock-marker', (string) file_get_contents($logFile));
    }

    public function testTicketActorIsStableScopedAndNeverExposesRawOpenid(): void
    {
        $actorPath = self::REPO_ROOT . '/core/modules/AdminSecurity/AdminActor.php';
        self::assertFileExists($actorPath);
        require_once $actorPath;

        $openid = 'oTicketAdminSensitiveOpenid123';
        $_SESSION = [];
        $first = AdminActor::establishTicket($openid);
        $second = AdminActor::establishTicket($openid);

        self::assertSame($first, $second);
        self::assertMatchesRegularExpression('/^ticket:[a-f0-9]{24}$/', $first);
        self::assertStringNotContainsString($openid, $first);
        self::assertNotSame($first, AdminActor::establishTicket('oDifferentTicketAdmin987654321'));
        AdminActor::establishTicket($openid);
        self::assertSame($first, AdminActor::current());

        $_SESSION = [
            'admin_auth_mode' => 'ticket',
            'admin_openid' => $openid,
        ];
        self::assertSame($first, AdminActor::current(), '旧 ticket session 应升级为同一 actor');
    }

    public function testAuthorizationProofIsShortLivedPurposeBoundAndSingleUse(): void
    {
        $configPath = $this->sandbox . '/dashboard-config.php';
        file_put_contents($configPath, "<?php return ['auth' => ['secondary_password_hash' => 'proof-test-secret']];");
        $code = 'putenv(' . var_export('DASHBOARD_CONFIG_PATH=' . $configPath, true) . ');'
            . '$_SESSION = ['
            . var_export('admin_username', true) . ' => ' . var_export('proof-admin', true) . ','
            . var_export('admin_role', true) . ' => ' . var_export('admin', true) . '];'
            . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/AdminOpService.php', true) . ';'
            . '$issued = AdminOpService::issueAuthorizationProof(' . var_export('compensation_execute', true) . ', 30, 1000);'
            . '$wrong = AdminOpService::consumeAuthorizationProof($issued[' . var_export('proof', true) . '], ' . var_export('refund_approve', true) . ', 1001);'
            . '$valid = AdminOpService::consumeAuthorizationProof($issued[' . var_export('proof', true) . '], ' . var_export('compensation_execute', true) . ', 1001);'
            . '$replay = AdminOpService::consumeAuthorizationProof($issued[' . var_export('proof', true) . '], ' . var_export('compensation_execute', true) . ', 1001);'
            . '$expiredIssued = AdminOpService::issueAuthorizationProof(' . var_export('compensation_execute', true) . ', 30, 2000);'
            . '$expired = AdminOpService::consumeAuthorizationProof($expiredIssued[' . var_export('proof', true) . '], ' . var_export('compensation_execute', true) . ', 2031);'
            . 'echo json_encode(['
            . var_export('issued', true) . ' => $issued,'
            . var_export('wrong', true) . ' => $wrong,'
            . var_export('valid', true) . ' => $valid,'
            . var_export('replay', true) . ' => $replay,'
            . var_export('expired', true) . ' => $expired]);';

        $lines = [];
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
        $result = json_decode(implode("\n", $lines), true);
        self::assertIsArray($result);
        self::assertNotEmpty($result['issued']['proof']);
        self::assertSame('compensation_execute', $result['issued']['purpose']);
        self::assertSame(1030, $result['issued']['expires_at']);
        self::assertSame(['valid' => false, 'reason' => 'purpose_mismatch'], $result['wrong']);
        self::assertSame(['valid' => true, 'reason' => 'authorized'], $result['valid']);
        self::assertSame(['valid' => false, 'reason' => 'proof_replayed'], $result['replay']);
        self::assertSame(['valid' => false, 'reason' => 'proof_expired'], $result['expired']);
    }

    public function testAuthorizationProofCannotCrossAdminSession(): void
    {
        $configPath = $this->sandbox . '/dashboard-config-cross-session.php';
        file_put_contents($configPath, "<?php return ['auth' => ['secondary_password_hash' => 'proof-test-secret']];");
        $code = 'putenv(' . var_export('DASHBOARD_CONFIG_PATH=' . $configPath, true) . ');'
            . '$_SESSION = [' . var_export('admin_username', true) . ' => ' . var_export('first-admin', true) . ', '
            . var_export('admin_role', true) . ' => ' . var_export('admin', true) . '];'
            . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/AdminOpService.php', true) . ';'
            . '$issued = AdminOpService::issueAuthorizationProof(' . var_export('compensation_execute', true) . ', 30, 1000);'
            . '$_SESSION[' . var_export('admin_username', true) . '] = ' . var_export('second-admin', true) . ';'
            . '$result = AdminOpService::consumeAuthorizationProof($issued[' . var_export('proof', true) . '], ' . var_export('compensation_execute', true) . ', 1001);'
            . 'echo json_encode($result);';

        $lines = [];
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertSame(
            ['valid' => false, 'reason' => 'proof_invalid'],
            json_decode(implode("\n", $lines), true)
        );
    }

    public function testCompensationSnapshotRejectsCandidateOrAmountDrift(): void
    {
        $configPath = $this->sandbox . '/dashboard-config-snapshot.php';
        file_put_contents($configPath, "<?php return ['auth' => ['secondary_password_hash' => 'snapshot-test-secret']];");
        $code = 'putenv(' . var_export('DASHBOARD_CONFIG_PATH=' . $configPath, true) . ');'
            . '$_SESSION = [' . var_export('admin_username', true) . ' => ' . var_export('snapshot-admin', true) . ', '
            . var_export('admin_role', true) . ' => ' . var_export('admin', true) . '];'
            . 'require ' . var_export(self::REPO_ROOT . '/core/modules/AdminCompensation/AdminCompensation.php', true) . ';'
            . '$confirmed = [[' . var_export('id', true) . ' => 7, ' . var_export('voucher_code', true) . ' => ' . var_export('V7', true) . ', ' . var_export('price', true) . ' => 12.30, ' . var_export('status', true) . ' => ' . var_export('expired', true) . ']];'
            . '$snapshot = AdminCompensation::confirmableSnapshot($confirmed, 30, 1000);'
            . '$same = AdminCompensation::verifySnapshot($snapshot[' . var_export('scope_token', true) . '], $confirmed, 1001);'
            . '$candidateDrift = AdminCompensation::verifySnapshot($snapshot[' . var_export('scope_token', true) . '], [[' . var_export('id', true) . ' => 8, ' . var_export('voucher_code', true) . ' => ' . var_export('V8', true) . ', ' . var_export('price', true) . ' => 12.30, ' . var_export('status', true) . ' => ' . var_export('expired', true) . ']], 1001);'
            . '$amountDrift = AdminCompensation::verifySnapshot($snapshot[' . var_export('scope_token', true) . '], [[' . var_export('id', true) . ' => 7, ' . var_export('voucher_code', true) . ' => ' . var_export('V7', true) . ', ' . var_export('price', true) . ' => 12.31, ' . var_export('status', true) . ' => ' . var_export('expired', true) . ']], 1001);'
            . 'echo json_encode([' . var_export('snapshot', true) . ' => $snapshot, ' . var_export('same', true) . ' => $same, ' . var_export('candidateDrift', true) . ' => $candidateDrift, ' . var_export('amountDrift', true) . ' => $amountDrift]);';

        $lines = [];
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
        $result = json_decode(implode("\n", $lines), true);
        self::assertIsArray($result);
        self::assertSame(1, $result['snapshot']['selected_count']);
        self::assertSame(12.3, $result['snapshot']['selected_amount']);
        self::assertNotEmpty($result['snapshot']['scope_token']);
        self::assertSame(['valid' => true, 'reason' => 'snapshot_matches'], $result['same']);
        self::assertSame(['valid' => false, 'reason' => 'scope_drift'], $result['candidateDrift']);
        self::assertSame(['valid' => false, 'reason' => 'scope_drift'], $result['amountDrift']);
    }

    public function testLiveAuthorizationProofConsumeCoversRejectAndSuccessPaths(): void
    {
        require_once self::REPO_ROOT . '/core/modules/AdminSecurity/AdminOpService.php';

        $previousPath = (string) getenv('DASHBOARD_CONFIG_PATH');
        $previousSession = $_SESSION ?? [];
        $configPath = $this->sandbox . '/dashboard-config-live-proof.php';
        file_put_contents($configPath, "<?php return ['auth' => ['secondary_password_hash' => 'live-proof-secret']];");
        putenv('DASHBOARD_CONFIG_PATH=' . $configPath);
        DashboardConfig::reload();
        $_SESSION = [
            'admin_username' => 'live-proof-admin',
            'admin_role' => 'admin',
        ];

        try {
            self::assertSame(
                ['valid' => false, 'reason' => 'purpose_invalid'],
                AdminOpService::consumeAuthorizationProof('x', 'NO')
            );
            self::assertSame(
                ['valid' => false, 'reason' => 'proof_invalid'],
                AdminOpService::consumeAuthorizationProof('!!!', 'compensation_execute')
            );
            self::assertSame(
                ['valid' => false, 'reason' => 'proof_invalid'],
                AdminOpService::consumeAuthorizationProof(
                    rtrim(strtr(base64_encode('only|three|parts'), '+/', '-_'), '='),
                    'compensation_execute'
                )
            );

            $issued = AdminOpService::issueAuthorizationProof('compensation_execute', 30, 1000);
            self::assertSame(
                ['valid' => false, 'reason' => 'purpose_mismatch'],
                AdminOpService::consumeAuthorizationProof($issued['proof'], 'refund_approve', 1001)
            );
            self::assertSame(
                ['valid' => true, 'reason' => 'authorized'],
                AdminOpService::consumeAuthorizationProof($issued['proof'], 'compensation_execute', 1001)
            );
            self::assertSame(
                ['valid' => false, 'reason' => 'proof_replayed'],
                AdminOpService::consumeAuthorizationProof($issued['proof'], 'compensation_execute', 1001)
            );

            $expiredIssued = AdminOpService::issueAuthorizationProof('compensation_execute', 30, 2000);
            self::assertSame(
                ['valid' => false, 'reason' => 'proof_expired'],
                AdminOpService::consumeAuthorizationProof($expiredIssued['proof'], 'compensation_execute', 2031)
            );

            $mismatchIssued = AdminOpService::issueAuthorizationProof('compensation_execute', 30, 3000);
            $decoded = base64_decode(strtr($mismatchIssued['proof'], '-_', '+/'), true);
            self::assertIsString($decoded);
            $parts = explode('|', $decoded);
            $nonce = $parts[2] ?? '';
            $_SESSION['admin_authorization_proofs'][$nonce]['purpose'] = 'refund_approve';
            self::assertSame(
                ['valid' => false, 'reason' => 'purpose_mismatch'],
                AdminOpService::consumeAuthorizationProof($mismatchIssued['proof'], 'compensation_execute', 3001)
            );
        } finally {
            $_SESSION = $previousSession;
            if ($previousPath !== '') {
                putenv('DASHBOARD_CONFIG_PATH=' . $previousPath);
            } else {
                putenv('DASHBOARD_CONFIG_PATH');
            }
            DashboardConfig::reload();
        }
    }

    /**
     * 二级密码校验必须 fail-closed：
     *   - 未配置 secondary_password_hash（缺失或空串）时永远 false，不得 fail-open；
     *   - 配置了 hash 时按 password_verify 判定，错密码 false、对密码 true。
     */
    public function testSecondaryPasswordVerificationFailsClosed(): void
    {
        foreach (['missing' => '', 'empty' => ''] as $label => $hashLine) {
            $configPath = $this->sandbox . '/dashboard-config-secpw-' . $label . '.php';
            if ($label === 'missing') {
                file_put_contents($configPath, "<?php return ['auth' => []];");
            } else {
                file_put_contents($configPath, "<?php return ['auth' => ['secondary_password_hash' => '']];");
            }
            $code = 'putenv(' . var_export('DASHBOARD_CONFIG_PATH=' . $configPath, true) . ');'
                . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/DashboardConfig.php', true) . ';'
                . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/AdminOpService.php', true) . ';'
                . 'echo json_encode(AdminOpService::verifySecondaryPassword("anything"));';

            $lines = [];
            $exit = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $exit);
            self::assertSame(0, $exit, implode("\n", $lines));
            self::assertSame('false', implode("\n", $lines), "hash {$label} 时二级密码校验必须拒绝（fail-closed）");
        }

        $configPath = $this->sandbox . '/dashboard-config-secpw-set.php';
        file_put_contents(
            $configPath,
            "<?php return ['auth' => ['secondary_password_hash' => " . var_export(password_hash('correct-horse', PASSWORD_DEFAULT), true) . "]];"
        );
        $code = 'putenv(' . var_export('DASHBOARD_CONFIG_PATH=' . $configPath, true) . ');'
            . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/DashboardConfig.php', true) . ';'
            . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/AdminOpService.php', true) . ';'
            . 'echo json_encode([AdminOpService::verifySecondaryPassword("wrong"), AdminOpService::verifySecondaryPassword("correct-horse")]);';

        $lines = [];
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertSame('[false,true]', implode("\n", $lines), '配置了 hash 时须按 password_verify 判定');
    }

    /** 审计日志的 IP 字段必须是真实 REMOTE_ADDR 的稳定哈希，而非固定回退值。 */
    public function testLogHashesTheActualRemoteAddr(): void
    {
        require_once self::REPO_ROOT . '/core/modules/LogPrivacy/LogSanitizer.php';

        $result = $this->runLogger('refund_review', 'TARGET:ip-probe', 'admin@example.com', '203.0.113.10');

        self::assertSame(0, $result['exit'], $result['output']);
        $entry = (string) file_get_contents($this->currentLog());
        self::assertStringContainsString('IP:' . LogSanitizer::stableHash('203.0.113.10'), $entry);
        self::assertStringNotContainsString('IP:' . LogSanitizer::stableHash('0.0.0.0'), $entry);
    }

    /** @return array{exit: int, output: string} */
    private function runLogger(string $action, string $target, string $admin, string $ip): array
    {
        $lines = [];
        $exit = 0;
        exec(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($this->loggerCode($action, $target, $admin, $ip)) . ' 2>&1',
            $lines,
            $exit
        );

        return ['exit' => $exit, 'output' => implode("\n", $lines)];
    }

    private function loggerCode(string $action, string $target, string $admin, string $ip): string
    {
        return 'date_default_timezone_set(' . var_export(date_default_timezone_get(), true) . ');'
            . '$_SESSION = [' . var_export('admin_username', true) . ' => ' . var_export($admin, true) . '];'
            . '$_SERVER[' . var_export('REMOTE_ADDR', true) . '] = ' . var_export($ip, true) . ';'
            . 'require ' . var_export($this->sandbox . '/core/modules/AdminSecurity/AdminOpService.php', true) . ';'
            . 'AdminOpService::log(' . var_export($action, true) . ', ' . var_export($target, true) . ');';
    }

    private function currentLog(): string
    {
        return $this->sandbox . '/logs/admin_audit_' . date('Y-m-d') . '.log';
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php';
require_once APP_ROOT . '/core/modules/AdminCompensation/AdminCompensation.php';
require_once APP_ROOT . '/core/modules/AdminSecurity/AdminOpService.php';

/**
 * AdminCompensationRefunds 刻画性覆盖测试：批量补偿退款 Phase A/B/C。
 *
 * 覆盖：候选装载（canonical 9 槽 + 未知渠道 1 槽轮转 + 二段补齐）、scope 快照、
 * review 成功/异常、executeConfirmed scope 校验（漂移/过期/非法）、空批次、
 * Phase A 软锁全部跳过/失败分类（状态漂移、不支持渠道 quarantine 插/更、
 * 在途退款、终态同号复用、金额校验、卡券状态机）、Phase B/C outcome 全映射
 * （unknown/evidence_locked/invariant/success 终态与非终态/manual_review/
 * deferred/error）以及审计写边界。
 *
 * 不可达分支说明：
 *  - validateRefundAmount() 的「退款金额超过批量上限」：批量上限恒等于
 *    单笔上限 × REFUND_BATCH_MAX_SIZE，候选又最多 10 条且每条必先过单笔上限，
 *    累计永远 ≤ 批量上限，该 return 不可达（除非上游先绕过单笔校验）。
 *  - loadUnknownRefundCandidates() 的 limit<=0 早退：唯一调用点恒传 1。
 *  - assertVoucherFieldsMatch() 的非法列名分支与 expectedValue===null 分支：
 *    唯一调用点恒传 ['wx_refund_id' => $refundNo]（合法列名、非空值）。
 *  - executeConfirmed() 顶层 catch 仅兜底基础设施异常；本文件用非数组查询结果触发。
 */
final class AdminCompensationRefundsCoverageTest extends TestCase
{
    private string $configDir;
    private string $logDir;
    private $previousConfigPath;
    private $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . APP_ROOT . '/tests/integration/fixtures/dashboard_config_test.php');
        DashboardConfig::reload();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnv, [
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
        ]));
        $_SESSION = [
            'admin_username' => 'cov-admin',
            'admin_openid' => 'oCOV_ADMIN',
            'admin_role' => 'admin',
        ];
        // ConfigLoader 指向临时 plans 配置：单笔上限 198、批量上限 1980
        $this->configDir = sys_get_temp_dir() . '/wxc_comp_cfg_' . getmypid();
        if (!is_dir($this->configDir)) {
            mkdir($this->configDir, 0755, true);
        }
        file_put_contents($this->configDir . '/plans.php', '<?php return ["A" => ["price" => 138], "B" => ["price" => 198]];');
        ConfigLoader::init($this->configDir);
        ConfigLoader::clear();
        $this->logDir = sys_get_temp_dir() . '/wxc_comp_logs_' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
        Logger::setLogDir($this->logDir);
    }

    protected function tearDown(): void
    {
        ConfigLoader::init();
        ConfigLoader::clear();
        Logger::reset();
        array_map('unlink', glob($this->logDir . '/*.log') ?: []);
        @rmdir($this->logDir);
        @unlink($this->configDir . '/plans.php');
        @rmdir($this->configDir);
        EnvConfig::setForTesting($this->previousEnv);
        if ($this->previousConfigPath === false) {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        }
        DashboardConfig::reload();
        $_SESSION = [];
        parent::tearDown();
    }

    /** @param array<string,mixed> $overrides */
    private function candidate(array $overrides = []): array
    {
        return array_merge([
            'id' => 71,
            'voucher_code' => 'VC-COV-1',
            'user_openid' => 'oUSER1',
            'price' => 138.00,
            'status' => 'expired',
            'wx_transaction_id' => 'WX-TX-1',
            'wx_refund_id' => '',
            'user_phone' => '13800000000',
            'payment_channel' => 'wechat',
            'out_trade_no' => 'OT-1',
        ], $overrides);
    }

    /**
     * @param array<int,array<string,mixed>> $canonical
     * @param array<int,array<string,mixed>> $unknown
     */
    private function db(array $canonical = [], array $unknown = []): CompRefundCoverageDb
    {
        $stub = new CompRefundCoverageDb();
        $stub->canonicalRows = $canonical;
        $stub->unknownRows = $unknown;
        foreach ($canonical as $row) {
            $stub->lockRows[(int) $row['id']] = $row;
        }
        foreach ($unknown as $row) {
            $stub->lockRows[(int) $row['id']] = $row;
        }
        return $stub;
    }

    /**
     * @param array<int,array<string,mixed>> $candidates 与 fake 返回完全一致的候选
     */
    private function scopeToken(array $candidates): string
    {
        return AdminCompensation::confirmableSnapshot($candidates)['scope_token'];
    }

    /**
     * @param array<int,RefundExecutionResult|Throwable|callable> $queue
     */
    private function execStub(array $queue): CompRefundExecStub
    {
        return new CompRefundExecStub($queue);
    }

    private function execResult(string $outcome, array $opts = []): RefundExecutionResult
    {
        return new RefundExecutionResult(
            $opts['success'] ?? false,
            $opts['message'] ?? ('msg-' . $outcome),
            $outcome,
            $opts['refund_no'] ?? 'RF-X',
            $opts['deferred'] ?? false,
            $opts['terminal'] ?? false
        );
    }

    private function auditTail(string $before): string
    {
        $file = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        return is_file($file) ? substr((string) file_get_contents($file), strlen($before)) : '';
    }

    private function auditNow(): string
    {
        $file = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    // ============ plan() / review() ============

    public function testPlanLoadsCanonicalAndUnknownCandidatesWithRotation(): void
    {
        $db = $this->db(
            [$this->candidate()],
            [$this->candidate(['id' => 90, 'voucher_code' => 'VC-UNK', 'payment_channel' => 'unionpay'])]
        );

        $plan = (new AdminCompensationRefunds($db, $this->execStub([])))->plan([
            'expired_count' => 5, 'expired_amount' => 690.00,
        ]);

        self::assertCount(2, $plan['candidates'], 'canonical 与未知渠道候选必须合并');
        self::assertSame('expired', $plan['scope']['status']);
        self::assertSame(10, $plan['scope']['batch_limit']);
        self::assertSame(5, $plan['scope']['eligible_count']);
        self::assertSame(690.0, $plan['scope']['eligible_amount']);
        self::assertSame(2, $plan['scope']['selected_count']);
        self::assertSame(276.0, $plan['scope']['selected_amount']);
        self::assertSame(['VC-COV-1', 'VC-UNK'], $plan['scope']['voucher_codes']);
        // 未知渠道为独立槽位：两条不同 SQL 都出现
        $queries = array_column($db->queries, 'sql');
        self::assertCount(2, $queries);
        self::assertStringContainsString('wx_refund_channel_quarantines', $queries[1]);
    }

    public function testPlanBackfillsCanonicalSlotsWhenNoUnknownCandidates(): void
    {
        // 未知渠道为空且 canonical 未满 10 → 用 offset 二次补齐
        $rows = [];
        for ($i = 1; $i <= 9; $i++) {
            $rows[] = $this->candidate(['id' => 70 + $i, 'voucher_code' => 'VC-' . $i]);
        }
        $db = $this->db($rows, []);
        // 第二段查询返回第 10 条
        $db->extraCanonical = [$this->candidate(['id' => 99, 'voucher_code' => 'VC-10'])];

        $plan = (new AdminCompensationRefunds($db, $this->execStub([])))->plan([]);

        self::assertSame(10, $plan['scope']['selected_count']);
        $queries = array_column($db->queries, 'sql');
        self::assertCount(3, $queries, '第一段 canonical + unknown + 第二段补齐');
        self::assertStringContainsString('OFFSET 9', $queries[2]);
    }

    public function testPlanKeepsNineCanonicalSlotsWhenUnknownOccupiesOne(): void
    {
        $rows = [];
        for ($i = 1; $i <= 9; $i++) {
            $rows[] = $this->candidate(['id' => 70 + $i, 'voucher_code' => 'VC-' . $i]);
        }
        $db = $this->db($rows, [$this->candidate(['id' => 88, 'voucher_code' => 'VC-UNK'])]);
        // 若误触发第二段补齐也不应发生：unknown 非空时跳过
        $db->extraCanonical = [$this->candidate(['id' => 99, 'voucher_code' => 'VC-SHOULD-NOT-LOAD'])];

        $plan = (new AdminCompensationRefunds($db, $this->execStub([])))->plan([]);

        self::assertSame(10, $plan['scope']['selected_count']);
        self::assertCount(2, $db->queries, 'unknown 占位时不得二次查询 canonical');
        self::assertNotContains('VC-SHOULD-NOT-LOAD', $plan['scope']['voucher_codes']);
    }

    public function testPlanThrowsWhenCandidateQueryReturnsNonArray(): void
    {
        $db = new CompRefundCoverageDb();
        $db->allOverride = 'not-an-array';

        $this->expectException(RuntimeException::class);
        (new AdminCompensationRefunds($db, $this->execStub([])))->plan([]);
    }

    public function testPlanThrowsWhenUnknownCandidateQueryReturnsNonArray(): void
    {
        // canonical 正常、unknown 查询返回非数组 → 专用异常
        $db = new CompRefundCoverageDb();
        $db->canonicalRows = [];
        $db->allOverride = function (string $sql) {
            return strpos($sql, 'wx_refund_channel_quarantines') !== false ? 'broken' : [];
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unknown refund candidate query returned no result');
        (new AdminCompensationRefunds($db, $this->execStub([])))->plan([]);
    }

    public function testReviewFallsBackToLoadAggregateWhenEmpty(): void
    {
        $db = $this->db([$this->candidate()], []);
        $db->aggregateRow = [
            'pending_count' => '3', 'pending_amount' => '414.00',
            'expired_count' => '1', 'expired_amount' => '138.00',
            'today_count' => '2', 'today_amount' => '276.00',
        ];

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))->review();

        self::assertSame(200, $result['status']);
        self::assertSame(['count' => 3, 'amount' => 414.0], $result['payload']['stats']['pending_refund']);
        self::assertSame(['count' => 1, 'amount' => 138.0], $result['payload']['stats']['expired_retry']);
        self::assertSame(['count' => 2, 'amount' => 276.0], $result['payload']['stats']['today_refunded']);
        // aggregate 查询确实发生（getRow 非 strict 路径）
        self::assertNotEmpty($db->queries);
        $aggregateQueries = array_filter($db->queries, function ($q) {
            return strpos($q['sql'], 'SUM(CASE WHEN status') !== false;
        });
        self::assertNotEmpty($aggregateQueries);
    }

    public function testReviewReturns500WhenAggregateQueryFails(): void
    {
        $db = new CompRefundCoverageDb();
        $db->rowProviderOverride = function (): void {
            throw new RuntimeException('db down');
        };

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))->review();

        self::assertSame(500, $result['status']);
        self::assertFalse($result['payload']['success']);
        self::assertSame('查询失败，请稍后重试', $result['payload']['message']);
    }

    // ============ executeConfirmed：scope 与空批次 ============

    public function testExecuteConfirmedRejectsMalformedToken(): void
    {
        $db = $this->db([$this->candidate()], []);
        $before = $this->auditNow();

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed('garbage-token', 'cov-admin');

        self::assertSame(409, $result['status']);
        self::assertSame('scope_drift', $result['payload']['outcome']);
        self::assertSame('confirmation_required', $result['payload']['next_state']);
        self::assertStringContainsString('compensation_scope_rejected', $this->auditTail($before));
        self::assertStringContainsString('REASON:scope_invalid', $this->auditTail($before));
    }

    public function testExecuteConfirmedRejectsDriftedScope(): void
    {
        $db = $this->db([$this->candidate()], []);
        $token = $this->scopeToken([$this->candidate(['price' => 137.00])]);
        $before = $this->auditNow();

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($token, 'cov-admin');

        self::assertSame(409, $result['status']);
        self::assertSame('scope_drift', $result['payload']['outcome']);
        self::assertStringContainsString('REASON:scope_drift', $this->auditTail($before));
        self::assertSame([], $db->inserts, '漂移拒绝不得写任何记录');
        self::assertSame([], $db->updates);
    }

    public function testExecuteConfirmedEmptyScopeIsNoOp(): void
    {
        $db = $this->db([], []);
        $token = $this->scopeToken([]);

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($token, 'cov-admin');

        self::assertSame(200, $result['status']);
        self::assertTrue($result['payload']['success']);
        self::assertSame('empty', $result['payload']['next_state']);
        self::assertSame('没有需要退款的卡券', $result['payload']['message']);
        self::assertSame([], $db->updates);
    }

    public function testExecuteConfirmedReturns500WhenPlanThrows(): void
    {
        // 候选查询返回非数组 → plan() 内抛 RuntimeException → 顶层 catch → 500
        $db = new CompRefundCoverageDb();
        $db->allOverride = 'not-an-array';

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed('irrelevant', 'cov-admin');

        self::assertSame(500, $result['status']);
        self::assertSame('failed', $result['payload']['outcome']);
        self::assertSame('unknown', $result['payload']['next_state']);
        self::assertSame('资金结果未确认，请勿立即重复执行', $result['payload']['funds_effect']);
        self::assertSame('operation:manual_refund', $result['payload']['audit_ref']);
    }

    // ============ Phase A 软锁 ============

    public function testPhaseASkipsVoucherWhenLockReturnsNothing(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->lockRows = []; // 锁读消失

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(200, $result['status']);
        self::assertSame(0, $result['payload']['stats']['failed']);
        self::assertSame(1, $result['payload']['stats']['skipped']);
        self::assertSame('skipped', $result['payload']['details'][0]['status']);
        self::assertSame('状态已变更', $result['payload']['details'][0]['message']);
        self::assertSame('刷新退款统计并核对当前卡券状态', $result['payload']['details'][0]['next_step']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->inserts, '跳过不写退款单');
    }

    public function testPhaseASkipsVoucherWithNonRefundableStatus(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['status'] = 'used'; // 锁定后状态已漂移

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame('skipped', $result['payload']['details'][0]['status']);
        self::assertSame('状态已变更', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseAQuarantinesUnsupportedChannelWithoutTouchingRefundState(): void
    {
        $candidate = $this->candidate(['payment_channel' => 'unionpay']);
        $db = $this->db([], [$candidate]); // 走未知渠道槽位
        $db->lockRows[71]['payment_channel'] = 'unionpay';
        $before = $this->auditNow();

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame(0, $result['payload']['stats']['skipped'], 'quarantine 计入 failed 而非 skipped');
        self::assertSame('error', $result['payload']['details'][0]['status']);
        self::assertSame('不支持的退款支付渠道，请人工核对', $result['payload']['details'][0]['message']);
        // quarantine insert：voucher_id/渠道/seen_count=1/review_status=pending
        self::assertCount(1, $db->inserts);
        self::assertSame('wx_refund_channel_quarantines', $db->inserts[0]['table']);
        self::assertSame(71, $db->inserts[0]['data']['voucher_id']);
        self::assertSame('unionpay', $db->inserts[0]['data']['detected_channel']);
        self::assertSame('unsupported_refund_channel', $db->inserts[0]['data']['reason']);
        self::assertSame(1, $db->inserts[0]['data']['seen_count']);
        self::assertSame('pending', $db->inserts[0]['data']['review_status']);
        // 关键：不动卡券状态、不写 wx_refund_requests、commit 落 quarantine
        self::assertSame([], $db->updates);
        self::assertContains('commit', $db->calls);
        self::assertEmpty(array_filter($db->inserts, function ($i) {
            return $i['table'] === 'wx_refund_requests';
        }), '不支持渠道不得写退款单');
    }

    public function testPhaseAQuarantineIncrementsSeenCountOnRepeat(): void
    {
        $candidate = $this->candidate(['payment_channel' => '']);
        $db = $this->db([], [$candidate]);
        $db->lockRows[71]['payment_channel'] = '';
        $db->quarantineRows[71] = ['seen_count' => 3];

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        $quarantineUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_channel_quarantines') {
                $quarantineUpdate = $update;
            }
        }
        self::assertNotNull($quarantineUpdate);
        self::assertSame(4, $quarantineUpdate['data']['seen_count']);
        self::assertNull($quarantineUpdate['data']['detected_channel'], '空渠道存 NULL');
        self::assertSame('voucher_id = ?', $quarantineUpdate['where']);
        self::assertSame([], $db->inserts, '已有 quarantine 行走 update');
    }

    public function testPhaseAQuarantineWithoutVoucherIdFailsAsException(): void
    {
        $candidate = $this->candidate(['payment_channel' => 'unionpay']);
        $db = $this->db([], [$candidate]);
        unset($db->lockRows[71]['id']); // 锁行缺 id → quarantine 抛错 → phaseA catch
        $db->lockRows[71]['payment_channel'] = 'unionpay';

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseASkipsWhenActiveRefundInFlight(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->activeRefundRows[71] = ['id' => 501, 'refund_no' => 'RF-INFLIGHT', 'status' => 'refunding'];

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['skipped']);
        self::assertSame(0, $result['payload']['stats']['failed']);
        $detail = $result['payload']['details'][0];
        self::assertSame('skipped', $detail['status']);
        self::assertSame('退款已在处理中', $detail['message']);
        self::assertSame('RF-INFLIGHT', $detail['refund_no']);
        self::assertSame('后台继续处理；请按退款号复核后再决定是否重试', $detail['next_step']);
        self::assertContains('commit', $db->calls, '在途跳过是 commit 而非 rollback');
        self::assertSame([], $db->inserts);
    }

    public function testPhaseAFailsWhenTerminalCompletedSameRefundExists(): void
    {
        $candidate = $this->candidate(['wx_refund_id' => 'RF-SAME']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['wx_refund_id'] = 'RF-SAME';
        $db->terminalRows[71] = ['id' => 600, 'status' => 'completed'];

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款记录已完成但卡券未同步，请人工核对', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->inserts, '已完成同号记录不得复写');
    }

    public function testPhaseAReusesTerminalFailedRefundRow(): void
    {
        $candidate = $this->candidate(['wx_refund_id' => 'RF-REUSE']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['wx_refund_id'] = 'RF-REUSE';
        $db->terminalRows[71] = ['id' => 610, 'status' => 'failed'];
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true, 'refund_no' => 'RF-REUSE',
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        // 复用 failed 行：update 而非 insert；refundRequestId=610 传入意图
        $refundInserts = array_filter($db->inserts, function ($i) {
            return $i['table'] === 'wx_refund_requests';
        });
        self::assertSame([], array_values($refundInserts), '复用场景不得新插退款单');
        $reuse = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests') {
                $reuse = $update;
            }
        }
        self::assertNotNull($reuse);
        self::assertSame('id = ?', $reuse['where']);
        self::assertSame([610], $reuse['params']);
        self::assertSame('RF-REUSE', $reuse['data']['refund_no']);
        self::assertSame('approved', $reuse['data']['status']);
        self::assertSame(0, $reuse['data']['retry_count']);
        self::assertSame('admin_batch_refund', $reuse['data']['refund_reason']);
        self::assertSame('cov-admin', $reuse['data']['approved_by']);
        self::assertSame(610, $exec->intents[0]->requestId());
        self::assertSame('RF-REUSE', $exec->intents[0]->refundNo());
    }

    public function testPhaseAFailsWhenReuseUpdateLosesRow(): void
    {
        $candidate = $this->candidate(['wx_refund_id' => 'RF-REUSE']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['wx_refund_id'] = 'RF-REUSE';
        $db->terminalRows[71] = ['id' => 610, 'status' => 'failed'];
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_refund_requests' ? 0 : 1;
        };

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseAFailsWhenRefundInsertReturnsZero(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->nextInsertId = 0;

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseARejectsNonPositiveAmount(): void
    {
        // 候选 price 正常（scope 可签名），锁行 price=0 → 金额校验拦截
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['price'] = 0;

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款金额无效', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->inserts);
    }

    public function testPhaseARejectsInfiniteAmount(): void
    {
        // 候选 price 正常（scope 可签名），锁行 price 被灌入超 float 上限字符串
        // → (float)'1e309'=INF → validateRefundAmount 的 is_infinite 拦截
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['price'] = '1e309';

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款金额无效', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], array_values(array_filter($db->inserts, function ($i) {
            return $i['table'] === 'wx_refund_requests';
        })), '无效金额不得写退款单');
    }

    public function testPhaseARejectsAmountAboveSingleMax(): void
    {
        // plans 最高价 198 → 单笔 250 超限
        $candidate = $this->candidate(['price' => 250.00]);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['price'] = 250.00;

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款金额超过单笔上限', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseAUsesFallbackMaxWhenNoPlansConfigured(): void
    {
        // plans 全部无有效 price → fallback 999999.99，单笔 250 通过
        file_put_contents($this->configDir . '/plans.php', '<?php return [];');
        ConfigLoader::clear('plans');
        $candidate = $this->candidate(['price' => 250.00]);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['price'] = 250.00;
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        self::assertSame(250.0, $result['payload']['stats']['total_amount']);
    }

    public function testPhaseAPendingVoucherTransitionsToExpired(): void
    {
        $candidate = $this->candidate(['status' => 'expired']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['status'] = 'pending'; // 候选是 expired 但锁到 pending（临界状态）
        // scope 指纹含 status —— 候选行本身 expired 即可，锁定行状态决定转移分支
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        $voucherUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
        }
        self::assertNotNull($voucherUpdate);
        self::assertSame('expired', $voucherUpdate['data']['status'], 'pending → expired 转移');
        self::assertSame('pending', $voucherUpdate['params'][1] ?? null, 'CAS expected=pending');
        self::assertStringStartsWith('RF', (string) ($voucherUpdate['data']['wx_refund_id'] ?? ''));
    }

    public function testPhaseAExpiredVoucherAttachesRefundIdIdempotently(): void
    {
        // 卡券已带 refund_no → 复用同号；attach CAS 0 → assertVoucherFieldsMatch 复核一致放行
        $candidate = $this->candidate(['wx_refund_id' => 'RF-EXISTING']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['wx_refund_id'] = 'RF-EXISTING';
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $db->assertRows[71] = ['status' => 'expired', 'wx_refund_id' => 'RF-EXISTING'];
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        // attach CAS 已尝试 + assert 回读发生
        $voucherUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
        }
        self::assertNotNull($voucherUpdate);
        self::assertArrayNotHasKey('status', $voucherUpdate['data'], 'expired 重试仅 attach wx_refund_id');
    }

    public function testPhaseAExpiredAttachLossWithDriftFailsAsException(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        // assert 回读 wx_refund_id 与生成 refund_no 不一致 → 抛错
        $db->assertRows[71] = ['status' => 'expired', 'wx_refund_id' => 'RF-OTHER'];

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseAAttachLossWithMissingAssertRowFails(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $db->assertRows[71] = null;

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
    }

    public function testPhaseAAttachLossWithWrongStatusFails(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $db->assertRows[71] = ['status' => 'refunded', 'wx_refund_id' => 'RF-X'];

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
    }

    public function testPhaseAPendingTransitionCasLossFailsAsException(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['status'] = 'pending';
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };

        $result = (new AdminCompensationRefunds($db, $this->execStub([])))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testPhaseAWritesApprovedDeadLetterRecord(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $db->nextInsertId = 777;
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => false,
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        self::assertCount(1, $db->inserts);
        $insert = $db->inserts[0];
        self::assertSame('wx_refund_requests', $insert['table']);
        self::assertSame('approved', $insert['data']['status']);
        self::assertSame(71, $insert['data']['voucher_id']);
        self::assertSame('VC-COV-1', $insert['data']['voucher_code']);
        self::assertSame('oUSER1', $insert['data']['user_openid']);
        self::assertSame('admin_batch_refund', $insert['data']['refund_reason']);
        self::assertSame(138.0, $insert['data']['refund_amount']);
        self::assertSame(0, $insert['data']['retry_count']);
        self::assertNotEmpty($insert['data']['next_retry_at'], '死信行必须排程 cron 接管');
        self::assertStringStartsWith('RF', (string) $insert['data']['refund_no']);
        // 意图字段与上下文一致
        $intent = $exec->intents[0];
        self::assertSame(RefundIntent::BATCH_REFUND, $intent->name());
        self::assertSame(777, $intent->requestId());
        self::assertSame(71, $intent->voucherId());
        self::assertSame('expired', $intent->voucherStatus());
        self::assertSame(138.0, $intent->refundAmount());
        self::assertSame($insert['data']['refund_no'], $intent->refundNo());
    }

    public function testPhaseAReusesExistingRefundNoOnVoucher(): void
    {
        // 卡券已有 wx_refund_id → 复用而非生成新号
        $candidate = $this->candidate(['wx_refund_id' => 'RF-EXISTING']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['wx_refund_id'] = 'RF-EXISTING';
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        self::assertSame('RF-EXISTING', $db->inserts[0]['data']['refund_no']);
        self::assertSame('RF-EXISTING', $exec->intents[0]->refundNo());
    }

    // ============ Phase B/C outcome 映射 ============

    /**
     * @return array{status:int,payload:array}
     */
    private function runBatch(RefundExecutionResult $execResult, array $candidateOverrides = []): array
    {
        $candidate = $this->candidate($candidateOverrides);
        $db = $this->db([$candidate], []);
        $exec = $this->execStub([$execResult]);
        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');
        return [$result, $db, $exec];
    }

    public function testPhaseCExecutionThrowIsDeferredFailure(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $exec = $this->execStub([new RuntimeException('gateway exploded')]);
        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        self::assertSame('deferred', $result['payload']['details'][0]['status']);
        self::assertSame('退款处理异常，请查看日志', $result['payload']['details'][0]['message']);
        self::assertNotEmpty($result['payload']['details'][0]['refund_no']);
    }

    public function testPhaseCDispatchOutcomeUnknownIsManualReviewWithAudit(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $exec = $this->execStub([$this->execResult('dispatch_outcome_unknown', [
            'message' => '渠道结果未知',
        ])]);
        $before = $this->auditNow();

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['failed']);
        $detail = $result['payload']['details'][0];
        self::assertSame('manual-review', $detail['status']);
        self::assertSame('渠道结果未知', $detail['message']);
        self::assertSame('退款渠道结果未知，资金状态待人工核对', $detail['funds_effect']);
        self::assertSame('已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果', $detail['next_step']);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('ACTION:batch_refund_manual_reconciliation', $audit);
        self::assertStringContainsString('OUTCOME:dispatch_outcome_unknown', $audit);
        self::assertSame('attention_required', $result['payload']['next_state']);
    }

    public function testPhaseCExternalSuccessLockedIsManualReviewWithDistinctCopy(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $exec = $this->execStub([$this->execResult('external_success_evidence_locked', [
            'message' => '已有外部成功证据',
        ])]);
        $before = $this->auditNow();

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        $detail = $result['payload']['details'][0];
        self::assertSame('manual-review', $detail['status']);
        self::assertSame('退款已有外部成功证据，本地状态待后台同步', $detail['funds_effect']);
        self::assertSame('已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入', $detail['next_step']);
        self::assertStringContainsString('OUTCOME:external_success_evidence_locked', $this->auditTail($before));
    }

    public function testPhaseCInvariantOutcomesAreDeferredWithAudit(): void
    {
        foreach (['invariant_precondition_mismatch', 'invariant_precondition_unavailable'] as $outcome) {
            $candidate = $this->candidate();
            $db = $this->db([$candidate], []);
            $exec = $this->execStub([$this->execResult($outcome)]);
            $before = $this->auditNow();

            $result = (new AdminCompensationRefunds($db, $exec))
                ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

            $detail = $result['payload']['details'][0];
            self::assertSame('deferred', $detail['status'], $outcome);
            self::assertSame('退款前置校验未通过，后台将自动重试', $detail['message'], $outcome);
            self::assertSame('未调用退款渠道，资金未变化', $detail['funds_effect'], $outcome);
            self::assertSame('后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款', $detail['next_step'], $outcome);
            self::assertStringContainsString('ACTION:batch_refund_precondition_deferred', $this->auditTail($before), $outcome);
        }
    }

    public function testPhaseCGatewaySuccessTerminalAndNonTerminal(): void
    {
        foreach ([[true, 'success'], [false, 'processing']] as [$terminal, $expectedStatus]) {
            $candidate = $this->candidate();
            $db = $this->db([$candidate], []);
            $exec = $this->execStub([$this->execResult('gateway_success_synced', [
                'success' => true, 'terminal' => $terminal, 'message' => '退款ok',
            ])]);
            $before = $this->auditNow();

            $result = (new AdminCompensationRefunds($db, $exec))
                ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

            self::assertSame(1, $result['payload']['stats']['success'], "terminal=$terminal");
            self::assertSame(138.0, $result['payload']['stats']['total_amount']);
            $detail = $result['payload']['details'][0];
            self::assertSame($expectedStatus, $detail['status']);
            self::assertSame(138.0, $detail['amount']);
            $audit = $this->auditTail($before);
            self::assertStringContainsString('ACTION:batch_refund', $audit);
            self::assertStringContainsString('CHANNEL:wechat', $audit);
            self::assertStringContainsString('AMOUNT:138.00', $audit);
        }
    }

    public function testPhaseCSuccessAuditShowsAlipayChannel(): void
    {
        $candidate = $this->candidate(['payment_channel' => 'alipay']);
        $db = $this->db([$candidate], []);
        $db->lockRows[71]['payment_channel'] = 'alipay';
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ])]);
        $before = $this->auditNow();

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame(1, $result['payload']['stats']['success']);
        self::assertStringContainsString('CHANNEL:alipay', $this->auditTail($before));
    }

    public function testPhaseCManualReviewRequiredIsSkipped(): void
    {
        [$result] = $this->runBatch($this->execResult('manual_review_required', [
            'success' => true, 'message' => '需人工审核',
        ]));

        self::assertSame(1, $result['payload']['stats']['skipped']);
        self::assertSame(0, $result['payload']['stats']['failed']);
        $detail = $result['payload']['details'][0];
        self::assertSame('skipped', $detail['status']);
        self::assertSame('需人工审核', $detail['message']);
        self::assertSame('前往支付平台人工处理，并按退款号复核结果', $detail['next_step']);
    }

    public function testPhaseCDeferredOutcomesAreFailed(): void
    {
        $cases = [
            'gateway_exception_deferred' => '支付平台调用异常', // 专用文案
            'gateway_failure_deferred' => 'msg-gateway_failure_deferred',
            'gateway_preflight_deferred' => 'msg-gateway_preflight_deferred',
            'cron_retry_scheduled' => 'msg-cron_retry_scheduled',
            'terminal_sync_deferred' => 'msg-terminal_sync_deferred',
        ];
        foreach ($cases as $outcome => $expectedMessage) {
            [$result] = $this->runBatch($this->execResult($outcome, ['deferred' => true]));
            $detail = $result['payload']['details'][0];
            self::assertSame('deferred', $detail['status'], $outcome);
            self::assertSame($expectedMessage, $detail['message'], $outcome);
            self::assertSame(1, $result['payload']['stats']['failed'], $outcome);
            self::assertSame('后台继续处理；请按退款号复核后再决定是否重试', $detail['next_step'], $outcome);
        }
    }

    public function testPhaseCUnknownTerminalOutcomeIsError(): void
    {
        [$result] = $this->runBatch($this->execResult('unsupported_refund_channel', [
            'terminal' => true,
        ]));

        self::assertSame(1, $result['payload']['stats']['failed']);
        $detail = $result['payload']['details'][0];
        self::assertSame('error', $detail['status']);
        self::assertSame('退款处理异常，请查看日志', $detail['message']);
        self::assertSame('查看审计日志并核对卡券状态；确认状态后再重试', $detail['next_step']);
    }

    public function testMixedBatchAggregatesStatsAndOutcome(): void
    {
        $ok = $this->candidate(['id' => 71, 'voucher_code' => 'VC-OK']);
        $skip = $this->candidate(['id' => 72, 'voucher_code' => 'VC-SKIP']);
        $fail = $this->candidate(['id' => 73, 'voucher_code' => 'VC-FAIL']);
        $db = $this->db([$ok, $skip, $fail], []);
        $db->lockRows[72]['status'] = 'used'; // skipped
        $db->activeRefundRows[73] = ['id' => 9, 'refund_no' => 'RF-X', 'status' => 'approved']; // skipped
        // 再来一条真正失败的
        $db->lockRows[73] = $fail; // 恢复可锁
        $db->activeRefundRows[73] = null;
        $exec = $this->execStub([
            $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => true]),
            $this->execResult('dispatch_outcome_unknown'),
        ]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$ok, $skip, $fail]), 'cov-admin');

        $stats = $result['payload']['stats'];
        self::assertSame(3, $stats['total']);
        self::assertSame(1, $stats['success']);
        self::assertSame(1, $stats['skipped']);
        self::assertSame(1, $stats['failed']);
        self::assertSame('attention_required', $result['payload']['next_state'], '有失败 → attention_required');
        self::assertSame('completed', $result['payload']['outcome']);
        self::assertSame('部分资金结果待复核', $result['payload']['funds_effect']);
        self::assertSame('前往审计日志核对失败记录', $result['payload']['recommended_next_action']);
        self::assertCount(3, $result['payload']['details']);
    }

    public function testAllSuccessBatchOutcomeCompleted(): void
    {
        $candidate = $this->candidate();
        $db = $this->db([$candidate], []);
        $exec = $this->execStub([$this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ])]);

        $result = (new AdminCompensationRefunds($db, $exec))
            ->executeConfirmed($this->scopeToken([$candidate]), 'cov-admin');

        self::assertSame('completed', $result['payload']['next_state']);
        self::assertSame('批次已执行，逐笔资金结果见下方', $result['payload']['funds_effect']);
        self::assertSame('检查退款审核队列', $result['payload']['recommended_next_action']);
        self::assertSame('operation:manual_retry_refund', $result['payload']['audit_ref']);
    }
}

/** 路由型 fake：按 SQL 内容分发到各表行源；支持 LIMIT/OFFSET 切片。 */
final class CompRefundCoverageDb extends RecordingFakeDatabase
{
    /** @var array<int,array<string,mixed>> canonical 渠道候选 */
    public array $canonicalRows = [];

    /** @var array<int,array<string,mixed>> 未知渠道候选 */
    public array $unknownRows = [];

    /** @var array<int,array<string,mixed>> 第二段 canonical 补齐（OFFSET>0 时返回） */
    public array $extraCanonical = [];

    /** @var array<int,array<string,mixed>|null> voucher_id → FOR UPDATE 锁行 */
    public array $lockRows = [];

    /** @var array<int,array<string,mixed>|null> voucher_id → 在途退款行 */
    public array $activeRefundRows = [];

    /** @var array<int,array<string,mixed>|null> voucher_id → 终态同号行 */
    public array $terminalRows = [];

    /** @var array<int,array<string,mixed>|null> voucher_id → quarantine 行 */
    public array $quarantineRows = [];

    /** @var array<int,array<string,mixed>|null> voucher_id → assertVoucherFieldsMatch 回读 */
    public array $assertRows = [];

    /** @var array<string,mixed>|null loadAggregate 行 */
    public $aggregateRow = null;

    /** @var callable|null 完全接管 getRow */
    public $rowProviderOverride = null;

    /** @var mixed 完全接管 getAll 返回值（模拟非数组） */
    public $allOverride = null;

    /** @var callable|null (table,data,where,params) => int */
    public $updateRouter = null;

    /** @var callable|null (table,data) => int */
    public $insertRouter = null;

    public function getAll($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if ($this->allOverride !== null) {
            return is_callable($this->allOverride)
                ? ($this->allOverride)($sql, $params)
                : $this->allOverride;
        }
        if (strpos($sql, 'wx_refund_channel_quarantines') !== false) {
            return $this->slice($sql, $this->unknownRows);
        }
        if (strpos($sql, "BINARY payment_channel IN") !== false) {
            // OFFSET>0 是第二段补齐查询：extraCanonical 已是该页结果，不再切片
            return $this->offsetOf($sql) > 0
                ? $this->extraCanonical
                : $this->slice($sql, $this->canonicalRows);
        }
        return [];
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if ($this->rowProviderOverride !== null) {
            return ($this->rowProviderOverride)($sql, $params);
        }
        if (strpos($sql, 'SUM(CASE WHEN status') !== false) {
            return $this->aggregateRow ?? [];
        }
        if (strpos($sql, 'FROM wx_voucher') !== false && strpos($sql, 'FOR UPDATE') !== false) {
            // assertVoucherFieldsMatch：SELECT status, `field` ... 仅两列且带反引号
            if (strpos($sql, '`') !== false) {
                return $this->assertRows[(int) $params[0]] ?? null;
            }
            return $this->lockRows[(int) $params[0]] ?? null;
        }
        if (strpos($sql, 'FROM wx_refund_channel_quarantines') !== false) {
            return $this->quarantineRows[(int) $params[0]] ?? null;
        }
        if (strpos($sql, 'FROM wx_refund_requests') !== false) {
            return strpos($sql, "'failed', 'completed'") !== false
                ? ($this->terminalRows[(int) $params[0]] ?? null)
                : ($this->activeRefundRows[(int) $params[0]] ?? null);
        }
        return null;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        if ($this->updateRouter !== null) {
            return ($this->updateRouter)($table, $data, (string) $where, $whereParams);
        }
        return 1;
    }

    public function insert($table, $data)
    {
        parent::insert($table, $data);
        if ($this->insertRouter !== null) {
            return ($this->insertRouter)($table, $data);
        }
        return $this->nextInsertId;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function slice(string $sql, array $rows): array
    {
        preg_match('/LIMIT (\d+) OFFSET (\d+)/', $sql, $m);
        $limit = (int) ($m[1] ?? 10);
        $offset = (int) ($m[2] ?? 0);
        return array_slice($rows, $offset, $limit);
    }

    private function offsetOf(string $sql): int
    {
        preg_match('/OFFSET (\d+)/', $sql, $m);
        return (int) ($m[1] ?? 0);
    }
}

/** 注入式执行服务：queue 依序出队，支持 Throwable 与 callable。 */
final class CompRefundExecStub extends RefundExecutionService
{
    /** @var array<int,RefundExecutionResult|Throwable|callable> */
    public array $queue;

    /** @var array<int,RefundIntent> */
    public array $intents = [];

    /** @param array<int,RefundExecutionResult|Throwable|callable> $queue */
    public function __construct(array $queue)
    {
        // 传 fake db + 空 gateway map：execute() 被覆盖，不触真实 provider
        parent::__construct(new RecordingFakeDatabase(), []);
        $this->queue = $queue;
    }

    public function execute(RefundIntent $intent): RefundExecutionResult
    {
        $this->intents[] = $intent;
        $next = $this->queue !== []
            ? array_shift($this->queue)
            : new RefundExecutionResult(true, 'default-ok', 'gateway_success_synced', $intent->refundNo(), false, true);
        if ($next instanceof Throwable) {
            throw $next;
        }
        if (is_callable($next)) {
            return $next($intent);
        }
        return $next;
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/AdminRefundReview.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionResult.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundIntent.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AdminRefundReview 刻画性覆盖测试（补齐 AdminRefundReviewOutcomeTest 未达分支）。
 *
 * 覆盖：reject 缺 admin_note、request 不存在、reject 非 pending、approve 卡券缺失/
 * 渠道不支持/金额边界（0、负数、超原价、等于原价）、refund_no 复用与新生成、
 * 二级密码边界、phaseA 异常回滚、guard 三闸门（external success marker 文案矩阵、
 * dispatch ownership、状态重试白名单 + exhausted-approved 豁免）、
 * outcome handler 全映射（exception/failure/terminal_sync/dispatch_unknown/
 * evidence_locked/invariant×2/unsupported/默认）与 withReviewOutcome 装饰。
 *
 * 不可达分支说明：
 *  - evidence_locked handler 内 externalSuccessOutcome() 的「有效 marker」分支：
 *    阶段 A 快照含 marker 时 guardReviewRequest 已先行拦截并走同一 helper，
 *    handler 只在快照无 marker（证据后写）时可达 → 恒走「无法确认」文案。
 *  - fundsEffectForState() 的 'reconcile' 返回：唯一产出 reconcile 状态的
 *    terminal_sync_deferred handler 总是显式传 fundsEffect，不回落到默认映射。
 */
final class AdminRefundReviewCoverageTest extends TestCase
{
    private const REQUEST_ID = 7;
    private const SECONDARY = 'sec-ok-secondary';

    private $previousEnv = null;
    private $previousConfigPath;
    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . APP_ROOT . '/tests/integration/fixtures/dashboard_config_test.php');
        DashboardConfig::reload();
        $this->previousEnv = EnvConfig::all();
        // 默认构造会建真实支付宝/微信网关：注入最小配置让构造走通但不触网
        EnvConfig::setForTesting(array_merge(is_array($this->previousEnv) ? $this->previousEnv : [], [
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
            'ALIPAY_NOTIFY_URL' => 'https://example.test/notify/alipay',
            'ALIPAY_RETURN_URL' => 'https://example.test/return/alipay',
        ]));
        $_SESSION = [
            'admin_username' => 'cov-admin',
            'admin_openid' => 'oCOV_ADMIN',
            'admin_role' => 'admin',
        ];
        $this->logDir = sys_get_temp_dir() . '/wxc_review_logs_' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
        Logger::setLogDir($this->logDir);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        array_map('unlink', glob($this->logDir . '/*.log') ?: []);
        @rmdir($this->logDir);
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        if ($this->previousConfigPath === false) {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        }
        DashboardConfig::reload();
        $_SESSION = [];
        parent::tearDown();
    }

    /** 与 tests/integration/fixtures/dashboard_config_test.php 匹配的明文 */
    private const SECONDARY_PASSWORD = 'test_sec_pass';

    /** @param array<string,mixed> $overrides */
    private function requestRow(array $overrides = []): array
    {
        return array_merge([
            'id' => self::REQUEST_ID,
            'voucher_id' => 21,
            'voucher_code' => 'VC-REVIEW',
            'user_openid' => 'oREVIEW',
            'user_phone' => '13800138000',
            'refund_reason' => 'ops',
            'refund_amount' => 50.0,
            'status' => 'pending',
            'admin_note' => '',
            'refund_no' => '',
            'retry_count' => 0,
            'next_retry_at' => null,
            'last_error' => null,
            'dispatch_token' => '',
        ], $overrides);
    }

    /** @param array<string,mixed> $overrides */
    private function voucherRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 21,
            'voucher_code' => 'VC-REVIEW',
            'user_openid' => 'oREVIEW',
            'price' => 138.0,
            'status' => 'pending',
            'wx_transaction_id' => 'WX-TX-1',
            'wx_refund_id' => '',
            'user_phone' => '13800138000',
            'payment_channel' => 'wechat',
            'out_trade_no' => 'WXC-REVIEW-1',
        ], $overrides);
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

    private function execResult(string $outcome, array $opts = []): RefundExecutionResult
    {
        return new RefundExecutionResult(
            (bool) ($opts['success'] ?? false),
            (string) ($opts['message'] ?? ('msg-' . $outcome)),
            $outcome,
            (string) ($opts['refund_no'] ?? 'RF-X'),
            (bool) ($opts['deferred'] ?? false),
            (bool) ($opts['terminal'] ?? false)
        );
    }

    /**
     * approve 全路径入口：request/voucher 行 + 可选执行 stub 结果。
     * @return array{0:array,1:ReviewCovDb,2:?ReviewCovExecStub}
     */
    private function runReview(
        string $action,
        array $requestOverrides = [],
        array $voucherOverrides = [],
        ?RefundExecutionResult $execResult = null,
        string $adminNote = '审核通过',
        string $secondary = self::SECONDARY_PASSWORD
    ): array {
        $db = new ReviewCovDb();
        $db->request = $requestOverrides === ['__missing__'] ? null : $this->requestRow($requestOverrides);
        $db->voucher = $voucherOverrides === ['__missing__'] ? null : $this->voucherRow($voucherOverrides);
        $exec = $execResult !== null ? new ReviewCovExecStub($execResult) : null;
        $service = new AdminRefundReview($db, $exec);
        $result = $service->review(self::REQUEST_ID, $action, $adminNote, 'cov-admin', $secondary);
        return [$result, $db, $exec];
    }

    // ============ 入口校验与阶段 A ============

    public function testRejectWithoutAdminNoteReturnsFieldError(): void
    {
        [$result, $db] = $this->runReview('reject', [], [], null, '   ');

        self::assertFalse($result['success']);
        self::assertSame('admin_note', $result['field']);
        self::assertSame('请填写拒绝原因后再提交', $result['message']);
        self::assertSame([], $db->calls, '字段校验必须先于任何事务');
    }

    public function testRequestNotFound(): void
    {
        [$result, $db] = $this->runReview('approve', ['__missing__']);

        self::assertFalse($result['success']);
        self::assertSame('退款申请不存在，请刷新列表后重新选择', $result['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testRejectNonPendingRequestIsRefused(): void
    {
        [$result, $db] = $this->runReview('reject', ['status' => 'completed']);

        self::assertFalse($result['success']);
        self::assertSame('退款申请已处理，请刷新列表核对最新状态', $result['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testSecondaryPasswordEmptyOrWrongIsRefusedInsideTx(): void
    {
        foreach (['', 'wrong-pass'] as $secondary) {
            [$result, $db] = $this->runReview('approve', [], [], null, '审核通过', $secondary);

            self::assertFalse($result['success']);
            self::assertSame('二级密码不正确，请重新输入', $result['message']);
            self::assertContains('rollback', $db->calls);
            self::assertSame([], $db->updates, '密码失败不得写库');
        }
    }

    public function testApproveMissingVoucher(): void
    {
        [$result, $db] = $this->runReview('approve', [], ['__missing__']);

        self::assertFalse($result['success']);
        self::assertSame('卡券不存在', $result['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testApproveUnsupportedVoucherChannel(): void
    {
        foreach (['unionpay', '', 'cash'] as $channel) {
            [$result, $db] = $this->runReview('approve', [], ['payment_channel' => $channel]);

            self::assertFalse($result['success']);
            self::assertSame('不支持的退款支付渠道，请人工核对', $result['message'], $channel);
            self::assertContains('rollback', $db->calls);
        }
    }

    public function testApproveRefundAmountBoundaries(): void
    {
        $cases = [
            '零金额' => [0.0, false],
            '负金额' => [-1.0, false],
            '超过原价' => [138.01, false],
            '等于原价' => [138.0, true],
            '低于原价' => [50.0, true],
        ];
        foreach ($cases as $label => [$amount, $shouldPassGuard]) {
            $exec = $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => true]);
            [$result, $db] = $this->runReview(
                'approve',
                ['refund_amount' => $amount],
                [],
                $exec
            );

            if (!$shouldPassGuard) {
                self::assertFalse($result['success'], $label);
                self::assertStringContainsString('退款金额无效', (string) $result['message'], $label);
                self::assertStringContainsString('138', (string) $result['message'], $label . ' 文案含原价');
                self::assertContains('rollback', $db->calls, $label);
            } else {
                self::assertTrue($result['success'], $label);
                $approve = null;
                foreach ($db->updates as $update) {
                    if ($update['table'] === 'wx_refund_requests' && ($update['data']['status'] ?? null) === 'approved') {
                        $approve = $update;
                    }
                }
                self::assertNotNull($approve, $label . ' 阶段 A 必须推进 approved');
            }
        }
    }

    public function testApproveReusesExistingRefundNo(): void
    {
        $exec = new ReviewCovExecStub($this->execResult('gateway_success_synced', [
            'success' => true, 'terminal' => true,
        ]));
        $db = new ReviewCovDb();
        $db->request = $this->requestRow(['refund_no' => 'RF-RETRY-SAME']);
        $db->voucher = $this->voucherRow();

        $result = (new AdminRefundReview($db, $exec))->review(
            self::REQUEST_ID, 'approve', '', 'cov-admin', self::SECONDARY_PASSWORD
        );

        self::assertTrue($result['success']);
        $approve = $db->updates[0];
        self::assertSame('RF-RETRY-SAME', $approve['data']['refund_no'], 'P0-4 幂等：复用既有 refund_no');
        self::assertSame('RF-RETRY-SAME', $exec->intents[0]->refundNo());
        self::assertSame('RF-RETRY-SAME', $result['refund_no'] ?? null);
    }

    public function testApproveGeneratesFreshRefundNoWhenEmpty(): void
    {
        [$result, $db, $exec] = $this->runReview('approve', ['refund_no' => ''], [],
            $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => true]));

        self::assertTrue($result['success']);
        $refundNo = (string) ($db->updates[0]['data']['refund_no'] ?? '');
        self::assertMatchesRegularExpression('/^RF\d{14}[0-9a-f]{8}$/', $refundNo);
        self::assertSame($refundNo, $exec->intents[0]->refundNo());
    }

    public function testApprovePhaseAWritesApprovedWithCronDefer(): void
    {
        [$result, $db] = $this->runReview('approve', [], [],
            $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => false]));

        self::assertTrue($result['success']);
        $approve = $db->updates[0];
        self::assertSame('approved', $approve['data']['status']);
        self::assertSame('审核通过', $approve['data']['admin_note']);
        self::assertSame('cov-admin', $approve['data']['approved_by']);
        self::assertSame(0, $approve['data']['retry_count']);
        self::assertNull($approve['data']['last_error']);
        // next_retry_at ≈ now+60s（推迟 cron 接管窗口）
        $delta = strtotime((string) $approve['data']['next_retry_at']) - time();
        self::assertGreaterThanOrEqual(55, $delta);
        self::assertLessThanOrEqual(65, $delta);
        self::assertContains('commit', $db->calls);
    }

    public function testPhaseAExceptionRollsBackAndReturnsFailure(): void
    {
        $db = new ReviewCovDb();
        $db->request = $this->requestRow();
        $db->voucher = $this->voucherRow();
        $db->updateRouter = function (): int {
            throw new RuntimeException('approve write failed');
        };

        $result = (new AdminRefundReview($db, new ReviewCovExecStub(
            $this->execResult('gateway_success_synced', ['success' => true])
        )))->review(self::REQUEST_ID, 'approve', '', 'cov-admin', self::SECONDARY_PASSWORD);

        self::assertFalse($result['success']);
        self::assertSame('审核未完成，请刷新退款状态后再试', $result['message']);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    // ============ guardReviewRequest ============

    public function testApproveWithExternalSuccessMarkerIsLockedAndAudited(): void
    {
        $cases = [
            // [marker 体, request.refund_no, 期望文案]
            'wechat submitted' => [
                'refund_no=RF-LOCK channel=wechat completion=submitted',
                'RF-LOCK',
                '退款已获渠道受理证据，不能再次发起退款，等待后台同步',
            ],
            'alipay completed' => [
                'refund_no=RF-LOCK channel=alipay completion=completed',
                'RF-LOCK',
                '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
            ],
            'wechat completed + notify source' => [
                'refund_no=RF-LOCK channel=wechat completion=completed source=notify',
                'RF-LOCK',
                '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
            ],
            'legacy alipay inferred completed' => [
                'refund_no=RF-LOCK channel=alipay',
                'RF-LOCK',
                '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
            ],
            'legacy wechat inferred submitted' => [
                'refund_no=RF-LOCK channel=wechat',
                'RF-LOCK',
                '退款已获渠道受理证据，不能再次发起退款，等待后台同步',
            ],
            'mismatched refund_no' => [
                'refund_no=RF-OTHER channel=alipay completion=completed',
                'RF-LOCK',
                '退款外部状态无法确认，已停止重派，请人工核对',
            ],
            'wechat completed without notify' => [
                'refund_no=RF-LOCK channel=wechat completion=completed',
                'RF-LOCK',
                '退款外部状态无法确认，已停止重派，请人工核对',
            ],
            'unknown channel' => [
                'refund_no=RF-LOCK channel=unionpay completion=completed',
                'RF-LOCK',
                '退款外部状态无法确认，已停止重派，请人工核对',
            ],
        ];

        foreach ($cases as $label => [$markerBody, $requestRefundNo, $expectedMessage]) {
            $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER . ' ' . $markerBody;
            $before = $this->auditNow();
            [$result, $db] = $this->runReview('approve', [
                'status' => 'refunding',
                'refund_no' => $requestRefundNo,
                'last_error' => $marker,
            ]);

            self::assertFalse($result['success'], $label);
            self::assertSame('external_success_evidence_locked', $result['outcome'], $label);
            self::assertSame('manual-review', $result['next_state'], $label);
            self::assertSame($expectedMessage, $result['message'], $label);
            self::assertSame('RF-LOCK', $result['refund_no'] ?? null, $label);
            self::assertSame('refund-request:' . self::REQUEST_ID, $result['audit_ref'], $label);
            $audit = $this->auditTail($before);
            self::assertStringContainsString('refund_approve_manual_reconciliation', $audit, $label);
            self::assertStringContainsString('OUTCOME:external_success_evidence_locked', $audit, $label);
            self::assertContains('rollback', $db->calls, $label);
            self::assertSame([], $db->updates, $label . ' 锁定分支不得写库');
        }
    }

    public function testApproveWithDispatchPendingMarkerInLastError(): void
    {
        [$result] = $this->runReview('approve', [
            'status' => 'refunding',
            'refund_no' => 'RF-HELD',
            'last_error' => RefundExecutionService::DISPATCH_PENDING_MARKER . ' refund_no=RF-HELD',
        ]);

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
        self::assertSame('退款渠道结果尚未确认，已停止重复发起，请人工核对', $result['message']);
        self::assertSame('已停止渠道自动重派；请按退款号人工核对支付平台结果与审计日志', $result['recommended_next_action']);
    }

    public function testApproveStatusGateMatrix(): void
    {
        $cases = [
            // [request 覆写, 期望通过 guard]
            'completed 拒绝' => [['status' => 'completed'], false],
            'refunding 无 token 拒绝' => [['status' => 'refunding', 'refund_no' => 'RF-1'], false],
            'approved 未耗尽拒绝' => [['status' => 'approved', 'retry_count' => 2, 'refund_no' => 'RF-1'], false],
            'approved 耗尽但无 refund_no 拒绝' => [['status' => 'approved', 'retry_count' => 9, 'refund_no' => ''], false],
            'approved 耗尽豁免放行' => [['status' => 'approved', 'retry_count' => 5, 'refund_no' => 'RF-EXH'], true],
            'failed 放行' => [['status' => 'failed', 'refund_no' => 'RF-F'], true],
        ];

        foreach ($cases as $label => [$overrides, $passesGuard]) {
            [$result, $db, $exec] = $this->runReview('approve', $overrides, [],
                $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => true]));

            if ($passesGuard) {
                self::assertTrue($result['success'], $label);
                self::assertNotNull($exec->intents[0] ?? null, $label);
            } else {
                self::assertFalse($result['success'], $label);
                self::assertSame('当前状态不能重试，请刷新列表核对最新状态', $result['message'], $label);
            }
        }
    }

    // ============ reject 分支 ============

    public function testRejectSkipsVoucherTransitionWhenNotRefunding(): void
    {
        [$result, $db] = $this->runReview('reject', [], ['status' => 'pending'], null, '原因');

        self::assertTrue($result['success']);
        self::assertSame('rejected', $result['next_state']);
        $voucherUpdates = array_filter($db->updates, function ($u) {
            return $u['table'] === 'wx_voucher';
        });
        self::assertEmpty($voucherUpdates, '非 refunding 卡券拒绝时不动状态');
        $reject = $db->updates[0];
        self::assertSame('rejected', $reject['data']['status']);
        self::assertSame('原因', $reject['data']['admin_note']);
        self::assertSame('cov-admin', $reject['data']['approved_by']);
        self::assertNotEmpty($reject['data']['approved_at']);
    }

    public function testRejectWithMissingVoucherStillCommits(): void
    {
        [$result, $db] = $this->runReview('reject', [], ['__missing__'], null, '原因');

        self::assertTrue($result['success']);
        self::assertContains('commit', $db->calls);
    }

    public function testRejectWritesAuditEntryAndRestoresRefundingVoucher(): void
    {
        $before = $this->auditNow();
        [$result, $db] = $this->runReview('reject', [], ['status' => 'refunding'], null, '误操作退款');

        self::assertTrue($result['success']);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('ACTION:refund_reject', $audit);
        self::assertStringContainsString('REQ_ID:' . self::REQUEST_ID, $audit);
        self::assertStringContainsString('NOTE:误操作退款', $audit);
        // refunding 卡券回滚 pending
        $voucherUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
        }
        self::assertNotNull($voucherUpdate);
        self::assertSame('pending', $voucherUpdate['data']['status'] ?? null);
        self::assertSame('refunding', $voucherUpdate['params'][1] ?? null, 'CAS expected=refunding');
        self::assertContains('commit', $db->calls);
    }

    // ============ dispatch outcome handlers ============

    public function testGatewayExceptionDeferredHandler(): void
    {
        $before = $this->auditNow();
        [$result] = $this->runReview('approve', [], [],
            $this->execResult('gateway_exception_deferred', ['deferred' => true]));

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertSame('retry', $result['next_state']);
        self::assertSame('已记录批准，退款结果待后台核验', $result['message']);
        self::assertSame('等待后台自动重试，不要重复发起退款', $result['recommended_next_action']);
        self::assertSame('退款尚未完成，资金状态待后台重试确认', $result['funds_effect']);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('ACTION:refund_approve_deferred', $audit);
        self::assertStringContainsString('REASON:gateway_unconfirmed', $audit);
    }

    public function testTerminalSyncDeferredHandler(): void
    {
        $before = $this->auditNow();
        [$result] = $this->runReview('approve', [], [],
            $this->execResult('terminal_sync_deferred', ['success' => true, 'deferred' => true]));

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertSame('reconcile', $result['next_state']);
        self::assertSame('退款外部状态待后台收尾，请勿重复发起退款', $result['message']);
        self::assertSame('退款外部处理结果待后台核对，本地状态待收尾', $result['funds_effect']);
        self::assertSame('等待后台收尾，不要重复发起退款', $result['recommended_next_action']);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('ACTION:refund_approve_reconcile_deferred', $audit);
    }

    public function testDispatchOutcomeUnknownHandler(): void
    {
        $before = $this->auditNow();
        [$result] = $this->runReview('approve', [], [],
            $this->execResult('dispatch_outcome_unknown', ['message' => '渠道未知', 'terminal' => true]));

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('渠道未知', $result['message']);
        self::assertSame('退款渠道结果未知，资金状态待人工核对', $result['funds_effect']);
        self::assertSame('已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果', $result['recommended_next_action']);
        self::assertArrayHasKey('refund_no', $result);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('refund_approve_manual_reconciliation', $audit);
        self::assertStringContainsString('OUTCOME:dispatch_outcome_unknown', $audit);
    }

    public function testEvidenceLockedHandlerUsesRequestMarkerForCopy(): void
    {
        // outcome handler 的 externalSuccessOutcome 读 request.last_error（阶段 A 快照）。
        // 注意：快照里带 marker 时 guard 会先拦截（见上一测试），能走到 handler 说明
        // marker 是阶段 A 之后才写入的——快照字段为空 → 无法确认文案。
        $before = $this->auditNow();
        [$result] = $this->runReview('approve', [
            'status' => 'pending',
            'last_error' => null,
            'refund_no' => 'RF-X',
        ], [], $this->execResult('external_success_evidence_locked'));

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('退款外部状态无法确认，已停止重派，请人工核对', $result['message']);
        self::assertSame('退款结果未知，资金状态待人工核对', $result['funds_effect']);
        self::assertSame('已停止渠道重派；请按退款号人工核对支付平台结果与审计日志', $result['recommended_next_action']);
        self::assertSame('RF-X', $result['refund_no'] ?? null);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('refund_approve_manual_reconciliation', $audit);
        self::assertStringContainsString('OUTCOME:external_success_evidence_locked', $audit);
    }

    public function testInvariantPreconditionHandlers(): void
    {
        foreach (['invariant_precondition_mismatch', 'invariant_precondition_unavailable'] as $outcome) {
            $before = $this->auditNow();
            [$result] = $this->runReview('approve', [], [], $this->execResult($outcome));

            self::assertTrue($result['success'], $outcome);
            self::assertSame('deferred', $result['outcome'], $outcome);
            self::assertSame('retry', $result['next_state'], $outcome);
            self::assertSame('退款前置校验未通过，后台将自动重试', $result['message'], $outcome);
            self::assertSame('未调用退款渠道，资金未变化', $result['funds_effect'], $outcome);
            self::assertStringContainsString('ACTION:refund_approve_precondition_deferred', $this->auditTail($before), $outcome);
            self::assertStringContainsString('OUTCOME:' . $outcome, $this->auditTail($before), $outcome);
        }
    }

    public function testUnsupportedChannelOutcomeIsManualReview(): void
    {
        [$result] = $this->runReview('approve', [], [],
            $this->execResult('unsupported_refund_channel', ['message' => '不支持的渠道', 'terminal' => true]));

        self::assertFalse($result['success']);
        self::assertSame('manual-review', $result['outcome'], 'unsupported 映射成 manual-review outcome');
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('不支持的渠道', $result['message']);
        self::assertSame('未发起退款，资金未变化', $result['funds_effect']);
        self::assertSame('人工核对原支付渠道后再处理', $result['recommended_next_action']);
    }

    public function testUnknownOutcomeFallsToDefaultHandler(): void
    {
        [$result] = $this->runReview('approve', [], [],
            $this->execResult('totally_unexpected_outcome'));

        self::assertFalse($result['success']);
        self::assertSame('审核未完成，请刷新退款状态后再试', $result['message']);
        self::assertArrayNotHasKey('outcome', $result, '失败结果不做 outcome 装饰');
    }

    public function testGatewaySuccessNonTerminalIsProcessing(): void
    {
        $before = $this->auditNow();
        [$result, $db] = $this->runReview('approve', [], [],
            $this->execResult('gateway_success_synced', [
                'success' => true, 'terminal' => false, 'message' => '退款已提交',
            ]));

        self::assertTrue($result['success']);
        self::assertSame('processing', $result['outcome']);
        self::assertSame('refunding', $result['next_state']);
        self::assertSame('退款已提交', $result['message']);
        self::assertSame('退款已提交，资金结果处理中', $result['funds_effect']);
        self::assertSame('等待支付平台回调确认，不要重复发起退款', $result['recommended_next_action']);
        $audit = $this->auditTail($before);
        self::assertStringContainsString('ACTION:refund_approve', $audit);
        self::assertStringContainsString('CHANNEL:wechat', $audit);
    }

    public function testGatewaySuccessTerminalAuditShowsAlipay(): void
    {
        $before = $this->auditNow();
        [$result] = $this->runReview('approve', [], ['payment_channel' => 'alipay'],
            $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => true]));

        self::assertTrue($result['success']);
        self::assertSame('completed', $result['outcome']);
        self::assertStringContainsString('CHANNEL:alipay', $this->auditTail($before));
    }

    public function testApproveIntentCarriesVoucherStatusAndAdminNote(): void
    {
        [$result, $db, $exec] = $this->runReview('approve', [], ['status' => 'used'],
            $this->execResult('gateway_success_synced', ['success' => true, 'terminal' => true]),
            '复核通过');

        self::assertTrue($result['success']);
        $intent = $exec->intents[0];
        self::assertSame(RefundIntent::REVIEW_APPROVE, $intent->name());
        self::assertSame(self::REQUEST_ID, $intent->requestId());
        self::assertSame(21, $intent->voucherId());
        self::assertSame('used', $intent->voucherStatus());
        self::assertSame(50.0, $intent->refundAmount());
    }
}

final class ReviewCovDb extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    public $request = null;

    /** @var array<string,mixed>|null */
    public $voucher = null;

    /** @var callable|null */
    public $updateRouter = null;

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if (strpos($sql, 'FROM wx_refund_requests') !== false) {
            return $this->request;
        }
        if (strpos($sql, 'FROM wx_voucher') !== false) {
            return $this->voucher;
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
}

final class ReviewCovExecStub extends RefundExecutionService
{
    /** @var RefundExecutionResult */
    private $result;

    /** @var array<int,RefundIntent> */
    public array $intents = [];

    public function __construct(RefundExecutionResult $result)
    {
        parent::__construct(new RecordingFakeDatabase(), []);
        $this->result = $result;
    }

    public function execute(RefundIntent $intent): RefundExecutionResult
    {
        $this->intents[] = $intent;
        return $this->result;
    }
}

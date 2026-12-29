<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/AdminDirectRefund.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AdminDirectRefundCoverageTest — 后台直接退款全链路刻画。
 *
 * 通过构造器注入脚本化 RefundExecutionService（phase B/C），
 * DB 走 RecordingFakeDatabase（phase A 软锁事务）。
 * 覆盖：行锁、渠道/前置校验、幂等 blocking 分流、外部成功证据隔离、
 * insert/attach 幂等、全部 outcome handler 与 withActionOutcome 回填。
 *
 * 覆盖度说明（不可达分支）：withActionOutcome 中 funds_effect /
 * recommended_next_action 的兜底默认值——现有全部 outcome handler 均显式
 * 返回这两键，仅当未来 handler 漏写时才会命中，故无法经公共 API 构造。
 */
final class AdminDirectRefundCoverageTest extends TestCase
{
    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function voucher(array $overrides = []): array
    {
        return array_merge([
            'id' => 7,
            'voucher_code' => 'XCABCD12',
            'user_openid' => 'o_test',
            'price' => '138.00',
            'status' => 'pending',
            'wx_transaction_id' => '4200000TEST',
            'wx_refund_id' => null,
            'user_phone' => '13800138000',
            'payment_channel' => 'wechat',
            'out_trade_no' => 'WXC_TEST_1',
        ], $overrides);
    }

    /**
     * @param array<string,mixed>|null $voucher 行锁返回的卡券
     * @param array<string,mixed>|null $existingRefund blocking 查询返回的既有退款单
     * @param array<string,mixed>|null $markerRow attach 复核返回的 marker 行
     */
    private function dbForRefund(?array $voucher, ?array $existingRefund = null, ?array $markerRow = null): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($voucher, $existingRefund, $markerRow): ?array {
            if (strpos($sql, 'SELECT status, wx_refund_id FROM wx_voucher') !== false) {
                return $markerRow;
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $existingRefund;
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return $voucher;
            }
            return null;
        });
    }

    private function stubService(RefundExecutionResult $result): AdminDirectRefundStubExecution
    {
        return new AdminDirectRefundStubExecution($result);
    }

    public function testMissingVoucherRollsBack(): void
    {
        $db = $this->dbForRefund(null);
        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('订单不存在或已删除，请刷新列表后重新选择', $result['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->inserts);
    }

    public function testUnsupportedChannelRollsBack(): void
    {
        $db = $this->dbForRefund($this->voucher(['payment_channel' => 'stripe']));
        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('不支持的退款支付渠道，请人工核对', $result['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->inserts);
    }

    public function testNonRefundableStatusRejected(): void
    {
        $db = $this->dbForRefund($this->voucher(['status' => 'used']));
        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('当前状态不能直接退款，请刷新列表并前往退款审核核对', $result['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testWechatMissingTransactionIdRejected(): void
    {
        $db = $this->dbForRefund($this->voucher(['wx_transaction_id' => '']));
        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('缺少微信支付交易号，不能退款；请先核对支付记录', $result['message']);
    }

    public function testInvalidPriceRejected(): void
    {
        $db = $this->dbForRefund($this->voucher(['price' => '0.00']));
        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('退款金额无效，请核对订单金额后再处理', $result['message']);
    }

    public function testAlipayMissingOutTradeNoRejected(): void
    {
        $db = $this->dbForRefund($this->voucher([
            'payment_channel' => 'alipay',
            'wx_transaction_id' => '',
            'out_trade_no' => '',
        ]));
        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('缺少支付宝商户订单号，不能退款；请先核对支付记录', $result['message']);
    }

    public function testAlipayProbePassesWithoutWxTransactionId(): void
    {
        // 支付宝探针路径：无 wx_transaction_id 但有 out_trade_no 必须放行到 phase B
        $service = $this->stubService(new RefundExecutionResult(true, 'ok', 'gateway_preflight_deferred', 'R1'));
        $db = $this->dbForRefund($this->voucher([
            'payment_channel' => 'alipay',
            'wx_transaction_id' => '',
            'out_trade_no' => 'ALI_TEST_1',
        ]));
        $result = (new AdminDirectRefund($db, $service))->refund(7, 'admin');

        self::assertTrue($result['success']);
        self::assertSame('deferred', $result['outcome']);
        self::assertCount(1, $service->intents, '支付宝探针单必须进入渠道派发');
    }

    public function testCompletedExistingRefundIsIdempotentSuccess(): void
    {
        $existing = ['id' => 9, 'refund_no' => 'RF-DONE', 'status' => 'completed', 'last_error' => '', 'dispatch_token' => null];
        $db = $this->dbForRefund($this->voucher(), $existing);
        $service = $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'));

        $result = (new AdminDirectRefund($db, $service))->refund(7, 'admin');

        self::assertTrue($result['success']);
        self::assertSame('completed', $result['outcome']);
        self::assertSame('refunded', $result['next_state']);
        self::assertSame('RF-DONE', $result['refund_no']);
        self::assertSame('退款已完成，资金状态已更新', $result['funds_effect']);
        self::assertSame([], $db->inserts, '已完成退款不得再插单');
        self::assertSame([], $service->intents, '已完成退款不得再调网关');
        self::assertContains('rollback', $db->calls);
    }

    public function testFailedExistingRefundReturnsFailedOutcome(): void
    {
        $existing = ['id' => 9, 'refund_no' => 'RF-FAIL', 'status' => 'failed', 'last_error' => '', 'dispatch_token' => null];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('failed', $result['outcome']);
        self::assertSame('failed', $result['next_state']);
        self::assertSame('退款未完成，资金状态需人工核对', $result['funds_effect']);
        self::assertSame('前往退款审核按原退款单处理，不要新建退款', $result['recommended_next_action']);
    }

    public function testApprovedExistingRefundReturnsProcessing(): void
    {
        $existing = ['id' => 9, 'refund_no' => 'RF-PEND', 'status' => 'approved', 'last_error' => '', 'dispatch_token' => null];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertTrue($result['success']);
        self::assertSame('processing', $result['outcome']);
        self::assertSame('退款请求已存在，后台任务将继续处理', $result['message']);
        self::assertSame([], $db->inserts);
    }

    public function testPendingDispatchTokenBlocksAsManualReview(): void
    {
        $existing = ['id' => 9, 'refund_no' => 'RF-DISP', 'status' => 'approved', 'last_error' => '', 'dispatch_token' => 'tok-1'];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('退款渠道结果未知，资金状态待人工核对', $result['funds_effect']);
        self::assertSame('voucher:7', $result['audit_ref']);
    }

    public function testExternalSuccessVerifiedCompletedLocksRefund(): void
    {
        $existing = [
            'id' => 9, 'refund_no' => 'RF-EXT', 'status' => 'approved', 'dispatch_token' => null,
            'last_error' => '[external_success_pending_local_sync] refund_no=RF-EXT channel=alipay source=notify',
        ];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('manual-review', $result['next_state']);
        self::assertSame('退款已获支付平台成功证据，不能再次发起退款，等待后台收尾', $result['message']);
        self::assertSame('支付平台退款成功，本地状态待后台收尾', $result['funds_effect']);
        self::assertSame('RF-EXT', $result['refund_no']);
    }

    public function testExternalSuccessWechatSubmittedLocksRefund(): void
    {
        // wechat 无 source=notify 且无 completion → 推断 submitted → 已受理证据
        $existing = [
            'id' => 9, 'refund_no' => 'RF-SUB', 'status' => 'approved', 'dispatch_token' => null,
            'last_error' => '[external_success_pending_local_sync] refund_no=RF-SUB channel=wechat',
        ];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('退款已获渠道受理证据，不能再次发起退款，等待后台同步', $result['message']);
        self::assertSame('渠道已受理退款，资金结果处理中，本地状态待后台同步', $result['funds_effect']);
    }

    public function testExternalSuccessWechatNotifyCompleted(): void
    {
        $existing = [
            'id' => 9, 'refund_no' => 'RF-WN', 'status' => 'approved', 'dispatch_token' => null,
            'last_error' => '[external_success_pending_local_sync] refund_no=RF-WN channel=wechat completion=completed source=notify',
        ];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('退款已获支付平台成功证据，不能再次发起退款，等待后台收尾', $result['message']);
    }

    public function testExternalSuccessUnverifiedWithoutDispatchFallsToEvidenceLock(): void
    {
        // 证据字段与既有 refund_no 不匹配 → verified=false；无 pending dispatch → 仍走证据锁定
        $existing = [
            'id' => 9, 'refund_no' => 'RF-REAL', 'status' => 'approved', 'dispatch_token' => null,
            'last_error' => '[external_success_pending_local_sync] refund_no=RF-OTHER channel=wechat completion=completed',
        ];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('external_success_evidence_locked', $result['outcome']);
        self::assertSame('退款外部状态无法确认，已停止重派，请人工核对', $result['message']);
        self::assertSame('退款结果未知，资金状态待人工核对', $result['funds_effect']);
    }

    public function testExternalSuccessUnverifiedWithDispatchFallsToUnknown(): void
    {
        // verified=false 且存在 pending dispatch → 落到 dispatch_outcome_unknown
        $existing = [
            'id' => 9, 'refund_no' => 'RF-REAL', 'status' => 'approved', 'dispatch_token' => 'tok-x',
            'last_error' => '[external_success_pending_local_sync] refund_no=RF-OTHER channel=wechat',
        ];
        $db = $this->dbForRefund($this->voucher(), $existing);

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('dispatch_outcome_unknown', $result['outcome']);
    }

    public function testInsertFailureRollsBackWithFailureMessage(): void
    {
        $db = $this->dbForRefund($this->voucher());
        $db->nextInsertId = 0; // insert 返回 0 → RuntimeException

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('退款记录创建失败，请稍后重试', $result['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testAttachMarkerMismatchAbortsPhaseA(): void
    {
        // attach CAS 未命中（affected=0）且复核行不匹配 → 抛错回滚
        $voucher = $this->voucher();
        $db = new class(static function (string $sql) use ($voucher): ?array {
            if (strpos($sql, 'SELECT status, wx_refund_id FROM wx_voucher') !== false) {
                return ['status' => 'pending', 'wx_refund_id' => 'RF-SOMEONE-ELSE'];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return $voucher;
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return $table === 'wx_voucher' ? 0 : 1;
            }
        };

        $result = (new AdminDirectRefund($db, $this->stubService(new RefundExecutionResult(true, 'x', 'gateway_success_synced', 'R'))))->refund(7, 'admin');

        self::assertFalse($result['success']);
        self::assertSame('退款记录创建失败，请稍后重试', $result['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testAttachMarkerIdempotentWhenConcurrentWriterWon(): void
    {
        // CAS 未命中但复核行已写入同号 → 并发幂等视为成功，继续 commit + dispatch
        $voucher = $this->voucher(['wx_refund_id' => 'RF-KEEP']);
        $db = new class(static function (string $sql) use ($voucher): ?array {
            if (strpos($sql, 'SELECT status, wx_refund_id FROM wx_voucher') !== false) {
                return ['status' => 'pending', 'wx_refund_id' => 'RF-KEEP'];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return $voucher;
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return $table === 'wx_voucher' ? 0 : 1;
            }
        };
        $service = $this->stubService(new RefundExecutionResult(true, 'ok', 'gateway_preflight_deferred', 'RF-KEEP'));

        $result = (new AdminDirectRefund($db, $service))->refund(7, 'admin');

        self::assertTrue($result['success']);
        self::assertSame('RF-KEEP', $service->intents[0]->refundNo(), '必须复用卡券既有退款号');
        self::assertContains('commit', $db->calls);
    }

    /**
     * @dataProvider outcomeProvider
     * @param array<string,mixed> $expect
     */
    public function testOutcomeHandlers(string $outcome, bool $success, string $message, array $expect): void
    {
        $service = $this->stubService(new RefundExecutionResult(
            $success,
            $message,
            $outcome,
            'RF-OC-1',
            $expect['deferred'] ?? false,
            $expect['terminal'] ?? false
        ));
        $db = $this->dbForRefund($this->voucher());

        $result = (new AdminDirectRefund($db, $service))->refund(7, 'admin');

        self::assertSame($expect['ok'], $result['success'] ?? null, "outcome={$outcome}");
        self::assertSame($expect['outcome'], $result['outcome'] ?? null);
        self::assertSame($expect['next_state'], $result['next_state'] ?? null);
        self::assertSame($expect['funds_effect'], $result['funds_effect'] ?? null);
        self::assertSame($expect['recommended_next_action'], $result['recommended_next_action'] ?? null);
        if (isset($expect['message'])) {
            self::assertSame($expect['message'], $result['message'] ?? null);
        }
        if (isset($expect['audit_ref'])) {
            self::assertSame($expect['audit_ref'], $result['audit_ref'] ?? null);
        }
        if (isset($expect['amount'])) {
            self::assertSame($expect['amount'], $result['amount'] ?? null);
        }
        // phase A 必须先提交：所有 outcome 都要先落 approved 退款单
        self::assertContains('commit', $db->calls);
        self::assertCount(1, $db->inserts);
        $intent = $service->intents[0];
        self::assertSame(RefundIntent::DIRECT_REFUND, $intent->name());
        self::assertSame(1, $intent->requestId());
        self::assertSame(7, $intent->voucherId());
        self::assertSame(138.0, $intent->refundAmount());
    }

    /** @return array<string,array{0:string,1:bool,2:string,3:array<string,mixed>}> */
    public static function outcomeProvider(): array
    {
        return [
            'manual_review' => ['manual_review_required', true, '渠道当前要求人工复核', [
                'ok' => true, 'outcome' => 'manual-review', 'next_state' => 'manual-review',
                'message' => '渠道当前要求人工复核',
                'funds_effect' => '未发起退款，资金未变化',
                'recommended_next_action' => '按人工审核流程核验后处理',
                'audit_ref' => 'voucher:7',
            ]],
            'preflight_deferred' => ['gateway_preflight_deferred', true, 'x', [
                'ok' => true, 'outcome' => 'deferred', 'next_state' => 'retry',
                'message' => '退款前置校验未通过，后台将自动重试',
                'funds_effect' => '未调用退款渠道，资金未变化',
                'recommended_next_action' => '后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款',
                'audit_ref' => 'voucher:7',
            ]],
            'exception_deferred' => ['gateway_exception_deferred', true, 'x', [
                'ok' => true, 'outcome' => 'deferred', 'next_state' => 'retry',
                'message' => '退款请求已记录，后台补偿任务将继续处理',
                'funds_effect' => '退款尚未完成，资金状态待后台重试确认',
                'recommended_next_action' => '等待后台自动重试，不要重复发起退款',
                'audit_ref' => 'voucher:7',
            ]],
            'failure_deferred' => ['gateway_failure_deferred', true, 'x', [
                'ok' => true, 'outcome' => 'deferred', 'next_state' => 'retry',
                'message' => '退款请求已记录，后台补偿任务将继续处理',
                'funds_effect' => '退款尚未完成，资金状态待后台重试确认',
                'recommended_next_action' => '等待后台自动重试，不要重复发起退款',
                'audit_ref' => 'voucher:7',
            ]],
            'dispatch_unknown' => ['dispatch_outcome_unknown', false, '渠道结果未确认', [
                'ok' => false, 'outcome' => 'dispatch_outcome_unknown', 'next_state' => 'manual-review',
                'message' => '渠道结果未确认',
                'funds_effect' => '退款渠道结果未知，资金状态待人工核对',
                'recommended_next_action' => '已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果',
                'audit_ref' => 'voucher:7',
            ]],
            'external_evidence' => ['external_success_evidence_locked', false, '外部成功证据', [
                'ok' => false, 'outcome' => 'external_success_evidence_locked', 'next_state' => 'manual-review',
                'message' => '外部成功证据',
                'funds_effect' => '退款已有外部成功证据，本地状态待后台同步',
                'recommended_next_action' => '已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入',
                'audit_ref' => 'voucher:7',
            ]],
            'invariant_mismatch' => ['invariant_precondition_mismatch', false, 'x', [
                'ok' => true, 'outcome' => 'deferred', 'next_state' => 'retry',
                'message' => '退款前置校验未通过，后台将自动重试',
                'funds_effect' => '未调用退款渠道，资金未变化',
                'recommended_next_action' => '后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款',
                'audit_ref' => 'voucher:7',
            ]],
            'invariant_unavailable' => ['invariant_precondition_unavailable', false, 'x', [
                'ok' => true, 'outcome' => 'deferred', 'next_state' => 'retry',
                'message' => '退款前置校验未通过，后台将自动重试',
                'funds_effect' => '未调用退款渠道，资金未变化',
                'recommended_next_action' => '后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款',
                'audit_ref' => 'voucher:7',
            ]],
            'synced_terminal' => ['gateway_success_synced', true, '退款成功', [
                'ok' => true, 'outcome' => 'completed', 'next_state' => 'refunded',
                'message' => '退款成功', 'terminal' => true,
                'funds_effect' => '退款已完成，资金状态已更新',
                'recommended_next_action' => '继续处理当前筛选中的下一条订单',
                'audit_ref' => 'voucher:7',
                'amount' => '138.00',
            ]],
            'synced_processing' => ['gateway_success_synced', true, '退款已受理', [
                'ok' => true, 'outcome' => 'processing', 'next_state' => 'refunding',
                'message' => '退款已受理',
                'funds_effect' => '退款已提交，资金结果处理中',
                'recommended_next_action' => '等待支付平台回调确认，不要重复发起退款',
                'audit_ref' => 'voucher:7',
            ]],
            'terminal_sync_deferred' => ['terminal_sync_deferred', true, 'x', [
                'ok' => true, 'outcome' => 'deferred', 'next_state' => 'reconcile',
                'message' => '退款外部状态待后台收尾，请勿重复发起退款',
                'funds_effect' => '退款外部处理结果待后台核对，本地状态待收尾',
                'recommended_next_action' => '等待后台收尾，不要重复发起退款',
                'audit_ref' => 'voucher:7',
            ]],
            'unknown_outcome' => ['some_future_outcome', true, 'x', [
                'ok' => false, 'outcome' => null, 'next_state' => null,
                'funds_effect' => null, 'recommended_next_action' => null,
                'message' => '退款处理异常，请稍后重试',
            ]],
        ];
    }

    public function testHappyPathInsertPayloadAndRefundNumber(): void
    {
        $service = $this->stubService(new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'R1', false, true));
        $db = $this->dbForRefund($this->voucher());

        $result = (new AdminDirectRefund($db, $service))->refund(7, 'admin-tester');

        self::assertTrue($result['success']);
        self::assertSame('refunded', $result['next_state']);

        self::assertCount(1, $db->inserts);
        $insert = $db->inserts[0];
        self::assertSame('wx_refund_requests', $insert['table']);
        $d = $insert['data'];
        self::assertSame(7, $d['voucher_id']);
        self::assertSame('XCABCD12', $d['voucher_code']);
        self::assertSame('o_test', $d['user_openid']);
        self::assertSame('13800138000', $d['user_phone']);
        self::assertSame('管理员直接退款', $d['refund_reason']);
        self::assertSame('138.00', $d['refund_amount'], '退款金额必须等于卡券价格');
        self::assertSame('approved', $d['status']);
        self::assertSame('订单页直接退款', $d['admin_note']);
        self::assertSame('admin-tester', $d['approved_by']);
        self::assertSame(0, $d['retry_count']);
        self::assertMatchesRegularExpression('/^RF\d{14}[a-f0-9]+$/', (string) $d['refund_no'], '缺 wx_refund_id 时必须生成新退款号');
        $nextRetry = strtotime((string) $d['next_retry_at']);
        self::assertGreaterThanOrEqual(time() + 59, $nextRetry, 'cron 延迟约 60 秒');
        self::assertLessThanOrEqual(time() + 61, $nextRetry);

        // attach marker：CAS 写 wx_refund_id
        $attach = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_voucher' && isset($u['data']['wx_refund_id']);
        }));
        self::assertCount(1, $attach);
        self::assertSame('id = ? AND status = ?', $attach[0]['where']);
        self::assertSame([7, 'pending'], $attach[0]['params']);
    }

    public function testRefundNumberReusedFromVoucher(): void
    {
        $service = $this->stubService(new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'RF-OLD', false, false));
        $db = $this->dbForRefund($this->voucher(['wx_refund_id' => '  RF-OLD  ']));

        (new AdminDirectRefund($db, $service))->refund(7, 'admin');

        self::assertSame('RF-OLD', $db->inserts[0]['data']['refund_no'], '必须 trim 后复用既有退款号');
        self::assertSame('RF-OLD', $service->intents[0]->refundNo());
    }
}

/** 脚本化退款执行结果，免网关。 */
final class AdminDirectRefundStubExecution extends RefundExecutionService
{
    private RefundExecutionResult $result;

    /** @var list<RefundIntent> */
    public array $intents = [];

    public function __construct(RefundExecutionResult $result)
    {
        $this->result = $result;
    }

    public function execute(RefundIntent $intent): RefundExecutionResult
    {
        $this->intents[] = $intent;
        return $this->result;
    }
}

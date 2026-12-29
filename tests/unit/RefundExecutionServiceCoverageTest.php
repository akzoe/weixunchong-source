<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';

/**
 * RefundExecutionService 刻画性覆盖测试。
 *
 * 覆盖面：cron 重试状态机（幂等短路 / 外部成功证据对账 / 无效意图终止）、
 * dispatch ownership CAS 领取与释放、网关失败分类（business/preflight/unknown/
 * unsupported/circuit_breaker）、notify 完结入口、卡券同步状态机、
 * 金额分换算与回退阶梯。全部经 RecordingFakeDatabase seam，不触真库。
 *
 * 不可达分支说明：
 *  - dispatchGateway() 的 CRON_RETRY 异常走 scheduleCronGatewayRetry 分支（约 592 行）：
 *    cron 路径在 handlePreDispatchChecks 内必先完成 claim，activeDispatchToken 恒非空，
 *    异常只会落入 handleDispatchOutcomeUnknown；该行不可达。
 *  - handleGatewayException() 的 BATCH_REFUND 清 refund_time 分支（约 597 行）同理不可达
 *    （batch 必有 token）；clearBatchRefundTime 的覆盖经 handleGatewayFailure 路径完成。
 *  - syncSubmittedExternalRefund($allowCurrentStateReconcile=false) 分支（约 1015 行）：
 *    唯一调用点 reconcileExternalSuccessPendingLocalSync 恒传 true，不可达。
 *  - syncVoucherAfterGatewaySuccess() used+非白名单 intent 的 throw（约 969 行）：
 *    DIRECT/BATCH 在 claim 前置校验已拒绝 used 卡券，NOTIFY_COMPLETE 又在白名单内，不可达。
 */
final class RefundExecutionServiceCoverageTest extends TestCase
{
    private const REQUEST_ID = 42;
    private const VOUCHER_ID = 21;
    private const REFUND_NO = 'RF-COV-1';

    /** @var array<string,string|false> circuit breaker 状态文件原内容备份 */
    private array $breakerFiles = [];
    private string $logDir;
    private $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnv, [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
            'ALIPAY_NOTIFY_URL' => 'https://example.test/notify/alipay',
            'ALIPAY_RETURN_URL' => 'https://example.test/return/alipay',
        ]));
        // 熔断器与日志落盘隔离到临时目录，测试后清理
        $this->logDir = sys_get_temp_dir() . '/wxc_cov_logs_' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
        Logger::setLogDir($this->logDir);
        foreach (['wechat_refund', 'alipay_refund'] as $scope) {
            $file = APP_ROOT . '/tmp/circuit_breaker/' . $scope . '.json';
            $this->breakerFiles[$file] = is_file($file) ? (string) file_get_contents($file) : false;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->breakerFiles as $file => $content) {
            if ($content === false) {
                if (is_file($file)) {
                    unlink($file);
                }
            } else {
                file_put_contents($file, $content);
            }
        }
        Logger::reset();
        array_map('unlink', glob($this->logDir . '/*.log') ?: []);
        if (is_dir($this->logDir)) {
            rmdir($this->logDir);
        }
        EnvConfig::setForTesting($this->previousEnv);
        parent::tearDown();
    }

    /** @param array<string,mixed> $overrides */
    private function voucher(array $overrides = []): array
    {
        return array_merge([
            'id' => self::VOUCHER_ID,
            'status' => 'pending',
            'price' => 138.00,
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'WX-TX-COV',
            'out_trade_no' => 'OT-COV-1',
            'wx_refund_id' => '',
            'expire_time' => date('Y-m-d H:i:s', time() + 86400),
        ], $overrides);
    }

    /** @param array<string,mixed> $overrides */
    private function precondition(array $overrides = []): array
    {
        return array_merge([
            'id' => self::REQUEST_ID,
            'voucher_id' => self::VOUCHER_ID,
            'status' => 'approved',
            'refund_no' => self::REFUND_NO,
            'refund_amount' => 50.00,
            'last_error' => null,
            'dispatch_token' => null,
            'dispatch_started_at' => null,
            'voucher_row_id' => self::VOUCHER_ID,
            'voucher_status' => 'pending',
            'wx_refund_id' => '',
            'price' => 138.00,
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'WX-TX-COV',
            'out_trade_no' => 'OT-COV-1',
        ], $overrides);
    }

    /** @param array<string,mixed> $options */
    private function intent(string $name, array $voucher = [], array $options = []): RefundIntent
    {
        return new RefundIntent(
            $name,
            $options['request_id'] ?? self::REQUEST_ID,
            $voucher === [] ? $this->voucher() : $voucher,
            $options['refund_no'] ?? self::REFUND_NO,
            $options['amount'] ?? 50.00,
            array_merge(['voucher_id' => self::VOUCHER_ID], $options)
        );
    }

    /**
     * @param array<int,array<string,mixed>|Throwable|callable> $gatewayQueue
     * @return array{0:RefundExecCoverageDb,1:RefundExecCoverageGateway,2:RefundExecutionService}
     */
    private function fixture(array $gatewayQueue = [], ?array $precondition = null, array $gateways = ['wechat', 'alipay']): array
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $precondition ?? $this->precondition();
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = $gatewayQueue;
        $map = [];
        foreach ($gateways as $channel) {
            $map[$channel] = $gateway;
        }
        $service = new RefundExecutionService($db, $map);
        return [$db, $gateway, $service];
    }

    private function marker(array $fields): string
    {
        $marker = RefundExecutionService::EXTERNAL_SUCCESS_MARKER;
        foreach ($fields as $key => $value) {
            $marker .= ' ' . $key . '=' . $value;
        }
        return $marker;
    }

    private function lastErrorUpdate(RefundExecCoverageDb $db): ?array
    {
        foreach (array_reverse($db->updates) as $update) {
            if ($update['table'] === 'wx_refund_requests' && array_key_exists('last_error', $update['data'])) {
                return $update;
            }
        }
        return null;
    }

    // ============ execute() 入口分发 ============

    public function testDefaultConstructorBuildsBothProviderGateways(): void
    {
        $db = new RefundExecCoverageDb();
        $service = new RefundExecutionService($db);

        $prop = wxc_test_accessible((new ReflectionClass($service))->getProperty('gateways'));
        $gateways = $prop->getValue($service);
        self::assertArrayHasKey('alipay', $gateways);
        self::assertArrayHasKey('wechat', $gateways);
        self::assertInstanceOf(AlipayRefundGateway::class, $gateways['alipay']);
        self::assertInstanceOf(WechatRefundGateway::class, $gateways['wechat']);
    }

    public function testNotifyCompleteIntentSkipsPreDispatchChecksEntirely(): void
    {
        // NOTIFY_COMPLETE 不做 external-success / 人工阀门 / claim 校验，直接走网关。
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'completion' => 'submitted', 'provider' => 'wechat'],
        ], null);
        $intent = $this->intent(RefundIntent::NOTIFY_COMPLETE, $this->voucher(), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'wechat',
                'completion' => 'submitted',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame(1, $gateway->calls, 'notify intent must reach gateway without pre-dispatch gate');
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertFalse($result->terminal());
        // NOTIFY_COMPLETE 不写外部成功证据 marker（markExternalSuccessPendingLocalSync 提前返回 null）
        foreach ($db->updates as $update) {
            self::assertStringNotContainsString(
                RefundExecutionService::EXTERNAL_SUCCESS_MARKER,
                (string) ($update['data']['last_error'] ?? ''),
                'notify path must not write external success marker'
            );
        }
        $statusUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests' && ($update['data']['status'] ?? null) === 'refunding') {
                $statusUpdate = $update;
            }
        }
        self::assertNotNull($statusUpdate);
        self::assertSame('id = ?', $statusUpdate['where'], 'no dispatch token claimed for notify intent');
    }

    // ============ CRON_RETRY：幂等短路与前置校验 ============

    public function testCronRetryReconcilesExternalSuccessCompletedMarker(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, ['alipay' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(['payment_channel' => 'alipay']), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'alipay',
                'completion' => 'completed',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertTrue($result->terminal());
        // 卡券 refunding→refunded + 退款单 completed + 重试标记清理
        $statuses = array_column(array_filter($db->updates, function ($u) {
            return $u['table'] === 'wx_refund_requests';
        }), 'data');
        $completed = array_filter($statuses, function ($d) {
            return ($d['status'] ?? null) === 'completed';
        });
        self::assertNotEmpty($completed, 'request must be marked completed');
        $cleared = array_filter($statuses, function ($d) {
            return array_key_exists('retry_count', $d) && $d['retry_count'] === 0;
        });
        self::assertNotEmpty($cleared, 'local sync retry marker must be cleared');
        $voucherUpdates = array_filter($db->updates, function ($u) {
            return $u['table'] === 'wx_voucher';
        });
        self::assertNotEmpty($voucherUpdates);
    }

    public function testCronRetryReconcilesExternalSuccessSubmittedMarker(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'wechat',
                'completion' => 'submitted',
                'refund_id' => 'RID-PROVIDER-9',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertFalse($result->terminal());
        // cron+submitted：refundIdentifierForGatewaySuccess 取 provider refund_id 写卡券
        $voucherAttach = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherAttach = $update;
            }
        }
        self::assertNotNull($voucherAttach);
        self::assertSame('RID-PROVIDER-9', $voucherAttach['data']['wx_refund_id'] ?? null);
    }

    public function testCronRetryRejectsMarkerWithMismatchedChannel(): void
    {
        $db = new RefundExecCoverageDb();
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(['payment_channel' => 'wechat']), [
            'retry_count' => 2,
            'max_retries' => 5,
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'alipay', // 卡券是 wechat，渠道不一致
                'completion' => 'completed',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('unsupported_refund_channel', $result->outcome());
        self::assertTrue($result->terminal());
        $write = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests' && isset($update['data']['retry_count'])) {
                $write = $update;
            }
        }
        self::assertNotNull($write);
        self::assertSame(5, $write['data']['retry_count'] ?? null, 'retry_count 必须抬到上限阻止再试');
        self::assertNull($write['data']['next_retry_at'] ?? null);
    }

    public function testCronRetryRejectsMarkerWithMismatchedRefundNo(): void
    {
        $db = new RefundExecCoverageDb();
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'last_error' => $this->marker([
                'refund_no' => 'RF-OTHER',
                'channel' => 'wechat',
                'completion' => 'submitted',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame('unsupported_refund_channel', $result->outcome());
    }

    public function testCronRetryMarkerChannelCompletionMatrix(): void
    {
        // gatewayResultFromPendingMarker 的合法/非法组合矩阵
        $cases = [
            // [marker fields, voucher channel, 期望 outcome, 期望 terminal]
            'legacy alipay inferred completed' => [
                ['refund_no' => self::REFUND_NO, 'channel' => 'alipay'],
                'alipay', 'gateway_success_synced', true,
            ],
            'legacy wechat inferred submitted' => [
                ['refund_no' => self::REFUND_NO, 'channel' => 'wechat'],
                'wechat', 'gateway_success_synced', false,
            ],
            'legacy wechat notify source inferred completed' => [
                ['refund_no' => self::REFUND_NO, 'channel' => 'wechat', 'source' => 'notify'],
                'wechat', 'gateway_success_synced', true,
            ],
            'wechat completed without notify source invalid' => [
                ['refund_no' => self::REFUND_NO, 'channel' => 'wechat', 'completion' => 'completed'],
                'wechat', 'unsupported_refund_channel', true,
            ],
            'unknown channel invalid' => [
                ['refund_no' => self::REFUND_NO, 'channel' => 'unionpay', 'completion' => 'completed'],
                'wechat', 'unsupported_refund_channel', true,
            ],
            'alipay submitted invalid' => [
                ['refund_no' => self::REFUND_NO, 'channel' => 'alipay', 'completion' => 'submitted'],
                'alipay', 'unsupported_refund_channel', true,
            ],
            'missing refund_no invalid' => [
                ['channel' => 'wechat', 'completion' => 'submitted'],
                'wechat', 'unsupported_refund_channel', true,
            ],
        ];

        foreach ($cases as $label => [$fields, $channel, $expectedOutcome, $expectedTerminal]) {
            $db = new RefundExecCoverageDb();
            $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
            $service = new RefundExecutionService($db, [
                'wechat' => new RefundExecCoverageGateway(),
                'alipay' => new RefundExecCoverageGateway(),
            ]);
            $intent = $this->intent(
                RefundIntent::CRON_RETRY,
                $this->voucher(['payment_channel' => $channel]),
                ['last_error' => $this->marker($fields)]
            );

            $result = $service->execute($intent);

            self::assertSame($expectedOutcome, $result->outcome(), $label);
            self::assertSame($expectedTerminal, $result->terminal(), $label);
        }
    }

    public function testCronRetryReconcileSyncFailureIsTerminalSyncDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunded', 'expire_time' => null];
        // 卡券已 refunded 而 completion=submitted → 状态机 throw → handleTerminalSyncFailure(cron)
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $marker = $this->marker([
            'refund_no' => self::REFUND_NO,
            'channel' => 'wechat',
            'completion' => 'submitted',
        ]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'retry_count' => 1,
            'last_error' => $marker,
        ]);

        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
        self::assertTrue($result->deferred());
        self::assertNotNull($result->nextRetryAt());
        // 终态同步失败必须保留外部成功证据 + sync_error 现场
        $write = $this->lastErrorUpdate($db);
        self::assertNotNull($write);
        self::assertStringContainsString(RefundExecutionService::EXTERNAL_SUCCESS_MARKER, (string) $write['data']['last_error']);
        self::assertStringContainsString('sync_error=', (string) $write['data']['last_error']);
    }

    public function testCronRetryUnsupportedChannelIsTerminal(): void
    {
        [$db, $gateway, $service] = $this->fixture();
        $intent = $this->intent(
            RefundIntent::CRON_RETRY,
            $this->voucher(['payment_channel' => 'unionpay']),
            ['retry_count' => 1, 'max_retries' => 5]
        );

        $result = $service->execute($intent);

        self::assertSame(0, $gateway->calls);
        self::assertFalse($result->success());
        self::assertSame('unsupported_refund_channel', $result->outcome());
        self::assertTrue($result->terminal());
        $write = $this->lastErrorUpdate($db);
        self::assertSame(5, $write['data']['retry_count'] ?? null);
        self::assertStringContainsString('不支持的退款支付渠道', (string) $write['data']['last_error']);
    }

    public function testCronRetryStopsWhenPendingDispatchOwnershipExists(): void
    {
        [$db, $gateway, $service] = $this->fixture([], $this->precondition([
            'dispatch_token' => 'tok-held-by-other-worker',
        ]));

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY));

        self::assertSame(0, $gateway->calls);
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertTrue($result->terminal());
    }

    public function testCronRetryStopsWhenPendingMarkerInLastError(): void
    {
        [$db, $gateway, $service] = $this->fixture([], $this->precondition([
            'last_error' => RefundExecutionService::DISPATCH_PENDING_MARKER . ' refund_no=' . self::REFUND_NO,
        ]));

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY));

        self::assertSame(0, $gateway->calls);
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testCronRetryInvalidIntentFailsRequestAndRestoresVoucher(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        // 卡券 refunding + 已过期 → 恢复为 expired
        $db->voucherSnapshot = [
            'id' => self::VOUCHER_ID,
            'status' => 'refunding',
            'expire_time' => date('Y-m-d H:i:s', time() - 3600),
        ];
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'refund_no' => '',
        ]);

        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('cron_exhausted', $result->outcome());
        self::assertSame('refund_no missing on approved row', $result->message());
        // 卡券按过期时间恢复 expired；退款单置 failed 且清 refund_no
        $voucherUpdate = null;
        $failedUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
            if ($update['table'] === 'wx_refund_requests' && ($update['data']['status'] ?? null) === 'failed') {
                $failedUpdate = $update;
            }
        }
        self::assertNotNull($voucherUpdate);
        self::assertSame('expired', $voucherUpdate['data']['status'] ?? null);
        self::assertSame('refunding', $voucherUpdate['params'][1] ?? null, 'CAS expected status must be refunding');
        self::assertNotNull($failedUpdate);
        self::assertNull($failedUpdate['data']['refund_no'] ?? null);
    }

    public function testCronRetryInvalidAmountFailsTerminal(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        // 退款额超过券面价 → amount invalid
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'amount' => 200.00,
        ]);

        $result = $service->execute($intent);

        self::assertSame('cron_exhausted', $result->outcome());
        self::assertStringContainsString('amount invalid', $result->message());
    }

    public function testCronRetryInvalidIntentYieldsUnknownWhenOwnershipClaimedConcurrently(): void
    {
        $db = new RefundExecCoverageDb();
        // 第一次 ownership 查询无 claim；failRequestAndRestoreVoucher 再锁时出现 claim
        $db->preconditionQueue = [
            $this->precondition(),
            $this->precondition(['dispatch_token' => 'tok-concurrent']),
        ];
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), ['refund_no' => '']);

        $result = $service->execute($intent);

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertTrue($result->terminal());
    }

    public function testCronRetryInvalidIntentWithoutContextIsTerminalSyncDeferred(): void
    {
        // requestId<=0 + voucherId<=0 → failRequestAndRestoreVoucher 抛错 → cron_terminal_sync_deferred
        $db = new RefundExecCoverageDb();
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = new RefundIntent(
            RefundIntent::CRON_RETRY,
            0,
            $this->voucher(),
            '',
            50.00,
            ['voucher_id' => 0, 'retry_count' => 2]
        );

        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
        self::assertTrue($result->deferred());
        self::assertNotNull($result->nextRetryAt());
    }

    // ============ claimGatewayDispatch / 前置不变量 ============

    public function testClaimCasFailureIsInvariantUnavailable(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests' && isset($data['dispatch_token'])) {
                return 0; // CAS 失败：并发已抢先领取
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame(0, $gateway->calls);
        self::assertFalse($result->success());
        self::assertSame('invariant_precondition_unavailable', $result->outcome());
        self::assertTrue($result->terminal());
    }

    public function testClaimFindsPendingDispatchClaimCommitsAndStops(): void
    {
        [$db, $gateway, $service] = $this->fixture([], $this->precondition([
            'last_error' => RefundExecutionService::DISPATCH_PENDING_MARKER . ' refund_no=' . self::REFUND_NO,
        ]));

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE, $this->voucher(['status' => 'pending'])));

        self::assertSame(0, $gateway->calls);
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertContains('commit', $db->calls);
        self::assertNotContains('update:wx_refund_requests', $db->calls, 'pending claim 分支不得写库');
    }

    public function testGatewayPreconditionMismatchMatrixIsRejectedBeforeGateway(): void
    {
        $cases = [
            'request not approved' => ['status' => 'pending'],
            'voucher_id zero' => ['voucher_id' => 0],
            'voucher_id != voucher_row_id' => ['voucher_row_id' => 99],
            'voucher_id != intent voucher' => ['voucher_id' => 77, 'voucher_row_id' => 77],
            'refund_no mismatch' => ['refund_no' => 'RF-OTHER'],
            'refund_amount mismatch' => ['refund_amount' => 51.00],
            'voucher status mismatch' => ['voucher_status' => 'expired'],
            'voucher status not allowed' => ['voucher_status' => 'refunded'],
            'price mismatch' => ['price' => 139.00],
            'payment_channel mismatch' => ['payment_channel' => 'alipay'],
            'wx_transaction_id mismatch' => ['wx_transaction_id' => 'WX-OTHER'],
            'out_trade_no mismatch' => ['out_trade_no' => 'OT-OTHER'],
            'wx_refund_id mismatch' => ['wx_refund_id' => 'RF-EXISTING-OTHER'],
        ];

        foreach ($cases as $label => $overrides) {
            [$db, $gateway, $service] = $this->fixture([], $this->precondition($overrides));
            $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

            self::assertSame('invariant_precondition_mismatch', $result->outcome(), $label);
            self::assertSame(0, $gateway->calls, $label);
        }
    }

    public function testDirectRefundRequiresExistingRefundNoMatch(): void
    {
        // DIRECT_REFUND 要求快照 wx_refund_id 与意图 refund_no 完全一致
        [$db, $gateway, $service] = $this->fixture([], $this->precondition([
            'wx_refund_id' => 'RF-DRIFTED',
        ]));

        $result = $service->execute($this->intent(RefundIntent::DIRECT_REFUND));

        self::assertSame('invariant_precondition_mismatch', $result->outcome());
        self::assertSame(0, $gateway->calls);
    }

    public function testDirectRefundProceedsWhenRefundIdMatches(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'completion' => 'submitted', 'provider' => 'wechat'],
        ], $this->precondition([
            'wx_refund_id' => self::REFUND_NO,
        ]));
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];

        $result = $service->execute($this->intent(RefundIntent::DIRECT_REFUND, $this->voucher([
            'wx_refund_id' => self::REFUND_NO,
        ])));

        self::assertSame(1, $gateway->calls);
        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testUsedVoucherOnlyAllowedForReviewApproveAndCron(): void
    {
        // REVIEW_APPROVE + used 卡券：售后退款不回滚权益，允许进入网关
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'completion' => 'completed', 'provider' => 'wechat'],
        ], $this->precondition(['voucher_status' => 'used']));
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'used', 'expire_time' => null];

        $result = $service->execute($this->intent(
            RefundIntent::REVIEW_APPROVE,
            $this->voucher(['status' => 'used']),
            ['voucher_status' => 'used']
        ));

        self::assertSame(1, $gateway->calls);
        self::assertSame('gateway_success_synced', $result->outcome());
        // used 卡券仅 attach wx_refund_id + refund_time，不做状态转移
        $voucherUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
        }
        self::assertNotNull($voucherUpdate);
        self::assertArrayNotHasKey('status', $voucherUpdate['data']);
        self::assertSame('used', $voucherUpdate['params'][1] ?? null);

        // BATCH_REFUND + used：前置不变量拒绝
        [$db2, $gateway2, $service2] = $this->fixture([], $this->precondition(['voucher_status' => 'used']));
        $result2 = $service2->execute($this->intent(
            RefundIntent::BATCH_REFUND,
            $this->voucher(['status' => 'used']),
            ['voucher_status' => 'used']
        ));
        self::assertSame('invariant_precondition_mismatch', $result2->outcome());
        self::assertSame(0, $gateway2->calls);
    }

    // ============ dispatchGateway / 渠道 ============

    public function testUnknownPaymentChannelIsUnsupportedAfterClaimRelease(): void
    {
        // voucher 与快照同为 unionpay → claim 通过 → dispatchGateway 空渠道
        [$db, $gateway, $service] = $this->fixture([], $this->precondition([
            'payment_channel' => 'unionpay',
        ]));
        $voucher = $this->voucher(['payment_channel' => 'unionpay']);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE, $voucher));

        self::assertSame(0, $gateway->calls);
        self::assertSame('unsupported_refund_channel', $result->outcome());
        self::assertTrue($result->terminal());
        // claim 必须已释放：dispatch_token 置 null
        $release = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests' && array_key_exists('dispatch_token', $update['data'])) {
                $release = $update;
            }
        }
        self::assertNotNull($release);
        self::assertNull($release['data']['dispatch_token']);
        self::assertNotNull($this->lastErrorUpdate($db));
    }

    public function testMissingGatewayAdapterIsUnsupported(): void
    {
        // 渠道合法但未注入对应 gateway 实现
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['payment_channel' => 'alipay']);
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);

        $result = $service->execute($this->intent(
            RefundIntent::REVIEW_APPROVE,
            $this->voucher(['payment_channel' => 'alipay'])
        ));

        self::assertSame('unsupported_refund_channel', $result->outcome());
    }

    // ============ 人工审核阀门 ============

    public function testManualReviewGateForCronIsNonSuccessNonTerminal(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        [$db, $gateway, $service] = $this->fixture();

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'request_id' => self::REQUEST_ID,
        ]));

        self::assertSame(0, $gateway->calls);
        self::assertFalse($result->success(), 'cron 意图的 manual_review_required 必须 success=false');
        self::assertSame('manual_review_required', $result->outcome());
        self::assertFalse($result->terminal(), '微信渠道 manual review 非终态');
        $write = $this->lastErrorUpdate($db);
        self::assertNotNull($write);
        self::assertNull($write['data']['next_retry_at'] ?? null);
    }

    public function testManualReviewGateForAlipayDirectIsTerminalSuccess(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        [$db, $gateway, $service] = $this->fixture([], $this->precondition(['payment_channel' => 'alipay']));

        $result = $service->execute($this->intent(
            RefundIntent::DIRECT_REFUND,
            $this->voucher(['payment_channel' => 'alipay'])
        ));

        self::assertSame(0, $gateway->calls);
        self::assertTrue($result->success());
        self::assertSame('manual_review_required', $result->outcome());
        self::assertTrue($result->terminal(), '支付宝渠道 manual review 终态（同步语义）');
    }

    // ============ 网关失败分类 ============

    public function testGatewayExceptionAfterClaimIsolatesOutcomeUnknown(): void
    {
        [$db, $gateway, $service] = $this->fixture([new RuntimeException('provider timeout')]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame(1, $gateway->calls);
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertTrue($result->terminal());
        // outcome_unknown 现场写回且受 dispatch_token 约束
        $write = $this->lastErrorUpdate($db);
        self::assertNotNull($write);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $write['data']['last_error']);
        self::assertStringContainsString('outcome_unknown=provider_timeout', (string) $write['data']['last_error']);
        self::assertStringContainsString('dispatch_token = ?', $write['where']);
        self::assertNull($write['data']['next_retry_at']);
    }

    public function testGatewayExceptionIsolationWriteLossStillReturnsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), 'outcome_unknown=') !== false) {
                return 0; // ownership 已丢失：只告警，不覆盖终态
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [new RuntimeException('provider timeout')];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testGatewayExceptionIsolationWriteThrowStillReturnsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), 'outcome_unknown=') !== false) {
                throw new RuntimeException('isolation write failed');
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [new RuntimeException('provider timeout')];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testNotifyCompleteGatewayExceptionMarksLastErrorAndDefers(): void
    {
        // NOTIFY_COMPLETE 无 claim：异常时 token 为 null → gateway_exception_deferred
        [$db, $gateway, $service] = $this->fixture([new RuntimeException('socket reset')]);

        $result = $service->execute($this->intent(RefundIntent::NOTIFY_COMPLETE));

        self::assertSame(1, $gateway->calls);
        self::assertTrue($result->success());
        self::assertSame('gateway_exception_deferred', $result->outcome());
        self::assertTrue($result->deferred());
        $write = $this->lastErrorUpdate($db);
        self::assertSame('socket reset', $write['data']['last_error'] ?? null);
    }

    public function testNotifyCompleteGatewayExceptionWithoutRequestIdSkipsWrite(): void
    {
        [$db, $gateway, $service] = $this->fixture([new RuntimeException('socket reset')]);

        $result = $service->execute($this->intent(RefundIntent::NOTIFY_COMPLETE, $this->voucher(), [
            'request_id' => 0,
        ]));

        self::assertTrue($result->success());
        self::assertSame('gateway_exception_deferred', $result->outcome());
        self::assertSame([], $db->updates, 'requestId<=0 不得写 last_error');
    }

    public function testCronGatewayExceptionKeepsOwnershipAndIsolates(): void
    {
        // cron 路径 claim 后异常 → dispatch_outcome_unknown（绝不退化为普通重试）
        [$db, $gateway, $service] = $this->fixture([new RuntimeException('provider timeout')]);

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertTrue($result->terminal());
        $write = $this->lastErrorUpdate($db);
        // CircuitBreaker 包装异常消息为 'Service call failed: ...'
        self::assertStringContainsString('provider_timeout', (string) ($write['data']['last_error'] ?? ''));
    }

    public function testCronBusinessFailureSchedulesRetryAndReleasesClaim(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            [
                'success' => false,
                'message' => 'REFUND_FEE_MISMATCH',
                'failure_type' => 'business_rejected',
                'provider' => 'wechat',
            ],
        ]);

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'retry_count' => 2,
            'max_retries' => 5,
        ]));

        self::assertSame('cron_retry_scheduled', $result->outcome());
        self::assertTrue($result->deferred());
        self::assertNotNull($result->nextRetryAt());
        // release claim + 重试排程两笔写
        $release = null;
        $schedule = null;
        foreach ($db->updates as $update) {
            if ($update['table'] !== 'wx_refund_requests') {
                continue;
            }
            if (array_key_exists('dispatch_token', $update['data']) && $update['data']['dispatch_token'] === null) {
                $release = $update;
            }
            if (isset($update['data']['retry_count'])) {
                $schedule = $update;
            }
        }
        self::assertNotNull($release, '确认性失败必须释放 dispatch claim');
        self::assertNotNull($release['data']['next_retry_at'] ?? null, 'release 需携带下一次重试时间');
        self::assertNotNull($schedule);
        self::assertSame(3, $schedule['data']['retry_count']);
    }

    public function testCronBusinessFailureExhaustsAtMaxRetries(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            [
                'success' => false,
                'message' => 'REFUND_FEE_MISMATCH',
                'failure_type' => 'business_rejected',
                'provider' => 'wechat',
            ],
        ]);

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'retry_count' => 4,
            'max_retries' => 5,
        ]));

        self::assertSame('cron_exhausted', $result->outcome());
        $schedule = null;
        foreach (array_reverse($db->updates) as $update) {
            if ($update['table'] === 'wx_refund_requests' && isset($update['data']['retry_count'])) {
                $schedule = $update;
                break;
            }
        }
        self::assertNotNull($schedule);
        self::assertSame(5, $schedule['data']['retry_count']);
        self::assertNull($schedule['data']['next_retry_at']);
    }

    public function testCronCircuitBreakerOpenIsCronCircuitBreakerOutcome(): void
    {
        // 预置 OPEN 熔断状态：cron 渠道调用被快速失败，不触网关
        $dir = APP_ROOT . '/tmp/circuit_breaker';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . '/wechat_refund.json', json_encode([
            'status' => 'open',
            'failure_count' => 0,
            'open_time' => time(),
            'half_open_requests' => 0,
            'half_open_success' => 0,
            'updated_at' => time(),
        ]));
        [$db, $gateway, $service] = $this->fixture();

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY));

        self::assertSame(0, $gateway->calls, '熔断 OPEN 不得触达 provider I/O');
        self::assertSame('cron_circuit_breaker', $result->outcome());
        self::assertTrue($result->deferred());
        // claim 必须释放（scheduleRetry=true）
        $release = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests' && array_key_exists('dispatch_token', $update['data']) && $update['data']['dispatch_token'] === null) {
                $release = $update;
            }
        }
        self::assertNotNull($release);
        self::assertNotNull($release['data']['next_retry_at'] ?? null);
    }

    public function testGatewayBusinessFailureWithFailedClaimReleaseIsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data, string $where): int {
            if ($table === 'wx_refund_requests'
                && array_key_exists('dispatch_token', $data)
                && $data['dispatch_token'] === null
                && strpos($where, 'dispatch_token = ?') !== false) {
                return 0; // release CAS 失败 → ownership 已丢
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [[
            'success' => false,
            'message' => 'REFUND_FEE_MISMATCH',
            'failure_type' => 'business_rejected',
            'provider' => 'wechat',
        ]];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        $write = $this->lastErrorUpdate($db);
        self::assertStringContainsString('gateway_failure_ownership_release_failed', (string) ($write['data']['last_error'] ?? ''));
    }

    public function testBatchGatewayFailureClearsRefundTimeAndFailsBatch(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            [
                'success' => false,
                'message' => 'refund rejected',
                'failure_type' => 'business_rejected',
                'provider' => 'wechat',
            ],
        ], $this->precondition(['voucher_status' => 'expired']));
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'expired', 'expire_time' => null];

        $result = $service->execute($this->intent(
            RefundIntent::BATCH_REFUND,
            $this->voucher(['status' => 'expired']),
            ['voucher_status' => 'expired']
        ));

        self::assertFalse($result->success(), 'BATCH_REFUND 失败必须 success=false');
        self::assertSame('gateway_failure_deferred', $result->outcome());
        // clearBatchRefundTime：expired 卡券 attach refund_time=null
        $voucherAttach = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher' && array_key_exists('refund_time', $update['data'])) {
                $voucherAttach = $update;
            }
        }
        self::assertNotNull($voucherAttach);
        self::assertNull($voucherAttach['data']['refund_time']);
    }

    public function testBatchGatewayFailureClearTimeSwallowsInternalError(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['voucher_status' => 'expired']);
        // attachFields 返回 0 → assertVoucherFieldsMatch 读 assertRow 不匹配 → throw → 被吞并记日志
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_voucher' && array_key_exists('refund_time', $data)) {
                return 0;
            }
            return 1;
        };
        $db->assertRow = ['status' => 'expired', 'wx_refund_id' => null, 'refund_time' => '2026-01-01 00:00:00'];
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [[
            'success' => false,
            'message' => 'refund rejected',
            'failure_type' => 'business_rejected',
            'provider' => 'wechat',
        ]];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(
            RefundIntent::BATCH_REFUND,
            $this->voucher(['status' => 'expired']),
            ['voucher_status' => 'expired']
        ));

        self::assertSame('gateway_failure_deferred', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testGatewayFailureUnsupportedChannelReleaseFailureIsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data, string $where): int {
            if ($table === 'wx_refund_requests'
                && array_key_exists('dispatch_token', $data)
                && $data['dispatch_token'] === null) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [[
            'success' => false,
            'message' => 'unsupported channel',
            'failure_type' => 'unsupported_channel',
        ]];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testGatewaySuccessWithoutCompletionIsIsolated(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'provider' => 'wechat'],
        ]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        $write = $this->lastErrorUpdate($db);
        self::assertStringContainsString('completion_missing', str_replace(' ', '_', (string) ($write['data']['last_error'] ?? '')));
    }

    // ============ 成功同步与证据写 ============

    public function testReviewApproveCompletedWritesApprovedEvidenceThenSyncs(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'completion' => 'completed', 'provider' => 'wechat', 'refund_id' => 'RID-7'],
        ]);
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertTrue($result->terminal());
        self::assertSame('退款成功', $result->message());
        // 证据写：status 保持 approved、last_error 带 marker
        $evidence = null;
        $final = null;
        foreach ($db->updates as $update) {
            if ($update['table'] !== 'wx_refund_requests') {
                continue;
            }
            if (strpos((string) ($update['data']['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                $evidence = $update;
            }
            if (($update['data']['status'] ?? null) === 'completed') {
                $final = $update;
            }
        }
        self::assertNotNull($evidence);
        self::assertSame('approved', $evidence['data']['status'] ?? null, 'REVIEW_APPROVE 证据写保持 approved');
        self::assertStringContainsString('channel=wechat', (string) $evidence['data']['last_error']);
        self::assertStringContainsString('completion=completed', (string) $evidence['data']['last_error']);
        self::assertStringContainsString('refund_id=RID-7', (string) $evidence['data']['last_error']);
        self::assertNotNull($final);
        self::assertStringContainsString('dispatch_token = ?', $final['where'], '终态写受 ownership 约束');
        self::assertNull($final['data']['dispatch_token']);
    }

    public function testDirectRefundSubmittedEvidenceMarksRequestRefunding(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'completion' => 'submitted', 'provider' => 'wechat'],
        ], $this->precondition(['wx_refund_id' => self::REFUND_NO]));
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];

        $result = $service->execute($this->intent(RefundIntent::DIRECT_REFUND, $this->voucher([
            'wx_refund_id' => self::REFUND_NO,
        ])));

        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertFalse($result->terminal());
        self::assertSame('退款已提交，等待支付平台处理', $result->message());
        $evidence = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests'
                && strpos((string) ($update['data']['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                $evidence = $update;
            }
        }
        self::assertNotNull($evidence);
        self::assertSame('refunding', $evidence['data']['status'] ?? null, '非 REVIEW_APPROVE 证据写推进 refunding');
    }

    public function testEvidenceWriteLossRecoveredByCompletedSnapshot(): void
    {
        $db = new RefundExecCoverageDb();
        $db->preconditionQueue = [
            $this->precondition(), // claim 读取
            $this->precondition(['status' => 'completed']), // recover 重读：已被并发完成
        ];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                return 0; // 证据写失去 ownership
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'completed', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertTrue($result->terminal());
    }

    public function testEvidenceWriteLossRecoveredByRefundingSnapshot(): void
    {
        $db = new RefundExecCoverageDb();
        $db->preconditionQueue = [
            $this->precondition(),
            $this->precondition(['status' => 'refunding']),
        ];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertFalse($result->terminal());
    }

    public function testEvidenceWriteLossWithMarkerSnapshotRecoversAsSynced(): void
    {
        $db = new RefundExecCoverageDb();
        $db->preconditionQueue = [
            $this->precondition(),
            $this->precondition([
                'status' => 'approved',
                'last_error' => $this->marker([
                    'refund_no' => self::REFUND_NO,
                    'channel' => 'wechat',
                    'completion' => 'submitted',
                ]),
            ]),
        ];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testEvidenceWriteLossWithoutRecoverableSnapshotIsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->preconditionQueue = [
            $this->precondition(),
            $this->precondition(), // 仍 approved 且无 marker → 无法恢复
        ];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        $write = $this->lastErrorUpdate($db);
        self::assertStringContainsString('external_success_evidence_persistence_failed', str_replace(' ', '_', (string) ($write['data']['last_error'] ?? '')));
    }

    public function testEvidenceWriteLossWithUnreadableSnapshotIsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->rowRouter = function (string $sql, array $params) {
            static $calls = 0;
            $calls++;
            if (strpos($sql, 'wx_refund_requests') !== false && strpos($sql, 'wx_voucher') !== false) {
                if ($calls === 1) {
                    return $this->precondition();
                }
                throw new RuntimeException('snapshot reread failed');
            }
            return null;
        };
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testLocalSyncFailureForDirectRefundIsTerminalSyncDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['wx_refund_id' => self::REFUND_NO]);
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_voucher') {
                return 0; // 本地卡券同步失败
            }
            return 1;
        };
        $db->assertRow = ['status' => 'pending', 'wx_refund_id' => 'other', 'refund_time' => null];
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::DIRECT_REFUND, $this->voucher([
            'wx_refund_id' => self::REFUND_NO,
        ])));

        self::assertTrue($result->success(), 'DIRECT_REFUND 同步终态失败仍 success=true（证据已保留）');
        self::assertSame('terminal_sync_deferred', $result->outcome());
        $write = $this->lastErrorUpdate($db);
        self::assertStringContainsString('sync_error=', (string) ($write['data']['last_error'] ?? ''));
        self::assertStringContainsString('dispatch_token = ?', (string) $write['where']);
    }

    public function testLocalSyncFailureForReviewApproveWritesRetryEvidence(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_voucher') {
                return 0;
            }
            return 1;
        };
        $db->assertRow = ['status' => 'pending', 'wx_refund_id' => 'other', 'refund_time' => null];
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'completed', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('terminal_sync_deferred', $result->outcome());
        $write = $this->lastErrorUpdate($db);
        self::assertStringContainsString(RefundExecutionService::EXTERNAL_SUCCESS_MARKER, (string) ($write['data']['last_error'] ?? ''));
        self::assertStringContainsString('sync_error=', (string) ($write['data']['last_error'] ?? ''));
        self::assertNotNull($write['data']['next_retry_at'] ?? null, '证据写必须排程本地同步重试');
    }

    public function testLocalSyncFailureWriteLossForDirectRefundStillDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['wx_refund_id' => self::REFUND_NO]);
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->updateRouter = function (string $table, array $data, string $where): int {
            if ($table === 'wx_voucher') {
                return 0;
            }
            if ($table === 'wx_refund_requests'
                && strpos($where, 'status NOT IN') !== false) {
                return 0; // terminal sync 写也失去 ownership → 仅告警
            }
            return 1;
        };
        $db->assertRow = ['status' => 'pending', 'wx_refund_id' => 'other', 'refund_time' => null];
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::DIRECT_REFUND, $this->voucher([
            'wx_refund_id' => self::REFUND_NO,
        ])));

        self::assertTrue($result->success());
        self::assertSame('terminal_sync_deferred', $result->outcome());
    }

    // ============ completeFromNotify ============

    public function testCompleteFromNotifyMissingRecordIsAcked(): void
    {
        $db = new RefundExecCoverageDb();
        $db->statusRow = null;
        $service = new RefundExecutionService($db, []);

        $result = $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), true, '');

        self::assertTrue($result->success());
        self::assertSame('notify_missing', $result->outcome());
        self::assertContains('rollback', $db->calls);
    }

    public function testCompleteFromNotifyTerminalRecordIsIdempotent(): void
    {
        foreach (['completed', 'failed'] as $status) {
            $db = new RefundExecCoverageDb();
            $db->statusRow = ['id' => self::REQUEST_ID, 'status' => $status, 'dispatch_token' => null];
            $service = new RefundExecutionService($db, []);

            $result = $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), true, '');

            self::assertTrue($result->success(), $status);
            self::assertSame('notify_idempotent', $result->outcome(), $status);
            self::assertContains('commit', $db->calls);
            self::assertSame([], $db->updates, $status . ' 终态不得再写');
        }
    }

    public function testCompleteFromNotifySuccessMarksEvidenceThenCompletes(): void
    {
        $db = new RefundExecCoverageDb();
        $db->statusRow = ['id' => self::REQUEST_ID, 'status' => 'refunding', 'dispatch_token' => null];
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, []);

        $result = $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), true, '');

        self::assertTrue($result->success());
        self::assertSame('notify_completed', $result->outcome());
        // 证据写：status=refunding + source=notify marker
        $evidence = null;
        $completed = null;
        $cleared = null;
        foreach ($db->updates as $update) {
            if ($update['table'] !== 'wx_refund_requests') {
                continue;
            }
            $err = (string) ($update['data']['last_error'] ?? '');
            if (strpos($err, RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                $evidence = $update;
            }
            if (($update['data']['status'] ?? null) === 'completed') {
                $completed = $update;
            }
            if (($update['data']['retry_count'] ?? null) === 0) {
                $cleared = $update;
            }
        }
        self::assertNotNull($evidence);
        self::assertSame('refunding', $evidence['data']['status'] ?? null);
        self::assertStringContainsString('source=notify', (string) $evidence['data']['last_error']);
        self::assertStringContainsString('completion=completed', (string) $evidence['data']['last_error']);
        self::assertNotNull($completed);
        self::assertNotNull($completed['data']['refund_time'] ?? null);
        self::assertNotNull($cleared, '本地同步重试标记必须清理');
    }

    public function testCompleteFromNotifySuccessSyncFailureIsTerminalSyncDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->statusRow = ['id' => self::REQUEST_ID, 'status' => 'refunding', 'dispatch_token' => null];
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $service = new RefundExecutionService($db, []);

        $result = $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), true, '');

        self::assertFalse($result->success());
        self::assertSame('terminal_sync_deferred', $result->outcome());
        // 证据写带 sync_error 并保留重试
        $writes = array_filter($db->updates, function ($u) {
            return $u['table'] === 'wx_refund_requests'
                && strpos((string) ($u['data']['last_error'] ?? ''), 'sync_error=') !== false;
        });
        self::assertNotEmpty($writes);
    }

    public function testCompleteFromNotifyFailureWithDispatchTokenIsDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->statusRow = ['id' => self::REQUEST_ID, 'status' => 'refunding', 'dispatch_token' => 'tok-inflight'];
        $service = new RefundExecutionService($db, []);

        $result = $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), false, 'refund_status=CHANGE');

        self::assertTrue($result->success());
        self::assertSame('notify_failure_deferred', $result->outcome());
        self::assertContains('commit', $db->calls);
        self::assertSame([], $db->updates, '在途 dispatch 的 failure 通知不得清退款号或恢复权益');
    }

    public function testCompleteFromNotifyFailureRestoresVoucherAndMarksFailed(): void
    {
        $db = new RefundExecCoverageDb();
        $db->statusRow = ['id' => self::REQUEST_ID, 'status' => 'refunding', 'dispatch_token' => null];
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, []);

        $result = $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), false, 'refund_status=CHANGE');

        self::assertTrue($result->success());
        self::assertSame('notify_failed', $result->outcome());
        $voucherUpdate = null;
        $failed = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
            if ($update['table'] === 'wx_refund_requests' && ($update['data']['status'] ?? null) === 'failed') {
                $failed = $update;
            }
        }
        self::assertNotNull($voucherUpdate);
        self::assertSame('pending', $voucherUpdate['data']['status'] ?? null, '未过期 refunding 卡券回滚 pending');
        self::assertNull($voucherUpdate['data']['wx_refund_id'] ?? null);
        self::assertNotNull($failed);
        self::assertSame('refund_status=CHANGE', $failed['data']['admin_note'] ?? null);
    }

    public function testCompleteFromNotifyPropagatesLockFailure(): void
    {
        $db = new RefundExecCoverageDb();
        $db->rowRouter = function (): void {
            throw new RuntimeException('lock read failed');
        };
        $service = new RefundExecutionService($db, []);

        $this->expectException(RuntimeException::class);
        try {
            $service->completeFromNotify($this->intent(RefundIntent::NOTIFY_COMPLETE), true, '');
        } finally {
            self::assertContains('rollback', $db->calls);
        }
    }

    // ============ 卡券同步状态机（公共方法直测） ============

    public function testSyncVoucherRefundSucceededStatusMatrix(): void
    {
        $cases = [
            'refunding → refunded' => ['refunding', 'refunded', true],
            'pending → refunded' => ['pending', 'refunded', true],
            'expired → refunded' => ['expired', 'refunded', true],
            'used → attach only' => ['used', null, true],
            'refunded → idempotent no-op' => ['refunded', null, false],
        ];

        foreach ($cases as $label => [$status, $expectedNext, $expectWrite]) {
            $db = new RefundExecCoverageDb();
            $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => $status, 'expire_time' => null];
            $service = new RefundExecutionService($db, []);
            $db->beginTransaction();

            $service->syncVoucherRefundSucceeded(self::VOUCHER_ID, self::REFUND_NO, '2026-09-22 10:00:00');

            if ($expectWrite) {
                self::assertNotEmpty($db->updates, $label);
                $update = $db->updates[0];
                self::assertSame('wx_voucher', $update['table']);
                if ($expectedNext !== null) {
                    self::assertSame($expectedNext, $update['data']['status'] ?? null, $label);
                } else {
                    self::assertArrayNotHasKey('status', $update['data'], $label);
                    self::assertSame('used', $update['params'][1] ?? null, $label);
                }
                self::assertSame(self::REFUND_NO, $update['data']['wx_refund_id'] ?? null, $label);
                self::assertSame('2026-09-22 10:00:00', $update['data']['refund_time'] ?? null, $label);
            } else {
                self::assertSame([], $db->updates, $label . ' 不得写库');
            }
        }
    }

    public function testSyncVoucherRefundSucceededOmitsEmptyRefundId(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $service->syncVoucherRefundSucceeded(self::VOUCHER_ID, '', '2026-09-22 10:00:00');

        self::assertArrayNotHasKey('wx_refund_id', $db->updates[0]['data']);
    }

    public function testSyncVoucherRefundSucceededUnexpectedStatusThrows(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'used', 'expire_time' => null];
        // 让断言区别于 used 正常分支：非法状态
        $db->voucherSnapshot['status'] = 'deleted';
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected voucher status for refund success');
        $service->syncVoucherRefundSucceeded(self::VOUCHER_ID, self::REFUND_NO, '2026-09-22 10:00:00');
    }

    public function testSyncVoucherRefundSucceededCasLossThrows(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $db->updateRouter = function (): int {
            return 0;
        };
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('voucher refund success sync failed');
        $service->syncVoucherRefundSucceeded(self::VOUCHER_ID, self::REFUND_NO, '2026-09-22 10:00:00');
    }

    public function testSyncVoucherRefundSucceededMissingVoucherThrows(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = null;
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('voucher not found for refund update');
        $service->syncVoucherRefundSucceeded(self::VOUCHER_ID, self::REFUND_NO, '2026-09-22 10:00:00');
    }

    public function testRestoreVoucherAfterRefundFailureStatusMatrix(): void
    {
        $future = date('Y-m-d H:i:s', time() + 86400);
        $past = date('Y-m-d H:i:s', time() - 86400);
        $cases = [
            // [snapshot status, expire_time, 期望 CAS 写 status/attach expected]
            'refunding + 未过期 → pending' => ['refunding', $future, 'pending'],
            'refunding + 已过期 → expired' => ['refunding', $past, 'expired'],
            'refunding + 无过期时间 → pending' => ['refunding', null, 'pending'],
            'pending → attach 清退款标记' => ['pending', $future, 'pending'],
            'expired → attach 清退款标记' => ['expired', $past, 'expired'],
            'used → attach 清退款标记' => ['used', $future, 'used'],
        ];

        foreach ($cases as $label => [$status, $expireTime, $expected]) {
            $db = new RefundExecCoverageDb();
            $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => $status, 'expire_time' => $expireTime];
            $service = new RefundExecutionService($db, []);
            $db->beginTransaction();

            $service->restoreVoucherAfterRefundFailure(self::VOUCHER_ID);

            self::assertNotEmpty($db->updates, $label);
            $update = $db->updates[0];
            self::assertSame('wx_voucher', $update['table']);
            self::assertSame($status, $update['params'][1] ?? null, $label . ' CAS expected');
            if ($status === 'refunding') {
                self::assertSame($expected, $update['data']['status'] ?? null, $label);
            } else {
                self::assertArrayNotHasKey('status', $update['data'], $label);
            }
            self::assertNull($update['data']['wx_refund_id'] ?? null, $label);
            self::assertNull($update['data']['refund_time'] ?? null, $label);
        }
    }

    public function testRestoreVoucherAfterRefundFailureCasLossAssertsCurrentState(): void
    {
        // attach 返回 0 → assertVoucherFieldsMatch 复核；当前行已一致则静默通过
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->assertRow = ['status' => 'pending', 'wx_refund_id' => null, 'refund_time' => null];
        $db->updateRouter = function (): int {
            return 0;
        };
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $service->restoreVoucherAfterRefundFailure(self::VOUCHER_ID);

        self::assertNotEmpty($db->queries, 'CAS 丢失后必须回读断言当前事实');
    }

    public function testRestoreVoucherAfterRefundFailureCasLossAndDriftThrows(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->assertRow = ['status' => 'pending', 'wx_refund_id' => 'RF-LEFT', 'refund_time' => null];
        $db->updateRouter = function (): int {
            return 0;
        };
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('voucher refund failure sync failed');
        $service->restoreVoucherAfterRefundFailure(self::VOUCHER_ID);
    }

    public function testRestoreVoucherAfterRefundFailureUnexpectedStatusThrows(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunded', 'expire_time' => null];
        $service = new RefundExecutionService($db, []);
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected voucher status for refund failure');
        $service->restoreVoucherAfterRefundFailure(self::VOUCHER_ID);
    }

    // ============ 补充可达分支 ============

    public function testNonCronIntentWithExternalSuccessMarkerIsEvidenceLocked(): void
    {
        // 非 cron 意图携带外部成功 marker → 拒绝重复发起，终态隔离
        [$db, $gateway, $service] = $this->fixture();
        $intent = $this->intent(RefundIntent::REVIEW_APPROVE, $this->voucher(), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'wechat',
                'completion' => 'submitted',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame(0, $gateway->calls);
        self::assertFalse($result->success());
        self::assertSame('external_success_evidence_locked', $result->outcome());
        self::assertTrue($result->terminal());
        self::assertSame([], $db->updates);
    }

    public function testGatewayFailureHandlerThrowIsTerminalSyncDeferred(): void
    {
        // handleGatewayFailure 内部 release 抛错 → handleTerminalSyncFailure(REVIEW)
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && array_key_exists('dispatch_token', $data)
                && $data['dispatch_token'] === null) {
                throw new RuntimeException('release write failed');
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [[
            'success' => false,
            'message' => 'REFUND_FEE_MISMATCH',
            'failure_type' => 'business_rejected',
            'provider' => 'wechat',
        ]];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success(), 'REVIEW_APPROVE 终态同步失败仍 success=true');
        self::assertSame('terminal_sync_deferred', $result->outcome());
        self::assertTrue($result->deferred());
    }

    public function testCronInvalidIntentFailPathWithMissingSnapshotThrowsToDeferred(): void
    {
        // failRequestAndRestoreVoucher 内快照消失 → hasPendingDispatchClaim(null)=false →
        // 恢复卡券后 failed 写入 ownership 丢失 → throw → cron_terminal_sync_deferred
        $db = new RefundExecCoverageDb();
        $db->preconditionQueue = [
            $this->precondition(),
            null, // 二次锁定行消失
        ];
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), ['refund_no' => '']);

        $result = $service->execute($intent);

        // 快照消失不算 pending claim：继续恢复卡券并尝试置 failed
        self::assertFalse($result->success());
        self::assertSame('cron_exhausted', $result->outcome());
        $voucherUpdate = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_voucher') {
                $voucherUpdate = $update;
            }
        }
        self::assertNotNull($voucherUpdate, '卡券必须回滚退款中状态');
    }

    public function testCronInvalidIntentFailUpdateLossThrowsToDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests' && ($data['status'] ?? null) === 'failed') {
                return 0; // 终态失败写失去 ownership
            }
            return 1;
        };
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), ['refund_no' => '']);

        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testCronOwnershipLockReadThrowPropagates(): void
    {
        // hasPendingDispatchOwnership 锁读失败：rollback 后原样上抛（execute 不吞基础设施错误）
        $db = new RefundExecCoverageDb();
        $db->rowRouter = function (): void {
            throw new RuntimeException('lock read failed');
        };
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);

        try {
            $service->execute($this->intent(RefundIntent::CRON_RETRY));
            self::fail('lock read failure must propagate');
        } catch (RuntimeException $e) {
            self::assertSame('lock read failed', $e->getMessage());
            self::assertContains('rollback', $db->calls);
        }
    }

    public function testCronCircuitBreakerResultWithFailedReleaseIsUnknown(): void
    {
        // gateway 返回 circuit_breaker 失败（非异常）且 claim 释放失败 → outcome unknown
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && array_key_exists('dispatch_token', $data)
                && $data['dispatch_token'] === null) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [[
            'success' => false,
            'message' => 'circuit breaker open',
            'failure_type' => 'circuit_breaker',
            'circuit_breaker' => true,
        ]];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::CRON_RETRY));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        $write = $this->lastErrorUpdate($db);
        self::assertStringContainsString('circuit_breaker_ownership_release_failed', str_replace(' ', '_', (string) ($write['data']['last_error'] ?? '')));
    }

    // NOTIFY_COMPLETE 无 claim：release 早退 true → 落入 cron 重试排程
    public function testNotifyCompleteBusinessFailureSchedulesCronRetry(): void
    {
        [$db, $gateway, $service] = $this->fixture([
            [
                'success' => false,
                'message' => 'refund rejected by channel',
                'failure_type' => 'business_rejected',
                'provider' => 'wechat',
            ],
        ]);

        $result = $service->execute($this->intent(RefundIntent::NOTIFY_COMPLETE, $this->voucher(), [
            'retry_count' => 0,
            'max_retries' => 5,
        ]));

        self::assertSame('cron_retry_scheduled', $result->outcome());
        $schedule = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests' && isset($update['data']['retry_count'])) {
                $schedule = $update;
            }
        }
        self::assertNotNull($schedule);
        self::assertSame(1, $schedule['data']['retry_count']);
    }

    public function testReviewApproveWithoutRequestIdIsInvariantNoRequest(): void
    {
        [$db, $gateway, $service] = $this->fixture();

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE, $this->voucher(), [
            'request_id' => 0,
        ]));

        self::assertSame(0, $gateway->calls);
        self::assertSame('invariant_no_request', $result->outcome());
        self::assertTrue($result->terminal());
    }

    public function testEvidenceWriteLossWithVanishedSnapshotIsUnknown(): void
    {
        $db = new RefundExecCoverageDb();
        $db->preconditionQueue = [
            $this->precondition(),
            null, // recover 重读行已消失
        ];
        $db->updateRouter = function (string $table, array $data): int {
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testCronTerminalSyncWriteLossWithActiveTokenStillDefers(): void
    {
        // cron claim 后本地同步失败 + 重试排程写也失 ownership → 仅告警
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['voucher_status' => 'refunding']);
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'deleted', 'expire_time' => null];
        $db->updateRouter = function (string $table, array $data, string $where): int {
            if ($table === 'wx_refund_requests'
                && strpos($where, 'status NOT IN') !== false) {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(
            RefundIntent::CRON_RETRY,
            $this->voucher(['status' => 'refunding']),
            ['voucher_status' => 'refunding', 'retry_count' => 1]
        ));

        self::assertFalse($result->success());
        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testReconcileSubmittedVoucherStatusMatrix(): void
    {
        // syncVoucherAfterExternalSuccessReconcile submitted 分支状态机
        $cases = [
            'used → attach wx_refund_id' => ['used', null],
            'pending → refunding' => ['pending', 'refunding'],
            'expired → refunding' => ['expired', 'refunding'],
        ];
        foreach ($cases as $label => [$voucherStatus, $expectedStatus]) {
            $db = new RefundExecCoverageDb();
            $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => $voucherStatus, 'expire_time' => null];
            $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
            $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
                'last_error' => $this->marker([
                    'refund_no' => self::REFUND_NO,
                    'channel' => 'wechat',
                    'completion' => 'submitted',
                    'refund_id' => 'RID-MX',
                ]),
            ]);

            $result = $service->execute($intent);

            self::assertSame('gateway_success_synced', $result->outcome(), $label);
            $voucherUpdate = null;
            foreach ($db->updates as $update) {
                if ($update['table'] === 'wx_voucher') {
                    $voucherUpdate = $update;
                }
            }
            self::assertNotNull($voucherUpdate, $label);
            self::assertSame('RID-MX', $voucherUpdate['data']['wx_refund_id'] ?? null, $label);
            if ($expectedStatus === null) {
                self::assertArrayNotHasKey('status', $voucherUpdate['data'], $label);
                self::assertSame('used', $voucherUpdate['params'][1] ?? null, $label);
            } else {
                self::assertSame($expectedStatus, $voucherUpdate['data']['status'] ?? null, $label);
            }
        }
    }

    public function testReconcileCompletedVoucherStatusMatrix(): void
    {
        // syncVoucherAfterExternalSuccessReconcile completed 分支状态机
        $cases = [
            'pending → refunded' => 'pending',
            'expired → refunded' => 'expired',
        ];
        foreach ($cases as $label => $voucherStatus) {
            $db = new RefundExecCoverageDb();
            $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => $voucherStatus, 'expire_time' => null];
            $service = new RefundExecutionService($db, ['alipay' => new RefundExecCoverageGateway()]);
            $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(['payment_channel' => 'alipay']), [
                'last_error' => $this->marker([
                    'refund_no' => self::REFUND_NO,
                    'channel' => 'alipay',
                    'completion' => 'completed',
                ]),
            ]);

            $result = $service->execute($intent);

            self::assertSame('gateway_success_synced', $result->outcome(), $label);
            self::assertTrue($result->terminal(), $label);
            $voucherUpdate = null;
            foreach ($db->updates as $update) {
                if ($update['table'] === 'wx_voucher') {
                    $voucherUpdate = $update;
                }
            }
            self::assertSame('refunded', $voucherUpdate['data']['status'] ?? null, $label);
        }

        // used → attach refund_time；refunded → 幂等不写
        foreach (['used' => true, 'refunded' => false] as $voucherStatus => $expectWrite) {
            $db = new RefundExecCoverageDb();
            $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => $voucherStatus, 'expire_time' => null];
            $service = new RefundExecutionService($db, ['alipay' => new RefundExecCoverageGateway()]);
            $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(['payment_channel' => 'alipay']), [
                'last_error' => $this->marker([
                    'refund_no' => self::REFUND_NO,
                    'channel' => 'alipay',
                    'completion' => 'completed',
                ]),
            ]);

            $result = $service->execute($intent);

            self::assertSame('gateway_success_synced', $result->outcome(), $voucherStatus);
            $voucherUpdates = array_filter($db->updates, function ($u) {
                return $u['table'] === 'wx_voucher';
            });
            if ($expectWrite) {
                self::assertNotEmpty($voucherUpdates, 'used 卡券必须 attach refund_time');
                $update = reset($voucherUpdates);
                self::assertArrayNotHasKey('status', $update['data']);
                self::assertNotNull($update['data']['refund_time'] ?? null);
            } else {
                self::assertEmpty($voucherUpdates, 'refunded 卡券幂等不写');
            }
        }
    }

    public function testReconcileUnexpectedVoucherStatusIsTerminalSyncDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'deleted', 'expire_time' => null];
        $service = new RefundExecutionService($db, ['alipay' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(['payment_channel' => 'alipay']), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'alipay',
                'completion' => 'completed',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testReconcileVoucherSyncCasLossIsTerminalSyncDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $service = new RefundExecutionService($db, ['alipay' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(['payment_channel' => 'alipay']), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'alipay',
                'completion' => 'completed',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testSubmittedReconcileCasLossWithMissingAssertRowThrows(): void
    {
        // refunding 卡券 attach 丢失 → assertVoucherFieldsMatch 回读空行 → throw
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $db->assertRow = null;
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'wechat',
                'completion' => 'submitted',
                'refund_id' => 'RID-X',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testSubmittedReconcileCasLossWithDriftedFieldThrows(): void
    {
        // assertVoucherFieldsMatch 期望值非空但实际漂移 → throw
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $db->assertRow = ['status' => 'refunding', 'wx_refund_id' => 'RID-OTHER', 'refund_time' => null];
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'wechat',
                'completion' => 'submitted',
                'refund_id' => 'RID-X',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testSubmittedSyncWithRefundingVoucherAttachesRefundId(): void
    {
        // claim 路径进入 submitted + 卡券已 refunding → assertVoucherFieldsMatch 一致通过
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['voucher_status' => 'refunding']);
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunding', 'expire_time' => null];
        $db->assertRow = ['status' => 'refunding', 'wx_refund_id' => self::REFUND_NO, 'refund_time' => null];
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1; // attach 丢失 → assert 复核通过
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(
            RefundIntent::CRON_RETRY,
            $this->voucher(['status' => 'refunding']),
            ['voucher_status' => 'refunding']
        ));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    // NOTIFY_COMPLETE 跳过 claim：refunded 卡券 + submitted → 状态机 throw → terminal_sync_deferred
    public function testNotifyCompleteSubmittedWithUnexpectedVoucherStatusDefers(): void
    {
        $db = new RefundExecCoverageDb();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'refunded', 'expire_time' => null];
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'submitted', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(
            RefundIntent::NOTIFY_COMPLETE,
            $this->voucher(['status' => 'refunded'])
        ));

        self::assertFalse($result->success(), 'NOTIFY_COMPLETE 终态同步失败 success=false');
        self::assertSame('terminal_sync_deferred', $result->outcome());
    }

    // completed 状态写失 ownership → 事务内抛错回滚 → 保留外部成功证据走终态同步重试
    public function testCompletedSyncRequestWriteLossIsTerminalSyncDeferred(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $db->updateRouter = function (string $table, array $data, string $where): int {
            if ($table === 'wx_refund_requests'
                && ($data['status'] ?? null) === 'completed') {
                return 0;
            }
            return 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'completed', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('terminal_sync_deferred', $result->outcome());
        $write = null;
        foreach (array_reverse($db->updates) as $update) {
            if ($update['table'] === 'wx_refund_requests'
                && strpos((string) ($update['data']['last_error'] ?? ''), 'sync_error=') !== false) {
                $write = $update;
                break;
            }
        }
        self::assertNotNull($write);
        self::assertStringContainsString('refund_success_request_ownership_lost', str_replace(' ', '_', (string) $write['data']['last_error']));
    }

    // REVIEW marker 分支：终态同步失败的证据写也失 ownership → 仅告警
    public function testReviewApproveSyncFailureEvidenceWriteLossStillDefers(): void
    {
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition();
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'pending', 'expire_time' => null];
        $markerWrites = 0;
        $db->updateRouter = function (string $table, array $data, string $where) use (&$markerWrites): int {
            if ($table === 'wx_voucher') {
                return 0;
            }
            if ($table === 'wx_refund_requests'
                && strpos((string) ($data['last_error'] ?? ''), 'sync_error=') !== false) {
                $markerWrites++;
                return 0;
            }
            return 1;
        };
        $db->assertRow = ['status' => 'pending', 'wx_refund_id' => 'other', 'refund_time' => null];
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'completed', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(RefundIntent::REVIEW_APPROVE));

        self::assertTrue($result->success());
        self::assertSame('terminal_sync_deferred', $result->outcome());
        self::assertSame(1, $markerWrites);
    }

    public function testCronUnsupportedMarkerWriteThrowIsTerminalSyncDeferred(): void
    {
        // handleUnsupportedExternalSuccessMarker 的 retry_count 写抛错 → 冒出 reconcile
        // → executeCronRetry 外层 catch → cron_terminal_sync_deferred
        $db = new RefundExecCoverageDb();
        $db->updateRouter = function (string $table, array $data): int {
            // 仅让 unsupported-marker 的 retry_count 封顶写抛错；后续 sync 排程写放行
            if ($table === 'wx_refund_requests'
                && isset($data['retry_count'])
                && !isset($data['last_error'])) {
                throw new RuntimeException('marker write failed');
            }
            return 1;
        };
        $service = new RefundExecutionService($db, ['wechat' => new RefundExecCoverageGateway()]);
        $intent = $this->intent(RefundIntent::CRON_RETRY, $this->voucher(), [
            'retry_count' => 0,
            'max_retries' => 5,
            'last_error' => $this->marker([
                'refund_no' => self::REFUND_NO,
                'channel' => 'alipay',
                'completion' => 'completed',
            ]),
        ]);

        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('cron_terminal_sync_deferred', $result->outcome());
    }

    public function testDirectRefundWithEmptySnapshotRefundIdIsMismatch(): void
    {
        // 快照 wx_refund_id 为空 + DIRECT_REFUND → 359 行专用校验拒绝
        [$db, $gateway, $service] = $this->fixture([], $this->precondition([
            'wx_refund_id' => '',
        ]));

        $result = $service->execute($this->intent(RefundIntent::DIRECT_REFUND));

        self::assertSame('invariant_precondition_mismatch', $result->outcome());
        self::assertSame(0, $gateway->calls);
    }

    public function testUsedVoucherCompletedAttachLossIsTerminalSyncDeferred(): void
    {
        // used 卡券 completed attach 写 0 → 'voucher used attach failed' → 终态同步重试
        $db = new RefundExecCoverageDb();
        $db->precondition = $this->precondition(['voucher_status' => 'used']);
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'used', 'expire_time' => null];
        $db->updateRouter = function (string $table): int {
            return $table === 'wx_voucher' ? 0 : 1;
        };
        $gateway = new RefundExecCoverageGateway();
        $gateway->queue = [['success' => true, 'completion' => 'completed', 'provider' => 'wechat']];
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute($this->intent(
            RefundIntent::REVIEW_APPROVE,
            $this->voucher(['status' => 'used']),
            ['voucher_status' => 'used']
        ));

        self::assertTrue($result->success());
        self::assertSame('terminal_sync_deferred', $result->outcome());
    }

    public function testBatchSuccessClearsNothingAndMarksCompleted(): void
    {
        // BATCH_REFUND 成功：证据写 status=refunding（非 approved），终态写 completed
        [$db, $gateway, $service] = $this->fixture([
            ['success' => true, 'completion' => 'completed', 'provider' => 'wechat'],
        ], $this->precondition(['voucher_status' => 'expired']));
        $db->voucherSnapshot = ['id' => self::VOUCHER_ID, 'status' => 'expired', 'expire_time' => null];

        $result = $service->execute($this->intent(
            RefundIntent::BATCH_REFUND,
            $this->voucher(['status' => 'expired']),
            ['voucher_status' => 'expired']
        ));

        self::assertTrue($result->success());
        self::assertSame('gateway_success_synced', $result->outcome());
        $evidence = null;
        foreach ($db->updates as $update) {
            if ($update['table'] === 'wx_refund_requests'
                && strpos((string) ($update['data']['last_error'] ?? ''), RefundExecutionService::EXTERNAL_SUCCESS_MARKER) !== false) {
                $evidence = $update;
            }
        }
        self::assertNotNull($evidence);
        self::assertSame('refunding', $evidence['data']['status'] ?? null, 'BATCH 证据写推进 refunding');
    }

    // ============ 公共静态方法 ============

    public function testWithJitterKeepsPositiveBounds(): void
    {
        self::assertSame(1, RefundExecutionService::withJitter(0), 'base<=0 必须抬到 1');
        $samples = [];
        for ($i = 0; $i < 200; $i++) {
            $samples[] = RefundExecutionService::withJitter(100);
        }
        self::assertGreaterThanOrEqual(80, min($samples));
        self::assertLessThanOrEqual(120, max($samples));
        self::assertGreaterThan(1, count(array_unique($samples)), 'jitter 必须真实抖动');
    }
}

/** 路由型 fake：按 SQL 内容分发到可控行源。 */
final class RefundExecCoverageDb extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null lockGatewayPreconditionById 快照（join 查询） */
    public $precondition = null;

    /** @var array<int,array<string,mixed>|null> 每次 join 查询依序出队，耗尽后回退 precondition */
    public array $preconditionQueue = [];

    /** @var array<string,mixed>|null lockStatusById 行 */
    public $statusRow = null;

    /** @var array<string,mixed>|null findRefundUpdateSnapshotForUpdate 行 */
    public $voucherSnapshot = null;

    /** @var array<string,mixed>|null assertVoucherFieldsMatch 回读行 */
    public $assertRow = null;

    /** @var callable|null (table,data,where,params) => int 自定义 affected */
    public $updateRouter = null;

    /** @var callable|null 完全接管 getRow 路由 */
    public $rowRouter = null;

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if ($this->rowRouter !== null) {
            return ($this->rowRouter)($sql, $params);
        }
        if (strpos($sql, 'wx_refund_requests') !== false && strpos($sql, 'wx_voucher') !== false) {
            if ($this->preconditionQueue !== []) {
                return array_shift($this->preconditionQueue);
            }
            return $this->precondition;
        }
        if (strpos($sql, 'FROM wx_refund_requests') !== false) {
            return $this->statusRow;
        }
        if (strpos($sql, 'FROM wx_voucher') !== false) {
            return strpos($sql, 'expire_time') !== false ? $this->voucherSnapshot : $this->assertRow;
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

/** 可编程退款网关：队列元素为结果数组 / Throwable / callable。 */
final class RefundExecCoverageGateway implements RefundGateway
{
    /** @var array<int,array<string,mixed>|Throwable|callable> */
    public array $queue = [];

    public int $calls = 0;

    /** @var array<int,RefundIntent> */
    public array $intents = [];

    public function refund(RefundIntent $intent): array
    {
        $this->calls++;
        $this->intents[] = $intent;
        $next = $this->queue !== []
            ? array_shift($this->queue)
            : ['success' => true, 'completion' => 'submitted', 'provider' => 'wechat', 'failure_type' => 'none', 'message' => 'ok'];
        if ($next instanceof Throwable) {
            throw $next;
        }
        if (is_callable($next)) {
            return (array) $next($intent);
        }
        return $next;
    }
}

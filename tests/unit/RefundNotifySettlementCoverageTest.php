<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlementResult.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionResult.php';
require_once APP_ROOT . '/core/modules/NotifyCircuit/NotifyCircuitBreaker.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * RefundNotifySettlement 刻画性覆盖测试（补齐 RefundNotifySettlementTest 未达分支）。
 *
 * 两层策略：
 *  - Probe 子类（全 stub seam）：覆盖 normalizeFacts 字段矩阵、formatExecutionMessage
 *    三分支、logSettlementOutcome 四分支、settleByRefundType 的 PMR 前缀分叉、
 *    managed result kind/message 兜底、failed() 的临时错误×熔断矩阵、safeLogValue 消毒。
 *  - RealDeps 子类（不覆盖任何 seam）：把 Database 单例换成 RecordingFakeDatabase，
 *    真实跑通 loadRefundRequest/loadManagedRefund/completeRefund/settleManagedRefund/
 *    recordTemporaryFailure/shouldBreak/circuitBreaker/recordStopRetryAudit/log 的
 *    默认实现（真实 Logger 重定向到 tmp，真实 NotifyCircuitBreaker 落到 tmp 状态文件，
 *    测试结束清理）。
 *
 * 不可达说明：require_once 行不计；其余公共路径均可达且已被覆盖。
 */
final class RefundNotifySettlementCoverageTest extends TestCase
{
    /** @var mixed */
    private $previousDatabase;
    /** @var mixed */
    private $previousEnv;
    private string $logDir;

    /** @var array<int,string> */
    private array $circuitFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabase = wxc_test_database_instance_property()->getValue();
        $this->previousEnv = EnvConfig::all();
        // completeRefund 默认实现会构造真实 RefundExecutionService（建支付宝/微信网关）：
        // 注入最小配置让构造走通但不触网。
        EnvConfig::setForTesting(array_merge(is_array($this->previousEnv) ? $this->previousEnv : [], [
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
            'ALIPAY_NOTIFY_URL' => 'https://example.test/notify/alipay',
            'ALIPAY_RETURN_URL' => 'https://example.test/return/alipay',
        ]));
        $this->logDir = APP_ROOT . '/tmp/' . date('Ymd_His') . '_notify_settlement_logs_' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
        Logger::setLogDir($this->logDir);
        // 真实熔断器落在 APP_ROOT/tmp/notify_circuit_breaker_{scope}.json，先归零。
        $breaker = new NotifyCircuitBreaker();
        foreach (['wechat_refund', 'alipay_refund'] as $scope) {
            $breaker->reset($scope);
            $this->circuitFiles[] = APP_ROOT . '/tmp/notify_circuit_breaker_' . $scope . '.json';
        }
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabase);
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        Logger::reset();
        array_map('unlink', glob($this->logDir . '/*.log') ?: []);
        @rmdir($this->logDir);
        foreach ($this->circuitFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** @param array<string,mixed> $overrides */
    private function refundRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 17,
            'voucher_id' => 29,
            'status' => 'refunding',
            'refund_no' => '',
            'refund_amount' => 138.00,
            'out_trade_no' => 'ORDER_COV_001',
            'wx_transaction_id' => 'WX_TX_COV_001',
            'price' => 138.00,
            'payment_channel' => 'wechat',
        ], $overrides);
    }

    /** @param array<string,mixed> $overrides */
    private function managedRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 77, 'refund_no' => 'PMR20260813000000abcde12345', 'status' => 'refunding',
            'payment_channel' => 'wechat', 'out_trade_no' => 'PM202608130001',
            'provider_transaction_id' => '4200000000001', 'refund_amount' => '99.00',
            'payment_intent_id' => 31, 'delivery_payment_intent_id' => 31,
            'version_number' => 2, 'current_version' => 2,
            'intent_out_trade_no' => 'PM202608130001', 'intent_transaction_id' => '4200000000001',
            'intent_amount' => '99.00', 'payment_confirmed_at' => '2026-08-13 10:00:00',
        ], $overrides);
    }

    // ------------------------------------------------------------------
    // validatePayload / isMissingRequiredFields 边界
    // ------------------------------------------------------------------

    public function testWechatEmptyPayloadWithNonEmptyRawBodyIsNotEmptyBody(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $result = $subject->settle('wechat', [], '<xml>nonempty</xml>');

        // rawBody 非空 → 不走 empty_body；refund_status/refund_no 缺失 → missing_fields
        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('missing_fields', $result->outcome());
        self::assertSame('参数缺失', $result->message());
    }

    public function testAlipayEmptyPayloadFallsToMissingFieldsNotEmptyBody(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $result = $subject->settle('alipay', [], '');

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('missing_fields', $result->outcome());
    }

    public function testWechatMissingRefundStatusAloneIsMissingFields(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $result = $subject->settle('wechat', [
            'out_refund_no' => 'RF_NO_STATUS_COV',
            'out_trade_no' => 'ORDER_X',
        ], 'raw');

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('missing_fields', $result->outcome());
    }

    public function testAlipayDoesNotRequireRefundStatusField(): void
    {
        // alipay 无 refund_status 必填约束：refund_no 在即可进入结算（记录不存在 → refund_missing）
        $subject = new RefundNotifySettlementProbe();

        $result = $subject->settle('alipay', [
            'out_biz_no' => 'RF_ALI_NOSTATUS',
            'out_trade_no' => 'ORDER_X',
            'trade_no' => 'ALI_TX_X',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('refund_missing', $result->outcome());
    }

    // ------------------------------------------------------------------
    // normalizeFacts 字段矩阵
    // ------------------------------------------------------------------

    public function testAlipayFactsFallBackToOutRequestNoAndGmtRefund(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $facts = $subject->exposeFacts('alipay', [
            'out_request_no' => 'RF_FROM_REQUEST_NO',
            'out_trade_no' => 'ORDER_FALLBACK',
            'trade_no' => 'ALI_TX_FB',
            'gmt_refund' => '2026-08-13 10:00:00',
            'refund_fee' => 'abc', // 非数值 → amount_fen = 0
        ]);

        self::assertSame('RF_FROM_REQUEST_NO', $facts['refund_no']);
        self::assertSame(0, $facts['amount_fen']);
        self::assertTrue($facts['succeeded'], 'gmt_refund 非空即视为退款成功事实');
        self::assertSame('', $facts['provider_refund_id']);
    }

    public function testAlipayFactsNullRefundFeeAndMissingSuccessSignals(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $facts = $subject->exposeFacts('alipay', [
            'out_biz_no' => 'RF_ALI_NULL_FEE',
            'trade_status' => 'TRADE_CLOSED',
            'refund_fee' => null,
            'refund_id' => 'ALI-RF-9',
        ]);

        self::assertSame(0, $facts['amount_fen']);
        self::assertFalse($facts['succeeded']);
        self::assertSame('trade_status=TRADE_CLOSED', $facts['failure_message']);
        self::assertSame('TRADE_CLOSED', $facts['provider_status']);
        self::assertSame('ALI-RF-9', $facts['provider_refund_id']);
    }

    public function testWechatFactsNullFeeYieldsNullAmount(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $facts = $subject->exposeFacts('wechat', [
            'out_refund_no' => 'RF_WX_NULLFEE',
            'refund_status' => 'CHANGE',
        ]);

        self::assertNull($facts['amount_fen']);
        self::assertFalse($facts['succeeded']);
        self::assertSame('refund_status=CHANGE', $facts['failure_message']);
        self::assertSame('CHANGE', $facts['provider_status']);
    }

    public function testWechatFactsNonNumericSettlementFeeYieldsNullAmount(): void
    {
        $subject = new RefundNotifySettlementProbe();

        $facts = $subject->exposeFacts('wechat', [
            'out_refund_no' => 'RF_WX_BADFEE',
            'refund_status' => 'SUCCESS',
            'settlement_refund_fee' => 'not-a-number',
            'refund_id' => 'wx-rf-7',
        ]);

        self::assertNull($facts['amount_fen']);
        self::assertTrue($facts['succeeded']);
        self::assertSame('wx-rf-7', $facts['provider_refund_id']);
    }

    // ------------------------------------------------------------------
    // settleByRefundType / formatExecutionMessage / logSettlementOutcome
    // ------------------------------------------------------------------

    public function testPmrPrefixedRefundNoUsesRegularPathWhenRequestRowFound(): void
    {
        // refund_no 以 PMR 开头但 wx_refund_requests 已命中 → 不查 managed 表
        $subject = new RefundNotifySettlementProbe();
        $subject->refundRow = $this->refundRow();

        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'PMR_BUT_REGULAR',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_completed', $result->outcome());
        self::assertSame([], $subject->managedCompletion, 'regular 命中后不得触碰 managed 结算');
        self::assertSame('PMR_BUT_REGULAR', $subject->completion['refundNo'] ?? null);
    }

    public function testManagedResultMissingKindFallsBackToReconciliationRequired(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->managedRefundRow = $this->managedRow();
        $subject->managedResult = []; // kind/message 均缺省 → 兜底

        $result = $subject->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001',
            'refund_fee' => '9900',
            'refund_status' => 'SUCCESS',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('reconciliation_required', $result->outcome());
        self::assertSame('退款正在处理', $result->message());
    }

    public function testManagedConflictKindPropagatesVerbatim(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->managedRefundRow = $this->managedRow();
        $subject->managedResult = [
            'kind' => 'conflict',
            'message' => '退款正在人工核对，不能重复发起。',
        ];

        $result = $subject->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001',
            'refund_fee' => '9900',
            'refund_status' => 'SUCCESS',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('conflict', $result->outcome());
        self::assertSame('退款正在人工核对，不能重复发起。', $result->message());
    }

    public function testNotifyMissingOutcomeFormatsDeletedMessageAndLogsWarning(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->refundRow = $this->refundRow();
        $subject->executionOutcome = 'notify_missing';

        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_DELETED',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_missing', $result->outcome());
        self::assertSame('记录已删除', $result->message());
        $warning = array_values(array_filter($subject->logs, static function (array $l): bool {
            return $l['level'] === 'warning';
        }));
        self::assertNotEmpty($warning);
        self::assertStringContainsString('结算时退款记录已删除', $warning[0]['message']);
    }

    public function testUnrecognizedExecutionOutcomeGetsDefaultSuccessMessage(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->refundRow = $this->refundRow();
        $subject->executionOutcome = 'notify_failure_deferred';

        $result = $subject->settle('wechat', [
            'refund_status' => 'CHANGE',
            'out_refund_no' => 'RF_DEFERRED',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_failure_deferred', $result->outcome());
        self::assertSame('成功', $result->message(), '非 idempotent/missing outcome 一律回落默认文案');
    }

    public function testManagedContextMismatchIsNotAcknowledgedAndLogged(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->managedRefundRow = $this->managedRow(['provider_transaction_id' => 'OTHER_TX']);

        $result = $subject->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001',
            'refund_fee' => '9900',
            'refund_status' => 'SUCCESS',
        ]);

        self::assertFalse($result->shouldAcknowledge());
        self::assertSame('context_mismatch', $result->outcome());
        self::assertSame([], $subject->managedCompletion);
        self::assertStringContainsString('素材退款回调上下文不匹配', $subject->logs[0]['message'] ?? '');
    }

    public function testSafeLogValueSanitizesAndTruncatesRefundNo(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $dirtyNo = 'RF ' . str_repeat('A', 130) . '恶意<script>';

        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => $dirtyNo,
            'out_trade_no' => 'ORDER_X',
            'transaction_id' => 'TX_X',
            'refund_fee' => '100',
        ]);

        self::assertSame('refund_missing', $result->outcome());
        $log = $subject->logs[0]['message'] ?? '';
        self::assertStringContainsString('RF_', $log);
        self::assertStringNotContainsString('<script>', $log);
        self::assertStringNotContainsString('恶意', $log);
        // 128 字符截断
        self::assertLessThanOrEqual(128 + 60, strlen($log));
    }

    // ------------------------------------------------------------------
    // failed() 临时错误 × 熔断矩阵
    // ------------------------------------------------------------------

    public function testTemporaryFailureBelowThresholdDoesNotWriteDeadLetter(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->breakerOpen = false;

        $result = $subject->failed('wechat', new RuntimeException('Lock wait timeout exceeded'), '<xml/>');

        self::assertFalse($result->shouldAcknowledge());
        self::assertSame('temporary_failure', $result->outcome());
        self::assertSame('处理失败', $result->message());
        self::assertSame(['wechat_refund'], $subject->temporaryScopes);
        self::assertSame(['wechat_refund'], $subject->breakChecks);
        self::assertSame([], $subject->deadLetters, '熔断未开 → 不落死信审计');
    }

    public function testAllTemporaryErrorPatternsAreRecognized(): void
    {
        foreach (['Deadlock x', 'Lock wait timeout x', 'Connection refused x', 'Gone away x', 'Too many connections x'] as $msg) {
            $subject = new RefundNotifySettlementProbe();
            $result = $subject->failed('alipay', new RuntimeException($msg));
            self::assertSame('temporary_failure', $result->outcome(), $msg);
            self::assertSame(['alipay_refund'], $subject->temporaryScopes, $msg);
        }
    }

    public function testNonTemporaryErrorNeverRecordsTemporaryFailureEvenWhenCircuitOpen(): void
    {
        $subject = new RefundNotifySettlementProbe();
        $subject->breakerOpen = true;

        $result = $subject->failed('wechat', new InvalidArgumentException('schema mismatch'));

        self::assertSame('terminal_failure', $result->outcome());
        self::assertSame([], $subject->temporaryScopes, '非临时错误不得计入熔断窗口');
        self::assertSame(['wechat_refund'], $subject->breakChecks);
        self::assertSame([], $subject->deadLetters);
    }

    // ------------------------------------------------------------------
    // 真实默认实现（Database 单例替换 + 真实 Logger/熔断器/审计）
    // ------------------------------------------------------------------

    public function testRealLogChannelWarnsAboutMissingRefundWithoutReportingSuccess(): void
    {
        // 真实 loadRefundRequest 会经 Database::getInstance() → 换 fake（查无记录）
        wxc_test_database_instance_property()->setValue(null, new RecordingFakeDatabase());
        $subject = new RefundNotifySettlementRealDeps();
        $subject->captureLogs = false; // 走 parent::log → 真实 Logger

        // 渠道报告成功，但本地找不到退款单。应答后仍须保留缺单告警。
        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_LOG_REAL',
            'out_trade_no' => 'ORDER_LOG',
            'transaction_id' => 'TX_LOG',
            'refund_fee' => '100',
        ]);
        self::assertSame('refund_missing', $result->outcome());

        // error：failed() 首行日志
        $subject->failed('alipay', new RuntimeException('terminal boom'));

        $logFile = $this->logDir . '/refund.log';
        self::assertFileExists($logFile);
        $content = (string) file_get_contents($logFile);
        self::assertStringContainsString('未找到退款记录: refund_no=RF_LOG_REAL', $content);
        self::assertStringNotContainsString('退款成功', $content);
        self::assertStringContainsString('[RefundNotifySettlement][alipay] terminal boom', $content);
    }

    public function testRealCircuitBreakerAndStopRetryAuditPersistToFakeDb(): void
    {
        $db = new RecordingFakeDatabase();
        wxc_test_database_instance_property()->setValue(null, $db);
        $subject = new RefundNotifySettlementRealDeps();

        // 死信审计幂等键需要 transaction_id/out_trade_no：经 payload 传入
        // （仅给 transaction_id，out_trade_no 留空避免触发 intent 锁查询）。
        $result = null;
        for ($i = 0; $i < 10; $i++) {
            $result = $subject->failed(
                'wechat',
                new RuntimeException('Connection refused during settlement #' . $i),
                '',
                ['transaction_id' => 'TX_AUDIT_COV']
            );
            self::assertSame('temporary_failure', $result->outcome());
        }

        // 第 10 次达到阈值：熔断开启 → 真实 recordStopRetryAudit → wx_pending_vouchers 死信
        self::assertNotEmpty($db->insertIgnores, '熔断开启后必须落死信审计');
        $insert = $db->insertIgnores[0];
        self::assertSame('wx_pending_vouchers', $insert['table']);
        self::assertSame('TX_AUDIT_COV', $insert['data']['transaction_id'] ?? null);
        self::assertSame('wechat_refund_stop_retry_circuit_open', $insert['data']['source'] ?? null);
        self::assertSame('failed', $insert['data']['status'] ?? null);
        self::assertStringContainsString(
            'Connection refused during settlement',
            (string) ($insert['data']['last_error'] ?? '')
        );
        // 熔断状态文件已持久化（tearDown 清理）
        $state = (new NotifyCircuitBreaker())->readState('wechat_refund');
        self::assertGreaterThanOrEqual(10, $state['count']);
    }

    public function testRealLoadRefundRequestAndCompleteRefundNotifyMissing(): void
    {
        $refundRow = $this->refundRow();
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($refundRow) {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return null; // lockStatusById：结算时记录已被并发删除
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $refundRow; // findNotifyPayloadByRefundNo
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_REAL_MISSING',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_missing', $result->outcome());
        self::assertSame('记录已删除', $result->message());
        self::assertContains('rollback', $db->calls, '锁定落空必须回滚而非提交');
        $missingLog = array_values(array_filter($subject->logs, static function (array $l): bool {
            return strpos($l['message'], '结算时退款记录已删除') !== false;
        }));
        self::assertNotEmpty($missingLog);
        self::assertSame('warning', $missingLog[0]['level']);
    }

    public function testRealCompleteRefundIdempotentPathReloadsLocalStatus(): void
    {
        $refundRow = $this->refundRow();
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($refundRow) {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return ['id' => 17, 'status' => 'completed', 'dispatch_token' => ''];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $refundRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_REAL_IDEM',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_idempotent', $result->outcome());
        self::assertSame('已处理', $result->message());
        self::assertContains('commit', $db->calls);
        // 幂等日志重读本地状态（findNotifyPayloadByRefundNo 第二次命中）
        $idemLog = array_values(array_filter($subject->logs, static function (array $l): bool {
            return strpos($l['message'], '幂等跳过') !== false;
        }));
        self::assertNotEmpty($idemLog);
        self::assertStringContainsString('status=refunding', $idemLog[0]['message']);
    }

    public function testRealCompleteRefundSuccessSyncsVoucherAndRequest(): void
    {
        $refundRow = $this->refundRow();
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($refundRow) {
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return ['id' => 29, 'status' => 'refunding', 'expire_time' => '2030-01-01 00:00:00'];
            }
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return ['id' => 17, 'status' => 'refunding', 'dispatch_token' => ''];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $refundRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_REAL_OK',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_completed', $result->outcome());
        self::assertSame('成功', $result->message());

        $voucherUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_voucher';
        }));
        self::assertCount(1, $voucherUpdates);
        self::assertSame('refunded', $voucherUpdates[0]['data']['status'] ?? null);
        self::assertSame('RF_REAL_OK', $voucherUpdates[0]['data']['wx_refund_id'] ?? null);

        // 请求行：先写 external_success marker，再 markCompleted + 清重试 marker
        $requestUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_refund_requests';
        }));
        self::assertGreaterThanOrEqual(3, count($requestUpdates));
        self::assertStringContainsString(
            RefundExecutionService::EXTERNAL_SUCCESS_MARKER,
            (string) ($requestUpdates[0]['data']['last_error'] ?? '')
        );
        self::assertSame('completed', $requestUpdates[1]['data']['status'] ?? null);
        self::assertArrayHasKey('last_error', $requestUpdates[2]['data']);
        self::assertNull($requestUpdates[2]['data']['last_error']);
        self::assertSame(
            ['begin', 'commit', 'begin', 'commit'],
            array_values(array_intersect($db->calls, ['begin', 'commit', 'rollback']))
        );
    }

    public function testRealCompleteRefundFailureRestoresVoucherAndMarksFailed(): void
    {
        $refundRow = $this->refundRow();
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($refundRow) {
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return ['id' => 29, 'status' => 'refunding', 'expire_time' => '2030-01-01 00:00:00'];
            }
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return ['id' => 17, 'status' => 'refunding', 'dispatch_token' => ''];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $refundRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'refund_status' => 'CHANGE',
            'out_refund_no' => 'RF_REAL_FAIL',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_failed', $result->outcome());
        self::assertSame('成功', $result->message());

        $voucherUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_voucher';
        }));
        self::assertCount(1, $voucherUpdates);
        self::assertSame('pending', $voucherUpdates[0]['data']['status'] ?? null, '未过期卡券回滚为 pending');
        self::assertArrayHasKey('wx_refund_id', $voucherUpdates[0]['data']);

        $requestUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_refund_requests';
        }));
        self::assertSame('failed', $requestUpdates[0]['data']['status'] ?? null);
    }

    public function testRealCompleteRefundFailureWithOwnedDispatchDefersWithoutVoucherTouch(): void
    {
        $refundRow = $this->refundRow();
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($refundRow) {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                return ['id' => 17, 'status' => 'refunding', 'dispatch_token' => 'tok-held'];
            }
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $refundRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'refund_status' => 'CHANGE',
            'out_refund_no' => 'RF_REAL_OWNED',
            'out_trade_no' => 'ORDER_COV_001',
            'transaction_id' => 'WX_TX_COV_001',
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_failure_deferred', $result->outcome());
        foreach ($db->updates as $u) {
            self::assertNotSame('wx_voucher', $u['table'], '渠道结果未确认时不得触碰卡券');
        }
    }

    public function testRealManagedCompletedRefundShortCircuitsToAccepted(): void
    {
        $managedRow = $this->managedRow(['status' => 'completed']);
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($managedRow) {
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                return $managedRow;
            }
            return null; // wx_refund_requests 查无 → 触发 managed 查找
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001',
            'refund_fee' => '9900',
            'refund_status' => 'SUCCESS',
            'refund_id' => 'wx-refund-77',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('accepted', $result->outcome());
        self::assertSame('退款已完成，素材访问已关闭。', $result->message());
        self::assertSame([], $db->updates, 'completed 托管退款幂等短路，不得再写库');
    }

    public function testRealManagedProviderFailureMarksReconciliation(): void
    {
        $managedRow = $this->managedRow();
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($managedRow) {
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                return $managedRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001',
            'refund_fee' => '9900',
            'refund_status' => 'CHANGE',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('conflict', $result->outcome());
        self::assertSame('退款正在人工核对，不能重复发起。', $result->message());
        $updates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_pet_delivery_refunds';
        }));
        self::assertCount(1, $updates);
        self::assertSame('reconciliation_required', $updates[0]['data']['status'] ?? null);
    }

    public function testRealManagedAlipayChannelContextMatch(): void
    {
        // alipay 渠道托管退款：payment_channel=alipay → expectedProvider=alipay
        $managedRow = $this->managedRow([
            'status' => 'completed',
            'payment_channel' => 'alipay',
        ]);
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($managedRow) {
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                return $managedRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
            'out_biz_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'trade_no' => '4200000000001',
            'refund_fee' => '99.00',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('accepted', $result->outcome());
    }

    public function testRealManagedAlipayChannelMismatchedWechatNotify(): void
    {
        $managedRow = $this->managedRow(['payment_channel' => 'alipay']);
        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($managedRow) {
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                return $managedRow;
            }
            return null;
        });
        wxc_test_database_instance_property()->setValue(null, $db);

        $subject = new RefundNotifySettlementRealDeps();
        $result = $subject->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345',
            'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001',
            'refund_fee' => '9900',
            'refund_status' => 'SUCCESS',
        ]);

        self::assertFalse($result->shouldAcknowledge());
        self::assertSame('context_mismatch', $result->outcome());
    }
}

/**
 * 全 stub seam 探针：不触 DB/文件系统，专注分支刻画。
 */
final class RefundNotifySettlementProbe extends RefundNotifySettlement
{
    /** @var array<string,mixed>|null */
    public ?array $refundRow = null;
    /** @var array<string,mixed>|null */
    public ?array $managedRefundRow = null;
    /** @var array<string,mixed> */
    public array $managedResult = ['kind' => 'accepted', 'message' => '退款已完成，素材访问已关闭。'];
    /** @var array<string,mixed> */
    public array $managedCompletion = [];
    /** @var array<string,mixed> */
    public array $completion = [];
    public string $executionOutcome = 'notify_completed';
    public bool $breakerOpen = false;
    /** @var array<int,string> */
    public array $temporaryScopes = [];
    /** @var array<int,string> */
    public array $breakChecks = [];
    /** @var array<int,array<string,mixed>> */
    public array $deadLetters = [];
    /** @var array<int,array{level:string,message:string}> */
    public array $logs = [];

    protected function loadRefundRequest(string $refundNo): ?array
    {
        if ($this->refundRow !== null) {
            $this->refundRow['refund_no'] = $refundNo;
        }
        return $this->refundRow;
    }

    protected function loadManagedRefund(string $refundNo): ?array
    {
        if ($this->managedRefundRow !== null) {
            $this->managedRefundRow['refund_no'] = $refundNo;
        }
        return $this->managedRefundRow;
    }

    protected function settleManagedRefund(
        array $refund,
        string $refundNo,
        bool $succeeded,
        string $providerRefundId
    ): array {
        $this->managedCompletion = compact('refund', 'refundNo', 'succeeded', 'providerRefundId');
        return $this->managedResult;
    }

    protected function completeRefund(
        array $refund,
        string $refundNo,
        bool $succeeded,
        string $failureMessage
    ): RefundExecutionResult {
        $this->completion = compact('refund', 'refundNo', 'succeeded', 'failureMessage');
        return new RefundExecutionResult(
            true,
            'notify handled',
            $this->executionOutcome,
            $refundNo,
            false,
            true
        );
    }

    protected function recordTemporaryFailure(string $scope): void
    {
        $this->temporaryScopes[] = $scope;
    }

    protected function shouldBreak(string $scope): bool
    {
        $this->breakChecks[] = $scope;
        return $this->breakerOpen;
    }

    protected function recordStopRetryAudit(
        string $scope,
        string $gateway,
        Throwable $error,
        string $rawBody,
        array $payload
    ): void {
        $this->deadLetters[] = compact('scope', 'gateway', 'error', 'rawBody', 'payload');
    }

    protected function log(string $level, string $message): void
    {
        $this->logs[] = compact('level', 'message');
    }

    /** @return array<string,mixed> */
    public function exposeFacts(string $provider, array $payload): array
    {
        return $this->normalizeFacts($provider, $payload);
    }
}

/**
 * 真实依赖探针：仅可选接管 log（默认捕获；captureLogs=false 走真实 Logger），
 * 其余 seam（DB 读写、执行服务、托管结算、熔断器、死信审计）全部走默认实现。
 */
final class RefundNotifySettlementRealDeps extends RefundNotifySettlement
{
    public bool $captureLogs = true;

    /** @var array<int,array{level:string,message:string}> */
    public array $logs = [];

    protected function log(string $level, string $message): void
    {
        if ($this->captureLogs) {
            $this->logs[] = compact('level', 'message');
            return;
        }
        parent::log($level, $message);
    }
}

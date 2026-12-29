<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/RefundsRetryProcessor.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * RefundsRetryProcessorCoverageTest — 退款补偿处理器刻画。
 *
 * 通过子类 seam 注入脚本化 RefundExecutionService（makeRefundExecutionService），
 * legacy 行由 RecordingFakeDatabase 的 allProvider 按真实 SQL 路由；
 * managed 通道走真实 ManagedRefundExecution + fake DB。
 * Database::getInstance() 经反射替换为 fake。
 */
final class RefundsRetryProcessorCoverageTest extends TestCase
{
    /** @var mixed */
    private $previousDbInstance;
    /** @var array<string,mixed> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousDbInstance = $prop->getValue();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnv, [
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]));
        RefundsRetryProcessorProbe::$service = null;
        $this->clearLockArtifacts();
    }

    protected function tearDown(): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        EnvConfig::setForTesting($this->previousEnv);
        RefundsRetryProcessorProbe::$service = null;
        $this->clearLockArtifacts();
    }

    private function injectDb(RecordingFakeDatabase $db): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
    }

    private function lockDir(): string
    {
        return APP_ROOT . '/tmp';
    }

    private function laneMarker(): string
    {
        return $this->lockDir() . '/refunds_retry_single_slot_lane';
    }

    private function clearLockArtifacts(): void
    {
        $lock = $this->lockDir() . '/refunds_retry_processor.lock';
        if (is_dir($lock)) {
            @rmdir($lock);
        } elseif (is_file($lock)) {
            @unlink($lock);
        }
        $marker = $this->laneMarker();
        if (is_dir($marker)) {
            @rmdir($marker);
        } elseif (is_file($marker)) {
            @unlink($marker);
        }
    }

    /** @return array<string,mixed> */
    private function legacyRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 101,
            'voucher_id' => 55,
            'refund_no' => 'RF-TEST-1',
            'refund_amount' => '138.00',
            'retry_count' => 0,
            'last_error' => '',
            'voucher_code' => 'XCABCD12',
            'wx_transaction_id' => '4200000LEGACY1',
            'out_trade_no' => 'WXC_L1',
            'price' => '138.00',
            'source' => 'wechat_pay',
            'payment_channel' => 'wechat',
            'voucher_status' => 'pending',
            'wx_refund_id' => null,
            'voucher_row_id' => 55,
        ], $overrides);
    }

    /** @param list<array<string,mixed>> $legacyRows @param list<array<string,mixed>> $managedRows */
    private function dbWithRows(array $legacyRows, array $managedRows = [], string $managedKind = 'stale'): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(null, static function (string $sql) use ($legacyRows, $managedRows, $managedKind): array {
            if (strpos($sql, 'FROM wx_refund_requests') !== false) {
                return $legacyRows;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                if ($managedKind === 'stale' && strpos($sql, 'dispatch_started_at <= NOW() - INTERVAL') !== false) {
                    return $managedRows;
                }
                if ($managedKind === 'closure' && strpos($sql, "status = 'reconciliation_required'") !== false) {
                    return $managedRows;
                }
                if ($managedKind === 'dispatch' && strpos($sql, 'dispatch_token IS NULL') !== false) {
                    return $managedRows;
                }
                return [];
            }
            return [];
        });
    }

    /** @param list<RefundExecutionResult> $results */
    private function stubService(array $results): RefundsRetryStubExecutionService
    {
        $service = new RefundsRetryStubExecutionService($results);
        RefundsRetryProcessorProbe::$service = $service;
        return $service;
    }

    public function testRunReturnsSkippedWhenLockUnavailable(): void
    {
        // bind mount 上 flock(LOCK_NB) 恒成功（已探测），用「锁路径为目录」令 fopen 失败。
        $this->injectDb(new RecordingFakeDatabase());
        self::assertTrue(mkdir($this->lockDir() . '/refunds_retry_processor.lock', 0755));

        $stats = RefundsRetryProcessorProbe::run(5);

        self::assertSame('another instance running', $stats['skipped']);
        self::assertSame(0, $stats['processed']);
        self::assertSame(0, $stats['retried']);
        self::assertSame(0, $stats['exhausted']);
        self::assertSame(0, $stats['quarantined']);
        self::assertSame(0, $stats['reconciled']);
        self::assertSame(0, $stats['blocked']);
        self::assertSame(0, $stats['circuit_breaker_trips']);
    }

    public function testEmptyQueueProducesZeroStatsAndSelectsDueSql(): void
    {
        $db = $this->dbWithRows([]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(10);

        self::assertSame(0, $stats['processed']);
        self::assertArrayNotHasKey('skipped', $stats);

        $legacySelects = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_refund_requests') !== false;
        }));
        self::assertCount(1, $legacySelects);
        $q = $legacySelects[0];
        self::assertStringContainsString('external_success_pending_local_sync', (string) $q['params'][0]);
        self::assertSame(5, $q['params'][1], 'MAX_RETRIES 必须进 WHERE');
        self::assertSame(10, $q['params'][2], 'LIMIT 必须等于剩余预算');
    }

    public function testProcessOneMapsAllOutcomes(): void
    {
        $rows = [
            $this->legacyRow(['id' => 1, 'refund_no' => 'RF-INIT']),
            $this->legacyRow(['id' => 2, 'refund_no' => 'RF-RECON', 'last_error' => 'x ' . RefundExecutionService::EXTERNAL_SUCCESS_MARKER . ' y']),
            $this->legacyRow(['id' => 3, 'refund_no' => 'RF-CB']),
            $this->legacyRow(['id' => 4, 'refund_no' => 'RF-MR']),
            $this->legacyRow(['id' => 5, 'refund_no' => 'RF-QUAR']),
            $this->legacyRow(['id' => 6, 'refund_no' => 'RF-EXH']),
            $this->legacyRow(['id' => 7, 'refund_no' => 'RF-UNK']),
            $this->legacyRow(['id' => 8, 'refund_no' => 'RF-RETRY']),
        ];
        $service = $this->stubService([
            new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'RF-INIT', true, true, ['refund_id' => 'p1']),
            new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'RF-RECON', true, true),
            new RefundExecutionResult(false, 'circuit open', 'cron_circuit_breaker', 'RF-CB', true, false, ['circuit_breaker_tripped' => true]),
            new RefundExecutionResult(true, '人工审核阀门', 'manual_review_required', 'RF-MR'),
            new RefundExecutionResult(false, 'bad channel', 'unsupported_refund_channel', 'RF-QUAR'),
            new RefundExecutionResult(false, 'retry exhausted', 'cron_exhausted', 'RF-EXH'),
            new RefundExecutionResult(false, 'unknown', 'dispatch_outcome_unknown', 'RF-UNK'),
            new RefundExecutionResult(true, 'will retry', 'gateway_preflight_deferred', 'RF-RETRY', true, false, [], '2099-01-01 00:00:00'),
        ]);
        $db = $this->dbWithRows($rows);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(50);

        self::assertSame(8, $stats['processed']);
        self::assertSame(1, $stats['initiated'], 'gateway_success_synced 无外部成功标记 → initiated');
        self::assertSame(1, $stats['reconciled'], 'gateway_success_synced + 外部成功标记 → reconciled');
        self::assertSame(2, $stats['blocked'], 'circuit_breaker + dispatch_outcome_unknown → blocked');
        self::assertSame(1, $stats['quarantined']);
        self::assertSame(1, $stats['exhausted']);
        self::assertSame(1, $stats['retried']);
        self::assertSame(1, $stats['circuit_breaker_trips'], '熔断跳闸必须计入指标');

        $intent = $service->intents[0];
        self::assertSame(RefundIntent::CRON_RETRY, $intent->name());
        self::assertSame(1, $intent->requestId());
        self::assertSame(55, $intent->voucherId());
        self::assertSame('RF-INIT', $intent->refundNo());
        self::assertSame(138.0, $intent->refundAmount());
        self::assertSame('pending', $intent->voucherStatus());
        self::assertSame(0, $intent->retryCount());
        self::assertSame(5, $intent->maxRetries());
    }

    public function testBothManualReviewValvesPauseGatewayAndReportSkipped(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        // 双阀门下真实 SQL 会排除全部渠道行；fake allProvider 不过滤 WHERE，
        // 故此处不提供 legacy 行以保证 processed=0（WHERE 形态另行断言）。
        $db = $this->dbWithRows([]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(10);

        self::assertSame('manual review valves enabled', $stats['skipped'] ?? null);
        self::assertSame(0, $stats['processed'], '双阀门开启且 managed 无工作时不得计入 processed');

        $legacySelects = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_refund_requests') !== false;
        }));
        self::assertCount(1, $legacySelects);
        $sql = $legacySelects[0]['sql'];
        self::assertStringContainsString("BINARY COALESCE(v.payment_channel, '') <> 'wechat'", $sql);
        self::assertStringContainsString("BINARY COALESCE(v.payment_channel, '') <> 'alipay'", $sql);
    }

    public function testSingleValveExcludesOnlyThatChannel(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        $service = $this->stubService([
            new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'RF-A1', true, true),
        ]);
        $db = $this->dbWithRows([$this->legacyRow(['payment_channel' => 'alipay'])]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(10);

        self::assertSame(1, $stats['processed'], '单阀门只排除对应渠道，其余仍处理');
        self::assertArrayNotHasKey('skipped', $stats);
        $legacySelects = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_refund_requests') !== false;
        }));
        $sql = $legacySelects[0]['sql'];
        self::assertStringContainsString("'wechat'", $sql);
        self::assertStringNotContainsString("'alipay'", $sql, '未开阀门的渠道不得进排除条件');
    }

    public function testSingleSlotManagedLaneStarvesLegacyBudget(): void
    {
        // 预置上一轮 lane=legacy → 本轮 managed 先走；managed 消化全部预算后 legacy 直接早退。
        file_put_contents($this->laneMarker(), 'legacy');
        $db = $this->dbWithRows([$this->legacyRow()], [
            ['id' => 71, 'refund_no' => 'PMR-STALE-1'],
        ], 'stale');
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(1);

        self::assertSame(1, $stats['processed'], 'managed 单槽消化全部预算');
        self::assertSame(1, $stats['blocked'], '过期派发必须转人工核对');
        self::assertSame('managed', file_get_contents($this->laneMarker()));
        // legacy 未获预算：wx_refund_requests 查询不得发出
        $legacySelects = array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_refund_requests') !== false;
        });
        self::assertCount(0, $legacySelects, 'managed 消化全部预算后 legacy 必须早退');
        $markUpdates = array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'reconciliation_required';
        });
        self::assertNotEmpty($markUpdates);
    }

    public function testSingleSlotLegacyLaneRunsFirst(): void
    {
        // 预置 lane=managed → 本轮 legacy 先走并消化预算 → managed 不追加
        file_put_contents($this->laneMarker(), 'managed');
        $this->stubService([
            new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'RF-L1', true, true),
        ]);
        $db = $this->dbWithRows([$this->legacyRow(['refund_no' => 'RF-L1'])]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(1);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['initiated']);
        self::assertSame('legacy', file_get_contents($this->laneMarker()), '单槽 marker 必须轮换');
    }

    public function testSingleSlotLegacyFirstThenManagedRunsWithRemainingBudget(): void
    {
        // legacy 先走但无行 → managed 以剩余预算追加
        file_put_contents($this->laneMarker(), 'managed');
        $db = $this->dbWithRows([], [
            ['id' => 72, 'refund_no' => 'PMR-STALE-2'],
        ], 'stale');
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(1);

        self::assertSame(1, $stats['processed'], 'legacy 空仓后 managed 必须继续');
        self::assertSame(1, $stats['blocked']);
    }

    public function testNormalBatchRunsManagedBeforeLegacy(): void
    {
        $this->stubService([
            new RefundExecutionResult(true, 'ok', 'gateway_success_synced', 'RF-N1', true, true),
        ]);
        $db = $this->dbWithRows(
            [$this->legacyRow(['refund_no' => 'RF-N1'])],
            [['id' => 73, 'refund_no' => 'PMR-STALE-3']],
            'stale'
        );
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(10);

        self::assertSame(2, $stats['processed'], '正常批次 managed(25预算) 先行 + legacy 剩余预算');
        self::assertSame(1, $stats['blocked']);
        self::assertSame(1, $stats['initiated']);
    }

    public function testSingleSlotMarkerWriteFailureFallsBackToCronSlot(): void
    {
        // marker 路径为目录 → file_put_contents 失败 → 覆盖 cron 时间片回退与告警分支。
        self::assertTrue(mkdir($this->laneMarker(), 0755));
        $db = $this->dbWithRows([]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(1);

        self::assertSame(0, $stats['processed']);
        self::assertArrayNotHasKey('skipped', $stats);
    }

    public function testParentFactoryBuildsRealServiceAndInvariantMismatchRetries(): void
    {
        // 不注入 stub → parent::makeRefundExecutionService 构造真实服务；
        // fake DB 快照缺失 → invariant_precondition_mismatch → 计入 retried。
        $db = $this->dbWithRows([$this->legacyRow()]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['retried'], '前置快照不一致必须走 retried 而非网关调用');
        self::assertSame(0, $stats['initiated']);
        self::assertContains('begin', $db->calls);
        self::assertContains('rollback', $db->calls, '前置校验不一致必须回滚事务');
    }

    public function testWithJitterDelegatesToExecutionService(): void
    {
        self::assertSame(1, RefundsRetryProcessorProbe::jitter(0), 'base<=0 必须钳到 1');
        for ($i = 0; $i < 20; $i++) {
            $v = RefundsRetryProcessorProbe::jitter(100);
            self::assertGreaterThanOrEqual(80, $v);
            self::assertLessThanOrEqual(120, $v);
        }
    }

    public function testMissingRefundNoInRowIsPassedThroughAsEmpty(): void
    {
        $service = $this->stubService([
            new RefundExecutionResult(false, 'x', 'cron_exhausted', ''),
        ]);
        $db = $this->dbWithRows([$this->legacyRow(['id' => 9, 'refund_no' => null])]);
        $this->injectDb($db);

        $stats = RefundsRetryProcessorProbe::run(10);

        self::assertSame(1, $stats['exhausted']);
        self::assertSame('', $service->intents[0]->refundNo());
    }
}

/** 可注入执行服务的测试探针。 */
final class RefundsRetryProcessorProbe extends RefundsRetryProcessor
{
    /** @var RefundsRetryStubExecutionService|null */
    public static $service = null;

    protected static function makeRefundExecutionService(Database $db): RefundExecutionService
    {
        return self::$service ?? parent::makeRefundExecutionService($db);
    }

    public static function jitter(int $base): int
    {
        return self::withJitter($base);
    }
}

/** 脚本化退款执行结果，免网关。 */
final class RefundsRetryStubExecutionService extends RefundExecutionService
{
    /** @var list<RefundExecutionResult> */
    private array $results;

    /** @var list<RefundIntent> */
    public array $intents = [];

    /** @param list<RefundExecutionResult> $results */
    public function __construct(array $results)
    {
        $this->results = array_values($results);
    }

    public function execute(RefundIntent $intent): RefundExecutionResult
    {
        $this->intents[] = $intent;
        $result = array_shift($this->results);
        if ($result === null) {
            return new RefundExecutionResult(false, 'unscripted', 'cron_exhausted', (string) $intent->refundNo());
        }
        return $result;
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/PendingVouchersProcessor.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * PendingVouchersProcessorCoverageTest — 待发卡券补偿队列刻画。
 *
 * run() 内 Database::getInstance() 通过反射注入 RecordingFakeDatabase；
 * VoucherService::createVoucher 走真实代码路径（同一 fake DB），
 * 用金额/幂等查重控制成功、重试、耗尽三条状态机分支。
 *
 * 覆盖度说明（不可达分支）：
 * - run() 中 `if (!is_dir($lockDir)) @mkdir(...)`：APP_ROOT/tmp 在测试布局下恒存在。
 * - extractReplayContext() 中 `!is_array($attachData)` 兜底：attach_data/passback_params/
 *   attach/平铺字段四路以及 PaymentMetadataCodec::decode 均恒返回数组，无法构造非数组。
 */
final class PendingVouchersProcessorCoverageTest extends TestCase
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
        EnvConfig::setForTesting(array_merge($this->previousEnv, ['ENV' => 'test']));
        $this->clearLaneLock();
    }

    protected function tearDown(): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        EnvConfig::setForTesting($this->previousEnv);
        $this->clearLaneLock();
    }

    private function injectDb(RecordingFakeDatabase $db): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
    }

    private function lockFile(): string
    {
        return APP_ROOT . '/tmp/pending_vouchers_processor.lock';
    }

    private function clearLaneLock(): void
    {
        if (is_dir($this->lockFile())) {
            @rmdir($this->lockFile());
        } elseif (is_file($this->lockFile())) {
            @unlink($this->lockFile());
        }
    }

    /** @return array<string,mixed> */
    private function pendingRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 1,
            'openid' => 'oPENDING_USER',
            'amount' => '138.00',
            'transaction_id' => '4200000PENDING1',
            'source' => 'wechat_pay',
            'out_trade_no' => 'WXC_PEND_1',
            'retry_count' => 0,
            'callback_data' => '',
        ], $overrides);
    }

    public function testRunReturnsSkippedWhenLockUnavailable(): void
    {
        // flock 在测试容器的 bind mount 上不互斥（探测确认 LOCK_NB 恒 true），
        // 改用「锁路径为目录」使 fopen('c') 失败，等价覆盖 skipped 分支。
        $this->injectDb(new RecordingFakeDatabase());
        self::assertTrue(mkdir($this->lockFile(), 0755), '锁路径占位为目录');

        $stats = PendingVouchersProcessor::run(5);

        self::assertSame(0, $stats['processed']);
        self::assertSame('another instance running', $stats['skipped']);
        self::assertSame(0, $stats['success']);
        self::assertSame(0, $stats['failed']);
        self::assertSame(0, $stats['exhausted']);
    }

    public function testEmptyQueueReturnsZeroStats(): void
    {
        $db = new RecordingFakeDatabase(null, []);
        $this->injectDb($db);

        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(['processed' => 0, 'success' => 0, 'failed' => 0, 'exhausted' => 0], $stats);
        self::assertStringContainsString('getAllStrict(', (string) file_get_contents(
            APP_ROOT . '/core/modules/PaymentOperations/PendingVouchersProcessor.php'
        ));
        // 单批 SQL 必须带 LIMIT 参数
        $selects = array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_pending_vouchers') !== false;
        });
        self::assertNotEmpty($selects);
        self::assertSame([10], array_values($selects)[0]['params']);
    }

    public function testSuccessfulReplayMarksRowProcessed(): void
    {
        // createVoucher 全链路在 fake 上走通：account 锁返回 null（匿名）、
        // 幂等查重未命中、金额匹配 standard 套餐 138.00、insert 成功。
        $db = new RecordingFakeDatabase(null, [$this->pendingRow()]);
        $db->nextInsertId = 77;
        $this->injectDb($db);

        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['success']);
        self::assertSame(0, $stats['failed']);

        $voucherInserts = array_values(array_filter($db->inserts, static function (array $i): bool {
            return $i['table'] === 'wx_voucher';
        }));
        self::assertCount(1, $voucherInserts, '必须真实插入新卡券');
        self::assertSame('pending', $voucherInserts[0]['data']['status']);

        $marks = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_pending_vouchers';
        }));
        self::assertCount(1, $marks);
        self::assertSame('processed', $marks[0]['data']['status'], '成功后队列行必须落 processed');
        self::assertNotEmpty($marks[0]['data']['processed_at']);
        self::assertSame([1], $marks[0]['params']);
    }

    public function testExistingVoucherCountsAsReprintSuccess(): void
    {
        // 幂等查重命中 → is_reprint → 同样落 processed
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_voucher WHERE wx_transaction_id') !== false) {
                return ['voucher_code' => 'XC_EXISTING1'];
            }
            return null;
        }, [$this->pendingRow()]);

        $this->injectDb($db);
        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(1, $stats['success'], '重发行同样计为 success');
        self::assertSame([], $db->inserts, '幂等命中不得重复插卡券');
    }

    public function testFailedCreationSchedulesRetryWithJitteredBackoff(): void
    {
        // amount=0 → createVoucher 前置拒绝 → retry_count+1 + 退避
        $db = new RecordingFakeDatabase(null, [$this->pendingRow(['amount' => '0.00', 'retry_count' => 1])]);
        $this->injectDb($db);

        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['failed']);
        self::assertSame(0, $stats['exhausted']);

        $retries = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_pending_vouchers' && isset($u['data']['next_retry_at']);
        }));
        self::assertCount(1, $retries);
        self::assertSame(2, $retries[0]['data']['retry_count']);
        self::assertSame('金额无效', $retries[0]['data']['last_error']);
        // retry_count=2 → 基准退避 300s ±20% 抖动
        $nextRetry = strtotime((string) $retries[0]['data']['next_retry_at']);
        self::assertGreaterThanOrEqual(time() + 240, $nextRetry, '第二次重试退避 >= 240s');
        self::assertLessThanOrEqual(time() + 361, $nextRetry, '第二次重试退避 <= 361s');
    }

    public function testRetryExhaustionMarksRowFailed(): void
    {
        $db = new RecordingFakeDatabase(null, [$this->pendingRow(['amount' => '0.00', 'retry_count' => 4])]);
        $this->injectDb($db);

        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(1, $stats['exhausted']);
        self::assertSame(0, $stats['failed']);

        $marks = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_pending_vouchers';
        }));
        self::assertCount(1, $marks);
        self::assertSame('failed', $marks[0]['data']['status'], '重试耗尽必须落 failed');
        self::assertSame(5, $marks[0]['data']['retry_count']);
        self::assertSame('金额无效', $marks[0]['data']['last_error']);
        self::assertArrayNotHasKey('next_retry_at', $marks[0]['data']);
    }

    public function testMixedBatchAccumulatesStats(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_voucher WHERE wx_transaction_id') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_voucher WHERE voucher_code') !== false) {
                return null;
            }
            return null;
        }, [
            $this->pendingRow(['id' => 1, 'transaction_id' => 'TX_OK_1']),
            $this->pendingRow(['id' => 2, 'transaction_id' => 'TX_FAIL_1', 'amount' => '0.00']),
            $this->pendingRow(['id' => 3, 'transaction_id' => 'TX_EXH_1', 'amount' => '0.00', 'retry_count' => 4]),
        ]);
        $this->injectDb($db);

        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(3, $stats['processed']);
        self::assertSame(1, $stats['success']);
        self::assertSame(1, $stats['failed']);
        self::assertSame(1, $stats['exhausted']);
    }

    public function testReplayContextExtractsAttachDataArray(): void
    {
        // attach_data 中的 phone/species/auto_use 必须进入 createVoucher 选项，
        // 体现在 wx_voucher 插入行的 user_phone / auto_use / auto_use_species。
        $db = new RecordingFakeDatabase(null, [$this->pendingRow([
            'callback_data' => json_encode([
                'attach_data' => ['phone' => '13800000001', 'auto_use' => 1, 'species' => 'cat'],
            ]),
        ])]);
        $this->injectDb($db);

        PendingVouchersProcessor::run(10);

        $inserts = array_values(array_filter($db->inserts, static function (array $i): bool {
            return $i['table'] === 'wx_voucher';
        }));
        self::assertCount(1, $inserts);
        self::assertSame('13800000001', $inserts[0]['data']['user_phone'] ?? null, 'attach_data.phone 必须回放为 user_phone');
        self::assertSame(1, $inserts[0]['data']['auto_use'] ?? null);
        self::assertSame('CAT', $inserts[0]['data']['auto_use_species'] ?? null);
    }

    public function testReplayContextDecodesAlipayPassbackParams(): void
    {
        $db = new RecordingFakeDatabase(null, [$this->pendingRow([
            'source' => 'alipay',
            'callback_data' => json_encode(['passback_params' => urlencode('p=13800000002')]),
        ])]);
        $this->injectDb($db);

        PendingVouchersProcessor::run(10);

        $inserts = array_values(array_filter($db->inserts, static function (array $i): bool {
            return $i['table'] === 'wx_voucher';
        }));
        self::assertCount(1, $inserts);
        self::assertSame('13800000002', $inserts[0]['data']['user_phone'] ?? null, 'passback_params.p 必须回放为 user_phone');
        self::assertSame('alipay', $inserts[0]['data']['payment_channel']);
    }

    public function testReplayContextDecodesWechatAttachString(): void
    {
        $db = new RecordingFakeDatabase(null, [$this->pendingRow([
            'callback_data' => json_encode(['attach' => 'p=13800000003&au=1&sp=dog']),
        ])]);
        $this->injectDb($db);

        PendingVouchersProcessor::run(10);

        $inserts = array_values(array_filter($db->inserts, static function (array $i): bool {
            return $i['table'] === 'wx_voucher';
        }));
        self::assertSame('13800000003', $inserts[0]['data']['user_phone'] ?? null);
        self::assertSame('DOG', $inserts[0]['data']['auto_use_species'] ?? null);
    }

    public function testReplayContextFlatFields(): void
    {
        $db = new RecordingFakeDatabase(null, [$this->pendingRow([
            'callback_data' => json_encode([
                'user_phone' => '13800000004',
                'auto_use' => 1,
                'species' => 'dog',
            ]),
        ])]);
        $this->injectDb($db);

        PendingVouchersProcessor::run(10);

        $inserts = array_values(array_filter($db->inserts, static function (array $i): bool {
            return $i['table'] === 'wx_voucher';
        }));
        self::assertSame('13800000004', $inserts[0]['data']['user_phone'] ?? null);
        self::assertSame('DOG', $inserts[0]['data']['auto_use_species'] ?? null);
    }

    public function testInvalidCallbackDataFallsBackToEmptyContext(): void
    {
        $db = new RecordingFakeDatabase(null, [$this->pendingRow(['callback_data' => '{broken'])]);
        $this->injectDb($db);

        $stats = PendingVouchersProcessor::run(10);

        self::assertSame(1, $stats['success'], 'callback_data 非法时仍应裸补发');
        $inserts = array_values(array_filter($db->inserts, static function (array $i): bool {
            return $i['table'] === 'wx_voucher';
        }));
        self::assertArrayNotHasKey('user_phone', $inserts[0]['data'], '无回放上下文时不写 user_phone');
    }
}

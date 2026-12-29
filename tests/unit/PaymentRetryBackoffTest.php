<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/PendingVouchersProcessor.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundsRetryProcessor.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class PaymentRetryBackoffTest extends TestCase
{
    private $previousDatabaseInstance = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        parent::tearDown();
    }

    public function testPendingVoucherFirstFailureSchedulesRetryInsideJitterWindow(): void
    {
        $database = new PendingVoucherBackoffDatabaseStub();
        wxc_test_database_instance_property()->setValue(null, $database);
        $startedAt = time();

        $stats = PendingVouchersProcessor::run(1);

        self::assertSame(['processed' => 1, 'success' => 0, 'failed' => 1, 'exhausted' => 0], $stats);
        self::assertCount(1, $database->updates);
        $update = $database->updates[0];
        self::assertSame('wx_pending_vouchers', $update['table']);
        self::assertSame(1, $update['data']['retry_count'] ?? null);
        $retryAt = strtotime((string) ($update['data']['next_retry_at'] ?? ''));
        self::assertNotFalse($retryAt);
        self::assertGreaterThanOrEqual($startedAt + 48, $retryAt);
        self::assertLessThanOrEqual(time() + 72, $retryAt);
    }

    public function testRefundRetryJitterMatchesTwentyPercentWindow(): void
    {
        $method = (new ReflectionClass(RefundsRetryProcessor::class))->getMethod('withJitter');
        $method->setAccessible(true);

        for ($i = 0; $i < 40; $i++) {
            $delay = (int) $method->invoke(null, 100);
            self::assertGreaterThanOrEqual(80, $delay);
            self::assertLessThanOrEqual(120, $delay);
        }
        self::assertGreaterThanOrEqual(1, (int) $method->invoke(null, 0));
    }

    public function testRefundRetryJitterStaysProtectedForSubclassSeam(): void
    {
        // withJitter belongs to the deliberate protected-static seam that
        // RefundsRetryProcessorFakeGateway (integration suite) extends; narrowing
        // it to private silently removes that seam while keeping the same call graph.
        $method = (new ReflectionClass(RefundsRetryProcessor::class))->getMethod('withJitter');
        self::assertTrue($method->isProtected());
    }

    public function testPendingVoucherJitterExtendsBackoffInBothDirections(): void
    {
        // base ±20%：jitter 必须能推高 next_retry_at（`+` 变 `-` 会系统性提前重试）。
        // 40 次采样内至少一次 > base 的概率约 1-(21/41)^40。
        $method = (new ReflectionClass(PendingVouchersProcessor::class))->getMethod('withJitter');
        $method->setAccessible(true);

        $sawExtension = false;
        for ($i = 0; $i < 40; $i++) {
            $delay = (int) $method->invoke(null, 100);
            self::assertGreaterThanOrEqual(80, $delay);
            self::assertLessThanOrEqual(120, $delay);
            $sawExtension = $sawExtension || $delay > 100;
        }
        self::assertTrue($sawExtension, 'jitter 必须同时向 ± 两个方向偏移退避窗口');
    }

    public function testPendingVoucherDefaultBatchSizeIsFifty(): void
    {
        $database = new RecordingFakeDatabase(null, []);
        wxc_test_database_instance_property()->setValue(null, $database);

        $stats = PendingVouchersProcessor::run();

        self::assertSame(['processed' => 0, 'success' => 0, 'failed' => 0, 'exhausted' => 0], $stats);
        self::assertNotEmpty($database->queries);
        $binds = $database->queries[0]['params'];
        self::assertSame([50], $binds);
    }

    public function testPendingVoucherRunSkipsWhenProcessorLockIsHeld(): void
    {
        $database = new RecordingFakeDatabase(null, []);
        wxc_test_database_instance_property()->setValue(null, $database);

        $lockPath = APP_ROOT . '/tmp/pending_vouchers_processor.lock';
        $held = fopen($lockPath, 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));

        try {
            $stats = PendingVouchersProcessor::run(1);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        self::assertSame('another instance running', $stats['skipped'] ?? null);
        self::assertSame(0, $stats['processed']);
    }
}

final class PendingVoucherBackoffDatabaseStub extends RecordingFakeDatabase
{
    public function getAll($sql, $params = [])
    {
        return [[
            'id' => 7,
            'openid' => 'oBACKOFF',
            'amount' => 0,
            'transaction_id' => 'WX_BACKOFF',
            'source' => 'wechat_pay',
            'out_trade_no' => 'WXC_BACKOFF',
            'retry_count' => 0,
            'callback_data' => '{}',
        ]];
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/RepoScanPathFilter.php';
require_once APP_ROOT . '/core/modules/RefundRecords/RefundRequestRepository.php';

final class RefundRequestRepositoryRecordingDatabase extends RecordingFakeDatabase
{
    /** @var array<int, array{sql:string,params:array}> */
    public array $queries = [];

    /** @var array<int, array{table:string,data:array}> */
    public array $inserts = [];

    /** @var array<int, array{table:string,data:array,where:string,params:array}> */
    public array $updates = [];

    public bool $transactionOpen = false;
    public int $strictReads = 0;
    public bool $throwStrictReads = false;

    public function getRow($sql, $params = [])
    {
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        return null;
    }

    public function getAll($sql, $params = [])
    {
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        return [];
    }

    public function getRowStrict($sql, $params = [])
    {
        $this->strictReads++;
        if ($this->throwStrictReads) {
            throw new RuntimeException('simulated strict read failure');
        }
        return $this->getRow($sql, $params);
    }

    public function getAllStrict($sql, $params = [])
    {
        return $this->getAll($sql, $params);
    }

    public function insert($table, $data)
    {
        $this->inserts[] = ['table' => $table, 'data' => $data];
        return 42;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        $this->updates[] = ['table' => $table, 'data' => $data, 'where' => $where, 'params' => $whereParams];
        return 1;
    }

    public function inTransaction(): bool
    {
        return $this->transactionOpen;
    }
}

final class RefundRequestRepositoryTest extends TestCase
{
    private function fakeDb(): RefundRequestRepositoryRecordingDatabase
    {
        return new RefundRequestRepositoryRecordingDatabase();
    }

    public function testFindBlockingByVoucherIdForUpdateRequiresTransaction(): void
    {
        $repo = new RefundRequestRepository($this->fakeDb());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->findBlockingByVoucherId(7, true);
    }

    public function testFindBlockingByVoucherIdUsesDuplicateGuardAndOptionalLock(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new RefundRequestRepository($db);

        $this->assertNull($repo->findBlockingByVoucherId(7, true));

        $this->assertStringContainsString('FROM wx_refund_requests', $db->queries[0]['sql']);
        $this->assertStringContainsString("status IN ('pending', 'approved', 'refunding', 'completed')", $db->queries[0]['sql']);
        $this->assertStringContainsString("status = 'failed' AND refund_no IS NOT NULL", $db->queries[0]['sql']);
        $this->assertStringContainsString('LIMIT 1 FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame([7], $db->queries[0]['params']);
        $this->assertSame(1, $db->strictReads);
    }

    public function testInsertPendingCreatesRefundRequestRow(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $id = $repo->insertPending(7, 'XCABC12345', 'openid_123', '13800138000', '[全额退款] 原因内容足够长', 138.0, '2026-05-29 12:00:00');

        $this->assertSame(42, $id);
        $this->assertSame('wx_refund_requests', $db->inserts[0]['table']);
        $this->assertSame(7, $db->inserts[0]['data']['voucher_id']);
        $this->assertSame('pending', $db->inserts[0]['data']['status']);
        $this->assertSame('2026-05-29 12:00:00', $db->inserts[0]['data']['created_at']);
    }

    public function testFindLatestByVoucherIdOrdersNewestFirst(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertNull($repo->findLatestByVoucherId(7));

        $this->assertStringContainsString('WHERE voucher_id = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('ORDER BY created_at DESC LIMIT 1', $db->queries[0]['sql']);
        $this->assertSame([7], $db->queries[0]['params']);
    }

    public function testFindLatestByVoucherIdRejectsNonPositiveIdWithoutQuery(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertNull($repo->findLatestByVoucherId(0));
        $this->assertNull($repo->findLatestByVoucherId(-3));
        $this->assertSame([], $db->queries);
    }

    public function testLockForAdminReviewRejectsNonPositiveIdBeforeTransactionCheck(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertNull($repo->lockForAdminReview(0));
        $this->assertSame([], $db->queries);
    }

    public function testMarkFailedRejectsNonPositiveIdWithoutWrite(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertSame(0, $repo->markFailed(0, 'note'));
        $this->assertSame([], $db->updates);
    }

    public function testListRecentByOpenidDefaultsToLimit10(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertSame([], $repo->listRecentByOpenid('openid_123'));
        $this->assertStringContainsString('LIMIT 10', $db->queries[0]['sql']);
    }

    public function testListRecentByPhoneDefaultsToLimit10(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertSame([], $repo->listRecentByPhone('13800138000'));
        $this->assertStringContainsString('LIMIT 10', $db->queries[0]['sql']);
    }



    public function testListRecentByOpenidUsesOpenidSubjectAndPlanJoin(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertSame([], $repo->listRecentByOpenid('openid_123', 99));

        $this->assertStringContainsString('LEFT JOIN wx_voucher v ON r.voucher_id = v.id', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE r.user_openid = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('ORDER BY r.created_at DESC LIMIT 50', $db->queries[0]['sql']);
        $this->assertSame(['openid_123'], $db->queries[0]['params']);
    }

    public function testListRecentByPhoneUsesPhoneSubjectAndPlanJoin(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertSame([], $repo->listRecentByPhone('13800138000', 0));

        $this->assertStringContainsString('LEFT JOIN wx_voucher v ON r.voucher_id = v.id', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE r.user_phone = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('ORDER BY r.created_at DESC LIMIT 1', $db->queries[0]['sql']);
        $this->assertSame(['13800138000'], $db->queries[0]['params']);
    }

    public function testFindNotifyPayloadByRefundNoPrefersActiveRows(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertNull($repo->findNotifyPayloadByRefundNo('RF20260529ABC'));

        $this->assertStringContainsString('FROM wx_refund_requests r', $db->queries[0]['sql']);
        $this->assertStringContainsString('LEFT JOIN wx_voucher v ON v.id = r.voucher_id', $db->queries[0]['sql']);
        $this->assertStringContainsString("WHEN r.status IN ('approved', 'refunding') THEN 0", $db->queries[0]['sql']);
        $this->assertStringContainsString('LIMIT 1', $db->queries[0]['sql']);
        $this->assertSame(['RF20260529ABC'], $db->queries[0]['params']);
        $this->assertSame(1, $db->strictReads);
    }

    public function testNotifyReadsFailClosedOnDatabaseError(): void
    {
        $db = $this->fakeDb();
        $db->throwStrictReads = true;
        $repo = new RefundRequestRepository($db);

        try {
            $repo->findNotifyPayloadByRefundNo('RF20260529ABC');
            self::fail('notify lookup must not turn a database error into a missing refund');
        } catch (RuntimeException $e) {
            self::assertSame('simulated strict read failure', $e->getMessage());
        }

        $db->transactionOpen = true;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('simulated strict read failure');
        $repo->lockStatusById(7);
    }

    public function testGatewayPreconditionUsesStrictBoundSnapshot(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        self::assertNull($repo->findGatewayPreconditionById(7));
        self::assertStringContainsString('FROM wx_refund_requests r', $db->queries[0]['sql']);
        self::assertStringContainsString('INNER JOIN wx_voucher v ON v.id = r.voucher_id', $db->queries[0]['sql']);
        self::assertStringContainsString('r.status, r.refund_no, r.refund_amount', $db->queries[0]['sql']);
        self::assertStringContainsString('v.payment_channel, v.wx_transaction_id, v.out_trade_no', $db->queries[0]['sql']);
        self::assertStringNotContainsString('FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame([7], $db->queries[0]['params']);
        self::assertSame(1, $db->strictReads);

        $db->throwStrictReads = true;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('simulated strict read failure');
        $repo->findGatewayPreconditionById(7);
    }

    public function testLockForAdminReviewRequiresTransaction(): void
    {
        $repo = new RefundRequestRepository($this->fakeDb());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->lockForAdminReview(7);
    }

    public function testLockForAdminReviewUsesStrictForUpdateRead(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new RefundRequestRepository($db);

        self::assertNull($repo->lockForAdminReview(7));
        self::assertStringContainsString('SELECT id, voucher_id, voucher_code, user_openid', $db->queries[0]['sql']);
        self::assertStringContainsString('FROM wx_refund_requests WHERE id = ? FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame([7], $db->queries[0]['params']);
        self::assertSame(1, $db->strictReads);
    }

    public function testLockStatusByIdRequiresTransaction(): void
    {
        $repo = new RefundRequestRepository($this->fakeDb());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->lockStatusById(7);
    }

    public function testLockStatusByIdUsesForUpdate(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new RefundRequestRepository($db);

        $this->assertNull($repo->lockStatusById(7));

        $this->assertStringContainsString('SELECT id, status, dispatch_token FROM wx_refund_requests WHERE id = ? FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame([7], $db->queries[0]['params']);
        $this->assertSame(1, $db->strictReads);
    }

    public function testMarkCompletedWritesRefundTime(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new RefundRequestRepository($db);

        $this->assertSame(1, $repo->markCompleted(7, '2026-05-29 12:30:00'));

        $this->assertSame('wx_refund_requests', $db->updates[0]['table']);
        $this->assertSame([
            'status' => 'completed',
            'refund_time' => '2026-05-29 12:30:00',
            'dispatch_token' => null,
            'dispatch_started_at' => null,
        ], $db->updates[0]['data']);
        $this->assertSame('id = ?', $db->updates[0]['where']);
        $this->assertSame([7], $db->updates[0]['params']);
    }

    public function testMarkCompletedRequiresTransaction(): void
    {
        $repo = new RefundRequestRepository($this->fakeDb());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->markCompleted(7, '2026-05-29 12:30:00');
    }

    public function testMarkFailedTruncatesAdminNote(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new RefundRequestRepository($db);
        $message = str_repeat('退款失败', 200);

        $this->assertSame(1, $repo->markFailed(7, $message));

        $this->assertSame('wx_refund_requests', $db->updates[0]['table']);
        $this->assertSame('failed', $db->updates[0]['data']['status']);
        $this->assertNull($db->updates[0]['data']['refund_no']);
        $this->assertNull($db->updates[0]['data']['dispatch_token']);
        $this->assertSame(500, mb_strlen($db->updates[0]['data']['admin_note'], 'UTF-8'));
        $this->assertSame('id = ?', $db->updates[0]['where']);
        $this->assertSame([7], $db->updates[0]['params']);
    }

    public function testMarkFailedPreservesAdminNoteContent(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new RefundRequestRepository($db);

        $this->assertSame(1, $repo->markFailed(7, 'gateway timeout: code 504'));

        // mb_substr(..., 0, 500) 必须从首字符开始截取，不得丢弃首个字符。
        $this->assertSame('gateway timeout: code 504', $db->updates[0]['data']['admin_note']);
    }

    public function testAnonymizeByVoucherSubjectUsesOnlyExplicitOpenidBindings(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        self::assertSame(1, $repo->anonymizeByVoucherSubjectOpenid('owner-openid'));

        $update = $db->updates[0];
        self::assertSame('wx_refund_requests', $update['table']);
        self::assertStringContainsString('voucher_id IN (SELECT id FROM wx_voucher', $update['where']);
        self::assertStringContainsString('user_openid = ? OR phone_bound_openid = ?', $update['where']);
        self::assertStringNotContainsString('user_phone = ?', $update['where']);
        self::assertSame(['owner-openid', 'owner-openid'], $update['params']);
    }

    public function testMarkFailedRequiresTransaction(): void
    {
        $repo = new RefundRequestRepository($this->fakeDb());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->markFailed(7, 'gateway failed');
    }

    public function testIdOnlyRefundMutatorsAreOnlyUsedBehindExecutionServiceBoundary(): void
    {
        $root = APP_ROOT;
        $methods = ['lockStatusById', 'markCompleted', 'markFailed'];
        $allowed = [
            'core/modules/PaymentOperations/RefundExecutionService.php',
            'tests/unit/RefundRequestRepositoryTest.php',
            'tests/unit/PaymentNotifyCircuitBreakerTest.php',
        ];
        $violations = [];

        $files = RepoScanPathFilter::phpFiles($root);
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (strpos($path, $root . '/vendor/') === 0 || strpos($path, $root . '/tmp/') === 0) {
                continue;
            }
            $relative = substr($path, strlen($root) + 1);
            $source = (string) file_get_contents($path);
            foreach ($methods as $method) {
                if (strpos($source, '->' . $method . '(') === false) {
                    continue;
                }
                if (!in_array($relative, $allowed, true)) {
                    $violations[] = $relative . ' references ' . $method;
                }
            }
        }

        self::assertSame([], $violations);
        $execution = (string) file_get_contents($root . '/core/modules/PaymentOperations/RefundExecutionService.php');
        self::assertStringContainsString('lockStatusById($intent->requestId())', $execution);
        self::assertStringContainsString("in_array(\$lockedStatus, ['completed', 'failed'], true)", $execution);
    }

    public function testAnonymizeByOpenidClearsRefundPii(): void
    {
        $db = $this->fakeDb();
        $repo = new RefundRequestRepository($db);

        $this->assertSame(1, $repo->anonymizeByOpenid('openid_123'));

        $this->assertSame('wx_refund_requests', $db->updates[0]['table']);
        $this->assertSame(['refund_reason' => '', 'user_phone' => ''], $db->updates[0]['data']);
        $this->assertSame('user_openid = ?', $db->updates[0]['where']);
        $this->assertSame(['openid_123'], $db->updates[0]['params']);
    }
}

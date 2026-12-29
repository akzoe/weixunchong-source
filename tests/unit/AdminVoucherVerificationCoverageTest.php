<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/VoucherLifecycle/AdminVoucherVerification.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AdminVoucherVerification 刻画性覆盖测试（后台人工核销 pending→used）。
 *
 * 覆盖：行锁读券 → 状态守卫（不存在 / 非 pending / 已有生效退款单）→
 * CAS 状态机转移（affected=1 commit + 审计；affected!=1 抛错回滚）→
 * 顶层 catch 回滚 + 错误日志 + 脱敏失败信封。
 *
 * 不可达分支说明：
 *  - rollBackWithFailure() 的 inTransaction()===false 分支：该方法仅在
 *    beginTransaction() 之后的 try 块内被调用，事务恒活跃。
 *  - verify() catch 的 inTransaction()===false 分支：同上，异常抛出点
 *    都在已开启的事务内（beginTransaction 本身抛错会直接逃出 verify，
 *    不进 catch 的可观察路径——fake 无法让 begin 抛错后还返回结果）。
 */
final class AdminVoucherVerificationCoverageTest extends TestCase
{
    private string $auditFile;
    private string $auditBefore = '';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [
            'admin_auth_mode' => 'password',
            'admin_username' => 'cov-admin',
            'admin_role' => 'admin',
        ];
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->auditFile = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $this->auditBefore = is_file($this->auditFile) ? (string) file_get_contents($this->auditFile) : '';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    /** 最近一次测试追加的审计行。 */
    private function auditTail(): string
    {
        return is_file($this->auditFile)
            ? substr((string) file_get_contents($this->auditFile), strlen($this->auditBefore))
            : '';
    }

    /** @return array{0:array<string,mixed>,1:RecordingFakeDatabase} */
    private function runVerify(RecordingFakeDatabase $db, int $voucherId = 5): array
    {
        $result = (new AdminVoucherVerification($db))->verify($voucherId, 'cov-admin');
        return [$result, $db];
    }

    public function testVerifyMissingVoucherRollsBack(): void
    {
        $db = new RecordingFakeDatabase(null); // 锁读无行

        [$result] = $this->runVerify($db);

        self::assertFalse($result['success']);
        self::assertSame('订单不存在或已删除，请刷新列表后重新选择', $result['message']);
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates, '锁不到卡券不得写状态');
    }

    public function testVerifyNonPendingVoucherRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'wx_voucher') !== false
                ? ['voucher_code' => 'XC-USED-1', 'status' => 'used']
                : null;
        });

        [$result] = $this->runVerify($db);

        self::assertFalse($result['success']);
        self::assertSame('订单已不在待核验状态，请刷新列表核对最新状态', $result['message']);
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates);
    }

    public function testVerifyBlockedByActiveRefundRequest(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return ['id' => 9, 'status' => 'pending', 'voucher_id' => 5];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return ['voucher_code' => 'XC-PEND-1', 'status' => 'pending'];
            }
            return null;
        });

        [$result] = $this->runVerify($db);

        self::assertFalse($result['success']);
        self::assertSame('订单已有生效退款请求，请先在退款审核中完成核对', $result['message']);
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->updates, '存在生效退款单时不得核销');
    }

    public function testVerifyPendingVoucherCommitsAndAudits(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return null; // 无阻塞退款单
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return ['voucher_code' => 'XC-OK-1', 'status' => 'pending'];
            }
            return null;
        });

        [$result] = $this->runVerify($db);

        self::assertTrue($result['success']);
        self::assertSame('订单已核验', $result['message']);
        self::assertSame('completed', $result['outcome']);
        self::assertSame('used', $result['next_state']);
        self::assertSame('voucher:5', $result['audit_ref']);
        self::assertSame('未发生资金变化', $result['funds_effect']);
        self::assertSame('继续处理当前筛选中的下一条订单', $result['recommended_next_action']);

        self::assertSame(['begin', 'update:wx_voucher', 'commit'], $db->calls);
        self::assertCount(1, $db->updates);
        $update = $db->updates[0];
        self::assertSame('wx_voucher', $update['table']);
        self::assertSame('used', $update['data']['status'], 'CAS 必须推进到 used');
        self::assertArrayHasKey('use_time', $update['data'], '核销必须落 use_time');
        self::assertSame('id = ? AND status = ?', $update['where'], '必须 CAS 原状态防并发漂移');
        self::assertSame([5, 'pending'], $update['params']);

        $tail = $this->auditTail();
        self::assertStringContainsString('ACTION:verify', $tail, '核销成功必须写审计日志');
        self::assertStringContainsString('ID:5', $tail);
        self::assertStringContainsString('XC-OK-1', $tail);
    }

    public function testVerifyLostTransitionRollsBackAsFailure(): void
    {
        // CAS 更新返回 0 行（并发已漂移）→ 抛 RuntimeException → catch 回滚
        $db = new VerifyCovDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return ['voucher_code' => 'XC-RACE-1', 'status' => 'pending'];
            }
            return null;
        });
        $db->updateResult = 0;

        [$result] = $this->runVerify($db);

        self::assertFalse($result['success']);
        self::assertSame('核验失败，请刷新订单状态后再试', $result['message']);
        self::assertSame(['begin', 'update:wx_voucher', 'rollback'], $db->calls);
    }

    public function testVerifyStorageExceptionRollsBackAndFails(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            throw new RuntimeException('lock read failed');
        });

        [$result] = $this->runVerify($db);

        self::assertFalse($result['success']);
        self::assertSame('核验失败，请刷新订单状态后再试', $result['message']);
        self::assertSame(['begin', 'rollback'], $db->calls);
    }
}

/** 可脚本化 update 结果的 fake（CAS 失败注入）。 */
final class VerifyCovDatabase extends RecordingFakeDatabase
{
    /** @var int|null 非 null 时 update() 返回该值 */
    public ?int $updateResult = null;

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        return $this->updateResult ?? 1;
    }
}

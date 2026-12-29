<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';

/** insert 可注入异常的 fake；getRow 走 RecordingFakeDatabase 的 callable 路由。 */
final class VoucherServiceSeamFakeDatabase extends RecordingFakeDatabase
{
    /** @var Exception|null */
    public ?Exception $insertException = null;

    public function insert($table, $data)
    {
        $this->calls[] = 'insert:' . (string) $table;
        if ($this->insertException !== null) {
            throw $this->insertException;
        }
        return $this->nextInsertId;
    }
}

final class VoucherServiceSeamTest extends TestCase
{
    /** @var mixed */
    private $previousInstance;

    protected function tearDown(): void
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $prop->setValue(null, $this->previousInstance);
        parent::tearDown();
    }

    /** @return mixed */
    private function withFakeDb(RecordingFakeDatabase $fake, callable $fn)
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousInstance = $prop->getValue();
        $prop->setValue(null, $fake);
        try {
            return $fn();
        } finally {
            $prop->setValue(null, $this->previousInstance);
        }
    }

    // ── validateCodeFormat 锚点 ───────────────────────────────────

    public function testValidateCodeFormatRequiresAnchoredXcPrefix(): void
    {
        self::assertTrue(VoucherService::validateCodeFormat('XC12345678'));
        // 前缀前出现其他字符时必须拒绝；去掉 ^ 锚点会把子串误判为合法
        self::assertFalse(VoucherService::validateCodeFormat('XXC12345678'));
        self::assertFalse(VoucherService::validateCodeFormat(' XC12345678'));
        self::assertFalse(VoucherService::validateCodeFormat('XC123456789'));
    }

    // ── timingForDisplay ──────────────────────────────────────────

    public function testTimingForDisplayCastsExpireTimeToString(): void
    {
        $out = VoucherService::timingForDisplay([
            'plan_type'   => 'standard',
            'expire_time' => 1700000000,
        ]);
        self::assertSame('1700000000', $out['redemption_expiry']);
    }

    public function testTimingForDisplayUnknownPlanDefaultsServiceDaysToZero(): void
    {
        $out = VoucherService::timingForDisplay([
            'plan_type'   => 'no_such_plan_key',
            'expire_time' => '2026-01-01 00:00:00',
        ]);
        self::assertSame(0, $out['service_days']);
    }

    // ── assertPending 消息 ────────────────────────────────────────

    public function testAssertPendingMessagePrefixesAction(): void
    {
        try {
            VoucherService::assertPending(['status' => 'used'], '退款');
            self::fail('expected exception');
        } catch (Exception $e) {
            self::assertSame('无法退款: 该凭证已被使用', $e->getMessage());
        }
    }

    // ── getByCode 主体分支 ────────────────────────────────────────

    public function testGetByCodeFallsBackToPhoneScopeWhenOpenidEmpty(): void
    {
        $fake = new RecordingFakeDatabase(['id' => 5, 'voucher_code' => 'XCABCD0001']);
        $entity = $this->withFakeDb($fake, function () {
            return VoucherService::getByCode('XCABCD0001', '', '13800138000');
        });

        self::assertNotNull($entity);
        self::assertCount(1, $fake->queries);
        self::assertStringContainsString('user_phone', $fake->queries[0]['sql']);
        self::assertSame(['XCABCD0001', '13800138000'], $fake->queries[0]['params']);
    }

    public function testGetByCodeQueriesPhoneBranchWhenOpenidNull(): void
    {
        $fake = new RecordingFakeDatabase(['id' => 6, 'voucher_code' => 'XCABCD0002']);
        $entity = $this->withFakeDb($fake, function () {
            return VoucherService::getByCode('XCABCD0002', null, '13800138000');
        });

        self::assertInstanceOf(VoucherEntity::class, $entity);
        self::assertStringContainsString('user_phone', $fake->queries[0]['sql']);
    }

    public function testGetByCodeEmptyScopesReturnNullWithoutQuery(): void
    {
        $fake = new RecordingFakeDatabase(['id' => 7]);
        $entity = $this->withFakeDb($fake, function () {
            return VoucherService::getByCode('XCABCD0003', null, '');
        });

        self::assertNull($entity);
        self::assertSame([], $fake->queries);
    }

    // ── createVoucher 幂等重试路径（1062 / fallback / 优先级） ──────

    /**
     * code=1062 但消息不含 'Duplicate entry' 时也必须走幂等回查。
     * mutant: ==1062 → ==1063 会把此路径落到通用失败。
     */
    public function testDuplicateCode1062WithoutMessageReturnsExistingVoucher(): void
    {
        $fake = new VoucherServiceSeamFakeDatabase(function (string $sql, array $params) {
            // findReprint 的 FOR UPDATE 查重先返回 null，放行到 insert 抛 1062；
            // 异常处理器里不带 FOR UPDATE 的同键回查才命中既有券。
            if (strpos($sql, 'wx_voucher') !== false && strpos($sql, 'wx_transaction_id') !== false) {
                return strpos($sql, 'FOR UPDATE') !== false ? null : ['voucher_code' => 'XCREPRINT1'];
            }
            return null;
        });
        $fake->insertException = new Exception('simulated unique conflict', 1062);

        $result = $this->withFakeDb($fake, function () {
            return VoucherService::createVoucher('o_openid_1', 138, 'TXN_DUP_1062', 'wechat', 'ORD-1062');
        });

        self::assertTrue($result['success']);
        self::assertTrue($result['is_reprint']);
        self::assertSame('XCREPRINT1', $result['voucher_code']);
    }

    /**
     * txn 命中后不得再用 out_trade_no 覆盖结果。
     * mutant: `!$existing && $orderNumber !== ''` → `||` 会用第二查覆盖第一查命中。
     */
    public function testDuplicateReprintPrefersTransactionIdHitOverOrderNumber(): void
    {
        $fake = new VoucherServiceSeamFakeDatabase(function (string $sql, array $params) {
            if (strpos($sql, 'wx_voucher') === false) {
                return null;
            }
            if (strpos($sql, 'wx_transaction_id') !== false) {
                return strpos($sql, 'FOR UPDATE') !== false ? null : ['voucher_code' => 'XCREPRINT1'];
            }
            if (strpos($sql, 'out_trade_no') !== false) {
                return strpos($sql, 'FOR UPDATE') !== false ? null : ['voucher_code' => 'XCORDERNO2'];
            }
            return null;
        });
        $fake->insertException = new Exception('Duplicate entry for key wx_transaction_id');

        $result = $this->withFakeDb($fake, function () {
            return VoucherService::createVoucher('o_openid_1', 138, 'TXN_DUP_PRIO', 'wechat', 'ORD-PRIO');
        });

        self::assertTrue($result['success']);
        self::assertSame('XCREPRINT1', $result['voucher_code']);
    }

    /**
     * out_trade_no 兜底查询参数必须 trim。
     * mutant: UnwrapTrim 会用未裁剪的 ' ORD-TRIM ' 查询。
     */
    public function testDuplicateFallbackQueriesTrimmedOrderNumber(): void
    {
        $threw = false;
        $fake = new VoucherServiceSeamFakeDatabase(function (string $sql, array $params) use (&$threw) {
            if (!$threw && strpos($sql, 'wx_voucher') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                $threw = true;
                throw new Exception('Duplicate entry for key out_trade_no');
            }
            return null;
        });

        $this->withFakeDb($fake, function () {
            return VoucherService::createVoucher('o_openid_1', 138, 'TXN_DUP_TRIM', 'wechat', '  ORD-TRIM  ');
        });

        $fallbackQueries = array_values(array_filter($fake->queries, function (array $q): bool {
            return strpos($q['sql'], 'wx_voucher') !== false
                && strpos($q['sql'], 'out_trade_no') !== false
                && strpos($q['sql'], 'FOR UPDATE') === false;
        }));
        self::assertNotEmpty($fallbackQueries);
        self::assertSame(['ORD-TRIM'], $fallbackQueries[0]['params']);
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

/**
 * VoucherRepository 单元测试
 *
 * 测试范围：参数验证、状态机转移规则、异常抛出
 * 注：涉及数据库操作的完整流程测试归集成测试
 */
final class VoucherRepositoryTest extends TestCase
{
    private function fakeDb(): RecordingFakeDatabase
    {
        return new class extends RecordingFakeDatabase {
            /** @var array<int, array{table:string,data:array,where:string,params:array}> */
            public array $updates = [];

            /** @var array<int, array{sql:string,params:array}> */
            public array $queries = [];

            public bool $transactionOpen = false;
            public int $strictReads = 0;

            public function __construct()
            {
                parent::__construct();
            }

            public function update($table, $data, $where, $whereParams = [])
            {
                $this->updates[] = ['table' => $table, 'data' => $data, 'where' => $where, 'params' => $whereParams];
                return 1;
            }

            public function getAll($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return [];
            }

            public function getRow($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return null;
            }

            public function getRowStrict($sql, $params = [])
            {
                $this->strictReads++;
                return $this->getRow($sql, $params);
            }

            public function getAllStrict($sql, $params = [])
            {
                return $this->getAll($sql, $params);
            }

            public function inTransaction(): bool
            {
                return $this->transactionOpen;
            }
        };
    }

    // ── transitionStatus 参数验证 ─────────────────────────────────

    public function testTransitionStatusThrowsWhenExtrasContainsStatusKey(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('extras must not contain "status" key');

        $repo->transitionStatus(1, VoucherStatus::PENDING, VoucherStatus::USED, [
            'status' => 'invalid',
            'use_time' => date('Y-m-d H:i:s')
        ]);
    }

    // ── transitionStatus 状态机验证 ───────────────────────────────

    public function testTransitionStatusThrowsOnIllegalTransition(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(IllegalVoucherTransition::class);

        // USED → PENDING 是非法转移
        $repo->transitionStatus(1, VoucherStatus::USED, VoucherStatus::PENDING);
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function illegalTransitionsProvider(): array
    {
        return [
            'used to pending'     => [VoucherStatus::USED, VoucherStatus::PENDING],
            'used to refunding'   => [VoucherStatus::USED, VoucherStatus::REFUNDING],
            'used to refunded'    => [VoucherStatus::USED, VoucherStatus::REFUNDED],
            'used to expired'     => [VoucherStatus::USED, VoucherStatus::EXPIRED],
            'refunded to pending' => [VoucherStatus::REFUNDED, VoucherStatus::PENDING],
            'refunded to used'    => [VoucherStatus::REFUNDED, VoucherStatus::USED],
            'refunded to refunding' => [VoucherStatus::REFUNDED, VoucherStatus::REFUNDING],
            'refunded to expired' => [VoucherStatus::REFUNDED, VoucherStatus::EXPIRED],
            'pending to pending'  => [VoucherStatus::PENDING, VoucherStatus::PENDING], // 自转移非法
        ];
    }

    /** @dataProvider illegalTransitionsProvider */
    public function testTransitionStatusRejectsIllegalTransitions(string $from, string $to): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(IllegalVoucherTransition::class);

        $repo->transitionStatus(1, $from, $to);
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function legalTransitionsProvider(): array
    {
        return [
            'pending to used'       => [VoucherStatus::PENDING, VoucherStatus::USED],
            'pending to refunding'  => [VoucherStatus::PENDING, VoucherStatus::REFUNDING],
            'pending to refunded'   => [VoucherStatus::PENDING, VoucherStatus::REFUNDED],
            'pending to expired'    => [VoucherStatus::PENDING, VoucherStatus::EXPIRED],
            'refunding to refunded' => [VoucherStatus::REFUNDING, VoucherStatus::REFUNDED],
            'refunding to pending'  => [VoucherStatus::REFUNDING, VoucherStatus::PENDING],
            'expired to refunding'  => [VoucherStatus::EXPIRED, VoucherStatus::REFUNDING],
            'expired to refunded'   => [VoucherStatus::EXPIRED, VoucherStatus::REFUNDED],
        ];
    }

    /**
     * @dataProvider legalTransitionsProvider
     * 注：此测试验证状态机规则通过后会进入数据库操作，
     * 由于缺少测试数据库环境，预期会因数据库错误而失败。
     * 完整的成功路径测试归集成测试。
     */
    public function testTransitionStatusAcceptsLegalTransitions(string $from, string $to): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(1, $repo->transitionStatus(7, $from, $to));
        $this->assertSame('wx_voucher', $db->updates[0]['table']);
        $this->assertSame($to, $db->updates[0]['data']['status']);
        $this->assertSame('id = ? AND status = ?', $db->updates[0]['where']);
        $this->assertSame([7, $from], $db->updates[0]['params']);
    }

    // ── attachFields 参数验证 ─────────────────────────────────────

    public function testAttachFieldsThrowsWhenPatchIsEmpty(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('patch must not be empty');

        $repo->attachFields(1, VoucherStatus::USED, []);
    }

    public function testAttachFieldsThrowsWhenPatchContainsStatusKey(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('patch must not contain "status" key');

        $repo->attachFields(1, VoucherStatus::USED, [
            'status' => 'invalid',
            'wx_refund_id' => 'refund_123'
        ]);
    }

    public function testAttachFieldsAcceptsValidPatch(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(1, $repo->attachFields(7, VoucherStatus::USED, ['wx_refund_id' => 'refund_123']));
        $this->assertSame('wx_voucher', $db->updates[0]['table']);
        $this->assertSame(['wx_refund_id' => 'refund_123'], $db->updates[0]['data']);
        $this->assertSame([7, VoucherStatus::USED], $db->updates[0]['params']);
    }

    // ── findPendingByOpenid 边界条件 ──────────────────────────────

    public function testFindPendingByOpenidBoundsLimitToMinimum(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $repo->findPendingByOpenid('openid_123', 0);

        $this->assertStringContainsString('LIMIT 1', $db->queries[0]['sql']);
    }

    public function testFindPendingByOpenidBoundsLimitToMaximum(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $repo->findPendingByOpenid('openid_123', 999);

        $this->assertStringContainsString('LIMIT 50', $db->queries[0]['sql']);
    }

    public function testFindAccountProjectionRowsByOpenidUsesSubjectScopeAndOmitsPii(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame([], $repo->findAccountProjectionRowsByOpenid(''));
        $this->assertSame([], $db->queries);

        $repo->findAccountProjectionRowsByOpenid('openid_123');

        $sql = $db->queries[0]['sql'];
        $this->assertStringContainsString('FROM wx_voucher v', $sql);
        $this->assertStringContainsString('v.user_openid = ?', $sql);
        $this->assertStringContainsString("v.status IN ('pending','refunding','refunded')", $sql);
        $this->assertStringContainsString('AS refund_status', $sql);
        $this->assertStringContainsString("'failed'", $sql, '失败退款也必须进入账户退款投影');
        $this->assertStringNotContainsString('user_phone', $sql);
        $this->assertStringNotContainsString('LIMIT 100', $sql);
        $this->assertSame(['openid_123'], $db->queries[0]['params']);
    }

    public function testLockAdminRefundVoucherByIdReturnsNullForInvalidId(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        self::assertNull($repo->lockAdminRefundVoucherById(0));
        self::assertSame([], $db->queries);
    }

    public function testLockAdminRefundVoucherByIdRequiresTransaction(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->lockAdminRefundVoucherById(7);
    }

    public function testLockAdminRefundVoucherByIdUsesStrictForUpdateRead(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new VoucherRepository($db);

        self::assertNull($repo->lockAdminRefundVoucherById(7));
        self::assertStringContainsString('SELECT id, voucher_code, user_openid, price, status', $db->queries[0]['sql']);
        self::assertStringContainsString('FROM wx_voucher WHERE id = ? FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame([7], $db->queries[0]['params']);
        self::assertSame(1, $db->strictReads);
    }

    public function testLockForAdminVerificationRequiresTransaction(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->lockForAdminVerification(7);
    }

    public function testLockForAdminVerificationUsesStrictMinimalForUpdateRead(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new VoucherRepository($db);

        self::assertNull($repo->lockForAdminVerification(7));
        self::assertStringContainsString('SELECT voucher_code, status FROM wx_voucher WHERE id = ? FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame([7], $db->queries[0]['params']);
        self::assertSame(1, $db->strictReads);
    }


    public function testFindByCodeAndOpenidForUpdateReturnsNullWhenCodeIsEmpty(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $result = $repo->findByCodeAndOpenidForUpdate('', 'test_openid');

        $this->assertNull($result);
    }

    public function testFindByCodeAndOpenidForUpdateReturnsNullWhenOpenidIsEmpty(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $result = $repo->findByCodeAndOpenidForUpdate('TEST123', '');

        $this->assertNull($result);
    }

    public function testFindByCodeAndOpenidForUpdateReturnsNullWhenBothAreEmpty(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $result = $repo->findByCodeAndOpenidForUpdate('', '');

        $this->assertNull($result);
    }

    public function testFindByCodeAndOpenidForUpdateThrowsOutsideTransaction(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->findByCodeAndOpenidForUpdate('XCABC12345', 'openid_123');
    }

    public function testFindByCodeAndOpenidForUpdateQueriesInsideTransaction(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findByCodeAndOpenidForUpdate('XCABC12345', 'openid_123'));
        $this->assertStringContainsString('FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame(['XCABC12345', 'openid_123'], $db->queries[0]['params']);
    }

    public function testFindByCodeForRefundSubjectRequiresTransactionWhenLocked(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->findByCodeForRefundSubject('XCABC12345', 'openid_123', '', true);
    }

    public function testFindByCodeForRefundSubjectPrefersOpenidScope(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findByCodeForRefundSubject('XCABC12345', 'openid_123', '13800138000', true));

        $this->assertStringContainsString('FROM wx_voucher WHERE voucher_code = ? AND user_openid = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame(['XCABC12345', 'openid_123'], $db->queries[0]['params']);
    }

    public function testFindByCodeForRefundSubjectFallsBackToPhoneScope(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findByCodeForRefundSubject('XCABC12345', '', '13800138000'));

        $this->assertStringContainsString('FROM wx_voucher WHERE voucher_code = ? AND user_phone = ?', $db->queries[0]['sql']);
        $this->assertStringNotContainsString('FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame(['XCABC12345', '13800138000'], $db->queries[0]['params']);
    }

    public function testFindRefundPayloadByOrderIdSelectsVoucherRefundColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findRefundPayloadByOrderId(12));

        $this->assertStringContainsString('SELECT id, voucher_code, user_phone, price FROM wx_voucher', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE order_id = ? LIMIT 1', $db->queries[0]['sql']);
        $this->assertSame([12], $db->queries[0]['params']);
    }

    public function testFindRefundPayloadByOrderIdLockRequiresTransaction(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('after-sales lock requires an active transaction');

        $repo->findRefundPayloadByOrderId(12, true);
    }

    public function testFindRefundPayloadByOrderIdLocksVoucherInsideTransaction(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findRefundPayloadByOrderId(12, true));

        $this->assertStringContainsString('WHERE order_id = ? LIMIT 1 FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame([12], $db->queries[0]['params']);
        $this->assertSame(1, $db->strictReads);
    }

    public function testFindPendingCodeByOpenidUsesPendingStatus(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findPendingCodeByOpenid('openid_123'));

        $this->assertStringContainsString('SELECT voucher_code FROM wx_voucher WHERE user_openid = ? AND status = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('LIMIT 1', $db->queries[0]['sql']);
        $this->assertSame(['openid_123', VoucherStatus::PENDING], $db->queries[0]['params']);
    }

    public function testFindTerminationBlockingVoucherUsesEveryExactSubjectKey(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findTerminationBlockingVoucher(
            'openid_123',
            [9, 10]
        ));

        $sql = $db->queries[0]['sql'];
        $this->assertStringContainsString('status IN (?,?,?)', $sql);
        $this->assertStringContainsString('user_openid = ?', $sql);
        $this->assertStringContainsString('phone_bound_openid = ?', $sql);
        $this->assertStringContainsString('draft_id IN (?,?)', $sql);
        $this->assertStringNotContainsString('user_phone', $sql);
        $this->assertSame([
            VoucherStatus::PENDING, VoucherStatus::EXPIRED, VoucherStatus::REFUNDING,
            'openid_123',
            'openid_123',
            9,
            10,
        ], $db->queries[0]['params']);
    }

    // ── bindClaimOpenidIfEmpty（领取绑定 CAS）────────────────────

    /** 领取绑定必须是 user_openid IS NULL 守卫的 CAS 单写，并同步清空 claim_token_hash（每 token 只可用一次） */
    public function testBindClaimOpenidIfEmptyUsesNullGuardAndClearsTokenHash(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $affected = $repo->bindClaimOpenidIfEmpty('XCABC12345', 'oNew123', '2026-07-03 17:00:00');

        $this->assertSame(1, $affected);
        $this->assertCount(1, $db->updates, '绑定必须是单条 UPDATE，无前置读-改-写窗口');
        $update = $db->updates[0];
        $this->assertSame('wx_voucher', $update['table']);
        $this->assertSame('voucher_code = ? AND user_openid IS NULL', $update['where'], 'CAS 守卫防并发抢绑');
        $this->assertSame(['XCABC12345'], $update['params']);
        $this->assertSame('oNew123', $update['data']['user_openid']);
        $this->assertNull($update['data']['claim_token_hash'], '绑定成功须清空 token hash，token 不可复用');
    }

    /** 空参数直接拒绝，不发 SQL */
    public function testBindClaimOpenidIfEmptyRejectsBlankInputsWithoutQuery(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(0, $repo->bindClaimOpenidIfEmpty('', 'oNew123', '2026-07-03 17:00:00'));
        $this->assertSame(0, $repo->bindClaimOpenidIfEmpty('XCABC12345', '', '2026-07-03 17:00:00'));
        $this->assertSame(0, $repo->bindClaimOpenidIfEmpty('XCABC12345', 'oNew123', ''));
        $this->assertCount(0, $db->updates, '空参不得触发任何写操作');
    }

    public function testFindRefundUpdateSnapshotForUpdateRequiresTransaction(): void
    {
        $repo = new VoucherRepository($this->fakeDb());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');

        $repo->findRefundUpdateSnapshotForUpdate(7);
    }

    public function testFindRefundUpdateSnapshotForUpdateLocksVoucher(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findRefundUpdateSnapshotForUpdate(7));

        $this->assertStringContainsString('SELECT id, status, expire_time FROM wx_voucher WHERE id = ? FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame([7], $db->queries[0]['params']);
    }

    public function testAnonymizeByOpenidClearsVoucherPhoneBindings(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(1, $repo->anonymizeByOpenid('openid_123'));

        $this->assertSame('wx_voucher', $db->updates[0]['table']);
        $this->assertSame('', $db->updates[0]['data']['user_phone']);
        $this->assertNull($db->updates[0]['data']['claim_token_hash']);
        $this->assertSame('user_openid = ? OR phone_bound_openid = ?', $db->updates[0]['where']);
        $this->assertSame(['openid_123', 'openid_123'], $db->updates[0]['params']);
    }

    public function testFindSuccessPayloadByOutTradeNoForPaymentReturnUsesOrderIndexLookup(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findSuccessPayloadByOutTradeNoForPaymentReturn('20260529123456abcdef12'));

        $this->assertStringContainsString('FROM wx_voucher WHERE out_trade_no = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('ORDER BY id DESC LIMIT 1', $db->queries[0]['sql']);
        $this->assertStringContainsString('auto_use_species', $db->queries[0]['sql']);
        $this->assertStringContainsString('status, order_id', $db->queries[0]['sql']);
        $this->assertSame(['20260529123456abcdef12'], $db->queries[0]['params']);
    }

    public function testFindSuccessPayloadByCodeForPaymentReturnUsesVoucherCodeLookup(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findSuccessPayloadByCodeForPaymentReturn('XCABC12345'));

        $this->assertStringContainsString('FROM wx_voucher WHERE voucher_code = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('LIMIT 1', $db->queries[0]['sql']);
        $this->assertStringContainsString('payment_channel', $db->queries[0]['sql']);
    }

    public function testFindClaimPayloadByCodeForAnonymousClaimSelectsClaimBindingColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findClaimPayloadByCodeForAnonymousClaim('XCABC12345'));

        $this->assertStringContainsString('voucher_code, user_openid, out_trade_no, claim_token_hash, status, expire_time', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE voucher_code = ?', $db->queries[0]['sql']);
    }

    public function testIssueClaimTokenHashIfEmptyUsesGuardedUpdate(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(1, $repo->issueClaimTokenHashIfEmpty('XCABC12345', str_repeat('a', 64)));

        $this->assertSame('wx_voucher', $db->updates[0]['table']);
        $this->assertSame(['claim_token_hash' => str_repeat('a', 64)], $db->updates[0]['data']);
        $this->assertSame('voucher_code = ? AND (claim_token_hash IS NULL OR claim_token_hash = ?)', $db->updates[0]['where']);
        $this->assertSame(['XCABC12345', ''], $db->updates[0]['params']);
    }

    public function testFindClaimTokenHashByCodeSelectsOnlyTokenHash(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame('', $repo->findClaimTokenHashByCode('XCABC12345'));

        $this->assertStringContainsString('SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?', $db->queries[0]['sql']);
        $this->assertSame(['XCABC12345'], $db->queries[0]['params']);
    }

    public function testBindClaimOpenidIfEmptyClearsClaimToken(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(1, $repo->bindClaimOpenidIfEmpty('XCABC12345', 'openid_123', '2026-06-06 12:00:00'));

        $this->assertSame('wx_voucher', $db->updates[0]['table']);
        $this->assertSame('openid_123', $db->updates[0]['data']['user_openid']);
        $this->assertNull($db->updates[0]['data']['claim_token_hash']);
        $this->assertSame('voucher_code = ? AND user_openid IS NULL', $db->updates[0]['where']);
        $this->assertSame(['XCABC12345'], $db->updates[0]['params']);
    }

    public function testFindOwnerOpenidByCodeSelectsOnlyOpenid(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findOwnerOpenidByCode('XCABC12345'));

        $this->assertStringContainsString('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', $db->queries[0]['sql']);
        $this->assertSame(['XCABC12345'], $db->queries[0]['params']);
    }

    public function testFindPaymentStatusByOutTradeNoForCheckoutPollingSelectsStatusColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findPaymentStatusByOutTradeNoForCheckoutPolling('20260529123456abcdef12'));

        $this->assertStringContainsString('status, voucher_code, user_openid, user_phone, auto_use, auto_use_species', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE out_trade_no = ?', $db->queries[0]['sql']);
    }


    public function testIdentifierOnlyPayloadMethodsAreNamedForInternalPaymentFlows(): void
    {
        $reflection = new ReflectionClass(VoucherRepository::class);
        $offenders = [];
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== VoucherRepository::class) {
                continue;
            }
            $name = $method->getName();
            if (!preg_match('/PayloadBy(Code|OutTradeNo)|StatusByOutTradeNo/', $name)) {
                continue;
            }
            if (!preg_match('/For(PaymentReturn|AnonymousClaim|CheckoutPolling)$/', $name)) {
                $offenders[] = $name;
            }
        }

        self::assertSame([], $offenders);
    }

    public function testAttachUserPhoneIfEmptyUsesGuardedUpdate(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $this->assertSame(1, $repo->attachUserPhoneIfEmpty('XCABC12345', '13800138000'));

        $this->assertSame('wx_voucher', $db->updates[0]['table']);
        $this->assertSame(['user_phone' => '13800138000'], $db->updates[0]['data']);
        $this->assertStringContainsString('voucher_code = ?', $db->updates[0]['where']);
        $this->assertStringContainsString('user_phone IS NULL', $db->updates[0]['where']);
        $this->assertSame(['XCABC12345'], $db->updates[0]['params']);
    }

    // ── mutation-kill：默认 limit / phone 分支 SQL / 行↔null / 空参守卫 ──

    /** 默认 limit=2：自动选券一次取两张候选，改动默认值会破坏选券策略 */
    public function testFindPendingByOpenidDefaultsToTwoRows(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new VoucherRepository($db);

        $repo->findPendingByOpenid('openid_123');

        $this->assertStringContainsString('LIMIT 2', $db->queries[0]['sql']);
        $this->assertSame(['openid_123'], $db->queries[0]['params']);
    }

    /** phone 兜底分支必须是合法 SELECT（列名在 SELECT 之后） */
    public function testFindByCodeForRefundSubjectPhoneBranchBuildsValidSelect(): void
    {
        $db = new RecordingFakeDatabase(['id' => 3, 'voucher_code' => 'XCABC12345']);
        $repo = new VoucherRepository($db);

        $row = $repo->findByCodeForRefundSubject('XCABC12345', '', '13800138000');

        $this->assertStringStartsWith('SELECT ', $db->queries[0]['sql']);
        $this->assertStringContainsString('FROM wx_voucher WHERE voucher_code = ? AND user_phone = ?', $db->queries[0]['sql']);
        $this->assertSame(['id' => 3, 'voucher_code' => 'XCABC12345'], $row);
    }

    /** orderId=0 必须短路为 null 且不触库（`<=0` 守卫的边界） */
    public function testFindRefundPayloadByOrderIdZeroIdReturnsNullWithoutQuery(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new VoucherRepository($db);

        $this->assertNull($repo->findRefundPayloadByOrderId(0));
        $this->assertSame([], $db->queries);
    }

    /** 命中行必须原样返回（`$row ?: null` 的 `$row` 分支） */
    public function testFindPendingCodeByOpenidReturnsHitRow(): void
    {
        $db = new RecordingFakeDatabase(['voucher_code' => 'XCPENDING1']);
        $repo = new VoucherRepository($db);

        $this->assertSame(['voucher_code' => 'XCPENDING1'], $repo->findPendingCodeByOpenid('openid_123'));
    }

    /** 空 tokenHash 必须返回 0 且不发 UPDATE */
    public function testIssueClaimTokenHashIfEmptyRejectsBlankHashWithoutWrite(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new VoucherRepository($db);

        $this->assertSame(0, $repo->issueClaimTokenHashIfEmpty('XCABC12345', ''));
        $this->assertSame([], $db->updates);
    }

    /** 命中行的 user_openid 必须透出（`?? ''` 的键序不可换） */
    public function testFindOwnerOpenidByCodeReturnsHitOpenid(): void
    {
        $db = new RecordingFakeDatabase(['user_openid' => 'o_owner_1']);
        $repo = new VoucherRepository($db);

        $this->assertSame('o_owner_1', $repo->findOwnerOpenidByCode('XCABC12345'));
    }

    /** 轮询查询必须绑定 out_trade_no 参数并返回命中行 */
    public function testFindPaymentStatusByOutTradeNoBindsOrderAndReturnsHit(): void
    {
        $db = new RecordingFakeDatabase(['status' => 'pending', 'voucher_code' => 'XCPOLL0001']);
        $repo = new VoucherRepository($db);

        $row = $repo->findPaymentStatusByOutTradeNoForCheckoutPolling('ORD-POLL-1');

        $this->assertSame(['ORD-POLL-1'], $db->queries[0]['params']);
        $this->assertSame(['status' => 'pending', 'voucher_code' => 'XCPOLL0001'], $row);
    }

    /** 空 phone 不得触发 UPDATE */
    public function testAttachUserPhoneIfEmptyRejectsBlankPhoneWithoutWrite(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new VoucherRepository($db);

        $this->assertSame(0, $repo->attachUserPhoneIfEmpty('XCABC12345', ''));
        $this->assertSame([], $db->updates);
    }
}

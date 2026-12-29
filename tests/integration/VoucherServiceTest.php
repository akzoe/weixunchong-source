<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';

/**
 * VoucherService 集成测试
 *
 * 覆盖场景：
 * - 正常创建（standard/enhanced 两档套餐）
 * - 幂等：同一 transaction_id 重复调用返回同一 voucher_code
 * - 金额校验失败（不在套餐白名单）
 * - source 白名单校验
 * - auto_use/auto_use_species 选项透传
 *
 * 前置：
 * - 本地 MySQL 可访问，tests/.env.php.test 已配置 DB_NAME 以 _test 结尾
 * - 已执行 bash tests/tools/reset-db.sh 创建 schema
 *
 * 未配置时测试会整体 skip。
 */
final class VoucherServiceTest extends IntegrationTestCase
{
    private string $openid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openid = 'oTEST_' . bin2hex(random_bytes(6));
    }

    public function testCreateStandardVoucher(): void
    {
        $txn  = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));

        $result = VoucherService::createVoucher(
            $this->openid,
            138.0,
            $txn,
            'wechat_jsapi',
            $order,
            '127.0.0.1',
            '13800000000'
        );

        self::assertTrue($result['success'], '创建 standard 套餐应成功');
        self::assertNotEmpty($result['voucher_code']);
        self::assertMatchesRegularExpression('/^XC[A-Z0-9]{8}$/', $result['voucher_code']);
        self::assertDoesNotMatchRegularExpression('/[0OIL1]/', substr($result['voucher_code'], 2));
    }

    public function testCreateEnhancedVoucher(): void
    {
        $txn  = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));

        $result = VoucherService::createVoucher(
            $this->openid,
            198.0,
            $txn,
            'wechat_jsapi',
            $order,
            '127.0.0.1',
            '13800000000',
            ['auto_use' => 1, 'species' => 'CAT']
        );

        self::assertTrue($result['success']);
        $row = $this->db->getRow(
            'SELECT auto_use, auto_use_species FROM wx_voucher WHERE voucher_code = ?',
            [$result['voucher_code']]
        );
        self::assertSame(1, (int) $row['auto_use']);
        self::assertSame('CAT', $row['auto_use_species']);
    }

    public function testGeneratedVoucherCodesExcludeAmbiguousCharacters(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $result = VoucherService::createVoucher(
                $this->openid,
                138.0,
                '4200' . date('YmdHis') . bin2hex(random_bytes(8)),
                'wechat_jsapi',
                date('YmdHis') . bin2hex(random_bytes(8)),
                '127.0.0.1'
            );

            self::assertTrue($result['success']);
            self::assertMatchesRegularExpression('/^XC[A-Z0-9]{8}$/', $result['voucher_code']);
            self::assertDoesNotMatchRegularExpression('/[0OIL1]/', substr($result['voucher_code'], 2));
        }
    }

    public function testIdempotencyOnDuplicateTransactionId(): void
    {
        $txn  = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));

        $first  = VoucherService::createVoucher($this->openid, 138.0, $txn, 'wechat_jsapi', $order, '127.0.0.1');
        $second = VoucherService::createVoucher($this->openid, 138.0, $txn, 'wechat_jsapi', $order, '127.0.0.1');

        self::assertTrue($first['success']);
        self::assertTrue($second['success']);
        self::assertSame($first['voucher_code'], $second['voucher_code']);
        self::assertTrue($second['is_reprint'] ?? false);
    }

    public function testIdempotencyOnDuplicateOutTradeNo(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $firstTxn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $secondTxn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));

        $first = VoucherService::createVoucher($this->openid, 138.0, $firstTxn, 'alipay', $order, '127.0.0.1');
        $second = VoucherService::createVoucher($this->openid, 138.0, $secondTxn, 'alipay', $order, '127.0.0.1');

        self::assertTrue($first['success']);
        self::assertTrue($second['success']);
        self::assertSame($first['voucher_code'], $second['voucher_code']);
        self::assertTrue($second['is_reprint'] ?? false);
    }

    /**
     * 并发窗口兜底：findReprint 双键查重未命中后 insert 撞 uk_out_trade_no(1062)，
     * catch 回查须同时支持 out_trade_no（而非仅 wx_transaction_id），返回既有卡券避免误判失败。
     * 反射直调 handleCreateVoucherException 覆盖该分支（单线程下 findReprint 前置拦截使其不可自然触发）。
     */
    public function testDuplicateOutTradeNoFallbackReturnsExistingVoucher(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $firstTxn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $first = VoucherService::createVoucher($this->openid, 138.0, $firstTxn, 'alipay', $order, '127.0.0.1');
        self::assertTrue($first['success']);

        $otherTxn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $dup = new Exception("Duplicate entry '{$order}' for key 'uk_out_trade_no'", 1062);

        $method = wxc_test_accessible(new ReflectionMethod(VoucherService::class, 'handleCreateVoucherException'));
        $method->setAccessible(true);
        $result = $method->invoke(null, $this->db, $dup, $otherTxn, $order, $this->openid);

        self::assertIsArray($result);
        self::assertTrue($result['success'] ?? false, '1062 唯一冲突应回查既有卡券并返回 is_reprint');
        self::assertSame($first['voucher_code'], $result['voucher_code'] ?? '');
        self::assertTrue($result['is_reprint'] ?? false);
    }

    public function testIntentSubjectSnapshotChangeIsClassifiedForRetry(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(VoucherService::class, 'handleCreateVoucherException'));
        $method->setAccessible(true);

        $result = $method->invoke(
            null,
            $this->db,
            new RuntimeException(AccountSubjectWriteGuard::SUBJECT_CHANGED),
            'subject-change-txn',
            'subject-change-order',
            ''
        );

        self::assertNull($result, 'subject 快照漂移必须返回 null 让 createVoucher 从头重试');
    }

    public function testCreateVoucherPersistsDraftId(): void
    {
        $txn  = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '草稿卡券测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $draftId = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $this->openid,
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => '{}',
            'preview_image' => null,
            'status' => 'active',
        ]);

        try {
            $result = VoucherService::createVoucher(
                $this->openid,
                138.0,
                $txn,
                'wechat_jsapi',
                $order,
                '127.0.0.1',
                '13800000000',
                ['draft_id' => $draftId]
            );

            self::assertTrue($result['success']);
            $row = $this->db->getRow(
                'SELECT draft_id FROM wx_voucher WHERE voucher_code = ?',
                [$result['voucher_code']]
            );
            self::assertSame($draftId, (int) $row['draft_id']);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_voucher WHERE wx_transaction_id = ?', [$txn]);
            $this->db->executeTestSql('DELETE FROM wx_drafts WHERE id = ?', [$draftId]);
            $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
        }
    }

    public function testRejectInvalidAmount(): void
    {
        $txn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));

        $result = VoucherService::createVoucher($this->openid, 0, $txn, 'wechat_jsapi', '', '127.0.0.1');
        self::assertFalse($result['success']);

        $result = VoucherService::createVoucher($this->openid, 999.99, $txn, 'wechat_jsapi', '', '127.0.0.1');
        self::assertFalse($result['success']);
    }

    public function testRejectInvalidSource(): void
    {
        $txn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $result = VoucherService::createVoucher($this->openid, 138.0, $txn, 'bitcoin', '', '127.0.0.1');
        self::assertFalse($result['success']);
    }

    /** @return array<string, array{0:string}> */
    public static function validSourceProvider(): array
    {
        return [
            'wechat' => ['wechat'],
            'wechat_pay' => ['wechat_pay'],
            'wechat_jsapi' => ['wechat_jsapi'],
            'wechat_h5' => ['wechat_h5'],
            'wechat_pc' => ['wechat_pc'],
            'wechat_active_query' => ['wechat_active_query'],
            'alipay' => ['alipay'],
            'manual' => ['manual'],
        ];
    }

    /** @dataProvider validSourceProvider */
    public function testCreateVoucherAcceptsAndPersistsEveryValidSource(string $source): void
    {
        $txn = 'SRC_' . $source . '_' . bin2hex(random_bytes(5));
        $order = date('YmdHis') . bin2hex(random_bytes(4));

        $result = VoucherService::createVoucher($this->openid, 138.0, $txn, $source, $order, '127.0.0.1');

        self::assertTrue($result['success'], $source . ' 应通过 source 白名单并完成发券');
        $row = $this->db->getRow('SELECT source FROM wx_voucher WHERE voucher_code = ?', [$result['voucher_code']]);
        self::assertSame($source, (string) $row['source']);
    }

    public function testCreateVoucherTruncatesLongIdentifiersBeforePersistence(): void
    {
        $openid = str_repeat('o', 160);
        $txn = 'TXN_' . str_repeat('t', 80);
        $order = 'ORD_' . str_repeat('n', 80);

        $result = VoucherService::createVoucher($openid, 138.0, $txn, 'manual', $order, '127.0.0.1');

        self::assertTrue($result['success']);
        $row = $this->db->getRow(
            'SELECT user_openid, wx_transaction_id, out_trade_no FROM wx_voucher WHERE voucher_code = ?',
            [$result['voucher_code']]
        );
        self::assertSame(mb_substr($openid, 0, 64), (string) $row['user_openid']);
        self::assertSame(mb_substr($txn, 0, 64), (string) $row['wx_transaction_id']);
        self::assertSame(mb_substr($order, 0, 64), (string) $row['out_trade_no']);
    }

    public function testCreateVoucherWithEmptyOpenidStoresNull(): void
    {
        $txn  = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));

        $result = VoucherService::createVoucher(
            '',
            138.0,
            $txn,
            'wechat_h5',
            $order,
            '127.0.0.1',
            '13800138000'
        );

        self::assertTrue($result['success'], 'H5 匿名付款（空 openid）应成功创建 voucher');
        $row = $this->db->getRow(
            'SELECT user_openid, user_phone, payment_channel FROM wx_voucher WHERE voucher_code = ?',
            [$result['voucher_code']]
        );
        self::assertNull($row['user_openid'], '空 openid 应存为 NULL 而非空字符串');
        self::assertSame('13800138000', $row['user_phone']);
        self::assertSame('wechat', $row['payment_channel']);
    }

    public function testCreateAlipayVoucherSetsPaymentChannel(): void
    {
        $txn  = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));

        $result = VoucherService::createVoucher(
            '',
            138.0,
            $txn,
            'alipay',
            $order,
            '127.0.0.1',
            '13800138000'
        );

        self::assertTrue($result['success']);
        $row = $this->db->getRow(
            'SELECT user_openid, payment_channel FROM wx_voucher WHERE voucher_code = ?',
            [$result['voucher_code']]
        );
        self::assertNull($row['user_openid']);
        self::assertSame('alipay', $row['payment_channel']);
    }

    public function testRejectMissingTransactionId(): void
    {
        $result = VoucherService::createVoucher($this->openid, 138.0, '', 'wechat_jsapi', '', '127.0.0.1');
        self::assertFalse($result['success']);
        self::assertSame('参数缺失', $result['msg']);
    }

    public function testIssueClaimTokenReturnsPlaintextAndStoresHash(): void
    {
        $voucherCode = $this->createBaseVoucher();

        $token = VoucherClaimService::issueClaimToken($voucherCode);

        self::assertNotSame('', $token, 'issueClaimToken 首次调用应返回明文 token');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_\-]{30,40}$/', $token, 'token 应为 base64url 字符');

        $row = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertNotEmpty($row['claim_token_hash']);
        self::assertSame(hash('sha256', $token), $row['claim_token_hash'], '存的应为 sha256(token)');
    }

    public function testIssueClaimTokenIsIdempotent(): void
    {
        $voucherCode = $this->createBaseVoucher();

        $first = VoucherClaimService::issueClaimToken($voucherCode);
        self::assertNotSame('', $first);

        $second = VoucherClaimService::issueClaimToken($voucherCode);
        self::assertSame('', $second, '第二次签发应返回空字符串（已签发不覆盖）');

        $row = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertSame(hash('sha256', $first), $row['claim_token_hash'], 'hash 应保持为首次签发值');
    }

    public function testVerifyClaimTokenAcceptsValidToken(): void
    {
        $voucherCode = $this->createBaseVoucher();
        $token = VoucherClaimService::issueClaimToken($voucherCode);

        self::assertTrue(VoucherClaimService::verifyClaimToken($voucherCode, $token));
    }

    public function testVerifyClaimTokenRejectsInvalidCases(): void
    {
        $voucherCode = $this->createBaseVoucher();
        $token = VoucherClaimService::issueClaimToken($voucherCode);

        self::assertFalse(VoucherClaimService::verifyClaimToken($voucherCode, 'wrong-token'));
        self::assertFalse(VoucherClaimService::verifyClaimToken($voucherCode, ''));
        self::assertFalse(VoucherClaimService::verifyClaimToken('', $token));
        self::assertFalse(VoucherClaimService::verifyClaimToken('NONEXISTENT_CODE', $token));
    }

    public function testVerifyClaimTokenFailsOnUnissuedVoucher(): void
    {
        $voucherCode = $this->createBaseVoucher();

        self::assertFalse(
            VoucherClaimService::verifyClaimToken($voucherCode, 'anything'),
            '未签发 token 的卡券任何输入都应拒绝'
        );
    }

    public function testClaimTokenBindsVoucherAndSubmittedInfoToCurrentOpenid(): void
    {
        $voucherCode = $this->createBaseVoucher();
        $token = VoucherClaimService::issueClaimToken($voucherCode);
        $order = $this->orderNumberForVoucher($voucherCode);
        $claimOpenid = 'oCLAIM_' . bin2hex(random_bytes(6));

        $this->seedActiveUser($claimOpenid);
        $this->insertSubmittedInfo($order, '');

        $result = VoucherClaimService::claim($voucherCode, $token, $claimOpenid);

        self::assertTrue($result['success']);
        self::assertSame(VoucherClaimService::REASON_OK, $result['reason']);
        self::assertSame(1, $result['bound_voucher']);
        self::assertSame(1, $result['bound_submissions']);

        $voucher = $this->db->getRow(
            'SELECT user_openid, phone_bound_openid, phone_bound_at, claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertSame($claimOpenid, $voucher['user_openid']);
        self::assertSame($claimOpenid, $voucher['phone_bound_openid']);
        self::assertNotEmpty($voucher['phone_bound_at']);
        self::assertNull($voucher['claim_token_hash'] ?? null, '绑定成功后 claim_token_hash 应清空');

        $submission = $this->db->getRow(
            'SELECT openid FROM wx_submitted_info WHERE order_number = ?',
            [$order]
        );
        self::assertSame($claimOpenid, $submission['openid']);
    }

    public function testClaimTokenRejectsMismatchedTokenWithoutBindingVoucher(): void
    {
        $voucherCode = $this->createBaseVoucher();

        $result = VoucherClaimService::claim($voucherCode, 'wrong-token', $this->openid);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_TOKEN_MISMATCH, $result['reason']);

        $voucher = $this->db->getRow(
            'SELECT user_openid, phone_bound_openid FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertNull($voucher['user_openid']);
        self::assertNull($voucher['phone_bound_openid']);
    }

    public function testClaimRejectsExpiredVoucher(): void
    {
        $voucherCode = $this->createBaseVoucher();
        $token = VoucherClaimService::issueClaimToken($voucherCode);
        $this->db->update(
            'wx_voucher',
            ['expire_time' => date('Y-m-d H:i:s', time() - 3600)],
            'voucher_code = ?',
            [$voucherCode]
        );

        $result = VoucherClaimService::claim($voucherCode, $token, $this->openid);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_NOT_PENDING, $result['reason']);
    }

    public function testClaimRejectsNonPendingStatus(): void
    {
        $voucherCode = $this->createBaseVoucher();
        $token = VoucherClaimService::issueClaimToken($voucherCode);
        $this->db->update(
            'wx_voucher',
            ['status' => VoucherStatus::USED],
            'voucher_code = ?',
            [$voucherCode]
        );

        $result = VoucherClaimService::claim($voucherCode, $token, $this->openid);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_NOT_PENDING, $result['reason']);
    }

    public function testClaimTokenIsIdempotentForSameOwnerAndRejectedForOtherOwner(): void
    {
        $voucherCode = $this->createBaseVoucher();
        $token = VoucherClaimService::issueClaimToken($voucherCode);
        $ownerOpenid = 'oOWNER_' . bin2hex(random_bytes(6));
        $otherOpenid = 'oOTHER_' . bin2hex(random_bytes(6));
        $this->seedActiveUser($ownerOpenid);
        $this->seedActiveUser($otherOpenid);

        $first = VoucherClaimService::claim($voucherCode, $token, $ownerOpenid);
        self::assertTrue($first['success']);
        self::assertSame(VoucherClaimService::REASON_OK, $first['reason']);

        $sameOwner = VoucherClaimService::claim($voucherCode, $token, $ownerOpenid);
        self::assertTrue($sameOwner['success']);
        self::assertSame(VoucherClaimService::REASON_ALREADY_OWNED, $sameOwner['reason']);

        $otherOwner = VoucherClaimService::claim($voucherCode, $token, $otherOpenid);
        self::assertFalse($otherOwner['success']);
        self::assertSame(VoucherClaimService::REASON_OWNED_BY_OTHER, $otherOwner['reason']);
    }

    private function createBaseVoucher(): string
    {
        $txn   = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $res   = VoucherService::createVoucher(
            '', 138.0, $txn, 'alipay', $order, '127.0.0.1', '13800138000'
        );
        self::assertTrue($res['success']);
        return $res['voucher_code'];
    }

    private function seedActiveUser(string $openid): void
    {
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => '卡券服务测试用户',
            'avatar_url' => '',
            'registration_time' => date('Y-m-d H:i:s'),
            'last_visit_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function orderNumberForVoucher(string $voucherCode): string
    {
        $row = $this->db->getRow(
            'SELECT out_trade_no FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );

        return (string) ($row['out_trade_no'] ?? '');
    }

    private function insertSubmittedInfo(string $orderNumber, string $openid): void
    {
        $this->db->executeTestSql(
            "INSERT INTO wx_submitted_info (order_number, openid, pay_number, pay_species, pay_plan, submit_time)
             VALUES (?, ?, '13800138000', 'cat', 138.00, NOW())",
            [$orderNumber, $openid]
        );
    }
}

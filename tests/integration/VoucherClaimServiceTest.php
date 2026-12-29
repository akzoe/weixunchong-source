<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';

/**
 * VoucherClaimService 服务层契约（Flow B：H5 / 支付宝匿名支付 → claim_token 绑定 OpenID）。
 *
 * 既有 VoucherClaimControllerTest 覆盖控制器 HTTP 层（GET 确认页 / POST 绑定 / 过期 / 错 token）；
 * 但服务层 VoucherClaimService::claim() 的若干安全分支此前无直接守护，本测试钉死：
 *   - 防盗用：他人已绑定的卡券，攻击者即便持原 token 也不得夺取（owned_by_other）
 *   - 幂等：同一 openid 重复领取应幂等成功（already_owned）
 *   - token 校验：错 token 不绑定（token_mismatch），且 user_openid 保持 NULL
 *   - 签发/校验往返：issueClaimToken ↔ verifyClaimToken（含错/空 token 拒绝）
 *   - 输入与存在性：空参拒绝（invalid_params）、未知券拒绝（voucher_not_found）
 *
 * claim_token 是匿名卡券的 bearer 凭证，上述分支是「卡券归属不可被夺取」的安全边界。
 */
final class VoucherClaimServiceTest extends IntegrationTestCase
{
    /** @var string[] */
    private array $voucherCodes = [];
    /** @var string[] */
    private array $userOpenids = [];

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->voucherCodes !== []) {
            $placeholders = rtrim(str_repeat('?,', count($this->voucherCodes)), ',');
            $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code IN ({$placeholders})", $this->voucherCodes);
        }
        if (isset($this->db) && $this->userOpenids !== []) {
            $placeholders = rtrim(str_repeat('?,', count($this->userOpenids)), ',');
            $this->db->executeTestSql("DELETE FROM wx_users WHERE openid IN ({$placeholders})", $this->userOpenids);
        }
        parent::tearDown();
    }

    public function testClaimRejectsEmptyParams(): void
    {
        $cases = [['', '', ''], ['XC1', '', 'oReq'], ['XC1', 'tok', ''], ['', 'tok', 'oReq']];
        foreach ($cases as [$code, $token, $openid]) {
            $r = VoucherClaimService::claim($code, $token, $openid);
            self::assertFalse($r['success']);
            self::assertSame(VoucherClaimService::REASON_INVALID_PARAMS, $r['reason']);
            self::assertSame(0, $r['bound_voucher']);
        }
    }

    public function testClaimRejectsUnknownVoucher(): void
    {
        $code = 'XCNON' . strtoupper(bin2hex(random_bytes(3)));
        $r = VoucherClaimService::claim($code, 'any-token', 'oReq_' . bin2hex(random_bytes(4)));
        self::assertFalse($r['success']);
        self::assertSame(VoucherClaimService::REASON_VOUCHER_NOT_FOUND, $r['reason']);
    }

    public function testIssueAndVerifyClaimTokenRoundTrip(): void
    {
        [$code, $token] = $this->seedAnonymousVoucher();

        self::assertTrue(VoucherClaimService::verifyClaimToken($code, $token), '正确 token 应校验通过');
        self::assertFalse(VoucherClaimService::verifyClaimToken($code, $token . 'x'), '错 token 应被拒');
        self::assertFalse(VoucherClaimService::verifyClaimToken($code, ''), '空 token 应被拒');
        self::assertFalse(VoucherClaimService::verifyClaimToken('', $token), '空 code 应被拒');
    }

    public function testClaimBindsAnonymousVoucherToOpenid(): void
    {
        [$code, $token] = $this->seedAnonymousVoucher();
        $openid = 'oBind_' . bin2hex(random_bytes(5));

        $r = $this->claimAs($code, $token, $openid);

        self::assertTrue($r['success'], 'reason=' . $r['reason']);
        self::assertSame(VoucherClaimService::REASON_OK, $r['reason']);
        self::assertSame(1, $r['bound_voucher']);

        $row = $this->db->getRow(
            'SELECT user_openid, claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$code]
        );
        self::assertSame($openid, (string) ($row['user_openid'] ?? ''));
        self::assertNull($row['claim_token_hash'] ?? null, '绑定成功后 claim_token_hash 应清空（防止再次领取）');
    }

    public function testClaimRejectsAuthenticatedSubjectMissingFromUserTable(): void
    {
        [$code, $token] = $this->seedAnonymousVoucher();
        $openid = 'oMissing_' . bin2hex(random_bytes(5));

        $result = VoucherClaimService::claim($code, $token, $openid);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_DB_ERROR, $result['reason']);
        $row = $this->db->getRow(
            'SELECT user_openid, claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$code]
        );
        self::assertTrue(($row['user_openid'] ?? null) === null || (string) $row['user_openid'] === '');
        self::assertSame(hash('sha256', $token), (string) ($row['claim_token_hash'] ?? ''));
    }

    public function testClaimRejectsWrongTokenAndLeavesVoucherUnbound(): void
    {
        [$code] = $this->seedAnonymousVoucher();

        $r = VoucherClaimService::claim($code, 'definitely-wrong-token', 'oReq_' . bin2hex(random_bytes(4)));

        self::assertFalse($r['success']);
        self::assertSame(VoucherClaimService::REASON_TOKEN_MISMATCH, $r['reason']);
        $row = $this->db->getRow('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertNull($row['user_openid'] ?? null, '错 token 不得绑定卡券');
    }

    public function testClaimIsIdempotentForSameOpenid(): void
    {
        [$code, $token] = $this->seedAnonymousVoucher();
        $openid = 'oSame_' . bin2hex(random_bytes(5));

        $first = $this->claimAs($code, $token, $openid);
        self::assertTrue($first['success']);
        self::assertSame(VoucherClaimService::REASON_OK, $first['reason']);

        // 同人重复扫码（链接被收藏 / 二次点击）——绑定后 claim_token_hash 已清空，应幂等成功。
        $second = $this->claimAs($code, $token, $openid);
        self::assertTrue($second['success'], '同人重复领取应幂等成功');
        self::assertSame(VoucherClaimService::REASON_ALREADY_OWNED, $second['reason']);

        $row = $this->db->getRow('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertSame($openid, (string) ($row['user_openid'] ?? ''));
    }

    /**
     * 同人幂等必须先于状态门：已绑定并核销(used)的券，owner 再点收藏的领取链接
     * 应幂等成功并带出 order_number（controller 跳订单页），而非 403「卡券已失效」死路。
     */
    public function testClaimIsIdempotentForSameOpenidEvenAfterVoucherUsed(): void
    {
        [$code, $token] = $this->seedAnonymousVoucher();
        $openid = 'oUsed_' . bin2hex(random_bytes(5));

        self::assertTrue($this->claimAs($code, $token, $openid)['success'], '首次领取应成功');

        $this->db->update('wx_voucher', ['status' => VoucherStatus::USED], 'voucher_code = ?', [$code]);

        $r = $this->claimAs($code, $token, $openid);
        self::assertTrue($r['success'], '同人已核销券重复领取应幂等成功，实际 reason=' . $r['reason']);
        self::assertSame(VoucherClaimService::REASON_ALREADY_OWNED, $r['reason']);
        self::assertNotSame('', $r['order_number'], '幂等分支须带出 order_number 供跳转订单页');
    }

    public function testClaimCannotStealVoucherOwnedByOther(): void
    {
        [$code, $token] = $this->seedAnonymousVoucher();
        $owner = 'oOwner_' . bin2hex(random_bytes(5));
        $attacker = 'oAtk_' . bin2hex(random_bytes(5));

        self::assertTrue($this->claimAs($code, $token, $owner)['success'], 'owner 首次领取应成功');

        // 攻击者即便持有原始 token，也不得夺取已绑定到他人的卡券。
        $r = $this->claimAs($code, $token, $attacker);
        self::assertFalse($r['success'], '不得夺取他人已绑定的卡券');
        self::assertSame(VoucherClaimService::REASON_OWNED_BY_OTHER, $r['reason']);
        self::assertSame(0, $r['bound_voucher']);

        $row = $this->db->getRow('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertSame($owner, (string) ($row['user_openid'] ?? ''), '卡券所有权必须保持在原 owner，不被攻击者夺走');
    }

    /**
     * 造一张匿名（user_openid IS NULL）待领取卡券并签发 claim_token。
     *
     * @return array{0:string,1:string} [voucherCode, plaintextToken]
     */
    private function seedAnonymousVoucher(): array
    {
        $transactionId = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $result = VoucherService::createVoucher('', 138.0, $transactionId, 'alipay', $orderNumber, '127.0.0.1', '13900002222');
        self::assertTrue($result['success'], 'createVoucher 匿名建券应成功');

        $voucherCode = (string) $result['voucher_code'];
        $this->voucherCodes[] = $voucherCode;

        $token = VoucherClaimService::issueClaimToken($voucherCode);
        self::assertNotSame('', $token, 'issueClaimToken 应返回明文 token');

        return [$voucherCode, $token];
    }

    /** @return array<string,mixed> */
    private function claimAs(string $voucherCode, string $token, string $openid): array
    {
        if (!in_array($openid, $this->userOpenids, true)) {
            $this->db->insert('wx_users', [
                'openid' => $openid,
                'username' => '卡券领取测试用户',
                'avatar_url' => '',
                'registration_time' => date('Y-m-d H:i:s'),
                'last_visit_time' => date('Y-m-d H:i:s'),
            ]);
            $this->userOpenids[] = $openid;
        }

        return VoucherClaimService::claim($voucherCode, $token, $openid);
    }
}

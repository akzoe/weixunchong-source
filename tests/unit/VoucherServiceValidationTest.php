<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * VoucherService 参数验证单元测试
 *
 * 测试范围：参数验证、边界条件、业务规则校验
 * 注：涉及数据库操作的完整流程测试归集成测试
 */
final class VoucherServiceValidationTest extends TestCase
{
    // ── getByCode 参数验证 ────────────────────────────────────────

    public function testGetByCodeReturnsNullWhenCodeIsEmpty(): void
    {
        $result = VoucherService::getByCode('', 'test_openid', null);
        $this->assertNull($result);
    }

    public function testGetByCodeReturnsNullWhenBothOpenidAndPhoneAreNull(): void
    {
        // 注：此测试验证参数验证逻辑，不触发数据库查询
        // 实际查询行为由集成测试覆盖
        $result = VoucherService::getByCode('TEST123', null, null);
        $this->assertNull($result);
    }

    public function testGetByCodeReturnsNullWhenBothOpenidAndPhoneAreEmpty(): void
    {
        $result = VoucherService::getByCode('TEST123', '', '');
        $this->assertNull($result);
    }

    // ── createVoucher 金额验证 ────────────────────────────────────

    public function testCreateVoucherRejectsZeroAmount(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            0,
            'txn_123',
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('金额无效', $result['msg']);
        $this->assertSame('', $result['voucher_code']);
    }

    public function testCreateVoucherRejectsNegativeAmount(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            -100,
            'txn_123',
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('金额无效', $result['msg']);
    }

    public function testCreateVoucherRejectsExcessiveAmount(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            1000000.00,
            'txn_123',
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('金额无效', $result['msg']);
    }

    public function testCreateVoucherRejectsNanAmount(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            NAN,
            'txn_123',
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('金额无效', $result['msg']);
    }

    public function testCreateVoucherRejectsInfiniteAmount(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            INF,
            'txn_123',
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('金额无效', $result['msg']);
    }

    // ── createVoucher 参数验证 ────────────────────────────────────

    public function testCreateVoucherRejectsMissingTransactionId(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            128.00,
            '',
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('参数缺失', $result['msg']);
    }

    public function testCreateVoucherRejectsNullTransactionId(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            128.00,
            null,
            'wechat',
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('参数缺失', $result['msg']);
    }

    // ── createVoucher source 验证 ─────────────────────────────────

    /** @return array<string, array{0:string}> */
    public static function invalidSourceProvider(): array
    {
        return [
            'empty string'     => [''],
            'invalid source'   => ['invalid_source'],
            'sql injection'    => ["wechat' OR '1'='1"],
            'xss attempt'      => ['<script>alert(1)</script>'],
            'unknown channel'  => ['stripe'],
            'typo'             => ['wechatt'],
        ];
    }

    /** @dataProvider invalidSourceProvider */
    public function testCreateVoucherRejectsInvalidSource(string $invalidSource): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            128.00,
            'txn_123',
            $invalidSource,
            'order_123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('参数错误', $result['msg']);
    }


    public function testClaimTokenSqlLivesBehindRepositories(): void
    {
        $voucherService = (string) file_get_contents(APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php');
        $claimService = (string) file_get_contents(APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php');
        $voucherRepository = (string) file_get_contents(APP_ROOT . '/core/modules/VoucherRecords/VoucherRepository.php');
        $paymentReturn = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/PaymentReturn.php');
        $buyController = (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php');
        $claimController = (string) file_get_contents(APP_ROOT . '/controllers/VoucherClaimController.php');

        self::assertStringNotContainsString('SELECT claim_token_hash FROM wx_voucher', $voucherService);
        self::assertStringContainsString('$db = Database::getInstance()', $claimService);
        self::assertStringContainsString('new AccountSubjectWriteGuard($db)', $claimService);
        self::assertDoesNotMatchRegularExpression('/->(?:getRowStrict|getAllStrict|getRow|getAll|insert|update|delete|query)\s*\(/', $claimService);
        self::assertStringContainsString('public static function issueClaimToken', $claimService);
        self::assertStringContainsString('public static function verifyClaimToken', $claimService);
        self::assertStringContainsString('findClaimTokenHashByCode', $voucherRepository);
        self::assertStringContainsString('issueClaimTokenHashIfEmpty', $voucherRepository);
        self::assertStringContainsString('VoucherClaimService::issueClaimToken', $paymentReturn);
        self::assertStringNotContainsString('VoucherClaimService::issueClaimToken', $buyController);
        self::assertStringContainsString('VoucherClaimService::verifyClaimToken', $claimController);
    }

    // ── 返回值结构验证 ────────────────────────────────────────────

    public function testCreateVoucherReturnsExpectedStructureOnFailure(): void
    {
        $result = VoucherService::createVoucher(
            'test_openid',
            0,
            'txn_123',
            'wechat',
            'order_123'
        );

        $this->assertIsArray($result);
        $this->assertArrayHasKey('success', $result);
        $this->assertArrayHasKey('voucher_code', $result);
        $this->assertArrayHasKey('msg', $result);
        $this->assertIsBool($result['success']);
        $this->assertIsString($result['voucher_code']);
        $this->assertIsString($result['msg']);
    }
}

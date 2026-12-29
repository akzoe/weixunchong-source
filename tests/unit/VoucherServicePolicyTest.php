<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * VoucherService caller-facing policy tests.
 *
 * 覆盖：
 * - validateCodeFormat
 * - generateOrderNumber / generateRefundNumber 格式
 * - caller-visible plan configuration
 * - assertPending 状态机
 *
 * Code generation and payment-to-plan matching are exercised through
 * VoucherService::createVoucher in the integration suite.
 */
final class VoucherServicePolicyTest extends TestCase
{
    // ── validateCodeFormat ────────────────────────────────────────

    public function testValidateCodeFormatAccepts(): void
    {
        $this->assertTrue(VoucherService::validateCodeFormat('XCABCDE234'));
    }

    public function testValidateCodeFormatRejects(): void
    {
        $this->assertFalse(VoucherService::validateCodeFormat(''));
        $this->assertFalse(VoucherService::validateCodeFormat('XC1234'));      // 过短
        $this->assertFalse(VoucherService::validateCodeFormat('XCabcde234'));  // 小写
        $this->assertFalse(VoucherService::validateCodeFormat('ABABCDE234'));  // 前缀错
        $this->assertFalse(VoucherService::validateCodeFormat('XCABCDE2345')); // 过长
    }

    // ── generateOrderNumber ───────────────────────────────────────

    public function testGenerateOrderNumberFormat(): void
    {
        $orderNo = VoucherService::generateOrderNumber();
        // 14位时间戳 + 16位hex（8字节随机，2026-06 防枚举加宽）
        $this->assertMatchesRegularExpression('/^\d{14}[0-9a-f]{16}$/', $orderNo);
        $this->assertTrue(InputFilter::validateOrderNumber($orderNo));
    }

    public function testGenerateRefundNumberPrefixRF(): void
    {
        $refundNo = VoucherService::generateRefundNumber();
        $this->assertStringStartsWith('RF', $refundNo);
        $this->assertMatchesRegularExpression('/^RF\d{14}[0-9a-f]{16}$/', $refundNo);
        $this->assertTrue(InputFilter::validateOrderNumber($refundNo));
    }

    public function testGenerateOrderNumberUniqueness(): void
    {
        $set = [];
        for ($i = 0; $i < 50; $i++) {
            $set[VoucherService::generateOrderNumber()] = true;
        }
        $this->assertCount(50, $set);
    }

    // ── getPlanConfig ─────────────────────────────────────────────

    public function testGetPlanConfigReturnsStandardPlan(): void
    {
        $plan = VoucherService::getPlanConfig('standard');
        $this->assertIsArray($plan);
        $this->assertSame(138, $plan['price']);
        $this->assertSame(3, $plan['days']);
    }

    public function testGetPlanConfigNullReturnsAll(): void
    {
        $plans = VoucherService::getPlanConfig();
        $this->assertArrayHasKey('standard', $plans);
        $this->assertArrayHasKey('enhanced', $plans);
    }

    public function testGetPlanConfigUnknownReturnsNull(): void
    {
        $this->assertNull(VoucherService::getPlanConfig('no_such_plan'));
    }

    // ── assertPending ─────────────────────────────────────────────

    public function testAssertPendingAcceptsPending(): void
    {
        $this->expectNotToPerformAssertions();
        $voucher = ['status' => 'pending', 'expire_time' => date('Y-m-d H:i:s', time() + 3600)];
        VoucherService::assertPending($voucher);
    }

    /** @dataProvider invalidStatusProvider */
    public function testAssertPendingRejectsNonPendingStatus(string $status, string $expectedMessage): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($expectedMessage, '/') . '/');
        VoucherService::assertPending(['status' => $status]);
    }

    public static function invalidStatusProvider(): array
    {
        return [
            'used'      => ['used',      '已被使用'],
            'refunded'  => ['refunded',  '已退款'],
            'refunding' => ['refunding', '退款中'],
            'expired'   => ['expired',   '已过期'],
            'unknown'   => ['weird',     '状态异常'],
        ];
    }

    public function testAssertPendingRejectsExpired(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/过期/');
        VoucherService::assertPending([
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() - 3600), // 1小时前过期
        ]);
    }

    public function testAssertPendingCustomAction(): void
    {
        try {
            VoucherService::assertPending(['status' => 'used'], '退款');
            $this->fail('Expected exception');
        } catch (Exception $e) {
            $this->assertStringContainsString('无法退款', $e->getMessage());
        }
    }

    // ── F-001 过期边界容限（B3，2026-05-08）─────────────────────────

    public function testAssertPendingAllowsRecentlyExpiredWithinGrace(): void
    {
        $this->expectNotToPerformAssertions();
        VoucherService::assertPending([
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() - 2),
        ]);
    }

    public function testAssertPendingRejectsExpiredBeyondGrace(): void
    {
        // 过期 10 秒：超出 5 秒容限，应抛异常
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/过期/');
        VoucherService::assertPending([
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() - 10),
        ]);
    }
}

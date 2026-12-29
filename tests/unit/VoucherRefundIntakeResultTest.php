<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class VoucherRefundIntakeResultTest extends TestCase
{
    public function testCallerCanDistinguishConflictInvalidStateAndUnavailable(): void
    {
        $conflict = VoucherRefundIntakeResult::conflict('已有退款申请');
        $invalid = VoucherRefundIntakeResult::invalidState('卡券状态已变更');
        $unavailable = VoucherRefundIntakeResult::unavailable();

        self::assertSame(VoucherRefundIntakeResult::CONFLICT, $conflict->outcome());
        self::assertSame('已有退款申请', $conflict->publicMessage());
        self::assertSame(VoucherRefundIntakeResult::INVALID_STATE, $invalid->outcome());
        self::assertSame('卡券状态已变更', $invalid->publicMessage());
        self::assertSame(VoucherRefundIntakeResult::UNAVAILABLE, $unavailable->outcome());
        self::assertSame('操作失败，请稍后重试', $unavailable->publicMessage());
        self::assertFalse($conflict->isAccepted());
    }

    public function testAcceptedResultHasNoFailureMessage(): void
    {
        $result = VoucherRefundIntakeResult::accepted();

        self::assertTrue($result->isAccepted());
        self::assertSame(VoucherRefundIntakeResult::ACCEPTED, $result->outcome());
        self::assertNull($result->publicMessage());
    }
}

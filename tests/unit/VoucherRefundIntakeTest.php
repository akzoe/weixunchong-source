<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/VoucherRefundIntake/VoucherRefundIntake.php';

final class VoucherRefundIntakeTest extends TestCase
{
    public function testConflictOutcomeStillRollsBackOpenTransaction(): void
    {
        // 卡券查无此行 → conflict 分支；事务已开启就必须 rollback 收尾
        $db = new RecordingFakeDatabase(null);
        $intake = new VoucherRefundIntake($db);

        $result = $intake->submitFullRefund('XCMISSING1', '', '13800138000', 'test reason');

        self::assertSame(VoucherRefundIntakeResult::CONFLICT, $result->outcome());
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertFalse($db->inTransaction());
    }

    public function testInvalidStateOutcomeAlsoRollsBack(): void
    {
        // 卡券存在但非 pending（used）→ assertPending 抛异常 → invalidState + rollback
        $db = new RecordingFakeDatabase(function (string $sql, array $params) {
            if (strpos($sql, 'wx_voucher') !== false) {
                return ['id' => 7, 'status' => 'used', 'user_phone' => '138', 'price' => '9.90'];
            }
            return null;
        });
        $intake = new VoucherRefundIntake($db);

        $result = $intake->submitFullRefund('XCUSED0001', '', '13800138000', 'test reason');

        self::assertSame(VoucherRefundIntakeResult::INVALID_STATE, $result->outcome());
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertFalse($db->inTransaction());
    }

    public function testPartialRefundRejectedAfterInputChecksWithoutTransaction(): void
    {
        $db = new RecordingFakeDatabase(null);
        $intake = new VoucherRefundIntake($db);

        $result = $intake->submitFullRefund('', '', '13800138000', 'test reason', 'partial');

        self::assertSame(VoucherRefundIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertSame('缺少凭证码', $result->publicMessage());
        self::assertSame([], $db->calls);
    }

    public function testPartialRefundWithValidInputIsRejectedWithoutTransaction(): void
    {
        $db = new RecordingFakeDatabase(null);
        $intake = new VoucherRefundIntake($db);

        $result = $intake->submitFullRefund('XC12345678', '', '13800138000', 'test reason', 'partial');

        self::assertSame(VoucherRefundIntakeResult::INVALID_INPUT, $result->outcome());
        self::assertStringContainsString('仅支持全额退款', (string) $result->publicMessage());
        self::assertSame([], $db->calls);
    }
}

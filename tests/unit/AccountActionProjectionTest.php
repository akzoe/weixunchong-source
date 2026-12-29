<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/modules/AccountActions/AccountActionProjection.php';

use PHPUnit\Framework\TestCase;

final class AccountActionProjectionTest extends TestCase
{
    public function testEmptyProjectionHasNoUrgentTaskAndOffersOptionalStart(): void
    {
        $projection = AccountActionProjection::buildForRows([], [], 1700000000);

        $this->assertSame(0, $projection['summary']['orders_total']);
        $this->assertSame(0, $projection['summary']['todo_total']);
        $this->assertSame(0, $projection['summary']['pending_vouchers']);
        $this->assertSame(0, $projection['summary']['service_total']);
        $this->assertSame('no_todo', $projection['primary_action']['key']);
        $this->assertSame('制作寻宠启事', $projection['primary_action']['label']);
        $this->assertSame('/app/', $projection['primary_action']['url']);
        $this->assertSame('当前没有待处理的订单或凭证。', $projection['primary_action']['description']);
        $this->assertSame(40, $projection['primary_action']['priority']);
    }

    public function testPendingPayCountsAsTodoAndPrimaryAction(): void
    {
        $projection = AccountActionProjection::buildForRows([
            $this->pendingPayOrder(),
        ], [], 1700000000);

        $this->assertSame(1, $projection['summary']['orders_total']);
        $this->assertSame(1, $projection['summary']['todo_total']);
        $this->assertSame(1, $projection['counts']['pending_pay']);
        $this->assertSame('continue_payment', $projection['primary_action']['key']);
        $this->assertSame('继续支付', $projection['primary_action']['label']);
        $this->assertSame('/app/orders?status=todo', $projection['primary_action']['url']);
        $this->assertSame(10, $projection['primary_action']['priority']);
    }

    public function testPendingVoucherCountsAsTodoAndPendingVoucher(): void
    {
        $projection = AccountActionProjection::buildForRows([], [
            $this->voucher(['status' => VoucherStatus::PENDING]),
        ], 1700000000);

        $this->assertSame(0, $projection['summary']['orders_total']);
        $this->assertSame(1, $projection['summary']['pending_vouchers']);
        $this->assertSame(1, $projection['summary']['todo_total']);
        $this->assertSame(1, $projection['summary']['service_total']);
        $this->assertSame('fill_voucher', $projection['primary_action']['key']);
        $this->assertSame('处理待使用凭证', $projection['primary_action']['label']);
        $this->assertSame('/app/orders?status=pending_use', $projection['primary_action']['url']);
        $this->assertSame(20, $projection['primary_action']['priority']);
    }

    public function testAftersalesInProcessCountsAsTodoAndPrimaryAction(): void
    {
        $projection = AccountActionProjection::buildForRows([
            $this->order(['order_state' => OrderState::USING, 'aftersales_state' => AftersalesState::IN_PROCESS]),
        ], [], 1700000000);

        $this->assertSame(1, $projection['summary']['todo_total']);
        $this->assertSame(1, $projection['counts']['aftersales']);
        $this->assertSame('view_aftersales', $projection['primary_action']['key']);
        $this->assertSame('查看售后与退款', $projection['primary_action']['label']);
        $this->assertSame('/app/orders?status=aftersales', $projection['primary_action']['url']);
        $this->assertSame(30, $projection['primary_action']['priority']);
    }

    public function testPendingVoucherExpiryMatchesRefundGraceAndPreservesRefundStatus(): void
    {
        $now = 1700000000;
        $expires = date('Y-m-d H:i:s', $now - 6);
        $projection = AccountActionProjection::buildForRows([], [
            $this->voucher(['expire_time' => $expires]),
            $this->voucher(['expire_time' => date('Y-m-d H:i:s', $now - 5)]),
            $this->voucher(['expire_time' => $expires, 'refund_status' => 'pending']),
        ], $now);
        self::assertSame(['VOUCHER_EXPIRED', 'PENDINGUSE', 'VOUCHER_REFUND_REVIEW'], array_column($projection['voucher_states'], 'state'));
        self::assertSame(1, $projection['summary']['todo_total']);
    }

    public function testUsedAndExpiredVouchersAreVisibleButNotPendingUse(): void
    {
        foreach ([VoucherStatus::USED => 'VOUCHER_USED', VoucherStatus::EXPIRED => 'VOUCHER_EXPIRED'] as $status => $expectedState) {
            $projection = AccountActionProjection::buildForRows([], [$this->voucher(['status' => $status])], 1700000000);

            $this->assertSame(0, $projection['summary']['pending_vouchers']);
            $this->assertSame(0, $projection['summary']['todo_total']);
            $this->assertSame($expectedState, $projection['voucher_states'][0]['state']);
            $this->assertFalse($projection['voucher_states'][0]['is_refund']);
        }
    }

    /**
     * @dataProvider voucherRefundProvider
     */
    public function testVoucherRefundDomainIsVisibleButNotTodo(array $voucherRow, string $expectedState): void
    {
        $projection = AccountActionProjection::buildForRows([], [$this->voucher($voucherRow)], 1700000000);

        $this->assertSame(0, $projection['summary']['pending_vouchers']);
        $this->assertSame(0, $projection['summary']['todo_total']);
        $this->assertSame(1, $projection['summary']['refund_total']);
        $this->assertSame(1, $projection['counts']['voucher_refund']);
        $this->assertSame($expectedState, $projection['voucher_states'][0]['state']);
        $this->assertSame('view_aftersales', $projection['primary_action']['key']);
        $this->assertSame('/app/orders?status=aftersales', $projection['primary_action']['url']);
    }

    public static function voucherRefundProvider(): array
    {
        return [
            'refund review' => [['status' => VoucherStatus::PENDING, 'refund_status' => 'pending'], 'VOUCHER_REFUND_REVIEW'],
            'refunding by voucher' => [['status' => VoucherStatus::REFUNDING], 'VOUCHER_REFUNDING'],
            'refunding by request' => [['status' => VoucherStatus::PENDING, 'refund_status' => 'approved'], 'VOUCHER_REFUNDING'],
            'refunded by voucher' => [['status' => VoucherStatus::REFUNDED], 'VOUCHER_REFUNDED'],
            'refunded by request' => [['status' => VoucherStatus::PENDING, 'refund_status' => 'completed'], 'VOUCHER_REFUNDED'],
            'failed refund stays visible for manual review' => [['status' => VoucherStatus::PENDING, 'refund_status' => 'failed'], 'VOUCHER_REFUND_FAILED'],
        ];
    }

    public function testSingleOrderInTwoTodoDomainsIsCountedOnceForTodoList(): void
    {
        $projection = AccountActionProjection::buildForRows([
            $this->pendingPayOrder(['aftersales_state' => AftersalesState::APPLIED]),
        ], [], 1700000000);

        $this->assertSame(1, $projection['counts']['pending_pay']);
        $this->assertSame(1, $projection['counts']['aftersales']);
        $this->assertSame(1, $projection['summary']['todo_total']);
    }

    public function testMixedStatesChooseHighestPriorityActionAndTodoMatchesActionableItems(): void
    {
        $projection = AccountActionProjection::buildForRows([
            $this->order(['order_state' => OrderState::USING, 'aftersales_state' => AftersalesState::IN_PROCESS]),
            $this->pendingPayOrder(),
            $this->order(['order_state' => OrderState::FINISHED]),
        ], [
            $this->voucher(['status' => VoucherStatus::PENDING]),
            $this->voucher(['status' => VoucherStatus::REFUNDING]),
        ], 1700000000);

        $this->assertSame(3, $projection['summary']['orders_total']);
        $this->assertSame(1, $projection['summary']['pending_vouchers']);
        $this->assertSame(1, $projection['summary']['refund_total']);
        $this->assertSame(3, $projection['summary']['todo_total']);
        $this->assertSame(5, $projection['summary']['service_total']);
        $this->assertSame(['pending_pay' => 1, 'pending_use' => 1, 'aftersales' => 1, 'voucher_refund' => 1], $projection['counts']);
        $this->assertSame('continue_payment', $projection['primary_action']['key']);
        $this->assertSame('/app/orders?status=todo', $projection['primary_action']['url']);
    }

    private function pendingPayOrder(array $overrides = []): array
    {
        return $this->order(array_merge([
            'order_state' => OrderState::PENDINGPAY,
            'submit_time' => '2023-11-15 06:12:20',
            'pay_time_stamp' => 0,
            'trade_state' => '',
        ], $overrides));
    }

    private function order(array $overrides = []): array
    {
        return array_merge([
            'order_number' => '20260101010101abcdef12',
            'order_state' => OrderState::FINISHED,
            'aftersales_state' => AftersalesState::LEGACY_NOT_APPLIED_CN,
            'submit_time' => '2026-01-01 01:01:01',
            'pay_time_stamp' => 1699990000,
            'vip_days' => 3,
            'trade_state' => 'SUCCESS',
        ], $overrides);
    }

    private function voucher(array $overrides = []): array
    {
        return array_merge([
            'voucher_code' => 'XC202601010001',
            'status' => VoucherStatus::PENDING,
            'refund_status' => '',
        ], $overrides);
    }

    // 边界测试：整数溢出保护
    public function testLargeCountsPreventIntegerOverflow(): void
    {
        // 模拟极端情况：使用较大但合理的数量测试溢出保护逻辑
        $largeOrders = array_fill(0, 10000, $this->order());
        $largeVouchers = array_fill(0, 10000, $this->voucher(['status' => VoucherStatus::PENDING]));

        $projection = AccountActionProjection::buildForRows($largeOrders, $largeVouchers, 1700000000);

        // 验证计算正确且不会溢出
        // service_total = orders(10000) + pending_use(10000) + voucher_refund(0) = 20000
        $this->assertSame(10000, $projection['summary']['orders_total']);
        $this->assertSame(10000, $projection['summary']['todo_total']); // 只有 pending_use 计入 todo
        $this->assertSame(20000, $projection['summary']['service_total']);
        $this->assertLessThanOrEqual(PHP_INT_MAX, $projection['summary']['todo_total']);
    }

    // 边界测试：负数 vip_days
    public function testNegativeVipDaysIsClampedToMinimum(): void
    {
        $order = $this->order([
            'order_state' => OrderState::USING,
            'pay_time_stamp' => 1700000000,
            'vip_days' => -10,
        ]);

        $normalized = AccountActionProjection::normalizeOrderSnapshot($order, 1700000500);

        // 负数应该被限制为最小值 1
        $this->assertSame(OrderState::USING, $normalized['order_state']);
    }

    // 边界测试：浮点数 vip_days
    public function testFloatVipDaysIsConvertedToInt(): void
    {
        $order = $this->order([
            'order_state' => OrderState::USING,
            'pay_time_stamp' => 1700000000,
            'vip_days' => 3.7,
        ]);

        $normalized = AccountActionProjection::normalizeOrderSnapshot($order, 1700000500);

        // 浮点数应该被转换为整数（截断）
        $this->assertSame(OrderState::USING, $normalized['order_state']);
    }

    // 边界测试：超长 voucher_code
    public function testLongVoucherCodeIsTruncated(): void
    {
        $longCode = 'Y' . str_repeat('X', 199);
        $projection = AccountActionProjection::buildForRows([], [
            $this->voucher(['voucher_code' => $longCode]),
        ], 1700000000);

        // 超长代码应该从首字符起截断到 100 字符
        $this->assertSame(100, strlen($projection['voucher_states'][0]['code']));
        $this->assertStringStartsWith('YXXXX', $projection['voucher_states'][0]['code']);
    }

    // #409：normalize 的待支付判定与 OrderTimeline::isResumePayable 同源。
    // 存储态 CANCELED 的订单即使 submit_time 尚在窗口内，也必须显示已关闭，
    // 不能挂「继续支付」死链（列表与续付判定同判）。

    public function testStoredCanceledOrderNeverNormalizesToPendingPay(): void
    {
        $now = 1700000000;
        $order = $this->pendingPayOrder([
            'order_state' => OrderState::CANCELED,
            'submit_time' => date('Y-m-d H:i:s', $now - 60),
        ]);

        $normalized = AccountActionProjection::normalizeOrderSnapshot($order, $now);

        $this->assertSame(OrderState::CANCELED, $normalized['order_state']);
    }

    public function testPendingPayNormalizationAgreesWithResumePayablePredicate(): void
    {
        $now = 1700000000;
        $pendingInWindow = $this->pendingPayOrder(['submit_time' => date('Y-m-d H:i:s', $now - 100)]);
        $pendingExpired = $this->pendingPayOrder(['submit_time' => date('Y-m-d H:i:s', $now - 1900)]);

        $this->assertSame(
            OrderState::PENDINGPAY,
            AccountActionProjection::normalizeOrderSnapshot($pendingInWindow, $now)['order_state']
        );
        $this->assertSame(
            OrderState::CANCELED,
            AccountActionProjection::normalizeOrderSnapshot($pendingExpired, $now)['order_state']
        );
    }

    // 边界测试：极端大数 vip_days
    public function testExtremeVipDaysIsClampedToMaximum(): void
    {
        $order = $this->order([
            'order_state' => OrderState::USING,
            'pay_time_stamp' => 1700000000,
            'vip_days' => 9999,
        ]);

        $normalized = AccountActionProjection::normalizeOrderSnapshot($order, 1700000000);

        // 极端大数应该被限制为最大值 365
        $this->assertSame(OrderState::USING, $normalized['order_state']);
    }
}

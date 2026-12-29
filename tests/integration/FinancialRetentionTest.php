<?php
declare(strict_types=1);
require_once __DIR__ . '/IntegrationTestCase.php';

/** Actual MySQL deletes must preserve unresolved payments and refund idempotency. */
final class FinancialRetentionTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->rollbackTransaction();
        parent::tearDown();
    }

    public function testCleanupPreservesUnresolvedPaymentEvidenceAndOnlyRemovesProvenOldCompletions(): void
    {
        $old = date('Y-m-d H:i:s', time() - 100 * 86400);
        $cutoff = date('Y-m-d H:i:s', time() - 90 * 86400);
        $rows = [];
        foreach (['failed', 'pending', 'processed-missing', 'processed-mismatch', 'processed-recent', 'processed-managed', 'processed-proven'] as $case) {
            $transaction = 'RET_' . bin2hex(random_bytes(8));
            $order = date('YmdHis') . bin2hex(random_bytes(4));
            $id = $this->db->insert('wx_pending_vouchers', [
                'transaction_id' => $transaction, 'out_trade_no' => $order, 'amount' => 138,
                'status' => strpos($case, 'processed') === 0 ? 'processed' : $case,
                'created_at' => $old, 'processed_at' => $case === 'processed-recent' ? date('Y-m-d H:i:s') : $old,
            ]);
            $rows[$case] = $id;
            if (in_array($case, ['processed-mismatch', 'processed-recent', 'processed-managed', 'processed-proven'], true)) {
                $this->db->insert('wx_voucher', [
                    'voucher_code' => 'XC' . strtoupper(bin2hex(random_bytes(4))), 'user_openid' => 'retention-fixture',
                    'plan_type' => 'standard', 'price' => $case === 'processed-mismatch' ? 99 : 138,
                    'wx_transaction_id' => $transaction, 'out_trade_no' => $order, 'status' => 'pending',
                    'purchase_time' => $old, 'source' => 'buy',
                ]);
            }
            if ($case === 'processed-managed') {
                $this->db->insert('wx_payment_intents', [
                    'out_trade_no' => $order, 'channel' => 'wechat_pay', 'amount' => 138,
                    'plan_type' => 'standard', 'phone' => '13800138000', 'status' => 'created',
                ]);
                $delivery = (new PetMaterialDelivery($this->db))->createAwaitingPayment(
                    $order, 'standard', '13800138000', [
                        'species' => 'CAT', 'pet_name' => '测试宠物', 'contact_name' => '测试用户',
                        'contact_phone' => '13800138000', 'description' => '测试保留契约',
                        'photos' => ['https://example.invalid/pet.png'],
                    ], false
                );
                self::assertGreaterThan(0, $delivery['delivery_id']);
            }
        }
        $this->db->deleteTerminalPendingVouchersBefore($cutoff);
        foreach ($rows as $case => $id) {
            $row = $this->db->getRowStrict('SELECT id FROM wx_pending_vouchers WHERE id = ?', [$id]);
            if ($case === 'processed-proven') {
                self::assertNull($row);
            } else {
                self::assertNotNull($row, 'Must retain payment evidence: ' . $case);
            }
        }
        self::assertSame(0, $this->db->deleteTerminalPendingVouchersBefore($cutoff), 'A second cleanup is idempotent');
    }

    public function testRefundCleanupPreservesEveryExecutedOrUncertainFinancialGuard(): void
    {
        $old = date('Y-m-d H:i:s', time() - 100 * 86400);
        $cutoff = date('Y-m-d H:i:s', time() - 90 * 86400);
        $rows = [];
        foreach (['completed', 'failed', 'failed-empty', 'refunding', 'approved', 'pending', 'rejected-number', 'rejected-empty'] as $index => $case) {
            $id = $this->db->insert('wx_refund_requests', [
                'voucher_id' => 1000000 + $index, 'voucher_code' => 'XCRET' . bin2hex(random_bytes(4)),
                'user_openid' => 'retention-fixture', 'refund_amount' => 138,
                'status' => strpos($case, 'rejected') === 0 ? 'rejected' : ($case === 'failed-empty' ? 'failed' : $case),
                'refund_no' => in_array($case, ['rejected-empty', 'failed-empty'], true) ? null : 'R_RET_' . bin2hex(random_bytes(8)),
                'created_at' => $old,
            ]);
            $rows[$case] = $id;
        }
        $this->db->deleteRejectedRefundRequestsWithoutRefundNoBefore($cutoff);
        foreach ($rows as $case => $id) {
            $row = $this->db->getRowStrict('SELECT id FROM wx_refund_requests WHERE id = ?', [$id]);
            if ($case === 'rejected-empty') {
                self::assertNull($row);
            } else {
                self::assertNotNull($row, 'Must retain refund guard: ' . $case);
            }
        }
        self::assertSame(0, $this->db->deleteRejectedRefundRequestsWithoutRefundNoBefore($cutoff));
    }
}

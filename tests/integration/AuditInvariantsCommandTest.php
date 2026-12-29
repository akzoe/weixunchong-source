<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

use Symfony\Component\Console\Tester\CommandTester;

/**
 * audit:invariants — 资金安全状态机不变量巡检。
 *
 * 红绿路径：造非法状态组合 → 命令 FAILURE 并点名违规项；修复数据 → SUCCESS。
 * 本测试清空三张被审计表以控制全库状态（命令是全表扫描器，无法只测标记行）。
 */
final class AuditInvariantsCommandTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once APP_ROOT . '/core/cli/WxcCommand.php';
        require_once APP_ROOT . '/core/cli/commands/AuditInvariantsCommand.php';
        // The command scans both tracks; no unrelated managed fixture may leak into its denominator.
        foreach (['wx_pet_delivery_refunds', 'wx_pet_delivery_aftersales', 'wx_pet_delivery_version_actions',
            'wx_pet_delivery_binding_candidates', 'wx_pet_delivery_clues', 'wx_pet_delivery_escalations',
            'wx_pet_delivery_public_expiry_reminders', 'wx_pet_delivery_artifact_purges',
            'wx_pet_delivery_claim_limits', 'wx_pet_delivery_jobs', 'wx_pet_delivery_versions',
            'wx_pet_deliveries', 'wx_payment_intents'] as $table) {
            $this->truncate($table);
        }
        $this->truncate('wx_refund_requests');
        $this->truncate('wx_voucher');
        $this->truncate('wx_submitted_info');
    }

    /** @return array{0:int,1:string} exitCode + display */
    private function runCommand(): array
    {
        $tester = new CommandTester(new AuditInvariantsCommand());
        $exit = $tester->execute([]);
        return [$exit, $tester->getDisplay()];
    }

    private function seedVoucher(array $overrides = []): int
    {
        $uniq = bin2hex(random_bytes(8));
        $row = array_merge([
            'voucher_code' => 'XC' . strtoupper(bin2hex(random_bytes(4))),
            'user_openid' => 'oAUDIT_' . bin2hex(random_bytes(4)),
            'plan_type' => 'standard',
            'price' => 138.00,
            'status' => 'pending',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 86400 * 30),
            // 产线形状：VoucherService 唯一 INSERT 路径必写双支付引用
            'wx_transaction_id' => '4AUDIT' . $uniq,
            'out_trade_no' => 'AUDIT' . $uniq,
        ], $overrides);
        return (int) $this->db->insert('wx_voucher', $row);
    }

    private function seedRefundRequest(int $voucherId, array $overrides = []): int
    {
        $voucher = $this->db->getRow('SELECT voucher_code, user_openid FROM wx_voucher WHERE id = ?', [$voucherId]);
        $row = array_merge([
            'voucher_id' => $voucherId,
            'voucher_code' => $voucher['voucher_code'],
            'user_openid' => $voucher['user_openid'],
            'refund_amount' => 138.00,
            'status' => 'pending',
        ], $overrides);
        return (int) $this->db->insert('wx_refund_requests', $row);
    }

    public function testCleanDatabaseExitsZero(): void
    {
        $this->seedVoucher(['status' => 'used', 'use_time' => date('Y-m-d H:i:s')]);
        $refundedId = $this->seedVoucher(['status' => 'refunded', 'refund_time' => date('Y-m-d H:i:s')]);
        $this->seedRefundRequest($refundedId, ['status' => 'completed', 'refund_no' => 'RFAUDIT1']);
        $this->db->insert('wx_submitted_info', [
            'order_number' => date('YmdHis') . 'a1b2c3d4',
            'openid' => 'oAUDIT_order',
            'pay_number' => '13800138000',
            'pay_species' => 'cat',
            'pay_plan' => 68.00,
            'order_state' => 'USING',
            'submit_time' => date('Y-m-d H:i:s'),
        ]);

        [$exit, $display] = $this->runCommand();

        self::assertSame(0, $exit, "干净库应 exit 0，实际输出：\n" . $display);
        self::assertStringContainsString('[OK]', $display);
    }

    public function testUsedVoucherWithRefundKeepsStatusUsedAndPasses(): void
    {
        // 已核销券退款成功后状态保持 used、附加 refund_time —— 合法组合，不得误报
        $usedId = $this->seedVoucher([
            'status' => 'used',
            'use_time' => date('Y-m-d H:i:s'),
            'refund_time' => date('Y-m-d H:i:s'),
        ]);
        $this->seedRefundRequest($usedId, ['status' => 'completed', 'refund_no' => 'RFAUDIT2']);

        [$exit] = $this->runCommand();

        self::assertSame(0, $exit);
    }

    public function testRecoveredExternalSuccessStateHasZeroInvariantViolations(): void
    {
        $now = date('Y-m-d H:i:s');
        $refundNo = 'RFAUDITRECOVERED';
        $voucherId = $this->seedVoucher([
            'status' => 'refunded',
            'refund_time' => $now,
            'wx_refund_id' => $refundNo,
        ]);
        $this->seedRefundRequest($voucherId, [
            'status' => 'completed',
            'refund_no' => $refundNo,
            'refund_time' => $now,
            'last_error' => null,
            'next_retry_at' => null,
        ]);

        [$exit, $display] = $this->runCommand();

        self::assertSame(0, $exit, "恢复完成态不应留下资金不变量违规：\n" . $display);
        self::assertStringContainsString('[OK] all invariants hold', $display);
        self::assertStringNotContainsString('[VIOLATION]', $display);
        self::assertStringNotContainsString('[FAIL]', $display);
    }

    public function testViolationsDetectedThenRepairedTurnsGreen(): void
    {
        // 1. used 无核销时间
        $usedId = $this->seedVoucher(['status' => 'used']);
        // 2. refunded 无退款时间 + 无退款申请轨迹
        $refundedId = $this->seedVoucher(['status' => 'refunded']);
        // 3. 退款申请 completed 但券仍 pending（钱退了券还能核销）
        $activeId = $this->seedVoucher(['status' => 'pending']);
        $requestId = $this->seedRefundRequest($activeId, ['status' => 'completed', 'refund_no' => 'RFAUDIT3']);
        $this->db->executeTestSql('UPDATE wx_refund_requests SET updated_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$requestId]);
        // 4. 退款金额越界（> 券面价）
        $overId = $this->seedVoucher(['status' => 'pending']);
        $this->seedRefundRequest($overId, ['refund_amount' => 999.00]);
        // 5. 订单状态非法值（中文残留）
        $this->db->insert('wx_submitted_info', [
            'order_number' => date('YmdHis') . 'deadbeef',
            'openid' => 'oAUDIT_bad',
            'pay_number' => '13800138000',
            'pay_species' => 'dog',
            'pay_plan' => 68.00,
            'order_state' => '进行中',
            'submit_time' => date('Y-m-d H:i:s'),
        ]);

        [$exit, $display] = $this->runCommand();

        self::assertSame(1, $exit, '有违规必须 FAILURE');
        foreach ([
            'voucher_used_missing_use_time',
            'voucher_refunded_missing_refund_time',
            'voucher_refund_state_missing_request',
            'refund_completed_voucher_still_active',
            'refund_amount_out_of_range',
            'order_state_illegal',
        ] as $check) {
            self::assertStringContainsString($check, $display, "输出应点名违规项 $check");
        }

        // 修复全部数据 → 复跑变绿
        $now = date('Y-m-d H:i:s');
        $this->db->update('wx_voucher', ['use_time' => $now], 'id = ?', [$usedId]);
        $this->db->update('wx_voucher', ['refund_time' => $now], 'id = ?', [$refundedId]);
        $this->seedRefundRequest($refundedId, ['status' => 'completed', 'refund_no' => 'RFAUDIT4']);
        $this->db->update('wx_voucher', ['status' => 'refunded', 'refund_time' => $now], 'id = ?', [$activeId]);
        $this->db->update('wx_refund_requests', ['refund_amount' => 138.00], 'voucher_id = ?', [$overId]);
        $this->db->update('wx_submitted_info', ['order_state' => 'USING'], "openid = 'oAUDIT_bad'");

        [$exitAfter, $displayAfter] = $this->runCommand();
        self::assertSame(0, $exitAfter, "修复后应 exit 0，实际输出：\n" . $displayAfter);
    }

    public function testIllegalEnumStoredAsEmptyStringIsCaught(): void
    {
        // 非严格 sql_mode 下非法 enum 值被 MySQL 默默存成空串 —— 巡检必须抓到
        $id = $this->seedVoucher();
        $this->db->executeTestSql("UPDATE wx_voucher SET status = 'bogus_state' WHERE id = ?", [$id]);

        [$exit, $display] = $this->runCommand();

        self::assertSame(1, $exit);
        self::assertStringContainsString('voucher_status_illegal', $display);
    }

    public function testVoucherMissingPaymentRefIsDetected(): void
    {
        // 无双支付引用的券 = 绕过支付产线发放 —— 巡检必须抓到
        $this->seedVoucher(['wx_transaction_id' => '', 'out_trade_no' => '']);

        [$exit, $display] = $this->runCommand();

        self::assertSame(1, $exit);
        self::assertStringContainsString('voucher_missing_payment_ref', $display);
    }

    public function testFreshCompletedRefundInsideGraceWindowNotFlagged(): void
    {
        // 刚完成的退款回调，券状态同事务落库；15 分钟宽限期内不告警，防在途误报
        $id = $this->seedVoucher(['status' => 'pending']);
        $this->seedRefundRequest($id, ['status' => 'completed', 'refund_no' => 'RFAUDIT5']);

        [$exit, $display] = $this->runCommand();

        self::assertStringNotContainsString('refund_completed_voucher_still_active', $display);
        self::assertSame(0, $exit);
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../RefundRecords/RefundRequestRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';

/** Owns the Admin pending-to-used voucher verification transaction. */
final class AdminVoucherVerification
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** @return array<string,mixed> */
    public function verify(int $voucherId, string $adminUser): array
    {
        $this->db->beginTransaction();

        try {
            $voucher = (new VoucherRepository($this->db))->lockForAdminVerification($voucherId);
            if (!$voucher) {
                return $this->rollBackWithFailure('订单不存在或已删除，请刷新列表后重新选择');
            }
            if ((string) $voucher['status'] !== VoucherStatus::PENDING) {
                return $this->rollBackWithFailure('订单已不在待核验状态，请刷新列表核对最新状态');
            }
            if ((new RefundRequestRepository($this->db))->findBlockingByVoucherId($voucherId, true) !== null) {
                return $this->rollBackWithFailure('订单已有生效退款请求，请先在退款审核中完成核对');
            }

            $affected = (new VoucherRepository($this->db))->transitionStatus(
                $voucherId,
                VoucherStatus::PENDING,
                VoucherStatus::USED,
                ['use_time' => date('Y-m-d H:i:s')]
            );
            if ($affected !== 1) {
                throw new RuntimeException('Voucher verify transition failed');
            }

            $this->db->commit();
            AdminOpService::log('verify', "ID:{$voucherId} CODE:{$voucher['voucher_code']}");

            return [
                'success' => true,
                'message' => '订单已核验',
                'outcome' => 'completed',
                'next_state' => 'used',
                'audit_ref' => 'voucher:' . $voucherId,
                'funds_effect' => '未发生资金变化',
                'recommended_next_action' => '继续处理当前筛选中的下一条订单',
            ];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('admin')->error('[AdminVoucherVerification] ' . $e->getMessage());
            return ['success' => false, 'message' => '核验失败，请刷新订单状态后再试'];
        }
    }

    /** @return array{success:false,message:string} */
    private function rollBackWithFailure(string $message): array
    {
        if ($this->db->inTransaction()) {
            $this->db->rollback();
        }
        return ['success' => false, 'message' => $message];
    }
}

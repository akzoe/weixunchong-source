<?php
declare(strict_types=1);

require_once __DIR__ . '/VoucherRefundIntakeResult.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';

/**
 * 待使用卡券全额退款申请 — 主体绑定、账户锁序与退款单写入。
 */
final class VoucherRefundIntake
{
    private Database $db;
    private VoucherRepository $vouchers;
    private RefundRequestRepository $refunds;

    public function __construct(Database $db)
    {
        $this->db = $db;
        $this->vouchers = new VoucherRepository($db);
        $this->refunds = new RefundRequestRepository($db);
    }

    public function submitFullRefund(
        string $voucherCode,
        string $openid,
        string $phone,
        string $refundReason,
        string $requestedRefundType = 'full'
    ): VoucherRefundIntakeResult {
        $voucherCode = trim($voucherCode);
        $refundReason = trim($refundReason);
        if ($voucherCode === '') {
            return VoucherRefundIntakeResult::invalidInput('缺少凭证码');
        }
        if (!VoucherService::validateCodeFormat($voucherCode)) {
            return VoucherRefundIntakeResult::invalidInput('凭证码格式无效');
        }
        $reasonLength = mb_strlen($refundReason, 'UTF-8');
        if ($reasonLength < 10) {
            return VoucherRefundIntakeResult::invalidInput('请填写退款原因（至少 10 字，便于客服处理）');
        }
        if ($reasonLength > 500) {
            return VoucherRefundIntakeResult::invalidInput('退款原因过长');
        }
        if ($requestedRefundType === 'partial') {
            return VoucherRefundIntakeResult::invalidInput('待使用凭证仅支持全额退款；如需部分退款，请通过订单详情进入售后申请');
        }

        $this->db->beginTransaction();

        try {
            // 账户锁在卡券锁之前：注销与待使用退款按同一 subject 串行。
            if ($openid !== '') {
                (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($openid);
            }

            $voucher = $this->vouchers->findByCodeForRefundSubject($voucherCode, $openid, $phone, true);
            if (!$voucher) {
                return $this->rollBackOrReturn(VoucherRefundIntakeResult::conflict(
                    '凭证不存在或不属于您'
                ));
            }

            try {
                VoucherService::assertPending($voucher, '申请退款');
            } catch (Exception $_ignored) {
                return $this->rollBackOrReturn(VoucherRefundIntakeResult::invalidState(
                    '凭证状态已变更，请刷新后重试'
                ));
            }

            $existingRequest = $this->refunds->findBlockingByVoucherId((int) $voucher['id'], true);
            if ($existingRequest) {
                $status = (string) ($existingRequest['status'] ?? '');
                if ($status === 'failed') {
                    return $this->rollBackOrReturn(VoucherRefundIntakeResult::conflict(
                        '该凭证已有失败退款单，请联系客服按原退款单处理'
                    ));
                }

                return $this->rollBackOrReturn(VoucherRefundIntakeResult::conflict(
                    '该凭证已有退款申请或退款记录，请勿重复提交'
                ));
            }

            $voucherPrice = round((float) ($voucher['price'] ?? 0), 2);
            $reasonPrefix = '[全额退款] ';

            $this->refunds->insertPending(
                (int) $voucher['id'],
                $voucherCode,
                $openid,
                (string) ($voucher['user_phone'] ?: ''),
                $reasonPrefix . $refundReason,
                $voucherPrice
            );

            $affected = $this->vouchers->transitionStatus(
                (int) $voucher['id'],
                VoucherStatus::PENDING,
                VoucherStatus::REFUNDING
            );
            if ($affected === 0) {
                return $this->rollBackOrReturn(VoucherRefundIntakeResult::invalidState(
                    '凭证状态已变更，请刷新后重试'
                ));
            }

            $this->db->commit();

            return VoucherRefundIntakeResult::accepted();
        } catch (Exception $_ignored) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }

            return VoucherRefundIntakeResult::unavailable();
        }
    }

    private function rollBackOrReturn(VoucherRefundIntakeResult $result): VoucherRefundIntakeResult
    {
        if ($this->db->inTransaction()) {
            $this->db->rollback();
        }

        return $result;
    }
}

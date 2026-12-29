<?php
declare(strict_types=1);

require_once __DIR__ . '/AfterSalesIntakeResult.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';

final class AfterSalesIntake
{
    private Database $db;
    private OrderRepository $orders;
    private VoucherRepository $vouchers;
    private RefundRequestRepository $refunds;

    public function __construct(Database $db)
    {
        $this->db = $db;
        $this->orders = new OrderRepository($db);
        $this->vouchers = new VoucherRepository($db);
        $this->refunds = new RefundRequestRepository($db);
    }

    public function inspect(string $orderNumber, string $openid): AfterSalesIntakeResult
    {
        if ($orderNumber === '' || !InputFilter::validateOrderNumber($orderNumber)) {
            return new AfterSalesIntakeResult(AfterSalesIntakeResult::INVALID_ORDER, '订单号格式无效');
        }

        $order = $this->orders->findAftersalesApplySnapshotByOrderNumberAndOpenid($orderNumber, $openid);
        if (!$order) {
            return new AfterSalesIntakeResult(AfterSalesIntakeResult::NOT_FOUND, '订单不存在或不属于您');
        }
        if (AftersalesState::isApplied($order['aftersales_state'] ?? null)) {
            return new AfterSalesIntakeResult(AfterSalesIntakeResult::ALREADY_APPLIED, null, $order);
        }
        if (!$this->isPaid($order)) {
            return new AfterSalesIntakeResult(
                AfterSalesIntakeResult::UNPAID,
                '订单尚未支付，无法申请售后',
                $order
            );
        }
        $managed = $this->rejectManagedDelivery($orderNumber, $order);
        if ($managed !== null) {
            return $managed;
        }

        return new AfterSalesIntakeResult(AfterSalesIntakeResult::READY, null, $order);
    }

    public function submit(string $orderNumber, string $openid, array $rawInput): AfterSalesIntakeResult
    {
        $form = $this->sanitizeFormValues($rawInput);
        if ($orderNumber === '' || !InputFilter::validateOrderNumber($orderNumber)) {
            return new AfterSalesIntakeResult(
                AfterSalesIntakeResult::INVALID_ORDER,
                '订单号格式无效',
                [],
                $form
            );
        }

        try {
            $this->db->beginTransaction();
            (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($openid);
            $order = $this->orders->findAftersalesApplySnapshotByOrderNumberAndOpenid($orderNumber, $openid, true);
            if (!$order) {
                return $this->rollBackOrFail(
                    new AfterSalesIntakeResult(
                        AfterSalesIntakeResult::NOT_FOUND,
                        '订单不存在或不属于您',
                        [],
                        $form
                    )
                );
            }
            if (AftersalesState::isApplied($order['aftersales_state'] ?? null)) {
                return $this->rollBackOrFail(
                    new AfterSalesIntakeResult(AfterSalesIntakeResult::ALREADY_APPLIED, null, $order, $form)
                );
            }
            if (!$this->isPaid($order)) {
                return $this->rollBackOrFail(
                    new AfterSalesIntakeResult(
                        AfterSalesIntakeResult::UNPAID,
                        '订单尚未支付，无法申请售后',
                        $order,
                        $form
                    )
                );
            }
            $managed = $this->rejectManagedDelivery($orderNumber, $order, $form);
            if ($managed !== null) {
                return $this->rollBackOrFail($managed);
            }

            [$form, $error, $fieldErrors] = $this->normalize($form, $order);
            if ($error !== null) {
                return $this->rollBackOrFail(
                    new AfterSalesIntakeResult(
                        AfterSalesIntakeResult::INVALID_INPUT,
                        $error,
                        $order,
                        $form,
                        $fieldErrors
                    )
                );
            }

            $affected = $this->orders->markAftersalesApplied(
                $orderNumber,
                $openid,
                implode(',', $form['issue_types']),
                $form['phone'],
                $form['description'],
                $form['request_type'],
                $form['amount']
            );
            if ($affected <= 0) {
                return $this->rollBackOrFail(
                    new AfterSalesIntakeResult(
                        AfterSalesIntakeResult::ALREADY_APPLIED,
                        '订单不存在、无权操作或已申请售后',
                        $order,
                        $form
                    )
                );
            }

            $refundError = $this->createRefundRequest($openid, $order, $form);
            if ($refundError !== null) {
                return $this->rollBackOrFail($refundError);
            }

            $this->db->commit();
            return new AfterSalesIntakeResult(AfterSalesIntakeResult::ACCEPTED, null, $order, $form);
        } catch (Throwable $e) {
            $this->logFailure('[AfterSalesIntake::submit] ' . $e->getMessage());
            return $this->rollBackOrFail($this->failedResult($form));
        }
    }

    /** @return array<string,mixed> */
    public function formValuesForDisplay(array $rawInput): array
    {
        $form = $this->sanitizeFormValues($rawInput);
        $rawDescription = is_scalar($rawInput['description'] ?? null)
            ? (string) $rawInput['description']
            : '';
        if (mb_strlen($rawDescription, 'UTF-8') > 2000) {
            $form['description'] = '';
        }
        return $form;
    }

    private function isPaid(array $order): bool
    {
        return (int) ($order['pay_time_stamp'] ?? 0) > 0
            || (string) ($order['trade_state'] ?? '') === 'SUCCESS';
    }

    /** @param array<string,mixed> $form */
    private function rejectManagedDelivery(
        string $orderNumber,
        array $order,
        array $form = []
    ): ?AfterSalesIntakeResult {
        if (((new PetMaterialDelivery($this->db))->loadPaymentReturnProjection($orderNumber)['kind'] ?? '') !== 'managed') {
            return null;
        }
        return new AfterSalesIntakeResult(
            AfterSalesIntakeResult::MANAGED_DELIVERY,
            '托管订单请从订单详情申请人工处理',
            $order,
            $form
        );
    }

    /** @return array{0:array<string,mixed>,1:?string,2:array<string,string>} */
    private function normalize(array $form, array $order): array
    {
        $config = ConfigLoader::load('aftersales');
        $validationConfig = [
            'validIssueTypes' => $config['issue_types'] ?? [],
            'validRequestTypes' => $config['request_types'] ?? ['全额退款', '部分退款', '尽快与我联系'],
            'maxIssueSelection' => (int) ($config['max_issue_selection'] ?? 10),
        ];

        $fieldErrors = [];
        $this->validateIssueTypes($form, $validationConfig, $fieldErrors);
        $this->validatePhone($form, $fieldErrors);
        $this->validateDescription($form, $fieldErrors);
        $this->validateRequestTypeAndAmount($form, $order, $validationConfig, $fieldErrors);

        if ($fieldErrors !== []) {
            $message = reset($fieldErrors);
            return [$form, is_string($message) ? $message : '请检查表单内容', $fieldErrors];
        }

        return [$form, null, []];
    }

    /**
     * @param array<string,mixed> $form
     * @param array{validIssueTypes:array<string>,validRequestTypes:array<string>,maxIssueSelection:int} $config
     * @param array<string,string> $fieldErrors
     */
    private function validateIssueTypes(array &$form, array $config, array &$fieldErrors): void
    {
        $issueTypes = $form['issue_types'];
        if ($issueTypes === []) {
            $fieldErrors['issue_types'] = '请选择问题类型';
            return;
        }

        if (count($issueTypes) > $config['maxIssueSelection']) {
            $fieldErrors['issue_types'] = '问题类型选择过多';
            return;
        }

        foreach ($issueTypes as $selected) {
            if ($selected === '' || !in_array($selected, $config['validIssueTypes'], true)) {
                $fieldErrors['issue_types'] = '无效的问题类型';
                return;
            }
        }

        $form['issue_types'] = array_values(array_unique($issueTypes));
    }

    /**
     * @param array<string,mixed> $form
     * @param array<string,string> $fieldErrors
     */
    private function validatePhone(array $form, array &$fieldErrors): void
    {
        $phone = $form['phone'];
        if ($phone === '') {
            $fieldErrors['phone'] = '请填写联系电话';
            return;
        }

        if (!InputFilter::validatePhone($phone)) {
            $fieldErrors['phone'] = '请输入正确的联系电话';
        }
    }

    /**
     * @param array<string,mixed> $form
     * @param array<string,string> $fieldErrors
     */
    private function validateDescription(array $form, array &$fieldErrors): void
    {
        $description = $form['description'];
        if ($description === '') {
            $fieldErrors['description'] = '请填写问题描述';
            return;
        }

        if (mb_strlen($description, 'UTF-8') > 2000) {
            $fieldErrors['description'] = '问题描述过长（最多2000字）';
        }
    }

    /**
     * @param array<string,mixed> $form
     * @param array<string,mixed> $order
     * @param array{validIssueTypes:array<string>,validRequestTypes:array<string>,maxIssueSelection:int} $config
     * @param array<string,string> $fieldErrors
     */
    private function validateRequestTypeAndAmount(array &$form, array $order, array $config, array &$fieldErrors): void
    {
        $requestType = $form['request_type'];
        $requestAmount = $form['request_amount'];

        if ($requestType === '') {
            $fieldErrors['request_type'] = '请选择售后诉求';
            return;
        }

        if (!in_array($requestType, $config['validRequestTypes'], true)) {
            $fieldErrors['request_type'] = '无效的售后诉求类型';
            return;
        }

        if ($requestType === '全额退款') {
            $form['amount'] = $order['pay_plan'] ?? null;
            return;
        }

        if ($requestType === '部分退款') {
            $this->validatePartialRefundAmount($requestAmount, $order, $form, $fieldErrors);
        }
    }

    /**
     * @param array<string,mixed> $order
     * @param array<string,mixed> $form
     * @param array<string,string> $fieldErrors
     */
    private function validatePartialRefundAmount(string $requestAmount, array $order, array &$form, array &$fieldErrors): void
    {
        if ($requestAmount === '' || !is_numeric($requestAmount)) {
            $fieldErrors['request_amount'] = '请输入有效的部分退款金额';
            return;
        }

        $refundAmount = round((float) $requestAmount, 2);
        $paidAmount = round((float) ($order['pay_plan'] ?? 0), 2);

        // 使用整数比较避免浮点数精度问题 (乘以100转为分)
        $refundCents = (int) round($refundAmount * 100);
        $paidCents = (int) round($paidAmount * 100);

        if ($refundCents <= 0) {
            $fieldErrors['request_amount'] = '退款金额必须大于 0';
            return;
        }

        if ($refundCents > $paidCents) {
            $fieldErrors['request_amount'] = '部分退款金额不能超过支付金额';
            return;
        }

        $form['amount'] = $refundAmount;
    }

    /** @return array<string,mixed> */
    private function sanitizeFormValues(array $input): array
    {
        $rawIssueTypes = $input['issue_types'] ?? [];
        $issueTypes = is_array($rawIssueTypes)
            ? array_values(array_map([InputFilter::class, 'sanitizeString'], $rawIssueTypes))
            : [];

        return [
            'issue_types' => $issueTypes,
            'phone' => InputFilter::sanitizeString($input['phone'] ?? '', 32),
            'description' => InputFilter::sanitizeString($input['description'] ?? ''),
            'request_type' => InputFilter::sanitizeString($input['request_type'] ?? '', 32),
            'request_amount' => InputFilter::sanitizeString($input['request_amount'] ?? '', 32),
            'amount' => null,
        ];
    }

    private function createRefundRequest(string $openid, array $order, array $form): ?AfterSalesIntakeResult
    {
        if ($form['request_type'] === '尽快与我联系') {
            return null;
        }

        $voucher = $this->vouchers->findRefundPayloadByOrderId((int) ($order['id'] ?? 0), true);
        if (!$voucher) {
            throw new RuntimeException('required after-sales voucher is unavailable');
        }
        if ($this->refunds->findBlockingByVoucherId((int) $voucher['id'], true)) {
            return new AfterSalesIntakeResult(
                AfterSalesIntakeResult::DUPLICATE_REFUND,
                '已有退款单，请勿重复申请',
                $order,
                $form
            );
        }

        $refundAmount = round((float) $form['amount'], 2);
        $voucherPrice = round((float) ($voucher['price'] ?? 0), 2);

        // 使用整数比较避免浮点数精度问题 (乘以100转为分)
        $refundCents = (int) round($refundAmount * 100);
        $voucherCents = (int) round($voucherPrice * 100);

        if ($refundCents <= 0 || $voucherCents <= 0) {
            throw new RuntimeException('required after-sales refund amount is unavailable');
        }
        $refundAmount = min($refundCents, $voucherCents) / 100;
        $refundId = $this->refunds->insertPending(
            (int) $voucher['id'],
            (string) $voucher['voucher_code'],
            $openid,
            (string) (($voucher['user_phone'] ?? '') ?: $form['phone']),
            '[售后] ' . $form['request_type'] . '：' . mb_substr($form['description'], 0, 400),
            $refundAmount
        );
        if ($refundId <= 0) {
            throw new RuntimeException('required after-sales refund request was not created');
        }

        Logger::channel('refund')->info(
            '[AfterSalesIntake::submit] voucher='
            . LogSanitizer::voucherCode((string) $voucher['voucher_code'])
            . ' amount=' . $refundAmount
        );
        return null;
    }

    private function rollBackOrFail(AfterSalesIntakeResult $intendedResult): AfterSalesIntakeResult
    {
        try {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return $intendedResult;
        } catch (Throwable $e) {
            $this->logFailure('[AfterSalesIntake::rollBack] ' . $e->getMessage());
            return $this->failedResult($intendedResult->formValues());
        }
    }

    private function failedResult(array $formValues = []): AfterSalesIntakeResult
    {
        return new AfterSalesIntakeResult(
            AfterSalesIntakeResult::FAILED,
            '申请失败，请稍后重试',
            [],
            $formValues
        );
    }

    private function logFailure(string $message): void
    {
        try {
            Logger::channel('refund')->error($message);
        } catch (Throwable $ignored) {
            // Failure reporting must not replace the recoverable intake outcome.
        }
    }
}

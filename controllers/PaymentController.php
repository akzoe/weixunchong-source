<?php

require_once __DIR__ . '/../core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

class PaymentController extends Controller
{

    public function checkStatus(): Response
    {
        if ($this->isRateLimitExceeded('check_status', 10, 30)) {
            return (new Response())
                ->json(['success' => false, 'message' => '请求过于频繁，请稍后再试'], 429)
                ->header('Retry-After', '30');
        }

        $checkoutId = trim((string) $this->request->query('checkout_id', ''));
        if ($checkoutId === '') {
            return (new Response())->json(['success' => false, 'msg' => '请从原支付页面查看'], 403);
        }

        $id = CheckoutId::parse($checkoutId);
        $proof = $id instanceof CheckoutId ? CheckoutWindow::openForStatus($id) : null;
        $checkoutSession = $proof instanceof StatusProof ? $proof->toArray() : null;
        if (!is_array($checkoutSession)) {
            Logger::channel('payment')->warning('[PaymentController::checkStatus] Invalid checkout_id denied: ip=' . $this->request->ip());
            return (new Response())->json(['success' => false, 'msg' => '无权查询该订单'], 403);
        }

        $orderNumber = (string) ($checkoutSession['order_number'] ?? '');
        if (!InputFilter::validateOrderNumber($orderNumber)) {
            Logger::channel('payment')->warning('[PaymentController::checkStatus] Checkout without a valid order number denied: ip=' . $this->request->ip());
            return (new Response())->json(['success' => false, 'msg' => '无权查询该订单'], 403);
        }

        $managedStatus = (new PetMaterialDelivery())->pollPaymentStatus($orderNumber);
        if ($managedStatus !== null) {
            return (new Response())->json($managedStatus);
        }

        $openid = $this->getAuthenticatedOpenId();
        $voucher = (new VoucherRepository())->findPaymentStatusByOutTradeNoForCheckoutPolling($orderNumber);

        if ($voucher) {
            $voucherOpenId = (string) ($voucher['user_openid'] ?? '');
            if ($openid !== null && $openid !== '' && $voucherOpenId !== '' && $voucherOpenId !== $openid) {
                Logger::channel('payment')->warning('[PaymentController::checkStatus] Ownership mismatch on check-status: order=' . LogSanitizer::orderNumber($orderNumber) . ', ip=' . $this->request->ip());
                return (new Response())->json(['success' => false, 'msg' => '无权查询该订单'], 403);
            }

            $responseData = [
                'success' => true,
                'payment_confirmed' => true,
                'status' => 'paid',
                'voucher_code' => $voucher['voucher_code'],
            ];

            if (!empty($voucher['auto_use'])) {
                $responseData['auto_use'] = true;
                $responseData['redirect'] = '/app/orders?status=pending_use';
            }

            return (new Response())->json($responseData);
        }

        // 支付真相只由异步通知持久化。浏览器不能主动向渠道查询后宣布付款成功。
        return (new Response())->json(['success' => true, 'status' => 'pending', 'msg' => '等待支付确认']);
    }


    protected function getAuthenticatedOpenId(): ?string
    {
        require_once __DIR__ . '/../core/modules/Authentication/Auth.php';
        return Auth::getCurrentOpenId();
    }
}

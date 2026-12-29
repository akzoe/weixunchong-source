<?php

require_once __DIR__ . '/CheckoutResumeOutcome.php';
require_once __DIR__ . '/../CheckoutGuard.php';
require_once __DIR__ . '/../CheckoutWindow.php';
require_once __DIR__ . '/PaymentIntentRepository.php';
require_once __DIR__ . '/../../../model/PaymentIntentStatus.php';
require_once __DIR__ . '/../../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../../OrderRecords/OrderTimeline.php';
require_once __DIR__ . '/../../../ConfigLoader.php';
require_once __DIR__ . '/../../InputSafety/InputFilter.php';

/**
 * 续付决策：给定订单号 + openid，判定应回跳成功页（已付）、展示付款
 * 确认等待（已有 provider handoff 未得 callback）或签发新 checkout（未付且在窗口内）。
 *
 * CheckoutHandoff 解析当前 openid 并把本模块的结果映射成页面或 redirect；
 * PaymentCheckoutController 只把 handoff result 适配为 HTTP Response。
 */
class CheckoutResumeService
{
    /** @var OrderRepository */
    private $orders;

    /** @var PaymentIntentRepository|null */
    private $intents;

    public function __construct(?OrderRepository $orders = null, ?PaymentIntentRepository $intents = null)
    {
        $this->orders = $orders ?? new OrderRepository();
        $this->intents = $intents;
    }

    private function intents(): PaymentIntentRepository
    {
        if ($this->intents === null) {
            $this->intents = new PaymentIntentRepository();
        }

        return $this->intents;
    }

    public function resolve(string $orderNumber, string $openid, string $requestedPlanType, string $method): ?CheckoutResumeOutcome
    {
        $order = $this->orders->findResumeCheckoutSnapshotByOrderNumberAndOpenid($orderNumber, $openid);
        if (!$order) {
            return null;
        }

        if (OrderTimeline::resolveEffectivePayTimestamp($order) > 0) {
            return CheckoutResumeOutcome::paid();
        }

        if ($this->paymentInFlight($orderNumber)) {
            return CheckoutResumeOutcome::pendingConfirmation();
        }

        $phone = trim((string) ($order['pay_number'] ?? ''));
        if (!InputFilter::validatePhone($phone)) {
            return CheckoutResumeOutcome::closed();
        }

        if (!OrderTimeline::isResumePayable($order)) {
            return CheckoutResumeOutcome::closed();
        }

        $planType = $this->resolveOrderPlanType($order);
        if ($planType === '') {
            return CheckoutResumeOutcome::closed();
        }
        $amount = (float) $order['pay_plan'];

        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, $amount, $planType, [
            'method' => $method,
            'species' => $this->normalizeSpecies((string) ($order['pay_species'] ?? '')),
            'summary' => $this->buildSummary($order),
        ]);
        if ($checkoutId === '') {
            return null;
        }

        return CheckoutResumeOutcome::resume($checkoutId, $method);
    }

    /**
     * 判定绑定订单是否可幂等复用（#412）。除属主+可支付外，可选地要求
     * 本次提交的 phone/planType 与订单存储值一致——不一致即不可复用
     * （复用会撞 wx_payment_intents 参数一致性断言 → 503）。
     */
    public function reusablePendingPayOrderNumber(
        string $orderNumber,
        string $openid,
        string $phone = '',
        string $planType = ''
    ): ?string {
        if ($orderNumber === '' || $openid === '' || !InputFilter::validateOrderNumber($orderNumber)) {
            return null;
        }

        $order = $this->orders->findResumeCheckoutSnapshotByOrderNumberAndOpenid($orderNumber, $openid);
        if (!$order || !OrderTimeline::isResumePayable($order)) {
            return null;
        }

        $storedPhone = trim((string) ($order['pay_number'] ?? ''));
        if (!InputFilter::validatePhone($storedPhone)) {
            return null;
        }

        if ($phone !== '' && $phone !== $storedPhone) {
            return null;
        }
        if ($planType !== '' && $this->resolveOrderPlanType($order) !== $planType) {
            return null;
        }

        return (string) ($order['order_number'] ?? $orderNumber);
    }

    /**
     * 复投超驰入口（#412）：取消属主的未付待支付订单（仅仍属 PENDINGPAY 且
     * 未付时生效），配合「字段不一致不复用」保证同一属主至多一笔可支付单。
     */
    public function supersedePendingPayOrder(string $orderNumber, string $openid): bool
    {
        if ($orderNumber === '' || $openid === '' || !InputFilter::validateOrderNumber($orderNumber)) {
            return false;
        }
        return $this->orders->cancelPendingPayOrder($orderNumber, $openid) === 1;
    }

    /**
     * 是否有 provider 已接手但未回执的支付意图：会话内 CheckoutWindow +
     * 跨会话 wx_payment_intents.created 双源（另一设备/浏览器复投也要拦）。
     */
    public function paymentInFlight(string $orderNumber): bool
    {
        if (CheckoutWindow::pendingForOrder($orderNumber)) {
            return true;
        }
        return $this->providerOutcomePending($orderNumber);
    }

    public function providerOutcomePending(string $orderNumber): bool
    {
        $intent = $this->intents()->findByOutTradeNo($orderNumber);
        return is_array($intent) && in_array($intent['status'] ?? '', [PaymentIntentStatus::CREATED, PaymentIntentStatus::MISMATCHED], true);
    }

    /**
     * #411：属主订单存在且已不可续付（超时关窗 / 存储态已取消 / 数据不可用），
     * 供落点页区分「已关闭」与「查无此单」。已付与付款确认中的订单不算已关闭。
     */
    public function closedOrderExists(string $orderNumber, string $openid): bool
    {
        if ($orderNumber === '' || $openid === '' || !InputFilter::validateOrderNumber($orderNumber)) {
            return false;
        }

        $order = $this->orders->findResumeCheckoutSnapshotByOrderNumberAndOpenid($orderNumber, $openid);
        if (!$order) {
            return false;
        }

        if (OrderTimeline::resolveEffectivePayTimestamp($order) > 0) {
            return false;
        }
        if ($this->paymentInFlight($orderNumber)) {
            return false;
        }

        $phone = trim((string) ($order['pay_number'] ?? ''));

        return !OrderTimeline::isResumePayable($order) || !InputFilter::validatePhone($phone);
    }

    /** @param array<string,mixed> $order */
    private function buildSummary(array $order): array
    {
        $photos = json_decode((string) ($order['pay_photos'] ?? ''), true);
        return [
            'contact_name' => (string) ($order['pay_name'] ?? ''),
            'contact_phone' => trim((string) ($order['pay_number'] ?? '')),
            'species' => $this->normalizeSpecies((string) ($order['pay_species'] ?? '')),
            'pet_name' => (string) ($order['pay_petname'] ?? ''),
            'breed' => (string) ($order['pay_pettype'] ?? ''),
            'gender' => (string) ($order['pay_petsex'] ?? ''),
            'size' => (string) ($order['pay_petsize'] ?? ''),
            'color' => (string) ($order['pay_furcolor'] ?? ''),
            'lost_date' => (string) ($order['pay_losttime'] ?? ''),
            'lost_area' => (string) ($order['pay_lostarea'] ?? ''),
            'lost_location' => (string) ($order['pay_lostlocation'] ?? ''),
            'description' => (string) ($order['pay_content'] ?? ''),
            'photos' => is_array($photos) ? $photos : [],
        ];
    }

    private function normalizeSpecies(string $species): string
    {
        $species = strtoupper(trim($species));
        return in_array($species, ['CAT', 'DOG'], true) ? $species : '';
    }

    /**
     * @param array<string,mixed> $order
     */
    private function resolveOrderPlanType(array $order): string
    {
        $amount = (string) ($order['pay_plan'] ?? '');
        if (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount) || (float) $amount <= 0) {
            return '';
        }
        foreach (ConfigLoader::getPlans() as $planKey => $plan) {
            if ((float) $plan['price'] === (float) $amount) {
                return (string) $planKey;
            }
        }
        return '';
    }
}

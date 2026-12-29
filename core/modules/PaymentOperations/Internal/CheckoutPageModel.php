<?php

/**
 * Projects already-resolved checkout page facts into view data.
 * Time, session, config and prefill are resolved by CheckoutHandoff.
 */
final class CheckoutPageFacts
{
    public string $context;
    public string $orderNumber;
    public string $planType;
    public float $price;
    public string $orderName;
    public string $phone;
    public string $agreementToken;
    public string $checkoutId;
    public int $autoUse;
    public string $species;
    public string $activeMethod;
    /** @var array<int,array<string,mixed>> */
    public array $methods;
    public string $paymentContextHint;
    public string $gatewayTitle;
    public string $defaultMethodKey;
    public int $remainingSeconds;
    public int $checkoutExpiresAt;
    public int $checkoutRestartExpiresAt;
    public string $restartNotice;
    public int $restartExtendMinutes;
    public string $successUrl;
    /** @var array<string,mixed> */
    public array $summary;
    /** @var array<string,mixed> */
    public array $gateway;

    /**
     * @param array<int,array<string,mixed>> $methods
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $gateway
     */
    public function __construct(
        string $context,
        string $orderNumber,
        string $planType,
        float $price,
        string $orderName,
        string $phone,
        string $agreementToken,
        string $checkoutId,
        int $autoUse,
        string $species,
        string $activeMethod,
        array $methods,
        string $paymentContextHint,
        string $gatewayTitle,
        string $defaultMethodKey,
        int $remainingSeconds,
        int $checkoutExpiresAt,
        int $checkoutRestartExpiresAt,
        string $restartNotice,
        int $restartExtendMinutes,
        string $successUrl,
        array $summary,
        array $gateway
    ) {
        $this->context = $context;
        $this->orderNumber = $orderNumber;
        $this->planType = $planType;
        $this->price = $price;
        $this->orderName = $orderName;
        $this->phone = $phone;
        $this->agreementToken = $agreementToken;
        $this->checkoutId = $checkoutId;
        $this->autoUse = $autoUse;
        $this->species = $species;
        $this->activeMethod = $activeMethod;
        $this->methods = $methods;
        $this->paymentContextHint = $paymentContextHint;
        $this->gatewayTitle = $gatewayTitle;
        $this->defaultMethodKey = $defaultMethodKey;
        $this->remainingSeconds = $remainingSeconds;
        $this->checkoutExpiresAt = $checkoutExpiresAt;
        $this->checkoutRestartExpiresAt = $checkoutRestartExpiresAt;
        $this->restartNotice = $restartNotice;
        $this->restartExtendMinutes = $restartExtendMinutes;
        $this->successUrl = $successUrl;
        $this->summary = $summary;
        $this->gateway = $gateway;
    }
}

final class CheckoutPageModel
{
    /**
     * @return array<string,mixed>
     */
    public static function build(CheckoutPageFacts $facts): array
    {
        $gateway = $facts->gateway;
        $gatewayType = (string) ($gateway['type'] ?? '');
        $payload = is_array($gateway['payload'] ?? null) ? $gateway['payload'] : [];

        $viewData = [
            'pageTitle' => '确认支付',
            'theme' => (string) ($gateway['theme'] ?? 'wechat'),
            'context' => $facts->context,
            'methods' => $facts->methods,
            'paymentContextHint' => $facts->paymentContextHint,
            'gatewayTitle' => $facts->gatewayTitle,
            'summary' => $facts->summary,
            'defaultMethodKey' => $facts->defaultMethodKey,
            'remainingSeconds' => $facts->remainingSeconds,
            'checkoutExpiresAt' => $facts->checkoutExpiresAt,
            'checkoutRestartExpiresAt' => $facts->checkoutRestartExpiresAt,
            'restartNotice' => $facts->restartNotice,
            'restartExtendMinutes' => $facts->restartExtendMinutes,
            'orderName' => $facts->orderName,
            'price' => $facts->price,
            'orderNumber' => $facts->orderNumber,
            'planType' => $facts->planType,
            'phone' => $facts->phone,
            'agreementToken' => $facts->agreementToken,
            'checkoutId' => $facts->checkoutId,
            'autoUse' => $facts->autoUse,
            'species' => $facts->species,
            'activeMethod' => $facts->activeMethod,
            'openGateway' => (bool) ($gateway['open'] ?? false),
            'gatewayType' => $gatewayType,
            'gateway' => $payload,
            'successUrl' => $facts->successUrl,
            'extraJs' => array_merge(
                ['js/pages/payment-checkout.js'],
                is_array($gateway['extraJs'] ?? null) ? $gateway['extraJs'] : []
            ),
        ];

        if ($gatewayType === 'wechat_jsapi' && isset($payload['jsApiParameters'])) {
            $viewData['jsApiParameters'] = $payload['jsApiParameters'];
        }
        if (in_array($gatewayType, ['wechat_h5', 'wechat_native', 'alipay'], true)) {
            $viewData = array_merge($viewData, $payload);
        }

        return $viewData;
    }
}

<?php

/**
 * 结算上下文（值对象）
 *
 * 把原 PaymentCheckoutController 各 build*Gateway 的 11 个位置参数收敛为一个对象，
 * 作为 PaymentGateway::build() 的唯一入参。openid 仅微信 JSAPI 需要，由
 * CheckoutHandoff 解析 OAuth 后回填；其余字段在进入网关前即确定。
 */
class CheckoutContext
{
    public string $orderNumber;
    public string $planType;
    public float $price;
    public string $orderName;
    public string $phone;
    public string $agreementToken;
    public string $checkoutId;
    public int $autoUse;
    public string $species;
    public ?int $draftId;
    public string $openid;

    public function __construct(
        string $orderNumber,
        string $planType,
        float $price,
        string $orderName,
        string $phone,
        string $agreementToken,
        string $checkoutId,
        int $autoUse,
        string $species,
        ?int $draftId,
        string $openid = ''
    ) {
        $this->orderNumber = $orderNumber;
        $this->planType = $planType;
        $this->price = $price;
        $this->orderName = $orderName;
        $this->phone = $phone;
        $this->agreementToken = $agreementToken;
        $this->checkoutId = $checkoutId;
        $this->autoUse = $autoUse;
        $this->species = $species;
        $this->draftId = $draftId;
        $this->openid = $openid;
    }
}

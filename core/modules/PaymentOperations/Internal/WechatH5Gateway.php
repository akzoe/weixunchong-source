<?php

require_once __DIR__ . '/../PaymentGateway.php';

/**
 * 微信 H5（mweb）网关适配器。
 */
class WechatH5Gateway implements PaymentGateway
{
    /** @var mixed 测试可注入；为空时取 WxpayH5Service 单例 */
    private $service;

    /** @var callable|null */
    private $providerTransport;

    /** @var array<string,mixed>|null */
    private $providerConfiguration;

    /**
     * @param mixed $service
     * @param array<string,mixed>|null $providerConfiguration
     */
    public function __construct(
        $service = null,
        ?callable $providerTransport = null,
        ?array $providerConfiguration = null
    )
    {
        $this->service = $service;
        $this->providerTransport = $providerTransport;
        $this->providerConfiguration = $providerConfiguration;
    }

    public function build(CheckoutContext $ctx): array
    {
        require_once __DIR__ . '/WxpayH5Service.php';
        require_once __DIR__ . '/../../../Config.php';

        $wxPay = $this->service;
        if ($wxPay === null) {
            $wxPay = $this->providerTransport === null
                ? WxpayH5Service::getInstance()
                : WxpayH5Service::withTransport(
                    $this->providerTransport,
                    $this->providerConfiguration
                );
        }
        $wxPay->setTotalFee($ctx->price);
        $wxPay->setOutTradeNo($ctx->orderNumber);
        $wxPay->setOrderName($ctx->orderName);
        $wxPay->setNotifyUrl(Config::getWxpayNotifyUrl());
        $wxPay->setPhone($ctx->phone);
        $wxPay->setAutoUse($ctx->autoUse);
        $wxPay->setSpecies($ctx->species);
        $wxPay->setDraftId($ctx->draftId);
        $wxPay->setReturnUrl(Config::getSiteUrl('/app/buy/success?' . http_build_query(['checkout_id' => $ctx->checkoutId])));

        $mwebUrl = null;
        $error = null;
        try {
            $mwebUrl = $wxPay->createMwebUrl();
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[WechatH5Gateway] ' . $e->getMessage());
            $error = '支付请求创建失败，请稍后重试';
        }

        return [
            'type' => 'wechat_h5',
            'theme' => 'wechat',
            'gateway' => [
                'mode' => 'h5',
                'mwebUrl' => $mwebUrl,
                'error' => $error,
            ],
            'extraJs' => ['js/pages/payment-wechat.js'],
        ];
    }
}

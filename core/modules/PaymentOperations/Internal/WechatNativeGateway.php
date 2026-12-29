<?php

require_once __DIR__ . '/../PaymentGateway.php';

/**
 * 微信 Native（扫码）网关适配器。
 */
class WechatNativeGateway implements PaymentGateway
{
    /** @var mixed 测试可注入；为空时取 WxpayNativeService 单例 */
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
        require_once __DIR__ . '/WxpayNativeService.php';
        require_once __DIR__ . '/../../../Config.php';

        $wxPay = $this->service;
        if ($wxPay === null) {
            $wxPay = $this->providerTransport === null
                ? WxpayNativeService::getInstance()
                : WxpayNativeService::withTransport(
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

        $codeUrl = null;
        $error = null;
        try {
            $codeUrl = $wxPay->createCodeUrl();
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[WechatNativeGateway] ' . $e->getMessage());
            $error = '支付请求创建失败，请稍后重试';
        }

        return [
            'type' => 'wechat_native',
            'theme' => 'wechat',
            'gateway' => [
                'mode' => 'native',
                'codeUrl' => $codeUrl,
                'error' => $error,
            ],
            'extraJs' => ['weui/js/qrcode.js', 'js/pages/payment-status-poller.js', 'js/pages/payment-wechat.js'],
        ];
    }
}

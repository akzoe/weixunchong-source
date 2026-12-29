<?php

require_once __DIR__ . '/../PaymentGateway.php';

/**
 * 支付宝网关适配器（PC=page.pay，移动=wap.pay，按 UA 分流）。
 */
class AlipayGateway implements PaymentGateway
{
    /** @var mixed 测试可注入；为空时 new AlipayService */
    private $service;

    /** @param mixed $service */
    public function __construct($service = null)
    {
        $this->service = $service;
    }

    public function build(CheckoutContext $ctx): array
    {
        require_once __DIR__ . '/AlipayService.php';
        require_once __DIR__ . '/../../../Config.php';
        require_once __DIR__ . '/../../../EnvDetector.php';

        try {
            $alipay = $this->service ?? new AlipayService();
            $alipay->setOutTradeNo($ctx->orderNumber);
            $alipay->setTotalFee($ctx->price);
            $alipay->setOrderName($ctx->orderName);
            $alipay->setPhone($ctx->phone);
            $alipay->setAutoUse($ctx->autoUse);
            $alipay->setSpecies($ctx->species);
            $alipay->setNotifyUrl(Config::getSiteUrl('/app/notify/alipay'));
            $alipay->setDraftId($ctx->draftId);
            $alipay->setReturnUrl(Config::getSiteUrl('/app/buy/success?' . http_build_query(['checkout_id' => $ctx->checkoutId])));

            $isPC = !EnvDetector::isMobile();
            $payForm = $isPC ? $alipay->doPagePay(false) : $alipay->doWapPay(false);
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[AlipayGateway] ' . $e->getMessage());

            return ['error' => '支付请求创建失败，请稍后重试', 'status' => 503];
        }

        return [
            'type' => 'alipay',
            'theme' => 'alipay',
            'gateway' => [
                'mode' => $isPC ? 'pc' : 'wap',
                'payForm' => $payForm,
            ],
            'extraJs' => ['js/pages/payment-alipay.js'],
        ];
    }
}

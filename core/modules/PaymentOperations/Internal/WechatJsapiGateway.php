<?php

require_once __DIR__ . '/../PaymentGateway.php';

/**
 * 微信 JSAPI 网关适配器。
 *
 * openid 由 CheckoutHandoff 解析 OAuth 后经 CheckoutContext 传入，本类不触碰 Auth / 会话。
 */
class WechatJsapiGateway implements PaymentGateway
{
    /** @var mixed 测试可注入；为空时取 WxpayJsapiService 单例 */
    private $service;

    /** @param mixed $service */
    public function __construct($service = null)
    {
        $this->service = $service;
    }

    public function build(CheckoutContext $ctx): array
    {
        require_once __DIR__ . '/../WxpayJsapiService.php';

        $wxPay = $this->service ?? WxpayJsapiService::getInstance();
        $wxPay->setPhone($ctx->phone);
        $wxPay->setAutoUse($ctx->autoUse);
        $wxPay->setSpecies($ctx->species);
        $wxPay->setDraftId($ctx->draftId);

        try {
            $package = $wxPay->createJsBizPackage(
                $ctx->openid,
                $ctx->price,
                $ctx->orderNumber,
                $ctx->orderName,
                $wxPay->getDefaultNotifyUrl(),
                time()
            );
            $jsApiParameters = json_encode($package, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[WechatJsapiGateway] ' . $e->getMessage());

            return ['error' => '支付请求创建失败，请稍后重试', 'status' => 500];
        }

        return [
            'type' => 'wechat_jsapi',
            'theme' => 'wechat',
            'gateway' => ['jsApiParameters' => $jsApiParameters],
            'extraJs' => ['js/pages/payment-status-poller.js', 'js/pages/payment-wechat-jsapi.js'],
        ];
    }
}

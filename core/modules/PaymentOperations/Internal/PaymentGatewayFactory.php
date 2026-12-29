<?php

require_once __DIR__ . '/../PaymentGateway.php';

/**
 * 按支付方式创建对应渠道适配器；未知方式返回 null（CheckoutHandoff 据此回 400）。
 * 仅在选中渠道时 require 其适配器；适配器再懒加载对应 SDK 服务。
 */
class PaymentGatewayFactory
{
    /** @param array<string,mixed>|null $providerConfiguration */
    public static function create(
        string $method,
        ?object $service = null,
        ?callable $providerTransport = null,
        ?array $providerConfiguration = null
    ): ?PaymentGateway
    {
        switch ($method) {
            case 'wechat_jsapi':
                require_once __DIR__ . '/WechatJsapiGateway.php';
                return new WechatJsapiGateway($service);
            case 'wechat_h5':
                require_once __DIR__ . '/WechatH5Gateway.php';
                return new WechatH5Gateway($service, $providerTransport, $providerConfiguration);
            case 'wechat_native':
                require_once __DIR__ . '/WechatNativeGateway.php';
                return new WechatNativeGateway($service, $providerTransport, $providerConfiguration);
            case 'alipay':
                require_once __DIR__ . '/AlipayGateway.php';
                return new AlipayGateway($service);
            default:
                return null;
        }
    }
}

<?php

require_once __DIR__ . '/WxpayBase.php';

/**
 * 微信 JSAPI provider 实现。
 *
 * 签名、XML 与 HTTP transport 复用 WxpayBase；caller 仅通过模块根服务调用。
 */
class WxpayJsapiProvider extends WxpayBase
{
    private $mchid;
    private $appid;
    private $apiKey;

    /** @var callable|null */
    private $transport;

    /** @param array<string,mixed>|null $providerConfiguration */
    public function __construct(?callable $transport = null, ?array $providerConfiguration = null)
    {
        $config = $providerConfiguration ?? self::getConfig();
        $this->mchid = $config['MCHID'];
        $this->appid = $config['WECHAT_APP_ID'];
        $this->apiKey = $config['API_KEY'];
        $this->transport = $transport;
    }

    public function createJsBizPackage($openid, $totalFee, $outTradeNo, $orderName, $notifyUrl, $timestamp): array
    {
        $unified = [
            'appid' => $this->appid,
            'attach' => $this->buildAttach(),
            'body' => $orderName,
            'mch_id' => $this->mchid,
            'nonce_str' => self::createNonceStr(),
            'notify_url' => $notifyUrl,
            'openid' => $openid,
            'out_trade_no' => $outTradeNo,
            'spbill_create_ip' => self::getClientIp(),
            'total_fee' => intval(round(floatval($totalFee) * 100)),
            'trade_type' => 'JSAPI',
            'time_expire' => $this->buildPaymentExpireTime(),
        ];
        $unified['sign'] = self::getSign($unified, $this->apiKey);

        $url = 'https://api.mch.weixin.qq.com/pay/unifiedorder';
        $payload = self::arrayToXml($unified);
        if ($this->transport === null) {
            $responseXml = self::curlPost($url, $payload);
        } else {
            $transport = $this->transport;
            $responseXml = (string) $transport($url, $payload, []);
        }
        $order = self::parseXmlElement($responseXml, __METHOD__);

        if ((string) $order->return_code !== 'SUCCESS') {
            $message = (string) $order->return_msg;
            Logger::channel('payment')->error('[WxpayJsapiProvider] 统一下单失败: ' . $message);
            throw new Exception($message);
        }
        if ((string) $order->result_code !== 'SUCCESS') {
            $errorCode = (string) $order->err_code;
            Logger::channel('payment')->error('[WxpayJsapiProvider] 统一下单业务失败: ' . $errorCode);
            throw new Exception($errorCode);
        }

        $package = [
            'appId' => $this->appid,
            'timeStamp' => (string) $timestamp,
            'nonceStr' => self::createNonceStr(),
            'package' => 'prepay_id=' . $order->prepay_id,
            'signType' => 'MD5',
        ];
        $package['paySign'] = self::getSign($package, $this->apiKey);

        return $package;
    }
}

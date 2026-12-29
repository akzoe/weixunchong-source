<?php
/**
 * 微信 Native 支付服务类（PC 扫码支付）
 * 调用 V2 统一下单接口，trade_type=NATIVE，返回 code_url 用于生成二维码
 *
 * @preserved DO-NOT-MERGE
 * @reason    4 支付方式（H5 / Jsapi / Native / Notify）的合理 OO 分层。
 *            PaymentGatewayFactory 选择单个 adapter，由 adapter 懒加载对应 Service。
 *            合并为单 WxpayService 会破坏此最小依赖模型。
 * @see       core/modules/PaymentOperations/Internal/WxpayBase.php (shared utilities)
 */

require_once __DIR__ . '/WxpayBase.php';

class WxpayNativeService extends WxpayBase
{
    private static $instance = null;

    protected $mchid;
    protected $appid;
    protected $apiKey;

    protected $totalFee;
    protected $outTradeNo;
    protected $orderName;
    protected $notifyUrl;

    /** @var callable|null */
    private $transport;

    /** @param array<string,mixed>|null $providerConfiguration */
    private function __construct(?callable $transport = null, ?array $providerConfiguration = null)
    {
        $config = $providerConfiguration ?? self::getConfig();
        $this->mchid  = $config['MCHID'];
        $this->appid  = $config['WECHAT_APP_ID'];
        $this->apiKey = $config['API_KEY'];
        $this->orderName = '信息技术服务';
        $this->transport = $transport;
    }

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** @param array<string,mixed>|null $providerConfiguration */
    public static function withTransport(callable $transport, ?array $providerConfiguration = null): self
    {
        return new self($transport, $providerConfiguration);
    }

    public function setTotalFee($totalFee)   { $this->totalFee   = $totalFee;   return $this; }
    public function setOutTradeNo($no)       { $this->outTradeNo = $no;         return $this; }
    public function setOrderName($name)      { $this->orderName  = $name;       return $this; }
    public function setNotifyUrl($url)       { $this->notifyUrl  = $url;        return $this; }

    /**
     * 创建 Native 支付二维码 URL
     *
     * @return string code_url（weixin://wxpay/bizpayurl?...）
     * @throws Exception
     */
    public function createCodeUrl(): string
    {
        $attach = $this->buildAttach();
        $unified = [
            'appid'            => $this->appid,
            'attach'           => $attach,
            'body'             => $this->orderName,
            'mch_id'           => $this->mchid,
            'nonce_str'        => self::createNonceStr(),
            'notify_url'       => $this->notifyUrl,
            'out_trade_no'     => $this->outTradeNo,
            'spbill_create_ip' => self::getClientIp(),
            'total_fee'        => intval(round(floatval($this->totalFee) * 100)),
            'trade_type'       => 'NATIVE',
            'product_id'       => $this->outTradeNo,
            'time_expire'      => $this->buildPaymentExpireTime(),
        ];

        $unified['sign'] = self::getSign($unified, $this->apiKey);

        $url = 'https://api.mch.weixin.qq.com/pay/unifiedorder';
        $payload = self::arrayToXml($unified);
        $options = [CURLOPT_TIMEOUT => ConfigLoader::getTimeout('curl.default_timeout', 30)];
        if ($this->transport === null) {
            $responseXml = self::curlPost($url, $payload, $options);
        } else {
            $transport = $this->transport;
            $responseXml = (string) $transport($url, $payload, $options);
        }

        $order = self::parseXmlElement($responseXml, 'WxpayNativeService::createCodeUrl');

        if ((string) $order->return_code !== 'SUCCESS') {
            $msg = (string) $order->return_msg;
            Logger::channel('payment')->error("[WxpayNativeService] createCodeUrl 统一下单失败: {$msg}");
            throw new Exception($msg);
        }

        if ((string) $order->result_code !== 'SUCCESS') {
            $errCode = (string) $order->err_code;
            $errMsg  = (string) ($order->err_code_des ?? $errCode);
            Logger::channel('payment')->error("[WxpayNativeService] createCodeUrl 业务失败: {$errMsg}");
            throw new Exception($errMsg);
        }

        if (isset($order->code_url)) {
            return (string) $order->code_url;
        }

        Logger::channel('payment')->error('[WxpayNativeService] createCodeUrl 获取 code_url 失败');
        throw new Exception('获取支付二维码失败');
    }

    private function __clone() {}
    public function __wakeup(): void {}
}

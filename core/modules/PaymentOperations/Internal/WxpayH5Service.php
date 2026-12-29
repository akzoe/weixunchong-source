<?php
/**
 * 微信H5支付服务类（基于 zhifu-h5.php Legacy 逻辑重构）
 *
 * @preserved DO-NOT-MERGE
 * @reason    4 支付方式（H5 / Jsapi / Native / Notify）的合理 OO 分层。
 *            PaymentGatewayFactory 选择单个 adapter，由 adapter 懒加载对应 Service。
 *            合并为单 WxpayService 会破坏此最小依赖模型。
 * @see       core/modules/PaymentOperations/Internal/WxpayBase.php (shared utilities)
 */

require_once __DIR__ . '/WxpayBase.php';

class WxpayH5Service extends WxpayBase
{
    private static $instance = null;

    protected $mchid;
    protected $appid;
    protected $apiKey;

    protected $totalFee;
    protected $outTradeNo;
    protected $orderName;
    protected $notifyUrl;
    protected $returnUrl;
    protected $wapUrl;
    protected $wapName;

    /** @var callable|null */
    private $transport;

    /** @param array<string,mixed>|null $providerConfiguration */
    private function __construct(?callable $transport = null, ?array $providerConfiguration = null)
    {
        $config = $providerConfiguration ?? self::getConfig();
        $this->mchid = $config['MCHID'];
        $this->appid = $config['WECHAT_APP_ID'];
        $this->apiKey = $config['API_KEY'];

        $this->wapUrl = trim((string) ($config['WECHAT_H5_WAP_URL'] ?? '')) ?: 'www.weixunchong.com';
        $this->wapName = trim((string) ($config['WECHAT_H5_WAP_NAME'] ?? '')) ?: '微寻宠';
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

    public function setTotalFee($totalFee) { $this->totalFee = $totalFee; return $this; }
    public function setOutTradeNo($outTradeNo) { $this->outTradeNo = $outTradeNo; return $this; }
    public function setOrderName($orderName) { $this->orderName = $orderName; return $this; }
    public function setNotifyUrl($notifyUrl) { $this->notifyUrl = $notifyUrl; return $this; }
    public function setReturnUrl($returnUrl) { $this->returnUrl = $returnUrl; return $this; }

    /**
     * 创建H5支付URL（对齐 Legacy 逻辑）
     */
    public function createMwebUrl()
    {
        $sceneInfo = json_encode([
            'h5_info' => [
                'type' => 'Wap',
                'wap_url' => $this->wapUrl,
                'wap_name' => $this->wapName,
            ]
        ]);

        $attach = $this->buildAttach();
        $unified = [
            'appid' => $this->appid,
            'attach' => $attach,
            'body' => $this->orderName,
            'mch_id' => $this->mchid,
            'nonce_str' => self::createNonceStr(),
            'notify_url' => $this->notifyUrl,
            'out_trade_no' => $this->outTradeNo,
            'spbill_create_ip' => self::getClientIp(),
            'total_fee' => intval(round(floatval($this->totalFee) * 100)),
            'trade_type' => 'MWEB',
            'scene_info' => $sceneInfo,
            'time_expire' => $this->buildPaymentExpireTime(),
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

        $order = self::parseXmlElement($responseXml, 'WxpayH5Service::createMwebUrl');

        if ($order->return_code != 'SUCCESS') {
            $msg = (string)$order->return_msg;
            Logger::channel('payment')->error("[WxpayH5Service] createMwebUrl 统一下单失败: {$msg}");
            throw new Exception($msg);
        }

        if (isset($order->mweb_url)) {
            $url = (string)$order->mweb_url;
            if ($this->returnUrl) {
                $url .= '&redirect_url=' . urlencode($this->returnUrl);
            }
            return $url;
        }

        if (isset($order->err_code_des)) {
            $errMsg = (string)$order->err_code_des;
            Logger::channel('payment')->error("[WxpayH5Service] createMwebUrl 业务失败: {$errMsg}");
            throw new Exception($errMsg);
        }

        Logger::channel('payment')->error('[WxpayH5Service] createMwebUrl 获取支付链接失败 - 未返回 mweb_url');
        throw new Exception('获取支付链接失败');
    }

    private function __clone() {}
    public function __wakeup(): void {}
}

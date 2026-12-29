<?php
require_once __DIR__ . '/../../Logging/Logger.php';
require_once __DIR__ . '/../../LogPrivacy/LogSanitizer.php';

class AlipayService
{
    private const GATEWAY = 'https://openapi.alipay.com/gateway.do';

    protected $appId;
    protected $charset = 'utf-8';
    protected $returnUrl;
    protected $notifyUrl;
    protected $rsaPrivateKey;
    protected $alipayPublicKey;
    protected $totalFee;
    protected $outTradeNo;
    protected $orderName;
    protected $config;

    // attach 载荷字段（setPhone/setAutoUse/setSpecies/setDraftId 写入，由 buildAttach() 读取）
    protected $phone;
    protected $autoUse;
    protected $species;
    protected $draftId;

    public function __construct()
    {
        $this->loadConfig();
    }

    private function loadConfig()
    {
        $this->config = EnvConfig::all();
        if (!is_array($this->config) || empty($this->config)) {
            Logger::channel('payment')->error('[AlipayService] 配置文件格式错误');
            throw new RuntimeException('支付宝配置文件格式错误');
        }

        $this->appId = $this->config['ALIPAY_APP_ID'] ?? '';
        $this->rsaPrivateKey = $this->config['ALIPAY_PRIVATE_KEY'] ?? '';
        $this->alipayPublicKey = $this->config['ALIPAY_PUBLIC_KEY'] ?? '';
        $this->notifyUrl = $this->config['ALIPAY_NOTIFY_URL'] ?? '';
        $this->returnUrl = $this->config['ALIPAY_RETURN_URL'] ?? '';

        if (empty($this->appId)) {
            Logger::channel('payment')->warning('[AlipayService] ALIPAY_APP_ID 未配置');
        }
    }

    public function setReturnUrl($url)      { $this->returnUrl = $url; return $this; }
    public function setNotifyUrl($url)      { $this->notifyUrl = $url; return $this; }
    public function setTotalFee($fee)       { $this->totalFee = $fee; return $this; }
    public function setOutTradeNo($no)      { $this->outTradeNo = $no; return $this; }
    public function setOrderName($name)     { $this->orderName = $name; return $this; }
    public function setPhone($phone)        { $this->phone = $phone; return $this; }
    public function setAutoUse($autoUse)   { $this->autoUse = (int)$autoUse; return $this; }
    public function setSpecies($species)   { $this->species = $species; return $this; }
    public function setDraftId($draftId)   { $this->draftId = $draftId ? (int)$draftId : null; return $this; }

    public function doWapPay(bool $autoSubmit = true)
    {
        return $this->buildPayForm('alipay.trade.wap.pay', 'QUICK_WAP_WAY', $autoSubmit);
    }

    public function doPagePay(bool $autoSubmit = true)
    {
        return $this->buildPayForm('alipay.trade.page.pay', 'FAST_INSTANT_TRADE_PAY', $autoSubmit);
    }

    private function buildPayForm($method, $productCode, bool $autoSubmit = true)
    {
        $biz = [
            'out_trade_no' => $this->outTradeNo,
            'product_code' => $productCode,
            'total_amount' => number_format((float) $this->totalFee, 2, '.', ''),
            'subject' => $this->orderName,
            'timeout_express' => $this->buildTimeoutExpress(),
        ];
        // 构建 passback_params（URL-encoded 格式，兼容旧 JSON 解析）
        $passbackParts = [];
        if (!empty($this->phone)) {
            $passbackParts['p'] = $this->phone;
        }
        if (!empty($this->autoUse)) {
            $passbackParts['au'] = '1';
        }
        if (!empty($this->species)) {
            $passbackParts['sp'] = strtoupper(mb_substr((string)$this->species, 0, 10));
        }
        if (!empty($this->draftId)) {
            $passbackParts['d'] = (string) $this->draftId;
        }
        if (!empty($passbackParts)) {
            $biz['passback_params'] = urlencode(http_build_query($passbackParts));
        }
        $bizContent = json_encode($biz);

        $params = $this->buildCommonParams($method, $bizContent);
        $params['return_url'] = $this->returnUrl;
        $params['notify_url'] = $this->notifyUrl;
        $params['sign'] = $this->generateSign($params, 'RSA2');

        return $this->buildRequestForm($params, $autoSubmit);
    }

    private function buildTimeoutExpress(): string
    {
        $timeout = (int) EnvConfig::get('PAYMENT_TIMEOUT', ConfigLoader::getTimeout('payment.auto_close_timeout', 300));
        $minutes = (int) ceil(max(60, min(86400, $timeout)) / 60);
        return $minutes . 'm';
    }

    public function verifyNotify(array $params): bool
    {
        if (empty($params['sign']) || empty($params['sign_type'])) {
            Logger::channel('payment')->warning('[AlipayService] verifyNotify 缺少 sign 或 sign_type 参数');
            return false;
        }

        // 1. 验证签名
        $sign = $params['sign'];
        $signType = $params['sign_type'];

        unset($params['sign']);
        unset($params['sign_type']);

        $signContent = $this->getSignContent($params);

        if (!$this->verifySign($signContent, $sign, $signType)) {
            Logger::channel('payment')->warning('[AlipayService] verifyNotify 签名验证失败');
            return false;
        }

        // 2. 验证 app_id 与配置一致，防止跨应用通知攻击
        $notifyAppId = $params['app_id'] ?? '';
        if ($notifyAppId !== $this->appId) {
            Logger::channel('payment')->warning("[AlipayService] verifyNotify app_id 不匹配: 收到 '{$notifyAppId}', 期望 '{$this->appId}'");
            return false;
        }

        return true;
    }
    
    public function doRefund($outTradeNo, $refundNo, $refundAmount, $refundReason = '用户申请退款')
    {
        $bizContent = json_encode([
            'out_trade_no' => $outTradeNo,
            'out_request_no' => $refundNo,
            'refund_amount' => number_format($refundAmount, 2, '.', ''),
            'refund_reason' => $refundReason,
        ], JSON_UNESCAPED_UNICODE);

        $params = $this->buildCommonParams('alipay.trade.refund', $bizContent);
        $params['sign'] = $this->generateSign($params, 'RSA2');

        $response = $this->curlPost($this->getGateway(), http_build_query($params));
        
        if (empty($response)) {
            Logger::channel('payment')->error('[AlipayService] doRefund 请求失败: 空响应 - outTradeNo: ' . LogSanitizer::orderNumber($outTradeNo));
            return ['success' => false, 'message' => '网络请求失败', 'failure_type' => 'unknown'];
        }

        $result = json_decode($response, true);

        if (!$result) {
            Logger::channel('payment')->error("[AlipayService] doRefund JSON 解析失败 - outTradeNo: " . LogSanitizer::orderNumber($outTradeNo) . ", response: {$response}");
            return ['success' => false, 'message' => '响应解析失败', 'failure_type' => 'unknown'];
        }

        // 支付宝签名覆盖响应节点的原始 JSON 字节；解码后重编码会改变转义形式，导致合法响应误判。
        $signedContent = $this->extractRefundResponseContent($response);
        $refundResponse = $signedContent !== null ? json_decode($signedContent, true) : null;

        if (!is_array($refundResponse)) {
            Logger::channel('payment')->error('[AlipayService] doRefund 响应格式错误 - outTradeNo: ' . LogSanitizer::orderNumber($outTradeNo) . ', result: ' . json_encode($result));
            return ['success' => false, 'message' => '响应格式错误', 'failure_type' => 'unknown'];
        }

        if ($refundResponse['code'] !== '10000') {
            $errorMsg = $refundResponse['sub_msg'] ?? $refundResponse['msg'] ?? '退款失败';
            $providerCode = (string) ($refundResponse['code'] ?? '');
            $providerSubCode = (string) ($refundResponse['sub_code'] ?? '');
            Logger::channel('payment')->error("[AlipayService] doRefund 退款失败 - outTradeNo: " . LogSanitizer::orderNumber($outTradeNo) . ", code: {$providerCode}, msg: {$errorMsg}");
            $failureType = $this->refundResponseSignatureMatches($result, $signedContent)
                && $this->isBusinessRefundRejection($refundResponse)
                ? 'business_rejected'
                : 'unknown';

            return [
                'success' => false,
                'message' => $errorMsg,
                'failure_type' => $failureType,
                'provider_code' => $providerCode,
                'provider_sub_code' => $providerSubCode,
            ];
        }

        $responseError = $this->validateRefundGatewayResponse($result, $signedContent, $refundResponse, $outTradeNo, $refundNo, (float) $refundAmount);
        if ($responseError !== null) {
            Logger::channel('payment')->error('[AlipayService] doRefund 响应验证失败 - outTradeNo: ' . LogSanitizer::orderNumber($outTradeNo) . ', reason: ' . $responseError);
            return ['success' => false, 'message' => $responseError, 'failure_type' => 'unknown'];
        }

        $fundChange = strtoupper(trim((string) ($refundResponse['fund_change'] ?? '')));
        $refundFee = isset($refundResponse['refund_fee']) ? (float) $refundResponse['refund_fee'] : 0.0;
        if ($fundChange !== 'Y' && $refundFee <= 0) {
            Logger::channel('payment')->error('[AlipayService] doRefund 缺少退款资金变更凭据 - outTradeNo: ' . LogSanitizer::orderNumber($outTradeNo));
            return ['success' => false, 'message' => '支付宝退款缺少资金变更凭据'];
        }
        
        return [
            'success' => true,
            'message' => '退款成功',
            'refund_id' => $refundResponse['trade_no'] ?? '',
            'buyer_logon_id' => $refundResponse['buyer_logon_id'] ?? '',
            'fund_change' => $refundResponse['fund_change'] ?? '',
        ];
    }

    private function extractRefundResponseContent(string $response): ?string
    {
        $key = '"alipay_trade_refund_response"';
        $keyPos = strpos($response, $key);
        if ($keyPos === false) {
            return null;
        }

        $start = strpos($response, '{', $keyPos + strlen($key));
        if ($start === false) {
            return null;
        }

        $depth = 0;
        $quoted = false;
        $escaped = false;
        $length = strlen($response);
        for ($i = $start; $i < $length; $i++) {
            $char = $response[$i];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }
                continue;
            }

            if ($char === '"') {
                $quoted = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}' && --$depth === 0) {
                return substr($response, $start, $i - $start + 1);
            }
        }

        return null;
    }

    private function refundResponseSignatureMatches(array $result, string $signedContent): bool
    {
        $sign = (string) ($result['sign'] ?? '');
        if ($sign === '') {
            return false;
        }

        return $this->verifySign($signedContent, $sign, (string) ($result['sign_type'] ?? 'RSA2'));
    }

    private function isBusinessRefundRejection(array $refundResponse): bool
    {
        return (string) ($refundResponse['code'] ?? '') === '40004'
            && (string) ($refundResponse['sub_code'] ?? '') === 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL';
    }

    private function validateRefundGatewayResponse(array $result, string $signedContent, array $refundResponse, string $outTradeNo, string $refundNo, float $refundAmount): ?string
    {
        if (!$this->refundResponseSignatureMatches($result, $signedContent)) {
            return empty($result['sign']) ? '支付宝退款响应签名缺失' : '支付宝退款响应签名验证失败';
        }

        if (isset($refundResponse['app_id']) && !hash_equals((string) $this->appId, (string) $refundResponse['app_id'])) {
            return '支付宝退款响应上下文不匹配';
        }
        if (!isset($refundResponse['out_trade_no']) || !hash_equals($outTradeNo, (string) $refundResponse['out_trade_no'])) {
            return '支付宝退款响应上下文不匹配';
        }
        if (isset($refundResponse['out_request_no']) && !hash_equals($refundNo, (string) $refundResponse['out_request_no'])) {
            return '支付宝退款响应上下文不匹配';
        }
        if (!isset($refundResponse['refund_fee']) || !is_numeric($refundResponse['refund_fee'])) {
            return '支付宝退款响应上下文不匹配';
        }

        $expectedFen = (int) round($refundAmount * 100);
        $actualFen = (int) round(((float) $refundResponse['refund_fee']) * 100);
        if ($expectedFen <= 0 || $actualFen !== $expectedFen) {
            return '支付宝退款响应上下文不匹配';
        }

        return null;
    }
    
    private function buildCommonParams($method, $bizContent)
    {
        return [
            'app_id' => $this->appId,
            'method' => $method,
            'format' => 'JSON',
            'charset' => $this->charset,
            'sign_type' => 'RSA2',
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => $bizContent,
        ];
    }

    protected function buildRequestForm($params, bool $autoSubmit = true)
    {
        $sHtml = "<form id='alipaysubmit' name='alipaysubmit' action='" . htmlspecialchars($this->getGateway(), ENT_QUOTES, 'UTF-8') . "?charset=" . $this->charset . "' method='POST'>";
        foreach ($params as $key => $val) {
            if (false === $this->checkEmpty($val)) {
                $sHtml .= "<input type='hidden' name='" . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . "' value='" . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . "'/>";
            }
        }
        $sHtml .= "<input type='submit' value='ok' hidden></form>";
        if ($autoSubmit) {
            $sHtml .= "<script>document.forms['alipaysubmit'].submit();</script>";
        }
        return $sHtml;
    }
    
    private function generateSign($params, $signType = "RSA2")
    {
        return $this->sign($this->getSignContent($params), $signType);
    }
    
    protected function sign($data, $signType = "RSA2")
    {
        $priKey = $this->rsaPrivateKey;
        if (empty($priKey)) {
            Logger::channel('payment')->error('[AlipayService] RSA 私钥为空');
            throw new Exception('支付宝私钥未配置');
        }

        // 自动检测 PKCS#1 / PKCS#8 格式
        if (strpos($priKey, '-----BEGIN') !== false) {
            $res = $priKey;
        } else {
            // 尝试 PKCS#8 格式优先（Alipay 官方默认）
            $res = "-----BEGIN PRIVATE KEY-----\n" .
                wordwrap($priKey, 64, "\n", true) .
                "\n-----END PRIVATE KEY-----";

            if (openssl_pkey_get_private($res) === false) {
                // 降级到 PKCS#1 格式
                $res = "-----BEGIN RSA PRIVATE KEY-----\n" .
                    wordwrap($priKey, 64, "\n", true) .
                    "\n-----END RSA PRIVATE KEY-----";
            }
        }

        $privateKey = openssl_pkey_get_private($res);
        if ($privateKey === false) {
            Logger::channel('payment')->error('[AlipayService] RSA 私钥格式错误: ' . openssl_error_string());
            throw new Exception('私钥格式错误');
        }

        if ("RSA2" == $signType) {
            $result = openssl_sign($data, $sign, $privateKey, OPENSSL_ALGO_SHA256);
        } else {
            $result = openssl_sign($data, $sign, $privateKey);
        }

        if (!$result) {
            Logger::channel('payment')->error('[AlipayService] openssl_sign 失败: ' . openssl_error_string());
            throw new Exception('签名生成失败');
        }

        return base64_encode($sign);
    }
    
    protected function verifySign($data, $sign, $signType = "RSA2")
    {
        $pubKey = $this->alipayPublicKey;
        if (empty($pubKey)) {
            Logger::channel('payment')->error('[AlipayService] 支付宝公钥为空');
            return false;
        }

        $res = "-----BEGIN PUBLIC KEY-----\n" .
            wordwrap($pubKey, 64, "\n", true) .
            "\n-----END PUBLIC KEY-----";

        $publicKey = openssl_pkey_get_public($res);
        if ($publicKey === false) {
            Logger::channel('payment')->error('[AlipayService] 支付宝公钥格式错误: ' . openssl_error_string());
            return false;
        }

        $decodedSign = base64_decode($sign, true);
        if ($decodedSign === false) {
            Logger::channel('payment')->error('[AlipayService] 签名 base64 解码失败');
            return false;
        }

        if ("RSA2" == $signType) {
            $result = openssl_verify($data, $decodedSign, $publicKey, OPENSSL_ALGO_SHA256);
        } else {
            $result = openssl_verify($data, $decodedSign, $publicKey);
        }

        if ($result === -1) {
            Logger::channel('payment')->error('[AlipayService] openssl_verify 错误: ' . openssl_error_string());
            return false;
        }

        return $result === 1;
    }
    
    private function getSignContent($params)
    {
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            if (!$this->checkEmpty($v) && substr($v, 0, 1) !== '@') {
                $parts[] = "{$k}={$v}";
            }
        }
        return implode('&', $parts);
    }
    
    protected function checkEmpty($value)
    {
        return !isset($value) || trim($value) === '';
    }
    
    protected function curlPost($url, $data)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_TIMEOUT, ConfigLoader::getTimeout('curl.default_timeout', 30));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, ConfigLoader::getTimeout('curl.default_connect', 10));
        
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        
        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0) {
            Logger::channel('payment')->error("[AlipayService] curlPost 失败 - URL: {$url}, errno: {$errno}, error: {$error}");
            return false;
        }

        if ($response === false) {
            Logger::channel('payment')->error("[AlipayService] curlPost 返回 false - URL: {$url}");
            return false;
        }

        return $response;
    }

    protected function getGateway(): string
    {
        $gateway = (string) ($this->config['ALIPAY_GATEWAY'] ?? self::GATEWAY);
        if (preg_match('#^https://openapi(-sandbox)?\.alipay\.com/gateway\.do$#', $gateway) !== 1) {
            Logger::channel('payment')->warning('[AlipayService] ALIPAY_GATEWAY 非法，已回退生产网关');
            return self::GATEWAY;
        }
        return $gateway;
    }
}

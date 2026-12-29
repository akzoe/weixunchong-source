<?php
/**
 * 微信支付基类 — 提供共享的工具方法
 *
 * @preserved DO-NOT-MERGE
 * @reason    OO 分层的底座。WxpayH5/Jsapi/Native/NotifyService 四个子类各自 require
 *            此文件。合并到单文件会让基类暴露过多内部方法、单文件突破 1000 行，
 *            违反 SRP。
 * @see       WxpayH5Service.php / ../WxpayJsapiService.php / WxpayNativeService.php / WxpayNotifyService.php
 */

class WxpayBase
{
    protected static $config = null;

    /** attach 载荷字段（子类共用） */
    protected $phone;
    protected $autoUse;
    protected $species;
    protected $draftId;

    public function setPhone($phone)
    {
        $this->phone = $phone;
        return $this;
    }

    public function setAutoUse($autoUse)
    {
        $this->autoUse = (int) $autoUse;
        return $this;
    }

    public function setSpecies($species)
    {
        $this->species = $species;
        return $this;
    }

    public function setDraftId($draftId)
    {
        $this->draftId = $draftId ? (int) $draftId : null;
        return $this;
    }

    protected static function getConfig(): array
    {
        if (self::$config === null) {
            self::$config = EnvConfig::all();
            if (!is_array(self::$config)) {
                self::$config = null;
                Logger::channel('payment')->error('[WxpayBase] 配置文件格式错误');
                throw new RuntimeException('支付配置文件格式错误');
            }
            if (empty(self::$config)) {
                self::$config = null;
                Logger::channel('payment')->error('[WxpayBase] 未加载到支付配置');
                throw new RuntimeException('支付配置文件不存在');
            }
        }
        return self::$config;
    }

    /**
     * 生成密码学安全的随机字符串
     */
    public static function createNonceStr(int $length = 16): string
    {
        $length = max(8, min(64, $length));
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $charsLen = strlen($chars);
        $str = '';
        for ($i = 0; $i < $length; $i++) {
            $str .= $chars[random_int(0, $charsLen - 1)];
        }
        return $str;
    }

    public static function getSign(array $params, string $key): string
    {
        ksort($params);
        $string = self::toUrlParams($params) . '&key=' . $key;
        return strtoupper(md5($string));
    }

    private static function toUrlParams(array $params): string
    {
        $buff = '';
        foreach ($params as $k => $v) {
            if ($k !== 'sign' && $v !== '' && !is_array($v)) {
                $buff .= $k . '=' . $v . '&';
            }
        }
        return trim($buff, '&');
    }

    public static function arrayToXml(array $arr): string
    {
        $xml = '<xml>';
        foreach ($arr as $key => $val) {
            $xml .= is_numeric($val)
                ? '<' . $key . '>' . $val . '</' . $key . '>'
                : '<' . $key . '><![CDATA[' . $val . ']]></' . $key . '>';
        }
        $xml .= '</xml>';
        return $xml;
    }

    /**
     * 解析微信 XML 响应为 SimpleXMLElement（含 PHP 8.0+ 兼容处理）
     * 子类共用：unifiedorder / orderquery 等接口返回 XML 时使用
     *
     * @throws Exception 解析失败时抛出
     */
    protected static function parseXmlElement(string $xml, string $caller): SimpleXMLElement
    {
        if (PHP_VERSION_ID < 80000) {
            libxml_disable_entity_loader(true);
        }
        $result = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        if ($result === false) {
            Logger::channel('payment')->error("[{$caller}] XML 解析失败");
            throw new Exception('XML Parse Error');
        }
        return $result;
    }

    /**
     * XML转数组（PHP 8.0+ 已默认禁用外部实体加载）
     */
    public static function xmlToArray(string $xml): array
    {
        if (empty($xml)) {
            Logger::channel('payment')->warning('[WxpayBase] xmlToArray() 收到空 XML 字符串');
            return [];
        }

        if (PHP_VERSION_ID < 80000) {
            libxml_disable_entity_loader(true);
        }

        $internalErrors = libxml_use_internal_errors(true);
        $result = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($internalErrors);

        if ($result === false) {
            foreach ($errors as $error) {
                Logger::channel('payment')->error('[WxpayBase] XML 解析错误: ' . trim($error->message) . ' (行 ' . $error->line . ')');
            }
            return [];
        }

        $decoded = json_decode(json_encode($result), true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function curlPost(string $url, $postData = '', array $options = []): string
    {
        if (is_array($postData)) {
            $postData = http_build_query($postData);
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        self::applyCurlDefaults($ch, $options);

        $data = curl_exec($ch);
        self::checkCurlResult($ch, $url, 'curlPost');

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            Logger::channel('payment')->warning("[WxpayBase] curlPost HTTP 异常 - URL: {$url}, HTTP Code: {$httpCode}");
        }

        return $data;
    }

    /**
     * 设置 cURL 公共选项（超时 + SSL 验证）
     */
    private static function applyCurlDefaults($ch, array $options): void
    {
        curl_setopt($ch, CURLOPT_TIMEOUT, ConfigLoader::getTimeout('curl.wxpay_base_timeout', 15));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, ConfigLoader::getTimeout('curl.wxpay_base_connect', 10));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        if (!empty($options)) {
            curl_setopt_array($ch, $options);
        }
    }

    /**
     * 检查 cURL 执行结果，失败则抛异常
     */
    private static function checkCurlResult($ch, string $url, string $method): void
    {
        $errno = curl_errno($ch);
        if ($errno !== 0) {
            $error = curl_error($ch);
            curl_close($ch);
            Logger::channel('payment')->error("[WxpayBase] {$method} 失败 - URL: {$url}, errno: {$errno}, error: {$error}");
            throw new Exception("cURL请求失败: {$error} (错误码: {$errno})");
        }
    }

    /**
     * 获取客户端IP（优先 REMOTE_ADDR，仅受信任代理时读取 X-Forwarded-For）
     */
    public static function getClientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $config = self::getConfig();
        $trustedProxies = $config['TRUSTED_PROXIES'] ?? [];

        if (!empty($trustedProxies) && in_array($ip, $trustedProxies)) {
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $clientIp = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
                if (filter_var($clientIp, FILTER_VALIDATE_IP)) {
                    $ip = $clientIp;
                }
            }
        }

        return $ip;
    }

    /**
     * 构建支付 attach 字符串（URL-encoded 格式，≤128 字节）
     * 子类需定义 $this->phone / $this->autoUse / $this->species / $this->draftId 属性
     */
    protected function buildAttach(): string
    {
        $params = [];
        if (!empty($this->phone)) {
            $params['p'] = $this->phone;
        }
        if (!empty($this->autoUse)) {
            $params['au'] = '1';
        }
        if (!empty($this->species)) {
            $params['sp'] = strtoupper(mb_substr((string)$this->species, 0, 10));
        }
        if (!empty($this->draftId)) {
            $params['d'] = (int)$this->draftId;
        }
        return !empty($params) ? http_build_query($params) : 'pay';
    }

    protected function buildPaymentExpireTime(): string
    {
        $timeout = (int) EnvConfig::get('PAYMENT_TIMEOUT', ConfigLoader::getTimeout('payment.auto_close_timeout', 300));
        $timeout = max(60, min(86400, $timeout));
        return date('YmdHis', time() + $timeout);
    }

}

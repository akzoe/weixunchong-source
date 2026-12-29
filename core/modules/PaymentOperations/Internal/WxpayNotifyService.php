<?php
/**
 * 微信支付回调验证服务类（V2/V3）
 *
 * @preserved DO-NOT-MERGE
 * @reason    4 支付方式（H5 / Jsapi / Native / Notify）的合理 OO 分层。
 *            WechatNotifyHandler 依赖此类做 V2/V3 签名验证与 XML 解析。
 *            合并为单 WxpayService 会让 317 行验签逻辑混入业务类，违反 SRP。
 * @see       core/modules/PaymentOperations/WechatNotifyHandler.php
 */

require_once __DIR__ . '/WxpayBase.php';

class WxpayNotifyService extends WxpayBase
{
    private static $instances = [];

    protected $version;
    protected $mchid;
    protected $appid;
    protected $apiKey;
    protected $apiV3Key;
    protected $publicKeyPath;
    protected $publicKey;
    private $rawBody = null;
    private $v3Replay = false;
    private string $v3ReplayFile = '';
    private $v2Replay = false;
    private string $v2ReplayFile = '';

    private function __construct($version = 'v3')
    {
        $this->version = $version;
        $config = self::getConfig();

        $this->mchid = $config['MCHID'];
        $this->appid = $config['WECHAT_APP_ID'];
        $this->apiKey = $config['API_KEY'];
        $this->apiV3Key = $config['API_V3_KEY'];
        $this->publicKeyPath = $config['WECHAT_PLATFORM_PUBLIC_KEY_PATH'] ?? '';
    }

    /** @return WxpayNotifyService */
    public static function getInstance($version = 'v3')
    {
        if (!isset(self::$instances[$version])) {
            self::$instances[$version] = new self($version);
        }
        return self::$instances[$version];
    }

    private function getRawBody(): string
    {
        if ($this->rawBody === null) {
            $this->rawBody = file_get_contents('php://input');
        }
        return $this->rawBody;
    }

    /** @return bool */
    public function validate()
    {
        return $this->version === 'v3' ? $this->validateV3() : $this->validateV2();
    }

    public static function isTimestampDriftAllowed(int $timestamp, int $now): bool
    {
        return abs($now - $timestamp) <= 60;
    }

    public function isReplay(): bool
    {
        return $this->v3Replay || $this->v2Replay;
    }

    /** @return bool */
    private function validateV3()
    {
        $this->v3Replay = false;
        $serialNo = $this->getHeader('Wechatpay-Serial');
        $sign = $this->getHeader('Wechatpay-Signature');
        $timestamp = $this->getHeader('Wechatpay-Timestamp');
        $nonce = $this->getHeader('Wechatpay-Nonce');

        if (!isset($serialNo, $sign, $timestamp, $nonce)) {
            return false;
        }

        $timestampInt = (int) $timestamp;
        if (!self::isTimestampDriftAllowed($timestampInt, time())) {
            $drift = abs(time() - $timestampInt);
            Logger::channel('payment')->error("[WxpayNotifyService] 回调时间戳超出允许范围 (偏差: {$drift}s, 允许: 60s)");
            return false;
        }

        $body = $this->getRawBody();
        $message = "$timestamp\n$nonce\n$body\n";

        $certificatePath = $this->resolveCertificatePath($this->publicKeyPath);
        if ($certificatePath === '') {
            Logger::channel('payment')->error('[WxpayNotifyService] 未配置微信支付平台公钥路径');
            return false;
        }

        if (!file_exists($certificatePath)) {
            Logger::channel('payment')->error("[WxpayNotifyService] 公钥证书不存在: $certificatePath");
            return false;
        }

        $certificate = openssl_x509_read(file_get_contents($certificatePath));
        if (!$certificate) {
            Logger::channel('payment')->error("[WxpayNotifyService] 读取公钥证书失败: $certificatePath");
            return false;
        }

        if ($serialNo !== $this->parseSerialNo($certificate)) {
            Logger::channel('payment')->error('[WxpayNotifyService] 证书序列号不匹配');
            return false;
        }

        $this->publicKey = openssl_get_publickey($certificate);
        if (!$this->verify($message, $sign)) {
            return false;
        }

        $this->v3Replay = $this->isKnownV3Replay($nonce, $body);
        return true;
    }

    public function markV3ReplayProcessed(): void
    {
        if ($this->version === 'v2') {
            $this->markV2ReplayProcessed();
            return;
        }
        if ($this->version !== 'v3' || $this->v3Replay || $this->v3ReplayFile === '') {
            return;
        }

        $fp = @fopen($this->v3ReplayFile, 'x');
        if ($fp === false) {
            return;
        }
        fwrite($fp, (string) time());
        fclose($fp);
    }

    private function markV2ReplayProcessed(): void
    {
        if ($this->v2Replay || $this->v2ReplayFile === '') {
            return;
        }

        $fp = @fopen($this->v2ReplayFile, 'x');
        if ($fp === false) {
            return;
        }
        fwrite($fp, (string) time());
        fclose($fp);
    }

    private function isKnownV3Replay(string $nonce, string $body): bool
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 4);
        $dir = $root . '/tmp/wxpay_notify_replay';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            Logger::channel('payment')->warning('[WxpayNotifyService] replay 缓存目录不可写');
            return false;
        }

        $now = time();
    $this->maybePruneV3ReplayDir($dir, $now);
        $this->v3ReplayFile = $dir . '/' . hash('sha256', $nonce . "\n" . $body) . '.seen';
        if (is_file($this->v3ReplayFile)) {
            $mtime = (int) (@filemtime($this->v3ReplayFile) ?: 0);
            if ($mtime >= $now - 300) {
                return true;
            }
            @unlink($this->v3ReplayFile);
        }

        return false;
    }

    private function maybePruneV3ReplayDir(string $dir, int $now): void
    {
        try {
            if (random_int(1, 100) !== 1) {
                return;
            }
        } catch (Exception $e) {
            return;
        }
        $this->pruneV3ReplayDir($dir, $now);
    }

    private function pruneV3ReplayDir(string $dir, int $now, int $limit = 200): void
    {
        $files = glob($dir . '/*.seen') ?: [];
        $checked = 0;
        foreach ($files as $file) {
            if ($checked >= $limit) {
                break;
            }
            $checked++;
            $mtime = (int) (@filemtime($file) ?: 0);
            if ($mtime > 0 && $mtime < $now - 300) {
                @unlink($file);
            }
        }
    }

    private function isKnownV2Replay(array $postData): bool
    {
        $transactionId = trim((string) ($postData['transaction_id'] ?? ''));
        $outTradeNo = trim((string) ($postData['out_trade_no'] ?? ''));
        $sign = trim((string) ($postData['sign'] ?? ''));
        if (($transactionId === '' && $outTradeNo === '') || $sign === '') {
            return false;
        }

        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 4);
        $dir = $root . '/tmp/wxpay_notify_v2_replay';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            Logger::channel('payment')->warning('[WxpayNotifyService] V2 replay 缓存目录不可写');
            return false;
        }

        $now = time();
        $this->maybePruneV2ReplayDir($dir, $now);
        $this->v2ReplayFile = $dir . '/' . hash('sha256', $transactionId . "\n" . $outTradeNo . "\n" . $sign) . '.seen';
        if (is_file($this->v2ReplayFile)) {
            $mtime = (int) (@filemtime($this->v2ReplayFile) ?: 0);
            if ($mtime >= $now - 300) {
                return true;
            }
            @unlink($this->v2ReplayFile);
        }

        return false;
    }

    private function maybePruneV2ReplayDir(string $dir, int $now): void
    {
        try {
            if (random_int(1, 100) !== 1) {
                return;
            }
        } catch (Exception $e) {
            return;
        }
        $this->pruneV3ReplayDir($dir, $now);
    }

    /** @return bool */
    private function validateV2()
    {
        $this->v2Replay = false;
        $postStr = $this->getRawBody();
        if (empty($postStr)) {
            Logger::channel('payment')->error('[WxpayNotifyService] V2 validate 收到空请求体');
            return false;
        }

        $postData = self::xmlToArray($postStr);
        if (empty($postData)) {
            Logger::channel('payment')->error('[WxpayNotifyService] V2 validate XML 解析失败');
            return false;
        }

        if (!$this->verifyV2Sign($postData)) {
            Logger::channel('payment')->error('[WxpayNotifyService] V2 回调签名验证失败');
            return false;
        }

        $this->v2Replay = $this->isKnownV2Replay($postData);
        return true;
    }

    /** @return array|false */
    public function notify()
    {
        return $this->version === 'v3' ? $this->notifyV3() : $this->notifyV2();
    }

    /** @return array|false */
    private function notifyV3()
    {
        $postStr = $this->getRawBody();
        $postData = json_decode($postStr, true);

        if (!isset($postData['resource'])) {
            return false;
        }

        $data = $this->decryptToString(
            $postData['resource']['associated_data'],
            $postData['resource']['nonce'],
            $postData['resource']['ciphertext']
        );
        $data = json_decode($data, true);
        return is_array($data) ? $data : false;
    }

    /** @return array|false */
    private function notifyV2()
    {
        $postStr = $this->getRawBody();
        if (empty($postStr)) {
            return false;
        }

        $postData = self::xmlToArray($postStr);
        return !empty($postData) ? $postData : false;
    }

    /** @return bool */
    private function verifyV2Sign($data)
    {
        if (!isset($data['sign'])) {
            return false;
        }

        $sign = $data['sign'];
        unset($data['sign']);

        $calculatedSign = self::getSign($data, $this->apiKey);
        return hash_equals($calculatedSign, $sign);
    }

    /** @return string|array|null */
    private function getHeader($key = '')
    {
        $headers = [];
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
        } else {
            foreach ($_SERVER as $name => $value) {
                if (substr($name, 0, 5) === 'HTTP_') {
                    $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
                    $headers[$name] = $value;
                }
            }
        }

        if (!$key) {
            return $headers;
        }

        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, $key) === 0) {
                return $value;
            }
        }

        return null;
    }

    private function resolveCertificatePath($path)
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }

        // 单引号字面量中 [\\/] 实际生成正则 [\/]（仅匹配 /）；
        // 需要 [\\\\/] 才能让正则引擎同时匹配 \ 与 / 两种分隔符。
        if (preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
            return $path;
        }

        $documentRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');

        if (strpos($path, '/') === 0) {
            if (strpos($path, '/app/') === 0 && $documentRoot !== '') {
                return $documentRoot . $path;
            }
            return $path;
        }

        if ($documentRoot === '') {
            return $path;
        }

        return $documentRoot . '/' . ltrim($path, '/\\');
    }

    /** @return bool */
    private function verify($message, $signature)
    {
        if (!$this->publicKey) {
            return false;
        }
        if (!in_array('sha256WithRSAEncryption', openssl_get_md_methods(true))) {
            Logger::channel('payment')->error('[WxpayNotifyService] 当前 PHP 环境不支持 SHA256withRSA');
            return false;
        }
        $signature = base64_decode($signature);
        $result = openssl_verify($message, $signature, $this->publicKey, 'sha256WithRSAEncryption');
        if ($result === -1) {
            Logger::channel('payment')->error('[WxpayNotifyService] openssl_verify 内部错误: ' . openssl_error_string());
            return false;
        }
        return $result === 1;
    }

    /** @return string */
    private function parseSerialNo($certificate)
    {
        $info = openssl_x509_parse($certificate);
        if (!isset($info['serialNumber']) && !isset($info['serialNumberHex'])) {
            Logger::channel('payment')->error('[WxpayNotifyService] parseSerialNo 证书格式错误 - 缺少序列号字段');
            throw new Exception('证书格式错误');
        }

        if (isset($info['serialNumberHex'])) {
            return strtoupper($info['serialNumberHex']);
        }

        if (strtolower(substr($info['serialNumber'], 0, 2)) === '0x') {
            return strtoupper(substr($info['serialNumber'], 2));
        }

        $value = $info['serialNumber'];
        $serialNo = '';
        $hexChars = '0123456789ABCDEF';
        while ($value !== '0') {
            $serialNo = $hexChars[(int) bcmod($value, '16')] . $serialNo;
            $value = bcdiv($value, '16', 0);
        }
        return $serialNo;
    }

    /** @return string|false */
    public function decryptToString($associatedData, $nonceStr, $ciphertext)
    {
        $ciphertext = base64_decode($ciphertext);
        if (strlen($ciphertext) <= 16) {
            return false;
        }

        // ext-sodium (PHP >= 7.2)
        if (function_exists('sodium_crypto_aead_aes256gcm_is_available') &&
            sodium_crypto_aead_aes256gcm_is_available()) {
            return sodium_crypto_aead_aes256gcm_decrypt($ciphertext, $associatedData, $nonceStr, $this->apiV3Key);
        }

        // ext-libsodium
        if (function_exists('\Sodium\crypto_aead_aes256gcm_is_available') &&
            \Sodium\crypto_aead_aes256gcm_is_available()) {
            return \Sodium\crypto_aead_aes256gcm_decrypt($ciphertext, $associatedData, $nonceStr, $this->apiV3Key);
        }

        // openssl (PHP >= 7.1)
        if (PHP_VERSION_ID >= 70100 && in_array('aes-256-gcm', openssl_get_cipher_methods())) {
            $ctext = substr($ciphertext, 0, -16);
            $authTag = substr($ciphertext, -16);
            return openssl_decrypt($ctext, 'aes-256-gcm', $this->apiV3Key, OPENSSL_RAW_DATA, $nonceStr,
                $authTag, $associatedData);
        }

        Logger::channel('payment')->error('[WxpayNotifyService] decryptToString 失败 - 当前环境不支持 AEAD_AES_256_GCM');
        throw new Exception('AEAD_AES_256_GCM需要PHP 7.1以上或者安装libsodium-php');
    }

    public function success()
    {
        if ($this->version === 'v3') {
            echo json_encode(['code' => 'SUCCESS', 'message' => '成功']);
        } else {
            echo '<xml><return_code><![CDATA[SUCCESS]]></return_code><return_msg><![CDATA[OK]]></return_msg></xml>';
        }
    }

    public function fail($message = '失败')
    {
        if ($this->version === 'v3') {
            echo json_encode(['code' => 'FAIL', 'message' => $message]);
        } else {
            echo '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[' . $message . ']]></return_msg></xml>';
        }
    }
}

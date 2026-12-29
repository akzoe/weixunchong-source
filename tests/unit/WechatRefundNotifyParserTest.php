<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/WechatRefundNotifyParser.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';

/**
 * WechatRefundNotifyParser 单测
 *
 * 目的：守护微信退款回调 V2/V3 验签、解密与规范化路径。
 * 覆盖：
 *  - V2 SUCCESS 报文能提取 out_refund_no / refund_status / transaction_id
 *  - V2 req_info 密钥或签名错误时 fail closed
 *  - V3 有效签名可解密并规范化，错误签名返回 null
 *  - 空请求体返回 null
 *  - 顶层 return_code != SUCCESS 返回 null
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WechatRefundNotifyParserTest extends TestCase
{
    private const API_KEY = 'test_wechat_api_key_32bytes_xxxxxx';
    private const API_V3_KEY = 'test_refund_v3_key_32_bytes_xxxx';

    private array $previousEnvConfig = [];
    private array $previousServer = [];

    /** @var array<int,string> */
    private array $fixtureFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$key]);
            }
        }
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        $_SERVER = $this->previousServer;
        foreach ($this->fixtureFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    private static function encryptReqInfo(string $plainXml, string $apiKey): string
    {
        $cipher = openssl_encrypt(
            $plainXml,
            'aes-256-ecb',
            md5($apiKey),
            OPENSSL_RAW_DATA
        );
        return base64_encode($cipher);
    }

    private static function buildV2Body(string $reqInfoB64, ?string $apiKey = null): string
    {
        $data = [
            'return_code' => 'SUCCESS',
            'appid' => 'wxtest',
            'mch_id' => '1900000000',
            'nonce_str' => 'abc123',
            'req_info' => $reqInfoB64,
        ];

        if ($apiKey !== null) {
            // 计算签名：按 key 排序后拼接 k1=v1&k2=v2&key=API_KEY，MD5 后转大写
            ksort($data);
            $signStr = '';
            foreach ($data as $k => $v) {
                if ($v !== '' && !is_array($v)) {
                    $signStr .= $k . '=' . $v . '&';
                }
            }
            $signStr .= 'key=' . $apiKey;
            $data['sign'] = strtoupper(md5($signStr));
        }

        $xml = '<xml>';
        foreach ($data as $k => $v) {
            $xml .= '<' . $k . '><![CDATA[' . $v . ']]></' . $k . '>';
        }
        $xml .= '</xml>';
        return $xml;
    }

    public function testParseV2SuccessExtractsKeyFields(): void
    {
        $plain = '<root>'
            . '<out_refund_no>RF20260506001</out_refund_no>'
            . '<refund_status>SUCCESS</refund_status>'
            . '<transaction_id>420000123420260506</transaction_id>'
            . '<out_trade_no>OUT_20260506001</out_trade_no>'
            . '<refund_id>50302712342026050601</refund_id>'
            . '</root>';

        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);
        $body = self::buildV2Body($reqInfo, self::API_KEY);

        $result = WechatRefundNotifyParser::parseV2($body, self::API_KEY);

        self::assertIsArray($result);
        self::assertSame('RF20260506001', $result['out_refund_no']);
        self::assertSame('SUCCESS', $result['refund_status']);
        self::assertSame('420000123420260506', $result['transaction_id']);
        self::assertSame('OUT_20260506001', $result['out_trade_no']);
        self::assertSame('50302712342026050601', $result['refund_id']);
    }

    /**
     * CRITICAL-02 测试：无效签名回调必须被拒绝
     */
    public function testV2RefundRejectsInvalidSignature(): void
    {
        $plain = '<root><out_refund_no>RF_ATTACK</out_refund_no><refund_status>SUCCESS</refund_status></root>';
        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);

        // 构建带伪造签名的回调（不使用正确的 API_KEY 签名）
        $body = '<xml>'
            . '<return_code><![CDATA[SUCCESS]]></return_code>'
            . '<appid><![CDATA[wxtest]]></appid>'
            . '<mch_id><![CDATA[1900000000]]></mch_id>'
            . '<nonce_str><![CDATA[abc123]]></nonce_str>'
            . '<req_info><![CDATA[' . $reqInfo . ']]></req_info>'
            . '<sign><![CDATA[FAKE_SIGNATURE_1234567890ABCDEF]]></sign>'
            . '</xml>';

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('微信退款回调签名验证失败');

        WechatRefundNotifyParser::parseV2($body, self::API_KEY);
    }

    /**
     * CRITICAL-02 测试：有效签名回调必须被接受
     */
    public function testV2RefundAcceptsValidSignature(): void
    {
        $plain = '<root><out_refund_no>RF_VALID</out_refund_no><refund_status>SUCCESS</refund_status></root>';
        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);
        $body = self::buildV2Body($reqInfo, self::API_KEY);

        $result = WechatRefundNotifyParser::parseV2($body, self::API_KEY);

        self::assertIsArray($result);
        self::assertSame('RF_VALID', $result['out_refund_no']);
        self::assertSame('SUCCESS', $result['refund_status']);
    }

    public function testParseV2WithWrongKeyReturnsNull(): void
    {
        $plain = '<root><out_refund_no>RF1</out_refund_no><refund_status>SUCCESS</refund_status></root>';
        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);
        $body = self::buildV2Body($reqInfo, self::API_KEY);

        // 使用错误的 API_KEY 验证签名，应该抛异常而不是返回 null
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('微信退款回调签名验证失败');

        WechatRefundNotifyParser::parseV2($body, 'wrong_api_key_xxxxxxxxxxxxxxxxxx');
    }

    public function testParseV2WithMissingReqInfoReturnsNull(): void
    {
        $body = '<xml><return_code><![CDATA[SUCCESS]]></return_code></xml>';
        self::assertNull(WechatRefundNotifyParser::parseV2($body, self::API_KEY));
    }

    public function testParseV2RejectsNonBase64ReqInfo(): void
    {
        $body = self::buildV2Body('!!!not-base64!!!', self::API_KEY);
        self::assertNull(WechatRefundNotifyParser::parseV2($body, self::API_KEY));
    }

    public function testParseV2RejectsUndecryptableReqInfo(): void
    {
        // 合法 base64 但无法被 AES-256-ECB 解密（签名仍合法，验证的是解密分支本身）
        $reqInfo = base64_encode('garbage-cipher-text-not-aes-256');
        $body = self::buildV2Body($reqInfo, self::API_KEY);
        self::assertNull(WechatRefundNotifyParser::parseV2($body, self::API_KEY));
    }

    public function testV2SignatureIsComputedOverSortedKeys(): void
    {
        $plain = '<root><out_refund_no>RF_SORT</out_refund_no><refund_status>SUCCESS</refund_status></root>';
        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);

        // XML 字段按非字典序输出；协议签名必须按 key 排序计算
        $data = [
            'req_info' => $reqInfo,
            'return_code' => 'SUCCESS',
            'nonce_str' => 'abc123',
            'mch_id' => '1900000000',
            'appid' => 'wxtest',
        ];
        $body = self::buildV2BodyFromOrderedData($data, self::API_KEY);

        $result = WechatRefundNotifyParser::parseV2($body, self::API_KEY);

        self::assertIsArray($result);
        self::assertSame('RF_SORT', $result['out_refund_no']);
    }

    public function testV2SignatureSkipsEmptyValueFields(): void
    {
        $plain = '<root><out_refund_no>RF_EMPTY</out_refund_no><refund_status>SUCCESS</refund_status></root>';
        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);

        // 空值字段不参与签名拼接（协议行为）
        $data = [
            'return_code' => 'SUCCESS',
            'appid' => 'wxtest',
            'mch_id' => '1900000000',
            'nonce_str' => 'abc123',
            'req_info' => $reqInfo,
            'err_code_des' => '',
        ];
        $body = self::buildV2BodyFromOrderedData($data, self::API_KEY);

        $result = WechatRefundNotifyParser::parseV2($body, self::API_KEY);

        self::assertIsArray($result);
        self::assertSame('RF_EMPTY', $result['out_refund_no']);
    }

    /** @param array<string,string> $data 按键序输出 XML，签名始终按排序键计算 */
    private static function buildV2BodyFromOrderedData(array $data, string $apiKey): string
    {
        $signed = $data;
        ksort($signed);
        $signStr = '';
        foreach ($signed as $k => $v) {
            if ($v !== '' && !is_array($v)) {
                $signStr .= $k . '=' . $v . '&';
            }
        }
        $signStr .= 'key=' . $apiKey;
        $data['sign'] = strtoupper(md5($signStr));

        $xml = '<xml>';
        foreach ($data as $k => $v) {
            $xml .= '<' . $k . '><![CDATA[' . $v . ']]></' . $k . '>';
        }
        return $xml . '</xml>';
    }

    public function testParseV2WithNonSuccessReturnCodeReturnsNull(): void
    {
        $body = '<xml><return_code><![CDATA[FAIL]]></return_code><req_info>xxx</req_info></xml>';
        self::assertNull(WechatRefundNotifyParser::parseV2($body, self::API_KEY));
    }

    public function testParseEmptyBodyReturnsNull(): void
    {
        self::assertNull(WechatRefundNotifyParser::parse(''));
    }

    public function testMalformedOuterXmlFailsClosedAndKeepsParseErrorObservable(): void
    {
        $log = $this->capturePaymentLog(static function (): void {
            self::assertNull(WechatRefundNotifyParser::parseV2('<xml><return_code>', self::API_KEY));
        }, 'outer');

        self::assertStringContainsString('[ERROR][payment]', $log);
        self::assertStringContainsString('XML 解析错误:', $log);
        self::assertStringContainsString('(行 1)', $log);
        self::assertStringNotContainsString('<xml><return_code>', $log);
    }

    public function testMalformedDecryptedInnerXmlFailsClosedAndKeepsParseErrorObservable(): void
    {
        $body = self::buildV2Body(
            self::encryptReqInfo('<root><out_refund_no>', self::API_KEY),
            self::API_KEY
        );
        $log = $this->capturePaymentLog(static function () use ($body): void {
            self::assertNull(WechatRefundNotifyParser::parseV2($body, self::API_KEY));
        }, 'inner');

        self::assertStringContainsString('[ERROR][payment]', $log);
        self::assertStringContainsString('XML 解析错误:', $log);
        self::assertStringContainsString('(行 1)', $log);
        self::assertStringNotContainsString('<root><out_refund_no>', $log);
    }

    public function testParseV3ValidSignatureDecryptsAndNormalizesThroughRoot(): void
    {
        $body = $this->configureV3Request([
            'out_refund_no' => 'RF_V3_VALID',
            'refund_status' => 'SUCCESS',
            'transaction_id' => 'WX_V3_TRANSACTION',
            'out_trade_no' => 'WXC_V3_ORDER',
            'refund_id' => 'WX_V3_REFUND',
            'ignored_provider_field' => 'not part of the root result',
        ]);

        $result = $this->parseWithInput($body);

        self::assertSame([
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_V3_VALID',
            'out_trade_no' => 'WXC_V3_ORDER',
            'transaction_id' => 'WX_V3_TRANSACTION',
            'refund_id' => 'WX_V3_REFUND',
        ], $result);
    }

    public function testParseV3InvalidSignatureFailsClosedThroughRoot(): void
    {
        $body = $this->configureV3Request([
            'out_refund_no' => 'RF_V3_INVALID',
            'refund_status' => 'SUCCESS',
        ]);
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = 'invalid-signature';

        self::assertNull($this->parseWithInput($body));
    }

    public function testParseV3RawBodySeamKeepsFailClosedConfigContract(): void
    {
        EnvConfig::setForTesting([]);
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = 'present';
        $_SERVER['HTTP_WECHATPAY_SERIAL'] = 'present';
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = (string) time();
        $_SERVER['HTTP_WECHATPAY_NONCE'] = 'present';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('支付配置文件不存在');

        $this->parseWithInput('{}');
    }

    public function testParseV3RemainsPublicEntryPoint(): void
    {
        // parseV3 是公共入口（WechatNotifyHandler 直接调用）；收窄可见性会让调用方 fatal。
        $this->configureV3Request([
            'out_refund_no' => 'RF_V3_ENTRY',
            'refund_status' => 'SUCCESS',
        ]);
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = 'not-a-valid-signature';
        self::assertNull(WechatRefundNotifyParser::parseV3());
    }

    public function testV3NumericFieldsNormalizeToStrings(): void
    {
        // V3 JSON 解密可给出 int 金额；normalize 契约必须输出 string 标量供下游比较。
        $body = $this->configureV3Request([
            'out_refund_no' => 'RF_V3_NUM',
            'refund_status' => 'SUCCESS',
            'refund_fee' => 5000,
            'total_fee' => 13800,
        ]);

        $result = $this->parseWithInput($body);

        self::assertSame('5000', $result['refund_fee'] ?? null);
        self::assertSame('13800', $result['total_fee'] ?? null);
    }

    public function testXmlErrorQueueIsClearedAndInternalErrorFlagRestored(): void
    {
        libxml_use_internal_errors(false);
        libxml_clear_errors();
        try {
            self::assertNull(WechatRefundNotifyParser::parseV2('<xml><return_code>', self::API_KEY));
            self::assertSame([], libxml_get_errors(), 'libxml error queue must be drained after parse');
            self::assertFalse(
                libxml_use_internal_errors(),
                'libxml internal error flag must be restored to the caller state'
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
        }
    }

    public function testParseDispatchesToV2WhenNoWechatpayHeaderPresent(): void
    {
        unset($_SERVER['HTTP_WECHATPAY_SIGNATURE']);

        $plain = '<root><out_refund_no>RF_DISPATCH</out_refund_no><refund_status>CHANGE</refund_status></root>';
        $reqInfo = self::encryptReqInfo($plain, self::API_KEY);
        $body = self::buildV2Body($reqInfo, self::API_KEY);

        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, ['API_KEY' => self::API_KEY]));

        $result = $this->parseWithInput($body);

        self::assertIsArray($result);
        self::assertSame('RF_DISPATCH', $result['out_refund_no']);
        self::assertSame('CHANGE', $result['refund_status']);
    }

    /** @param callable():void $callback */
    private function capturePaymentLog(callable $callback, string $suffix): string
    {
        $directory = APP_ROOT . '/tmp/wechat-refund-xml-log-' . $suffix . '-' . bin2hex(random_bytes(4));
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        Logger::reset();
        Logger::setLogDir($directory);
        try {
            $callback();
            $path = $directory . '/payment.log';
            return is_file($path) ? (string) file_get_contents($path) : '';
        } finally {
            Logger::reset();
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    private function parseWithInput(string $body): ?array
    {
        return PhpInputFixture::withBody($body, static function () use ($body): ?array {
            return WechatRefundNotifyParser::parse($body);
        });
    }

    /** @param array<string,string> $payload */
    private function configureV3Request(array $payload): string
    {
        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($private);
        $csr = openssl_csr_new(['commonName' => 'wechat-refund-v3-fixture'], $private, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $private, 1, ['digest_alg' => 'sha256'], 24680);
        self::assertNotFalse($certificate);

        openssl_pkey_export($private, $privateKey);
        openssl_x509_export($certificate, $certificatePem);
        $certificatePath = APP_ROOT . '/tmp/wechat-refund-v3-' . bin2hex(random_bytes(4)) . '.pem';
        if (!is_dir(dirname($certificatePath))) {
            mkdir(dirname($certificatePath), 0755, true);
        }
        file_put_contents($certificatePath, $certificatePem);
        $this->fixtureFiles[] = $certificatePath;

        $certificateInfo = openssl_x509_parse($certificatePem);
        self::assertIsArray($certificateInfo);
        $serial = strtoupper((string) ($certificateInfo['serialNumberHex'] ?? ''));
        self::assertNotSame('', $serial);

        $associatedData = 'refund';
        $resourceNonce = 'refundnonce1';
        $plain = json_encode($payload, JSON_UNESCAPED_SLASHES);
        self::assertIsString($plain);
        $ciphertext = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            self::API_V3_KEY,
            OPENSSL_RAW_DATA,
            $resourceNonce,
            $tag,
            $associatedData
        );
        self::assertNotFalse($ciphertext);
        $body = json_encode([
            'id' => 'refund-fixture-' . bin2hex(random_bytes(4)),
            'resource' => [
                'associated_data' => $associatedData,
                'nonce' => $resourceNonce,
                'ciphertext' => base64_encode($ciphertext . $tag),
            ],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($body);

        $timestamp = (string) time();
        $headerNonce = 'refund-header-' . bin2hex(random_bytes(4));
        $signed = $timestamp . "\n" . $headerNonce . "\n" . $body . "\n";
        self::assertTrue(openssl_sign($signed, $signature, $privateKey, OPENSSL_ALGO_SHA256));

        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'refund-v3-mch',
            'WECHAT_APP_ID' => 'refund-v3-app',
            'API_KEY' => self::API_KEY,
            'API_V3_KEY' => self::API_V3_KEY,
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => $certificatePath,
        ]));
        $_SERVER['HTTP_WECHATPAY_SERIAL'] = $serial;
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = base64_encode($signature);
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = $timestamp;
        $_SERVER['HTTP_WECHATPAY_NONCE'] = $headerNonce;

        return $body;
    }
}

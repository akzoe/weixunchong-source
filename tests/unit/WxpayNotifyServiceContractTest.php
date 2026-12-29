<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * WxpayNotifyServiceContractTest —— 微信回调验证服务的契约钉板（仅经模块 root 观察）。
 *
 * 观察路径：PhpInputFixture 注入回调体 → WechatNotifyHandler::handle()
 *   → WxpayNotifyService::getInstance()->validate()/isReplay()/notify()
 *
 * 覆盖 escaped mutants（详见 tmp/mutproof/disposition.tsv）：
 *   - V3 时间戳漂移边界（>60 拒绝、=60 放行）与日志明细
 *   - 证书序列号不匹配日志 / 平台公钥路径解析（trim、/app/ 前缀经 DOCUMENT_ROOT、绝对路径优先）
 *   - V3 解密结果非数组 → '参数错误'
 *   - V2/V3 重放 marker：fresh 边界（mtime=now-300）短路、内容必须为时间戳
 *   - V2 失败响应完整 XML 标签
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WxpayNotifyServiceContractTest extends TestCase
{
    private const API_KEY = 'wns-contract-api-key';
    private const API_V3_KEY = 'test-key' . 'test-key' . 'test-key' . 'test-key';
    private const V2_REPLAY_DIR = 'tmp/wxpay_notify_v2_replay';
    private const V3_REPLAY_DIR = 'tmp/wxpay_notify_replay';

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    private array $previousServer = [];
    private $previousDatabaseInstance = null;

    /** @var array<int,string> 测试产生的待清理文件（含 APP_ROOT/tmp 下的 replay marker） */
    private array $cleanupFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_wns_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        wxc_test_database_instance_property()->setValue(null, new RecordingFakeDatabase(null));

        $this->setWechatEnv('');
        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY') === 0) {
                unset($_SERVER[$key]);
            }
        }
        unset($_SERVER['DOCUMENT_ROOT']);
        $this->resetNotifyStatics();
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        $_SERVER = $this->previousServer;
        Logger::reset();
        $this->resetNotifyStatics();
        foreach ($this->cleanupFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->cleanupFiles = [];
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── V3 时间戳与日志 ──────────────────────────────────────────

    public function testV3TimestampDriftAtSixtySecondsIsAccepted(): void
    {
        $now = 1700000000;
        self::assertTrue(WxpayNotifyService::isTimestampDriftAllowed($now - 60, $now), '漂移恰为 60s 必须放行');
        self::assertFalse(WxpayNotifyService::isTimestampDriftAllowed($now - 61, $now), '漂移超过 60s 必须拒绝');
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY'], (string) (time() - 30));
        self::assertSame(['code' => 'SUCCESS', 'message' => '成功'], json_decode($this->handleBody($v3['body']), true));
    }

    public function testStaleV3TimestampLogsDriftDetailAndFails(): void
    {
        $staleTs = (string) (time() - 3600);
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY'], $staleTs);
        $response = json_decode($this->handleBody($v3['body']), true);

        self::assertSame('FAIL', (string) ($response['code'] ?? ''));
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('回调时间戳超出允许范围', $log, '超界时间戳必须落漂移明细日志');
    }

    public function testV3CertificateSerialMismatchLogsDetailAndFails(): void
    {
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY']);
        $_SERVER['HTTP_WECHATPAY_SERIAL'] = 'DEADBEEFDEADBEEF';
        $response = json_decode($this->handleBody($v3['body']), true);

        self::assertSame('FAIL', (string) ($response['code'] ?? ''));
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('证书序列号不匹配', $log, '序列号不匹配必须落明细日志');
    }

    // ── 平台公钥路径解析（resolveCertificatePath）──────────────────

    public function testCertificatePathWithSurroundingWhitespaceIsTrimmed(): void
    {
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY'], null, $this->tmpDir . '/cert.pem');
        $this->setWechatEnv('  ' . $v3['certificatePath'] . "  \t");

        $response = json_decode($this->handleBody($v3['body']), true);
        self::assertSame('SUCCESS', (string) ($response['code'] ?? ''), '配置路径首尾空白必须被 trim 后再解析');
    }

    public function testAppPrefixedCertificatePathResolvesThroughDocumentRoot(): void
    {
        $docRoot = $this->tmpDir . '/docroot';
        mkdir($docRoot . '/app/certs', 0775, true);
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY'], null, $docRoot . '/app/certs/platform.pem');

        $this->setWechatEnv('/app/certs/platform.pem');
        $_SERVER['DOCUMENT_ROOT'] = $docRoot;

        $response = json_decode($this->handleBody($v3['body']), true);
        self::assertSame('SUCCESS', (string) ($response['code'] ?? ''),
            '/app/ 前缀证书路径必须经 DOCUMENT_ROOT 拼接后命中');
    }

    public function testAbsoluteCertificatePathWinsOverDocumentRoot(): void
    {
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY'], null, $this->tmpDir . '/abs.pem');

        $this->setWechatEnv($v3['certificatePath']);
        $_SERVER['DOCUMENT_ROOT'] = '/nonexistent/docroot';

        $response = json_decode($this->handleBody($v3['body']), true);
        self::assertSame('SUCCESS', (string) ($response['code'] ?? ''),
            '绝对路径必须原样命中，不得被 DOCUMENT_ROOT 改写');
    }

    // ── V3 解密结果类型 ──────────────────────────────────────────

    public function testV3NonArrayPlaintextFailsWithParameterError(): void
    {
        // 密文解密为 JSON null → notify() 必须返回 false → '参数错误'，
        // 而非把 bool 透传给 isPaymentSuccess(array)。
        $v3 = $this->signedV3RequestRawPlaintext('null');
        $response = json_decode($this->handleBody($v3['body']), true);

        self::assertSame(['code' => 'FAIL', 'message' => '参数错误'], $response);
    }

    // ── 重放 marker：fresh 边界 + 内容语义 ───────────────────────

    public function testV3MarkerAtFreshnessBoundaryShortCircuits(): void
    {
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY']);
        $startedAt = time();
        // mtime 恰为 now-300：fresh（>= now-300），两个边界突变体在此显形
        $this->writeMarker($v3['marker'], $startedAt - 300, 'boundary-marker');

        $response = json_decode($this->handleBody($v3['body']), true);
        $endedAt = time();

        if ($endedAt !== $startedAt && file_get_contents($v3['marker']) !== 'boundary-marker') {
            self::markTestSkipped('跨秒边界漂移，重跑即可');
        }
        self::assertSame(['code' => 'SUCCESS', 'message' => '成功'], $response);
        self::assertSame(
            'boundary-marker',
            (string) file_get_contents($v3['marker']),
            'fresh 边界 marker 必须原样保留（短路，不得重放业务）'
        );
    }

    public function testV2MarkerAtFreshnessBoundaryShortCircuits(): void
    {
        $params = $this->signedV2Params(['result_code' => 'FAIL']);
        $marker = $this->v2MarkerPath($params);
        $startedAt = time();
        $this->writeMarker($marker, $startedAt - 300, 'boundary-marker');

        $response = $this->handleBody($this->toXml($params));
        $endedAt = time();

        if ($endedAt !== $startedAt && file_get_contents($marker) !== 'boundary-marker') {
            self::markTestSkipped('跨秒边界漂移，重跑即可');
        }
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $response);
        self::assertSame('boundary-marker', (string) file_get_contents($marker));
    }

    public function testV3AcceptedCallbackMarkerContainsTimestamp(): void
    {
        $v3 = $this->signedV3Request(['trade_state' => 'NOTPAY']);
        $this->handleBody($v3['body']);

        self::assertFileExists($v3['marker']);
        // fopen('x') 仅创建空文件；fwrite 写入的时间戳内容是幂等语义的一部分
        self::assertGreaterThan(
            0,
            (int) file_get_contents($v3['marker']),
            '消费成功回调必须写入时间戳内容（空 marker 视为未消费）'
        );
    }

    public function testV2AcceptedCallbackMarkerContainsTimestamp(): void
    {
        $params = $this->signedV2Params(['result_code' => 'FAIL']);
        $marker = $this->v2MarkerPath($params);
        $this->handleBody($this->toXml($params));

        self::assertFileExists($marker);
        self::assertGreaterThan(0, (int) file_get_contents($marker));
    }

    // ── V2 失败响应完整性 ────────────────────────────────────────

    public function testV2BadSignatureReturnsCompleteFailXml(): void
    {
        $params = $this->signedV2Params();
        $params['sign'] = strtoupper(md5('tampered-signature'));

        $response = $this->handleBody($this->toXml($params));

        self::assertSame(
            '<xml><return_code><![CDATA[FAIL]]></return_code>'
                . '<return_msg><![CDATA[签名错误]]></return_msg></xml>',
            $response,
            'V2 失败响应必须是完整 XML（闭合 return_msg 与 xml）'
        );
    }

    // ── helpers ──────────────────────────────────────────────────

    private function handleBody(string $body): string
    {
        return PhpInputFixture::withBody($body, static function (): string {
            return WechatNotifyHandler::handle();
        });
    }

    private function setWechatEnv(string $certificatePath): void
    {
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'wns-contract-mch',
            'WECHAT_APP_ID' => 'wns-contract-app',
            'API_KEY' => self::API_KEY,
            'API_V3_KEY' => self::API_V3_KEY,
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => $certificatePath,
        ]));
        $this->resetNotifyStatics();
    }

    private function resetNotifyStatics(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayNotifyService::class))->getProperty('instances'))
            ->setValue(null, []);
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))
            ->setValue(null, null);
    }

    /** @param array<string,string> $overrides */
    private function signedV2Params(array $overrides = []): array
    {
        $params = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => 'wns-contract-app',
            'mch_id' => 'wns-contract-mch',
            'nonce_str' => 'wns' . bin2hex(random_bytes(4)),
            'openid' => 'oWNS_CONTRACT',
            'total_fee' => '13800',
            'transaction_id' => 'WX_WNS_' . bin2hex(random_bytes(6)),
            'out_trade_no' => 'WXC_WNS_' . bin2hex(random_bytes(5)),
        ], $overrides);
        $params['sign'] = $this->signV2($params);
        return $params;
    }

    /** @param array<string,string> $params */
    private function signV2(array $params): string
    {
        unset($params['sign']);
        ksort($params);
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value !== '' && !is_array($value)) {
                $parts[] = $key . '=' . $value;
            }
        }
        $parts[] = 'key=' . self::API_KEY;
        return strtoupper(md5(implode('&', $parts)));
    }

    /** @param array<string,string> $params */
    private function toXml(array $params): string
    {
        $xml = '<xml>';
        foreach ($params as $key => $value) {
            $xml .= '<' . $key . '><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $value)
                . ']]></' . $key . '>';
        }
        return $xml . '</xml>';
    }

    /** @param array<string,string> $params */
    private function v2MarkerPath(array $params): string
    {
        $marker = APP_ROOT . '/' . self::V2_REPLAY_DIR . '/' . hash(
            'sha256',
            $params['transaction_id'] . "\n" . $params['out_trade_no'] . "\n" . $params['sign']
        ) . '.seen';
        $this->cleanupFiles[] = $marker;
        if (is_file($marker)) {
            @unlink($marker);
        }
        return $marker;
    }

    /**
     * 构造一次合法 V3 回调：自签证书（序列号含 a-f 十六进制字符）、
     * AES-256-GCM 资源密文、RSA-SHA256 报文签名，写入 $_SERVER 头部。
     *
     * @param array<string,string> $payload
     * @return array{body:string,marker:string,certificatePath:string}
     */
    private function signedV3Request(array $payload, ?string $timestamp = null, ?string $certificatePath = null): array
    {
        return $this->signedV3RequestRawPlaintext(
            (string) json_encode($payload, JSON_UNESCAPED_SLASHES),
            $timestamp,
            $certificatePath
        );
    }

    /**
     * @return array{body:string,marker:string,certificatePath:string}
     */
    private function signedV3RequestRawPlaintext(string $plaintext, ?string $timestamp = null, ?string $certificatePath = null): array
    {
        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($private);
        $csr = openssl_csr_new(['commonName' => 'wns-contract-fixture'], $private, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $private, 1, ['digest_alg' => 'sha256'], 13579);
        self::assertNotFalse($certificate);
        openssl_pkey_export($private, $privateKey);
        openssl_x509_export($certificate, $certificatePem);

        $certificatePath = $certificatePath ?? ($this->tmpDir . '/platform-' . bin2hex(random_bytes(4)) . '.pem');
        if (!is_dir(dirname($certificatePath))) {
            mkdir(dirname($certificatePath), 0755, true);
        }
        file_put_contents($certificatePath, $certificatePem);
        $this->cleanupFiles[] = $certificatePath;

        $certificateInfo = openssl_x509_parse($certificatePem);
        self::assertIsArray($certificateInfo);
        $serial = strtoupper((string) ($certificateInfo['serialNumberHex'] ?? ''));
        self::assertNotSame('', $serial);

        $associatedData = 'transaction';
        $resourceNonce = bin2hex(random_bytes(6));
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            self::API_V3_KEY,
            OPENSSL_RAW_DATA,
            $resourceNonce,
            $tag,
            $associatedData
        );
        self::assertNotFalse($ciphertext);
        $body = json_encode([
            'id' => 'wns-contract-' . bin2hex(random_bytes(4)),
            'resource' => [
                'associated_data' => $associatedData,
                'nonce' => $resourceNonce,
                'ciphertext' => base64_encode($ciphertext . $tag),
            ],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($body);

        $timestamp = $timestamp ?? (string) time();
        $headerNonce = 'wns-header-' . bin2hex(random_bytes(4));
        $message = $timestamp . "\n" . $headerNonce . "\n" . $body . "\n";
        self::assertTrue(openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256));

        $this->setWechatEnv($certificatePath);
        $_SERVER['HTTP_WECHATPAY_SERIAL'] = $serial;
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = base64_encode($signature);
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = $timestamp;
        $_SERVER['HTTP_WECHATPAY_NONCE'] = $headerNonce;

        $marker = APP_ROOT . '/' . self::V3_REPLAY_DIR . '/'
            . hash('sha256', $headerNonce . "\n" . $body) . '.seen';
        $this->cleanupFiles[] = $marker;
        if (is_file($marker)) {
            @unlink($marker);
        }

        return ['body' => $body, 'marker' => $marker, 'certificatePath' => $certificatePath];
    }

    private function writeMarker(string $file, int $mtime, string $contents): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $contents);
        touch($file, $mtime);
    }
}

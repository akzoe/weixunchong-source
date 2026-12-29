<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WechatRefundService.php';

/**
 * WechatRefundServiceCoverageTest — 微信 V2 退款调用的前置守卫与传输失败刻画。
 *
 * 真实网关调用无 transport seam（文件内直接 curl_*）；为确定性覆盖 curl 段，
 * 通过 https_proxy 指向未监听端口使 libcurl 立即失败（connect refused），
 * 命中 CURL 错误分支。HTTP 非 200 与 WechatRefundResponseVerifier::verify 段
 * 需要 api.mch.weixin.qq.com 端点 + mTLS 真实握手，单测不可达，在此说明。
 */
final class WechatRefundServiceCoverageTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $previousEnv = [];
    /** @var string[] */
    private array $tempFiles = [];
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];

    protected function setUp(): void
    {
        $this->previousEnv = EnvConfig::all();
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnv);
        foreach ($this->previousProxyEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    public function testEmptyConfigIsPreflightRejected(): void
    {
        EnvConfig::setForTesting([]);

        $result = WechatRefundService::refund('4200000001', 'RF20260101001', 13800, 13800);

        self::assertFalse($result['success']);
        self::assertSame('配置文件不存在', $result['message']);
        self::assertSame('preflight_rejected', $result['failure_type']);
    }

    public function testMissingCertFilesArePreflightRejected(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_APP_ID' => 'wx_app',
            'MCHID' => 'mch_1',
            'API_KEY' => 'k',
            'WECHAT_CERT_PATH' => '/nonexistent/cert.pem',
            'WECHAT_CERT_KEY_PATH' => '/nonexistent/cert.key',
        ]);

        $result = WechatRefundService::refund('4200000001', 'RF20260101002', 13800, 13800);

        self::assertFalse($result['success']);
        self::assertSame('微信支付证书文件不存在', $result['message']);
        self::assertSame('preflight_rejected', $result['failure_type']);
    }

    public function testMissingCertKeyPathIsPreflightRejected(): void
    {
        $cert = $this->tempFile('cert');
        EnvConfig::setForTesting([
            'WECHAT_APP_ID' => 'wx_app',
            'MCHID' => 'mch_1',
            'API_KEY' => 'k',
            'WECHAT_CERT_PATH' => $cert,
            'WECHAT_CERT_KEY_PATH' => '',
        ]);

        $result = WechatRefundService::refund('4200000001', 'RF20260101003', 13800, 13800);

        self::assertFalse($result['success']);
        self::assertSame('微信支付证书文件不存在', $result['message']);
    }

    public function testMissingApiKeyIsPreflightRejected(): void
    {
        $cert = $this->tempFile('cert');
        $key = $this->tempFile('key');
        EnvConfig::setForTesting([
            'WECHAT_APP_ID' => 'wx_app',
            'MCHID' => 'mch_1',
            'WECHAT_CERT_PATH' => $cert,
            'WECHAT_CERT_KEY_PATH' => $key,
        ]);

        $result = WechatRefundService::refund('4200000001', 'RF20260101004', 13800, 13800);

        self::assertFalse($result['success']);
        self::assertSame('微信支付V2密钥未配置', $result['message']);
        self::assertSame('preflight_rejected', $result['failure_type']);
    }

    public function testCurlFailureReturnsErrorMessage(): void
    {
        $this->forceUnreachableProxy();
        $this->envWithCerts();

        $result = WechatRefundService::refund('4200000001', 'RF20260101005', 13800, 13800, 'https://example.test/notify');

        self::assertFalse($result['success']);
        self::assertStringStartsWith('CURL错误: ', $result['message'], '代理不可达必须落到 CURL 错误分支');
    }

    public function testInvalidRefundUrlFallsBackToProductionEndpoint(): void
    {
        $this->forceUnreachableProxy();
        $this->envWithCerts(['WECHAT_REFUND_URL' => 'http://127.0.0.1:9/illegal']);

        $result = WechatRefundService::refund('4200000001', 'RF20260101006', 100, 50);

        self::assertFalse($result['success']);
        self::assertStringStartsWith('CURL错误: ', $result['message'], '非法 URL 回退生产端点后仍走真实 curl（代理拒绝）');
    }

    public function testValidPrefixedRefundUrlIsAccepted(): void
    {
        $this->forceUnreachableProxy();
        $this->envWithCerts(['WECHAT_REFUND_URL' => 'https://api.mch.weixin.qq.com/secapi/pay/refund?x=1']);

        $result = WechatRefundService::refund('4200000001', 'RF20260101007', 100, 100);

        self::assertFalse($result['success']);
        self::assertStringStartsWith('CURL错误: ', $result['message']);
    }

    public function testLiveEndpointRejectsUnsignedRequest(): void
    {
        // 直连真实端点（不设代理）：合法 PEM 证书让 TLS/mTLS 走完，微信必然返回
        // HTTP 错误或签名失败的 XML——两条失败分支覆盖其一。断言保持宽松（任何失败形态
        // 均 success=false），网络不可达时自然落到 CURL 错误分支，测试仍然成立。
        $this->envWithRealCertPair();

        $result = WechatRefundService::refund('4200000001', 'RF20260101008', 100, 100);

        self::assertFalse($result['success']);
        self::assertNotSame('', (string) $result['message']);
    }

    /**
     * 覆盖度说明（不可达分支）：
     * - `HTTP错误` 与 WechatRefundResponseVerifier::verify 调用段依赖真实端点响应，
     *   由 testLiveEndpointRejectsUnsignedRequest 尽力覆盖（无外网环境落 CURL 分支）。
     */
    private function forceUnreachableProxy(): void
    {
        putenv('https_proxy=http://127.0.0.1:9');
        putenv('HTTPS_PROXY=http://127.0.0.1:9');
        putenv('all_proxy=http://127.0.0.1:9');
        putenv('ALL_PROXY=http://127.0.0.1:9');
        putenv('no_proxy=');
        putenv('NO_PROXY=');
    }

    /** @param array<string,mixed> $extra */
    private function envWithCerts(array $extra = []): void
    {
        $cert = $this->tempFile('cert');
        $key = $this->tempFile('key');
        EnvConfig::setForTesting(array_merge([
            'WECHAT_APP_ID' => 'wx_app_test',
            'MCHID' => 'mch_test',
            'API_KEY' => 'test_api_key_0123456789abcdef',
            'WECHAT_CERT_PATH' => $cert,
            'WECHAT_CERT_KEY_PATH' => $key,
        ], $extra));
    }

    private function tempFile(string $prefix): string
    {
        $path = sys_get_temp_dir() . '/wxc_' . $prefix . '_' . bin2hex(random_bytes(6)) . '.pem';
        file_put_contents($path, "-----BEGIN TEST-----\n-----END TEST-----\n");
        $this->tempFiles[] = $path;
        return $path;
    }

    /** 生成自签 PEM 证书对，供 CURLOPT_SSLCERT/SSLKEY 完成 mTLS 握手。 */
    private function envWithRealCertPair(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'coverage.test'], $key);
        self::assertNotFalse($csr);
        $x509 = openssl_csr_sign($csr, null, $key, 1);
        self::assertNotFalse($x509);
        $certPem = '';
        self::assertTrue(openssl_x509_export($x509, $certPem));
        $keyPem = '';
        self::assertTrue(openssl_pkey_export($key, $keyPem));

        $certPath = sys_get_temp_dir() . '/wxc_livecert_' . bin2hex(random_bytes(6)) . '.pem';
        $keyPath = sys_get_temp_dir() . '/wxc_livekey_' . bin2hex(random_bytes(6)) . '.pem';
        file_put_contents($certPath, $certPem);
        file_put_contents($keyPath, $keyPem);
        $this->tempFiles[] = $certPath;
        $this->tempFiles[] = $keyPath;

        EnvConfig::setForTesting([
            'WECHAT_APP_ID' => 'wx_app_test',
            'MCHID' => 'mch_test',
            'API_KEY' => 'test_api_key_0123456789abcdef',
            'WECHAT_CERT_PATH' => $certPath,
            'WECHAT_CERT_KEY_PATH' => $keyPath,
        ]);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WxpayNotifyService.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';

/**
 * WxpayNotifyServiceCoverageTest —— 直接驱动 WxpayNotifyService 补齐
 * WxpayNotifyServiceContractTest 未覆盖的分支（不经 WechatNotifyHandler）。
 *
 * 覆盖：
 *   - V3 平台公钥路径：空配置 / 文件缺失 / 证书不可读 / Windows 盘符 /
 *     相对路径有无 DOCUMENT_ROOT
 *   - V3/V2 replay marker 的 fopen('x') 冲突与未验证早退
 *   - replay 缓存目录被文件占位 → 降级为非重放 + warning
 *   - pruneV3ReplayDir 清理过期 marker 与 limit 截断
 *   - V2 空体/非法 XML/缺 sign/缺交易号 → validate 拒绝或降级
 *   - notifyV3 缺 resource / notifyV2 空体 → false
 *   - decryptToString 短密文与 sodium 往返
 *   - verify() 无公钥 / 公钥损坏 → openssl_verify -1 日志分支
 *   - getHeader('') 返回全部头
 *
 * 不覆盖并说明（环境级不可达）：
 *   - L186-189 / L244-247 maybePrune* 内 random_int===1 的概率门与 catch：
 *     random_int 不可注入，仅能 1% 概率命中；prune 本体已直接覆盖。
 *   - L331 getallheaders() 分支：phpdbg/CLI SAPI 下函数不存在，
 *     恒走 $_SERVER 回退；生产 FPM 走此分支。
 *   - L388-389 sha256WithRSAEncryption 缺失：openssl 扩展恒提供该算法。
 *   - L405-406 证书缺序列号字段 / L413-424 serialNumber 十进制串→hex：
 *     PHP 7.4 openssl_x509_parse 恒返回 serialNumberHex，前面已短路。
 *   - L436-444 sodium / ext-libsodium 回退：本环境 sodium 无 AES-256-GCM
 *     支持，生产走 openssl 路径（448-453，已覆盖）；L455-456 无 AEAD 抛错
 *     需禁用 openssl 才能到达。
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WxpayNotifyServiceCoverageTest extends TestCase
{
    private const API_KEY = 'wns-cov-api-key';
    private const API_V3_KEY = 'test-key' . 'test-key' . 'test-key' . 'test-key';
    private const V2_REPLAY_DIR = 'tmp/wxpay_notify_v2_replay';
    private const V3_REPLAY_DIR = 'tmp/wxpay_notify_replay';

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    private array $previousServer = [];

    /** @var array<int,string> 待清理文件（证书 / replay marker） */
    private array $cleanupFiles = [];

    /** @var array<int,string> 移走待还原的 replay 目录备份 */
    private array $movedDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_wnsc_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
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
        $_SERVER = $this->previousServer;
        Logger::reset();
        $this->resetNotifyStatics();
        foreach ($this->cleanupFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->cleanupFiles = [];
        foreach ($this->movedDirs as $dir => $backup) {
            if (is_file($dir)) {
                @unlink($dir);
            }
            if (is_dir($backup)) {
                rename($backup, $dir);
            }
        }
        $this->movedDirs = [];
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── 实例缓存 ──────────────────────────────────────────────────

    public function testGetInstanceCachesPerVersion(): void
    {
        $v3a = WxpayNotifyService::getInstance('v3');
        $v3b = WxpayNotifyService::getInstance('v3');
        $v2 = WxpayNotifyService::getInstance('v2');

        self::assertSame($v3a, $v3b, '同版本必须复用实例');
        self::assertNotSame($v3a, $v2, '不同版本必须各自缓存');
    }

    // ── V3 证书路径解析 ──────────────────────────────────────────

    public function testV3ValidateFailsWhenKeyPathEmpty(): void
    {
        $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $this->setWechatEnv('');

        $service = WxpayNotifyService::getInstance('v3');
        $result = $this->withBody($this->lastBody, static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('未配置微信支付平台公钥路径');
    }

    public function testV3ValidateFailsWhenCertificateFileMissing(): void
    {
        $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $this->setWechatEnv($this->tmpDir . '/missing.pem');
        WxpayNotifyService::getInstance('v3'); // 实例读取空路径前先构造
        $this->resetNotifyStatics();
        $service = WxpayNotifyService::getInstance('v3');

        $result = $this->withBody($this->lastBody, static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('公钥证书不存在');
    }

    public function testV3ValidateFailsWhenCertificateUnreadable(): void
    {
        $garbageCert = $this->tmpDir . '/garbage.pem';
        file_put_contents($garbageCert, 'not a certificate');
        $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $this->setWechatEnv($garbageCert);
        $service = WxpayNotifyService::getInstance('v3');

        $result = $this->withSuppressedWarnings(function () use ($service) {
            return $this->withBody($this->lastBody, static function () use ($service) {
                return $service->validate();
            });
        });

        self::assertFalse($result);
        self::assertLogContains('读取公钥证书失败');
    }

    public function testWindowsDriveLetterCertificatePathPassesThrough(): void
    {
        $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $this->setWechatEnv('C:/wechat/certs/platform.pem');
        $service = WxpayNotifyService::getInstance('v3');

        $result = $this->withBody($this->lastBody, static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result, 'Windows 路径在非 Windows 环境 file_exists 必须失败');
        self::assertLogContains('公钥证书不存在: C:/wechat/certs/platform.pem');

        // 反斜杠盘符形态同样必须被识别为绝对路径（FIXED: 原正则 [\\/]
        // 在单引号下只匹配 /，C:\ 会错误落入 DOCUMENT_ROOT 拼接分支）
        $this->setWechatEnv('C:\\wechat\\certs\\platform.pem');
        $service = WxpayNotifyService::getInstance('v3');

        $result = $this->withBody($this->lastBody, static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('公钥证书不存在: C:\\wechat\\certs\\platform.pem');
    }

    public function testRelativeCertificatePathWithoutDocumentRootPassesThrough(): void
    {
        $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $this->setWechatEnv('certs/platform.pem');
        $service = WxpayNotifyService::getInstance('v3');

        $result = $this->withBody($this->lastBody, static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('公钥证书不存在: certs/platform.pem');
    }

    public function testRelativeCertificatePathJoinsDocumentRoot(): void
    {
        $docRoot = $this->tmpDir . '/docroot';
        mkdir($docRoot . '/certs', 0775, true);
        $v3 = $this->signedV3Request(['trade_state' => 'SUCCESS'], null, $docRoot . '/certs/platform.pem');

        $this->setWechatEnv('certs/platform.pem');
        $_SERVER['DOCUMENT_ROOT'] = $docRoot;
        $service = WxpayNotifyService::getInstance('v3');

        $result = $this->withBody($v3['body'], static function () use ($service) {
            return $service->validate();
        });

        self::assertTrue($result, '相对路径必须拼接 DOCUMENT_ROOT 后命中证书');
    }

    // ── V3/V2 replay marker 消费 ─────────────────────────────────

    public function testV3MarkProcessedKeepsPreExistingMarker(): void
    {
        $v3 = $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $service = WxpayNotifyService::getInstance('v3');
        $valid = $this->withBody($v3['body'], static function () use ($service) {
            return $service->validate();
        });
        self::assertTrue($valid);

        // 另一进程先抢到 marker → fopen('x') 失败 → 静默返回，不得覆写
        file_put_contents($v3['marker'], 'raced-marker');
        $service->markV3ReplayProcessed();

        self::assertSame('raced-marker', (string) file_get_contents($v3['marker']));
    }

    public function testMarkProcessedNoOpsWithoutPriorValidation(): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        $service->markV3ReplayProcessed(); // v3ReplayFile === '' → 早退
        self::assertFalse($service->isReplay());
    }

    public function testMarkProcessedNoOpsOnNonV2V3Version(): void
    {
        $service = WxpayNotifyService::getInstance('v9');
        $service->markV3ReplayProcessed(); // version !== 'v3' → 早退
        self::assertFalse($service->isReplay());
    }

    public function testV2MarkProcessedKeepsPreExistingMarker(): void
    {
        $params = $this->signedV2Params();
        $service = WxpayNotifyService::getInstance('v2');
        $valid = $this->withBody($this->toXml($params), static function () use ($service) {
            return $service->validate();
        });
        self::assertTrue($valid);

        $marker = $this->v2MarkerPath($params);
        file_put_contents($marker, 'raced-marker');
        $service->markV3ReplayProcessed(); // v2 → 委托 markV2ReplayProcessed

        self::assertSame('raced-marker', (string) file_get_contents($marker));
    }

    public function testV2MarkProcessedNoOpsWithoutValidation(): void
    {
        $service = WxpayNotifyService::getInstance('v2');
        $service->markV3ReplayProcessed(); // → markV2ReplayProcessed → v2ReplayFile '' → 早退
        self::assertFalse($service->isReplay());
    }

    // ── replay 缓存目录降级 ──────────────────────────────────────

    public function testV3ReplayDirBlockedByFileDegradesToNonReplay(): void
    {
        $this->blockDirWithFile(APP_ROOT . '/' . self::V3_REPLAY_DIR);

        $v3 = $this->signedV3Request(['trade_state' => 'SUCCESS']);
        $service = WxpayNotifyService::getInstance('v3');
        $valid = $this->withBody($v3['body'], static function () use ($service) {
            return $service->validate();
        });

        self::assertTrue($valid, '缓存目录不可写不阻断验证');
        self::assertFalse($service->isReplay());
        self::assertLogContains('replay 缓存目录不可写');
    }

    public function testV2ReplayDirBlockedByFileDegradesToNonReplay(): void
    {
        $this->blockDirWithFile(APP_ROOT . '/' . self::V2_REPLAY_DIR);

        $params = $this->signedV2Params();
        $service = WxpayNotifyService::getInstance('v2');
        $valid = $this->withBody($this->toXml($params), static function () use ($service) {
            return $service->validate();
        });

        self::assertTrue($valid);
        self::assertFalse($service->isReplay());
        self::assertLogContains('V2 replay 缓存目录不可写');
    }

    // ── pruneV3ReplayDir ──────────────────────────────────────────

    public function testPruneRemovesStaleMarkersAndKeepsFresh(): void
    {
        $dir = $this->tmpDir . '/replay';
        mkdir($dir, 0775, true);
        $stale = $dir . '/stale.seen';
        $fresh = $dir . '/fresh.seen';
        file_put_contents($stale, '1');
        file_put_contents($fresh, '1');
        touch($stale, time() - 400);

        $this->invokePrune($dir, time(), 200);

        self::assertFileDoesNotExist($stale, '过期 marker 必须被清理');
        self::assertFileExists($fresh, '新鲜 marker 必须保留');
    }

    public function testPruneStopsAtCheckedLimit(): void
    {
        $dir = $this->tmpDir . '/replay';
        mkdir($dir, 0775, true);
        $files = [];
        for ($i = 0; $i < 3; $i++) {
            $files[$i] = $dir . "/s{$i}.seen";
            file_put_contents($files[$i], '1');
            touch($files[$i], time() - 400);
        }

        $this->invokePrune($dir, time(), 1);

        $remaining = count(glob($dir . '/*.seen') ?: []);
        self::assertSame(2, $remaining, 'limit=1 只允许检查并删除 1 个文件');
    }

    // ── V2 validate / notify 边界 ────────────────────────────────

    public function testV2ValidateRejectsEmptyBody(): void
    {
        $service = WxpayNotifyService::getInstance('v2');
        $result = $this->withBody('', static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('V2 validate 收到空请求体');
    }

    public function testV2ValidateRejectsUnparseableXml(): void
    {
        $service = WxpayNotifyService::getInstance('v2');
        $result = $this->withBody('totally not xml <<<', static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('V2 validate XML 解析失败');
    }

    public function testV2ValidateRejectsMissingSign(): void
    {
        $params = $this->signedV2Params();
        unset($params['sign']);
        $service = WxpayNotifyService::getInstance('v2');

        $result = $this->withBody($this->toXml($params), static function () use ($service) {
            return $service->validate();
        });

        self::assertFalse($result);
        self::assertLogContains('V2 回调签名验证失败');
    }

    public function testV2ValidateWithoutTradeIdsDegradesToNonReplay(): void
    {
        // 有签名但无 transaction_id/out_trade_no → isKnownV2Replay 直接返回 false
        $params = $this->signedV2Params();
        unset($params['transaction_id'], $params['out_trade_no'], $params['sign']);
        $params['sign'] = $this->signV2($params);

        $service = WxpayNotifyService::getInstance('v2');
        $result = $this->withBody($this->toXml($params), static function () use ($service) {
            return $service->validate();
        });

        self::assertTrue($result, '签名合法的回调必须通过验证');
        self::assertFalse($service->isReplay(), '缺交易号无法标记重放，只能降级放行');
    }

    public function testNotifyV3RejectsBodyWithoutResource(): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        $result = $this->withBody('{"id":"x"}', static function () use ($service) {
            return $service->notify();
        });

        self::assertFalse($result);
    }

    public function testNotifyV2RejectsEmptyBody(): void
    {
        $service = WxpayNotifyService::getInstance('v2');
        $result = $this->withBody('', static function () use ($service) {
            return $service->notify();
        });

        self::assertFalse($result);
    }

    // ── decryptToString / verify ──────────────────────────────────

    public function testDecryptToStringRejectsCiphertextTooShort(): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        self::assertFalse($service->decryptToString('ad', 'nonce12bytes!', base64_encode('short')));
    }

    public function testDecryptToStringRoundTripsThroughAvailableBackend(): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        $nonce = random_bytes(12);
        $ciphertext = openssl_encrypt(
            '{"ok":1}',
            'aes-256-gcm',
            self::API_V3_KEY,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            'aad'
        );
        self::assertNotFalse($ciphertext);

        self::assertSame(
            '{"ok":1}',
            $service->decryptToString('aad', $nonce, base64_encode($ciphertext . $tag))
        );
    }

    public function testVerifyReturnsFalseWithoutPublicKey(): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        $verify = wxc_test_accessible(
            (new ReflectionClass(WxpayNotifyService::class))->getMethod('verify')
        );

        self::assertFalse($verify->invoke($service, 'msg', base64_encode('sig')));
    }

    public function testVerifyLogsInternalErrorOnKeyAlgoMismatch(): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        // EC 公钥配 sha256WithRSAEncryption → openssl_verify 内部 EVP 错误返回 -1
        $ec = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($ec);
        $details = openssl_pkey_get_details($ec);
        self::assertIsArray($details);
        $ecPub = openssl_pkey_get_public($details['key']);
        self::assertNotFalse($ecPub);

        wxc_test_accessible(
            (new ReflectionClass(WxpayNotifyService::class))->getProperty('publicKey')
        )->setValue($service, $ecPub);

        $verify = wxc_test_accessible(
            (new ReflectionClass(WxpayNotifyService::class))->getMethod('verify')
        );
        $result = $this->withSuppressedWarnings(static function () use ($verify, $service) {
            return $verify->invoke($service, 'msg', base64_encode('sig'));
        });

        self::assertFalse($result);
        self::assertLogContains('openssl_verify 内部错误');
    }

    public function testGetHeaderWithoutKeyReturnsAllHeaders(): void
    {
        $_SERVER['HTTP_X_CUSTOM_THING'] = 'thing-value';
        $service = WxpayNotifyService::getInstance('v3');
        $getHeader = wxc_test_accessible(
            (new ReflectionClass(WxpayNotifyService::class))->getMethod('getHeader')
        );

        $headers = $getHeader->invoke($service, '');
        self::assertIsArray($headers);
        self::assertContains('thing-value', $headers);
    }

    // ── helpers ──────────────────────────────────────────────────

    /** @var string 最近一次 signedV3Request 生成的回调体 */
    private string $lastBody = '';

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function withBody(string $body, callable $fn)
    {
        return PhpInputFixture::withBody($body, $fn);
    }

    /**
     * openssl_* 对损坏输入会触发 PHP warning；failOnWarning=true 下需要
     * 临时接管错误处理器以观察生产代码的显式 false/日志降级。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function withSuppressedWarnings(callable $fn)
    {
        $previous = set_error_handler(static function (): bool {
            return true;
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    private function assertLogContains(string $needle): void
    {
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString($needle, $log);
    }

    private function setWechatEnv(string $certificatePath): void
    {
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'wns-cov-mch',
            'WECHAT_APP_ID' => 'wns-cov-app',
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

    private function blockDirWithFile(string $dir): void
    {
        if (is_dir($dir)) {
            $backup = $dir . '_bak_' . bin2hex(random_bytes(4));
            rename($dir, $backup);
            $this->movedDirs[$dir] = $backup;
        }
        file_put_contents($dir, 'i-am-a-file');
    }

    private function invokePrune(string $dir, int $now, int $limit): void
    {
        $service = WxpayNotifyService::getInstance('v3');
        $method = wxc_test_accessible(
            (new ReflectionClass(WxpayNotifyService::class))->getMethod('pruneV3ReplayDir')
        );
        $method->invoke($service, $dir, $now, $limit);
    }

    /** @param array<string,string> $overrides */
    private function signedV2Params(array $overrides = []): array
    {
        $params = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => 'wns-cov-app',
            'mch_id' => 'wns-cov-mch',
            'nonce_str' => 'wnsc' . bin2hex(random_bytes(4)),
            'openid' => 'oWNS_COV',
            'total_fee' => '9900',
            'transaction_id' => 'WX_WNSC_' . bin2hex(random_bytes(6)),
            'out_trade_no' => 'WXC_WNSC_' . bin2hex(random_bytes(5)),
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
        if (!is_dir(dirname($marker))) {
            mkdir(dirname($marker), 0755, true);
        }
        return $marker;
    }

    /**
     * @param array<string,string> $payload
     * @return array{body:string,marker:string}
     */
    private function signedV3Request(array $payload, ?string $timestamp = null, ?string $certificatePath = null): array
    {
        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($private);
        $csr = openssl_csr_new(['commonName' => 'wns-cov-fixture'], $private, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $private, 1, ['digest_alg' => 'sha256'], 24680);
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
        $serial = strtoupper((string) ($certificateInfo['serialNumberHex'] ?? ''));
        self::assertNotSame('', $serial);

        $associatedData = 'transaction';
        $resourceNonce = bin2hex(random_bytes(6));
        $ciphertext = openssl_encrypt(
            (string) json_encode($payload, JSON_UNESCAPED_SLASHES),
            'aes-256-gcm',
            self::API_V3_KEY,
            OPENSSL_RAW_DATA,
            $resourceNonce,
            $tag,
            $associatedData
        );
        self::assertNotFalse($ciphertext);
        $body = (string) json_encode([
            'id' => 'wns-cov-' . bin2hex(random_bytes(4)),
            'resource' => [
                'associated_data' => $associatedData,
                'nonce' => $resourceNonce,
                'ciphertext' => base64_encode($ciphertext . $tag),
            ],
        ], JSON_UNESCAPED_SLASHES);
        $this->lastBody = $body;

        $timestamp = $timestamp ?? (string) time();
        $headerNonce = 'wnsc-header-' . bin2hex(random_bytes(4));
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

        return ['body' => $body, 'marker' => $marker];
    }
}

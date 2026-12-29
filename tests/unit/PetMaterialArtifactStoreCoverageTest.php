<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialArtifactStore.php';

/**
 * PetMaterialArtifactStoreCoverageTest —— 私有 COS 对象存储适配器的刻画性测试。
 *
 * seam 说明：
 *   - 构造函数接受 ?array $config 注入（生产经 loadConfig() 走 EnvConfig）；
 *     测试全程注入受控 bucket/region/ak/sk。
 *   - write()/delete()/verify() 的 HTTP 出口是私有 request()/verify() 内的 curl，
 *     无 transport seam。网络出口用 https_proxy 指向 127.0.0.1:1 制造确定性
 *     connection-refused（errno 7），覆盖 transport 失败路径；真实 COS 返回
 *     2xx/非 2xx 的分支（write() 47-56、delete() 状态分支、verify() 写回调）
 *     在无 seam 下不可达，注释标注。
 *   - issueDownloadUrl() 的 q-* 签名是纯计算，按 COS XML API 签名规范逐步重算断言。
 */
final class PetMaterialArtifactStoreCoverageTest extends TestCase
{
    private const COS_CONFIG = [
        'PET_MATERIAL_COS_SECRET_ID'  => 'fixture-storage-id',
        'PET_MATERIAL_COS_SECRET_KEY' => 'fixture-local-only',
        'PET_MATERIAL_COS_REGION'     => 'ap-test',
        'PET_MATERIAL_COS_BUCKET'     => 'bucket-1250000000',
        'PET_MATERIAL_COS_TIMEOUT'    => 7,
    ];

    private const KEY = 'pet-materials/42/v1/page-abcdef1234567890-deadbeefcafe1234.html';
    private const REF = 'private://pet-materials/42/v1/page-abcdef1234567890-deadbeefcafe1234.html';

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_pmas_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $this->previousEnvConfig = EnvConfig::all();
    }

    protected function tearDown(): void
    {
        $this->restoreProxyEnv();
        EnvConfig::setForTesting($this->previousEnvConfig);
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── 配置与构造 ────────────────────────────────────────────────

    public function testConstructorWithoutConfigLoadsEnvConfig(): void
    {
        EnvConfig::setForTesting(self::COS_CONFIG);
        $store = new PetMaterialArtifactStore();
        // 能产出签名 URL 即证明 loadConfig 读到了注入的 EnvConfig
        $url = $store->issueDownloadUrl(self::REF, 60);
        self::assertStringContainsString('bucket-1250000000.cos.ap-test.myqcloud.com', $url);
    }

    public function testMissingConfigFailsClosedWithUnavailableMessage(): void
    {
        $store = new PetMaterialArtifactStore([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pet material private artifact storage is unavailable');
        $store->issueDownloadUrl(self::REF, 60);
    }

    public function testPartiallyMissingConfigFailsOnFirstRequiredKey(): void
    {
        $store = new PetMaterialArtifactStore([
            'PET_MATERIAL_COS_BUCKET' => 'bucket-1',
            // region/ak/sk 缺失
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unavailable');
        $store->issueDownloadUrl(self::REF, 60);
    }

    // ── write() 入参校验（curl 之前 fail fast）─────────────────────

    public function testWriteRejectsKeyWithoutPrefix(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('key is invalid');
        $store->write('other-prefix/x.html', 'content', hash('sha256', 'content'));
    }

    public function testWriteRejectsKeyWithIllegalCharacters(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('key is invalid');
        // 空格不在白名单字符集内
        $store->write('pet-materials/a b.html', 'content', hash('sha256', 'content'));
    }

    public function testWriteRejectsEmptyContent(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('facts are invalid');
        $store->write(self::KEY, '', str_repeat('0', 64));
    }

    public function testWriteRejectsBlankContentType(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('facts are invalid');
        $store->write(self::KEY, 'content', hash('sha256', 'content'), "  \t ");
    }

    public function testWriteRejectsMalformedChecksum(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('facts are invalid');
        // 非 64 位小写 hex（大写不合格、短串不合格）
        $store->write(self::KEY, 'content', strtoupper(hash('sha256', 'content')));
    }

    public function testWriteRejectsChecksumMismatch(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('checksum mismatch');
        $store->write(self::KEY, 'content', str_repeat('a', 64));
    }

    public function testWriteRejectsExpiredLeaseBeforeAnyTransport(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('write lease expired');
        $store->write(self::KEY, 'content', hash('sha256', 'content'), 'text/html', time() - 1);
    }

    public function testWriteFailsWithTransportErrorWhenEndpointUnreachable(): void
    {
        $this->forceConnectionRefused();
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);

        try {
            $store->write(self::KEY, 'content', hash('sha256', 'content'), 'text/html');
            self::fail('unreachable endpoint must throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('transport failed', $e->getMessage());
        }
    }

    // ── issueDownloadUrl()：TTL 钳制 + COS 签名构造 ────────────────

    public function testIssueDownloadUrlRejectsTtlBelowSixty(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ttl is invalid');
        $store->issueDownloadUrl(self::REF, 59);
    }

    public function testIssueDownloadUrlRejectsTtlAboveThreeHundred(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ttl is invalid');
        $store->issueDownloadUrl(self::REF, 301);
    }

    public function testIssueDownloadUrlRejectsNonPrivateRef(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ref is invalid');
        $store->issueDownloadUrl('https://example.test/pet-materials/x', 60);
    }

    public function testIssueDownloadUrlBuildsCosSignedUrl(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $url = $store->issueDownloadUrl(self::REF, 120);

        self::assertStringStartsWith(
            'https://bucket-1250000000.cos.ap-test.myqcloud.com/'
                . 'pet-materials/42/v1/page-abcdef1234567890-deadbeefcafe1234.html?',
            $url,
            'URL 必须由 bucket.cos.region.myqcloud.com 主机 + rawurlencode key 组成（%2F 还原为 /）'
        );

        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('sha1', $query['q-sign-algorithm'] ?? '');
        self::assertSame(self::COS_CONFIG['PET_MATERIAL_COS_SECRET_ID'], $query['q-ak'] ?? '');
        self::assertSame('host', $query['q-header-list'] ?? '', '签名头列表只含 host');
        self::assertSame('', $query['q-url-param-list'] ?? 'x', '无 URL 参数参与签名');

        // q-sign-time == q-key-time == "start;end"，end-start 即 ttl（±1s 跨秒边界）
        self::assertSame($query['q-sign-time'], $query['q-key-time']);
        [$start, $end] = array_map('intval', explode(';', (string) $query['q-sign-time']));
        self::assertEqualsWithDelta(120, $end - $start, 1);
        self::assertGreaterThan(time() - 5, $start, '签名窗口起点必须是当下');
        self::assertLessThanOrEqual(time() + 1, $start);

        // 按 COS XML API 规范逐步重算 signature：SignKey → HttpString → StringToSign → Signature
        $signTime = (string) $query['q-sign-time'];
        $host = 'bucket-1250000000.cos.ap-test.myqcloud.com';
        $httpString = 'get' . "\n/" . self::KEY . "\n\n" . 'host=' . $host . "\n";
        $signKey = bin2hex(hash_hmac('sha1', $signTime, self::COS_CONFIG['PET_MATERIAL_COS_SECRET_KEY'], true));
        $stringToSign = 'sha1' . "\n" . $signTime . "\n" . sha1($httpString) . "\n";
        $expected = hash_hmac('sha1', $stringToSign, $signKey);
        self::assertSame($expected, $query['q-signature'] ?? '', 'q-signature 必须按 COS sha1-HMAC 链构造');
    }

    // ── delete() ─────────────────────────────────────────────────

    public function testDeleteRejectsNonPrivateRef(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ref is invalid');
        $store->delete('cos://' . self::KEY);
    }

    public function testDeleteFailsWithTransportErrorWhenEndpointUnreachable(): void
    {
        $this->forceConnectionRefused();
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);

        try {
            $store->delete(self::REF);
            self::fail('unreachable endpoint must throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('transport failed', $e->getMessage());
        }
        // 不可达分支说明：非 2xx（含 404 容忍）与成功路径需要真实 COS 响应，
        // 本类无 transport seam，留作 seam 补入后的断言面。
    }

    // ── verify() ─────────────────────────────────────────────────

    public function testVerifyRejectsNonPositiveBytes(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        self::assertFalse($store->verify(self::REF, 0, str_repeat('a', 64)));
        self::assertFalse($store->verify(self::REF, -5, str_repeat('a', 64)));
    }

    public function testVerifyRejectsMalformedChecksum(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        self::assertFalse($store->verify(self::REF, 10, 'not-hex'));
    }

    public function testVerifyReturnsFalseForNonPrivateRef(): void
    {
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        // keyFromRef 抛 InvalidArgumentException，被 catch 转为 warning + false
        self::assertFalse($store->verify('public://pet-materials/x', 10, str_repeat('a', 64)));
        $log = (string) @file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('verification unavailable', $log);
    }

    public function testVerifyReturnsFalseWhenEndpointUnreachable(): void
    {
        $this->forceConnectionRefused();
        $store = new PetMaterialArtifactStore(self::COS_CONFIG);
        $content = 'artifact-body';
        // 连接被拒 → curl_exec false → HTTP 0 → 短路与 false（字节/哈希比较不执行）
        self::assertFalse($store->verify(self::REF, strlen($content), hash('sha256', $content)));
    }

    // ── helpers ──────────────────────────────────────────────────

    /**
     * 让 libcurl 的 https 出站走 127.0.0.1:1（端口恒拒绝）——
     * 确定性 transport 失败，不触外网、不等超时。
     */
    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name); // 清掉可能绕过代理的排除表
        }
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->previousProxyEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->previousProxyEnv = [];
    }
}

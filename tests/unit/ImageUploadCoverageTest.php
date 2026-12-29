<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/ImageUpload/ImageUpload.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

/**
 * ImageUploadCoverageTest —— 账号绑定图片上传的刻画性测试。
 *
 * 与 UploadImageValidationTest（前置校验）/ UploadControllerCoverageTest（控制器链路）
 * 互补，本文件刻画 ImageUpload 自身的下游段：
 *   · upload() 三段编排（decode → objectKey → account-bound transport）成功/失败矩阵
 *   · buildUploadObjectKey：subDir 归一、openid 绑定段、日期分区、随机文件名
 *   · uploadAccountBoundImage：openid=null 无事务直通 / openid 绑定事务锁 →
 *     transport 成功 commit / transport 失败 rollback 透传 / 守卫抛错 rollback+500
 *   · uploadToCos：缺配置 500、签名串组装后经 https_proxy 拒绝路径 502
 *   · loadCosConfig：EnvConfig ≥5 键短路 / 不足时 .env.php 文件兜底合并
 *   · mapMimeType / isHeifPayload 全映射表（反射直测）
 *
 * COS 真实往返（2xx 与非 2xx 响应分支）依赖真实 HTTPS 端点，归 E2E 不触网；
 * 此处确定性覆盖签名组装 + curl 失败路径。
 */
final class ImageUploadCoverageTest extends TestCase
{
    /** 合法 1x1 PNG（finfo=image/png 且 getimagesizefromstring 通过） */
    private const ONE_PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** finfo 判 image/png 但 IHDR 截断 → getimagesizefromstring 失败 */
    private const TRUNCATED_PNG = "\x89PNG\x0D\x0A\x1A\x0A\x00\x00\x00\x0DIHDR\x00\x00\x00\x00\x00\x00\x00\x00";

    private const COS_ENV = [
        'COS_SECRET_ID'  => 'fixture-storage-id',
        'COS_SECRET_KEY' => 'fixture-local-only',
        'COS_REGION'     => 'ap-testregion',
        'COS_BUCKET'     => 'testbucket-1234567890',
        'COS_BASE_URL'   => 'https://img.example.test',
        'COS_OBJECT_ACL' => 'public-read',
        'COS_TIMEOUT'    => '15',
    ];

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var mixed */
    private $previousDbInstance;
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];
    /** @var list<array{0:string,1:string,2:string}> transport 收到的 (objectKey,imgData,type) */
    private array $transportCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_imgup_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $this->previousEnvConfig = EnvConfig::all();
        $this->previousDbInstance = wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->getValue();
        $this->transportCalls = [];
    }

    protected function tearDown(): void
    {
        $this->restoreProxyEnv();
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $this->previousDbInstance);
        EnvConfig::setForTesting($this->previousEnvConfig);
        Logger::reset();
        $this->removeTree($this->tmpDir);
        parent::tearDown();
    }

    // ── upload() 编排 + decode 细节 ──────────────────────────────

    public function testUrlEncodedDataUriIsDecodedBeforeValidation(): void
    {
        $encoded = urlencode('data:image/png;base64,' . self::ONE_PIXEL_PNG);
        self::assertStringStartsWith('data%3A', $encoded, '前置条件：输入须为 urlencoded 形态');

        $result = $this->uploadWithSpy($encoded, 'user');

        self::assertNull($result['error']);
        self::assertSame(200, $result['status']);
        self::assertSame('https://img.test/x', $result['url']);
        self::assertCount(1, $this->transportCalls);
        self::assertSame('png', $this->transportCalls[0][2], '解码后须按嗅探结果定 png');
    }

    public function testSuccessfulUploadReturnsTransportUrlAndRandomPngObjectKey(): void
    {
        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'user');

        self::assertSame(['error' => null, 'status' => 200, 'url' => 'https://img.test/x'], $result);
        self::assertCount(1, $this->transportCalls);
        [$objectKey, $imgData, $type] = $this->transportCalls[0];
        self::assertMatchesRegularExpression(
            '#^uploads/user/\d{4}/\d{2}-\d{2}/[0-9a-f]{32}\.png$#',
            $objectKey,
            'objectKey 必须含 日期分区 + 32hex 随机名 + 嗅探扩展名'
        );
        self::assertSame(base64_decode(self::ONE_PIXEL_PNG, true), $imgData, 'transport 须收到原始二进制');
        self::assertSame('png', $type);
    }

    public function testRandomFilenamesDifferBetweenUploads(): void
    {
        $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'user');
        $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'user');

        self::assertCount(2, $this->transportCalls);
        self::assertNotSame(
            $this->transportCalls[0][0],
            $this->transportCalls[1][0],
            'random_bytes 文件名不得重复（重命名安全）'
        );
    }

    public function testSubDirectoryIsTrimmedOfSlashes(): void
    {
        $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, '/nested/dir/');

        self::assertStringStartsWith('uploads/nested/dir/', $this->transportCalls[0][0]);
    }

    public function testAllowedMimeButCorruptImageDataIsRejected(): void
    {
        $result = $this->uploadWithSpy('data:image/png;base64,' . base64_encode(self::TRUNCATED_PNG));

        self::assertSame('图片数据无效', $result['error']);
        self::assertSame(400, $result['status']);
        self::assertCount(0, $this->transportCalls, '校验失败不得触达 transport');
    }

    public function testHeicHeaderCannotBecomeAnUploadedImage(): void
    {
        $heifPayload = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00" . str_repeat("\x00", 32);
        $result = $this->uploadWithSpy('data:image/heic;base64,' . base64_encode($heifPayload));

        self::assertSame(400, $result['status']);
        self::assertStringContainsString('转换为 JPG 或 PNG', $result['error']);
        self::assertSame([], $this->transportCalls);
    }

    public function testHeifHeaderCannotBecomeAnUploadedImage(): void
    {
        $heifPayload = "\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00" . str_repeat("\x00", 32);
        $result = $this->uploadWithSpy('data:image/heif;base64,' . base64_encode($heifPayload));

        self::assertSame(400, $result['status']);
        self::assertStringContainsString('转换为 JPG 或 PNG', $result['error']);
        self::assertSame([], $this->transportCalls);
    }

    public function testDeclaredTypeNeverOverridesServerMimeSniff(): void
    {
        // 声明 jpeg 但载荷是 heic ftyp：服务端嗅探为权威，扩展名跟随检测到的 heic
        $heifPayload = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00" . str_repeat("\x00", 32);
        $result = $this->uploadWithSpy('data:image/jpeg;base64,' . base64_encode($heifPayload));

        self::assertSame(400, $result['status']);
        self::assertStringContainsString('转换为 JPG 或 PNG', $result['error']);
        self::assertSame([], $this->transportCalls);
    }

    // ── buildUploadObjectKey：openid 绑定段 ──────────────────────

    public function testValidOpenidAppendsSubjectSegmentToObjectKey(): void
    {
        $openid = 'oUser_123-XYZ';
        $db = new RecordingFakeDatabase(['openid' => $openid, 'username' => 'active']);
        $this->injectDb($db);

        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);

        self::assertNull($result['error']);
        self::assertMatchesRegularExpression(
            '#^uploads/wechat/\d{4}/\d{2}-\d{2}/oUser_123-XYZ/[0-9a-f]{32}\.png$#',
            $this->transportCalls[0][0],
            'openid 合法时 objectKey 须含主体段'
        );
    }

    public function testOpenidBoundariesAcrossShapeCheckAndGuardLimit(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): array {
            return ['openid' => (string) $params[0], 'username' => 'active'];
        });
        $this->injectDb($db);

        // 64 字符：过 objectKey 形状校验 + 过守卫 64 上限 → 成功
        $ok = str_repeat('a', 64);
        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $ok);
        self::assertNull($result['error'], '64 字符 openid 必须放行');
        self::assertStringContainsString('/' . $ok . '/', $this->transportCalls[0][0]);

        // 129 字符：objectKey 形状校验直接拒绝（不触 DB、不开事务）
        $result2 = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', str_repeat('a', 129));
        self::assertSame('Server error', $result2['error']);
        self::assertSame(500, $result2['status'], '129 字符 openid 必须被形状校验拒绝');

        // 65 字符：过形状校验但超守卫 64 上限 → 守卫抛错 → 事务回滚 500
        $result3 = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', str_repeat('b', 65));
        self::assertSame('图片上传失败，请稍后重试', $result3['error']);
        self::assertSame(500, $result3['status'], '65 字符 openid 须被账户守卫拒绝');

        self::assertSame(
            ['begin', 'commit', 'begin', 'rollback'],
            $db->calls,
            '64 字符成功提交、129 字符不触 DB、65 字符事务回滚'
        );
    }

    public function testInvalidOpenidRejectedBeforeTransportAndWithoutDb(): void
    {
        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', 'bad openid!');

        self::assertSame('Server error', $result['error']);
        self::assertSame(500, $result['status']);
        self::assertCount(0, $this->transportCalls, 'openid 非法不得触达 transport');
    }

    // ── uploadAccountBoundImage：事务与守卫 ──────────────────────

    public function testAccountBoundUploadLocksAccountAndCommits(): void
    {
        $openid = 'oBoundUser001';
        $db = new RecordingFakeDatabase(['openid' => $openid, 'username' => 'active']);
        $this->injectDb($db);

        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);

        self::assertSame(200, $result['status']);
        self::assertSame(['begin', 'commit'], $db->calls, '绑定上传须 begin→(锁账户)→commit');
        self::assertCount(1, $db->queries);
        self::assertStringContainsString('FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame([$openid], $db->queries[0]['params'], '锁账户查询须以 openid 为主体参数');
    }

    public function testAccountBoundUploadRollsBackAndPassesThroughTransportError(): void
    {
        $openid = 'oBoundUser002';
        $db = new RecordingFakeDatabase(['openid' => $openid, 'username' => 'active']);
        $this->injectDb($db);

        $failTransport = static function (): array {
            return ['error' => '图片服务配置缺失，请联系管理员', 'status' => 503, 'url' => null];
        };
        $result = (new ImageUpload($failTransport))
            ->upload('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);

        self::assertSame('图片服务配置缺失，请联系管理员', $result['error'], 'transport 错误须原样透传');
        self::assertSame(503, $result['status'], 'transport status 须原样透传');
        self::assertNull($result['url']);
        self::assertSame(['begin', 'rollback'], $db->calls, 'transport 失败须回滚账户锁');
    }

    public function testAccountBoundUploadRollsBackWhenGuardRejectsMissingAccount(): void
    {
        $openid = 'oGhostUser003';
        $db = new RecordingFakeDatabase(null); // 查无此账户
        $this->injectDb($db);

        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);

        self::assertSame('图片上传失败，请稍后重试', $result['error']);
        self::assertSame(500, $result['status']);
        self::assertSame(['begin', 'rollback'], $db->calls, '守卫抛错须回滚事务');
        self::assertCount(0, $this->transportCalls, '账户不可用不得触达 transport');
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[ImageUpload] account-bound upload failed: account subject is unavailable', $log);
    }

    public function testAccountBoundUploadRollsBackWhenTransportThrows(): void
    {
        $openid = 'oBoundUser004';
        $db = new RecordingFakeDatabase(['openid' => $openid, 'username' => 'active']);
        $this->injectDb($db);

        $throwing = static function (): array {
            throw new RuntimeException('transport exploded');
        };
        $result = (new ImageUpload($throwing))
            ->upload('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);

        self::assertSame('图片上传失败，请稍后重试', $result['error']);
        self::assertSame(500, $result['status']);
        self::assertSame(['begin', 'rollback'], $db->calls);
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[ImageUpload] account-bound upload failed: transport exploded', $log);
    }

    public function testAnonymousUploadBypassesDatabaseEntirely(): void
    {
        $db = new RecordingFakeDatabase(static function (): array {
            throw new RuntimeException('db must not be touched for anonymous upload');
        });
        $this->injectDb($db);

        $result = $this->uploadWithSpy('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'user', null);

        self::assertSame(200, $result['status']);
        self::assertSame([], $db->calls, 'openid=null 不得开启事务');
        self::assertSame([], $db->queries, 'openid=null 不得查询账户');
    }

    // ── uploadToCos：配置缺失与传输失败 ──────────────────────────

    public function testUploadToCosFailsClosedWhenCosConfigMissing(): void
    {
        EnvConfig::setForTesting(['SITE_NAME' => 'no-cos-keys']);
        self::assertFileDoesNotExist(APP_ROOT . '/.env.php', '前置条件：项目树无 .env.php 兜底');

        $result = (new ImageUpload())->upload('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'user');

        self::assertSame('图片服务配置缺失，请联系管理员', $result['error']);
        self::assertSame(500, $result['status']);
        self::assertNull($result['url']);
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[ImageUpload] COS config missing for upload', $log);
    }

    public function testUploadToCosBuildsSignedRequestAndReturns502WhenEndpointRefused(): void
    {
        EnvConfig::setForTesting(self::COS_ENV);
        $this->forceConnectionRefused();

        $result = (new ImageUpload())->upload('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'user');

        self::assertSame('图片上传失败，请稍后重试', $result['error']);
        self::assertSame(502, $result['status'], 'curl 失败须映射 502');
        self::assertNull($result['url']);
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[ImageUpload] COS upload curl failed', $log);
    }

    public function testUploadToCosRollsBackAccountLockWhenTransportFails(): void
    {
        EnvConfig::setForTesting(self::COS_ENV);
        $this->forceConnectionRefused();
        $openid = 'oBoundUser005';
        $db = new RecordingFakeDatabase(['openid' => $openid, 'username' => 'active']);
        $this->injectDb($db);

        $result = (new ImageUpload())->upload('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);

        self::assertSame(502, $result['status']);
        self::assertSame(['begin', 'rollback'], $db->calls, 'COS 502 须回滚账户锁而非提交');
    }

    // ── loadCosConfig：EnvConfig 键数阈值 + .env.php 兜底 ─────────

    public function testLoadCosConfigShortCircuitsWhenEnvProvidesEnoughKeys(): void
    {
        EnvConfig::setForTesting(self::COS_ENV); // 7 键 ≥5 → 不读盘

        $config = $this->invokeStaticPrivate('loadCosConfig');

        self::assertSame('fixture-storage-id', $config['COS_SECRET_ID']);
        self::assertSame('public-read', $config['COS_OBJECT_ACL']);
        self::assertSame('https://img.example.test', $config['COS_BASE_URL']);
    }

    public function testLoadCosConfigFallsBackToDotEnvFileForMissingKeys(): void
    {
        $envFile = APP_ROOT . '/.env.php';
        self::assertFileDoesNotExist($envFile, '前置条件：本用例临时创建 .env.php，不得预先存在');

        // EnvConfig 只给 2 个键（<5 → 触发文件兜底），文件补齐其余键
        EnvConfig::setForTesting([
            'COS_SECRET_ID' => 'env-secret-id',
            'COS_REGION'    => 'ap-env-region',
        ]);
        file_put_contents($envFile, '<?php return ' . var_export([
            'COS_SECRET_ID'  => 'file-secret-id-should-not-win',
            'COS_SECRET_KEY' => 'file-secret-key',
            'COS_REGION'     => 'ap-file-region-should-not-win',
            'COS_BUCKET'     => 'file-bucket-1250000000',
            'COS_BASE_URL'   => 'https://file-cdn.example',
            'COS_TIMEOUT'    => 9,
        ], true) . ';');

        try {
            $config = $this->invokeStaticPrivate('loadCosConfig');
        } finally {
            @unlink($envFile);
            EnvConfig::resetForTesting();
        }

        self::assertSame('env-secret-id', $config['COS_SECRET_ID'], 'EnvConfig 已有键不被文件覆盖');
        self::assertSame('ap-env-region', $config['COS_REGION']);
        self::assertSame('file-secret-key', $config['COS_SECRET_KEY'], '缺失键从 .env.php 补齐');
        self::assertSame('file-bucket-1250000000', $config['COS_BUCKET']);
        self::assertSame('https://file-cdn.example', $config['COS_BASE_URL']);
        self::assertSame(9, $config['COS_TIMEOUT']);
    }

    public function testLoadCosConfigReturnsPartialWhenNoFallbackFile(): void
    {
        EnvConfig::setForTesting(['COS_SECRET_ID' => 'only-id']);
        self::assertFileDoesNotExist(APP_ROOT . '/.env.php');

        $config = $this->invokeStaticPrivate('loadCosConfig');

        self::assertSame(['COS_SECRET_ID' => 'only-id'], $config, '无兜底文件时返回已收集的部分键');
    }

    public function testLoadCosConfigIgnoresEmptyStringEnvValues(): void
    {
        EnvConfig::setForTesting([
            'COS_SECRET_ID'  => '',
            'COS_SECRET_KEY' => 'real-key',
        ]);

        $config = $this->invokeStaticPrivate('loadCosConfig');

        self::assertArrayNotHasKey('COS_SECRET_ID', $config, '空串环境值不得计入配置');
        self::assertSame('real-key', $config['COS_SECRET_KEY']);
    }

    // ── mapMimeType / isHeifPayload 全表 ─────────────────────────

    /** @return array<string, array{0:string,1:string}> */
    public static function mimeMapProvider(): array
    {
        return [
            'jpg'    => ['jpg', 'image/jpeg'],
            'jpeg'   => ['jpeg', 'image/jpeg'],
            'png'    => ['png', 'image/png'],
            'gif'    => ['gif', 'image/gif'],
            'bmp'    => ['bmp', 'image/bmp'],
            'webp'   => ['webp', 'image/webp'],
            'heic'   => ['heic', 'image/heic'],
            'heif'   => ['heif', 'image/heif'],
            'upper'  => ['PNG', 'image/png'],
            'unknown' => ['svg', 'application/octet-stream'],
        ];
    }

    /** @dataProvider mimeMapProvider */
    public function testMapMimeTypeCoversAllExtensions(string $type, string $expected): void
    {
        self::assertSame($expected, $this->invokeStaticPrivate('mapMimeType', $type));
    }

    /** @return array<string, array{0:string,1:bool}> */
    public static function heifBrandFullProvider(): array
    {
        $mk = static function (string $brand): string {
            return "\x00\x00\x00\x00" . $brand . "\x00\x00\x00\x00";
        };
        return [
            'ftypheic' => [$mk('ftypheic'), true],
            'ftypheix' => [$mk('ftypheix'), true],
            'ftyphevc' => [$mk('ftyphevc'), true],
            'ftyphevx' => [$mk('ftyphevx'), true],
            'ftypheim' => [$mk('ftypheim'), true],
            'ftypheis' => [$mk('ftypheis'), true],
            'ftypheif' => [$mk('ftypheif'), true],
            'ftypmif1' => [$mk('ftypmif1'), true],
            'ftypmsf1' => [$mk('ftypmsf1'), true],
            'ftypmp42' => [$mk('ftypmp42'), false],
            'wrong offset' => ['xx' . $mk('ftypheic'), false],
            'short'      => ["\x00\x00\x00\x18ftyphe", false],
            'empty'      => ['', false],
        ];
    }

    /** @dataProvider heifBrandFullProvider */
    public function testIsHeifPayloadMatchesAllNineBrandsAtFixedOffset(string $payload, bool $expected): void
    {
        self::assertSame($expected, $this->invokeStaticPrivate('isHeifPayload', $payload));
    }

    // ── helpers ──────────────────────────────────────────────────

    /** @return array{error:?string,status:int,url:?string} */
    private function uploadWithSpy(string $base64Input, string $subDir = 'user', ?string $openid = null): array
    {
        $spy = function (string $objectKey, string $imgData, string $type): array {
            $this->transportCalls[] = [$objectKey, $imgData, $type];
            return ['error' => null, 'status' => 200, 'url' => 'https://img.test/x'];
        };
        return (new ImageUpload($spy))->upload($base64Input, $subDir, $openid);
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
    }

    /** @return mixed */
    private function invokeStaticPrivate(string $method, ...$args)
    {
        $m = wxc_test_accessible(new ReflectionMethod(ImageUpload::class, $method));
        return $m->invoke(null, ...$args);
    }

    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            if (!array_key_exists($name, $this->previousProxyEnv)) {
                $this->previousProxyEnv[$name] = getenv($name);
            }
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            if (!array_key_exists($name, $this->previousProxyEnv)) {
                $this->previousProxyEnv[$name] = getenv($name);
            }
            putenv($name);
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

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? @rmdir((string) $file) : @unlink((string) $file);
        }
        @rmdir($dir);
    }
}

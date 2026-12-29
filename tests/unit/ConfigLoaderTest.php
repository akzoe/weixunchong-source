<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * ConfigLoader 单元测试
 *
 * 覆盖：
 * - load() 缓存 + 错误场景
 * - getPlans / getSpecies / isValidPlan
 * - getTimeout 默认值回退
 */
final class ConfigLoaderTest extends TestCase
{
    private ?string $tempConfigDir = null;

    /** @var resource|null */
    private $serverProc = null;

    protected function tearDown(): void
    {
        ConfigLoader::clear();
        ConfigLoader::init(APP_ROOT . '/config');

        if ($this->tempConfigDir !== null) {
            $this->removeDirectory($this->tempConfigDir);
            $this->tempConfigDir = null;
        }

        parent::tearDown();
    }

    // ── load ──────────────────────────────────────────────────────

    public function testLoadPlansReturnsArray(): void
    {
        $plans = ConfigLoader::load('plans');
        $this->assertIsArray($plans);
        $this->assertArrayHasKey('standard', $plans);
    }

    public function testLoadSpeciesReturnsArray(): void
    {
        $species = ConfigLoader::load('species');
        $this->assertIsArray($species);
        $this->assertArrayHasKey('CAT', $species);
        $this->assertArrayHasKey('DOG', $species);
    }

    public function testLoadRejectsPathTraversal(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/无效的配置名称/');
        ConfigLoader::load('../secrets');
    }

    public function testLoadRejectsDotSeparator(): void
    {
        $this->expectException(RuntimeException::class);
        ConfigLoader::load('plans.backup');
    }

    public function testLoadMissingFileThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/配置文件不存在/');
        ConfigLoader::load('nonexistent_config_' . uniqid());
    }

    public function testInitDefaultPathResolvesRepoConfigDir(): void
    {
        // init(null) 的默认路径必须是 <repo>/config；
        // 拼接顺序错位会变成 '/config<repo>' 之类的坏路径。
        ConfigLoader::init();
        ConfigLoader::clear();

        $plans = ConfigLoader::load('plans');
        $this->assertArrayHasKey('standard', $plans);
    }

    public function testClearNamedConfigOnlyDropsThatCacheEntry(): void
    {
        $dir = $this->createTempConfigDir();
        $this->writeConfig($dir, 'sample', ['version' => 1]);
        $this->writeConfig($dir, 'other', ['version' => 1]);

        ConfigLoader::init($dir);
        ConfigLoader::clear();

        $this->assertSame(['version' => 1], ConfigLoader::load('sample'));
        $this->assertSame(['version' => 1], ConfigLoader::load('other'));

        $this->writeConfig($dir, 'sample', ['version' => 2]);
        $this->writeConfig($dir, 'other', ['version' => 2]);

        ConfigLoader::clear('sample');

        $this->assertSame(['version' => 2], ConfigLoader::load('sample'));
        $this->assertSame(['version' => 1], ConfigLoader::load('other'));

        ConfigLoader::clear();

        $this->assertSame(['version' => 2], ConfigLoader::load('other'));
    }

    public function testClearRejectsInvalidConfigName(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/无效的配置名称/');
        ConfigLoader::clear('../plans');
    }

    // ── getPlans ──────────────────────────────────────────────────

    public function testGetPlansAllReturnsMap(): void
    {
        $plans = ConfigLoader::getPlans();
        $this->assertArrayHasKey('standard', $plans);
        $this->assertArrayHasKey('enhanced', $plans);
    }

    public function testGetPlansByKeyReturnsSingle(): void
    {
        $plan = ConfigLoader::getPlans('standard');
        $this->assertSame(138, $plan['price']);
    }

    public function testGetPlansUnknownKeyReturnsEmpty(): void
    {
        $this->assertSame([], ConfigLoader::getPlans('unknown'));
    }

    // ── isValidPlan ───────────────────────────────────────────────

    public function testIsValidPlan(): void
    {
        $this->assertTrue(ConfigLoader::isValidPlan('standard'));
        $this->assertTrue(ConfigLoader::isValidPlan('enhanced'));
        $this->assertFalse(ConfigLoader::isValidPlan('unknown'));
        $this->assertFalse(ConfigLoader::isValidPlan(''));
    }

    // ── getSpecies ────────────────────────────────────────────────

    public function testGetSpeciesByKeyIsCaseInsensitive(): void
    {
        $cat1 = ConfigLoader::getSpecies('CAT');
        $cat2 = ConfigLoader::getSpecies('cat');
        $this->assertSame($cat1, $cat2);
        $this->assertSame('猫咪', $cat1['name']);
    }

    public function testGetSpeciesUnknownReturnsEmpty(): void
    {
        $this->assertSame([], ConfigLoader::getSpecies('FISH'));
    }

    // ── getTimeout ────────────────────────────────────────────────

    public function testGetTimeoutReturnsConfiguredValue(): void
    {
        $this->assertSame(1800, ConfigLoader::getTimeout('payment.checkout_guard_ttl'));
        $this->assertSame(300, ConfigLoader::getTimeout('payment.checkout_restart_grace'));
        $this->assertSame(7200, ConfigLoader::getTimeout('csrf.max_age'));
    }

    public function testGetTimeoutReturnsDefault(): void
    {
        $this->assertSame(42, ConfigLoader::getTimeout('nonexistent.key', 42));
        $this->assertNull(ConfigLoader::getTimeout('nonexistent.key'));
    }

    public function testGetTimeoutArrayValue(): void
    {
        $backoff = ConfigLoader::getTimeout('voucher.retry_backoff');
        $this->assertIsArray($backoff);
        $this->assertSame([60, 300, 900, 3600, 86400], $backoff);
    }

    public function testForgettingAppRootNoLongerTurnsGuardedConfigIntoForbidden(): void
    {
        // 模拟网页入口：index.php 不定义 APP_ROOT，只经 ConfigLoader 读 config/plans.php。
        $dir = $this->createTempConfigDir();
        file_put_contents($dir . '/index.php', strtr(<<<'PHP'
<?php
if (isset($_GET['__ping'])) { echo 'configloader-php-s'; return; }
require '__ROOT__/core/ConfigLoader.php';
if (isset($_GET['direct'])) {
    require '__ROOT__/config/plans.php';
    echo 'direct-loaded';
    return;
}
$plans = ConfigLoader::load('plans');
echo isset($plans['standard']) ? 'guarded-loaded' : 'empty';
PHP
        , ['__ROOT__' => APP_ROOT]));

        $port = $this->startServer($dir);
        try {
            [$status, $body] = $this->httpGet('http://127.0.0.1:' . $port . '/?direct=1');
            self::assertSame(403, $status, '绕过 ConfigLoader 直接访问 config 仍须 403');
            self::assertSame('Forbidden', trim($body));

            [$status, $body] = $this->httpGet('http://127.0.0.1:' . $port . '/?load=1');
            self::assertSame(200, $status, '经 ConfigLoader 加载不应被直访保护误伤');
            self::assertSame('guarded-loaded', trim($body));
        } finally {
            $this->stopServer();
        }
    }

    private function startServer(string $docroot): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->serverProc = proc_open(sprintf(
            '%s -S 127.0.0.1:%d -t %s %s',
            escapeshellarg(PHP_BINARY),
            $port,
            escapeshellarg($docroot),
            escapeshellarg($docroot . '/index.php')
        ), [
            0 => ['pipe', 'r'],
            1 => ['file', $docroot . '/server-out.log', 'a'],
            2 => ['file', $docroot . '/server-err.log', 'a'],
        ], $pipes);
        self::assertIsResource($this->serverProc, 'php -S 启动失败');
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $port . '/?__ping',
            'configloader-php-s',
            $docroot . '/server-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
        return $port;
    }

    private function stopServer(): void
    {
        if (is_resource($this->serverProc)) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
        }
        $this->serverProc = null;
    }

    /** @return array{0:int,1:string} */
    private function httpGet(string $url): array
    {
        $body = (string) @file_get_contents($url, false, stream_context_create(['http' => [
            'timeout' => 5,
            'ignore_errors' => true,
        ]]));
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
                $status = (int) $match[1];
            }
        }
        return [$status, $body];
    }

    private function createTempConfigDir(): string
    {
        $base = APP_ROOT . '/tmp';
        if (!is_dir($base)) {
            mkdir($base, 0777, true);
        }

        $dir = $base . '/' . date('Ymd_His') . '_config_loader_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $this->tempConfigDir = $dir;
        return $dir;
    }

    private function writeConfig(string $dir, string $name, array $config): void
    {
        $file = $dir . '/' . $name . '.php';
        file_put_contents($file, '<?php return ' . var_export($config, true) . ';');
        clearstatcache(true, $file);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}

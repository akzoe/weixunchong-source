<?php
/**
 * PHPUnit Bootstrap — tests/bootstrap.php
 *
 * 职责：
 *   1. 定义 APP_ROOT 常量
 *   2. 若存在 .env.php.test，通过 APP_CONFIG_PATH 显式指向它
 *   3. 注册核心类自动加载器
 *   4. 初始化 ConfigLoader
 *
 * DB 串库防护：
 *   - 集成测试 base 类中校验（单元测试不触 DB）
 *
 * 不做：
 *   - 不启动 session（测试按需启动）
 *   - 不初始化 View
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

// 若存在测试环境配置则显式使用；否则走 EnvConfig 默认 fallback（项目内 .env.php）。
// 已预设 APP_CONFIG_PATH 时不得覆盖：cli-server fixture（如 wxpreview-router）会
// 先按 ?__scenario= 选择专用 env 文件再 require 本 bootstrap，无条件 putenv 会把
// 场景配置冲回 .env.php.test（noauth 场景失效）。
$testEnvFile = APP_ROOT . '/.env.php.test';
if (is_file($testEnvFile) && getenv('APP_CONFIG_PATH') === false) {
    putenv('APP_CONFIG_PATH=' . $testEnvFile);
}
putenv('APP_ENV=testing');
// PetMaterialDelivery checks ENV directly: PHPUnit must use the same isolated test mode.
putenv('ENV=testing');

// CLI 下任何 stdout 输出都会令 headers_sent() 为真；session_start() 默认要发
// Set-Cookie 与 cache limiter 头而失败。关闭二者后启动会话不产生任何 header，
// 测试在随机顺序 / stderr=false（如 Infection 生成的 phpunit 配置）下仍可随时
// session_start()，与执行顺序无关。仅影响测试进程。
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.cache_limiter', '');

// session_regenerate_id() / http_response_code() 无条件检查 headers_sent()，
// 仅靠 ini 无法免疫 stdout 输出。缓冲 stdout 层使 headers_sent 恒为 false。
// 仅在 Infection 生成的 phpunit 进程启用（其配置强制 stderr=false，输出走
// stdout）：通过 argv 中出现 infection 配置路径识别。常规 composer test
// 走 stderr=true，stderr 本就不经 ob；测试 spawn 的 worker 子进程 argv 不含
// infection，管道握手不受影响。
$wxcArgv = implode("\x00", $_SERVER['argv'] ?? []);
if (strpos($wxcArgv, 'infection') !== false) {
    ob_start();
}
unset($wxcArgv);

// 项目核心类解析：顶层 core/{class}.php（与 index.php 一致）优先，
// 再递归 core/ 子目录按类名兜底。
// 测试环境增强：生产代码在文件顶部显式 require_once 依赖链，但 contract 测试常直接
// 引用 core/model 等子目录类却漏 require，旧 autoloader 只认顶层会逼测试靠同进程
// 其它测试「搭便车」加载，在那些测试被删/改后突然 RED（见 StatusEnumContractTest）。
// 递归解析消除此脆弱性。只改测试 bootstrap，不动生产 index.php（保持显式 require 纪律）。
function wxc_test_resolve_core_class(string $class): ?string
{
    if ($class === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class) !== 1) {
        return null;
    }

    $verify = static function (string $path): ?string {
        if (!is_file($path)) {
            return null;
        }
        $real = realpath($path);
        return ($real !== false && strpos($real, APP_ROOT . DIRECTORY_SEPARATOR) === 0) ? $real : null;
    };

    $top = $verify(APP_ROOT . '/core/' . $class . '.php');
    if ($top !== null) {
        return $top;
    }

    static $subdirMap = null;
    if ($subdirMap === null) {
        $subdirMap = [];
        $coreDir = APP_ROOT . '/core';
        if (is_dir($coreDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($coreDir, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'php') {
                    $base = $fileInfo->getBasename('.php');
                    if (!isset($subdirMap[$base])) {
                        $subdirMap[$base] = $fileInfo->getPathname();
                    }
                }
            }
        }
    }

    return isset($subdirMap[$class]) ? $verify($subdirMap[$class]) : null;
}

/** PHP 7.4 反射默认拦 private；8.1 起可直接读写。测试一律打开。 */
function wxc_test_accessible($reflector)
{
    if ($reflector instanceof ReflectionMethod || $reflector instanceof ReflectionProperty) {
        $reflector->setAccessible(true);
    }
    return $reflector;
}

function wxc_test_database_instance_property(): ReflectionProperty
{
    return wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'));
}

trait ReadsTestResponse
{
    private function headersOf(Response $response): array
    {
        return (array) wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'))->getValue($response);
    }

    private function statusOf(Response $response): int
    {
        return (int) wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'))->getValue($response);
    }

    private function bodyOf(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}

spl_autoload_register(function ($class) {
    $file = wxc_test_resolve_core_class((string) $class);
    if ($file !== null) {
        require_once $file;
    }
});

// composer 自动加载（如已安装）
$composerAutoload = APP_ROOT . '/vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}

// ConfigLoader 初始化
if (class_exists('ConfigLoader')) {
    ConfigLoader::init(APP_ROOT . '/config');
}

// Every PHPUnit/fixture process uses private test rate and ticket state. Children
// inherit the scope; only its creating PID may remove it on shutdown. HTTP
// fixtures already have a validated WXC_VERIFY_RUNTIME_DIR and keep that scope.
function wxc_test_rate_limit_dir(): string
{
    $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, 'storageDir'));
    return rtrim((string) $property->getValue(null), '/') . '/';
}

function wxc_test_reset_rate_state(bool $clear = true): void
{
    $directory = $GLOBALS['wxc_test_rate_scope'] ?? null;
    if (!is_string($directory)) { return; }
    $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, 'storageDir'));
    $property->setValue(null, $directory . '/');
    foreach (['backendFailureCount', 'lastCleanupAt'] as $name) {
        wxc_test_accessible(new ReflectionProperty(RateLimiter::class, $name))->setValue(null, 0);
    }
    if ($clear) foreach (glob($directory . '/*.txt') ?: [] as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
    if (class_exists('DashboardTicket')) {
        wxc_test_accessible(new ReflectionProperty(DashboardTicket::class, 'storageDirectory'))->setValue(null, $directory . '/dashboard_ticket');
        if ($clear) foreach (glob($directory . '/dashboard_ticket/*.json') ?: [] as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
    }
}

if ((string) getenv('WXC_VERIFY_RUNTIME_DIR') === '' && class_exists('RateLimiter')) {
    $testRateDirectory = (string) getenv('WXC_TEST_RATE_DIR');
    $testRateOwned = false;
    if ($testRateDirectory === '') {
        $testRateDirectory = realpath(sys_get_temp_dir()) . '/wxc-test-rates-' . getmypid() . '-' . bin2hex(random_bytes(6));
        if (!mkdir($testRateDirectory, 0700)) { throw new RuntimeException('Test rate scope unavailable'); }
        file_put_contents($testRateDirectory . '/.scope', (string) getmypid());
        putenv('WXC_TEST_RATE_DIR=' . $testRateDirectory);
        $testRateOwned = true;
    }
    $testRateResolved = realpath($testRateDirectory);
    if ($testRateResolved === false || strpos($testRateResolved, rtrim((string) realpath(sys_get_temp_dir()), '/') . '/wxc-test-rates-') !== 0
        || preg_match('/^wxc-test-rates-[0-9]+-[a-f0-9]{12}$/', basename($testRateResolved)) !== 1
        || !is_file($testRateResolved . '/.scope')) {
        throw new RuntimeException('Refusing non-private test rate scope');
    }
    $GLOBALS['wxc_test_rate_scope'] = $testRateResolved;
    wxc_test_reset_rate_state(false);
    if ($testRateOwned) {
        register_shutdown_function(static function () use ($testRateResolved): void {
            if (!is_dir($testRateResolved) || trim((string) file_get_contents($testRateResolved . '/.scope')) !== (string) getmypid()) { return; }
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testRateResolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isLink() || $file->isFile()) { unlink($file->getPathname()); }
                elseif ($file->isDir()) { rmdir($file->getPathname()); }
            }
            rmdir($testRateResolved);
        });
    }
    unset($testRateDirectory, $testRateResolved, $testRateOwned);
} elseif ((string) getenv('WXC_VERIFY_RUNTIME_DIR') !== '' && class_exists('RateLimiter')) {
    $testHttpScope = realpath((string) getenv('WXC_VERIFY_RUNTIME_DIR'));
    if ($testHttpScope === false || wxc_test_rate_limit_dir() !== $testHttpScope . '/rate_limit/') {
        throw new RuntimeException('HTTP runtime must be initialized before test bootstrap');
    }
    unset($testHttpScope);
}

// PHPUnit 扩展类（phpunit.xml <extensions> 引用）
require_once __DIR__ . '/support/TestStateResetHook.php';

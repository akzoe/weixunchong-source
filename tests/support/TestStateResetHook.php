<?php
declare(strict_types=1);

/**
 * 每个测试结束后统一回收进程级状态，阻断跨文件污染：
 *   · $_SESSION/$_GET/$_POST/$_COOKIE/$_REQUEST/$_FILES —— 登录态与输入残留
 *   · $_SERVER —— 恢复为扩展构造时的快照（REQUEST_URI/UA/PHP_SELF 等）
 *   · http_response_code —— CLI 下进程级持久，302/404 会泄漏给下一个测试
 *   · EnvConfig / Auth / Database / EnvDetector / ConfigLoader —— 测试用
 *     反射注入的静态缓存不随测试结束自动还原
 *
 * ponytail: 全局兜底而非逐文件补 tearDown —— 新测试默认被覆盖；
 *           依赖上一个测试残留状态的用例属隐性耦合，应改为显式自建。
 */

// 子进程 worker（subprocess.php / fixtures router）同样加载本 bootstrap，
// 但没有 PHPUnit 上下文；接口缺失时跳过定义而不是 fatal。
if (!interface_exists(PHPUnit\Runner\AfterTestHook::class)) {
    return;
}

final class TestStateResetHook implements PHPUnit\Runner\AfterTestHook
{
    /** @var array<string,mixed> */
    private array $serverBaseline;

    public function __construct()
    {
        $this->serverBaseline = $_SERVER;
    }

    public function executeAfterTest(string $test, float $time): void
    {
        $_SESSION = [];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_REQUEST = [];
        $_FILES = [];
        $_SERVER = $this->serverBaseline;
        http_response_code(200);

        if (class_exists(EnvConfig::class)) {
            EnvConfig::resetForTesting();
            // .env.php.test 的 DEBUG_AUTO_LOGIN 会让 Auth::ensureDebugSession 给匿名
            // 请求注入 TEST_OPENID；套件默认匿名语义，需要登录态的用例显式注入
            // $_SESSION['OPENID'] 或自行 override(true)。
            EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        }
        self::resetStatic(EnvDetector::class, 'cached');
        self::resetStatic(Auth::class, 'config');
        self::resetStatic(Auth::class, 'db');
        self::resetDatabase();
        if (class_exists(ConfigLoader::class)) {
            ConfigLoader::init(APP_ROOT . '/config');
        }
        if (function_exists('wxc_test_reset_rate_state')) { wxc_test_reset_rate_state(); }
    }

    private static function resetDatabase(): void
    {
        if (!class_exists(Database::class)) {
            return;
        }
        $property = new ReflectionProperty(Database::class, 'instance');
        $property->setAccessible(true);
        $database = $property->getValue(null);
        if ($database instanceof Database) {
            $connectionProperty = new ReflectionProperty(Database::class, 'conn');
            $connectionProperty->setAccessible(true);
            $connection = $connectionProperty->getValue($database);
            if ($connection instanceof mysqli) {
                // PHPUnit retains TestCase objects (and their $db properties) until
                // the suite ends. Clearing only the singleton leaks one connection
                // per test and exhausts MySQL's connection limit mid-suite.
                try {
                    $connection->close();
                } catch (Throwable $error) {
                    // A test may already have closed its connection deliberately.
                }
            }
        }
        $property->setValue(null, null);
    }

    /** @param class-string $class */
    private static function resetStatic(string $class, string $property): void
    {
        if (!class_exists($class)) {
            return;
        }
        try {
            $prop = new ReflectionProperty($class, $property);
            $prop->setAccessible(true);
            if ($prop->isStatic()) {
                $prop->setValue(null, null);
            }
        } catch (ReflectionException $e) {
            // 属性改名/不存在时静默跳过：兜底 hook 自身不得让套件失败
        }
    }
}

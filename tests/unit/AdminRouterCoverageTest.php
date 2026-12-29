<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/AdminRouter.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AdminRouter 刻画性覆盖测试（路由匹配 + 三类 dispatch 终端）。
 *
 * 覆盖：
 *  - load()/match()：显式加载、routes 空时懒加载、ajax 优先匹配、
 *    system action 匹配（仅 controller=system 时）、layout 兜底；
 *  - findAjaxRoute()：page 不匹配 continue、action_query 非空不匹配 continue、
 *    action_query=null 通配（refund_review）；
 *  - dispatch()：ajax → executeAjax（require_post 405 / 控制器执行后 exit）、
 *    system → executeSystem（同上）、layout → renderLayout（不 exit，
 *    header + controller->index + footer 全渲染）；
 *  - instantiate()：'request'（home）/ 'none'（orders）/ 'config'（system layout）。
 *
 * exit 路径的覆盖计量：
 *  - executeAjax/executeSystem 末尾的 exit 与 methodNotAllowed 本体在
 *    PHPUnit 进程内无法观测 → 经子进程断言行为（输出 + 进程终止）；
 *    子进程挂 register_shutdown_function 在 exit 时导出 pcov\collect()
 *    行命中数据，由 mergeSubprocessCoverage() 合回本测试的 CodeCoverage
 *    （仅统计 admin/AdminRouter.php）。无 pcov 的环境（docker php7.4）
 *    自动跳过导出与合并，行为断言不受影响。
 *  - dispatch() 的 ajax/system 分支另有用例外传播的进程内测试覆盖：
 *    DASHBOARD_CONFIG_PATH 指向会 throw 的探针文件，使控制器方法在
 *    executeAjax/executeSystem 到达 exit 前抛异常传播回 dispatch。
 *
 * 不可达分支说明（pcov 恒为未覆盖的死代码）：
 *  - dispatch() 中 executeAjax/executeSystem 调用后的两个 return、
 *    以及两处 methodNotAllowed() 调用后的 return——被调用方必然 exit/抛，
 *    属防御性死代码，非缺陷。
 *  - renderLayout 的 header/footer 为 require_once → 每个 layout dispatch
 *    用独立进程保证视图真实渲染。
 */
final class AdminRouterCoverageTest extends TestCase
{
    /** @var mixed */
    private $previousDbInstance;
    /** @var array{existed:bool,content:string,mtime:int} */
    private array $cacheBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousDbInstance = $prop->getValue();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = ['admin_auth_mode' => 'password', 'admin_username' => 'tester'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        EnvConfig::override('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH', password_hash('sec-ok-123', PASSWORD_BCRYPT));
        // 角色守护豁免要求 APP_ENV=testing 且 !Config::isProduction()。
        EnvConfig::override('ENV', 'test');
        Config::reload();
        DashboardConfig::reload();
        AdminRouter::load(APP_ROOT . '/admin/config/routes.php');

        // home 页 dispatch 会读写固定缓存文件；记录原状供恢复
        $cacheFile = APP_ROOT . '/tmp/dashboard_stats.cache';
        $this->cacheBefore = [
            'existed' => is_file($cacheFile),
            'content' => is_file($cacheFile) ? (string) file_get_contents($cacheFile) : '',
            'mtime' => is_file($cacheFile) ? (int) filemtime($cacheFile) : 0,
        ];
    }

    protected function tearDown(): void
    {
        $cacheFile = APP_ROOT . '/tmp/dashboard_stats.cache';
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }
        if ($this->cacheBefore['existed']) {
            file_put_contents($cacheFile, $this->cacheBefore['content']);
            @touch($cacheFile, $this->cacheBefore['mtime']);
        }
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        AdminRouter::load(APP_ROOT . '/admin/config/routes.php');
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        EnvConfig::resetForTesting();
        Config::reload();
        DashboardConfig::reload();
        parent::tearDown();
    }

    // ---------- helpers ----------

    private function injectDb(RecordingFakeDatabase $db): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
    }

    /** 清空已加载路由 → 验证 match() 懒加载 routes.php。 */
    private function resetRoutes(): void
    {
        wxc_test_accessible((new ReflectionClass(AdminRouter::class))->getProperty('routes'))
            ->setValue(null, []);
    }

    /**
     * @return array{stdout:string,stderr:string,code:int,covdump:string}
     */
    private function dispatchInSubprocess(string $scriptBody): array
    {
        $root = var_export(APP_ROOT, true);
        $routerFile = var_export(APP_ROOT . '/admin/AdminRouter.php', true);
        // 不预先创建文件：子进程写成功才存在，merge 时按存在性判断
        $dump = sys_get_temp_dir() . '/wxc_router_cov_' . bin2hex(random_bytes(6)) . '.ser';
        $dumpLit = var_export($dump, true);
        $code = <<<PHP
<?php
\$wxcCovDump = {$dumpLit};
if (function_exists('pcov\\start')) { pcov\\start(); }
register_shutdown_function(static function () use (\$wxcCovDump): void {
    if (function_exists('pcov\\collect')) {
        \$wxcAll = pcov\\collect();
        \$wxcFile = {$routerFile};
        if (isset(\$wxcAll[\$wxcFile])) {
            @file_put_contents(\$wxcCovDump, serialize([\$wxcFile => \$wxcAll[\$wxcFile]]));
        }
    }
});
require {$root} . '/tests/bootstrap.php';
require_once {$root} . '/admin/AdminRouter.php';
require_once {$root} . '/tests/unit/support/RecordingFakeDatabase.php';
\$wxcFake = new RecordingFakeDatabase(['ping' => 1], []);
\$wxcDb = new ReflectionProperty(Database::class, 'instance');
\$wxcDb->setAccessible(true);
\$wxcDb->setValue(null, \$wxcFake);
EnvConfig::override('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH', password_hash('sec-ok-123', PASSWORD_BCRYPT));
EnvConfig::override('ENV', 'test');
Config::reload();
DashboardConfig::reload();
session_start();
\$_SESSION = ['admin_auth_mode' => 'password', 'admin_username' => 'tester'];
\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
{$scriptBody}
\$_wxcConfig = ['base_path' => '/app/admin'];
AdminRouter::dispatch(new Request(), \$_wxcConfig);
echo 'REACHED-AFTER-DISPATCH';
PHP;
        $result = $this->runPhpCode($code);
        $result['covdump'] = $dump;
        return $result;
    }

    /**
     * 与 wxc_test_run_php 相同语义，但宿主有 pcov 时给子进程开启行覆盖采集，
     * 使 exit() 路径的行命中可被计量（shutdown function 在 exit 时仍会执行）。
     *
     * @return array{stdout:string,stderr:string,code:int}
     */
    private function runPhpCode(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'wxc_router_') . '.php';
        file_put_contents($file, $code);

        $cmd = [PHP_BINARY];
        if (extension_loaded('pcov')) {
            $cmd[] = '-d';
            $cmd[] = 'pcov.enabled=1';
            $cmd[] = '-d';
            $cmd[] = 'pcov.directory=' . APP_ROOT;
        }
        $cmd[] = $file;

        $process = proc_open(
            $cmd,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            @unlink($file);
            return ['stdout' => '', 'stderr' => 'proc_open failed', 'code' => -1];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        @unlink($file);

        return ['stdout' => $stdout, 'stderr' => $stderr, 'code' => $exitCode];
    }

    /**
     * 把子进程导出的 AdminRouter.php 行命中合入当前测试的 CodeCoverage。
     * 无 dump（无 pcov 环境）或无覆盖率采集时静默跳过。
     */
    private function mergeSubprocessCoverage(string $dumpFile): void
    {
        if (!is_file($dumpFile)) {
            return;
        }
        $raw = unserialize((string) file_get_contents($dumpFile));
        @unlink($dumpFile);

        $result = $this->getTestResultObject();
        $coverage = $result === null ? null : $result->getCodeCoverage();
        if (!is_array($raw) || $coverage === null) {
            return;
        }

        try {
            $coverage->append(
                SebastianBergmann\CodeCoverage\RawCodeCoverageData::fromXdebugWithoutPathCoverage($raw),
                'subprocess:' . $this->getName(),
                true
            );
        } catch (Throwable $e) {
            // 覆盖率合并失败不影响功能断言
        }
    }

    // ---------- match ----------

    public function testMatchLazyLoadsRoutesWhenEmpty(): void
    {
        $this->resetRoutes();

        $matched = AdminRouter::match('orders', 'refund');

        self::assertSame('ajax', $matched['kind'], 'routes 为空时必须懒加载 routes.php');
        self::assertSame('refund', $matched['route']['method']);
    }

    public function testMatchAjaxSkipsOtherPagesAndWrongActions(): void
    {
        // refund 动作只属于 orders 页：aftersales 页全部 action_query 不匹配 → layout
        self::assertSame('layout', AdminRouter::match('aftersales', 'refund')['kind']);
        // orders 页无 action → action_query 非空不匹配 → layout
        self::assertSame('layout', AdminRouter::match('orders', '')['kind']);
        // refund_review 的 action_query=null → 任意 action 都命中 ajax
        self::assertSame('ajax', AdminRouter::match('refund_review', 'whatever')['kind']);
    }

    public function testMatchSystemActionRequiresSystemController(): void
    {
        // controller 不是 system → system_actions 不生效 → layout
        self::assertSame('layout', AdminRouter::match('home', 'executeRefund', 'other')['kind']);
        self::assertSame('system', AdminRouter::match('home', 'executeRefund', 'system')['kind']);
        self::assertSame('getRefundStats', AdminRouter::match('x', 'getRefundStats', 'system')['action']['method']);
    }

    // ---------- dispatch：ajax（子进程观测 exit） ----------

    public function testDispatchAjaxRejectsGetWith405AndExits(): void
    {
        $res = $this->dispatchInSubprocess(<<<'PHP'
$_GET = ['page' => 'orders', 'action' => 'refund'];
$_SERVER['REQUEST_METHOD'] = 'GET';
PHP);
        $this->mergeSubprocessCoverage($res['covdump']);

        self::assertStringContainsString('Method Not Allowed', $res['stdout']);
        self::assertStringNotContainsString('REACHED-AFTER-DISPATCH', $res['stdout'], 'ajax 分支必须 exit');
        self::assertSame(0, $res['code'], 'methodNotAllowed 后 exit 码应为 0：' . $res['stderr']);
    }

    public function testDispatchAjaxInstantiatesControllerAndExits(): void
    {
        // POST + 坏 CSRF → AdminOrderController::refund → 403 JSON → exit
        $res = $this->dispatchInSubprocess(<<<'PHP'
$_GET = ['page' => 'orders', 'action' => 'refund'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf_token' => 'forged'];
PHP);
        $this->mergeSubprocessCoverage($res['covdump']);

        self::assertStringContainsString('CSRF验证失败', $res['stdout'], '应执行到 AdminOrderController::refund 的 CSRF 拒绝');
        self::assertStringNotContainsString('REACHED-AFTER-DISPATCH', $res['stdout']);
        self::assertSame(0, $res['code']);
    }

    public function testDispatchAjaxWildcardActionQueryReachesController(): void
    {
        // refund_review 的 action_query=null：action=retry 仍命中 → RefundController::review
        $res = $this->dispatchInSubprocess(<<<'PHP'
$_GET = ['page' => 'refund_review', 'action' => 'retry'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf_token' => 'forged'];
PHP);
        $this->mergeSubprocessCoverage($res['covdump']);

        self::assertStringContainsString('CSRF验证失败', $res['stdout'], '通配 action_query 必须路由到 review');
        self::assertStringNotContainsString('REACHED-AFTER-DISPATCH', $res['stdout']);
    }

    // ---------- dispatch：system（子进程观测 exit） ----------

    public function testDispatchSystemRejectsGetWith405(): void
    {
        $res = $this->dispatchInSubprocess(<<<'PHP'
$_GET = ['page' => 'home', 'action' => 'viewLogs', 'controller' => 'system'];
$_SERVER['REQUEST_METHOD'] = 'GET';
PHP);
        $this->mergeSubprocessCoverage($res['covdump']);

        self::assertStringContainsString('Method Not Allowed', $res['stdout']);
        self::assertStringNotContainsString('REACHED-AFTER-DISPATCH', $res['stdout']);
    }

    public function testDispatchSystemInstantiatesSystemControllerWithConfig(): void
    {
        // POST + 坏 CSRF → SystemController::viewLogs → 403 → exit（覆盖 config 型 instantiate）
        $res = $this->dispatchInSubprocess(<<<'PHP'
$_GET = ['page' => 'home', 'action' => 'viewLogs', 'controller' => 'system'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf_token' => 'forged'];
PHP);
        $this->mergeSubprocessCoverage($res['covdump']);

        self::assertStringContainsString('CSRF验证失败', $res['stdout']);
        self::assertStringNotContainsString('REACHED-AFTER-DISPATCH', $res['stdout']);
    }

    // ---------- dispatch：进程内覆盖 execute 分支（异常穿透 exit 前的行） ----------

    /** 合法 secure-POST 环境（CSRF 通过；二级密码在探针 config 抛错前才校验）。 */
    private function securePostEnv(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'router-csrf-tok';
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = ['csrf_token' => 'router-csrf-tok', 'sec_password' => 'x'];
    }

    /**
     * DASHBOARD_CONFIG_PATH 指向必抛异常的探针文件 → DashboardConfig::reload()
     * 的 require 抛出 → 穿透 verifySecondaryPassword → 控制器方法 → dispatch。
     */
    private function throwingConfigProbe(): string
    {
        $probe = tempnam(sys_get_temp_dir(), 'wxc_cfg_probe_') . '.php';
        file_put_contents($probe, "<?php throw new RuntimeException('wxc-cfg-probe');");
        return $probe;
    }

    /** @param string|false $previous */
    private function restoreDashboardConfigPath($previous, string $probe): void
    {
        putenv($previous === false || $previous === null
            ? 'DASHBOARD_CONFIG_PATH'
            : 'DASHBOARD_CONFIG_PATH=' . $previous);
        DashboardConfig::reload();
        @unlink($probe);
    }

    public function testDispatchAjaxPropagatesControllerExceptionBeforeExit(): void
    {
        $this->injectDb(new RecordingFakeDatabase(['ping' => 1], []));
        $this->securePostEnv();
        $_GET = ['page' => 'orders', 'action' => 'refund'];

        $probe = $this->throwingConfigProbe();
        $previous = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . $probe);
        try {
            AdminRouter::dispatch(new Request(), ['base_path' => '/app/admin']);
            self::fail('控制器方法的异常必须穿透 executeAjax 传播出来（不应到达 exit）');
        } catch (RuntimeException $e) {
            self::assertSame('wxc-cfg-probe', $e->getMessage(),
                'dispatch→executeAjax→AdminOrderController::refund→verifySecondaryPassword 链路应传播异常');
        } finally {
            $this->restoreDashboardConfigPath($previous, $probe);
        }
    }

    public function testDispatchSystemPropagatesControllerExceptionBeforeExit(): void
    {
        $this->injectDb(new RecordingFakeDatabase(['ping' => 1], []));
        $this->securePostEnv();
        $_GET = ['controller' => 'system', 'action' => 'viewLogs'];

        $probe = $this->throwingConfigProbe();
        $previous = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . $probe);
        try {
            AdminRouter::dispatch(new Request(), ['base_path' => '/app/admin']);
            self::fail('系统动作异常必须穿透 executeSystem 传播出来（不应到达 exit）');
        } catch (RuntimeException $e) {
            self::assertSame('wxc-cfg-probe', $e->getMessage(),
                'dispatch→executeSystem→SystemController::viewLogs→verifySecondaryPassword 链路应传播异常');
        } finally {
            $this->restoreDashboardConfigPath($previous, $probe);
        }
    }

    // ---------- instantiate ----------

    public function testInstantiateConfigTypePassesConfigToConstructor(): void
    {
        // 'config' 型仅被 system layout 路由使用（executeSystem 不走 instantiate）
        require_once APP_ROOT . '/admin/controllers/SystemController.php';
        $this->injectDb(new RecordingFakeDatabase(['ping' => 1], []));

        $method = wxc_test_accessible(
            (new ReflectionClass(AdminRouter::class))->getMethod('instantiate')
        );
        $config = ['base_path' => '/app/admin'];
        $controller = $method->invoke(null, 'SystemController', 'config', new Request(), $config);

        self::assertInstanceOf(SystemController::class, $controller);
    }

    // ---------- dispatch：layout（独立进程渲染 require_once 视图） ----------

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDispatchLayoutRendersFullPageForOrders(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => 0] : null;
            },
            static function (): array {
                return [];
            }
        );
        $this->injectDb($db);
        $_GET = ['page' => 'orders'];

        ob_start();
        AdminRouter::dispatch(new Request(), ['base_path' => '/app/admin']);
        $html = (string) ob_get_clean();

        self::assertStringContainsString('<!doctype html>', $html, 'layout 必须渲染 header');
        self::assertStringContainsString('adminPageTitle', $html);
        self::assertStringContainsString('未找到符合条件的订单', $html, 'layout 必须执行控制器 index');
        self::assertStringContainsString('</html>', $html, 'layout 必须渲染 footer');
        self::assertStringContainsString('js/pages/orders.js', $html, 'layout 必须输出 pageJs 脚本');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDispatchLayoutFallsBackToHomeForUnknownPage(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'paid_purchases') !== false) {
                    return ['gmv' => '0.00'];
                }
                if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                    return ['ping' => 1];
                }
                if (strpos($sql, 'wx_pending_vouchers') !== false) {
                    return ['pending_count' => 0, 'failed_count' => 0];
                }
                if (strpos($sql, 'wx_refund_requests') !== false) {
                    return ['n' => 0];
                }
                if ((strpos($sql, 'wx_pet_delivery_aftersales') !== false && strpos($sql, 'AS generation_failed') === false)) {
                    return ['n' => 0];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
                }
                return null;
            }
        );
        $this->injectDb($db);
        $_GET = ['page' => 'no-such-page'];

        ob_start();
        AdminRouter::dispatch(new Request(), ['base_path' => '/app/admin']);
        $html = (string) ob_get_clean();

        self::assertStringContainsString('今日工作', $html, '未知页面必须回退默认 home');
        self::assertStringContainsString('</html>', $html);
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';

/**
 * Dashboard Controllers Smoke 测试
 *
 * 保底覆盖（第一切片）：
 *   · 4 个 Dashboard controller 类文件可加载，不会 fatal
 *   · 都继承自 DashboardController 基类
 *   · 至少声明一个公开 action 方法
 *
 * 暂不做：
 *   · 实际 action 调用（依赖 Session + DB fixture，另起切片）
 *   · CSRF/二级密码行为（依赖 session，另起切片）
 */
final class DashboardControllersSmokeTest extends TestCase
{
    private const CONTROLLER_DIR = APP_ROOT . '/admin/controllers';
    private const DASHBOARD_ENTRY = APP_ROOT . '/admin/index.php';
    private const DASHBOARD_AUTH_NOTICE_VIEW = APP_ROOT . '/admin/views/auth/notice.php';

    /**
     * @return array<string,array{0:string,1:string}> 控制器类名 => [类名, 文件路径]
     */
    public static function controllerProvider(): array
    {
        return [
            'Home'       => ['DashboardHomeController',  self::CONTROLLER_DIR . '/HomeController.php'],
            'Refund'     => ['RefundController',         self::CONTROLLER_DIR . '/RefundController.php'],
            'Order'      => ['AdminOrderController',     self::CONTROLLER_DIR . '/OrderController.php'],
            'System'     => ['SystemController',         self::CONTROLLER_DIR . '/SystemController.php'],
        ];
    }

    /**
     * @dataProvider controllerProvider
     */
    public function testControllerFileExists(string $className, string $filePath): void
    {
        $this->assertFileExists($filePath, "{$className} controller file missing: {$filePath}");
        $this->assertIsReadable($filePath);
    }

    /**
     * @dataProvider controllerProvider
     */
    public function testControllerFileHasValidPhpSyntax(string $className, string $filePath): void
    {
        $output = [];
        $exitCode = 0;
        exec(sprintf('php -l %s 2>&1', escapeshellarg($filePath)), $output, $exitCode);
        $this->assertSame(
            0,
            $exitCode,
            "{$className} syntax error in {$filePath}:\n" . implode("\n", $output)
        );
    }

    /**
     * @dataProvider controllerProvider
     */
    public function testControllerDeclaresExpectedClass(string $className, string $filePath): void
    {
        $content = (string) file_get_contents($filePath);
        $this->assertMatchesRegularExpression(
            '/class\s+' . preg_quote($className, '/') . '\b/',
            $content,
            "File {$filePath} does not declare class {$className}"
        );
    }

    /**
     * @dataProvider controllerProvider
     */
    public function testControllerExtendsDashboardBase(string $className, string $filePath): void
    {
        $content = (string) file_get_contents($filePath);
        $this->assertMatchesRegularExpression(
            '/class\s+' . preg_quote($className, '/') . '\s+extends\s+DashboardController\b/',
            $content,
            "Class {$className} must extend DashboardController"
        );
    }

    /**
     * @dataProvider controllerProvider
     */
    public function testControllerHasAtLeastOnePublicAction(string $className, string $filePath): void
    {
        $content = (string) file_get_contents($filePath);
        $this->assertMatchesRegularExpression(
            '/public\s+function\s+\w+\s*\(/',
            $content,
            "Class {$className} must declare at least one public action method"
        );
    }

    public function testDashboardEntryUsesIsolatedAdminSessionName(): void
    {
        $content = (string) file_get_contents(self::DASHBOARD_ENTRY);
        $sessionNamePos = strpos($content, "session_name('ADMIN_SESSION');");
        $sessionStartPos = strpos($content, 'session_start();');

        $this->assertNotFalse($sessionNamePos, 'admin/index.php must use isolated ADMIN_SESSION namespace');
        $this->assertNotFalse($sessionStartPos, 'admin/index.php must start session explicitly');
        $this->assertLessThan($sessionStartPos, $sessionNamePos, 'admin/index.php must set session_name before session_start');
        $this->assertStringNotContainsString('WEIXUNCHONG_SESSION', $content, 'admin/index.php must NOT share frontend session namespace');
    }

    public function testDashboardEntryDelegatesUnauthenticatedLoginToWeuiCommonView(): void
    {
        $entry = (string) file_get_contents(self::DASHBOARD_ENTRY);
        $view = (string) file_get_contents(self::DASHBOARD_AUTH_NOTICE_VIEW);

        $this->assertStringContainsString("require __DIR__ . '/views/auth/notice.php';", $entry);
        $this->assertStringNotContainsString('<!doctype html>', $entry);
        // 2026-06-17：admin.css 永久退役，后台登录页加载 WeUI + weui.css + weuix.css + common.css。
        $this->assertStringContainsString('/app/assets/weui/css/weui.css', $view);
        $this->assertStringContainsString('/app/assets/css/common.css', $view);
        $this->assertStringContainsString('name="username"', $view);
        $this->assertStringContainsString('name="password"', $view);
        $this->assertStringContainsString('CsrfProtection::getHiddenField()', $view);
        $this->assertStringNotContainsString('/app/assets/purecss/', $view);
        $this->assertStringNotContainsString('/app/admin/assets/css/admin.css', $view);
        $this->assertStringNotContainsString('dashboard-login-page', $view, 'notice view 不应再使用 dashboard-login-page 私有 class');
    }

    /**
     * 2026-06-10：admin layout 使用 WeUI + common.css + admin-* scope。
     */
    public function testDashboardLayoutUsesWeuiCommonDesignSystem(): void
    {
        $header = (string) file_get_contents(APP_ROOT . '/admin/views/layout/header.php');
        $footer = (string) file_get_contents(APP_ROOT . '/admin/views/layout/footer.php');

        // header：删除装饰性私有 class
        $forbidden = ['top-header', 'header-left', 'header-right', 'header-user', 'header-avatar',
            'header-username', 'header-divider', 'header-logout', 'layout-wrapper', 'main-content',
            'page-container'];
        foreach ($forbidden as $cls) {
            $this->assertStringNotContainsString($cls, $header, "header.php 不应使用私有 class: {$cls}");
        }
        $this->assertStringContainsString('/app/assets/weui/css/weui.css', $header);
        $this->assertStringContainsString('/app/assets/css/common.css', $header);
        $this->assertStringNotContainsString('/app/admin/assets/css/admin.css', $header);
        $this->assertStringNotContainsString('pure-', $header, 'header.php 不应保留 pure- 前缀类');
        $this->assertStringContainsString('admin-shell', $header, 'header.php 必须使用 .admin-shell（后台布局根）');
        $this->assertStringContainsString('class="admin-btn', $header, 'header.php 必须使用 admin-* 按钮 scope');

        // footer：删除 dashboard-footer 私有 class。
        $this->assertStringNotContainsString('dashboard-footer', $footer);
        $this->assertStringNotContainsString('pure-', $footer, 'footer.php 不应保留 pure- 前缀类');
    }

    public function testSecondaryPasswordFailuresAreRateLimitedAndAudited(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/admin/DashboardController.php');

        self::assertStringContainsString('recordSecondaryPasswordFailure', $source);
        self::assertStringContainsString('RateLimiter::check($key, 5, 300)', $source);
        self::assertStringContainsString("AdminOpService::log('sec_password_failed'", $source);
        self::assertStringContainsString('二级密码错误次数过多，请稍后再试', $source);
    }

    public function testAdminRoleIsLiveRecheckedForAllControllerRequests(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/admin/DashboardController.php');

        self::assertMatchesRegularExpression('/__construct\s*\([^)]*\)[\s\S]*requireAdminRole\(\)[\s\S]*recheckAdminRoleLive\(\)/', $source);
        self::assertStringContainsString('读写路径均 fail-closed', $source);
    }

    public function testTestingBypassCannotApplyInProduction(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/admin/DashboardController.php');

        self::assertStringContainsString('getenv(\'APP_ENV\') === \'testing\'', $source);
        self::assertStringContainsString('$isTestEnv && !Config::isProduction()', $source);
        self::assertStringContainsString("require_once __DIR__ . '/../core/Config.php'", $source);
    }

    public function testDashboardPasswordLoginIsCsrfRateLimitedAndSessionRotated(): void
    {
        $entry = (string) file_get_contents(self::DASHBOARD_ENTRY);

        self::assertStringContainsString("(\$_GET['action'] ?? '') === 'login'", $entry);
        self::assertStringContainsString('CsrfProtection::verify()', $entry);
        self::assertStringContainsString('RateLimiter::check($subjectKey, 5, $window)', $entry);
        // 登录凭证校验委托给 DashboardConfig 归一化 SSOT（占位符/内置默认凭证 fail-closed）；
        // 真正的 password_verify 落在 DashboardConfig::passwordLoginMatches。
        self::assertStringContainsString('DashboardConfig::passwordLoginMatches($username, $password)', $entry);
        $dashboardConfig = (string) file_get_contents(APP_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php');
        self::assertStringContainsString('password_verify($password, $passwordHash)', $dashboardConfig);
        self::assertStringContainsString("admin_record_authenticated_session('password')", $entry);
        self::assertStringContainsString("\$_SESSION['admin_username'] = \$username", $entry);
        self::assertStringContainsString('admin_regenerate_session_or_fail();', $entry);
    }

    public function testDashboardTicketQueryCreatesWechatAdminSessionThenStripsUrl(): void
    {
        $entry = (string) file_get_contents(self::DASHBOARD_ENTRY);

        self::assertStringContainsString('admin_url_without_ticket', $entry);
        self::assertStringContainsString("\$query['dt_k']", $entry);
        self::assertStringContainsString("if (isset(\$_GET['dt_k'], \$_GET['dt_t'], \$_GET['dt_s']))", $entry);
        self::assertStringContainsString('DashboardTicket::verifyTicket', $entry);
        self::assertStringContainsString("Auth::getAdminRoleForOpenId(\$openid) === 'admin'", $entry);
        self::assertStringContainsString("\$_SESSION['admin_openid'] = \$openid", $entry);
        self::assertStringContainsString('AdminActor::establishTicket($openid)', $entry);
        self::assertStringContainsString("unset(\$_SESSION['admin_username'], \$_SESSION['admin_password_hash_fp'], \$_SESSION['admin_authorization_proofs'])", $entry);
        self::assertStringContainsString("admin_record_authenticated_session('ticket')", $entry);
        self::assertStringContainsString("header('Location: ' . admin_url_without_ticket())", $entry);
    }

    public function testAdminSessionAndCspAreHardened(): void
    {
        $entry = (string) file_get_contents(self::DASHBOARD_ENTRY);

        self::assertStringContainsString("ini_set('session.use_strict_mode', '1')", $entry);
        self::assertStringContainsString('function admin_regenerate_session_or_fail', $entry);
        self::assertStringContainsString('session_regenerate_id(true)', $entry);
        self::assertStringNotContainsString('@session_regenerate_id', $entry);
        self::assertStringContainsString("script-src 'self'", $entry);
        self::assertStringNotContainsString("'unsafe-inline'", $entry);
        self::assertStringNotContainsString("'unsafe-eval'", $entry);
    }

    public function testWechatOpenidAutoPromotionIsRemovedForPasswordLoginMode(): void
    {
        $entry = (string) file_get_contents(self::DASHBOARD_ENTRY);

        self::assertStringContainsString('admin_handle_password_login', $entry);
        self::assertStringNotContainsString('DASHBOARD_TEMP_ADMIN_OPENID', $entry);
        self::assertStringNotContainsString('Auth::requireWechatAuth()', $entry);
        self::assertStringNotContainsString('Auth::getAdminRoleForOpenId($wechatAdminOpenId)', $entry);
    }

    /**
     * 工作台首页 KPI 口径契约（2026-07-03 整改）。
     *
     * 今日 GMV：本系统 voucher 创建即已支付（VoucherService::createVoucher 初值
     * status='pending' 表示「待核销」而非「待支付」），GMV 必须按今日 purchase_time
     * 全量求和；`status != 'pending'` 过滤会把「今日已买未核销」的券排除 → 低估，
     * 且与视图自述「已支付口径 · 今日 0 点起」矛盾。
     * 队列口径：字面量须与 PendingVoucherStatus 常量对齐（写读两侧同一值域）。
     */
    public function testHomeKpiQueriesMatchDeclaredBusinessCalibers(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER_DIR . '/HomeController.php');
        $healthAdapter = (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php');

        self::assertStringContainsString('AdminHealthInterface::homeBoard', $source);
        self::assertMatchesRegularExpression(
            '/SELECT SUM\(price\) AS gmv FROM wx_voucher\s+WHERE purchase_time >= \?/s',
            $healthAdapter,
            'GMV 口径 = 今日已支付全量（voucher 创建即已支付，不得再按 status 过滤致低估）'
        );
        self::assertStringNotContainsString(
            "status != 'pending'",
            $healthAdapter,
            "GMV SQL 不得排除 pending（本系统 pending=待核销、已付款）"
        );
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                return ['ping' => 1];
            }
            if (strpos($sql, 'wx_pending_vouchers') !== false) {
                return ['pending_count' => 4, 'failed_count' => 2];
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return ['n' => 3];
            }
            return null;
        }) extends RecordingFakeDatabase {
        };
        $signals = AdminHealthInterface::collect(
            $db,
            800,
            date('Y-m-d H:i:s', 1784635200)
        )->details();
        self::assertStringContainsString('AdminHealthInterface::homeBoard', $source);
        $queries = implode("\n", array_map(static function (array $query): string {
            return $query['sql'];
        }, $db->queries));
        self::assertStringContainsString("SELECT COUNT(*) AS n FROM wx_refund_requests WHERE status = 'pending'", $queries);
        self::assertStringContainsString("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count", $queries);
        self::assertStringContainsString("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count", $queries);
        self::assertStringContainsString("FROM wx_pending_vouchers", $queries);
        self::assertStringContainsString("WHERE status IN ('pending', 'failed')", $queries);
        self::assertSame(4, $signals['queue_pending']['count']);
        self::assertSame(2, $signals['queue_failed']['count']);
        self::assertSame(3, $signals['refund_pending']['count']);
        self::assertSame('pending', PendingVoucherStatus::PENDING);
        self::assertSame('failed', PendingVoucherStatus::FAILED);

        // 采集失败必须保留 null/未采集，不能伪装成 0 或正常。
        self::assertStringContainsString('RuntimeHealthSnapshot::capture', $healthAdapter);
        self::assertStringContainsString("'unknown'", $healthAdapter);
    }

    /**
     * 首页 task queue 删除旧告警/KPI/待办平行 interface 后的 deletion contract。
     */
    public function testHomeViewUsesOnePrioritizedTaskQueueAndHonestSentinelDegradation(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/home/index.php');

        self::assertStringContainsString('aria-labelledby="todayWorkTitle"', $view);
        self::assertStringContainsString("\$viewData['tasks']", $view);
        self::assertStringContainsString('data-primary-task', $view);
        self::assertStringContainsString("\$task['priority'] === 'high'", $view);
        self::assertStringContainsString("\$task['route']", $view);
        self::assertStringContainsString("\$task['primary_action']", $view);
        self::assertStringNotContainsString('admin-alert', $view);
        self::assertStringNotContainsString('aria-label="今日核心指标"', $view);
        self::assertStringNotContainsString('aria-label="待办"', $view);
        self::assertStringContainsString("\$viewData['health_signals']", $view);
        self::assertStringContainsString("components/health-signals.php", $view);
        self::assertStringNotContainsString("\$signal['severity']", $view);
        self::assertStringNotContainsString('aria-label="健康信号"', $view);
        self::assertStringContainsString('未采集', (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php'));
    }
}

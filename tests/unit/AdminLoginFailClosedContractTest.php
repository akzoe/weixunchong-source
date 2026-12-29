<?php

use PHPUnit\Framework\TestCase;

/**
 * Admin 登录门 fail-closed SSOT 结构契约（防回归）。
 *
 * 规则（2026-07-01 收敛）：账号密码登录的凭证校验必须收敛到唯一 SSOT
 * `DashboardConfig::passwordLoginMatches()`，与 `recheckAdminRoleLive` 共用同一
 * 归一化路径，使占位符 / 内置默认凭证在登录门也一并 fail-closed。
 *
 * 本契约锁「接线不被绕过」的结构不变量（DashboardConfigContractTest 只覆盖 SSOT 的
 * 行为，不覆盖 admin/index.php 是否真的走了它）：
 *   1) 登录门委托到 DashboardConfig::passwordLoginMatches。
 *   2) admin/index.php 内不得内联 password_verify（凭证校验只能在 SSOT 内发生）。
 *   3) admin/index.php 不得读取 raw $config['auth'] 作凭证来源（防回退到未归一化登录）。
 *   4) 委托目标 DashboardConfig::passwordLoginMatches 确实做 password_verify 且源自
 *      归一化后的 self::load()。
 */
final class AdminLoginFailClosedContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    private function entry(): string
    {
        return (string) file_get_contents(self::REPO_ROOT . '/admin/index.php');
    }

    private function dashboardConfig(): string
    {
        return (string) file_get_contents(self::REPO_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php');
    }

    public function testLoginGateDelegatesToNormalizedSsot(): void
    {
        self::assertStringContainsString(
            'DashboardConfig::passwordLoginMatches($username, $password)',
            $this->entry(),
            '登录门必须委托到 DashboardConfig::passwordLoginMatches（归一化 SSOT）'
        );
    }

    public function testLoginEntryHasNoInlineCredentialVerify(): void
    {
        self::assertStringNotContainsString(
            'password_verify(',
            $this->entry(),
            'admin/index.php 不得内联 password_verify —— 凭证校验只能在 DashboardConfig SSOT 内发生，防绕过 fail-closed'
        );
    }

    public function testLoginEntryDoesNotReadRawConfigAuthForCredentials(): void
    {
        self::assertStringNotContainsString(
            "\$config['auth']",
            $this->entry(),
            "admin/index.php 不得读取 raw \$config['auth'] 作凭证来源（须走 DashboardConfig::normalize 归一化，防默认/占位凭证登录）"
        );
    }

    /**
     * 失败反馈不泄漏用户名存在性（2026-07-03 登录门整改）：
     * 凭证错误只允许统一「账号或密码错误」，禁止「用户不存在」「密码错误」等区分性文案
     * （攻击者可借差异枚举有效用户名）。
     */
    public function testLoginFailureMessageDoesNotLeakUsernameExistence(): void
    {
        $entry = $this->entry();

        self::assertStringContainsString("'账号或密码错误', \$username, 401", $entry, '凭证失败须统一 401 文案');
        foreach (['用户不存在', '账号不存在', '密码错误，', '密码不正确'] as $leaky) {
            self::assertStringNotContainsString($leaky, $entry, "登录失败文案不得区分用户名存在性：{$leaky}");
        }
    }

    /** 限速双桶（全局 IP 20 次 + 用户名×IP 5 次 / 窗口）与 429 反馈须在位。 */
    public function testLoginRateLimitKeepsDualBuckets(): void
    {
        $entry = $this->entry();

        self::assertMatchesRegularExpression(
            "/RateLimiter::check\\(\\\$globalIpKey,\\s*20,\\s*\\\$window\\)/",
            $entry,
            '全局 IP 桶（20 次/窗口）不得移除——防分布式撞库'
        );
        self::assertMatchesRegularExpression(
            "/RateLimiter::check\\(\\\$subjectKey,\\s*5,\\s*\\\$window\\)/",
            $entry,
            '用户名×IP 桶（5 次/窗口）不得移除——防单账号爆破'
        );
        self::assertStringContainsString("'登录尝试过多，请稍后再试', \$username, 429", $entry, '限速须 429 + 稍后再试反馈');
    }

    /** 审计日志只落哈希：失败/限速路径必须经 admin_hash_for_log 脱敏，不落明文用户名/IP。 */
    public function testLoginAuditLogsHashInsteadOfPlaintext(): void
    {
        $entry = $this->entry();

        self::assertMatchesRegularExpression(
            "/login failed username_hash=' \\. admin_hash_for_log\\(\\\$username\\)/",
            $entry,
            '凭证失败审计须记 username_hash（哈希脱敏）'
        );
        self::assertMatchesRegularExpression(
            "/login rate limited username_hash=' \\. admin_hash_for_log\\(\\\$username\\)/",
            $entry,
            '限速审计须记 username_hash（哈希脱敏）'
        );
        self::assertStringNotContainsString("failed username=' . \$username", $entry, '审计不得落明文用户名');
    }

    public function testAdminSecurityAuditDoesNotLogPlaintextIpAddresses(): void
    {
        $entry = $this->entry();
        self::assertStringContainsString(
            "stored_hash=' . admin_hash_for_log((string) \$_SESSION['admin_ip'])",
            $entry,
            'session IP 漂移审计须记录不可逆短哈希'
        );
        self::assertStringContainsString(
            "current_hash=' . admin_hash_for_log(\$currentIp)",
            $entry,
            '当前 IP 也须先哈希再进入日志'
        );
        self::assertStringNotContainsString('$safeStoredIp', $entry, '不得把原始 session IP 写入日志');
        self::assertStringNotContainsString('$safeCurIp', $entry, '不得把原始当前 IP 写入日志');

        $controller = (string) file_get_contents(self::REPO_ROOT . '/admin/DashboardController.php');
        self::assertStringContainsString(
            "'IP_HASH:' . substr(hash('sha256', \$ip), 0, 12)",
            $controller,
            '二级密码限流审计须散列来源 IP'
        );
        self::assertStringNotContainsString("'IP:' . \$ip", $controller, '二级密码限流审计不得记录原始 IP');
    }

    /**
     * 登录成功会话契约：防固定攻击 regenerate、与前台身份隔离（unset OPENID）、
     * admin_* 命名空间字段齐备、CSRF token 轮换。
     */
    public function testLoginSuccessEstablishesIsolatedAdminSession(): void
    {
        $entry = $this->entry();

        self::assertStringContainsString('admin_regenerate_session_or_fail();', $entry, '登录成功须先防会话固定');
        self::assertStringContainsString("unset(\$_SESSION['OPENID'], \$_SESSION['admin_openid']);", $entry, 'admin 会话须与前台身份隔离');
        foreach (["admin_logged_in'] = true", "admin_username'] = \$username", "admin_role'] = 'admin'"] as $field) {
            self::assertStringContainsString($field, $entry, "登录成功须建立 admin_* 会话字段：{$field}");
        }
        self::assertStringContainsString("admin_record_authenticated_session('password')", $entry, '密码登录须经共享会话建立函数并标记 password 模式');
        self::assertStringContainsString("\$_SESSION['admin_auth_mode'] = \$mode", $entry, '共享函数须把 auth_mode 写入会话');
        self::assertStringContainsString('CsrfProtection::refreshToken();', $entry, '登录成功须轮换 CSRF token');
    }

    public function testLoginReturnContextIsStrictlySanitizedAndNeverReplaysPost(): void
    {
        $entry = $this->entry();
        $login = (string) file_get_contents(self::REPO_ROOT . '/admin/views/auth/notice.php');

        self::assertStringContainsString('function admin_safe_return_url(string $candidate): string', $entry);
        self::assertStringContainsString("parse_url(\$candidate)", $entry);
        self::assertStringContainsString("if (\$path !== \$default)", $entry);
        foreach (['page', 'status', 'keyword', 'task', 'selected', 'p'] as $key) {
            self::assertStringContainsString("'{$key}'", $entry);
        }
        self::assertStringContainsString("header('Location: ' . admin_safe_return_url((string) (\$_POST['return_to'] ?? '')))", $entry);
        self::assertStringContainsString('name="return_to"', $login);
        self::assertStringNotContainsString('$_POST[\'sec_password\']', $entry);
    }

    public function testLiveRoleFailureNegotiatesHtmlOnlyForExplicitBrowserGet(): void
    {
        $controller = (string) file_get_contents(self::REPO_ROOT . '/admin/DashboardController.php');

        self::assertStringContainsString('private function denyAdminAccess', $controller);
        self::assertStringContainsString("strpos(\$accept, 'text/html') !== false", $controller);
        self::assertStringContainsString("\$_SERVER['REQUEST_METHOD'] ?? 'GET'", $controller);
        self::assertStringContainsString("require __DIR__ . '/views/auth/error.php'", $controller);
        self::assertStringContainsString("\$this->json(['success' => false, 'message' => \$message], \$statusCode)", $controller);
    }

    public function testTicketLoginReplacesPasswordIdentityWithStableActor(): void
    {
        $entry = $this->entry();

        self::assertStringContainsString("unset(\$_SESSION['admin_username'], \$_SESSION['admin_password_hash_fp'], \$_SESSION['admin_authorization_proofs']);", $entry);
        self::assertStringContainsString('AdminActor::establishTicket($openid);', $entry);
        self::assertStringNotContainsString("\$_SESSION['admin_username'] = \$openid", $entry);
    }

    /** 风险动作的角色实时复核（recheckAdminRoleLive）须保持接线，不得只信 session。 */
    public function testRecheckAdminRoleLiveStaysWiredForRiskyActions(): void
    {
        $controller = (string) file_get_contents(self::REPO_ROOT . '/admin/DashboardController.php');

        self::assertMatchesRegularExpression(
            '/function\s+recheckAdminRoleLive\s*\(\s*\)\s*:\s*bool/',
            $controller,
            'DashboardController 须提供 recheckAdminRoleLive'
        );
        self::assertGreaterThanOrEqual(
            2,
            substr_count($controller, '$this->recheckAdminRoleLive()'),
            '风险动作（退款/统计等）须实时复核角色，不得只信 session 里的 admin_role'
        );
        self::assertStringContainsString('DashboardConfig::passwordHashFingerprint()', $controller);
        self::assertStringContainsString('admin_password_hash_fp', $controller);
    }

    public function testPasswordLoginStoresHashFingerprintForRecheck(): void
    {
        $entry = $this->entry();
        self::assertStringContainsString(
            "\$_SESSION['admin_password_hash_fp'] = DashboardConfig::passwordHashFingerprint();",
            $entry,
            '密码登录成功须写入 hash 指纹，供 recheck 在凭证轮换后 fail-closed'
        );
    }

    /** 登录表单可达性：label/for 关联、键盘可提交（type=submit）、错误区 role=alert、CSRF 隐藏域。 */
    public function testLoginFormIsAccessible(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/admin/views/auth/notice.php');

        foreach (['adminUsername', 'adminPassword'] as $id) {
            self::assertStringContainsString('for="' . $id . '"', $view, "输入框须有 label for={$id}");
            self::assertStringContainsString('id="' . $id . '"', $view, "label 关联的 id={$id} 须存在");
        }
        self::assertStringContainsString('type="submit"', $view, '提交按钮须为 type=submit（Enter 键盘提交）');
        self::assertStringContainsString('role="alert"', $view, '错误提示区须 role=alert（读屏即时播报）');
        self::assertStringContainsString('CsrfProtection::getHiddenField()', $view, '登录表单须带 CSRF 隐藏域');
        self::assertStringContainsString('autocomplete="current-password"', $view, '密码框须声明 autocomplete 语义');
    }

    public function testLoginFieldsUseStackedLabelInputLayout(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/admin/views/auth/notice.php');
        self::assertSame(2, substr_count($view, 'admin-field--stack'));
    }

    public function testAdminShellProvidesSkipLinkAndStableMainTarget(): void
    {
        $header = (string) file_get_contents(self::REPO_ROOT . '/admin/views/layout/header.php');
        self::assertStringContainsString('href="#adminMainContent"', $header);
        self::assertStringContainsString('class="admin-skip-link"', $header);
        self::assertStringContainsString('<main id="adminMainContent"', $header);
    }

    public function testSsotMethodPerformsVerificationFromNormalizedLoad(): void
    {
        $src = $this->dashboardConfig();
        self::assertMatchesRegularExpression(
            '/function\s+passwordLoginMatches\s*\(\s*string\s+\$username\s*,\s*string\s+\$password\s*\)\s*:\s*bool/',
            $src,
            'DashboardConfig 必须提供 passwordLoginMatches(string,string):bool'
        );
        self::assertStringContainsString('password_verify($password, $passwordHash)', $src, 'SSOT 内必须做 password_verify');
        self::assertStringContainsString('self::load()', $src, 'SSOT 凭证须源自归一化后的 self::load()');
        self::assertStringContainsString('hash_equals($expectedUsername, $username)', $src, 'SSOT 用户名比较须常量时间 hash_equals');
    }
}

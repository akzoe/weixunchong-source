<?php
/**
 * 后台控制器基类
 * 统一 POST 检查、CSRF 验证、二级密码验证、JSON 响应等通用逻辑
 */

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
require_once __DIR__ . '/../core/modules/Csrf/CsrfProtection.php';
require_once __DIR__ . '/../core/modules/Authentication/Auth.php';
require_once __DIR__ . '/../core/modules/RateLimit/RateLimiter.php';
require_once __DIR__ . '/../core/modules/AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../core/modules/AdminSecurity/AdminActor.php';
require_once __DIR__ . '/../core/modules/AdminSecurity/DashboardConfig.php';
require_once __DIR__ . '/AdminWorkspaceResponse.php';

abstract class DashboardController
{
    protected $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
        // B-1: 在 RBAC 完整接入前，先在控制器基类硬编码角色守护，
        //      防止未来 admin_role='operator'/'auditor' 用户绕过权限矩阵直接执行高危操作。
        //      admin/index.php 已通过 admin_logged_in 校验登录态；此处仅校验角色。
        $this->requireAdminRole();
        if (!$this->recheckAdminRoleLive()) {
            exit;
        }
    }

    /**
     * 当前 session 必须为超级管理员（admin_role='admin'），否则 403 终止。
     * 测试环境（TEST_ENV）跳过，避免单元测试在未注入角色时炸。
     */
    protected function requireAdminRole(): void
    {
        // 安全的测试豁免：仅在测试环境 + 非生产时跳过权限检查。
        // 防止生产环境误设 APP_ENV=testing 导致权限守护失效（L3 低危修复）。
        // 使用 Config::isProduction() 权威判定，与 M1 修复保持一致。
        $isTestEnv = getenv('APP_ENV') === 'testing' || ((defined('TEST_ENV') && TEST_ENV));
        if ($isTestEnv && !Config::isProduction()) {
            return;
        }
        $role = $_SESSION['admin_role'] ?? '';
        if ($role !== 'admin') {
            $this->denyAdminAccess('权限不足：当前账号非超级管理员', 403, '权限不足');
            exit;
        }
    }

    protected function renderWorkspace(string $page, array $view): bool
    {
        if (!AdminWorkspaceResponse::requested()) {
            return false;
        }
        header('Cache-Control: private, no-store');
        header('Vary: Accept, X-WXC-Workspace');
        $this->json([
            'success' => true,
            'page' => $page,
            'csrf_token' => CsrfProtection::getToken(),
            'data' => AdminWorkspaceResponse::project($page, $view),
        ]);
        return true;
    }

    protected function isPost(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    /**
     * 要求 POST 方法，否则输出 405 JSON 并返回 false
     */
    protected function requirePost(): bool
    {
        if ($this->isPost()) {
            return true;
        }
        $this->json(['success' => false, 'message' => 'Method Not Allowed'], 405);
        return false;
    }

    /**
     * 验证 CSRF token，失败输出 JSON 并返回 false
     */
    protected function verifyCsrf(): bool
    {
        if (CsrfProtection::verify()) {
            return true;
        }
        $this->json(['success' => false, 'message' => 'CSRF验证失败'], 403);
        return false;
    }

    /**
     * 验证二级密码，失败输出 JSON 并返回 false
     */
    protected function verifySecondaryPassword(string $field = 'sec_password'): bool
    {
        if ($this->secondaryPasswordAttemptsBlocked($field)) {
            $this->json(['success' => false, 'message' => '二级密码错误次数过多，请稍后再试'], 429);
            return false;
        }
        $password = $_POST[$field] ?? '';
        if (!empty($password) && AdminOpService::verifySecondaryPassword($password)) {
            return true;
        }
        if (!$this->recordSecondaryPasswordFailure($field)) {
            $this->json(['success' => false, 'message' => '二级密码错误次数过多，请稍后再试'], 429);
            return false;
        }
        $this->json(['success' => false, 'message' => '二级密码验证失败'], 403);
        return false;
    }

    /**
     * W6-C (2026-05-11): 实时复核 admin 身份。
     * 当前在 controller 构造期统一调用，读写路径均 fail-closed。
     *
     * 失败语义（任一命中即拒绝）：
     *   · password 模式：session 用户名不再匹配配置管理员 → 403 + 清 session
     *   · wechat/legacy 模式：session 缺 admin_openid → 401
     *   · wechat/legacy 模式：DB 查询返回非 'admin' 角色 → 403 + 清 session
     *   · DB 查询抛错 / 返回空 → 当作角色无效 fail-closed
     *
     * @return bool true 表示通过；false 时已输出 JSON 并清理 session
     */
    protected function recheckAdminRoleLive(): bool
    {
        // 安全的测试豁免：仅在测试环境 + 非生产时跳过实时复核。
        // 防止生产环境误设 APP_ENV=testing 导致权限守护失效（L3 低危修复）。
        // 使用 Config::isProduction() 权威判定，与 requireAdminRole() 保持一致。
        $isTestEnv = getenv('APP_ENV') === 'testing' || ((defined('TEST_ENV') && TEST_ENV));
        if ($isTestEnv && !Config::isProduction()) {
            return true;
        }

        $authMode = (string) ($_SESSION['admin_auth_mode'] ?? '');
        if ($authMode === 'password') {
            $config = DashboardConfig::load();
            $configuredUsername = trim((string) ($config['auth']['username'] ?? ''));
            $sessionUsername = (string) ($_SESSION['admin_username'] ?? '');
            $expectedFingerprint = DashboardConfig::passwordHashFingerprint();
            $sessionFingerprint = (string) ($_SESSION['admin_password_hash_fp'] ?? '');
            if (
                $configuredUsername !== ''
                && hash_equals($configuredUsername, $sessionUsername)
                && $expectedFingerprint !== ''
                && $sessionFingerprint !== ''
                && hash_equals($expectedFingerprint, $sessionFingerprint)
            ) {
                return true;
            }

            $this->denyAdminAccess('权限已变更，请重新登录', 403, '权限已变更');
            return false;
        }

        $openid = (string) ($_SESSION['admin_openid'] ?? '');
        if ($openid === '') {
            // legacy 微信/ticket session 必须具备 admin_openid；若缺失视作异常 session，不放行写入。
            $this->denyAdminAccess('会话异常，请重新登录', 401, '会话异常');
            return false;
        }

        $liveRole = Auth::getAdminRoleForOpenId($openid);
        if ($liveRole === 'admin') {
            return true;
        }

        $this->denyAdminAccess('权限已变更，请重新登录', 403, '权限已变更');
        return false;
    }

    private function denyAdminAccess(string $message, int $statusCode, string $title): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
            session_destroy();
        }

        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $isAjax = (string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
        $isHtmlGet = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && !$isAjax
            && strpos($accept, 'text/html') !== false;
        if ($isHtmlGet) {
            http_response_code($statusCode);
            $errorTitle = $title;
            $errorDesc = $message;
            $errorCode = (string) $statusCode;
            require __DIR__ . '/views/auth/error.php';
            exit;
        }

        $this->json(['success' => false, 'message' => $message], $statusCode);
    }

    /**
     * POST + CSRF + 二级密码 三合一验证（W6-C 起前置 admin_role 实时复核）
     * @return bool true 表示全部通过
     */
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool
    {
        return $this->requirePost()
            && $this->verifyCsrf()
            && $this->recheckAdminRoleLive()
            && $this->verifySecondaryPassword($passwordField);
    }

    protected function guardAdminWriteAction(string $rateKeyPrefix, int $limit, int $windowSeconds = 60): bool
    {
        if (!$this->validateSecurePost('sec_password')) {
            return false;
        }
        if (!RateLimiter::check($rateKeyPrefix . $this->adminUsername(), $limit, $windowSeconds)) {
            $this->json(['success' => false, 'message' => '操作过于频繁，请稍后再试'], 429);
            return false;
        }
        return true;
    }

    protected function validateAuthorizationProof(string $purpose, string $field = 'authorization_proof'): bool
    {
        if (!$this->requirePost() || !$this->verifyCsrf() || !$this->recheckAdminRoleLive()) {
            return false;
        }
        $result = AdminOpService::consumeAuthorizationProof((string) ($_POST[$field] ?? ''), $purpose);
        if ($result['valid']) {
            return true;
        }
        $this->json([
            'success' => false,
            'message' => '安全确认已失效，请重新确认后再执行',
            'outcome' => 'authorization_required',
            'next_state' => 'confirmation_required',
            'funds_effect' => '未调用退款渠道，资金未变化',
            'recommended_next_action' => '重新输入二级密码并核对最新处理范围',
        ], 403);
        return false;
    }

    /**
     * 输出 JSON 响应
     */
    protected function json(array $data, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 当前登录管理员的稳定脱敏 actor
     */
    protected function adminUsername(): string
    {
        return AdminActor::current();
    }

    // -------------------------------------------------------------------
    // 表单重定向模式辅助方法（供传统表单 + 重定向风格的控制器使用）
    // 与上方 JSON 辅助方法对应，但失败时走 flash + 302 而不是 JSON
    // -------------------------------------------------------------------

    /**
     * 要求 POST，否则写 flash_error 并重定向
     * @return bool true 表示通过
     */
    protected function requirePostForm(string $redirectUrl, string $message = '请求方法不允许'): bool
    {
        if ($this->isPost()) {
            return true;
        }
        $this->flashAndRedirect($redirectUrl, $message);
        return false;
    }

    /**
     * 验证 CSRF（表单模式），失败写 flash_error 并重定向
     */
    protected function verifyCsrfForm(string $redirectUrl, string $message = 'CSRF验证失败'): bool
    {
        if (CsrfProtection::verify()) {
            return true;
        }
        $this->flashAndRedirect($redirectUrl, $message);
        return false;
    }

    /**
     * 验证二级密码（表单模式），失败写 flash_error 并重定向
     */
    protected function verifySecondaryPasswordForm(
        string $redirectUrl,
        string $field = 'sec_password',
        string $message = '二级密码验证失败'
    ): bool {
        if ($this->secondaryPasswordAttemptsBlocked($field)) {
            $this->flashAndRedirect($redirectUrl, '二级密码错误次数过多，请稍后再试');
            return false;
        }
        $password = $_POST[$field] ?? '';
        if (!empty($password) && AdminOpService::verifySecondaryPassword($password)) {
            return true;
        }
        if (!$this->recordSecondaryPasswordFailure($field)) {
            $this->flashAndRedirect($redirectUrl, '二级密码错误次数过多，请稍后再试');
            return false;
        }
        $this->flashAndRedirect($redirectUrl, $message);
        return false;
    }

    /** Check the same stored failure budgets before accepting another guess. */
    private function secondaryPasswordAttemptsBlocked(string $field): bool
    {
        $identity = AdminActor::current();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $blocked = RateLimiter::isBlocked('admin_sec_password_global_' . hash('sha256', $ip), 20, 300)
            || RateLimiter::isBlocked('admin_sec_password_fail_' . hash('sha256', $identity . '|' . $ip . '|' . $field), 5, 300);
        if ($blocked) {
            AdminOpService::log('sec_password_locked', 'FIELD:' . $field);
        }
        return $blocked;
    }

    protected function recordSecondaryPasswordFailure(string $field): bool
    {
        $identity = AdminActor::current();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        // 全局 IP 限流（20 次/5 分钟）防止多账号绕过
        $globalIpKey = 'admin_sec_password_global_' . hash('sha256', $ip);
        if (!RateLimiter::check($globalIpKey, 20, 300)) {
            AdminOpService::log('sec_password_global_locked', 'IP_HASH:' . substr(hash('sha256', $ip), 0, 12));
            return false;
        }

        $key = 'admin_sec_password_fail_' . hash('sha256', $identity . '|' . $ip . '|' . $field);
        $allowed = RateLimiter::check($key, 5, 300);
        AdminOpService::log('sec_password_failed', 'FIELD:' . $field . ' RESULT:' . ($allowed ? 'failed' : 'locked'));
        return $allowed;
    }

    /**
     * POST + CSRF + admin_role 实时复核 + 二级密码（表单重定向模式）
     * 与 validateSecurePost() 对称，确保表单态敏感操作不绕过实时角色复核。
     */
    protected function validateSecurePostForm(
        string $redirectUrl,
        string $passwordField = 'sec_password'
    ): bool {
        return $this->requirePostForm($redirectUrl)
            && $this->verifyCsrfForm($redirectUrl)
            && $this->recheckAdminRoleLive()
            && $this->verifySecondaryPasswordForm($redirectUrl, $passwordField);
    }

    /**
     * 写 flash 消息并 302 重定向（TEST_ENV 下仅写 session 便于单元测试断言）
     */
    protected function flashAndRedirect(string $url, ?string $error = null, ?string $success = null): void
    {
        if ($error !== null && $error !== '') {
            $_SESSION['flash_error'] = $error;
        }
        if ($success !== null && $success !== '') {
            $_SESSION['flash_success'] = $success;
        }

        if ((defined('TEST_ENV') && TEST_ENV)) {
            return;
        }

        header('Location: ' . $url);
        exit;
    }
}

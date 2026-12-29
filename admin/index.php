<?php
define('APP_ROOT', dirname(__DIR__));

// 预加载 EnvConfig：会话超时检查（L27）及 DEBUG_MODE 拦截（L63）均依赖 EnvConfig，
// 必须在任何使用之前加载（历史上只有 L58 require_once，触发 Fatal Error）。
require_once __DIR__ . '/../core/EnvConfig.php';

// B-5 (2026-05-10): Logger 在多处直接使用（IP/UA mismatch、DEBUG_MODE 拦截、auto-promote 等）。
//      vendor/autoload.php 缺失或 PSR-4 失败时会触发 Fatal Error 让 admin 全部白屏，
//      因此显式 require 兜底文件保证 Logger 类总是可用；并用 is_file 守护避免文件被
//      意外删除时 require 直接 fatal——丢 logging 优于白屏。
if (is_file(__DIR__ . '/../core/modules/Logging/Logger.php')) {
    require_once __DIR__ . '/../core/modules/Logging/Logger.php';
}

/**
 * B-5 兜底 helper：Logger 类不存在时静默丢弃日志，保证 admin 入口可服务。
 * level 限定为 Logger 现有 channel 方法名（warning/error/info/debug）以便 1:1 替换。
 */
function admin_log(string $level, string $message): void
{
    if (class_exists('Logger', false)) {
        Logger::channel('default')->{$level}($message);
        return;
    }
}

function admin_is_production_host(): bool
{
    $serverName = (string) ($_SERVER['SERVER_NAME'] ?? '');
    return strpos($serverName, 'weixunchong.com') !== false;
}

/**
 * 判断两个 IP 是否在同一运营商块内（用于 admin session forensic 日志）。
 * IPv4：匹配前两段 (/16)；IPv6：匹配前 32 位 (/32)。
 * 同 carrier block 视为正常漂移，不记录；跨 carrier block 才记 info 日志。
 */
function admin_ip_in_same_carrier_block(string $a, string $b): bool
{
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    $aBin = @inet_pton($a);
    $bBin = @inet_pton($b);
    if ($aBin === false || $bBin === false) {
        return false;
    }
    if (strlen($aBin) !== strlen($bBin)) {
        return false;
    }
    // IPv4 /16 = 2 字节；IPv6 /32 = 4 字节
    $prefixBytes = strlen($aBin) === 4 ? 2 : 4;
    return substr($aBin, 0, $prefixBytes) === substr($bBin, 0, $prefixBytes);
}

function admin_url_without_ticket(): string
{
    $query = $_GET;
    unset($query['dt_o'], $query['dt_t'], $query['dt_n'], $query['dt_s'], $query['dt_k']);
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/app/admin/index.php');
    $qs = http_build_query($query);
    return $script . ($qs !== '' ? '?' . $qs : '');
}

function admin_safe_return_url(string $candidate): string
{
    $default = '/app/admin/index.php';
    if ($candidate === '' || preg_match('/[\r\n]/', $candidate)) {
        return $default;
    }

    $parts = parse_url($candidate);
    if ($parts === false || isset($parts['scheme'], $parts['host'], $parts['user'], $parts['pass'], $parts['port'], $parts['fragment'])) {
        return $default;
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== $default) {
        return $default;
    }

    parse_str((string) ($parts['query'] ?? ''), $query);
    require_once __DIR__ . '/../core/modules/AdminPage/AdminPageDefinition.php';
    $allowedPages = array_keys(AdminPageDefinition::all());
    $allowed = [];
    if (isset($query['page']) && in_array($query['page'], $allowedPages, true)) {
        $allowed['page'] = $query['page'];
    }
    foreach (['status', 'keyword', 'task', 'selected', 'date_from', 'date_to', 'amount_min', 'amount_max', 'channel', 'subject'] as $key) {
        if (isset($query[$key]) && is_string($query[$key]) && strlen($query[$key]) <= 120) {
            $allowed[$key] = $query[$key];
        }
    }
    if (isset($query['p']) && filter_var($query['p'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) !== false) {
        $allowed['p'] = (string) $query['p'];
    }

    return $default . ($allowed === [] ? '' : '?' . http_build_query($allowed));
}

function admin_current_return_url(): string
{
    return admin_safe_return_url((string) ($_SERVER['SCRIPT_NAME'] ?? '/app/admin/index.php') . (empty($_GET) ? '' : '?' . http_build_query($_GET)));
}

/**
 * 渲染 admin 入口级错误页（WeUI weui-msg），统一后台异常响应视觉，替代裸文本 echo。
 * 独立于 View::init，可在入口早期（session 处理阶段）安全调用。
 */
function admin_render_error(string $title, string $desc, int $statusCode, string $code = ''): void
{
    http_response_code($statusCode);
    $errorTitle = $title;
    $errorDesc = $desc;
    $errorCode = $code;
    require __DIR__ . '/views/auth/error.php';
    exit;
}

function admin_regenerate_session_or_fail(): void
{
    if (session_regenerate_id(true)) {
        return;
    }

    admin_log('error', '[SECURITY] Admin session regeneration failed');
    session_unset();
    session_destroy();
    admin_render_error('会话异常', '安全会话刷新失败，请重新登录后台。', 500, '500');
}

function admin_hash_for_log(string $value): string
{
    if ($value === '') {
        return '[empty]';
    }
    return substr(hash('sha256', $value), 0, 12);
}

function admin_is_ajax_request(): bool
{
    return (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')
        || (strpos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false);
}

function admin_render_login(
    array $config,
    string $error = '',
    string $username = '',
    int $statusCode = 200,
    string $returnTo = ''
): void
{
    http_response_code($statusCode);
    $loginError = $error;
    $loginInvalidCredentials = $statusCode === 401;
    $usernameValue = $username;
    $loginReturnTo = admin_safe_return_url($returnTo);
    $basePath = rtrim((string) ($config['base_path'] ?? '/app/admin'), '/');
    $loginAction = $basePath . '/index.php?action=login';
    require __DIR__ . '/views/auth/notice.php';
    exit;
}

function admin_login_rate_limit_allows(string $username): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $subject = strtolower($username !== '' ? $username : 'empty');
    $window = (int) ConfigLoader::getTimeout('rate_limit.admin_login', 900);

    $globalIpKey = 'admin_login_ip_' . hash('sha256', $ip);
    if (!RateLimiter::check($globalIpKey, 20, $window)) {
        return false;
    }

    $subjectKey = 'admin_login_subject_' . hash('sha256', $subject . '|' . $ip);
    return RateLimiter::check($subjectKey, 5, $window);
}

function admin_credentials_match(string $username, string $password): bool
{
    // 登录门与 recheckAdminRoleLive 统一走 DashboardConfig 归一化 SSOT，
    // 使占位符 / 内置默认凭证在登录处也 fail-closed（而非仅动作复核阶段）。
    require_once __DIR__ . '/../core/modules/AdminSecurity/DashboardConfig.php';
    return DashboardConfig::passwordLoginMatches($username, $password);
}

function admin_record_authenticated_session(string $mode): void
{
    $_SESSION['admin_logged_in'] = true;
    $_SESSION['admin_role'] = 'admin';
    $_SESSION['admin_auth_mode'] = $mode;
    $_SESSION['last_activity'] = time();
    $_SESSION['admin_ip'] = $_SERVER['REMOTE_ADDR'] ?? '';
    $_SESSION['admin_ua'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $_SESSION['admin_session_regenerated'] = true;
    CsrfProtection::refreshToken();
}

function admin_handle_password_login(array $config): void
{
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!CsrfProtection::verify()) {
        CsrfProtection::reportFailure();
        admin_render_login($config, 'CSRF验证失败，请刷新页面重试', $username, 403, (string) ($_POST['return_to'] ?? ''));
    }

    if (!admin_login_rate_limit_allows($username)) {
        admin_log('warning', '[SECURITY] Admin password login rate limited username_hash=' . admin_hash_for_log($username) . ' ip_hash=' . admin_hash_for_log((string) ($_SERVER['REMOTE_ADDR'] ?? '')));
        admin_render_login($config, '登录尝试过多，请稍后再试', $username, 429, (string) ($_POST['return_to'] ?? ''));
    }

    if (!admin_credentials_match($username, $password)) {
        admin_log('warning', '[SECURITY] Admin password login failed username_hash=' . admin_hash_for_log($username) . ' ip_hash=' . admin_hash_for_log((string) ($_SERVER['REMOTE_ADDR'] ?? '')));
        admin_render_login($config, '账号或密码错误', $username, 401, (string) ($_POST['return_to'] ?? ''));
    }

    admin_regenerate_session_or_fail();
    unset($_SESSION['OPENID'], $_SESSION['admin_openid']);
    unset($_SESSION['admin_authorization_proofs']);
    require_once __DIR__ . '/../core/modules/AdminSecurity/AdminActor.php';
    $_SESSION['admin_username'] = $username;
    AdminActor::establishPassword($username);
    $_SESSION['admin_password_hash_fp'] = DashboardConfig::passwordHashFingerprint();
    admin_record_authenticated_session('password');

    header('Location: ' . admin_safe_return_url((string) ($_POST['return_to'] ?? '')));
    exit;
}

function admin_handle_dashboard_ticket_login(): void
{
    require_once __DIR__ . '/../core/modules/AdminTicket/DashboardTicket.php';
    require_once __DIR__ . '/../core/modules/AdminSecurity/AdminActor.php';
    require_once __DIR__ . '/../core/modules/Authentication/Auth.php';
    require_once __DIR__ . '/../core/modules/Csrf/CsrfProtection.php';

    $openid = DashboardTicket::verifyTicket(
        (string) ($_GET['dt_k'] ?? ''),
        (string) ($_GET['dt_t'] ?? ''),
        (string) ($_GET['dt_s'] ?? '')
    );

    if ($openid !== '' && Auth::getAdminRoleForOpenId($openid) === 'admin') {
        unset($_SESSION['admin_login_error']);
        admin_regenerate_session_or_fail();
        unset($_SESSION['admin_username'], $_SESSION['admin_password_hash_fp'], $_SESSION['admin_authorization_proofs']);
        $_SESSION['admin_openid'] = $openid;
        AdminActor::establishTicket($openid);
        admin_record_authenticated_session('ticket');
        if (($_GET['wf'] ?? '') === '1') {
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: private, no-store');
            header('Location: /admin');
            exit;
        }
    } else {
        admin_log('warning', '[SECURITY] Dashboard ticket login rejected');
        $_SESSION['admin_login_error'] = '后台登录票据无效或已失效，请使用账号密码登录。';
    }

    header('Location: ' . admin_url_without_ticket());
    exit;
}

if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../core/modules/ErrorReporting/SentryBootstrap.php';
    SentryBootstrap::init();
}

// Session 安全配置（必须在 session_start() 之前）
// SECURITY: Admin 使用独立 session 命名空间，与前台隔离防止权限提升
require_once __DIR__ . '/../core/modules/HttpSecurityHeaders/SecurityHeaders.php';
$isHttps = SecurityHeaders::isHttpsRequest();
session_name('ADMIN_SESSION');
ini_set('session.cookie_secure', $isHttps ? '1' : '0');
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');
session_start();

error_reporting(E_ALL);
ini_set('display_errors', 0);

// 安全头（含 HSTS）经 SSOT 发出；CSP 为 admin 特有策略，保留在入口
SecurityHeaders::send();
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'self';");

// Session 超时（1小时）
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > (int)(EnvConfig::get('SESSION_TIMEOUT', 3600)))) {
    session_unset();
    session_destroy();
    session_start();
    admin_regenerate_session_or_fail();
}
// 首页/用户中心签发的一次性后台票据：只兑换 admin_role='admin' 的独立后台 session。
if (isset($_GET['dt_k'], $_GET['dt_t'], $_GET['dt_s'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        admin_handle_dashboard_ticket_login();
    }
}

if (isset($_SESSION['admin_logged_in'])) {
    $_SESSION['last_activity'] = time();
    // Session IP/UA 绑定校验
    $currentIp = $_SERVER['REMOTE_ADDR'] ?? '';
    $currentUa = $_SERVER['HTTP_USER_AGENT'] ?? '';
    // 2026-05-16 第二轮修复：先尝试 /24 子网匹配仍不够 —— 中国电信湖南 NAT 池
    //   实测跨 /24（stored=10.42.1.2 → current=10.42.2.3，同 /16
    //   但 second octet 差 26），单用户出口 IP 漂移范围可达 /16 甚至 /15。
    //   按 OWASP Session Management Cheat Sheet 建议，移动场景 IP 绑定本质
    //   不可行，遂改为：
    //     · IP 不再做强校验、不再销毁 session；仅在跨 /16 异常时记录 forensic 日志
    //     · UA hash_equals 严格匹配 + httpOnly+Secure+SameSite=Lax Cookie + Session
    //       超时（1 小时）+ 控制器侧认证复核 共同构成防御
    if (isset($_SESSION['admin_ip']) && !admin_ip_in_same_carrier_block((string) $_SESSION['admin_ip'], $currentIp)) {
        admin_log('info', '[SECURITY] Admin session IP drifted across carrier block: stored_hash=' . admin_hash_for_log((string) $_SESSION['admin_ip']) . ' current_hash=' . admin_hash_for_log($currentIp) . ' (UA-bound, session retained)');
    }
    if (isset($_SESSION['admin_ua']) && !hash_equals($_SESSION['admin_ua'], $currentUa)) {
        admin_log('warning', '[SECURITY] Admin session UA mismatch');
        session_unset();
        session_destroy();
        session_start();
        admin_regenerate_session_or_fail();
    }
}

// SECURITY: 生产环境强制禁用 DEBUG_MODE
$serverName = $_SERVER['SERVER_NAME'] ?? '';
if (admin_is_production_host() && EnvConfig::get('DEBUG_MODE')) {
    $safeServerName = preg_replace('/[\r\n\x00-\x1f]/', '', $serverName);
    admin_log('warning', 'SECURITY: DEBUG_MODE blocked at dashboard entry (production: ' . $safeServerName . ')');
    EnvConfig::override('DEBUG_MODE', false);
}

require_once __DIR__ . '/../core/modules/Csrf/CsrfProtection.php';
require_once __DIR__ . '/../core/modules/RateLimit/RateLimiter.php';
require_once __DIR__ . '/../core/ConfigLoader.php';
require_once __DIR__ . '/../core/Config.php';
$config = require __DIR__ . '/config/config.php';

if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        admin_render_error('请求方法不允许', '请通过后台界面的退出按钮安全退出。', 405, '405');
    }
    if (!CsrfProtection::verify()) {
        admin_render_error('安全校验失败', 'CSRF 验证未通过，请刷新后台页面后重试。', 403, '403');
    }
    admin_regenerate_session_or_fail();
    session_destroy();
    header("Location: " . $config['base_path'] . "/index.php");
    exit;
}

// Check Auth
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_GET['action'] ?? '') === 'login') {
        admin_handle_password_login($config);
    }

    // A-2 根因修复 (2026-05-10)：AJAX/fetch 请求（X-Requested-With:XMLHttpRequest 或
    //                       Accept: application/json）必须返回 401 JSON 而不是渲染 HTML notice 页。
    //                       原行为下，session 超时后管理员页面 fetch 拿到 200 + HTML，
    //                       resp.json() 抛 SyntaxError，掩盖真实「需要重新登录」的语义。
    //                       前端 fetchJson / postAction / submitAction 已显式带 X-Requested-With
    //                       （refund.js / system.js / orders.js 统一走 fetch + FormData，不再依赖 Zepto）。
    if (admin_is_ajax_request()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => '登录已过期，请重新登录',
            'redirect' => admin_current_return_url(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $loginError = (string) ($_SESSION['admin_login_error'] ?? '');
    unset($_SESSION['admin_login_error']);
    admin_render_login($config, $loginError, '', 200, admin_current_return_url());
}

require_once __DIR__ . '/../core/Request.php';
$requestClass = 'Request';
$request = new $requestClass();

// 路由分发 —— 所有路由定义在 dashboard/config/routes.php
require_once __DIR__ . '/AdminRouter.php';
AdminRouter::dispatch($request, $config);

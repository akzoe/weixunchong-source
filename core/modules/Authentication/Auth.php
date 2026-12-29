<?php
/**
 * 统一认证管理类 — 微信 OAuth + Session 管理
 */

require_once dirname(__DIR__, 2) . '/Database.php';
require_once dirname(__DIR__, 2) . '/Config.php';
require_once dirname(__DIR__, 2) . '/Request.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/AccountDeletedException.php';

class Auth
{
    private static $config = null;
    private static $db = null;

    private const OAUTH_CHALLENGE_SESSION_KEY = 'WECHAT_OAUTH_CHALLENGE';
    private const DRAFT_SCOPE_SESSION_KEY = '_draft_scope_token';
    private const DRAFT_SCOPE_SUBJECT_SESSION_KEY = '_draft_scope_subject';
    private const ADMIN_ROLES = ['admin', 'operator', 'auditor'];

    private static function getConfig()
    {
        if (self::$config === null) {
            self::$config = EnvConfig::all();
        }
        return self::$config;
    }

    private static function getDb()
    {
        if (self::$db === null) {
            self::$db = Database::getInstance();
        }
        return self::$db;
    }

    /** 要求微信认证（主入口），返回 OpenID */
    public static function requireWechatAuth($requireUserInfo = false)
    {
        self::ensureSessionStarted();

        // DEBUG_MODE: 本地开发绕过微信 OAuth
        if (self::ensureDebugSession()) {
            return $_SESSION['OPENID'];
        }

        if (!empty($_SESSION['OPENID'])) {
            if (!self::isActiveSessionOpenId((string) $_SESSION['OPENID'])) {
                self::clearIdentitySession();
                // returnUrl 留空走 resolveOauthReturnUrl 的 fallback 链：调用方 setRedirectUrl
                // 的地址优先（POST 场景 currentRequestPath 会丢 query，2026-07-03 支付断链事故）
                header('Location: ' . self::beginWechatOAuth((bool) $requireUserInfo));
                exit;
            }
            $lastCheck = $_SESSION['_last_user_check'] ?? 0;
            if (time() - $lastCheck > ConfigLoader::getTimeout('auth.user_check_interval', 3600)) {
                self::checkAndUpdateUserInfo($_SESSION['OPENID']);
                $_SESSION['_last_user_check'] = time();
            }
            return $_SESSION['OPENID'];
        }

        header('Location: ' . self::beginWechatOAuth((bool) $requireUserInfo));
        exit;
    }

    /**
     * 发起统一 OAuth 流程：记录回跳地址、签发单次 state，并返回微信授权 URL
     */
    public static function beginWechatOAuth(bool $requireUserInfo = false, ?string $returnUrl = null): string
    {
        self::ensureSessionStarted();

        $target = self::resolveOauthReturnUrl($returnUrl);
        self::setRedirectUrl($target);

        $challenge = self::issueWechatOauthChallenge($requireUserInfo);

        return self::buildWechatAuthorizeUrl(
            $challenge['state'],
            !empty($challenge['require_user_info'])
        );
    }

    /**
     * 校验并单次消费 OAuth state
     *
     * @return array{valid:bool,reason:string,require_user_info?:bool}
     */
    public static function consumeWechatOauthState(?string $state): array
    {
        self::ensureSessionStarted();

        $challenge = $_SESSION[self::OAUTH_CHALLENGE_SESSION_KEY] ?? null;
        if (!is_array($challenge) || empty($challenge['state']) || !array_key_exists('issued_at', $challenge)) {
            unset($_SESSION[self::OAUTH_CHALLENGE_SESSION_KEY]);
            return ['valid' => false, 'reason' => 'missing_challenge'];
        }

        if (!is_string($state) || $state === '') {
            return ['valid' => false, 'reason' => 'missing_state'];
        }

        $issuedAt = (int) $challenge['issued_at'];
        if ($issuedAt <= 0 || (time() - $issuedAt) > ConfigLoader::getTimeout('auth.oauth_state_ttl', 300)) {
            unset($_SESSION[self::OAUTH_CHALLENGE_SESSION_KEY]);
            return ['valid' => false, 'reason' => 'expired_state'];
        }

        if (!hash_equals((string) $challenge['state'], $state)) {
            return ['valid' => false, 'reason' => 'state_mismatch'];
        }

        unset($_SESSION[self::OAUTH_CHALLENGE_SESSION_KEY]);

        return [
            'valid' => true,
            'reason' => 'ok',
            'require_user_info' => !empty($challenge['require_user_info']),
        ];
    }

    /**
     * 统一处理 OAuth 回调，成功后返回安全跳转地址
     */
    public static function handleWechatCallback(): string
    {
        self::ensureSessionStarted();

        $validation = self::consumeWechatOauthState(
            isset($_GET['state']) ? (string) $_GET['state'] : null
        );

        if (!$validation['valid']) {
            Logger::channel('default')->warning('[Auth] Rejected WeChat OAuth callback: ' . $validation['reason']);
            throw new InvalidArgumentException('invalid_oauth_state:' . $validation['reason']);
        }

        $code = isset($_GET['code']) ? (string) $_GET['code'] : '';
        if ($code === '') {
            throw new InvalidArgumentException('missing_oauth_code');
        }

        $config = self::getConfig();
        $tokenData = self::getAccessToken($code, $config['WECHAT_APP_ID'], $config['WECHAT_APP_SECRET']);

        if (!isset($tokenData['openid'])) {
            $errInfo = 'errcode=' . ($tokenData['errcode'] ?? 'N/A') . ' errmsg=' . ($tokenData['errmsg'] ?? 'N/A');
            Logger::channel('default')->error('[Auth] 获取 OpenID 失败: ' . $errInfo);
            throw new RuntimeException('Failed to obtain OpenID from WeChat');
        }

        $openid = (string) $tokenData['openid'];

        // 防止 Session 固定攻击
        session_regenerate_id(true);
        self::clearIdentitySession();
        $_SESSION['OPENID'] = $openid;
        $_SESSION['_last_user_check'] = time();

        $userInfo = (!empty($validation['require_user_info']) && isset($tokenData['access_token']))
            ? self::getWechatUserInfo((string) $tokenData['access_token'], $openid)
            : [];

        if (!self::saveUserInfo($openid, $userInfo)) {
            self::clearIdentitySession();
            throw new AccountDeletedException('deleted_account');
        }
        self::syncLegacySessionFields($openid, $userInfo);

        return self::getRedirectUrl() ?? '/app/';
    }

    /** Only for the trusted admin OAuth callback. Never create a front-office user here. */
    public static function verifiedWechatAdmin(string $code): string
    {
        $config = self::getConfig();
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $code)
            || empty($config['WECHAT_APP_ID']) || empty($config['WECHAT_APP_SECRET'])) {
            return '';
        }
        $token = self::getAccessToken($code, $config['WECHAT_APP_ID'], $config['WECHAT_APP_SECRET']);
        $openid = $token['openid'] ?? null;
        return is_string($openid) && $openid !== '' && self::getAdminRoleForOpenId($openid) === 'admin'
            ? $openid : '';
    }

    private static function getAccessToken($code, $appId, $appSecret)
    {
        $url = 'https://api.weixin.qq.com/sns/oauth2/access_token?'
            . "appid={$appId}&secret={$appSecret}&code={$code}&grant_type=authorization_code";
        return self::fetchWechatApi($url, 'getAccessToken', true);
    }

    private static function getWechatUserInfo($accessToken, $openid)
    {
        $url = 'https://api.weixin.qq.com/sns/userinfo?'
            . "access_token={$accessToken}&openid={$openid}&lang=zh_CN";
        return self::fetchWechatApi($url, 'getWechatUserInfo(openid:' . LogSanitizer::mask($openid, 'openid') . ')', false);
    }

    /**
     * 通用微信 API 请求
     * @param bool $throwOnError true=失败抛异常, false=失败返回空数组
     */
    private static function fetchWechatApi(string $url, string $context, bool $throwOnError): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => ConfigLoader::getTimeout('curl.auth_timeout', 10),
            CURLOPT_CONNECTTIMEOUT => ConfigLoader::getTimeout('curl.auth_connect', 5),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $errno    = curl_errno($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $response === false) {
            Logger::channel('default')->error("[Auth] {$context} 连接微信 API 失败 (curl_errno={$errno}: {$error})");
            if ($throwOnError) {
                throw new Exception('Failed to connect to WeChat API');
            }
            return [];
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            Logger::channel('default')->error("[Auth] {$context} JSON 解析失败");
            if ($throwOnError) {
                throw new Exception('Failed to parse WeChat API response');
            }
            return [];
        }

        if (isset($data['errcode']) && $data['errcode'] !== 0) {
            Logger::channel('default')->error("[Auth] {$context} 微信 API 错误 - errcode: {$data['errcode']}");
            if ($throwOnError) {
                throw new Exception('WeChat API error: ' . ($data['errmsg'] ?? 'unknown'));
            }
            return [];
        }

        return $data;
    }

    private static function saveUserInfo($openid, $userInfo = []): bool
    {
        $db = null;
        try {
            $db = self::getDb();
            $db->beginTransaction();
            $existingUser = $db->getRowStrict(
                'SELECT id, username FROM wx_users WHERE openid = ? FOR UPDATE',
                [$openid]
            );

            $now = date('Y-m-d H:i:s');
            $extra = self::extractUserFields($userInfo);

            if ($existingUser) {
                // 拦截已注销账户复活
                if ($existingUser['username'] === '已注销') {
                    Logger::channel('default')->warning('[Auth] 已注销账户尝试重新登录，已拦截 - openid: ' . LogSanitizer::mask($openid, 'openid'));
                    $db->rollback();
                    self::clearIdentitySession();
                    return false;
                }
                $db->update('wx_users', array_merge(['last_visit_time' => $now], $extra), 'openid = ?', [$openid]);
                $userId = $existingUser['id'];
            } else {
                $userId = $db->insert('wx_users', array_merge([
                    'openid' => $openid,
                    'registration_time' => $now,
                    'last_visit_time' => $now,
                ], $extra));
            }
            $db->commit();
            $_SESSION['USER_ID'] = $userId;
            return true;
        } catch (Throwable $e) {
            if ($db instanceof Database && $db->inTransaction()) {
                $db->rollback();
            }
            Logger::channel('default')->error("[Auth] saveUserInfo 失败 - openid: " . LogSanitizer::mask($openid, 'openid') . ", error: {$e->getMessage()}");
            return false;
        }
    }

    /** 从微信 userInfo 提取可存储字段 */
    private static function extractUserFields(array $userInfo): array
    {
        $fields = [];
        if (isset($userInfo['nickname'])) {
            $nickname = (string) $userInfo['nickname'];
            $fields['username'] = $nickname === '已注销' ? '微信用户' : $nickname;
        }
        if (isset($userInfo['headimgurl'])) {
            $fields['avatar_url'] = $userInfo['headimgurl'];
        }
        return $fields;
    }

    private static function checkAndUpdateUserInfo($openid)
    {
        try {
            $db = self::getDb();
            $user = $db->getRow('SELECT last_visit_time, username FROM wx_users WHERE openid = ?', [$openid]);

            if (!$user || ($user['username'] ?? '') === '已注销') {
                self::clearIdentitySession();
                return self::requireWechatAuth();
            }

            $lastVisit = strtotime($user['last_visit_time'] ?? '') ?: 0;
            $timeout = self::getConfig()['SESSION_TIMEOUT'] ?? 3600;

            if ((time() - $lastVisit) > $timeout) {
                $db->update('wx_users', ['last_visit_time' => date('Y-m-d H:i:s')], 'openid = ?', [$openid]);
            }
        } catch (Exception $e) {
            Logger::channel('default')->error("[Auth] checkAndUpdateUserInfo 失败 - openid: " . LogSanitizer::mask($openid, 'openid') . ", error: {$e->getMessage()}");
        }
    }

    public static function getCurrentOpenId()
    {
        self::ensureSessionStarted();
        if (empty($_SESSION['OPENID']) && empty($_SESSION['user_phone'])) {
            self::ensureDebugSession();
        }
        $openid = !empty($_SESSION['OPENID']) ? (string) $_SESSION['OPENID'] : null;
        if ($openid !== null && !self::isActiveSessionOpenId($openid)) {
            self::clearIdentitySession();
            return null;
        }
        return $openid;
    }

    public static function getAdminRoleForOpenId(string $openid): string
    {
        $openid = trim($openid);
        if ($openid === '') {
            return '';
        }

        try {
            $db = self::getDb();
            $row = $db->getRow('SELECT username, admin_role FROM wx_users WHERE openid = ?', [$openid]);
            if (is_array($row) && (string) ($row['username'] ?? '') === '已注销') {
                return '';
            }
            $role = is_array($row) ? trim((string) ($row['admin_role'] ?? '')) : '';
            return in_array($role, self::ADMIN_ROLES, true) ? $role : '';
        } catch (Exception $e) {
            Logger::channel('default')->warning("[Auth] getAdminRoleForOpenId 失败 - openid: " . LogSanitizer::mask($openid, 'openid') . ", error: {$e->getMessage()}");
            return '';
        }
    }

    /**
     * 统一身份入口：返回结构化身份信息。
     * 微信环境下优先返回 openid；H5 非微信环境回退手机号；DEBUG_MODE 自动注入 TEST_OPENID。
     *
     * @return array{openid: ?string, phone: ?string, is_wechat: bool, has_identity: bool}
     */
    public static function currentIdentity(): array
    {
        self::ensureSessionStarted();
        if (empty($_SESSION['OPENID']) && empty($_SESSION['user_phone'])) {
            self::ensureDebugSession();
        }
        $openid = self::getCurrentOpenId();
        $phone  = !empty($_SESSION['user_phone']) ? (string) $_SESSION['user_phone'] : null;
        return [
            'openid'       => $openid,
            'phone'        => $phone,
            'is_wechat'    => $openid !== null,
            'has_identity' => $openid !== null || $phone !== null,
        ];
    }

    /** DEBUG_MODE: 自动注入测试 session，返回是否已注入 */
    private static function ensureDebugSession(): bool
    {
        $config = self::getConfig();
        if (empty($config['DEBUG_MODE']) || empty($config['DEBUG_AUTO_LOGIN'])) {
            return false;
        }

        // SECURITY: 生产环境禁止 DEBUG_MODE
        // 修复 M1 中危：使用正向白名单判定，基于 Config::isProduction() 权威环境标识
        if (Config::isProduction()) {
            Logger::channel('default')->warning('[Auth] SECURITY: DEBUG_MODE attempted in production, blocked');
            return false;
        }

        // 非生产环境，允许 DEBUG_MODE 自动登录
        self::ensureSessionStarted();
        if (!isset($_SESSION['OPENID'])) {
            $_SESSION['OPENID'] = $config['TEST_OPENID'] ?? 'test_openid_debug';
            $_SESSION['USER_ID'] = $config['TEST_USER_ID'] ?? 1;
        }
        return true;
    }

    public static function isLoggedIn()
    {
        $identity = self::currentIdentity();
        return $identity['has_identity'];
    }

    /**
     * 浏览器草稿身份作用域：服务端随机值，前端只允许逐字比较。
     * subject 仅保存在 session，用于身份切换时轮换 token，不发送到浏览器。
     */
    public static function currentDraftScope(): string
    {
        $identity = self::currentIdentity();
        $subject = $identity['openid'] !== null
            ? 'openid:' . $identity['openid']
            : ($identity['phone'] !== null ? 'phone:' . $identity['phone'] : 'anonymous');
        $storedSubject = (string) ($_SESSION[self::DRAFT_SCOPE_SUBJECT_SESSION_KEY] ?? '');
        $scope = (string) ($_SESSION[self::DRAFT_SCOPE_SESSION_KEY] ?? '');
        if ($scope === '' || !hash_equals($storedSubject, $subject)) {
            $scope = bin2hex(random_bytes(32));
            $_SESSION[self::DRAFT_SCOPE_SESSION_KEY] = $scope;
            $_SESSION[self::DRAFT_SCOPE_SUBJECT_SESSION_KEY] = $subject;
        }

        return $scope;
    }

    private static function isActiveSessionOpenId(string $openid): bool
    {
        try {
            $db = self::getDb();
            $user = $db->getRow('SELECT username FROM wx_users WHERE openid = ?', [$openid]);
            if (!$user || ($user['username'] ?? '') === '已注销') {
                Logger::channel('default')->warning('[Auth] cleared inactive identity session - openid: ' . LogSanitizer::mask($openid, 'openid'));
                return false;
            }
        } catch (Exception $e) {
            Logger::channel('default')->error('[Auth] isActiveSessionOpenId 失败 - openid: ' . LogSanitizer::mask($openid, 'openid') . ', error: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    public static function logout()
    {
        self::ensureSessionStarted();
        $_SESSION = [];
        session_destroy();
    }

    public static function sanitizeRedirectUrl(string $url, string $fallback = '/app/'): string
    {
        return self::normalizeOauthRedirectUrl($url) ?? $fallback;
    }

    /** 清理 URL 中的 OAuth 参数，302 重定向 */
    private static function cleanUrlParameters(): void
    {
        $url = strtok($_SERVER['REQUEST_URI'], '?');

        $params = $_GET;
        unset($params['code'], $params['state']);

        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        if (!self::isSafeRedirectUrl($url)) {
            $url = '/';
        }

        header('Location: ' . $url);
        exit;
    }

    /** 仅接受安全的相对路径或本站 HTTPS URL，防止开放重定向 */
    public static function setRedirectUrl(string $url): void
    {
        self::ensureSessionStarted();
        $target = self::normalizeOauthRedirectUrl($url);
        if ($target !== null) {
            $_SESSION['REDIRECT_URL'] = $target;
        }
    }

    /** 读取并清空重定向地址（兼容旧调用） */
    public static function getRedirectUrl(): ?string
    {
        self::ensureSessionStarted();

        $url = $_SESSION['REDIRECT_URL'] ?? null;
        unset($_SESSION['REDIRECT_URL']);

        return is_string($url) ? self::normalizeOauthRedirectUrl($url) : null;
    }

    private static function issueWechatOauthChallenge(bool $requireUserInfo = false): array
    {
        $challenge = [
            'state' => bin2hex(random_bytes(16)),
            'issued_at' => time(),
            'require_user_info' => $requireUserInfo,
        ];

        $_SESSION[self::OAUTH_CHALLENGE_SESSION_KEY] = $challenge;

        return $challenge;
    }

    private static function buildWechatAuthorizeUrl(string $state, bool $requireUserInfo = false): string
    {
        $config = self::getConfig();
        $scope = $requireUserInfo ? 'snsapi_userinfo' : 'snsapi_base';

        return 'https://open.weixin.qq.com/connect/oauth2/authorize?'
            . 'appid=' . rawurlencode((string) $config['WECHAT_APP_ID'])
            . '&redirect_uri=' . rawurlencode(self::getWechatCallbackUrl())
            . '&response_type=code'
            . '&scope=' . rawurlencode($scope)
            . '&state=' . rawurlencode($state)
            . '#wechat_redirect';
    }

    private static function getWechatCallbackUrl(): string
    {
        $configured = trim((string) (self::getConfig()['CALLBACK_URL'] ?? ''));
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL)) {
            return $configured;
        }

        return self::buildAbsoluteAppUrl('/app/login/callback');
    }

    private static function buildAbsoluteAppUrl(string $path): string
    {
        return Config::getSiteUrl($path);
    }

    private static function getCurrentRequestPath(): string
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $params = $_GET;
        unset($params['_route'], $params['code'], $params['state']);

        if (!empty($params)) {
            $path .= '?' . http_build_query($params);
        }

        return $path;
    }

    private static function resolveOauthReturnUrl(?string $returnUrl): string
    {
        $candidate = is_string($returnUrl) && $returnUrl !== ''
            ? $returnUrl
            : ($_SESSION['REDIRECT_URL'] ?? self::getCurrentRequestPath());

        return is_string($candidate) ? (self::normalizeOauthRedirectUrl($candidate) ?? '/app/') : '/app/';
    }

    private static function normalizeOauthRedirectUrl(string $url): ?string
    {
        if (!self::isSafeRedirectUrl($url)) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        if (strpos($path, '/app/login') === 0) {
            return '/app/';
        }

        return $url;
    }

    private static function syncLegacySessionFields(string $openid, array $userInfo = []): void
    {
        if (isset($_SESSION['USER_ID'])) {
            $_SESSION['user_id'] = $_SESSION['USER_ID'];
        }

        if (isset($userInfo['nickname']) && is_string($userInfo['nickname'])) {
            $_SESSION['username'] = $userInfo['nickname'];
            return;
        }

        if (!empty($_SESSION['username'])) {
            return;
        }

        try {
            $db = self::getDb();
            $row = $db->getRow('SELECT username FROM wx_users WHERE openid = ?', [$openid]);
            if (!empty($row['username'])) {
                $_SESSION['username'] = $row['username'];
            }
        } catch (Exception $e) {
            Logger::channel('default')->warning("[Auth] syncLegacySessionFields 失败 - openid: " . LogSanitizer::mask($openid, 'openid') . ", error: {$e->getMessage()}");
        }
    }

    private static function ensureSessionStarted(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    private static function clearIdentitySession(): void
    {
        unset(
            $_SESSION['OPENID'],
            $_SESSION['USER_ID'],
            $_SESSION['user_id'],
            $_SESSION['user_phone'],
            $_SESSION['username'],
            $_SESSION['_last_user_check'],
            $_SESSION[self::DRAFT_SCOPE_SESSION_KEY],
            $_SESSION[self::DRAFT_SCOPE_SUBJECT_SESSION_KEY]
        );
    }

    private static function isHttpsRequest(): bool
    {
        // Keep the compatibility helper aligned with the trusted-proxy request decision.
        return (new Request())->isHttps();
    }

    /**
     * 验证 URL 是否为安全的重定向目标
     * 允许: 以 "/" 开头的相对路径(非 "//"), 或 https://www.weixunchong.com 下的 URL
     */
    private static function isSafeRedirectUrl(string $url): bool
    {
        // 先检查控制字符（trim() 会删除部分控制字符，必须在 trim 前检查）
        for ($i = 0; $i < strlen($url); $i++) {
            $ord = ord($url[$i]);
            if ($ord < 0x20 || $ord === 0x7f) {
                return false;
            }
        }

        $url = trim($url);

        $decodedUrl = rawurldecode($url);
        if ($url === '' || $decodedUrl === '') {
            return false;
        }

        // 检查解码后的控制字符
        for ($i = 0; $i < strlen($decodedUrl); $i++) {
            $ord = ord($decodedUrl[$i]);
            if ($ord < 0x20 || $ord === 0x7f) {
                return false;
            }
        }

        if (strpos($decodedUrl, '\\') !== false) {
            return false;
        }

        if ($decodedUrl[0] === '/') {
            return !(strlen($decodedUrl) > 1 && $decodedUrl[1] === '/');
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        return $scheme === 'https' && $host === 'www.weixunchong.com';
    }
}

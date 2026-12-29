<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/Authentication/Auth.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * AuthCoverageTest —— Auth 未覆盖分支的刻画性测试。
 *
 * 与既有测试互补（state 五分支见 AuthOauthCallbackContractTest，redirect 白名单
 * 见 AuthRedirectLoopContractTest，会话自举见 AuthSessionBootTest，注销拦截见
 * AuthDeletedAccountContractTest）：
 *
 *   · requireWechatAuth：DEBUG 直通 / 活跃会话直通 / 过期复检 / 匿名 redirect+exit
 *     与 OPENID 失效 redirect+exit（exit 路径走子进程与 php -S 双观测）
 *   · handleWechatCallback：state 拒绝 / 缺 code / token 端点不可达（真异常面）
 *   · fetchWechatApi：经反射注入 http:// loopback URL，覆盖 curl 失败 / JSON 解析失败 /
 *     errcode!=0 / errcode=0 / 成功五个分支 × throwOnError 两档
 *   · checkAndUpdateUserInfo：last_visit 阈值刷新 / DB 异常静默 / 用户消失时递归登出 exit
 *   · cleanUrlParameters / requireWechatAuth 的 Location 目标：php -S 真响应断言
 *   · syncLegacySessionFields / isHttpsRequest / getCurrentRequestPath /
 *     resolveOauthReturnUrl / getAdminRoleForOpenId / saveUserInfo 异常回滚 / logout
 *
 * 微信 access_token 成功链路（handleWechatCallback L146-170、getWechatUserInfo）
 * 需要 api.weixin.qq.com 的受信 TLS 响应，生产代码无 transport seam，归 E2E。
 */
final class AuthCoverageTest extends TestCase
{
    private const CHALLENGE_KEY = 'WECHAT_OAUTH_CHALLENGE';

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var array<string,string|false> */
    private array $previousEnv = [];
    /** @var array<string,mixed> */
    private array $previousServer = [];
    /** @var resource|null */
    private $serverProc = null;
    /** @var list<resource> */
    private array $serverPipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_authcov_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'ENV' => 'testing',
            'DEBUG_MODE' => false,
            'DEBUG_AUTO_LOGIN' => false,
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_covtest',
            'WECHAT_APP_SECRET' => 'secret_covtest',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        Config::reload();
        $this->resetAuthStatic('config', null);
        $this->resetAuthStatic('db', null);

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $this->stopPhpServer();
        foreach ($this->previousEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->previousEnv = [];
        $_GET = [];
        $_SERVER = $this->previousServer;
        $this->resetAuthStatic('db', null);
        $this->resetAuthStatic('config', null);
        EnvConfig::setForTesting($this->previousEnvConfig);
        Config::reload();
        Logger::reset();
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        $this->removeTree($this->tmpDir);
        parent::tearDown();
    }

    // ── requireWechatAuth（进程内可观测分支）────────────────────

    public function testRequireWechatAuthReturnsDebugIdentityWithoutOauth(): void
    {
        $this->configureEnv([
            'DEBUG_MODE' => true,
            'DEBUG_AUTO_LOGIN' => true,
            'TEST_OPENID' => 'oid_debug_direct',
            'TEST_USER_ID' => 66,
        ]);

        self::assertSame('oid_debug_direct', Auth::requireWechatAuth());
        self::assertSame('oid_debug_direct', $_SESSION['OPENID'] ?? null);
        self::assertSame(66, $_SESSION['USER_ID'] ?? null);
    }

    public function testRequireWechatAuthReturnsSessionOpenidForActiveUser(): void
    {
        $_SESSION['OPENID'] = 'oid_active';
        $_SESSION['_last_user_check'] = time();
        $db = new RecordingFakeDatabase(['username' => 'active']);
        $this->resetAuthStatic('db', $db);

        self::assertSame('oid_active', Auth::requireWechatAuth());

        self::assertCount(1, $db->queries, '活跃会话只做 isActiveSessionOpenId 一次校验');
        self::assertStringContainsString('SELECT username FROM wx_users', $db->queries[0]['sql']);
        self::assertSame(['oid_active'], $db->queries[0]['params']);
    }

    public function testRequireWechatAuthRechecksUserWhenCheckIntervalElapsed(): void
    {
        $_SESSION['OPENID'] = 'oid_stale_check';
        $_SESSION['_last_user_check'] = time() - 7200; // 超过 auth.user_check_interval
        $rows = [
            ['username' => 'active'],                                              // isActiveSessionOpenId
            ['username' => 'active', 'last_visit_time' => date('Y-m-d H:i:s')],    // checkAndUpdateUserInfo
        ];
        $db = new RecordingFakeDatabase(static function () use (&$rows) {
            return array_shift($rows);
        });
        $this->resetAuthStatic('db', $db);

        self::assertSame('oid_stale_check', Auth::requireWechatAuth());
        self::assertCount(2, $db->queries, '复检窗口过期须追加 checkAndUpdateUserInfo 查询');
        self::assertStringContainsString('last_visit_time', $db->queries[1]['sql']);
        self::assertSame([], $db->updates, 'last_visit 仍新鲜时不刷新');
        self::assertGreaterThan(0, $_SESSION['_last_user_check'] ?? 0, '_last_user_check 须被重置为当前时间');
    }

    public function testRequireWechatAuthRefreshesStaleLastVisit(): void
    {
        $_SESSION['OPENID'] = 'oid_stale_visit';
        $_SESSION['_last_user_check'] = time() - 7200;
        $rows = [
            ['username' => 'active'],
            ['username' => 'active', 'last_visit_time' => date('Y-m-d H:i:s', time() - 7200)],
        ];
        $db = new RecordingFakeDatabase(static function () use (&$rows) {
            return array_shift($rows);
        });
        $this->resetAuthStatic('db', $db);
        $this->configureEnv(['SESSION_TIMEOUT' => 3600]);

        self::assertSame('oid_stale_visit', Auth::requireWechatAuth());
        self::assertCount(1, $db->updates, 'last_visit 超过 SESSION_TIMEOUT 须刷新');
        self::assertSame('wx_users', $db->updates[0]['table']);
        self::assertArrayHasKey('last_visit_time', $db->updates[0]['data']);
        self::assertSame(['oid_stale_visit'], $db->updates[0]['params']);
    }

    // ── handleWechatCallback 边界 ────────────────────────────────

    public function testHandleCallbackThrowsOnMissingChallenge(): void
    {
        $_GET = ['state' => 'whatever', 'code' => 'CODE'];

        try {
            Auth::handleWechatCallback();
            self::fail('must throw');
        } catch (InvalidArgumentException $e) {
            self::assertSame('invalid_oauth_state:missing_challenge', $e->getMessage());
        }

        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[Auth] Rejected WeChat OAuth callback: missing_challenge', $log);
    }

    public function testHandleCallbackConsumesValidStateThenThrowsOnMissingCode(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['state' => 'st-1', 'issued_at' => time(), 'require_user_info' => false];
        $_GET = ['state' => 'st-1'];

        try {
            Auth::handleWechatCallback();
            self::fail('must throw');
        } catch (InvalidArgumentException $e) {
            self::assertSame('missing_oauth_code', $e->getMessage());
        }
        self::assertArrayNotHasKey(self::CHALLENGE_KEY, $_SESSION, '合法 state 已被单次消费');
    }

    public function testHandleCallbackPropagatesTokenEndpointFailure(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['state' => 'st-2', 'issued_at' => time(), 'require_user_info' => false];
        $_GET = ['state' => 'st-2', 'code' => 'AUTH_CODE_X'];
        $this->forceConnectionRefused();

        try {
            Auth::handleWechatCallback();
            self::fail('unreachable token endpoint must throw');
        } catch (Exception $e) {
            self::assertSame('Failed to connect to WeChat API', $e->getMessage());
        }
        self::assertArrayNotHasKey('OPENID', $_SESSION, '失败不得残留身份');
    }

    // ── fetchWechatApi（反射 + 本地 HTTP fixture）───────────────

    public function testFetchWechatApiReturnsDecodedArrayOnSuccess(): void
    {
        $port = $this->startJsonFixture();
        $result = $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/ok', 'ctx', true);

        self::assertSame('o_fixture', $result['openid']);
        self::assertSame('AT_FIXTURE', $result['access_token']);
    }

    public function testFetchWechatApiThrowsOnCurlFailureWhenThrowOnError(): void
    {
        $this->forceConnectionRefused();
        try {
            $this->invokeFetchWechatApi('https://api.weixin.qq.com/sns/oauth2/access_token?x=1', 'getAccessToken', true);
            self::fail('must throw');
        } catch (Exception $e) {
            self::assertSame('Failed to connect to WeChat API', $e->getMessage());
        }
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[Auth] getAccessToken 连接微信 API 失败', $log);
    }

    public function testFetchWechatApiReturnsEmptyArrayOnCurlFailureWhenNotThrowing(): void
    {
        $this->forceConnectionRefused();
        $result = $this->invokeFetchWechatApi('https://api.weixin.qq.com/sns/userinfo?x=1', 'getWechatUserInfo', false);

        self::assertSame([], $result, '非抛档须静默返回空数组');
    }

    public function testFetchWechatApiThrowsOnUnparseableJsonWhenThrowOnError(): void
    {
        $port = $this->startJsonFixture();
        try {
            $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/badjson', 'ctx', true);
            self::fail('must throw');
        } catch (Exception $e) {
            self::assertSame('Failed to parse WeChat API response', $e->getMessage());
        }
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[Auth] ctx JSON 解析失败', $log);
    }

    public function testFetchWechatApiReturnsEmptyArrayOnUnparseableJsonWhenNotThrowing(): void
    {
        $port = $this->startJsonFixture();
        self::assertSame([], $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/badjson', 'ctx', false));
    }

    public function testFetchWechatApiThrowsOnErrcodeWhenThrowOnError(): void
    {
        $port = $this->startJsonFixture();
        try {
            $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/errcode', 'ctx', true);
            self::fail('must throw');
        } catch (Exception $e) {
            self::assertSame('WeChat API error: invalid code', $e->getMessage(), 'errmsg 须透传到异常消息');
        }
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[Auth] ctx 微信 API 错误 - errcode: 40029', $log);
    }

    public function testFetchWechatApiReturnsEmptyArrayOnErrcodeWhenNotThrowing(): void
    {
        $port = $this->startJsonFixture();
        self::assertSame([], $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/errcode', 'ctx', false));
    }

    public function testFetchWechatApiTreatsErrcodeZeroAsSuccess(): void
    {
        $port = $this->startJsonFixture();
        $result = $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/errzero', 'ctx', true);

        self::assertSame(0, $result['errcode']);
        self::assertSame('bar', $result['foo']);
    }

    public function testFetchWechatApiIgnoresHttpStatusWhenBodyIsValidJson(): void
    {
        $port = $this->startJsonFixture();
        // 刻画现状：fetchWechatApi 不检查 HTTP 状态码，仅看 curl errno + JSON
        $result = $this->invokeFetchWechatApi('http://127.0.0.1:' . $port . '/http500', 'ctx', true);

        self::assertSame('still-parsed', $result['marker'], '非 2xx 但 JSON 合法时仍返回解析结果（现状刻画）');
    }

    // ── checkAndUpdateUserInfo（反射直测非 exit 分支）────────────

    public function testCheckAndUpdateUserInfoRefreshesStaleLastVisit(): void
    {
        $_SESSION['OPENID'] = 'oid_chk';
        $db = new RecordingFakeDatabase(['username' => 'u', 'last_visit_time' => date('Y-m-d H:i:s', time() - 7200)]);
        $this->resetAuthStatic('db', $db);
        $this->configureEnv(['SESSION_TIMEOUT' => 3600]);

        $this->invokeAuth('checkAndUpdateUserInfo', 'oid_chk');

        self::assertCount(1, $db->updates);
        self::assertSame(['oid_chk'], $db->updates[0]['params']);
    }

    public function testCheckAndUpdateUserInfoSkipsFreshLastVisit(): void
    {
        $db = new RecordingFakeDatabase(['username' => 'u', 'last_visit_time' => date('Y-m-d H:i:s')]);
        $this->resetAuthStatic('db', $db);
        $this->configureEnv(['SESSION_TIMEOUT' => 3600]);

        $this->invokeAuth('checkAndUpdateUserInfo', 'oid_fresh');

        self::assertSame([], $db->updates, '新鲜 last_visit 不得重复刷新');
    }

    public function testCheckAndUpdateUserInfoTreatsInvalidLastVisitAsStale(): void
    {
        $db = new RecordingFakeDatabase(['username' => 'u', 'last_visit_time' => 'not-a-date']);
        $this->resetAuthStatic('db', $db);

        $this->invokeAuth('checkAndUpdateUserInfo', 'oid_bad_date');

        self::assertCount(1, $db->updates, '无法解析的 last_visit 按过期处理');
    }

    public function testCheckAndUpdateUserInfoSwallowsDbExceptionWithLog(): void
    {
        $db = new RecordingFakeDatabase(static function (): array {
            throw new RuntimeException('readonly replica gone');
        });
        $this->resetAuthStatic('db', $db);

        $this->invokeAuth('checkAndUpdateUserInfo', 'oid_dberr'); // 不得抛出

        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString(
            '[Auth] checkAndUpdateUserInfo 失败 - openid: ' . LogSanitizer::mask('oid_dberr', 'openid') . ', error: readonly replica gone',
            $log
        );
    }

    // ── getAdminRoleForOpenId ────────────────────────────────────

    /** @return array<string, array{0:string,1:string}> */
    public static function adminRoleProvider(): array
    {
        return [
            'admin'    => ['admin', 'admin'],
            'operator' => ['operator', 'operator'],
            'auditor'  => ['auditor', 'auditor'],
            'unknown role' => ['superadmin', ''],
            'empty role'   => ['', ''],
        ];
    }

    /** @dataProvider adminRoleProvider */
    public function testGetAdminRoleForOpenIdWhitelistsKnownRoles(string $role, string $expected): void
    {
        $this->resetAuthStatic('db', new RecordingFakeDatabase(['username' => 'u', 'admin_role' => $role]));

        self::assertSame($expected, Auth::getAdminRoleForOpenId('oid_role'));
    }

    public function testGetAdminRoleForOpenIdFailsClosedOnDbError(): void
    {
        $this->resetAuthStatic('db', new RecordingFakeDatabase(static function (): array {
            throw new RuntimeException('role lookup down');
        }));

        self::assertSame('', Auth::getAdminRoleForOpenId('oid_role_err'));
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[Auth] getAdminRoleForOpenId 失败 - openid: ' . LogSanitizer::mask('oid_role_err', 'openid'), $log);
    }

    // ── isLoggedIn / currentIdentity / logout ────────────────────

    public function testIsLoggedInFalseWhenAnonymousAndDebugOff(): void
    {
        self::assertFalse(Auth::isLoggedIn());
    }

    public function testIsLoggedInTrueWithPhoneOnlyIdentity(): void
    {
        $_SESSION['user_phone'] = '13800138000';

        self::assertTrue(Auth::isLoggedIn());

        $identity = Auth::currentIdentity();
        self::assertNull($identity['openid']);
        self::assertSame('13800138000', $identity['phone']);
        self::assertFalse($identity['is_wechat']);
        self::assertTrue($identity['has_identity']);
    }

    public function testLogoutClearsAndDestroysSession(): void
    {
        $_SESSION['OPENID'] = 'oid_out';
        $_SESSION['user_phone'] = '13800138000';

        Auth::logout();

        self::assertSame([], $_SESSION, 'logout 必须清空会话数组');
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'logout 必须销毁会话');
        session_start(); // 供 tearDown 统一销毁
    }

    // ── isHttpsRequest ───────────────────────────────────────────

    /** @return array<string, array{0:?string,1:?string,2:bool}> */
    public static function httpsFlagProvider(): array
    {
        return [
            'https on'      => ['on', null, true],
            'https 1'       => ['1', null, true],
            'https off'     => ['off', null, false],
            'forwarded https' => [null, 'https', true],
            'forwarded http'  => [null, 'http', false],
            'neither'       => [null, null, false],
            'https off but forwarded https' => ['off', 'https', true],
        ];
    }

    /** @dataProvider httpsFlagProvider */
    public function testIsHttpsRequestReadsHttpsAndForwardedProto(?string $https, ?string $forwarded, bool $expected): void
    {
        $this->configureEnv(['TRUSTED_PROXIES' => ['127.0.0.1']]);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        if ($https !== null) {
            $_SERVER['HTTPS'] = $https;
        }
        if ($forwarded !== null) {
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = $forwarded;
        }

        self::assertSame($expected, $this->invokeAuth('isHttpsRequest'));
    }

    public function testAuthHttpsHelperCannotTrustAnUnconfiguredClientProxy(): void
    {
        $this->configureEnv(['TRUSTED_PROXIES' => ['127.0.0.1']]);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.91';
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        self::assertFalse($this->invokeAuth('isHttpsRequest'));
    }

    // ── getCurrentRequestPath / resolveOauthReturnUrl ────────────

    public function testCurrentRequestPathStripsRouteAndOauthParams(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/orders?status=pending_use';
        $_GET = ['_route' => 'orders', 'code' => 'AUTH', 'state' => 'ST', 'status' => 'pending_use'];

        self::assertSame('/app/orders?status=pending_use', $this->invokeAuth('getCurrentRequestPath'));
    }

    public function testCurrentRequestPathFallsBackToSlash(): void
    {
        unset($_SERVER['REQUEST_URI']);
        $_GET = [];
        self::assertSame('/', $this->invokeAuth('getCurrentRequestPath'));

        $_SERVER['REQUEST_URI'] = '?a=1'; // path 缺失
        $_GET = ['a' => '1'];
        self::assertSame('/?a=1', $this->invokeAuth('getCurrentRequestPath'));
    }

    public function testOauthStartFallsBackToCurrentRequestPath(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/publish?x=1';
        $_GET = ['x' => '1'];

        Auth::beginWechatOAuth(false, null);

        self::assertSame('/app/publish?x=1', $_SESSION['REDIRECT_URL'] ?? null);
    }

    public function testOauthStartFallsBackToAppRootForNonStringSessionRedirect(): void
    {
        $_SESSION['REDIRECT_URL'] = ['not-a-string'];
        $_SERVER['REQUEST_URI'] = '/app/anywhere';

        Auth::beginWechatOAuth(false, null);

        self::assertSame('/app/', $_SESSION['REDIRECT_URL'] ?? null, '非标量会话回跳地址必须回落 /app/');
    }

    public function testOauthStartFallsBackToAppRootForUnsafeExplicitReturn(): void
    {
        Auth::beginWechatOAuth(false, 'javascript:alert(1)');

        self::assertSame('/app/', $_SESSION['REDIRECT_URL'] ?? null);
    }

    // ── syncLegacySessionFields ──────────────────────────────────

    public function testSyncLegacyFieldsMirrorsUserIdIntoLowercaseKey(): void
    {
        $_SESSION['USER_ID'] = 77;
        $this->invokeAuth('syncLegacySessionFields', 'oid_sync', []);

        self::assertSame(77, $_SESSION['user_id'] ?? null, 'USER_ID 须镜像到旧键 user_id');
    }

    public function testSyncLegacyFieldsPrefersProvidedNickname(): void
    {
        $db = new RecordingFakeDatabase(['username' => 'db_name']);
        $this->resetAuthStatic('db', $db);

        $this->invokeAuth('syncLegacySessionFields', 'oid_sync', ['nickname' => '微信昵称']);

        self::assertSame('微信昵称', $_SESSION['username'] ?? null);
        self::assertSame([], $db->queries, '自带 nickname 时不得再查库');
    }

    public function testSyncLegacyFieldsKeepsExistingSessionUsername(): void
    {
        $_SESSION['username'] = '旧昵称';
        $db = new RecordingFakeDatabase(['username' => 'db_name']);
        $this->resetAuthStatic('db', $db);

        $this->invokeAuth('syncLegacySessionFields', 'oid_sync', []);

        self::assertSame('旧昵称', $_SESSION['username'], '已有会话昵称不得被覆盖');
        self::assertSame([], $db->queries);
    }

    public function testSyncLegacyFieldsReadsUsernameFromDbWhenAbsent(): void
    {
        $db = new RecordingFakeDatabase(['username' => '库里昵称']);
        $this->resetAuthStatic('db', $db);

        $this->invokeAuth('syncLegacySessionFields', 'oid_sync_db', []);

        self::assertSame('库里昵称', $_SESSION['username'] ?? null);
        self::assertSame(['oid_sync_db'], $db->queries[0]['params'], '兜底查询须以 openid 为主体参数');
    }

    public function testSyncLegacyFieldsSwallowsDbExceptionWithLog(): void
    {
        $this->resetAuthStatic('db', new RecordingFakeDatabase(static function (): array {
            throw new RuntimeException('sync db down');
        }));

        $this->invokeAuth('syncLegacySessionFields', 'oid_sync_err', []);

        self::assertArrayNotHasKey('username', $_SESSION);
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString('[Auth] syncLegacySessionFields 失败 - openid: ' . LogSanitizer::mask('oid_sync_err', 'openid'), $log);
    }

    // ── saveUserInfo 异常回滚分支 ────────────────────────────────

    public function testSaveUserInfoRollsBackAndReturnsFalseOnDbFailure(): void
    {
        $db = new RecordingFakeDatabase(static function (): array {
            throw new RuntimeException('conn lost mid-tx');
        });
        $this->resetAuthStatic('db', $db);

        self::assertFalse($this->invokeAuth('saveUserInfo', 'oid_tx_fail', []));
        self::assertSame(['begin', 'rollback'], $db->calls, '锁行查询失败须回滚已开事务');
        $log = (string) file_get_contents($this->tmpDir . '/default.log');
        self::assertStringContainsString(
            '[Auth] saveUserInfo 失败 - openid: ' . LogSanitizer::mask('oid_tx_fail', 'openid') . ', error: conn lost mid-tx',
            $log
        );
    }

    // ── 子进程：exit 路径（CLI，header 不可见，用 session 落盘断言）──

    public function testRequireWechatAuthAnonymousRedirectsAndExits(): void
    {
        $result = $this->runAuthSubprocess(<<<'PHP'
Auth::requireWechatAuth();
echo 'REACHED';
PHP
        );

        self::assertSame('', $result['stdout'], '匿名调用必须在 header() 后 exit，不得继续执行');
        self::assertStringNotContainsString('Fatal', $result['stderr']);

        $session = $this->readSubprocessSession();
        self::assertStringContainsString('WECHAT_OAUTH_CHALLENGE', $session, 'OAuth 挑战必须落会话');
        self::assertStringContainsString('REDIRECT_URL', $session);
        self::assertStringNotContainsString('OPENID', $session);
    }

    public function testRequireWechatAuthClearsInactiveOpenidAndExits(): void
    {
        $result = $this->runAuthSubprocess(<<<'PHP'
$_SESSION['OPENID'] = 'oid_gone';
$_SESSION['USER_ID'] = 55;
$prop = new ReflectionProperty(Auth::class, 'db');
$prop->setAccessible(true);
$prop->setValue(null, new RecordingFakeDatabase(null)); // 查无此用户 → 失效身份

Auth::requireWechatAuth();
echo 'REACHED';
PHP
        );

        self::assertSame('', $result['stdout'], '失效 OPENID 必须清身份后 redirect+exit');

        $session = $this->readSubprocessSession();
        self::assertStringNotContainsString('OPENID', $session, '失效身份不得留在会话');
        self::assertStringNotContainsString('USER_ID', $session);
        self::assertStringContainsString('WECHAT_OAUTH_CHALLENGE', $session, '仍须重新签发 OAuth 挑战');
    }

    public function testCheckAndUpdateUserInfoLogsOutWhenUserVanished(): void
    {
        $result = $this->runAuthSubprocess(<<<'PHP'
$_SESSION['OPENID'] = 'oid_vanished';
$_SESSION['USER_ID'] = 55;
$prop = new ReflectionProperty(Auth::class, 'db');
$prop->setAccessible(true);
$prop->setValue(null, new RecordingFakeDatabase(null));

$m = new ReflectionMethod(Auth::class, 'checkAndUpdateUserInfo');
$m->setAccessible(true);
$m->invoke(null, 'oid_vanished');
echo 'REACHED';
PHP
        );

        // 用户消失 → clearIdentitySession + 递归 requireWechatAuth → redirect+exit
        self::assertSame('', $result['stdout'], '用户消失须递归走 OAuth 并 exit');
        $session = $this->readSubprocessSession();
        self::assertStringNotContainsString('OPENID', $session);
        self::assertStringContainsString('WECHAT_OAUTH_CHALLENGE', $session);
    }

    // ── php -S：真实 Location 头断言 ─────────────────────────────

    public function testCleanUrlParametersStripsOauthParamsAndKeepsOthers(): void
    {
        $port = $this->startAuthFixture();
        $headers = $this->httpHeaders('http://127.0.0.1:' . $port . '/cb?__scenario=clean&code=AUTHCODE&state=STATE1&keep=1&x=2');

        $location = $this->locationOf($headers);
        self::assertNotNull($location, 'cleanUrlParameters 必须 302');
        self::assertStringNotContainsString('code=', $location, 'code 参数必须被剔除');
        self::assertStringNotContainsString('state=', $location, 'state 参数必须被剔除');
        self::assertStringContainsString('keep=1', $location);
        self::assertStringContainsString('x=2', $location);
        self::assertStringStartsWith('/cb?', $location);
    }

    public function testCleanUrlParametersProducesBarePathWhenOnlyOauthParams(): void
    {
        $port = $this->startAuthFixture();
        $headers = $this->httpHeaders('http://127.0.0.1:' . $port . '/cb?__scenario=clean&code=AUTHCODE&state=STATE1');

        // 剔除 code/state 后 __scenario 保留（fixture 内部参数也随业务参数透传）
        self::assertSame('/cb?__scenario=clean', $this->locationOf($headers));
    }

    public function testCleanUrlParametersFallsBackToSlashWhenResultUnsafe(): void
    {
        $port = $this->startAuthFixture();
        // 注入 %0d%0a → 解码后含控制字符 → isSafeRedirectUrl 拒绝 → '/'
        $headers = $this->httpHeaders('http://127.0.0.1:' . $port . '/cb?__scenario=clean&code=C&state=S&evil=%0d%0a');

        self::assertSame('/', $this->locationOf($headers), '解码后含控制字符的 URL 必须回落 /');
    }

    public function testRequireWechatAuthRedirectsAnonymousToWechatAuthorize(): void
    {
        $port = $this->startAuthFixture();
        $headers = $this->httpHeaders('http://127.0.0.1:' . $port . '/go?__scenario=require-auth');

        $location = $this->locationOf($headers);
        self::assertNotNull($location);
        self::assertStringStartsWith(
            'https://open.weixin.qq.com/connect/oauth2/authorize?appid=wx_fixture',
            (string) $location
        );
        self::assertStringContainsString('scope=snsapi_base', (string) $location);
        self::assertStringContainsString(
            'redirect_uri=' . rawurlencode('https://fixture.example/app/login/callback'),
            (string) $location
        );
        self::assertMatchesRegularExpression('/state=[0-9a-f]{32}/', (string) $location);
    }

    // ── helpers ──────────────────────────────────────────────────

    private function configureEnv(array $overrides): void
    {
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, array_merge([
            'ENV' => 'testing',
            'DEBUG_MODE' => false,
            'DEBUG_AUTO_LOGIN' => false,
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_covtest',
            'WECHAT_APP_SECRET' => 'secret_covtest',
            'SITE_URL' => 'https://www.weixunchong.com',
        ], $overrides)));
        Config::reload();
        $this->resetAuthStatic('config', null);
    }

    /** @return mixed */
    private function invokeAuth(string $method, ...$args)
    {
        $m = wxc_test_accessible(new ReflectionMethod(Auth::class, $method));
        return $m->invoke(null, ...$args);
    }

    /** @return mixed */
    private function invokeFetchWechatApi(string $url, string $context, bool $throwOnError)
    {
        return $this->invokeAuth('fetchWechatApi', $url, $context, $throwOnError);
    }

    private function resetAuthStatic(string $name, $value): void
    {
        wxc_test_accessible(new ReflectionProperty(Auth::class, $name))->setValue(null, $value);
    }

    private function setEnv(string $name, ?string $value): void
    {
        if (!array_key_exists($name, $this->previousEnv)) {
            $this->previousEnv[$name] = getenv($name);
        }
        if ($value === null) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }

    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $this->setEnv($name, 'http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            $this->setEnv($name, null);
        }
    }

    /** 通用 JSON fixture：/ok /badjson /errcode /errzero /http500 */
    private function startJsonFixture(): int
    {
        $docroot = $this->tmpDir . '/jsonsrv';
        mkdir($docroot, 0775, true);
        file_put_contents($docroot . '/index.php', <<<'PHP'
<?php
if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'auth-php-s';
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
switch (true) {
    case $path === '/ok':
        echo '{"openid":"o_fixture","access_token":"AT_FIXTURE","expires_in":7200}';
        break;
    case $path === '/badjson':
        echo 'this-is{not-json';
        break;
    case $path === '/errcode':
        echo '{"errcode":40029,"errmsg":"invalid code"}';
        break;
    case $path === '/errzero':
        echo '{"errcode":0,"foo":"bar"}';
        break;
    case $path === '/http500':
        http_response_code(500);
        echo '{"marker":"still-parsed"}';
        break;
    default:
        http_response_code(404);
        echo 'nf';
}
PHP
        );
        return $this->launchServer($docroot);
    }

    /**
     * Auth fixture：cli-server 下跑真实 HTTP，观测 header()+exit 的 Location。
     * cli-server SAPI 下 EnvConfig::setForTesting 被拒 → 走 APP_CONFIG_PATH 文件配置；
     * 静态缓存跨请求驻留 → 每个请求先反射清零。
     */
    private function startAuthFixture(): int
    {
        $docroot = $this->tmpDir . '/authsrv';
        mkdir($docroot, 0775, true);

        $envFile = $this->tmpDir . '/fixture-env.php';
        file_put_contents($envFile, '<?php return ' . var_export([
            'ENV' => 'testing',
            'DEBUG_MODE' => false,
            'DEBUG_AUTO_LOGIN' => false,
            'WECHAT_APP_ID' => 'wx_fixture',
            'WECHAT_APP_SECRET' => 'secret_fixture',
            'CALLBACK_URL' => 'https://fixture.example/app/login/callback',
            'SITE_URL' => 'https://fixture.example',
        ], true) . ';');

        file_put_contents($docroot . '/index.php', str_replace(
            ['__ROOT__', '__TMP__', '__ENV__'],
            [APP_ROOT, $this->tmpDir, $envFile],
            <<<'PHP'
<?php
if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'auth-php-s';
    exit;
}
define('APP_ROOT', '__ROOT__');
require APP_ROOT . '/vendor/autoload.php';
require APP_ROOT . '/core/EnvConfig.php';
require APP_ROOT . '/core/Config.php';
require APP_ROOT . '/core/ConfigLoader.php';
require APP_ROOT . '/core/Database.php';
require APP_ROOT . '/core/modules/Logging/Logger.php';
require APP_ROOT . '/core/modules/LogPrivacy/LogSanitizer.php';
require APP_ROOT . '/core/modules/Authentication/Auth.php';
ConfigLoader::init(APP_ROOT . '/config');

// 静态缓存跨请求驻留，逐请求清零后重读 env 文件
foreach (['config', 'sourcePath'] as $p) {
    $rp = new ReflectionProperty('EnvConfig', $p);
    $rp->setAccessible(true);
    $rp->setValue(null, null);
}
putenv('APP_CONFIG_PATH=__ENV__');
Logger::setLogDir('__TMP__');
$ap = new ReflectionProperty(Auth::class, 'config');
$ap->setAccessible(true);
$ap->setValue(null, null);

session_start();
$_SESSION = [];
$scenario = $_GET['__scenario'] ?? '';

if ($scenario === 'clean') {
    $m = new ReflectionMethod(Auth::class, 'cleanUrlParameters');
    $m->setAccessible(true);
    $m->invoke(null); // header() + exit
    echo 'REACHED';
} elseif ($scenario === 'require-auth') {
    Auth::requireWechatAuth(); // 匿名 → header() + exit
    echo 'REACHED';
}
http_response_code(200);
echo 'NO-SCENARIO';
PHP
        ));

        return $this->launchServer($docroot);
    }

    private function launchServer(string $docroot): int
    {
        self::assertNull($this->serverProc, '每个测试最多一个 fixture server');
        $php = PHP_BINDIR . '/php';
        self::assertFileExists($php);

        // 先向内核申请一个空闲端口再交给 php -S：随机定段选口会撞上尚未释放的
        // 旧 fixture（就绪探测连上陈旧 server → 无 Location 头的偶发 null）。
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);
        $cmd = sprintf(
            '%s -S 127.0.0.1:%d -t %s %s',
            escapeshellarg($php),
            $port,
            escapeshellarg($docroot),
            escapeshellarg($docroot . '/index.php')
        );
        $this->serverProc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['file', $this->tmpDir . '/srv-out.log', 'a'],
            2 => ['file', $this->tmpDir . '/srv-err.log', 'a'],
        ], $pipes);
        $this->serverPipes = $pipes;
        self::assertIsResource($this->serverProc, 'php -S 启动失败');

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $port . '/?__ping',
            'auth-php-s',
            $this->tmpDir . '/srv-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
        return $port;
    }

    private function stopPhpServer(): void
    {
        if (is_resource($this->serverProc)) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->serverPipes = [];
    }

    /** @return list<string> */
    private function httpHeaders(string $url): array
    {
        $ctx = stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true, 'timeout' => 8]]);
        $body = @file_get_contents($url, false, $ctx);
        self::assertIsArray($http_response_header ?? null, 'fixture 无响应: ' . $body);
        return $http_response_header;
    }

    private function locationOf(array $headers): ?string
    {
        foreach ($headers as $line) {
            if (stripos($line, 'Location:') === 0) {
                return trim(substr($line, 9));
            }
        }
        return null;
    }

    /**
     * CLI 子进程跑 Auth：session 落盘到临时目录，exit 后由父进程读会话文件断言。
     * header() 在 CLI 不可观测，观测面 = stdout 标记 + session 文件内容。
     */
    private function runAuthSubprocess(string $body): array
    {
        $prelude = str_replace(
            ['__ROOT__', '__TMP__'],
            [var_export(APP_ROOT, true), var_export($this->tmpDir, true)],
            <<<'PHP'
<?php
define('APP_ROOT', __ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
EnvConfig::setForTesting([
    'ENV' => 'testing',
    'DEBUG_MODE' => false,
    'DEBUG_AUTO_LOGIN' => false,
    'WECHAT_APP_ID' => 'wx_sub',
    'WECHAT_APP_SECRET' => 'secret_sub',
    'CALLBACK_URL' => 'https://sub.example/app/login/callback',
    'SITE_URL' => 'https://sub.example',
]);
Config::reload();
$cfg = new ReflectionProperty(Auth::class, 'config');
$cfg->setAccessible(true);
$cfg->setValue(null, null);
Logger::setLogDir(__TMP__);
session_save_path(__TMP__);
session_id('authsub');
session_start();
$_SESSION = [];
PHP
        );

        return wxc_test_run_php($prelude . "\n" . $body . "\n");
    }

    private function readSubprocessSession(): string
    {
        return (string) @file_get_contents($this->tmpDir . '/sess_authsub');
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

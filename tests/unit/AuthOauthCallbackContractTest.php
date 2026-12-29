<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * OAuth 回调三段流契约（2026-07-03 登录页页面组整改）。
 *
 * 覆盖两块此前零单测的缺口：
 *   1. Auth::consumeWechatOauthState —— /login/callback 的 CSRF state 校验
 *      （缺挑战/缺 state/过期/不匹配/合法单次消费五分支）；
 *   2. Auth::saveUserInfo 正常路径 —— 登录成功后 wx_users 写入与
 *      $_SESSION['USER_ID'] 会话字段同步（老用户 update、新用户 insert）。
 * 注销负路径见 AuthDeletedAccountContractTest；return 白名单见 AuthRedirectLoopContractTest。
 */

final class AuthOauthCallbackContractTest extends TestCase
{
    private const CHALLENGE_KEY = 'WECHAT_OAUTH_CHALLENGE';
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';

        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_test',
            'WECHAT_APP_SECRET' => 'secret',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        $this->resetAuthStatic('config', null);

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_start();
    }

    protected function tearDown(): void
    {
        $this->resetAuthStatic('db', null);
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetAuthStatic('config', null);

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    }

    // ── 1. state 校验 ──

    public function testStateValidationFailsClosedWithoutIssuedChallenge(): void
    {
        $result = Auth::consumeWechatOauthState('any-state');

        self::assertFalse($result['valid']);
        self::assertSame('missing_challenge', $result['reason']);
    }

    public function testStateValidationRejectsMissingState(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['state' => 'expected', 'issued_at' => time(), 'require_user_info' => false];

        foreach ([null, ''] as $absent) {
            $result = Auth::consumeWechatOauthState($absent);
            self::assertFalse($result['valid']);
            self::assertSame('missing_state', $result['reason']);
        }
    }

    public function testStateValidationRejectsExpiredChallengeAndClearsIt(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['state' => 'expected', 'issued_at' => time() - 301, 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('expected');

        self::assertFalse($result['valid']);
        self::assertSame('expired_state', $result['reason']);
        self::assertArrayNotHasKey(self::CHALLENGE_KEY, $_SESSION, '过期挑战须被清除，不得复用');
    }

    public function testStateValidationRejectsMismatchedState(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['state' => 'expected', 'issued_at' => time(), 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('forged-state');

        self::assertFalse($result['valid']);
        self::assertSame('state_mismatch', $result['reason']);
    }

    public function testIssuedStateIsValidExactlyOnceAndCarriesUserInfoScope(): void
    {
        Auth::beginWechatOAuth(true, '/app/orders');
        $state = (string) $_SESSION[self::CHALLENGE_KEY]['state'];
        self::assertSame(32, strlen($state), 'state 须为 16 字节随机 hex');

        $first = Auth::consumeWechatOauthState($state);
        self::assertTrue($first['valid']);
        self::assertTrue($first['require_user_info'], 'require_user_info 须随挑战透传');

        $replay = Auth::consumeWechatOauthState($state);
        self::assertFalse($replay['valid'], 'state 单次消费，重放必须失败');
        self::assertSame('missing_challenge', $replay['reason']);
    }

    public function testCallbackInvalidRequestsRenderTheActual400ErrorCode(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/AuthController.php');

        self::assertSame(1, substr_count($source, "'errorCode' => '400'"), '400 错误页参数须只有一个权威构造器');
        self::assertSame(2, substr_count($source, '$this->callbackErrorPage('), '无效回调与未知异常须共用同一错误页构造器');
        self::assertStringContainsString("])->status(400);", $source);
    }

    // ── 2. saveUserInfo 正常路径：wx_users 写入 + 会话字段 ──

    public function testExistingUserLoginUpdatesLastVisitAndBindsSessionUserId(): void
    {
        $db = new RecordingFakeDatabase(['id' => 42, 'username' => '老用户']);
        $this->resetAuthStatic('db', $db);

        $result = $this->invokeSaveUserInfo('openid_existing', ['nickname' => '新昵称']);

        self::assertTrue($result);
        self::assertSame(42, $_SESSION['USER_ID'] ?? null, '登录后须把 wx_users.id 写入会话');
        self::assertCount(1, $db->updates);
        self::assertSame([], $db->inserts, '老用户不得重复 insert');
        self::assertSame('wx_users', $db->updates[0]['table']);
        self::assertArrayHasKey('last_visit_time', $db->updates[0]['data']);
        self::assertSame('新昵称', $db->updates[0]['data']['username'] ?? null, '微信昵称须随登录刷新');
        self::assertSame(['openid_existing'], $db->updates[0]['params'], 'update 须以 openid 为主体绑定');
    }

    public function testFirstLoginInsertsWxUserAndBindsSessionUserId(): void
    {
        $db = new RecordingFakeDatabase(null);
        $db->nextInsertId = 777;
        $this->resetAuthStatic('db', $db);

        $result = $this->invokeSaveUserInfo('openid_new', []);

        self::assertTrue($result);
        self::assertSame(777, $_SESSION['USER_ID'] ?? null, '新用户注册后须把自增 id 写入会话');
        self::assertSame([], $db->updates);
        self::assertCount(1, $db->inserts);
        self::assertSame('wx_users', $db->inserts[0]['table']);
        self::assertSame('openid_new', $db->inserts[0]['data']['openid'] ?? null);
        self::assertArrayHasKey('registration_time', $db->inserts[0]['data']);
        self::assertArrayHasKey('last_visit_time', $db->inserts[0]['data']);
    }

    public function testExistingUserLoginLocksAccountRowUntilProfileRefreshCommits(): void
    {
        $reads = [];
        $db = new RecordingFakeDatabase(static function (string $sql, array $params) use (&$reads): array {
            $reads[] = ['sql' => $sql, 'params' => $params];
            return ['id' => 501, 'username' => 'active'];
        });
        $this->resetAuthStatic('db', $db);

        self::assertTrue($this->invokeSaveUserInfo('openid_locked', ['nickname' => '新昵称']));
        self::assertStringContainsString('FOR UPDATE', $reads[0]['sql']);
        self::assertSame(['begin', 'update:wx_users', 'commit'], $db->calls);
        self::assertSame(501, $_SESSION['USER_ID'] ?? null);
    }

    public function testOauthNicknameCannotWriteReservedTerminationSentinel(): void
    {
        $db = new RecordingFakeDatabase(['id' => 502, 'username' => '正常用户']);
        $this->resetAuthStatic('db', $db);

        self::assertTrue($this->invokeSaveUserInfo('openid_reserved_nickname', ['nickname' => '已注销']));

        self::assertCount(1, $db->updates);
        self::assertSame('微信用户', $db->updates[0]['data']['username'] ?? null);
        self::assertSame(['openid_reserved_nickname'], $db->updates[0]['params']);
    }

    public function testFirstOauthLoginAlsoNormalizesReservedTerminationNickname(): void
    {
        $db = new RecordingFakeDatabase(null);
        $db->nextInsertId = 503;
        $this->resetAuthStatic('db', $db);

        self::assertTrue($this->invokeSaveUserInfo('openid_new_reserved_nickname', ['nickname' => '已注销']));

        self::assertCount(1, $db->inserts);
        self::assertSame('微信用户', $db->inserts[0]['data']['username'] ?? null);
        self::assertSame(503, $_SESSION['USER_ID'] ?? null);
    }

    // ── 3. 变异测试补缺（2026-09-22 ledger core_modules_Authentication_Auth）──

    /**
     * scope 必须严格跟随 require_user_info：默认 snsapi_base，
     * 只有 requireUserInfo=true 才升级 snsapi_userinfo。
     * 默认形参/三元/empty 任何一处漂移都会静默放大授权范围。
     */
    public function testOauthUrlScopeFollowsRequireUserInfoFlag(): void
    {
        $base = Auth::beginWechatOAuth();
        self::assertStringContainsString('scope=snsapi_base', $base);
        self::assertStringNotContainsString('snsapi_userinfo', $base);

        $user = Auth::beginWechatOAuth(true, '/app/orders');
        self::assertStringContainsString('scope=snsapi_userinfo', $user, 'require_user_info 须随挑战透传到 scope');
    }

    /** 授权 URL 前缀必须是微信网关 + appid= 参数（concat 漂移会产出非法 URL） */
    public function testAuthorizeUrlStartsWithWechatGatewayAndConfiguredAppId(): void
    {
        $url = Auth::beginWechatOAuth(false, '/app/orders');
        self::assertStringStartsWith(
            'https://open.weixin.qq.com/connect/oauth2/authorize?appid=',
            $url,
            'authorize URL 必须以微信网关 + appid 开头'
        );
        self::assertStringContainsString('appid=wx_test', $url);
    }

    /**
     * challenge 非数组时必须 fail-closed 返回 missing_challenge：
     * `||`→`&&` 会让 array_key_exists 落到字符串上 TypeError。
     */
    public function testStateValidationRejectsNonArrayChallengePayload(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = 'garbage-string';

        $result = Auth::consumeWechatOauthState('any-state');

        self::assertFalse($result['valid']);
        self::assertSame('missing_challenge', $result['reason']);
        self::assertArrayNotHasKey(self::CHALLENGE_KEY, $_SESSION, '畸形挑战必须被清除');
    }

    /**
     * 挑战是数组但缺 state 字段（带 issued_at）必须按 missing_challenge 拒绝：
     * 首个守卫 `!is_array || empty(state) || !isset(issued_at)` 任一为真即拒，
     * `||`→`&&` 会让缺 state 的挑战滑进后续 state_mismatch 分支。
     */
    public function testStateValidationRejectsChallengeMissingStateField(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['issued_at' => time(), 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('whatever');

        self::assertFalse($result['valid']);
        self::assertSame('missing_challenge', $result['reason']);
        self::assertArrayNotHasKey(self::CHALLENGE_KEY, $_SESSION, '缺 state 的挑战必须被清除');
    }

    /**
     * elapsed == TTL(300s) 边界必须判定为仍有效（`>` 而非 `>=`）：
     * 边界取反会让恰好在 TTL 秒完成的回调被误拒。
     */
    public function testStateValidationAcceptsExactTtlBoundary(): void
    {
        $state = 'boundary-state';
        $result = null;
        for ($i = 0; $i < 40; $i++) {
            $_SESSION[self::CHALLENGE_KEY] = ['state' => $state, 'issued_at' => time() - 300, 'require_user_info' => false];
            $result = Auth::consumeWechatOauthState($state);
            if ($result['valid']) {
                break;
            }
            // 秒针跨界时重发挑战，保证本轮 elapsed 恰好 300
        }

        self::assertNotNull($result);
        self::assertTrue($result['valid'], 'elapsed==300 仍在 TTL 内，必须有效');
    }

    /**
     * 数字型 challenge['state'] 须经 (string) 归一后再 hash_equals：
     * 去掉强转后 int 进入 hash_equals 在 strict_types 下 TypeError。
     */
    public function testStateValidationCastsNumericChallengeBeforeCompare(): void
    {
        $_SESSION[self::CHALLENGE_KEY] = ['state' => 123456, 'issued_at' => time(), 'require_user_info' => false];

        $result = Auth::consumeWechatOauthState('123456');

        self::assertTrue($result['valid'], '数字 state 须按字符串参与比较');
    }

    /** FOR UPDATE 锁行必须按 openid 绑定参数（参数数组清空会让 ? 裸奔/错绑） */
    public function testSaveUserInfoBindsOpenidParamForRowLock(): void
    {
        $db = new RecordingFakeDatabase(['id' => 42, 'username' => 'u']);
        $this->resetAuthStatic('db', $db);

        self::assertTrue($this->invokeSaveUserInfo('openid_param', []));
        self::assertStringContainsString('FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame(['openid_param'], $db->queries[0]['params'], '锁行查询必须以 openid 为主体参数');
    }

    /**
     * 已注销账户复活拦截：审计前缀 + rollback + 清会话缺一不可。
     * 日志拼接漂移（前缀丢失/顺序对调）会破坏按 '[Auth] 已注销账户' 的 SIEM 检索。
     */
    public function testDeletedAccountRevivalIsBlockedLoggedAndRolledBack(): void
    {
        Logger::reset();
        $dir = APP_ROOT . '/tmp/auth_log_' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        Logger::setLogDir($dir);
        try {
            $db = new RecordingFakeDatabase(['id' => 9, 'username' => '已注销']);
            $this->resetAuthStatic('db', $db);
            $_SESSION['OPENID'] = 'openid_deleted';
            $_SESSION['USER_ID'] = 9;

            self::assertFalse($this->invokeSaveUserInfo('openid_deleted', ['nickname' => 'x']));
            self::assertContains('rollback', $db->calls, '拦截必须 rollback 已开启的事务');
            self::assertArrayNotHasKey('OPENID', $_SESSION, '拦截后必须清空身份会话');
            self::assertArrayNotHasKey('USER_ID', $_SESSION);

            $log = (string) file_get_contents($dir . '/default.log');
            self::assertStringContainsString(
                '[Auth] 已注销账户尝试重新登录，已拦截 - openid: ' . LogSanitizer::mask('openid_deleted', 'openid'),
                $log,
                '审计行必须保持 [Auth] 前缀在脱敏 openid 之前'
            );
        } finally {
            Logger::reset();
            foreach (glob($dir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /** extractUserFields 必须同时产出 username 与 avatar_url（数组裁剪会丢其一） */
    public function testExtractUserFieldsKeepsNicknameAndAvatarTogether(): void
    {
        $db = new RecordingFakeDatabase(null);
        $db->nextInsertId = 1;
        $this->resetAuthStatic('db', $db);

        self::assertTrue($this->invokeSaveUserInfo('oid_avatar', [
            'nickname' => 'N',
            'headimgurl' => 'https://cdn.example.com/a.png',
        ]));
        self::assertSame('N', $db->inserts[0]['data']['username'] ?? null);
        self::assertSame('https://cdn.example.com/a.png', $db->inserts[0]['data']['avatar_url'] ?? null, 'avatar_url 不得被裁掉');
    }

    /** nickname 非字符串标量须经 (string) 归一（int 直存破坏 username 字符串契约） */
    public function testSaveUserInfoCastsNonStringNickname(): void
    {
        $db = new RecordingFakeDatabase(['id' => 5, 'username' => 'u']);
        $this->resetAuthStatic('db', $db);

        self::assertTrue($this->invokeSaveUserInfo('oid_nick', ['nickname' => 42]));
        self::assertSame('42', $db->updates[0]['data']['username'] ?? null);
    }

    /** getAdminRoleForOpenId 须先 trim 再查库（unwrap trim 会让带空格 openid 错绑） */
    public function testAdminRoleLookupTrimsOpenidBeforeQuery(): void
    {
        $db = new RecordingFakeDatabase(['username' => 'u', 'admin_role' => 'admin']);
        $this->resetAuthStatic('db', $db);

        self::assertSame('admin', Auth::getAdminRoleForOpenId("  oid_admin  "));
        self::assertSame('oid_admin', $db->queries[0]['params'][0] ?? null, '查询参数必须是 trim 后的 openid');
    }

    // ── 3b. ensureDebugSession / 草稿作用域 ──

    /**
     * ensureDebugSession 生产环境必须 fail-closed：
     * `return false`→`return true` 会直接绕过 Config::isProduction() 安全拦截。
     */
    public function testDebugSessionInjectionRefusedInProduction(): void
    {
        $this->configureAuthEnv([
            'ENV' => 'production',
            'DEBUG_MODE' => true,
            'DEBUG_AUTO_LOGIN' => true,
            'TEST_OPENID' => 'oid_prod_probe',
        ]);

        self::assertFalse($this->invokeEnsureDebugSession(), '生产环境 DEBUG 自动登录必须被拒');
        self::assertArrayNotHasKey('OPENID', $_SESSION);
    }

    /**
     * DEBUG_MODE/DEBUG_AUTO_LOGIN 未开启时的首道 fail-closed 守卫：
     * `return false`→`return true` 会在非生产环境绕过配置门，把测试身份塞进真实会话。
     */
    public function testDebugSessionInjectionRefusedWhenDebugNotEnabled(): void
    {
        $this->configureAuthEnv([
            'ENV' => 'testing',
            'DEBUG_MODE' => false,
            'DEBUG_AUTO_LOGIN' => false,
            'TEST_OPENID' => 'oid_must_not_inject',
            'TEST_USER_ID' => 999,
        ]);

        self::assertFalse($this->invokeEnsureDebugSession(), 'DEBUG 未开启时必须 fail-closed');
        self::assertArrayNotHasKey('OPENID', $_SESSION);
    }

    /** 非生产 DEBUG 注入必须使用配置的 TEST_OPENID/TEST_USER_ID（coalesce 回退顺序不可交换） */
    public function testDebugSessionInjectsConfiguredTestIdentity(): void
    {
        $this->configureAuthEnv([
            'ENV' => 'testing',
            'DEBUG_MODE' => true,
            'DEBUG_AUTO_LOGIN' => true,
            'TEST_OPENID' => 'oid_debug_probe',
            'TEST_USER_ID' => 4242,
        ]);

        self::assertTrue($this->invokeEnsureDebugSession());
        self::assertSame('oid_debug_probe', $_SESSION['OPENID'] ?? null);
        self::assertSame(4242, $_SESSION['USER_ID'] ?? null);
    }

    /** getCurrentOpenId 空会话时须先尝试 DEBUG 注入（去掉注入后永远 null） */
    public function testGetCurrentOpenIdFallsBackToDebugSessionInjection(): void
    {
        $this->configureAuthEnv([
            'ENV' => 'testing',
            'DEBUG_MODE' => true,
            'DEBUG_AUTO_LOGIN' => true,
            'TEST_OPENID' => 'oid_debug_inject',
            'TEST_USER_ID' => 7,
        ]);
        $this->resetAuthStatic('db', new RecordingFakeDatabase(['username' => 'active']));

        self::assertSame('oid_debug_inject', Auth::getCurrentOpenId());
    }

    /** currentIdentity 空会话同样须走 DEBUG 注入（去掉后 has_identity 恒 false） */
    public function testCurrentIdentityFallsBackToDebugSessionInjection(): void
    {
        $this->configureAuthEnv([
            'ENV' => 'testing',
            'DEBUG_MODE' => true,
            'DEBUG_AUTO_LOGIN' => true,
            'TEST_OPENID' => 'oid_debug_inject',
            'TEST_USER_ID' => 7,
        ]);
        $this->resetAuthStatic('db', new RecordingFakeDatabase(['username' => 'active']));

        $identity = Auth::currentIdentity();
        self::assertSame('oid_debug_inject', $identity['openid']);
        self::assertTrue($identity['has_identity']);
    }

    /**
     * 草稿作用域必须绑定身份主体且对同主体稳定复用：
     * 主体前缀/coalesce/相等性/随机字节数任何漂移都会破坏 token 轮换或稳定性。
     */
    public function testDraftScopeBindsOpenidSubjectAndIsStableAcrossCalls(): void
    {
        $_SESSION['OPENID'] = 'oid_scope';
        $this->resetAuthStatic('db', new RecordingFakeDatabase(['username' => 'active']));

        $first = Auth::currentDraftScope();
        $second = Auth::currentDraftScope();

        self::assertSame($first, $second, '同主体作用域必须稳定复用而非每次重签');
        self::assertSame(64, strlen($first), '作用域须为 32 字节随机 hex');
        self::assertSame('openid:oid_scope', $_SESSION['_draft_scope_subject'] ?? null, 'openid: 主体前缀不可丢');
    }

    /** 身份切换必须轮换草稿作用域（`||`→`&&` 会让旧 scope 跨主体泄漏） */
    public function testDraftScopeRotatesWhenSubjectChanges(): void
    {
        $_SESSION['OPENID'] = 'oid_one';
        $this->resetAuthStatic('db', new RecordingFakeDatabase(['username' => 'active']));
        $first = Auth::currentDraftScope();

        $_SESSION['OPENID'] = 'oid_two';
        $second = Auth::currentDraftScope();

        self::assertNotSame($first, $second, 'openid 变化必须重新签发作用域');
        self::assertSame('openid:oid_two', $_SESSION['_draft_scope_subject'] ?? null);
    }

    /** 无 openid 时主体必须回退 phone:（三元分支漂移会把 phone 身份写成 anonymous/openid） */
    public function testDraftScopeBindsPhoneSubjectWhenNoOpenid(): void
    {
        unset($_SESSION['OPENID']);
        $_SESSION['user_phone'] = '13800138000';

        Auth::currentDraftScope();

        self::assertSame('phone:13800138000', $_SESSION['_draft_scope_subject'] ?? null);
    }

    /** 无任何身份时主体必须是 anonymous */
    public function testDraftScopeAnonymousSubjectWithoutIdentity(): void
    {
        $this->configureAuthEnv(['DEBUG_MODE' => false, 'DEBUG_AUTO_LOGIN' => false]);

        Auth::currentDraftScope();

        self::assertSame('anonymous', $_SESSION['_draft_scope_subject'] ?? null);
    }

    /**
     * isActiveSessionOpenId 数据库故障须 fail-closed 且保留审计前缀顺序：
     * '[Auth] isActiveSessionOpenId 失败 - openid: <mask>, error: <msg>'
     */
    public function testActiveSessionCheckLogsFailureAndFailsClosed(): void
    {
        Logger::reset();
        $dir = APP_ROOT . '/tmp/auth_log_' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        Logger::setLogDir($dir);
        try {
            $db = new RecordingFakeDatabase(static function (): array {
                throw new RuntimeException('db down');
            });
            $this->resetAuthStatic('db', $db);
            $_SESSION['OPENID'] = 'oid_boom';

            self::assertNull(Auth::getCurrentOpenId());

            $log = (string) file_get_contents($dir . '/default.log');
            self::assertStringContainsString(
                '[Auth] isActiveSessionOpenId 失败 - openid: ' . LogSanitizer::mask('oid_boom', 'openid') . ', error: db down',
                $log,
                '审计行前缀必须在脱敏 openid 之前且保留 error 段'
            );
        } finally {
            Logger::reset();
            foreach (glob($dir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    // ── 3c. CALLBACK_URL 解析 ──

    /** 配置的 CALLBACK_URL 必须优先于默认拼接（coalesce 交换 / === 翻转会回落默认） */
    public function testConfiguredCallbackUrlIsUsedForRedirect(): void
    {
        $this->configureAuthEnv(['CALLBACK_URL' => 'https://cb.example.com/login/cb']);

        $url = Auth::beginWechatOAuth(false, '/app/orders');
        self::assertStringContainsString(
            'redirect_uri=' . rawurlencode('https://cb.example.com/login/cb'),
            $url,
            '配置的 CALLBACK_URL 必须作为 redirect_uri'
        );
    }

    /** CALLBACK_URL 须 trim 后再 filter_var 校验（unwrap trim 让合法配置失效） */
    public function testConfiguredCallbackUrlIsTrimmedBeforeValidation(): void
    {
        $this->configureAuthEnv(['CALLBACK_URL' => '  https://cb.example.com/login/cb  ']);

        $url = Auth::beginWechatOAuth(false, '/app/orders');
        self::assertStringContainsString(
            'redirect_uri=' . rawurlencode('https://cb.example.com/login/cb'),
            $url,
            '带首尾空白的合法 CALLBACK_URL 须 trim 后使用'
        );
    }

    /** 非法 CALLBACK_URL 必须回落应用默认回调（`&&`→`||` 会把非法 URL 直接放行） */
    public function testInvalidConfiguredCallbackUrlFallsBackToAppUrl(): void
    {
        $this->configureAuthEnv(['CALLBACK_URL' => 'not-a-url']);

        $url = Auth::beginWechatOAuth(false, '/app/orders');
        self::assertStringContainsString(
            'redirect_uri=' . rawurlencode('https://www.weixunchong.com/app/login/callback'),
            $url,
            '非法 CALLBACK_URL 必须回落默认回调地址'
        );
    }

    private function configureAuthEnv(array $overrides): void
    {
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, array_merge([
            'CALLBACK_URL' => '',
            'WECHAT_APP_ID' => 'wx_test',
            'WECHAT_APP_SECRET' => 'secret',
            'SITE_URL' => 'https://www.weixunchong.com',
        ], $overrides)));
        Config::reload();
        $this->resetAuthStatic('config', null);
    }

    private function invokeEnsureDebugSession(): bool
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'ensureDebugSession'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return (bool) $method->invoke(null);
    }

    private function invokeSaveUserInfo(string $openid, array $userInfo): bool
    {
        $method = wxc_test_accessible(new ReflectionMethod(Auth::class, 'saveUserInfo'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return (bool) $method->invoke(null, $openid, $userInfo);
    }

    private function resetAuthStatic(string $name, $value): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(Auth::class, $name));
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, $value);
    }
}

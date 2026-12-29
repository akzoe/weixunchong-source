<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/subprocess.php';

/**
 * UploadToken 签名令牌安全负向契约。
 *
 * 覆盖盲区：H5 匿名上传授权靠 UploadToken 的 HMAC 签名令牌（绑定 session_id + 会话内哈希 + 过期）。
 * 既有 UploadH5RateLimitContractTest 只测了「往返 + 尾部加字符」两条；本测试补齐安全关键负向用例：
 * 分段篡改（nonce/expires/签名）、过期拒绝、会话态丢失后失效（会话绑定）、畸形输入。
 * 用「verify 里过期分支先于签名校验」+「会话哈希校验」绕开伪造签名的难点，纯逻辑不触库。
 */
final class UploadTokenSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/core/modules/UploadAuthorization/UploadToken.php';
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_id('uploadtokensec' . bin2hex(random_bytes(4)));
            session_start();
        }
        $_SESSION = [];
    }

    public function testRoundTripValidTokenVerifies(): void
    {
        $token = UploadToken::issueH5Token();
        self::assertTrue(UploadToken::verifyH5Token($token), '刚签发的令牌须校验通过');
    }

    public function testIssueReusesSameTokenWhileValid(): void
    {
        $a = UploadToken::issueH5Token();
        $b = UploadToken::issueH5Token();
        self::assertSame($a, $b, '有效期内重复签发须复用同一令牌，避免会话内令牌抖动');
        self::assertTrue(UploadToken::verifyH5Token($b));
    }

    public function testRejectsTamperedSegments(): void
    {
        $token = UploadToken::issueH5Token();
        [$nonce, $expires, $signature] = explode('.', $token);

        self::assertFalse(UploadToken::verifyH5Token($token . 'x'), '尾部追加字符须拒');
        self::assertFalse(UploadToken::verifyH5Token(($nonce . 'x') . '.' . $expires . '.' . $signature), 'nonce 篡改须拒');
        self::assertFalse(UploadToken::verifyH5Token($nonce . '.' . $expires . '.' . strrev($signature) . 'a'), '签名篡改须拒');
    }

    public function testRejectsWhenSessionStateLost(): void
    {
        $token = UploadToken::issueH5Token();
        self::assertTrue(UploadToken::verifyH5Token($token));

        $_SESSION = []; // 模拟换会话 / 会话失效：会话内哈希与过期戳丢失
        self::assertFalse(UploadToken::verifyH5Token($token), '会话态丢失后令牌须失效（会话绑定，防跨会话重放）');
    }

    public function testRejectsPastExpiry(): void
    {
        // verify 中「过期时间戳 < now」分支先于签名校验，故过期令牌无需伪造签名即被拒
        self::assertFalse(UploadToken::verifyH5Token('somenonce.100.deadbeefsig'), '过期时间戳的令牌须拒');
    }

    /**
     * @dataProvider malformedProvider
     */
    public function testRejectsMalformedTokens(string $bad): void
    {
        self::assertFalse(UploadToken::verifyH5Token($bad), '畸形令牌须拒: ' . $bad);
    }

    /** @return array<string,array{0:string}> */
    public static function malformedProvider(): array
    {
        return [
            'empty'            => [''],
            'one segment'      => ['abconly'],
            'two segments'     => ['nonce.3600'],
            'four segments'    => ['nonce.3600.sig.extra'],
            'empty nonce'      => ['.3600.sig'],
            'non-digit expiry' => ['nonce.notdigit.sig'],
            'empty signature'  => ['nonce.3600.'],
            'all dots'         => ['..'],
        ];
    }

    // ── 变异测试补缺（2026-09-22 ledger core_modules_UploadAuthorization_UploadToken）──

    /**
     * 18 字节随机数 base64url 后恰为 24 字符——nonce 熵长度是契约，
     * 16/19 字节等长度漂移会静默削弱令牌不可预测性。
     */
    public function testIssuedTokenNonceCarriesFullEntropy(): void
    {
        $token = UploadToken::issueH5Token();
        $nonce = explode('.', $token)[0];
        self::assertSame(24, strlen($nonce), 'nonce 段须为 18 字节随机数的 base64url（24 字符）');
    }

    /**
     * 会话里残留的非法类型 token（如历史版本写入的 int）不得参与复用判定：
     * 复用前必须经 verifyH5Token(string) 严格校验，非字符串值应走重签而非 TypeError。
     */
    public function testIssueRejectsNonStringPrestagedToken(): void
    {
        $_SESSION['h5_upload_token_plain'] = 123; // 脏会话值（非字符串）
        $_SESSION['h5_upload_token_expires'] = time() + 3600;

        $token = UploadToken::issueH5Token();
        self::assertIsString($token);
        self::assertTrue(UploadToken::verifyH5Token($token), '脏会话值应被忽略并重签出可用令牌');
    }

    /**
     * 复用窗口边界：剩余有效期恰好 60s 时不得复用（> now+60 才复用）。
     * `>`/`>=`/`now+59`/`now-60`/`&&`/`||` 边界漂移都在此附近。
     */
    public function testIssueRenewsTokenWhenExactly60SecondsRemain(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $expires = time() + 60;
            $staged = $this->stageSessionToken($expires);
            $issued = UploadToken::issueH5Token();
            if (time() === $expires - 60) {
                self::assertNotSame($staged, $issued, '剩余恰好 60s 的令牌不得复用，必须重签');
                return;
            }
            // 跨秒边界则重放下一轮
            $_SESSION = [];
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    public function testIssueReusesTokenWhenMoreThan60SecondsRemain(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $expires = time() + 61;
            $staged = $this->stageSessionToken($expires);
            $issued = UploadToken::issueH5Token();
            if (time() === $expires - 61) {
                self::assertSame($staged, $issued, '剩余 61s 的有效令牌必须复用');
                return;
            }
            $_SESSION = [];
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    /**
     * 剩余有效期明显不足（10s）时不得复用——`> $now + 60` 若被改成
     * `> $now - 60` 或 `||`，过短寿命的令牌会被错误回收复用。
     */
    public function testIssueRenewsTokenWhenOnly10SecondsRemain(): void
    {
        $staged = $this->stageSessionToken(time() + 10);
        $issued = UploadToken::issueH5Token();
        self::assertNotSame($staged, $issued, '剩余 10s 的令牌必须重签');
        self::assertTrue(UploadToken::verifyH5Token($issued));
    }

    /**
     * 三段结构与 expires 会话一致性：verify 的 `expiresAt !== (int) SESSION_EXPIRES`
     * 必须先于签名比较生效。脏会话 expires（字符串杂糅）须靠 cast 归一化后才放行。
     */
    public function testVerifyCoercesStringSessionExpiryBeforeComparison(): void
    {
        $expires = time() + 600;
        $token = $this->stageSessionToken($expires);
        $_SESSION['h5_upload_token_expires'] = $expires . 'junk'; // 脏类型

        self::assertTrue(UploadToken::verifyH5Token($token), '会话 expires 字符串应被 (int) 归一化后比对');
    }

    /**
     * `expiresAt < time()` 是开区间：恰好等于当前秒的令牌仍视为有效。
     * 改成 `<=` 会让整秒签发的令牌在最后一秒全部误拒。
     */
    public function testVerifyAcceptsTokenExpiringExactlyNow(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $expires = time();
            $token = $this->stageSessionToken($expires);
            $result = UploadToken::verifyH5Token($token);
            if (time() === $expires) {
                self::assertTrue($result, 'expires == now 的令牌须放行（严格小于才拒绝）');
                return;
            }
            $_SESSION = [];
        }
        self::fail('8 次尝试都未能在同一秒内完成断言');
    }

    /**
     * 过期令牌即便会话态齐全也必须拒绝（`expiresAt < time()` 不能被改成
     * `&& expiresAt !== SESSION_EXPIRES`——否则匹配会话态的过期令牌会漏过）。
     */
    public function testVerifyRejectsExpiredTokenEvenWithMatchingSessionState(): void
    {
        $token = $this->stageSessionToken(time() - 5);
        self::assertFalse(UploadToken::verifyH5Token($token), '过期令牌与会话态匹配也必须拒绝');
    }

    /**
     * 会话内 token 哈希不匹配时必须拒绝：`expectedHash === '' || !hash_equals(...)`
     * 若被改成 `&&` 会漏过「哈希不匹配」分支。
     */
    public function testVerifyRejectsTokenBoundToDifferentSessionHash(): void
    {
        $expires = time() + 600;
        $token = $this->stageSessionToken($expires);
        $_SESSION['h5_upload_token_hash'] = 'deadbeef-not-the-real-hash';

        self::assertFalse(UploadToken::verifyH5Token($token), '会话哈希不匹配必须拒绝');
    }

    /**
     * 会话哈希必须经 (string) cast 再进 hash_equals——非字符串脏值
     * 在 strict_types 下应走拒绝分支，而非抛 TypeError 穿透。
     */
    public function testVerifyRejectsNonStringSessionHash(): void
    {
        $expires = time() + 600;
        $token = $this->stageSessionToken($expires);
        $_SESSION['h5_upload_token_hash'] = 123;

        self::assertFalse(UploadToken::verifyH5Token($token));
    }

    /**
     * verify 的三段校验是顺序短路：空 nonce 必须直接拒绝，而不是
     * `(nonce==='' && !ctype_digit(expires)) || signature===''` 组合放宽。
     */
    public function testVerifyRejectsEmptyNonceEvenWithValidSignature(): void
    {
        $expires = time() + 600;
        // 手工构造空 nonce 但签名/会话态全部合法的令牌
        $secret = $this->tokenSecret();
        $sig = hash_hmac('sha256', '.' . $expires . '|' . session_id(), $secret);
        $token = '.' . $expires . '.' . $sig;
        $_SESSION['h5_upload_token_expires'] = $expires;
        $_SESSION['h5_upload_token_hash'] = hash('sha256', $token);

        self::assertFalse(UploadToken::verifyH5Token($token), '空 nonce 必须无条件拒绝');
    }

    /**
     * TTL 下限 300s 是契约：配置值低于下限也必须钳到 300，
     * `max(300, ...)` 边界 ±1 漂移都会缩短令牌有效期下限。
     */
    public function testTokenTtlClampsToConfiguredFloor(): void
    {
        $prop = wxc_test_accessible(new ReflectionProperty(ConfigLoader::class, 'cache'));
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        $originalCache = $prop->getValue();
        try {
            $prop->setValue(null, ['timeouts' => ['upload.token_ttl' => 200]]);

            $ttl = wxc_test_accessible(new ReflectionMethod(UploadToken::class, 'ttl'));
            if (PHP_VERSION_ID < 80100) {
                $ttl->setAccessible(true);
            }
            self::assertSame(300, $ttl->invoke(null), 'ttl 低于 300 配置值时须钳到 300s 下限');
        } finally {
            $prop->setValue(null, $originalCache);
        }
    }

    /**
     * secret() 的密钥优先级：UPLOAD_TOKEN_SECRET 优先于 DASHBOARD_TICKET_SECRET /
     * WECHAT_APP_SECRET，非空即返回（不得落回 sha256 会话哈希兜底）。
     */
    public function testTokenSecretPrefersUploadTokenSecret(): void
    {
        $previous = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($previous, [
            'UPLOAD_TOKEN_SECRET' => 'upload-secret-a',
            'DASHBOARD_TICKET_SECRET' => 'ticket-secret-b',
            'WECHAT_APP_SECRET' => 'wechat-secret-c',
        ]));
        try {
            $m = wxc_test_accessible(new ReflectionMethod(UploadToken::class, 'secret'));
            if (PHP_VERSION_ID < 80100) {
                $m->setAccessible(true);
            }
            self::assertSame('upload-secret-a', $m->invoke(null), 'UPLOAD_TOKEN_SECRET 须优先生效');
        } finally {
            EnvConfig::setForTesting($previous);
        }
    }

    /**
     * issueH5Token() 在无活动 session 时必须自行 session_start()——
     * 否则签名/会话键全部落空。子进程观察 session_status 迁移。
     */
    public function testIssueStartsSessionWhenNoneActive(): void
    {
        $code = <<<'PHP'
<?php
require APP_ROOT_PLACEHOLDER . '/tests/bootstrap.php';
require_once APP_ROOT . '/core/modules/UploadAuthorization/UploadToken.php';
echo 'before=' . session_status() . ';';
$token = UploadToken::issueH5Token();
echo 'after=' . session_status() . ';parts=' . count(explode('.', $token));
PHP;
        $code = str_replace('APP_ROOT_PLACEHOLDER', var_export(APP_ROOT, true), $code);
        $result = wxc_test_run_php($code);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('before=1;', $result['stdout']);
        self::assertStringContainsString('after=2;', $result['stdout'], 'issueH5Token 必须启动 session');
        self::assertStringContainsString('parts=3', $result['stdout']);
    }

    /**
     * verifyH5Token() 同样必须先 ensureSession：跨进程复用时若 session 尚未启动，
     * $_SESSION 为空会导致合法令牌被误拒。两阶段子进程：A 签发+写盘，B 冷启动校验。
     */
    public function testVerifyStartsSessionWhenNoneActive(): void
    {
        $sid = 'wxcut' . bin2hex(random_bytes(6));
        $savePath = var_export(sys_get_temp_dir(), true);
        $root = var_export(APP_ROOT, true);

        // 阶段 A：启动 session、签发令牌、落盘关闭
        $issueCode = <<<PHP
<?php
require {$root} . '/tests/bootstrap.php';
require_once {$root} . '/core/modules/UploadAuthorization/UploadToken.php';
session_save_path({$savePath});
session_id('{$sid}');
session_start();
echo UploadToken::issueH5Token();
session_write_close();
PHP;
        $issue = wxc_test_run_php($issueCode);
        self::assertSame(0, $issue['code'], $issue['stderr']);
        $token = trim($issue['stdout']);
        self::assertNotSame('', $token, '签发子进程应输出令牌');

        // 阶段 B：同 session_id 但不手动 session_start —— verify 内部必须自己拉起
        $verifyCode = <<<PHP
<?php
require {$root} . '/tests/bootstrap.php';
require_once {$root} . '/core/modules/UploadAuthorization/UploadToken.php';
session_save_path({$savePath});
session_id('{$sid}');
echo 'status=' . session_status() . ';';
echo 'result=' . (UploadToken::verifyH5Token('{$token}') ? 'OK' : 'FAIL');
PHP;
        $verify = wxc_test_run_php($verifyCode);
        self::assertSame(0, $verify['code'], $verify['stderr']);
        self::assertStringContainsString('status=1', $verify['stdout'], '阶段 B 初始不应有活动 session');
        self::assertStringContainsString('result=OK', $verify['stdout'], 'verify 须自行启动 session 并放行合法令牌');
    }

    /**
     * ttl() 的 (int) cast 是脏配置归一化：非数值配置值须钳到 300s 下限，
     * 去掉 cast 后 min/max 的混合类型比较会让垃圾配置直通为 7200s。
     */
    public function testTokenTtlCastsNonNumericConfigToFloor(): void
    {
        $prop = wxc_test_accessible(new ReflectionProperty(ConfigLoader::class, 'cache'));
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        $originalCache = $prop->getValue();
        try {
            $prop->setValue(null, ['timeouts' => ['upload.token_ttl' => 'junk-not-a-number']]);

            $ttl = wxc_test_accessible(new ReflectionMethod(UploadToken::class, 'ttl'));
            if (PHP_VERSION_ID < 80100) {
                $ttl->setAccessible(true);
            }
            self::assertSame(300, $ttl->invoke(null), '非数值 ttl 配置须归一化后钳到 300s 下限');
        } finally {
            $prop->setValue(null, $originalCache);
        }
    }

    /**
     * secret() 的 (string) cast 是类型契约：env 配置注入非字符串值（如 int）
     * 时必须归一化为字符串，否则 strict_types 下 hash_hmac(..., int) 抛 TypeError。
     */
    public function testTokenSecretCastsNonStringEnvValue(): void
    {
        $previous = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($previous, [
            'UPLOAD_TOKEN_SECRET' => 12345,
            'DASHBOARD_TICKET_SECRET' => '',
            'WECHAT_APP_SECRET' => '',
        ]));
        try {
            $m = wxc_test_accessible(new ReflectionMethod(UploadToken::class, 'secret'));
            if (PHP_VERSION_ID < 80100) {
                $m->setAccessible(true);
            }
            self::assertSame('12345', $m->invoke(null), '非字符串 secret 配置须 cast 为字符串');
        } finally {
            EnvConfig::setForTesting($previous);
        }
    }

    /**
     * 构造一个在当前会话内完全合法的令牌并写入三件套会话键。
     */
    private function stageSessionToken(int $expires): string
    {
        $nonce = 'stagednonce' . bin2hex(random_bytes(4));
        $sig = hash_hmac('sha256', $nonce . '.' . $expires . '|' . session_id(), $this->tokenSecret());
        $token = $nonce . '.' . $expires . '.' . $sig;
        $_SESSION['h5_upload_token_plain'] = $token;
        $_SESSION['h5_upload_token_expires'] = $expires;
        $_SESSION['h5_upload_token_hash'] = hash('sha256', $token);
        return $token;
    }

    private function tokenSecret(): string
    {
        $m = wxc_test_accessible(new ReflectionMethod(UploadToken::class, 'secret'));
        if (PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }
        return (string) $m->invoke(null);
    }
}

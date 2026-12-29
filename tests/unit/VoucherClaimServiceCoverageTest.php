<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';

/**
 * VoucherClaimService 刻画性覆盖测试。
 *
 * 补齐 VoucherClaimServiceTest 之外的 claim 全分支：
 * issueClaimToken / verifyClaimToken / 归属判定先于状态门 /
 * not_pending / token_mismatch / bind 并发冲突重读 /
 * submission attach 失败降级 / 事务异常 → db_error。
 *
 * Database 走单例注入 RecordingFakeDatabase（repo 内部 getInstance）。
 */
final class VoucherClaimServiceCoverageTest extends TestCase
{
    private const CODE   = 'XCCLAIMCOV01';
    private const TOKEN  = 'tok-claim-cov';
    private const OPENID = 'o_claim_cov_1';

    /** @var mixed */
    private $previousDb;
    /** @var mixed */
    private $previousEnv;
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = wxc_test_accessible(
            (new ReflectionClass(Database::class))->getProperty('instance')
        )->getValue();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(['ENV' => 'testing', 'SITE_URL' => 'https://www.weixunchong.com']);
        $this->tmpDir = sys_get_temp_dir() . '/wxc_vclaim_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        Logger::setLogDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDb);
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    private function inject(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $fake);
    }

    private function voucherLog(): string
    {
        $file = $this->tmpDir . '/voucher.log';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** 待领取 voucher 行（claim payload 最小集）。 */
    private function pendingVoucherRow(array $overrides = []): array
    {
        return array_merge([
            'voucher_code' => self::CODE,
            'user_openid' => null,
            'out_trade_no' => 'ORD-CLAIM-COV',
            'claim_token_hash' => hash('sha256', self::TOKEN),
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() + 3600),
        ], $overrides);
    }

    /** wx_voucher payload 路由 + wx_users 活跃账户的 fake。 */
    private function fakeWithVoucher(?array $voucherRow, ?callable $ownerReader = null): VoucherClaimQueueFakeDb
    {
        return new VoucherClaimQueueFakeDb(static function (string $sql) use ($voucherRow, $ownerReader) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'SELECT user_openid FROM wx_voucher') !== false) {
                return $ownerReader !== null ? $ownerReader() : null;
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return $voucherRow;
            }
            return null;
        });
    }

    // ------------------------------------------------------------------
    // issueClaimToken
    // ------------------------------------------------------------------

    public function testIssueClaimTokenEmptyCodeShortCircuits(): void
    {
        $fake = new VoucherClaimQueueFakeDb(null);
        $this->inject($fake);

        self::assertSame('', VoucherClaimService::issueClaimToken(''));
        self::assertSame([], $fake->updates);
    }

    public function testIssueClaimTokenStoresSha256HashAndReturnsPlaintext(): void
    {
        $fake = new VoucherClaimQueueFakeDb(null);
        $fake->updateResults = [1];
        $this->inject($fake);

        $token = VoucherClaimService::issueClaimToken(self::CODE);

        self::assertSame(32, strlen($token));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]+$/', $token, 'token 必须 base64url');
        self::assertCount(1, $fake->updates);
        self::assertSame('wx_voucher', $fake->updates[0]['table']);
        self::assertSame(hash('sha256', $token), $fake->updates[0]['data']['claim_token_hash'],
            '库里只存 sha256 hash，明文只回给调用方');
        self::assertSame(
            'voucher_code = ? AND (claim_token_hash IS NULL OR claim_token_hash = ?)',
            $fake->updates[0]['where']
        );
        self::assertSame([self::CODE, ''], $fake->updates[0]['params']);
    }

    public function testIssueClaimTokenReturnsEmptyWhenNotAffected(): void
    {
        $fake = new VoucherClaimQueueFakeDb(null);
        $fake->updateResults = [0]; // voucher 不存在 / 已有 token
        $this->inject($fake);

        self::assertSame('', VoucherClaimService::issueClaimToken(self::CODE));
    }

    // ------------------------------------------------------------------
    // verifyClaimToken
    // ------------------------------------------------------------------

    public function testVerifyClaimTokenReturnsFalseWhenNoStoredHash(): void
    {
        foreach ([null, ['claim_token_hash' => ''], ['claim_token_hash' => null]] as $row) {
            $fake = new RecordingFakeDatabase($row);
            $this->inject($fake);
            self::assertFalse(
                VoucherClaimService::verifyClaimToken(self::CODE, self::TOKEN),
                'stored=' . json_encode($row)
            );
        }
    }

    public function testVerifyClaimTokenTimingSafeCompare(): void
    {
        $fake = new RecordingFakeDatabase(['claim_token_hash' => hash('sha256', self::TOKEN)]);
        $this->inject($fake);

        self::assertTrue(VoucherClaimService::verifyClaimToken(self::CODE, self::TOKEN));
        self::assertFalse(VoucherClaimService::verifyClaimToken(self::CODE, 'tok-other'));
        // 查询必须只按 voucher_code 取 hash，比较在 PHP 侧
        self::assertStringContainsString('SELECT claim_token_hash FROM wx_voucher', $fake->queries[0]['sql']);
        self::assertSame([self::CODE], $fake->queries[0]['params']);
    }

    // ------------------------------------------------------------------
    // claim —— 前置分支
    // ------------------------------------------------------------------

    /** @dataProvider invalidClaimParamsProvider */
    public function testClaimInvalidParams(string $code, string $token, string $openid): void
    {
        $fake = new VoucherClaimQueueFakeDb(null);
        $this->inject($fake);

        $result = VoucherClaimService::claim($code, $token, $openid);

        self::assertSame(VoucherClaimService::REASON_INVALID_PARAMS, $result['reason']);
        self::assertFalse($result['success']);
        self::assertSame([], $fake->queries, '参数校验必须先于 DB');
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function invalidClaimParamsProvider(): array
    {
        return [
            'empty code'   => ['', self::TOKEN, self::OPENID],
            'empty token'  => [self::CODE, '', self::OPENID],
            'empty openid' => [self::CODE, self::TOKEN, ''],
        ];
    }

    public function testClaimVoucherNotFound(): void
    {
        $fake = $this->fakeWithVoucher(null);
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertSame(VoucherClaimService::REASON_VOUCHER_NOT_FOUND, $result['reason']);
        self::assertSame('', $result['order_number']);
        self::assertStringContainsString('claim_token_hash, status, expire_time', $fake->queries[0]['sql']);
    }

    public function testClaimAlreadyOwnedBySameOpenidIsIdempotent(): void
    {
        // 归属判定先于状态门：status=used 也应幂等成功而非 not_pending
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow([
            'user_openid' => self::OPENID,
            'status' => 'used',
        ]));
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertTrue($result['success']);
        self::assertSame(VoucherClaimService::REASON_ALREADY_OWNED, $result['reason']);
        self::assertSame('ORD-CLAIM-COV', $result['order_number']);
        self::assertContains('update:wx_submitted_info', $fake->calls, '同人重试必须补写仍为空的订单属主');
    }

    public function testClaimOwnedByOtherConflictLogged(): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow(['user_openid' => 'o_someone_else']));
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertSame(VoucherClaimService::REASON_OWNED_BY_OTHER, $result['reason']);
        self::assertStringContainsString('owned by other', $this->voucherLog());
        self::assertStringNotContainsString(self::OPENID, $this->voucherLog(), '日志不得泄露明文 openid');
    }

    /** @dataProvider notPendingRowProvider */
    public function testClaimRejectsNonPendingVoucher(array $rowOverrides): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow($rowOverrides));
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertSame(VoucherClaimService::REASON_NOT_PENDING, $result['reason']);
        self::assertSame([], $fake->updates);
    }

    /** @return array<string,array{0:array}> */
    public static function notPendingRowProvider(): array
    {
        return [
            'used'      => [['status' => 'used']],
            'refunded'  => [['status' => 'refunded']],
            'refunding' => [['status' => 'refunding']],
            'expired st' => [['status' => 'expired']],
            'bogus st'  => [['status' => 'whatever']],
            'expired by time (>5s grace)' => [[
                'expire_time' => date('Y-m-d H:i:s', time() - 60),
            ]],
        ];
    }

    /** @dataProvider tokenMismatchProvider */
    public function testClaimTokenMismatch(string $storedHash, string $label): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow(['claim_token_hash' => $storedHash]));
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertSame(VoucherClaimService::REASON_TOKEN_MISMATCH, $result['reason'], $label);
        self::assertSame([], $fake->updates);
        self::assertStringContainsString('token mismatch', $this->voucherLog());
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function tokenMismatchProvider(): array
    {
        return [
            'stored empty'    => ['', 'claim_token_hash 为空视同失配'],
            'different token' => [hash('sha256', 'tok-wrong'), 'hash 不同'],
        ];
    }

    // ------------------------------------------------------------------
    // claim —— bindClaim 内部
    // ------------------------------------------------------------------

    public function testClaimSuccessBindsVoucherAndSubmissions(): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow());
        $fake->updateResults = [1, 2]; // voucher bind + 2 条 submission attach
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertTrue($result['success']);
        self::assertSame(VoucherClaimService::REASON_OK, $result['reason']);
        self::assertSame(1, $result['bound_voucher']);
        self::assertSame(2, $result['bound_submissions']);

        self::assertSame(['begin', 'update:wx_voucher', 'update:wx_submitted_info', 'commit'], $fake->calls);
        $bind = $fake->updates[0];
        self::assertSame(self::OPENID, $bind['data']['user_openid']);
        self::assertSame(self::OPENID, $bind['data']['phone_bound_openid']);
        self::assertNull($bind['data']['claim_token_hash'], '绑定后 token hash 必须清空（一次性）');
        self::assertSame('voucher_code = ? AND user_openid IS NULL', $bind['where']);
        $attach = $fake->updates[1];
        self::assertSame("order_number = ? AND (openid IS NULL OR openid = '')", $attach['where']);
        self::assertSame(['ORD-CLAIM-COV'], $attach['params']);
        self::assertStringContainsString('[VoucherClaim] success', $this->voucherLog());
    }

    public function testClaimWithoutOrderNumberSkipsSubmissionAttach(): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow(['out_trade_no' => null]));
        $fake->updateResults = [1];
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertTrue($result['success']);
        self::assertSame('', $result['order_number']);
        self::assertSame(0, $result['bound_submissions']);
        self::assertCount(1, $fake->updates, '无订单号不得写 wx_submitted_info');
    }

    public function testClaimBindConflictRereadsOwnerSameOpenid(): void
    {
        // bind 影响 0 行 → 重读 owner → 还是自己（并发重复提交）→ 幂等成功
        $fake = $this->fakeWithVoucher(
            $this->pendingVoucherRow(),
            static function () {
                return ['user_openid' => self::OPENID];
            }
        );
        $fake->updateResults = [0];
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertTrue($result['success']);
        self::assertSame(VoucherClaimService::REASON_ALREADY_OWNED, $result['reason']);
        self::assertSame(0, $result['bound_voucher']);
        self::assertSame(['begin', 'update:wx_voucher', 'update:wx_submitted_info', 'commit'], $fake->calls,
            '同人并发冲突仍须补写订单属主后提交');
    }

    public function testClaimBindConflictRereadsOwnerOther(): void
    {
        $fake = $this->fakeWithVoucher(
            $this->pendingVoucherRow(),
            static function () {
                return ['user_openid' => 'o_racer'];
            }
        );
        $fake->updateResults = [0];
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_OWNED_BY_OTHER, $result['reason']);
    }

    public function testClaimBindConflictRereadsOwnerMissing(): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow(), static function () {
            return null; // 行都没了 → latestOpenid '' → owned_by_other
        });
        $fake->updateResults = [0];
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_OWNED_BY_OTHER, $result['reason']);
    }

    public function testClaimSubmissionAttachFailureRollsBackVoucherBind(): void
    {
        $fake = $this->fakeWithVoucher($this->pendingVoucherRow());
        $fake->updateResults = [1, 'throw']; // voucher bind 成功，attach 抛错
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertFalse($result['success']);
        self::assertSame(VoucherClaimService::REASON_DB_ERROR, $result['reason']);
        self::assertContains('rollback', $fake->calls);
        self::assertNotContains('commit', $fake->calls);
        self::assertStringContainsString('account-bound write failed', $this->voucherLog());
    }

    public function testClaimAccountLockFailureMapsToDbError(): void
    {
        // wx_users 查无此行 → lockActiveAccount 抛 → 事务回滚 → db_error
        $fake = new VoucherClaimQueueFakeDb(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return [
                    'voucher_code' => self::CODE,
                    'user_openid' => null,
                    'out_trade_no' => 'ORD-X',
                    'claim_token_hash' => hash('sha256', self::TOKEN),
                    'status' => 'pending',
                    'expire_time' => date('Y-m-d H:i:s', time() + 3600),
                ];
            }
            return null;
        });
        $this->inject($fake);

        $result = VoucherClaimService::claim(self::CODE, self::TOKEN, self::OPENID);

        self::assertSame(VoucherClaimService::REASON_DB_ERROR, $result['reason']);
        self::assertSame(['begin', 'rollback'], $fake->calls);
        self::assertStringContainsString('account-bound write failed', $this->voucherLog());
        self::assertSame([], $fake->updates, '回滚后不得有半写');
    }

    // ------------------------------------------------------------------
    // buildClaimUrl —— 补充断言面
    // ------------------------------------------------------------------

    public function testBuildClaimUrlEncodesSpecialChars(): void
    {
        $url = VoucherClaimService::buildClaimUrl('XC+A&B', 'tok=+%');
        self::assertStringContainsString('code=XC%2BA%26B', $url);
        self::assertStringContainsString('token=tok%3D%2B%25', $url);
        self::assertStringStartsWith('https://www.weixunchong.com/app/voucher/claim?', $url);
    }
}

/** update 结果可排队（'throw' 抛错）的 fake。 */
final class VoucherClaimQueueFakeDb extends RecordingFakeDatabase
{
    /** @var array<int,int|string> */
    public array $updateResults = [];

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        $next = $this->updateResults !== [] ? array_shift($this->updateResults) : 1;
        if ($next === 'throw') {
            throw new RuntimeException('fixture: forced update failure');
        }
        return (int) $next;
    }
}

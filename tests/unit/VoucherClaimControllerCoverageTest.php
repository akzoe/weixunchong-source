<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/VoucherClaimController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * VoucherClaimController::claim() 行为覆盖：
 *
 * GET：
 * - code/token 缺失或格式非法 → 400 链接无效页
 * - 未登录 → requireAuthRedirect 302 回跳本 URL
 * - claim_token 校验失败 → ownedRecovery（归属本会话：订单/待使用券/订单列表
 *   三种恢复跳转）→ 否则 403 链接失效页
 * - token 校验通过 → 200 确认绑定页
 *
 * POST（CsrfProtection::verify() 不 exit，可进程内断言）：
 * - CSRF 失败 → 403 确认过期页（合法 code/token 时带 retryUrl）
 * - 输入非法 → 400；未登录 → 302
 * - isRateLimitExceeded（IP 维度耗尽 20/60s）→ 429 + retryAfter
 * - VoucherClaimService::claim 结果映射：voucher_not_found 404 /
 *   token_mismatch 403 / not_pending 403 / owned_by_other 409 /
 *   db_error 500 / 成功 → ownedRecovery 或 /app/voucher?code= 跳转
 */
final class VoucherClaimControllerCoverageTest extends TestCase
{
    private const OPENID = 'oVcUser0000000000000001';
    private const CODE = 'XC12345678';
    private const TOKEN = 'claim-token-plaintext-01';
    private const ORDER_NO = '20260617120000abcdef12';

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim?code=' . self::CODE . '&token=' . self::TOKEN;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        $this->injectDb($this->authedFake());
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        // 清限流键文件，避免用例间相互污染
        @unlink(wxc_test_rate_limit_dir() . md5('voucher_claim_127.0.0.1') . '.txt');
        @unlink(wxc_test_rate_limit_dir() . md5('voucher_claim_uid_' . md5(self::OPENID)) . '.txt');
        parent::tearDown();
    }

    // ---------- GET：入口校验 ----------

    public function testClaimGetRejectsMissingParams(): void
    {
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('链接参数缺失或格式错误', $this->bodyOf($response));
        self::assertStringContainsString('链接无效', $this->bodyOf($response));
    }

    public function testClaimGetRejectsMalformedCode(): void
    {
        $_GET['code'] = 'bad-code';
        $_GET['token'] = self::TOKEN;

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('链接无效', $this->bodyOf($response));
    }

    public function testClaimGetRedirectsAnonymousToLogin(): void
    {
        $_GET['code'] = self::CODE;
        $_GET['token'] = self::TOKEN;

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        $location = (string) ($this->headersOf($response)['Location'] ?? '');
        self::assertStringStartsWith('/app/login?return=', $location);
        self::assertStringContainsString(rawurlencode('/app/voucher/claim'), $location);
    }

    // ---------- GET：token 校验与 ownedRecovery ----------

    public function testClaimGetInvalidTokenRenders403WhenVoucherMissing(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['code'] = self::CODE;
        $_GET['token'] = 'wrong-token';
        // wx_voucher 无行 → 无 hash → token 校验失败；ownedRecovery 查无 → 403
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('链接已失效，请联系客服核实', $this->bodyOf($response));
    }

    public function testClaimGetInvalidTokenRecoversOwnedOrder(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['code'] = self::CODE;
        $_GET['token'] = 'stale-token';
        // token 校验失败，但券已属当前 openid 且订单可查 → 幂等恢复跳订单详情
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return ['order_number' => self::ORDER_NO];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                if (strpos($sql, 'claim_token_hash FROM') !== false) {
                    return ['claim_token_hash' => hash('sha256', 'real-token')];
                }
                return [
                    'voucher_code' => self::CODE,
                    'user_openid' => self::OPENID,
                    'out_trade_no' => self::ORDER_NO,
                    'claim_token_hash' => null,
                    'status' => 'used',
                    'expire_time' => null,
                ];
            }
            return null;
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/order?n=' . self::ORDER_NO, $this->headersOf($response)['Location'] ?? '');
    }

    public function testClaimGetInvalidTokenRecoversOwnedPendingVoucher(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['code'] = self::CODE;
        $_GET['token'] = 'stale-token';
        // 券归当前用户、无订单号 → status=pending → 跳待使用凭证页
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                if (strpos($sql, 'claim_token_hash FROM') !== false) {
                    return ['claim_token_hash' => hash('sha256', 'real-token')];
                }
                return [
                    'voucher_code' => self::CODE,
                    'user_openid' => self::OPENID,
                    'out_trade_no' => '',
                    'claim_token_hash' => null,
                    'status' => 'pending',
                    'expire_time' => null,
                ];
            }
            return null;
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/voucher?code=' . self::CODE, $this->headersOf($response)['Location'] ?? '');
    }

    public function testClaimGetInvalidTokenRecoversOwnedNonPendingToOrders(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['code'] = self::CODE;
        $_GET['token'] = 'stale-token';
        // 券归当前用户、订单查不到且非 pending → /app/orders
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                if (strpos($sql, 'claim_token_hash FROM') !== false) {
                    return ['claim_token_hash' => hash('sha256', 'real-token')];
                }
                return [
                    'voucher_code' => self::CODE,
                    'user_openid' => self::OPENID,
                    'out_trade_no' => self::ORDER_NO, // 订单号有但查无行
                    'claim_token_hash' => null,
                    'status' => 'refunded',
                    'expire_time' => null,
                ];
            }
            return null; // wx_submitted_info 无行
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/orders', $this->headersOf($response)['Location'] ?? '');
    }

    public function testClaimGetValidTokenRendersConfirmPage(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['code'] = self::CODE;
        $_GET['token'] = self::TOKEN;
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'claim_token_hash FROM') !== false) {
                return ['claim_token_hash' => hash('sha256', self::TOKEN)];
            }
            return null;
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString(self::CODE, $html);
        self::assertStringContainsString('csrf_token', $html);
    }

    // ---------- POST：CSRF / 输入 / 鉴权 / 限流 ----------

    public function testClaimPostInvalidCsrfRendersExpiredPageWithRetry(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['code'] = self::CODE;
        $_POST['token'] = self::TOKEN;
        // 不放 csrf_token → verify() false → 403 失败页（不 exit）
        $response = (new VoucherClaimController(new Request()))->claim([]);
        $html = $this->bodyOf($response);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('领取确认已过期', $html);
        self::assertStringContainsString('页面验证已过期', $html);
        // 合法 code/token → retryUrl 带回确认页
        self::assertStringContainsString('/app/voucher/claim?code=' . self::CODE, $html);
    }

    public function testClaimPostInvalidInputReturns400(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['code'] = 'bad';
        $_POST['token'] = self::TOKEN;

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('链接参数缺失或格式错误', $this->bodyOf($response));
    }

    public function testClaimPostRedirectsAnonymousToLogin(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['code'] = self::CODE;
        $_POST['token'] = self::TOKEN;

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertStringStartsWith('/app/login?return=', (string) ($this->headersOf($response)['Location'] ?? ''));
    }

    public function testClaimPostRateLimitedRenders429(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['code'] = self::CODE;
        $_POST['token'] = self::TOKEN;
        // IP 维度耗尽 voucher_claim（20/60s）
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::check('voucher_claim_127.0.0.1', 20, 60);
        }

        $response = (new VoucherClaimController(new Request()))->claim([]);
        $html = $this->bodyOf($response);

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('操作过于频繁', $html);
        self::assertStringContainsString('请求过于频繁，请稍后返回本页重试', $html);
    }

    // ---------- POST：claim 结果映射 ----------

    public function testClaimPostVoucherNotFoundReturns404(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('凭证不存在或链接已失效', $this->bodyOf($response));
    }

    public function testClaimPostTokenMismatchReturns403(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $this->injectDb($this->fakeWithClaimRow([
            'voucher_code' => self::CODE,
            'user_openid' => '',
            'out_trade_no' => '',
            'claim_token_hash' => hash('sha256', 'different-token'),
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() + 86400),
        ]));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('链接已失效，请联系客服核实', $this->bodyOf($response));
    }

    public function testClaimPostNotPendingReturns403(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $this->injectDb($this->fakeWithClaimRow([
            'voucher_code' => self::CODE,
            'user_openid' => '',
            'out_trade_no' => '',
            'claim_token_hash' => hash('sha256', self::TOKEN),
            'status' => 'used',
            'expire_time' => null,
        ]));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证已失效或不可领取', $this->bodyOf($response));
    }

    public function testClaimPostOwnedByOtherReturns409(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $this->injectDb($this->fakeWithClaimRow([
            'voucher_code' => self::CODE,
            'user_openid' => 'oOtherUser00000000000001',
            'out_trade_no' => '',
            'claim_token_hash' => hash('sha256', self::TOKEN),
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() + 86400),
        ]));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(409, $this->statusOf($response));
        self::assertStringContainsString('该凭证已被其他微信账号领取', $this->bodyOf($response));
    }

    public function testClaimPostDbErrorReturns500(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 事务内账户锁读抛异常 → REASON_DB_ERROR → 500
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'FOR UPDATE') !== false) {
                throw new RuntimeException('simulated lock failure');
            }
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return [
                    'voucher_code' => self::CODE,
                    'user_openid' => '',
                    'out_trade_no' => '',
                    'claim_token_hash' => hash('sha256', self::TOKEN),
                    'status' => 'pending',
                    'expire_time' => date('Y-m-d H:i:s', time() + 86400),
                ];
            }
            return null;
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(500, $this->statusOf($response));
        self::assertStringContainsString('系统繁忙，请稍后重试', $this->bodyOf($response));
    }

    public function testClaimPostSuccessRedirectsToVoucherPage(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 匿名 pending 券 + token 匹配 → 绑定成功；ownedRecovery 读到归属已写
        $reads = 0;
        $fake = new RecordingFakeDatabase(static function (string $sql) use (&$reads) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                $reads++;
                return [
                    'voucher_code' => self::CODE,
                    // 第一次（claim 读）匿名；之后（ownedRecovery 读）已归属
                    'user_openid' => $reads === 1 ? '' : self::OPENID,
                    'out_trade_no' => '',
                    'claim_token_hash' => hash('sha256', self::TOKEN),
                    'status' => 'pending',
                    'expire_time' => date('Y-m-d H:i:s', time() + 86400),
                ];
            }
            return null;
        });
        $this->injectDb($fake);

        $response = (new VoucherClaimController(new Request()))->claim([]);

        // ownedRecovery：status=pending → /app/voucher?code=
        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/voucher?code=' . self::CODE, $this->headersOf($response)['Location'] ?? '');
        self::assertContains('commit', $fake->calls);
        $tables = array_column($fake->updates, 'table');
        self::assertContains('wx_voucher', $tables);
    }

    public function testClaimPostSuccessRecoversToOwnedOrder(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 绑定成功 + ownedRecovery 命中订单 → /app/order?n=
        $reads = 0;
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) use (&$reads) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return ['order_number' => self::ORDER_NO];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                $reads++;
                return [
                    'voucher_code' => self::CODE,
                    'user_openid' => $reads === 1 ? '' : self::OPENID,
                    'out_trade_no' => self::ORDER_NO,
                    'claim_token_hash' => hash('sha256', self::TOKEN),
                    'status' => 'pending',
                    'expire_time' => date('Y-m-d H:i:s', time() + 86400),
                ];
            }
            return null;
        }));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/order?n=' . self::ORDER_NO, $this->headersOf($response)['Location'] ?? '');
    }

    public function testClaimPostAlreadyOwnedIsIdempotent(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 同人重复扫码：user_openid 已是当前 → ALREADY_OWNED 幂等成功
        $this->injectDb($this->fakeWithClaimRow([
            'voucher_code' => self::CODE,
            'user_openid' => self::OPENID,
            'out_trade_no' => '',
            'claim_token_hash' => null,
            'status' => 'pending',
            'expire_time' => date('Y-m-d H:i:s', time() + 86400),
        ]));

        $response = (new VoucherClaimController(new Request()))->claim([]);

        // success → ownedRecovery → pending → /app/voucher?code=
        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/voucher?code=' . self::CODE, $this->headersOf($response)['Location'] ?? '');
    }

    // ---------- helpers ----------

    /** POST + 合法 CSRF + 合法 code/token 的公共前置（未注入 voucher 行）。 */
    private function readyPost(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['code'] = self::CODE;
        $_POST['token'] = self::TOKEN;
    }

    private function loginAs(string $openid): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger/8.0.49(0x18003037) iPhone';
        $this->resetEnvDetector();
        $_SESSION['OPENID'] = $openid;
        $_SESSION['_last_user_check'] = time();
    }

    private function resetEnvDetector(): void
    {
        wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'))->setValue(null, null);
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'))->setValue(null, $fake);
    }

    private function authedFake(): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        });
    }

    /** 所有 wx_voucher 读（hash / payload / owner）都回同一行。 */
    private function fakeWithClaimRow(array $voucher): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($voucher) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_voucher') !== false ? $voucher : null;
        });
    }

    use ReadsTestResponse;
}

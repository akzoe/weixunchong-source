<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/VoucherUseController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * VoucherUseController::use() 行为覆盖：
 * - code 解析优先级：路径参数 > query
 * - 缺 code → 302 待使用订单；格式非法 → 400 入口错误
 * - 无身份（非微信无 phone / 微信无 OPENID）→ 302 登录回跳
 * - openid 维度与 phone 维度两种 voucher 查询
 * - 查无卡券 → 404 页面
 * - pendingBlockReason 全分支：used / refunding / refunded / expired（状态）
 *   / expired（expire_time 过期）/ 未知状态兜底 → 403 entry-error
 * - pending → 302 卡券退款确认
 */
final class VoucherUseControllerCoverageTest extends TestCase
{
    private const OPENID = 'oVuUser0000000000000001';
    private const PHONE = '13800138000';
    private const CODE = 'XC12345678';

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
        $_SERVER['REQUEST_URI'] = '/app/voucher/' . self::CODE;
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
        parent::tearDown();
    }

    // ---------- code 入口 ----------

    public function testUseWithoutCodeRedirectsToPendingUseOrders(): void
    {
        $response = (new VoucherUseController(new Request()))->use([]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/orders?status=pending_use', $this->headersOf($response)['Location'] ?? '');
    }

    public function testUseInvalidCodeFormatReturns400(): void
    {
        $response = (new VoucherUseController(new Request()))->use(['code' => 'bad-code']);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('链接里的凭证码格式不正确', $this->bodyOf($response));
    }

    public function testUseFallsBackToQueryCode(): void
    {
        // 路径无 code → query code 兜底 → 进入 voucher 查询（查无 → 404）
        $_GET['code'] = self::CODE;
        $this->loginAs(self::OPENID);

        $response = (new VoucherUseController(new Request()))->use(['code' => '']);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('没找到这张凭证', $this->bodyOf($response));
    }

    // ---------- 身份 ----------

    public function testUseRedirectsToLoginWithoutIdentity(): void
    {
        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(302, $this->statusOf($response));
        $location = (string) ($this->headersOf($response)['Location'] ?? '');
        self::assertStringStartsWith('/app/login?return=', $location);
        self::assertStringContainsString(rawurlencode('/app/voucher/refund?voucher_code=' . self::CODE), $location);
    }

    // ---------- 卡券查询与状态 ----------

    public function testUseReturns404WhenVoucherMissing(): void
    {
        $this->loginAs(self::OPENID);

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('没找到这张凭证', $this->bodyOf($response));
    }

    public function testUseRedirectsPendingVoucherToRefund(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('pending')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/voucher/refund?voucher_code=' . self::CODE, $this->headersOf($response)['Location'] ?? '');
    }

    public function testUseBlocksUsedVoucher(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('used')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证已经使用', $this->bodyOf($response));
    }

    public function testUseBlocksRefundingVoucher(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('refunding')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证正在退款', $this->bodyOf($response));
    }

    public function testUseBlocksRefundedVoucher(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('refunded')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证已经退款', $this->bodyOf($response));
    }

    public function testUseBlocksExpiredStatusVoucher(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('expired')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证已经过期', $this->bodyOf($response));
    }

    public function testUseBlocksPendingVoucherPastExpireTime(): void
    {
        $this->loginAs(self::OPENID);
        // status=pending 但 expire_time 已过 grace → PENDING_BLOCK_EXPIRED
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('pending', '2020-01-01 00:00:00')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证已经过期', $this->bodyOf($response));
    }

    public function testUseBlocksUnknownStatusWithFallback(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->fakeWithVoucher($this->voucherRow('bogus_state')));

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('凭证暂时无法使用', $this->bodyOf($response));
    }

    public function testUseFindsVoucherByPhoneIdentity(): void
    {
        // 非微信环境 + user_phone 会话 → [null, phone] → user_phone 维度查询
        $_SESSION['user_phone'] = self::PHONE;
        $fake = $this->fakeWithVoucher($this->voucherRow('pending', null, null));
        $this->injectDb($fake);

        $response = (new VoucherUseController(new Request()))->use(['code' => self::CODE]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(
            '/app/voucher/refund?voucher_code=' . self::CODE,
            $this->headersOf($response)['Location'] ?? ''
        );
        // 查询 SQL 走 user_phone 维度
        $voucherQueries = array_filter($fake->queries, static function (array $q) {
            return strpos($q['sql'], 'wx_voucher') !== false;
        });
        self::assertNotEmpty($voucherQueries);
        self::assertStringContainsString('user_phone', (string) reset($voucherQueries)['sql']);
        self::assertSame([self::CODE, self::PHONE], reset($voucherQueries)['params']);
    }

    // ---------- helpers ----------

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

    private function fakeWithVoucher(array $voucher): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($voucher) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_voucher') !== false ? $voucher : null;
        });
    }

    /** @return array<string,mixed> */
    private function voucherRow(string $status, ?string $expireTime = null, ?string $openid = null): array
    {
        return [
            'id' => 9,
            'voucher_code' => self::CODE,
            'user_openid' => $openid ?? self::OPENID,
            'user_phone' => self::PHONE,
            'plan_type' => 'standard',
            'price' => 138.0,
            'status' => $status,
            'purchase_time' => '2026-06-17 12:00:00',
            'expire_time' => $expireTime ?? date('Y-m-d H:i:s', time() + 86400),
            'use_time' => null,
            'order_id' => null,
            'draft_id' => null,
            'refund_time' => null,
            'wx_transaction_id' => 'txn-1',
            'wx_refund_id' => null,
            'source' => 'buy',
            'ip' => '127.0.0.1',
            'created_at' => '2026-06-17 12:00:00',
            'updated_at' => '2026-06-17 12:00:00',
            'auto_use' => 0,
            'auto_use_species' => null,
        ];
    }

    use ReadsTestResponse;
}

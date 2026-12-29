<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PaymentController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * PaymentController::checkStatus() 行为覆盖：
 * - check_status 限流（10/30s）→ 429 + Retry-After
 * - checkout_id 缺失 / 格式非法 / 无会话证明 / 证明过期 → 403
 * - 会话证明里 order_number 非法 → 403
 * - managed delivery → paymentStatusProjection 映射（awaiting_payment / generating）
 * - unmanaged → voucher 归属校验（匹配 / 不匹配 / 未登录跳过）→ paid / pending JSON
 *
 * 已有 PaymentControllerCheckStatusTest 覆盖限流参数与缺 checkout_id；
 * 本文件覆盖其后全部可达分支。checkout 会话证明走真实
 * CheckoutWindow::openForStatus（$_SESSION['wxc_checkout_entries']）。
 */
final class PaymentControllerCoverageTest extends TestCase
{
    private const OPENID = 'oPayUser00000000000000001';
    private const ORDER_NO = '20260617120000abcdef12';
    private const CHECKOUT_ID = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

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
        $_SERVER['REQUEST_URI'] = '/app/payment/check-status';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));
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

    public function testCheckStatusReturns429WithRetryAfterWhenLimited(): void
    {
        $controller = new PaymentControllerCoverageDouble(new Request());
        $controller->rateLimitExceeded = true;

        $response = $controller->checkStatus();

        self::assertSame(429, $this->statusOf($response));
        self::assertSame('30', $this->headersOf($response)['Retry-After'] ?? '');
        self::assertFalse($this->jsonOf($response)['success']);
        self::assertSame([['check_status', 10, 30]], $controller->limitCalls);
    }

    public function testCheckStatusRejectsMissingCheckoutId(): void
    {
        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();

        self::assertSame(403, $this->statusOf($response));
        self::assertSame('请从原支付页面查看', $this->jsonOf($response)['msg']);
    }

    public function testCheckStatusRejectsMalformedCheckoutId(): void
    {
        $_GET['checkout_id'] = 'not-32-hex';

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();

        self::assertSame(403, $this->statusOf($response));
        self::assertSame('无权查询该订单', $this->jsonOf($response)['msg']);
    }

    public function testCheckStatusRejectsCheckoutIdWithoutSessionProof(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        // session 无 wxc_checkout_entries → openForStatus null

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();

        self::assertSame(403, $this->statusOf($response));
        self::assertSame('无权查询该订单', $this->jsonOf($response)['msg']);
    }

    public function testCheckStatusRejectsExpiredStatusProof(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry([
            'order_number' => self::ORDER_NO,
            'expires_at' => time() + 900,
            'status_check_expires_at' => time() - 10, // 已过期
        ]);

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();

        self::assertSame(403, $this->statusOf($response));
        self::assertSame('无权查询该订单', $this->jsonOf($response)['msg']);
    }

    public function testCheckStatusRejectsProofWithInvalidOrderNumber(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry([
            'order_number' => 'bad-order',
            'expires_at' => time() + 900,
            'status_check_expires_at' => time() + 1800,
        ]);

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();

        self::assertSame(403, $this->statusOf($response));
        self::assertSame('无权查询该订单', $this->jsonOf($response)['msg']);
    }

    public function testCheckStatusReturnsManagedPendingForAwaitingPayment(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        $this->injectDb($this->fakeWithDeliveryStatus('awaiting_payment'));

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertTrue($payload['success']);
        self::assertFalse($payload['payment_confirmed']);
        self::assertSame('pending', $payload['status']);
        self::assertSame('等待支付确认', $payload['msg']);
    }

    public function testCheckStatusReturnsManagedConfirmedForGenerating(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        $this->injectDb($this->fakeWithDeliveryStatus('generating'));

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();
        $payload = $this->jsonOf($response);

        self::assertTrue($payload['success']);
        self::assertTrue($payload['payment_confirmed']);
        self::assertSame('generating', $payload['status']);
        self::assertSame('付款已确认，正在生成寻宠素材', $payload['msg']);
    }

    public function testCheckStatusReturnsManagedConfirmedForRecovered(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        $this->injectDb($this->fakeWithDeliveryStatus('recovered'));

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();
        $payload = $this->jsonOf($response);

        self::assertTrue($payload['payment_confirmed']);
        self::assertSame('recovered', $payload['status']);
        self::assertSame('付款已确认，寻宠已找回', $payload['msg']);
    }

    public function testCheckStatusReturnsPaidWhenVoucherMatchesOpenid(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        $this->injectDb($this->fakeWithVoucher([
            'status' => 'pending',
            'voucher_code' => 'XCADMIN123',
            'user_openid' => self::OPENID,
            'user_phone' => '',
            'auto_use' => 0,
            'auto_use_species' => '',
        ]));

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertTrue($payload['success']);
        self::assertTrue($payload['payment_confirmed']);
        self::assertSame('paid', $payload['status']);
        self::assertSame('XCADMIN123', $payload['voucher_code']);
        self::assertArrayNotHasKey('auto_use', $payload);
    }

    public function testCheckStatusPaidAddsAutoUseRedirect(): void
    {
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        // 未登录（openid null）→ 归属校验跳过 → auto_use 附带 redirect
        $this->injectDb($this->fakeWithVoucher([
            'status' => 'pending',
            'voucher_code' => 'XCAUTO9999',
            'user_openid' => 'oSomeoneElse',
            'user_phone' => '',
            'auto_use' => 1,
            'auto_use_species' => 'CAT',
        ]));

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();
        $payload = $this->jsonOf($response);

        self::assertTrue($payload['payment_confirmed']);
        self::assertTrue($payload['auto_use']);
        self::assertSame('/app/orders?status=pending_use', $payload['redirect']);
    }

    public function testCheckStatusRejectsOwnershipMismatch(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        $this->injectDb($this->fakeWithVoucher([
            'status' => 'pending',
            'voucher_code' => 'XCADMIN123',
            'user_openid' => 'oDifferentOwner000000001',
            'user_phone' => '',
            'auto_use' => 0,
            'auto_use_species' => '',
        ]));

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();

        self::assertSame(403, $this->statusOf($response));
        self::assertSame('无权查询该订单', $this->jsonOf($response)['msg']);
    }

    public function testCheckStatusReturnsPendingWhenNoVoucherYet(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['checkout_id'] = self::CHECKOUT_ID;
        $this->seedCheckoutEntry();
        // 无 delivery 行、无 voucher 行 → pending

        $response = (new PaymentControllerCoverageDouble(new Request()))->checkStatus();
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertTrue($payload['success']);
        self::assertSame('pending', $payload['status']);
        self::assertSame('等待支付确认', $payload['msg']);
    }

    // ---------- helpers ----------

    /** 在 session 中放置一个 status_check 有效的 checkout 条目。 */
    private function seedCheckoutEntry(array $overrides = []): void
    {
        $_SESSION['wxc_checkout_entries'][self::CHECKOUT_ID] = array_merge([
            'order_number' => self::ORDER_NO,
            'expires_at' => time() + 900,
            'status_check_expires_at' => time() + 1800,
        ], $overrides);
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

    /** wx_pet_deliveries 返回指定 status 的 managed 行。 */
    private function fakeWithDeliveryStatus(string $status): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($status) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['status' => $status];
            }
            return null;
        });
    }

    /** delivery 不存在 + wx_voucher 返回指定行。 */
    private function fakeWithVoucher(array $voucherRow): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($voucherRow) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return $voucherRow;
            }
            return null;
        });
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        return (array) json_decode($this->bodyOf($response), true);
    }
}

final class PaymentControllerCoverageDouble extends PaymentController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $limitCalls = [];
    public bool $rateLimitExceeded = false;

    protected function isRateLimitExceeded(string $key, int $limit = 10, int $window = 60): bool
    {
        $this->limitCalls[] = [$key, $limit, $window];
        return $this->rateLimitExceeded;
    }
}

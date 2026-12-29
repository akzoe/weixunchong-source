<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/VoucherClaimController.php';
require_once __DIR__ . '/../../controllers/VoucherUseController.php';
require_once __DIR__ . '/../../controllers/OrderController.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';

final class VoucherClaimControllerTest extends IntegrationTestCase
{
    private string $openid = '';
    /** @var string[] */
    private array $voucherCodes = [];
    /** @var string[] */
    private array $orderNumbers = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        $appConfig = require APP_ROOT . '/config/app.php';
        View::init($appConfig['view']);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $this->openid = 'oCLAIM_' . bin2hex(random_bytes(6));
        $this->seedUser($this->openid);
        $_SESSION = ['OPENID' => $this->openid];

        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->orderNumbers !== []) {
                $placeholders = rtrim(str_repeat('?,', count($this->orderNumbers)), ',');
                $this->db->executeTestSql("DELETE FROM wx_submitted_info WHERE order_number IN ({$placeholders})", $this->orderNumbers);
            }
            if ($this->voucherCodes !== []) {
                $placeholders = rtrim(str_repeat('?,', count($this->voucherCodes)), ',');
                $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code IN ({$placeholders})", $this->voucherCodes);
            }
            if ($this->openid !== '') {
                $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
            }
        }

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        parent::tearDown();
    }

    public function testGetRendersConfirmationWithoutBinding(): void
    {
        [$voucherCode, $token] = $this->seedClaimableVoucher();

        $_GET = ['code' => $voucherCode, 'token' => $token];
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(200, $this->statusCode($response));
        $body = $this->body($response);
        self::assertStringContainsString('确认绑定', $body);
        self::assertStringContainsString('action="/app/voucher/claim"', $body);

        $row = $this->db->getRow('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', [$voucherCode]);
        self::assertNull($row['user_openid'] ?? null, 'GET 只应渲染确认页，不应绑定卡券');
    }

    public function testPostWithoutSubmissionRedirectsToUsableVoucherPage(): void
    {
        [$voucherCode, $token] = $this->seedClaimableVoucher();

        $_POST = [
            'code' => $voucherCode,
            'token' => $token,
            'csrf_token' => CsrfProtection::getToken(),
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim';

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/voucher?code=' . rawurlencode($voucherCode), $this->location($response));
        $row = $this->db->getRow(
            'SELECT user_openid, claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertSame($this->openid, (string) ($row['user_openid'] ?? ''));
        self::assertNull($row['claim_token_hash'] ?? null, '绑定成功后 claim_token_hash 应清空');

        $_GET = ['code' => $voucherCode];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/voucher?code=' . rawurlencode($voucherCode);
        $target = (new VoucherUseController(new Request()))->use([]);
        self::assertSame(302, $this->statusCode($target));
        self::assertSame('/app/voucher/refund?voucher_code=' . rawurlencode($voucherCode), $this->location($target));
        $_GET = ['voucher_code' => $voucherCode];
        $_SERVER['REQUEST_URI'] = $this->location($target);
        $refundPage = (new VoucherRefundController(new Request()))->request([]);
        self::assertSame(200, $this->statusCode($refundPage), '领取后应到达仍受支持的退款入口');
        self::assertStringContainsString('voucherRefundForm', $this->body($refundPage));

        $_GET = ['code' => $voucherCode, 'token' => $token];
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim?code=' . rawurlencode($voucherCode) . '&token=' . rawurlencode($token);
        $revisit = (new VoucherClaimController(new Request()))->claim([]);
        self::assertSame(302, $this->statusCode($revisit));
        self::assertSame('/app/voucher?code=' . rawurlencode($voucherCode), $this->location($revisit), '同 owner 重访已销毁 token 的链接应幂等恢复');
    }

    public function testPostWithSubjectOwnedSubmissionRedirectsToUsableOrderDetail(): void
    {
        [$voucherCode, $token, $orderNumber] = $this->seedClaimableVoucher();
        $this->seedSubmission($orderNumber);

        $_POST = [
            'code' => $voucherCode,
            'token' => $token,
            'csrf_token' => CsrfProtection::getToken(),
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim';

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/order?n=' . rawurlencode($orderNumber), $this->location($response));

        $_GET = ['n' => $orderNumber];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/order?n=' . rawurlencode($orderNumber);
        $target = (new OrderController(new Request()))->detail();
        self::assertSame(200, $this->statusCode($target), '订单跳转必须由 subject-owned submission 证明可用');

        $this->db->update('wx_voucher', ['status' => VoucherStatus::USED], 'voucher_code = ?', [$voucherCode]);
        $_GET = ['code' => $voucherCode, 'token' => $token];
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim?code=' . rawurlencode($voucherCode) . '&token=' . rawurlencode($token);
        $revisit = (new VoucherClaimController(new Request()))->claim([]);
        self::assertSame(302, $this->statusCode($revisit));
        self::assertSame('/app/order?n=' . rawurlencode($orderNumber), $this->location($revisit), '已核销 owner 重访应恢复到可读订单');
    }

    public function testGetWithClearedTokenDoesNotRevealVoucherOwnedByAnotherOpenid(): void
    {
        [$voucherCode, $token] = $this->seedClaimableVoucher();
        $this->db->update('wx_voucher', [
            'user_openid' => 'oOTHER_' . bin2hex(random_bytes(5)),
            'claim_token_hash' => null,
        ], 'voucher_code = ?', [$voucherCode]);

        $_GET = ['code' => $voucherCode, 'token' => $token];
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim?code=' . rawurlencode($voucherCode) . '&token=' . rawurlencode($token);
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(403, $this->statusCode($response));
        self::assertStringContainsString('链接已失效', $this->body($response));
        self::assertStringNotContainsString('oOTHER_', $this->body($response));
    }

    public function testPostRejectsExpiredVoucher(): void
    {
        [$voucherCode, $token] = $this->seedClaimableVoucher();
        $this->db->update(
            'wx_voucher',
            ['expire_time' => date('Y-m-d H:i:s', time() - 3600)],
            'voucher_code = ?',
            [$voucherCode]
        );

        $_POST = [
            'code' => $voucherCode,
            'token' => $token,
            'csrf_token' => CsrfProtection::getToken(),
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/voucher/claim';

        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(403, $this->statusCode($response));
        $row = $this->db->getRow('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', [$voucherCode]);
        self::assertNull($row['user_openid'] ?? null);
    }

    public function testGetWithBadTokenDoesNotBindVoucher(): void
    {
        [$voucherCode] = $this->seedClaimableVoucher();

        $_GET = ['code' => $voucherCode, 'token' => 'bad-token'];
        $response = (new VoucherClaimController(new Request()))->claim([]);

        self::assertSame(403, $this->statusCode($response));
        $row = $this->db->getRow('SELECT user_openid FROM wx_voucher WHERE voucher_code = ?', [$voucherCode]);
        self::assertNull($row['user_openid'] ?? null);
    }

    public function testGetUnavailableVoucherUsesStatusSpecificRecovery(): void
    {
        [$voucherCode] = $this->seedClaimableVoucher();
        $this->db->update('wx_voucher', ['user_openid' => $this->openid], 'voucher_code = ?', [$voucherCode]);

        foreach ([
            VoucherStatus::USED => ['凭证已经使用', '/app/orders?status=in_use'],
            VoucherStatus::REFUNDING => ['凭证正在退款', '/app/orders?status=aftersales'],
            VoucherStatus::REFUNDED => ['凭证已经退款', '/app/orders?status=aftersales'],
            VoucherStatus::EXPIRED => ['凭证已经过期', '/app/user#account-menu-support'],
        ] as $status => [$title, $recoveryUrl]) {
            $this->db->update('wx_voucher', ['status' => $status], 'voucher_code = ?', [$voucherCode]);
            $_GET = ['code' => $voucherCode];
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/voucher?code=' . rawurlencode($voucherCode);

            $response = (new VoucherUseController(new Request()))->use([]);

            self::assertSame(403, $this->statusCode($response), $status);
            $body = $this->body($response);
            self::assertStringContainsString($title, $body, $status);
            self::assertStringContainsString('href="' . $recoveryUrl . '"', $body, $status);
            self::assertStringNotContainsString($voucherCode, $body, $status . ' 页面不应重复暴露券码');
        }
    }

    /** @return array{0:string,1:string,2:string} */
    private function seedClaimableVoucher(): array
    {
        $transactionId = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $result = VoucherService::createVoucher('', 138.0, $transactionId, 'alipay', $orderNumber, '127.0.0.1', '13900001111');
        self::assertTrue($result['success']);
        $voucherCode = (string) $result['voucher_code'];
        $this->voucherCodes[] = $voucherCode;
        $this->orderNumbers[] = $orderNumber;

        $token = VoucherClaimService::issueClaimToken($voucherCode);
        self::assertNotSame('', $token);

        return [$voucherCode, $token, $orderNumber];
    }

    private function seedSubmission(string $orderNumber): void
    {
        $this->db->insert('wx_submitted_info', [
            'order_number' => $orderNumber,
            'openid' => '',
            'pay_number' => '13900001111',
            'pay_species' => 'cat',
            'pay_plan' => 138.00,
            'pay_photos' => '[]',
            'pay_time_stamp' => time(),
            'vip_days' => 3,
            'order_state' => 'USING',
            'trade_state' => 'SUCCESS',
            'submit_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedUser(string $openid): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
    }

    private function statusCode(Response $response): int
    {
        $ref = new ReflectionClass($response);
        $prop = wxc_test_accessible($ref->getProperty('statusCode'));
        return (int) $prop->getValue($response);
    }

    private function body(Response $response): string
    {
        $ref = new ReflectionClass($response);
        $prop = wxc_test_accessible($ref->getProperty('content'));
        return (string) $prop->getValue($response);
    }

    private function location(Response $response): string
    {
        $ref = new ReflectionClass($response);
        $prop = wxc_test_accessible($ref->getProperty('headers'));
        $headers = $prop->getValue($response);
        return (string) ($headers['Location'] ?? '');
    }
}

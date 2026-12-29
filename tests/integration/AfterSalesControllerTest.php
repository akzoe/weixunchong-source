<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/AfterSalesController.php';
require_once __DIR__ . '/../../controllers/OrderController.php';

final class AfterSalesControllerTest extends IntegrationTestCase
{
    private string $openid;
    private string $orderNumber;
    private AfterSalesController $controller;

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

        $this->openid = 'test_openid_' . bin2hex(random_bytes(8));
        $this->orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $this->clearAftersalesRateLimitFiles();
        $this->bootRequestContext();
        $this->cleanupRecords();

        $this->controller = new AfterSalesController(new Request());
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->cleanupRecords();
        }

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        unset($_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['REQUEST_METHOD']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }

        parent::tearDown();
    }

    public function testApplyGetRejectsUnpaidOrderWithFriendlyPage(): void
    {
        $this->seedUser();
        $this->seedOrder([
            'pay_time_stamp' => 0,
            'trade_state' => 'NOTPAY',
            'order_state' => 'PENDINGPAY',
        ]);

        $_GET['order_number'] = $this->orderNumber;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        $payload = $this->extractResponse($response);

        self::assertSame(400, $payload['status']);
        self::assertStringContainsString('订单尚未支付', $payload['content']);
        self::assertStringContainsString('仅已支付订单可申请售后', $payload['content']);
        self::assertStringContainsString('href="/app/order?n=' . $this->orderNumber . '"', $payload['content']);
        self::assertStringContainsString('返回订单详情', $payload['content']);
    }

    public function testApplyGetWithoutOrderSelectsFromOwnedOrders(): void
    {
        $this->seedUser();

        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->controller = new AfterSalesController(new Request());

        $payload = $this->extractResponse($this->controller->apply());

        self::assertSame(400, $payload['status']);
        self::assertStringContainsString('缺少订单信息', $payload['content']);
        self::assertStringContainsString('href="/app/orders"', $payload['content']);
        self::assertStringContainsString('选择我的订单', $payload['content']);
    }

    public function testApplyGetForUnknownOwnedOrderReturnsToOrders(): void
    {
        $this->seedUser();

        $_GET['order_number'] = $this->orderNumber;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->controller = new AfterSalesController(new Request());

        $payload = $this->extractResponse($this->controller->apply());

        self::assertSame(404, $payload['status']);
        self::assertStringContainsString('没找到这个订单', $payload['content']);
        self::assertStringContainsString('href="/app/orders"', $payload['content']);
        self::assertStringContainsString('查看我的订单', $payload['content']);
    }

    /** @dataProvider alreadyAppliedRequestMethods */
    public function testApplyRedirectsAlreadyAppliedOrderToDetail(string $method): void
    {
        $this->seedUser();
        $this->seedOrder(['aftersales_state' => AftersalesState::APPLIED]);

        $_GET['order_number'] = $this->orderNumber;
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $this->controller = new AfterSalesController(new Request());

        $payload = $this->extractResponse($this->controller->apply());

        self::assertSame(302, $payload['status']);
        self::assertSame('/app/order?n=' . $this->orderNumber, $payload['headers']['Location'] ?? null);
    }

    /** @return array<string,array{0:string}> */
    public static function alreadyAppliedRequestMethods(): array
    {
        return [
            'GET' => ['GET'],
            'POST' => ['POST'],
        ];
    }

    public function testApplyPostRejectsUnpaidOrderWithJsonError(): void
    {
        $this->seedUser();
        $this->seedOrder([
            'pay_time_stamp' => 0,
            'trade_state' => 'NOTPAY',
            'order_state' => 'PENDINGPAY',
        ]);

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload(['aftersales_issue_type' => ['信息填写错误']]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        $payload = $this->extractResponse($response);

        self::assertSame(400, $payload['status']);
        self::assertSame('订单尚未支付，无法申请售后', $payload['json']['message'] ?? null);
    }

    public function testApplyPostRejectsInvalidIssueType(): void
    {
        $this->seedUser();
        $this->seedOrder();

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload(['aftersales_issue_type' => ['恶意注入类型']]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        $html = $this->extractResponse($response)['content'];

        self::assertStringContainsString('无效的问题类型', $html);

        $order = $this->db->getRow(
            'SELECT aftersales_state FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$this->orderNumber, $this->openid]
        );
        self::assertSame(AftersalesState::NOT_APPLIED, $order['aftersales_state'] ?? null);
    }

    public function testApplyValidationFailurePreservesSubmittedValues(): void
    {
        $this->seedUser();
        $this->seedOrder();

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload([
            'aftersales_issue_type' => ['信息填写错误', '重复下单'],
            'aftersales_contact_phone' => '12345',
            'aftersales_description' => '保留 & 已填写的问题说明',
            'aftersales_request_type' => '部分退款',
            'aftersales_request_amount' => '12.34',
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->controller = new AfterSalesController(new Request());

        $payload = $this->extractResponse($this->controller->apply());

        self::assertSame(200, $payload['status']);
        self::assertStringContainsString('请输入正确的联系电话', $payload['content']);
        self::assertStringContainsString('value="信息填写错误" checked', $payload['content']);
        self::assertStringContainsString('value="重复下单" checked', $payload['content']);
        self::assertStringContainsString('value="部分退款" checked', $payload['content']);
        self::assertStringContainsString('value="12345"', $payload['content']);
        self::assertStringContainsString('value="12.34"', $payload['content']);
        self::assertStringContainsString('保留 &amp; 已填写的问题说明', $payload['content']);
    }

    public function testApplyRateLimitRendersHtmlRecoveryForBrowserPost(): void
    {
        $this->seedUser();
        $this->seedOrder();

        $payload = $this->submitInvalidApplyUntilRateLimited(false);

        self::assertSame(429, $payload['status']);
        self::assertNull($payload['json']);
        self::assertStringContainsString('请求过于频繁，请稍后再试', $payload['content']);
        self::assertStringContainsString('<form method="post"', $payload['content']);
        self::assertStringContainsString('value="信息填写错误" checked', $payload['content']);
        self::assertStringContainsString('value="尽快与我联系" checked', $payload['content']);
        self::assertStringContainsString('value="invalid"', $payload['content']);
        self::assertStringContainsString('测试售后描述', $payload['content']);
        self::assertStringContainsString('href="/app/order?n=' . $this->orderNumber . '"', $payload['content']);
    }

    public function testApplyRateLimitDoesNotReflectOversizedDescription(): void
    {
        $this->seedUser();
        $this->seedOrder();
        $oversizedDescription = 'OVERSIZED_RATE_LIMIT_VALUE_' . str_repeat('D', 250000);

        $payload = $this->submitInvalidApplyUntilRateLimited(false, [
            'aftersales_description' => $oversizedDescription,
        ]);

        self::assertSame(429, $payload['status']);
        self::assertStringNotContainsString('OVERSIZED_RATE_LIMIT_VALUE_', $payload['content']);
        self::assertLessThan(100000, strlen($payload['content']));
        self::assertStringContainsString('<form method="post"', $payload['content']);
    }

    public function testApplyRateLimitKeepsJsonForAjaxPost(): void
    {
        $this->seedUser();
        $this->seedOrder();

        $payload = $this->submitInvalidApplyUntilRateLimited(true);

        self::assertSame(429, $payload['status']);
        self::assertSame('请求过于频繁，请稍后再试', $payload['json']['message'] ?? null);
    }

    public function testApplyPostRollbackWhenBlockingRefundExists(): void
    {
        $this->seedUser();
        $orderId = $this->seedOrder();
        $voucherId = $this->seedVoucher($orderId);
        $this->seedBlockingRefund($voucherId);

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload([
            'aftersales_issue_type' => ['信息填写错误'],
            'aftersales_request_type' => '全额退款',
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        $html = $this->extractResponse($response)['content'];

        self::assertStringContainsString('已有退款单，请勿重复申请', $html);

        $order = $this->db->getRow(
            'SELECT aftersales_state FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$this->orderNumber, $this->openid]
        );
        self::assertSame(AftersalesState::NOT_APPLIED, $order['aftersales_state'] ?? null);

        $refundCount = $this->db->getRow(
            'SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame(1, (int) ($refundCount['c'] ?? 0));
    }

    public function testApplyPostFullRefundPersistsAftersalesFieldsAndRefundRequest(): void
    {
        $this->seedUser();
        $orderId = $this->seedOrder();
        $voucherId = $this->seedVoucher($orderId);

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload([
            'aftersales_issue_type' => ['信息填写错误', '重复下单'],
            'aftersales_request_type' => '全额退款',
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        $payload = $this->extractResponse($response);

        self::assertSame(302, $payload['status'], '成功提交应 redirect 回订单详情');

        $order = $this->db->getRow(
            'SELECT aftersales_state, aftersales_issue_type, aftersales_contact_phone,
                    aftersales_description, aftersales_request, aftersales_partial_amount, aftersales_apply_time
             FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$this->orderNumber, $this->openid]
        );
        self::assertSame(AftersalesState::APPLIED, $order['aftersales_state']);
        self::assertSame('信息填写错误,重复下单', $order['aftersales_issue_type']);
        self::assertSame('13800138000', $order['aftersales_contact_phone']);
        self::assertSame('测试售后描述', $order['aftersales_description']);
        self::assertSame('全额退款', $order['aftersales_request']);
        self::assertSame(99.00, (float) $order['aftersales_partial_amount'], '全额退款落库金额 = 支付金额');
        self::assertNotEmpty($order['aftersales_apply_time']);

        $refund = $this->db->getRow(
            'SELECT voucher_code, user_openid, user_phone, refund_reason, refund_amount, status
             FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertIsArray($refund, '全额退款必须同步 wx_refund_requests');
        self::assertSame($this->openid, $refund['user_openid']);
        self::assertSame('pending', $refund['status']);
        self::assertSame(99.00, (float) $refund['refund_amount']);
        self::assertStringStartsWith('[售后] 全额退款：', $refund['refund_reason']);
    }

    public function testApplyPostPartialRefundPersistsRoundedNumericAmount(): void
    {
        $this->seedUser();
        $orderId = $this->seedOrder();
        $voucherId = $this->seedVoucher($orderId);

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload([
            'aftersales_request_type' => '部分退款',
            // is_numeric 放行的科学计数法：落库必须是 round 后数值（G09 修复回归锚点）
            'aftersales_request_amount' => '1e1',
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        self::assertSame(302, $this->extractResponse($response)['status']);

        $order = $this->db->getRow(
            'SELECT aftersales_partial_amount FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$this->orderNumber, $this->openid]
        );
        self::assertSame(10.00, (float) $order['aftersales_partial_amount'], '落库金额须为 round 后数值 10.00');

        $refund = $this->db->getRow(
            'SELECT refund_amount FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertIsArray($refund);
        self::assertSame(10.00, (float) $refund['refund_amount']);
    }

    public function testApplyPostContactRequestPersistsWithoutRefundRequest(): void
    {
        $this->seedUser();
        $orderId = $this->seedOrder();
        $voucherId = $this->seedVoucher($orderId);

        $_GET['order_number'] = $this->orderNumber;
        $_POST = $this->validApplyPayload(['aftersales_request_type' => '尽快与我联系']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->controller = new AfterSalesController(new Request());

        $response = $this->controller->apply();
        self::assertSame(302, $this->extractResponse($response)['status']);

        $order = $this->db->getRow(
            'SELECT aftersales_state, aftersales_request, aftersales_partial_amount
             FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$this->orderNumber, $this->openid]
        );
        self::assertSame(AftersalesState::APPLIED, $order['aftersales_state']);
        self::assertSame('尽快与我联系', $order['aftersales_request']);
        self::assertNull($order['aftersales_partial_amount'], '联系类诉求不落金额');

        $refundCount = $this->db->getRow(
            'SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_id = ?',
            [$voucherId]
        );
        self::assertSame(0, (int) ($refundCount['c'] ?? -1), '联系类诉求不得产生退款单');
    }

    public function testOrderDetailHidesAftersalesButtonForUnpaidOrder(): void
    {
        $this->seedUser();
        $this->seedOrder([
            'pay_time_stamp' => 0,
            'trade_state' => 'NOTPAY',
            'order_state' => 'PENDINGPAY',
        ]);

        $_SESSION['OPENID'] = $this->openid;
        $_GET['order_number'] = $this->orderNumber;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/order?order_number=' . $this->orderNumber;
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();

        $orderController = new OrderController(new Request());
        $response = $orderController->detail();
        $html = $this->extractResponse($response)['content'];

        self::assertStringNotContainsString('申请售后 / 退款', $html);
    }

    private function bootRequestContext(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = ['OPENID' => $this->openid];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '10.88.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['SERVER_NAME'] = '127.0.0.1';
    }

    private function clearAftersalesRateLimitFiles(): void
    {
        $dir = wxc_test_rate_limit_dir();
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '*.txt') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function cleanupRecords(): void
    {
        $this->db->executeTestSql(
            'DELETE rr FROM wx_refund_requests rr
             INNER JOIN wx_voucher v ON v.id = rr.voucher_id
             WHERE v.user_openid = ? OR rr.user_openid = ?',
            [$this->openid, $this->openid]
        );
        $this->db->executeTestSql('DELETE FROM wx_voucher WHERE user_openid = ?', [$this->openid]);
        $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE openid = ?', [$this->openid]);
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
    }

    private function seedUser(): void
    {
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => date('Y-m-d H:i:s'),
            'last_visit_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedOrder(array $overrides = []): int
    {
        $row = array_merge([
            'order_number' => $this->orderNumber,
            'openid' => $this->openid,
            'pay_time_stamp' => time(),
            'trade_state' => 'SUCCESS',
            'pay_plan' => 99.00,
            'pay_petname' => '测试宠物',
            'pay_number' => '13800138000',
            'pay_species' => 'dog',
            'pay_photos' => '[]',
            'pay_content' => '',
            'order_state' => 'USING',
            'aftersales_state' => AftersalesState::NOT_APPLIED,
            'submit_time' => date('Y-m-d H:i:s'),
        ], $overrides);

        return (int) $this->db->insert('wx_submitted_info', $row);
    }

    private function seedVoucher(int $orderId): int
    {
        return (int) $this->db->insert('wx_voucher', [
            'voucher_code' => 'XC' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)),
            'user_openid' => $this->openid,
            'plan_type' => '99',
            'price' => 99.00,
            'status' => 'pending',
            'order_id' => $orderId,
            'source' => 'buy',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 30 * 86400),
        ]);
    }

    private function seedBlockingRefund(int $voucherId): int
    {
        $voucher = $this->db->getRow('SELECT voucher_code FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertIsArray($voucher);

        return (int) $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => (string) $voucher['voucher_code'],
            'user_openid' => $this->openid,
            'user_phone' => '13800138000',
            'refund_reason' => 'existing refund',
            'refund_amount' => 99.00,
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function validApplyPayload(array $overrides = []): array
    {
        return array_merge([
            'csrf_token' => CsrfProtection::refreshToken(),
            'aftersales_issue_type' => ['信息填写错误'],
            'aftersales_contact_phone' => '13800138000',
            'aftersales_description' => '测试售后描述',
            'aftersales_request_type' => '尽快与我联系',
        ], $overrides);
    }

    /** @return array{status:int,content:string,json:?array} */
    private function submitInvalidApplyUntilRateLimited(bool $ajax, array $overrides = []): array
    {
        $payload = ['status' => 0, 'content' => '', 'json' => null];
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $_GET['order_number'] = $this->orderNumber;
            $_POST = $this->validApplyPayload(array_merge(
                ['aftersales_contact_phone' => 'invalid'],
                $overrides
            ));
            $_SERVER['REQUEST_METHOD'] = 'POST';
            if ($ajax) {
                $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
            } else {
                unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']);
            }
            $this->controller = new AfterSalesController(new Request());
            $payload = $this->extractResponse($this->controller->apply());
        }

        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        return $payload;
    }

    private function resetEnvDetectorCache(): void
    {
        $ref = new ReflectionClass(EnvDetector::class);
        $prop = wxc_test_accessible($ref->getProperty('cached'));
        $prop->setValue(null, null);
    }

    /** @return array{status:int,content:string,json:?array,headers:array<string,string>} */
    private function extractResponse(Response $response): array
    {
        $ref = new ReflectionClass($response);
        $status = (int) wxc_test_accessible($ref->getProperty('statusCode'))->getValue($response);
        $headers = (array) wxc_test_accessible($ref->getProperty('headers'))->getValue($response);
        $content = (string) wxc_test_accessible($ref->getProperty('content'))->getValue($response);
        $json = json_decode($content, true);

        return [
            'status' => $status,
            'content' => $content,
            'json' => is_array($json) ? $json : null,
            'headers' => $headers,
        ];
    }
}

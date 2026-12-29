<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/VoucherRefundController.php';

/**
 * VoucherRefundController POST 行为链（G13 整改 2026-07-03）。
 *
 * 此前该控制器仅有静态源码断言与核销竞态覆盖，理由边界 / 券状态联动 /
 * 落库字段 / 重复提交幂等全部零行为级测试。
 */
final class VoucherRefundControllerTest extends IntegrationTestCase
{
    private string $openid;
    private string $voucherCode;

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

        $this->openid = 'test_vrf_' . bin2hex(random_bytes(8));
        $this->voucherCode = 'XC' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $this->clearRateLimitFiles();
        $this->cleanupRecords();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->cleanupRecords();
        }

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }
        $this->resetEnvDetectorCache();

        parent::tearDown();
    }

    public function testPostRejectsReasonBoundaryViolations(): void
    {
        $this->seedVoucher();

        $nine = $this->postRefund(['refund_reason' => str_repeat('短', 9)]);
        self::assertFalse($nine['json']['success']);
        self::assertStringContainsString('至少 10 字', (string) $nine['json']['message']);

        $tooLong = $this->postRefund(['refund_reason' => str_repeat('长', 501)]);
        self::assertFalse($tooLong['json']['success']);
        self::assertStringContainsString('退款原因过长', (string) $tooLong['json']['message']);

        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE voucher_code = ?', [$this->voucherCode]);
        self::assertSame(VoucherStatus::PENDING, $voucher['status'], '边界拒绝不得改动券状态');
        self::assertSame(0, $this->refundRowCount(), '边界拒绝不得落退款单');
    }

    public function testPostExpiredSessionReturnsLoginRecoveryWithoutCreatingRefund(): void
    {
        $this->seedVoucher();
        $_GET = [];
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'voucher_code' => $this->voucherCode,
            'refund_type' => 'full',
            'refund_reason' => str_repeat('十', 10),
        ];
        $_SESSION['OPENID'] = 'oEXPIRED_' . bin2hex(random_bytes(6));
        unset($_SESSION['user_phone']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/voucher/refund';
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';

        $response = (new VoucherRefundController(new Request()))->request([]);
        $result = $this->extractJsonResponse($response);

        self::assertSame(401, $result['status']);
        self::assertSame('/app/login?return=%2Fapp%2Fvoucher%2Frefund%3Fvoucher_code%3D' . $this->voucherCode, $result['json']['redirect']);
        self::assertSame(0, $this->refundRowCount());
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE voucher_code = ?', [$this->voucherCode]);
        self::assertSame(VoucherStatus::PENDING, $voucher['status']);
    }

    public function testPostPartialRefundTypeIsRejectedTowardsAftersales(): void
    {
        $this->seedVoucher();

        $result = $this->postRefund([
            'refund_reason' => str_repeat('十', 10),
            'refund_type' => 'partial',
        ]);

        self::assertFalse($result['json']['success']);
        self::assertStringContainsString('仅支持全额退款', (string) $result['json']['message']);
        self::assertSame(0, $this->refundRowCount());
    }

    public function testExpiredVoucherRemainsVisibleForReviewUntilSettled(): void
    {
        require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
        $id = $this->seedVoucher(['status' => 'expired', 'expire_time' => date('Y-m-d H:i:s', time() - 3600)]);
        $queue = static function (Database $db) use ($id): array {
            return array_column(AdminHealthInterface::reviewQueue($db, 'legacy_expiry', $id + 1)['items'], 'id');
        };
        self::assertContains($id, $queue($this->db));
        $lifecycle = new AccountTerminationLifecycle($this->db);
        self::assertSame('blocked', $lifecycle->preflight($this->openid)->state());
        self::assertSame('/app/user#account-menu-support', $lifecycle->terminate($this->openid)->fixUrl());
        self::assertSame(0, $this->refundRowCount());
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $id, 'voucher_code' => $this->voucherCode, 'user_openid' => $this->openid,
            'user_phone' => '13900139001', 'refund_reason' => '旧申请', 'refund_amount' => 99.00,
            'status' => 'rejected', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->update('wx_voucher', ['status' => 'pending'], 'id = ?', [$id]);
        self::assertContains($id, $queue($this->db));
        $this->db->update('wx_refund_requests', ['status' => 'pending'], 'voucher_id = ?', [$id]);
        self::assertNotContains($id, $queue($this->db));
        $this->db->update('wx_voucher', ['status' => 'refunding'], 'id = ?', [$id]);
        self::assertNotContains($id, $queue($this->db));
        self::assertSame('blocked', $lifecycle->preflight($this->openid)->state());
        $this->db->update('wx_voucher', ['status' => 'refunded', 'refund_time' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        self::assertNotSame('blocked', $lifecycle->preflight($this->openid)->state());
    }

    public function testGetExpiredPendingVoucherHidesRefundFormAndExplainsRecovery(): void
    {
        $this->seedVoucher(['expire_time' => date('Y-m-d H:i:s', time() - 3600)]);
        $account = AccountActionProjection::buildForOpenid($this->openid);
        self::assertSame(0, $account['summary']['pending_vouchers']);
        $list = new OrderListProjection();
        self::assertSame([], $list->pageForOpenid($this->openid, 'pending_use', '')['orders']);
        $finished = $list->pageForOpenid($this->openid, 'finished', '')['orders'];
        self::assertSame('VOUCHER_EXPIRED', $finished[0]['order_state']);
        $blocker = (new AccountTerminationLifecycle($this->db))->preflight($this->openid);
        self::assertSame('blocked', $blocker->state());
        self::assertSame('/app/user#account-menu-support', $blocker->fixUrl());

        $response = $this->getRefundPage();
        $html = $this->responseBody($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringNotContainsString('id="voucherRefundForm"', $html);
        self::assertStringContainsString('该凭证已过期', $html);
        self::assertStringContainsString('返回我的订单', $html);
    }

    public function testGetPendingVoucherEntryShowsFormBesideOtherVouchersHistory(): void
    {
        // #405：从待处理列表带 voucher_code 进来必须落到这张券的申请表，
        // 另一张卡的退款历史只能出现在记录列表，不得把页面退化成空选页。
        $this->seedVoucher();
        $historyCode = 'XC' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $historyVoucherId = (int) $this->db->insert('wx_voucher', [
            'voucher_code' => $historyCode,
            'user_openid' => $this->openid,
            'user_phone' => '13900139001',
            'plan_type' => 'standard',
            'price' => 99.00,
            'status' => VoucherStatus::REFUNDED,
            'source' => 'buy',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() - 86400),
        ]);
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $historyVoucherId,
            'voucher_code' => $historyCode,
            'user_openid' => $this->openid,
            'user_phone' => '13900139001',
            'refund_reason' => '[全额退款] 另一张卡的历史申请',
            'refund_amount' => 99.00,
            'status' => 'rejected',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $response = $this->getRefundPage();
        $html = $this->responseBody($response);

        self::assertSame(200, $this->responseStatus($response));
        self::assertStringContainsString('id="voucherRefundForm"', $html, '带码进入必须渲染这张券的申请表');
        self::assertStringContainsString('name="voucher_code" value="' . $this->voucherCode . '"', $html, '表单必须回填当前凭证码');
        self::assertStringContainsString('确认提交退款申请', $html);
        self::assertStringNotContainsString('先从订单里选一个', $html, '不得退化成空选页');
        self::assertStringContainsString('已拒绝', $html, '历史申请仍应作为只读记录渲染');
    }

    public function testGetFailedRefundWithRefundNumberRequiresSupportAndNoResubmit(): void
    {
        $voucherId = $this->seedVoucher();
        $this->seedFailedRefund($voucherId, 'RF' . date('YmdHis') . bin2hex(random_bytes(4)));

        $html = $this->responseBody($this->getRefundPage());

        self::assertStringNotContainsString('id="voucherRefundForm"', $html);
        self::assertStringContainsString('原退款单需要人工核对，请勿重复提交', $html);
        self::assertStringContainsString('去“我的”查看客服联系方式', $html);
        self::assertStringNotContainsString('下方重新提交', $html);
    }

    public function testGetFailedRefundWithoutRefundNumberAllowsSingleResubmitAction(): void
    {
        $voucherId = $this->seedVoucher();
        $this->seedFailedRefund($voucherId, null);

        $html = $this->responseBody($this->getRefundPage());

        self::assertStringContainsString('原退款单未进入处理，可在下方重新提交', $html);
        self::assertStringContainsString('id="voucherRefundForm"', $html);
        self::assertStringNotContainsString('去“我的”查看客服联系方式', $html);
        self::assertSame(1, substr_count($html, 'id="submitBtn"'), 'failed 无退款号状态只保留表单主操作');
    }

    public function testPostSuccessTransitionsVoucherAndPersistsRefundRow(): void
    {
        $this->seedVoucher(['price' => 138.00, 'user_phone' => '13900139000']);

        $reason = str_repeat('十', 10);
        $result = $this->postRefund(['refund_reason' => $reason]);

        self::assertTrue($result['json']['success'], (string) ($result['json']['message'] ?? ''));

        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE voucher_code = ?', [$this->voucherCode]);
        self::assertSame(VoucherStatus::REFUNDING, $voucher['status'], '提交成功后券须联动为 refunding');

        $refund = $this->db->getRow(
            'SELECT voucher_code, user_openid, user_phone, refund_reason, refund_amount, status
             FROM wx_refund_requests WHERE voucher_code = ?',
            [$this->voucherCode]
        );
        self::assertIsArray($refund);
        self::assertSame($this->openid, $refund['user_openid']);
        self::assertSame('13900139000', $refund['user_phone']);
        self::assertSame('pending', $refund['status']);
        self::assertSame(138.00, (float) $refund['refund_amount'], '全额退款金额 = 券价');
        self::assertSame('[全额退款] ' . $reason, $refund['refund_reason']);
    }

    public function testPostDuplicateSubmissionIsRejectedIdempotently(): void
    {
        $this->seedVoucher();

        $first = $this->postRefund(['refund_reason' => str_repeat('十', 10)]);
        self::assertTrue($first['json']['success']);

        $second = $this->postRefund(['refund_reason' => str_repeat('再', 10)]);
        self::assertFalse($second['json']['success'], '重复提交必须被拒绝');

        self::assertSame(1, $this->refundRowCount(), '重复提交不得追加退款单');
        $voucher = $this->db->getRow('SELECT status FROM wx_voucher WHERE voucher_code = ?', [$this->voucherCode]);
        self::assertSame(VoucherStatus::REFUNDING, $voucher['status'], '券状态保持 refunding 不漂移');
    }

    /** @return array{status:int,json:array} */
    private function postRefund(array $overrides): array
    {
        $_GET = [];
        $_POST = array_merge([
            'csrf_token' => CsrfProtection::refreshToken(),
            'voucher_code' => $this->voucherCode,
            'refund_type' => 'full',
            'refund_reason' => '',
        ], $overrides);
        $_SESSION['OPENID'] = $this->openid;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/voucher/refund';
        // 微信 UA：VoucherControllerTrait::getUserIdentity 仅在 is_wechat 下走 openid 主体
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $_SERVER['REMOTE_ADDR'] = '10.90.' . random_int(1, 254) . '.' . random_int(1, 254);
        $this->resetEnvDetectorCache();

        $controller = new VoucherRefundController(new Request());
        $response = $controller->request([]);

        return $this->extractJsonResponse($response);
    }

    /** @return array{status:int,json:array} */
    private function extractJsonResponse(Response $response): array
    {
        $ref = new ReflectionClass($response);
        $status = (int) wxc_test_accessible($ref->getProperty('statusCode'))->getValue($response);
        $json = json_decode((string) wxc_test_accessible($ref->getProperty('content'))->getValue($response), true);
        self::assertIsArray($json, 'POST /voucher/refund 必须返回 JSON');

        return ['status' => $status, 'json' => $json];
    }

    private function seedVoucher(array $overrides = []): int
    {
        // Auth::isActiveSessionOpenId 要求 openid 在 wx_users 且未注销
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => date('Y-m-d H:i:s'),
            'last_visit_time' => date('Y-m-d H:i:s'),
        ]);

        $row = array_merge([
            'voucher_code' => $this->voucherCode,
            'user_openid' => $this->openid,
            'user_phone' => '13900139000',
            'plan_type' => 'standard',
            'price' => 99.00,
            'status' => VoucherStatus::PENDING,
            'source' => 'buy',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 30 * 86400),
        ], $overrides);

        return (int) $this->db->insert('wx_voucher', $row);
    }

    private function seedFailedRefund(int $voucherId, ?string $refundNo): void
    {
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => $this->voucherCode,
            'user_openid' => $this->openid,
            'user_phone' => '13900139000',
            'refund_reason' => '[全额退款] 测试失败退款单',
            'refund_amount' => 99.00,
            'status' => 'failed',
            'refund_no' => $refundNo,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function getRefundPage(): Response
    {
        $_SESSION['OPENID'] = $this->openid;
        $_GET = ['voucher_code' => $this->voucherCode];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/voucher/refund?voucher_code=' . rawurlencode($this->voucherCode);
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();
        return (new VoucherRefundController(new Request()))->request([]);
    }

    private function responseStatus(Response $response): int
    {
        return (int) wxc_test_accessible((new ReflectionClass($response))->getProperty('statusCode'))->getValue($response);
    }

    private function responseBody(Response $response): string
    {
        return (string) wxc_test_accessible((new ReflectionClass($response))->getProperty('content'))->getValue($response);
    }

    private function refundRowCount(): int
    {
        $row = $this->db->getRow(
            'SELECT COUNT(*) AS c FROM wx_refund_requests WHERE voucher_code = ?',
            [$this->voucherCode]
        );
        return (int) ($row['c'] ?? -1);
    }

    private function cleanupRecords(): void
    {
        $this->db->executeTestSql('DELETE FROM wx_refund_requests WHERE voucher_code = ?', [$this->voucherCode]);
        $this->db->executeTestSql('DELETE FROM wx_refund_requests WHERE user_openid = ?', [$this->openid]);
        $this->db->executeTestSql('DELETE FROM wx_voucher WHERE user_openid = ?', [$this->openid]);
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
    }

    private function clearRateLimitFiles(): void
    {
        foreach (glob(wxc_test_rate_limit_dir() . '*.txt') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function resetEnvDetectorCache(): void
    {
        $ref = new ReflectionClass(EnvDetector::class);
        $prop = wxc_test_accessible($ref->getProperty('cached'));
        $prop->setValue(null, null);
    }
}

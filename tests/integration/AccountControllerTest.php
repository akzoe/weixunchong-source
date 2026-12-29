<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/AccountController.php';

final class AccountControllerTest extends IntegrationTestCase
{
    private string $suffix;
    private string $openid;
    private string $voucherCode;
    private string $orderNumber;
    private string $phone;
    private string $requestIp;
    private AccountController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        $appConfig = require APP_ROOT . '/config/app.php';
        View::init($appConfig['view']);

        $this->suffix = strtoupper(bin2hex(random_bytes(4)));
        $this->openid = 'oTEST_ACCDEL_' . $this->suffix;
        $this->voucherCode = 'XC' . substr($this->suffix, 0, 8);
        $this->orderNumber = 'TEST_ACCDEL_' . $this->suffix;
        $this->phone = '139' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $this->requestIp = '10.0.0.' . (string) random_int(2, 250);

        $this->cleanupRecords();
        $this->bootRequestContext();
        $this->seedDeletableAccount();

        $this->controller = new AccountController(new Request());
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

        parent::tearDown();
    }

    public function testSubmitDeleteClearsSensitiveDataAndLogsUserOut(): void
    {
        $this->db->update('wx_users', ['admin_role' => 'admin'], 'openid = ?', [$this->openid]);

        $response = $this->controller->submitDelete();
        $payload = $this->extractJsonResponse($response);

        self::assertSame(200, $payload['status']);
        self::assertTrue($payload['json']['success'] ?? false);
        self::assertSame('账号已注销', $payload['json']['msg'] ?? null);
        self::assertSame([], $_SESSION);
        self::assertNull($_SESSION['OPENID'] ?? null);

        $user = $this->db->getRow('SELECT username, avatar_url, admin_role FROM wx_users WHERE openid = ?', [$this->openid]);
        self::assertIsArray($user);
        self::assertSame('已注销', $user['username']);
        self::assertSame('', $user['avatar_url']);
        self::assertSame('', (string) ($user['admin_role'] ?? ''));

        $intent = $this->db->getRow(
            'SELECT phone FROM wx_payment_intents WHERE out_trade_no = ?',
            [$this->paymentIntentOrderNumber()]
        );
        self::assertIsArray($intent);
        self::assertSame($this->phone, (string) ($intent['phone'] ?? null));

        $drafts = $this->db->getAll(
            'SELECT status, data, preview_image FROM wx_drafts WHERE user_openid = ? ORDER BY id ASC',
            [$this->openid]
        );
        self::assertCount(2, $drafts);
        self::assertSame(['deleted', 'deleted'], array_column($drafts, 'status'));
        self::assertSame(['{}', '{}'], array_column($drafts, 'data'));
        self::assertSame([null, null], array_column($drafts, 'preview_image'));

        $refund = $this->db->getRow(
            'SELECT refund_reason, user_phone FROM wx_refund_requests WHERE user_openid = ? AND voucher_code = ?',
            [$this->openid, $this->voucherCode]
        );
        self::assertIsArray($refund);
        self::assertSame('', (string) ($refund['refund_reason'] ?? null));
        self::assertSame('', (string) ($refund['user_phone'] ?? null));

        $pendingCount = $this->db->getRow(
            'SELECT COUNT(*) AS c FROM wx_pending_vouchers WHERE openid = ?',
            [$this->openid]
        );
        self::assertSame(0, (int) ($pendingCount['c'] ?? -1));
        $processedAudit = $this->db->getRow(
            'SELECT openid, status, callback_data FROM wx_pending_vouchers WHERE transaction_id = ?',
            ['TEST_ACCDEL_TXN_' . $this->suffix]
        );
        self::assertIsArray($processedAudit);
        self::assertSame('processed', (string) ($processedAudit['status'] ?? ''));
        self::assertSame('', (string) ($processedAudit['openid'] ?? ''));
        $processedCallback = json_decode((string) ($processedAudit['callback_data'] ?? ''), true);
        self::assertSame('', (string) ($processedCallback['openid'] ?? ''));

        $smsCount = $this->db->getRow(
            'SELECT COUNT(*) AS c FROM wx_sms_verifications WHERE request_openid = ?',
            [$this->openid]
        );
        self::assertSame(0, (int) ($smsCount['c'] ?? -1));

        $order = $this->db->getRow(
            'SELECT pay_name, pay_number, pay_petname, pay_pettype, pay_petsex, pay_petsize, pay_photos, pay_losttime, pay_lostarea, pay_district, pay_lostlocation, ai_polished_text, ai_polish_status, aftersales_contact_phone, aftersales_description, aftersales_issue_type, aftersales_request FROM wx_submitted_info WHERE order_number = ?',
            [$this->orderNumber]
        );
        self::assertIsArray($order);
        self::assertSame('', $order['pay_name']);
        self::assertSame('', $order['pay_number']);
        self::assertSame('', $order['pay_petname']);
        self::assertSame('', $order['pay_pettype']);
        self::assertSame('', $order['pay_petsex']);
        self::assertSame('', $order['pay_petsize']);
        self::assertSame('', $order['pay_photos']);
        self::assertSame('', $order['pay_losttime']);
        self::assertSame('', $order['pay_lostarea']);
        self::assertSame('', $order['pay_district']);
        self::assertSame('', $order['pay_lostlocation']);
        self::assertNull($order['ai_polished_text']);
        self::assertNull($order['ai_polish_status']);
        self::assertNull($order['aftersales_contact_phone']);
        self::assertNull($order['aftersales_description']);
        self::assertNull($order['aftersales_issue_type']);
        self::assertNull($order['aftersales_request']);

        $voucher = $this->db->getRow('SELECT user_phone, phone_bound_openid, phone_bound_at, claim_token_hash FROM wx_voucher WHERE voucher_code = ?', [$this->voucherCode]);
        self::assertSame('', (string) ($voucher['user_phone'] ?? null));
        self::assertNull($voucher['phone_bound_openid']);
        self::assertNull($voucher['phone_bound_at']);
        self::assertNull($voucher['claim_token_hash']);

        $phoneOnlyVoucher = $this->db->getRow('SELECT user_phone, phone_bound_openid, claim_token_hash FROM wx_voucher WHERE voucher_code = ?', [$this->phoneOnlyVoucherCode()]);
        self::assertIsArray($phoneOnlyVoucher);
        self::assertSame('', (string) ($phoneOnlyVoucher['user_phone'] ?? null));
        self::assertNull($phoneOnlyVoucher['phone_bound_openid']);
        self::assertNull($phoneOnlyVoucher['claim_token_hash']);

        $phoneOnlyRefund = $this->db->getRow('SELECT refund_reason, user_phone FROM wx_refund_requests WHERE voucher_code = ?', [$this->phoneOnlyVoucherCode()]);
        self::assertIsArray($phoneOnlyRefund);
        self::assertSame('', (string) ($phoneOnlyRefund['refund_reason'] ?? null));
        self::assertSame('', (string) ($phoneOnlyRefund['user_phone'] ?? null));

        $phoneOnlyPending = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_pending_vouchers WHERE out_trade_no = ?', ['TEST_ACCDEL_PHONE_OUT_' . $this->suffix]);
        self::assertSame(1, (int) ($phoneOnlyPending['c'] ?? -1));

        $phoneSms = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_sms_verifications WHERE phone = ?', [$this->phone]);
        self::assertSame(0, (int) ($phoneSms['c'] ?? -1));
    }

    public function testDeletionReadinessReflectsRuntimeBlockersInSubmitPriority(): void
    {
        $lifecycle = new AccountTerminationLifecycle($this->db);

        $ready = $lifecycle->preflight($this->openid);
        self::assertSame('ready', $ready->state());

        $this->db->update('wx_submitted_info', ['order_state' => 'USING'], 'order_number = ?', [$this->orderNumber]);
        $orderBlocked = $lifecycle->preflight($this->openid);
        self::assertSame('blocked', $orderBlocked->state());
        self::assertSame('/app/orders', $orderBlocked->fixUrl());

        $this->db->update('wx_voucher', ['status' => 'pending'], 'voucher_code = ?', [$this->voucherCode]);
        $voucherBlocked = $lifecycle->preflight($this->openid);
        self::assertSame('blocked', $voucherBlocked->state());
        self::assertSame('/app/orders?status=pending_use', $voucherBlocked->fixUrl());
    }

    public function testSubmitDeleteRechecksAndPrefersPendingVoucherBlocker(): void
    {
        $this->db->update('wx_submitted_info', ['order_state' => 'USING'], 'order_number = ?', [$this->orderNumber]);
        $this->db->update('wx_voucher', ['status' => 'pending'], 'voucher_code = ?', [$this->voucherCode]);

        $payload = $this->extractJsonResponse($this->controller->submitDelete());

        self::assertSame(422, $payload['status']);
        self::assertFalse($payload['json']['success'] ?? true);
        self::assertSame('/app/orders?status=pending_use', $payload['json']['fix_url'] ?? null);
        self::assertSame('前往待填写凭证', $payload['json']['fix_label'] ?? null);
        self::assertSame($this->openid, $_SESSION['OPENID'] ?? null);

        $user = $this->db->getRow('SELECT username FROM wx_users WHERE openid = ?', [$this->openid]);
        self::assertSame('待注销用户', $user['username'] ?? null);
    }

    public function testUnresolvedOwnedPaymentIntentHasSingleSupportRepairEntry(): void
    {
        $this->db->update(
            'wx_payment_intents',
            ['owner_openid' => $this->openid],
            'out_trade_no = ?',
            [$this->paymentIntentOrderNumber()]
        );

        $result = (new AccountTerminationLifecycle($this->db))->preflight($this->openid);

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user#account-menu-support', $result->fixUrl());
        self::assertSame('联系支持', $result->toPresentation()['fix_label']);
    }

    public function testSettingsShowsDashboardEntryForAdminUserOnly(): void
    {
        $this->bootSettingsContext();
        $normalController = new AccountController(new Request());
        $normalHtml = $this->extractHtmlResponse($normalController->settings());

        self::assertStringNotContainsString('class="flow-kicker"', $normalHtml);
        self::assertStringContainsString('data-od-id="account-order-grids"', $normalHtml);
        self::assertStringContainsString('>我的订单</h2>', $normalHtml);
        self::assertStringContainsString('class="weui-grids"', $normalHtml);
        self::assertStringContainsString('>全部</p>', $normalHtml);
        self::assertStringContainsString('>待处理</p>', $normalHtml);
        self::assertStringContainsString('>进行中</p>', $normalHtml);
        self::assertStringContainsString('>已完成</p>', $normalHtml);
        self::assertStringNotContainsString('data-od-id="account-records-entry"', $normalHtml);
        self::assertStringNotContainsString('>订单</p>', $normalHtml);
        self::assertStringContainsString('>素材</p>', $normalHtml);
        self::assertStringNotContainsString('订单与凭证', $normalHtml);
        self::assertStringContainsString('data-od-id="account-menu-support"', $normalHtml);
        self::assertStringContainsString('>帮助与支持</h2>', $normalHtml);
        self::assertStringContainsString('data-od-id="account-menu-information"', $normalHtml);
        self::assertStringContainsString('>协议与合规</span>', $normalHtml);
        self::assertStringContainsString('>联系我们</span>', $normalHtml);
        self::assertStringContainsString('data-od-id="account-contact-us"', $normalHtml);
        self::assertStringContainsString('data-od-id="account-security"', $normalHtml);
        self::assertStringContainsString('>账户与安全</h2>', $normalHtml);
        self::assertStringNotContainsString('客服联系方式暂不可用', $normalHtml);
        self::assertStringContainsString('weui-avatar-circle', $normalHtml);
        self::assertStringNotContainsString('weui-badge', $normalHtml);
        self::assertStringNotContainsString('账户状态摘要', $normalHtml);
        self::assertStringNotContainsString('处理待办事项', $normalHtml);
        self::assertStringNotContainsString('/app/admin/index.php', $normalHtml);

        $this->db->update('wx_users', ['admin_role' => 'admin'], 'openid = ?', [$this->openid]);

        $this->bootSettingsContext();
        $adminController = new AccountController(new Request());
        $adminHtml = $this->extractHtmlResponse($adminController->settings());

        self::assertStringContainsString('管理后台', $adminHtml);
        self::assertStringContainsString('/app/admin/index.php', $adminHtml);
        self::assertMatchesRegularExpression('/<p class="weui-footer__text">\s*<a href="\\/app\\/admin\\/index\\.php">管理后台<\\/a>\s*<\\/p>/', $adminHtml);
        self::assertStringNotContainsString('class="weui-footer__link"', $adminHtml);
        self::assertDoesNotMatchRegularExpression('/<a class="weui-cell weui-cell_access"\s+href="\\/app\\/admin\\/index\\.php"/', $adminHtml);
    }

    public function testSettingsRendersRefreshOnlyRecoveryWhenProjectionPrepareFails(): void
    {
        $connectionProperty = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('conn'));
        if (PHP_VERSION_ID < 80100) {
            $connectionProperty->setAccessible(true);
        }
        $realConnection = $connectionProperty->getValue($this->db);
        $failingConnection = new class($realConnection) {
            /** @var mysqli */
            private $connection;
            public int $projectionPrepareAttempts = 0;
            public string $projectionPrepareError = '';

            public function __construct($connection)
            {
                $this->connection = $connection;
            }

            public function ping(): bool
            {
                return (bool) $this->connection->ping();
            }

            public function prepare($sql)
            {
                if (strpos((string) $sql, 'SELECT order_number, order_state, order_msg') === false) {
                    return $this->connection->prepare($sql);
                }

                $this->projectionPrepareAttempts++;
                $driver = new mysqli_driver();
                $previousReportMode = $driver->report_mode;
                mysqli_report(MYSQLI_REPORT_OFF);
                try {
                    $statement = $this->connection->prepare(
                        'SELECT missing_account_projection_column FROM wx_submitted_info'
                    );
                    $this->projectionPrepareError = (string) $this->connection->error;
                    return $statement;
                } finally {
                    mysqli_report($previousReportMode);
                }
            }

            public function __get(string $name)
            {
                return $this->connection->{$name};
            }
        };

        $connectionProperty->setValue($this->db, $failingConnection);
        $this->bootSettingsContext();
        $_SESSION['_last_user_check'] = time();

        try {
            $html = $this->extractHtmlResponse((new AccountController(new Request()))->settings());
        } finally {
            $connectionProperty->setValue($this->db, $realConnection);
        }

        self::assertSame(1, $failingConnection->projectionPrepareAttempts);
        self::assertStringContainsString('missing_account_projection_column', $failingConnection->projectionPrepareError);
        self::assertSame(1, substr_count($html, 'data-od-id="account-primary-action"'));
        self::assertStringContainsString('href="/app/user"', $html);
        self::assertStringContainsString('>刷新账户记录</span>', $html);
        self::assertSame(1, substr_count($html, 'role="alert"'));
        self::assertStringContainsString('账户记录暂时无法加载，请刷新后重试。', $html);
        self::assertStringNotContainsString('class="weui-media-box__desc account-action-description"', $html);
        self::assertStringNotContainsString('>制作寻宠启事</h2>', $html);
    }

    private function bootRequestContext(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/user/delete';
        $_SERVER['REMOTE_ADDR'] = $this->requestIp;
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = 'off';
        $_SESSION = [];

        $_SESSION['OPENID'] = $this->openid;
        $_SESSION['USER_ID'] = 0;
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
    }

    private function bootSettingsContext(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/user';
        $_SERVER['REMOTE_ADDR'] = $this->requestIp;
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = 'off';
        $_SESSION = [];

        $_SESSION['OPENID'] = $this->openid;
        $_SESSION['USER_ID'] = 0;
    }

    private function seedDeletableAccount(): void
    {
        $now = date('Y-m-d H:i:s');
        $userId = $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '待注销用户',
            'avatar_url' => 'https://example.com/avatar.png',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $_SESSION['USER_ID'] = (int) $userId;

        $voucherId = $this->db->insert('wx_voucher', [
            'voucher_code' => $this->voucherCode,
            'user_openid' => $this->openid,
            'user_phone' => $this->phone,
            'plan_type' => 'standard',
            'price' => 138.00,
            'status' => 'used',
            'wx_transaction_id' => 'TXN_ACCDEL_' . $this->suffix,
            'out_trade_no' => 'OUT_ACCDEL_' . $this->suffix,
            'phone_bound_openid' => $this->openid,
            'phone_bound_at' => $now,
            'claim_token_hash' => hash('sha256', 'claim-' . $this->suffix),
            'purchase_time' => $now,
            'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);

        $this->db->insert('wx_submitted_info', [
            'order_number' => $this->orderNumber,
            'openid' => $this->openid,
            'pay_name' => '张三',
            'pay_number' => $this->phone,
            'pay_species' => 'cat',
            'pay_pettype' => '橘猫',
            'pay_petsex' => '妹妹',
            'pay_petsize' => '中等',
            'pay_petname' => '咪咪',
            'pay_losttime' => '2026-05-01 10:00',
            'pay_lostarea' => '广东省 深圳市 南山区',
            'pay_district' => '南山区',
            'pay_lostlocation' => '测试地点',
            'pay_photos' => '["/test.jpg"]',
            'pay_plan' => 138.00,
            'pay_furcolor' => '橘白',
            'ai_polished_text' => '张三的咪咪在测试地点走失，请帮忙留意。',
            'ai_polish_status' => 'done',
            'aftersales_issue_type' => '联系不到客服',
            'aftersales_contact_phone' => '13900139002',
            'aftersales_description' => '请尽快联系我',
            'aftersales_request' => '尽快联系',
            'submit_time' => $now,
            'order_state' => 'FINISHED',
        ]);

        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => $this->voucherCode,
            'user_openid' => $this->openid,
            'user_phone' => $this->phone,
            'refund_reason' => '测试退款原因',
            'refund_amount' => 138.00,
            'status' => 'pending',
        ]);

        $this->db->insert('wx_pending_vouchers', [
            'transaction_id' => 'TEST_ACCDEL_TXN_' . $this->suffix,
            'out_trade_no' => 'TEST_ACCDEL_OUT_' . $this->suffix,
            'openid' => $this->openid,
            'amount' => 138.00,
            'source' => 'wechat_pay',
            'callback_data' => json_encode(['openid' => $this->openid], JSON_UNESCAPED_UNICODE),
            'status' => 'processed',
        ]);

        $phoneOnlyVoucherId = $this->db->insert('wx_voucher', [
            'voucher_code' => $this->phoneOnlyVoucherCode(),
            'user_openid' => '',
            'user_phone' => $this->phone,
            'plan_type' => 'standard',
            'price' => 138.00,
            'status' => 'used',
            'wx_transaction_id' => 'TEST_ACCDEL_PHONE_TXN_' . $this->suffix,
            'out_trade_no' => 'TEST_ACCDEL_PHONE_OUT_' . $this->suffix,
            'phone_bound_openid' => $this->openid,
            'phone_bound_at' => $now,
            'claim_token_hash' => hash('sha256', 'phone-only-' . $this->suffix),
            'purchase_time' => $now,
            'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);

        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $phoneOnlyVoucherId,
            'voucher_code' => $this->phoneOnlyVoucherCode(),
            'user_openid' => '',
            'user_phone' => $this->phone,
            'refund_reason' => 'phone-only 退款原因',
            'refund_amount' => 138.00,
            'status' => 'failed',
        ]);

        $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $this->paymentIntentOrderNumber(),
            'channel' => 'alipay',
            'amount' => 138.00,
            'plan_type' => 'standard',
            'phone' => $this->phone,
            'status' => 'created',
        ]);

        $this->db->insert('wx_pending_vouchers', [
            'transaction_id' => 'TEST_ACCDEL_PHONE_TXN_' . $this->suffix,
            'out_trade_no' => 'TEST_ACCDEL_PHONE_OUT_' . $this->suffix,
            'openid' => '',
            'amount' => 138.00,
            'source' => 'alipay',
            'callback_data' => json_encode(['user_phone' => $this->phone], JSON_UNESCAPED_UNICODE),
            'status' => 'failed',
        ]);

        $this->db->insert('wx_sms_verifications', [
            'phone' => $this->phone,
            'code_hash' => hash('sha256', '123456'),
            'purpose' => 'order_bind_verification',
            'attempts' => 1,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+5 minutes')),
            'request_ip' => $this->requestIp,
            'request_openid' => $this->openid,
        ]);

        $this->db->insert('wx_drafts', [
            'user_openid' => $this->openid,
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => json_encode(['pet_name' => '咪咪', 'contact_phone' => $this->phone], JSON_UNESCAPED_UNICODE),
            'preview_image' => '/uploads/drafts/cat.jpg',
            'status' => 'active',
        ]);

        $this->db->insert('wx_drafts', [
            'user_openid' => $this->openid,
            'pet_type' => 'dog',
            'template_id' => 'default',
            'data' => json_encode(['pet_name' => '旺财'], JSON_UNESCAPED_UNICODE),
            'preview_image' => '/uploads/drafts/dog.jpg',
            'status' => 'converted',
        ]);
    }

    private function cleanupRecords(): void
    {
        $like = 'TEST_ACCDEL_%';
        $this->db->executeTestSql('DELETE FROM wx_refund_requests WHERE voucher_code LIKE ? OR voucher_code = ? OR user_openid = ?', [$like, $this->phoneOnlyVoucherCode(), $this->openid ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_pending_vouchers WHERE transaction_id LIKE ? OR out_trade_no LIKE ? OR openid = ?', [$like, $like, $this->openid ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_sms_verifications WHERE request_openid = ? OR phone = ?', [$this->openid ?? '', $this->phone ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number LIKE ? OR openid = ?', [$like, $this->openid ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_voucher WHERE voucher_code LIKE ? OR voucher_code = ? OR user_openid = ?', [$like, $this->phoneOnlyVoucherCode(), $this->openid ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_drafts WHERE user_openid = ?', [$this->openid ?? '']);
        $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$this->paymentIntentOrderNumber()]);
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid ?? '']);
    }

    private function extractJsonResponse(Response $response): array
    {
        $ref = new ReflectionClass($response);

        $statusProperty = wxc_test_accessible($ref->getProperty('statusCode'));
        $contentProperty = wxc_test_accessible($ref->getProperty('content'));

        $status = (int) $statusProperty->getValue($response);
        $content = (string) $contentProperty->getValue($response);
        $json = json_decode($content, true);

        self::assertIsArray($json, 'Response content should be valid JSON');

        return ['status' => $status, 'json' => $json];
    }

    private function paymentIntentOrderNumber(): string
    {
        return 'TEST_ACCDEL_INTENT_' . $this->suffix;
    }

    private function phoneOnlyVoucherCode(): string
    {
        return 'XP' . substr($this->suffix ?? '00000000', 0, 8);
    }

    private function extractHtmlResponse(Response $response): string
    {
        $ref = new ReflectionClass($response);
        $contentProperty = wxc_test_accessible($ref->getProperty('content'));
        return (string) $contentProperty->getValue($response);
    }
}

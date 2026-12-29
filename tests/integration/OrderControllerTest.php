<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/OrderController.php';
require_once __DIR__ . '/../../controllers/PosterController.php';

/**
 * OrderController 回归测试：auth 路径断言。
 *
 * 2026-04-24 carry-over bug fix: syncStatus() 是 POST JSON 接口但原来误用
 * requireAuthRedirect() → 未登录返回 302 HTML 而非 401 JSON，前端 AJAX
 * 会解析失败。本测试锁定修复后正确语义。
 */
final class OrderControllerTest extends IntegrationTestCase
{
    private OrderController $controller;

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
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        // 关闭 DEBUG 自动登录：Auth::ensureDebugSession 用 Config::isProduction() 把关，
        // 而 isProduction() 取 ENV（非 SERVER_NAME）。故显式 ENV=production 让其拒绝注入
        // TEST_OPENID，getOpenId 返 null，触达 requireAuthJson 的 401 分支。
        // （未登录语义不再依赖本地 .env.php.test 的 DEBUG_AUTO_LOGIN 取值。）
        $_SERVER['SERVER_NAME'] = 'weixunchong.com';
        EnvConfig::override('ENV', 'production');
        $this->resetConfigCache();

        $this->controller = new OrderController(new Request());
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeTestSql(
                "DELETE FROM wx_order_status WHERE order_number IN (SELECT order_number FROM wx_submitted_info WHERE openid LIKE 'test_openid_%')"
            );
            $this->db->executeTestSql("DELETE FROM wx_submitted_info WHERE openid LIKE 'test_openid_%'");
            $this->db->executeTestSql("DELETE FROM wx_users WHERE openid LIKE 'test_openid_%'");
        }

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }
        parent::tearDown();
    }

    /**
     * 修复核心断言：未登录 POST → 401 JSON（非 302 HTML redirect）。
     * CSRF 先通过，才能抵达 auth 检查；这样确保断言击中的是 auth 路径。
     */
    public function testSyncStatusWithoutLoginReturnsJsonUnauthorized(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['order_number'] = 'ORDER_DUMMY_NOT_REACHED';
        // 有意不设置 $_SESSION['OPENID']

        $response = $this->controller->syncStatus();
        $payload = $this->extractJsonResponse($response);

        self::assertSame(401, $payload['status'], 'syncStatus 未登录应返 401 而非 302');
        self::assertFalse($payload['json']['success'] ?? true);
        self::assertSame('请先登录', $payload['json']['message'] ?? null);
    }

    public function testSyncStatusPersistsExpiredUsingOrderAsFinished(): void
    {
        [$openid, $orderNumber] = $this->seedPaidOrder(time() - 4 * 86400, 3, 'USING');

        $payload = $this->syncOrder($openid, $orderNumber);
        $stored = $this->db->getRow(
            'SELECT order_state, order_msg FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $openid]
        );

        self::assertTrue($payload['json']['success'] ?? false);
        self::assertSame('FINISHED', $stored['order_state'] ?? null);
        self::assertSame('已完成', $stored['order_msg'] ?? null);
    }

    public function testSyncStatusReplayIsIdempotent(): void
    {
        [$openid, $orderNumber] = $this->seedPaidOrder(time() - 4 * 86400, 3, 'USING');

        $first = $this->syncOrder($openid, $orderNumber);
        $afterFirst = $this->db->getRow(
            'SELECT order_state, order_msg, pay_time_stamp FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $openid]
        );
        $second = $this->syncOrder($openid, $orderNumber);
        $afterSecond = $this->db->getRow(
            'SELECT order_state, order_msg, pay_time_stamp FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $openid]
        );
        $statusRows = $this->db->getRow(
            'SELECT COUNT(*) AS row_count FROM wx_order_status WHERE order_number = ?',
            [$orderNumber]
        );

        self::assertTrue($first['json']['success'] ?? false);
        self::assertTrue($second['json']['success'] ?? false);
        self::assertSame($afterFirst, $afterSecond);
        self::assertSame(1, (int)($statusRows['row_count'] ?? 0));
    }

    public function testSyncStatusForAnotherAccountDoesNotWriteAndReturnsFailure(): void
    {
        [$ownerOpenid, $orderNumber] = $this->seedPaidOrder(time() - 4 * 86400, 3, 'USING');
        $otherOpenid = 'test_openid_' . bin2hex(random_bytes(8));
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $otherOpenid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $before = $this->db->getRow(
            'SELECT order_state, order_msg FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $ownerOpenid]
        );

        $payload = $this->syncOrder($otherOpenid, $orderNumber);
        $after = $this->db->getRow(
            'SELECT order_state, order_msg FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
            [$orderNumber, $ownerOpenid]
        );
        $statusRow = $this->db->getRow(
            'SELECT order_number FROM wx_order_status WHERE order_number = ?',
            [$orderNumber]
        );

        self::assertFalse($payload['json']['success'] ?? true);
        self::assertSame('订单不存在', $payload['json']['msg'] ?? null);
        self::assertSame($before, $after);
        self::assertNull($statusRow);
    }

    /**
     * T-001: 订单详情页交付区 CTA 应对所有付费订单渲染（不论 order_number 格式）
     */
    public function testDetailDeliveryCtaRendersForPaidOrders(): void
    {
        $openid = 'test_openid_' . bin2hex(random_bytes(8));
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => date('Y-m-d H:i:s'),
            'last_visit_time' => date('Y-m-d H:i:s'),
        ]);

        $this->db->insert('wx_submitted_info', [
            'order_number' => $orderNumber,
            'openid' => $openid,
            'pay_time_stamp' => time(),
            'vip_days' => 7,
            'pay_plan' => 198.00,
            'pay_petname' => '测试宠物',
            'pay_number' => '13800138000',
            'pay_species' => 'dog',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => 'SUCCESS',
            'order_state' => 'USING'
        ]);

        $_SESSION['OPENID'] = $openid;
        $_GET['order_number'] = $orderNumber;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/order?order_number=' . $orderNumber;
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();
        $this->controller = new OrderController(new Request());

        $response = $this->controller->detail();
        $html = $this->extractHtmlResponse($response);

        self::assertStringContainsString('素材交付', $html, '付费订单应显示逐项素材交付区');
        self::assertStringContainsString('公开寻宠页', $html, '应显示公开寻宠页交付项');
        self::assertStringContainsString('A4 海报', $html, '应显示 A4 海报交付项');
        self::assertStringContainsString('朋友圈创意', $html, '应显示朋友圈创意交付项');
        self::assertStringContainsString('生成中', $html, '刚付款的未完成素材不得伪装成可用链接');
    }

    public function testFinishedOrderHidesDeliveryLinksThatPublicTargetsReject(): void
    {
        [$openid, $orderNumber] = $this->seedPaidOrder(time() - 4 * 86400, 3, 'FINISHED');
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('服务已到期。公开页、海报和朋友圈素材的链接已失效。', $html);
        self::assertStringContainsString('重新购买', $html);
        self::assertStringNotContainsString('href="/page/' . $orderNumber . '.html"', $html);
        self::assertStringNotContainsString('href="/haibao/a4/' . $orderNumber . '"', $html);
        self::assertStringNotContainsString('/wxpreview/' . $orderNumber . '"', $html);

        $poster = (new PosterController(new Request()))->page(['order' => $orderNumber]);
        self::assertSame(404, $this->responseStatus($poster), '详情页不可再宣传目标明确拒绝的 FINISHED 素材');
    }

    public function testEndedPyqBenefitRemainsHistoricalPreviewWhileOrderIsUsing(): void
    {
        [$openid, $orderNumber] = $this->seedPaidOrder(time() - 27 * 3600, 7, 'USING', 198.00);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('https://www.weixunchong.com/wxpreview/' . $orderNumber, $html);
        self::assertMatchesRegularExpression('/朋友圈创意[\s\S]{0,180}status-done"[^>]*>可用/', $html);
        self::assertDoesNotMatchRegularExpression('/朋友圈创意[\s\S]{0,180}status-processing"[^>]*>生成中/', $html);
    }

    public function testVoucherRedeemedStandardOrderDoesNotLookLikeProviderPayment(): void
    {
        $redeemedAt = time() - 120;
        [$openid, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => $redeemedAt,
            'submit_time' => date('Y-m-d H:i:s', $redeemedAt),
            'pay_time' => date('Y-m-d H:i:s', $redeemedAt),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '雪球',
            'pay_name' => '张三',
            'pay_number' => '13800138000',
            'pay_species' => 'CAT',
            'pay_pettype' => '布偶猫',
            'pay_furcolor' => '白色',
            'pay_petsex' => '母',
            'pay_petsize' => '小型',
            'pay_photos' => json_encode(['https://cdn.example.test/xueqiu.jpg'], JSON_UNESCAPED_SLASHES),
            'pay_content' => '左耳有缺口',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '卡券核销',
            'order_state' => 'USING',
        ]);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringNotContainsString('支付已确认', $html);
        self::assertStringNotContainsString('>支付金额</span>', $html);
        self::assertStringNotContainsString('>支付时间</span>', $html);
        self::assertStringNotContainsString('应付 ¥', $html);
        self::assertStringContainsString('凭证已核销', $html);
        self::assertStringContainsString(date('Y-m-d H:i:s', $redeemedAt), $html);
        self::assertStringContainsString('>服务时长</span>', $html);
        self::assertStringContainsString('3 天', $html);
        self::assertStringContainsString('>服务至</span>', $html);
        self::assertStringContainsString(date('Y-m-d H:i', $redeemedAt + 3 * 86400), $html);
        self::assertStringContainsString('刷新素材状态', $html);
    }

    public function testProviderPaidOrderStillShowsPaymentConfirmation(): void
    {
        $paidAt = time() - 180;
        [$openid, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => $paidAt,
            'submit_time' => date('Y-m-d H:i:s', $paidAt),
            'pay_time' => date('Y-m-d H:i:s', $paidAt),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '付款对照猫',
            'pay_number' => '13900139000',
            'pay_species' => 'CAT',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '微信支付',
            'order_state' => 'USING',
        ]);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('支付已确认', $html);
        self::assertStringContainsString('>支付金额</span>', $html);
        self::assertStringContainsString('¥138.00', $html);
        self::assertStringContainsString('>支付时间</span>', $html);
        self::assertStringContainsString(date('Y-m-d H:i:s', $paidAt), $html);
        self::assertStringNotContainsString('凭证已核销', $html);
        self::assertStringNotContainsString('>核销时间</span>', $html);
    }

    public function testPendingPayOrderStillWaitsForPaymentAndDoesNotUseVoucherCopy(): void
    {
        $submittedAt = time() - 60;
        [$openid, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s', $submittedAt),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '待付款猫',
            'pay_number' => '13700137000',
            'pay_species' => 'CAT',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => '',
            'trade_msg' => '',
            'order_state' => 'PENDINGPAY',
        ]);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('等待支付', $html);
        self::assertStringContainsString('继续支付', $html);
        self::assertStringContainsString('应付 ¥138.00', $html);
        self::assertStringNotContainsString('凭证已核销', $html);
        self::assertStringNotContainsString('支付已确认', $html);
        self::assertStringNotContainsString('>核销时间</span>', $html);
    }

    public function testOrderDetailRejectsOtherSubject(): void
    {
        [, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => 1710000000,
            'submit_time' => date('Y-m-d H:i:s', 1710000000),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '别人的猫',
            'pay_number' => '13600136000',
            'pay_species' => 'CAT',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '卡券核销',
            'order_state' => 'USING',
        ]);
        $otherOpenid = 'test_openid_' . bin2hex(random_bytes(8));
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $otherOpenid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);

        $_SESSION['OPENID'] = $otherOpenid;
        $_GET = ['n' => $orderNumber];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/order?n=' . $orderNumber;
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();
        $response = (new OrderController(new Request()))->detail();

        self::assertSame(302, $this->responseStatus($response));
        self::assertSame(
            '/app/public/404-cant-visit-others.html',
            $this->responseHeader($response, 'Location')
        );
    }

    public function testStandardOrderProgressCountsMatchListedStatesAndOmitsHomepageMissingEntitlements(): void
    {
        $redeemedAt = time() - 120;
        [$openid, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => $redeemedAt,
            'submit_time' => date('Y-m-d H:i:s', $redeemedAt),
            'pay_time' => date('Y-m-d H:i:s', $redeemedAt),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '雪球',
            'pay_name' => '张三',
            'pay_number' => '13800138000',
            'pay_species' => 'CAT',
            'pay_pettype' => '布偶猫',
            'pay_furcolor' => '白色',
            'pay_petsex' => '母',
            'pay_petsize' => '小型',
            'pay_photos' => json_encode(['https://cdn.example.test/xueqiu.jpg'], JSON_UNESCAPED_SLASHES),
            'pay_content' => '左耳有缺口',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '卡券核销',
            'order_state' => 'USING',
        ]);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('0 / 9 已完成 · 2 生效中', $html);
        self::assertStringContainsString('aria-label="0 / 9 已完成 · 2 生效中"', $html);
        self::assertStringContainsString('aria-valuenow="22"', $html);
        self::assertStringContainsString('优先审核', $html);
        self::assertStringContainsString('订单进度', $html);
        self::assertStringNotContainsString('0 / 12 已完成', $html);
        self::assertStringNotContainsString('同城微信朋友圈群发', $html);
        self::assertStringNotContainsString('朋友圈创意', $html);
        self::assertStringNotContainsString('提交头条搜索(抖音)收录', $html);
        self::assertStringNotContainsString('头条搜索(抖音)排名优化', $html);
        self::assertStringContainsString('>品种</span>', $html);
        self::assertStringContainsString('布偶猫', $html);
        self::assertStringContainsString('>毛色</span>', $html);
        self::assertStringContainsString('白色', $html);
        self::assertStringContainsString('>性别</span>', $html);
        self::assertStringContainsString('母', $html);
        self::assertStringContainsString('>体型</span>', $html);
        self::assertStringContainsString('小型', $html);
        self::assertStringContainsString('>您的称呼</span>', $html);
        self::assertStringContainsString('张三', $html);
        self::assertStringContainsString('>联系电话</span>', $html);
        self::assertStringContainsString('13800138000', $html);
        self::assertStringContainsString('src="https://cdn.example.test/xueqiu.jpg"', $html);
        self::assertStringNotContainsString('支付已确认', $html);
    }

    public function testEnhancedOrderKeepsMomentsAndDouyinEntitlements(): void
    {
        $paidAt = time() - 180;
        [$openid, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => $paidAt,
            'submit_time' => date('Y-m-d H:i:s', $paidAt),
            'pay_time' => date('Y-m-d H:i:s', $paidAt),
            'vip_days' => 7,
            'pay_plan' => 198.00,
            'pay_petname' => '高级版狗',
            'pay_number' => '13900139000',
            'pay_species' => 'DOG',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '微信支付',
            'order_state' => 'USING',
        ]);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('0 / 12 已完成 · 2 生效中', $html);
        self::assertStringContainsString('同城微信朋友圈群发', $html);
        self::assertStringContainsString('朋友圈创意', $html);
        self::assertStringContainsString('提交头条搜索(抖音)收录', $html);
        self::assertStringContainsString('支付已确认', $html);
        self::assertStringContainsString('>支付金额</span>', $html);
        self::assertStringContainsString('¥198.00', $html);
    }

    public function testSnapshotOmitsEmptyPetFieldsAndPlaceholderPhotos(): void
    {
        $paidAt = time() - 180;
        [$openid, $orderNumber] = $this->seedOrder([
            'pay_time_stamp' => $paidAt,
            'submit_time' => date('Y-m-d H:i:s', $paidAt),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '只有名字',
            'pay_name' => '',
            'pay_number' => '13700137000',
            'pay_species' => 'CAT',
            'pay_pettype' => '中华田园猫',
            'pay_furcolor' => '',
            'pay_petsex' => '',
            'pay_petsize' => '',
            'pay_photos' => '[]',
            'pay_content' => '特征正文',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '支付宝',
            'order_state' => 'USING',
        ]);
        $html = $this->renderDetail($openid, $orderNumber);

        self::assertStringContainsString('>品种</span>', $html);
        self::assertStringContainsString('中华田园猫', $html);
        self::assertStringNotContainsString('>毛色</span>', $html);
        self::assertStringNotContainsString('>性别</span>', $html);
        self::assertStringNotContainsString('>体型</span>', $html);
        self::assertStringNotContainsString('>您的称呼</span>', $html);
        self::assertStringContainsString('>联系电话</span>', $html);
        self::assertStringNotContainsString('照片快照', $html);
        self::assertStringNotContainsString('alt="宠物照片"', $html);
        self::assertStringContainsString('支付已确认', $html);
    }

    /** @return array{0:string,1:string} */
    private function seedPaidOrder(int $payTimeStamp, int $vipDays, string $orderState, float $payPlan = 138.00): array
    {
        return $this->seedOrder([
            'pay_time_stamp' => $payTimeStamp,
            'submit_time' => date('Y-m-d H:i:s', $payTimeStamp),
            'vip_days' => $vipDays,
            'pay_plan' => $payPlan,
            'pay_petname' => '状态测试宠物',
            'pay_number' => '13800138000',
            'pay_species' => 'CAT',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => 'SUCCESS',
            'order_state' => $orderState,
        ]);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array{0:string,1:string}
     */
    private function seedOrder(array $overrides): array
    {
        $openid = (string) ($overrides['openid'] ?? ('test_openid_' . bin2hex(random_bytes(8))));
        unset($overrides['openid']);
        $orderNumber = (string) ($overrides['order_number'] ?? (date('YmdHis') . bin2hex(random_bytes(4))));
        unset($overrides['order_number']);
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $this->db->insert('wx_submitted_info', array_merge([
            'order_number' => $orderNumber,
            'openid' => $openid,
            'pay_time_stamp' => 0,
            'submit_time' => $now,
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '测试宠物',
            'pay_number' => '13800138000',
            'pay_species' => 'CAT',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => '',
            'order_state' => 'PENDINGPAY',
        ], $overrides));
        return [$openid, $orderNumber];
    }

    /** @return array{status:int,json:array} */
    private function syncOrder(string $openid, string $orderNumber): array
    {
        $_SESSION['OPENID'] = $openid;
        $_POST = [
            'csrf_token' => CsrfProtection::refreshToken(),
            'order_number' => $orderNumber,
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/order/sync';

        return $this->extractJsonResponse((new OrderController(new Request()))->syncStatus());
    }

    private function renderDetail(string $openid, string $orderNumber): string
    {
        $_SESSION['OPENID'] = $openid;
        $_GET = ['n' => $orderNumber];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/order?n=' . $orderNumber;
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();
        return $this->extractHtmlResponse((new OrderController(new Request()))->detail());
    }

    private function responseStatus(Response $response): int
    {
        return (int) wxc_test_accessible((new ReflectionClass($response))->getProperty('statusCode'))->getValue($response);
    }

    private function responseHeader(Response $response, string $name): string
    {
        $headers = wxc_test_accessible((new ReflectionClass($response))->getProperty('headers'))->getValue($response);
        return is_array($headers) ? (string) ($headers[$name] ?? '') : '';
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

    private function resetEnvDetectorCache(): void
    {
        $ref = new ReflectionClass(EnvDetector::class);
        $prop = wxc_test_accessible($ref->getProperty('cached'));
        $prop->setValue(null, null);
    }

    private function extractHtmlResponse(Response $response): string
    {
        $ref = new ReflectionClass($response);
        $contentProperty = wxc_test_accessible($ref->getProperty('content'));

        return (string) $contentProperty->getValue($response);
    }
}

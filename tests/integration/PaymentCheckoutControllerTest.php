<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/PaymentCheckoutController.php';
require_once __DIR__ . '/../../controllers/HomeController.php';
require_once __DIR__ . '/../../controllers/BuyController.php';
require_once __DIR__ . '/../../core/modules/OrderList/OrderListProjection.php';
require_once __DIR__ . '/../../core/modules/OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../unit/support/checkout_window_lookup.php';

/**
 * PaymentCheckoutController 集成测试
 *
 * 范围：
 *  - checkout() 的早返回分支（参数校验、重定向）
 *  - resolveActiveDraftId() 的 draft 查询规则
 *  - **Step 0 baseline (2026-04-27)**：D 类 (Input resolver) + C 类 (Resume) 核心逻辑等价性
 *    详见 tmp/20260427_140000_payment_checkout_audit.md §2 Step 0
 *  - 不测试真实支付网关交互
 *  - 不 mock provider implementation（需引入 mock 框架，留待将来）
 *
 * 约定：
 *  - 非法 agreement_token → 403
 *  - 资负载 POST 测试可能受 rate_limit 累积影响；如看到 429
 *    在全套跑中出现，应检查本轮私有测试限流目录，禁止清理持久目录
 */
final class PaymentCheckoutControllerTest extends IntegrationTestCase
{
    /** @var string[] */
    private array $seededOpenids = [];

    protected function setUp(): void
    {
        parent::setUp();
        View::init([
            'path' => APP_ROOT . '/views',
            'layout' => 'layouts/base',
        ]);
        $this->bootRequestContext('GET');
        // 清理上一轮残留的 RateLimiter 文件，避免 payment_checkout 限流 (10 req/60s)
        // 在跑 ~10 个 case 后累积触发 429（默认 IP 127.0.0.1，所有 case 共享同一 key）。
        $this->clearRateLimitFiles();
    }

    /**
     * 删除 payment_checkout 相关的 RateLimiter 文件。
     * key = 'payment_checkout_' . $userIp (见 core/Controller.php::isRateLimitExceeded)
     */
    private function clearRateLimitFiles(): void
    {
        // 清理所有 RateLimiter 文件：payment_checkout 同时对 IP 与 openid 双键限流
        // (key + '_' + ip, key + '_uid_' + md5(openid))，跨 case session 切换会落不同文件，
        // 集合套跑时仅清 IP key 不够；直接全清更稳。
        $dir = wxc_test_rate_limit_dir();
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '*.txt') ?: [] as $file) {
            @unlink($file);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->seededOpenids as $openid) {
                $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$openid]);
            }
        }
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        parent::tearDown();
    }

    // ── 辅助 ──────────────────────────────────────────

    private function bootRequestContext(string $method = 'GET'): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = 'off';
        $this->resetEnvDetectorCache();
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }

    private function replaceGet(array $get): void
    {
        $GLOBALS['_GET'] = $get;
    }

    private function replacePost(array $post): void
    {
        $GLOBALS['_POST'] = $post;
    }

    private function resetEnvDetectorCache(): void
    {
        $ref = new ReflectionClass(EnvDetector::class);
        $prop = wxc_test_accessible($ref->getProperty('cached'));
        $prop->setValue(null, null);
    }

    private function makeController(): PaymentCheckoutController
    {
        return new PaymentCheckoutController(new Request());
    }

    private function seedActiveUser(string $openid): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $now = date('Y-m-d H:i:s');
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$openid]);
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $this->seededOpenids[] = $openid;
    }

    private function getResponseStatus(Response $response): int
    {
        $ref = wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'));
        return (int) $ref->getValue($response);
    }

    private function getResponseContent(Response $response): string
    {
        $ref = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        return (string) $ref->getValue($response);
    }

    private function getResponseHeaders(Response $response): array
    {
        $ref = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'));
        return (array) $ref->getValue($response);
    }

    /** @return array<string,mixed> */
    private function extractAppDataJson(string $html): array
    {
        if (!preg_match('/<template id="app-data" data-json="([^"]+)"/', $html, $matches)) {
            self::fail('首页未输出 app-data 模板');
        }

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    // ── T1: GET 缺 order_number → 302 /app/buy ──

    public function testGetMissingOrderNumberVoucherRedirectsToBuy(): void
    {
        $this->bootRequestContext('GET');
        $response = $this->makeController()->checkout();

        self::assertSame(302, $this->getResponseStatus($response));
        $headers = $this->getResponseHeaders($response);
        self::assertSame('/app/buy', $headers['Location'] ?? '');
    }

    // ── T3: POST 缺 order_number → 400 订单号不能为空 ──

    public function testPostMissingOrderNumberReturns400(): void
    {
        $this->bootRequestContext('POST');
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = $this->makeController()->checkout();

        self::assertSame(400, $this->getResponseStatus($response));
        self::assertStringContainsString('订单号不能为空', $this->getResponseContent($response));
    }

    // ── T4: 非法手机号 → 400 手机号格式不正确 ──

    public function testInvalidPhoneReturns400(): void
    {
        $this->bootRequestContext('POST');
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_GET['phone'] = '123';
        $_GET['order_number'] = '20260421120000abcdef01';

        $response = $this->makeController()->checkout();

        self::assertSame(400, $this->getResponseStatus($response));
        self::assertStringContainsString('手机号格式不正确', $this->getResponseContent($response));
    }

    // ── T5: 非法订单号 → 400 订单号格式不正确 ──

    public function testInvalidOrderNumberFormatReturns400(): void
    {
        $this->bootRequestContext('POST');
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_GET['order_number'] = 'INVALID';

        $response = $this->makeController()->checkout();

        self::assertSame(400, $this->getResponseStatus($response));
        self::assertStringContainsString('订单号格式不正确', $this->getResponseContent($response));
    }

    // ── T6: POST 非法 agreement_token → 403 ──

    public function testPostInvalidAgreementTokenReturns403(): void
    {
        $this->bootRequestContext('POST');
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_GET['order_number'] = '20260421120000abcdef01';
        $_GET['agreement_token'] = 'bogus_token';

        $response = $this->makeController()->checkout();

        self::assertSame(403, $this->getResponseStatus($response));
        self::assertStringContainsString('请先同意协议并从购买页进入支付', $this->getResponseContent($response));
    }

    // ── T8: HEAD 方法与 GET 同态（RFC 7231 §4.3.2） ──

    public function testHeadMissingOrderNumberVoucherRedirects(): void
    {
        $this->bootRequestContext('HEAD');
        // 缺 order_number → 应走 302 分支（而不是 HEAD 掉到 400）
        $response = $this->makeController()->checkout();

        self::assertSame(302, $this->getResponseStatus($response));
        $headers = $this->getResponseHeaders($response);
        self::assertSame('/app/buy', $headers['Location'] ?? '');
    }

    // ── T9/T10/T11: resolveActiveDraftId() draft_id 查询规则 ──

    private function captureDraftForCheckout(?string $ownerOpenid): ?int
    {
        $this->bootRequestContext('POST');
        $orderNumber = '20260721120000abcdef09';
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replacePost([
            'csrf_token' => CsrfProtection::refreshToken(),
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => 'alipay',
        ]);

        $handoff = new PaymentCheckoutDraftCaptureHandoff($ownerOpenid);
        $response = (new PaymentCheckoutController(new Request(), $handoff))->checkout();
        self::assertSame(200, $this->getResponseStatus($response));
        return $handoff->draftId;
    }

    public function testResolveActiveDraftIdReturnsLatestActive(): void
    {
        $openid = 'oTEST_DRAFT_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $_SESSION['OPENID'] = $openid;

        $oldId = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $openid,
            'pet_type'    => 'cat',
            'template_id' => 'default',
            'data'        => json_encode(['name' => 'old'], JSON_UNESCAPED_UNICODE),
            'status'      => 'active',
        ]);
        $newId = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $openid,
            'pet_type'    => 'cat',
            'template_id' => 'default',
            'data'        => json_encode(['name' => 'new'], JSON_UNESCAPED_UNICODE),
            'status'      => 'active',
        ]);
        // 强制让 new 的 updated_at 晚于 old
        $this->db->update('wx_drafts', ['updated_at' => date('Y-m-d H:i:s', time() + 2)], 'id = ?', [$newId]);

        try {
            $result = $this->captureDraftForCheckout($openid);
            self::assertSame($newId, $result, '应返回 updated_at 最新的活跃草稿');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_drafts WHERE id IN (?, ?)', [$oldId, $newId]);
        }
    }

    public function testResolveActiveDraftIdReturnsNullWhenNoActiveDraft(): void
    {
        $openid = 'oTEST_NODRAFT_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;
        // 只插一个非 active 的草稿，应被忽略
        $id = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $openid,
            'pet_type'    => 'cat',
            'template_id' => 'default',
            'data'        => json_encode(['x' => 1], JSON_UNESCAPED_UNICODE),
            'status'      => 'converted',
        ]);

        try {
            self::assertNull($this->captureDraftForCheckout($openid));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_drafts WHERE id = ?', [$id]);
        }
    }

    public function testResolveActiveDraftIdReturnsNullWhenUnauthenticated(): void
    {
        // 没有 $_SESSION['OPENID'] → getCurrentOpenId 返回空 → resolveActiveDraftId 应返 null
        self::assertNull($this->captureDraftForCheckout(null));
    }

    public function testOwnerTriStateIsCapturedBeforeDraftLookupAndFailsClosed(): void
    {
        $this->bootValidCheckoutRequest();
        $_SESSION['OPENID'] = 'session-owner';
        $handoff = new PaymentCheckoutOwnerProbeHandoff(null, true, false);
        $controller = new PaymentCheckoutController(new Request(), $handoff);

        $response = $controller->checkout();

        self::assertSame(503, $this->getResponseStatus($response));
        self::assertStringContainsString('暂时无法确认当前账号', $this->getResponseContent($response));
        self::assertSame(['auth'], $handoff->events);
    }

    public function testResolvedOwnerIsReadOnceAndPassedIntoDraftLookup(): void
    {
        $this->bootValidCheckoutRequest();
        $_SESSION['OPENID'] = 'session-owner';
        $handoff = new PaymentCheckoutOwnerProbeHandoff('active-owner', false, true);
        $controller = new PaymentCheckoutController(new Request(), $handoff);

        try {
            $controller->checkout();
            self::fail('draft lookup probe must stop the request');
        } catch (RuntimeException $e) {
            self::assertSame('draft lookup probe', $e->getMessage());
        }

        self::assertSame(['auth', 'draft:active-owner'], $handoff->events);
    }

    private function bootValidCheckoutRequest(): void
    {
        $this->bootRequestContext('GET');
        $orderNumber = '20260721120000abcdef01';
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
        ]);
    }

    // ── Step 0 baseline (2026-04-27)：在 PaymentCheckoutController 拆分前
    // 锁定 C 类 (Resume) 与 resolveCheckoutMethod HTTP fallback 的 before/after 等价性。
    //
    // 支付方式别名解析由 CheckoutHandoff root 的请求/结果契约覆盖，
    // 不再通过反射或直接引用 catalog implementation。

    /** @param array<string,mixed> $query */
    private function checkoutActiveMethod(array $query): string
    {
        $this->bootRequestContext('GET');
        $orderNumber = '20260721120000abcdef10';
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet(array_merge($query, [
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
        ]));

        $result = (new PaymentCheckoutAnonymousHandoff())->checkout(new Request());
        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        return (string) ($result->data['activeMethod'] ?? '');
    }

    private function capturePostedMethod(string $userAgent, string $method): string
    {
        $this->bootRequestContext('POST');
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        $this->resetEnvDetectorCache();
        $orderNumber = '20260721120000abcdef11';
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replacePost([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'pay_method' => $method,
        ]);

        $handoff = new PaymentCheckoutMethodCaptureHandoff();
        $handoff->checkout(new Request());
        return $handoff->method;
    }

    public function testResolveCheckoutMethodFallbackChain(): void
    {
        // 锁定 method query → payment_method (legacy) → mode=h5 (legacy) 三级 fallback 顺序
        self::assertSame('wechat_jsapi', $this->checkoutActiveMethod(['method' => 'jsapi']), 'method 优先');
        self::assertSame('wechat_h5', $this->checkoutActiveMethod(['payment_method' => 'h5']), 'payment_method 二级 fallback');
        self::assertSame('wechat_h5', $this->checkoutActiveMethod(['mode' => 'h5']), 'mode=h5 legacy 三级 fallback');
        self::assertSame('', $this->checkoutActiveMethod(['mode' => 'wechat_h5']), 'mode 不得扩张为普通支付方式 alias');
        self::assertSame('', $this->checkoutActiveMethod(['mode' => 'native']), 'mode 不得接受其他 legacy alias');
        self::assertSame('', $this->checkoutActiveMethod(['mode' => ['h5']]), '数组 mode 不得预选支付方式');
        self::assertSame('', $this->checkoutActiveMethod([]), '都没传应进入统一支付选择页且不预选 legacy method');
    }

    public function testPostPaymentMethodResolvesByCurrentUserAgentContext(): void
    {
        self::assertSame('wechat_h5', $this->capturePostedMethod('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)', 'wechat'), '移动浏览器微信应走 H5');
        self::assertSame('wechat_jsapi', $this->capturePostedMethod('Mozilla/5.0 MicroMessenger/8.0.47', 'wechat'), '微信内微信支付应走 JSAPI');
        self::assertSame('wechat_native', $this->capturePostedMethod('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'wechat'), 'PC 微信支付应走扫码');
        self::assertSame('', $this->capturePostedMethod('AlipayClient/10.5.0', 'wechat'), '支付宝内不接受微信支付选项');
        self::assertSame('alipay', $this->capturePostedMethod('AlipayClient/10.5.0', 'alipay'), '支付宝内支付宝支付应可用');
    }

    // ── C 类 (Resume) baseline ──────────────────────────────────────────
    // Step 3 抽 CheckoutResumeService 时必须保持等价
    // 流程：GET /payment/checkout?order_number=X&phone=Y 缺 agreement_token，
    //   且 X 是当前 user 30min 内未支付订单 → 重签 agreement_token + redirect 回 checkout
    //   X 已支付 → redirect /buy/success
    //   X 不在 30min 内 → 不 resume

    private function insertOrder(string $openid, array $overrides = []): string
    {
        $this->seedActiveUser($openid);
        // order_number 格式：14 位时间 + 8 位 hex（参 InputFilter::validateOrderNumber）
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $defaults = [
            'order_number'   => $orderNumber,
            'openid'         => $openid,
            'pay_number'     => '13900139000',
            'pay_plan'       => 198.00,
            'vip_days'       => 7,
            'pay_time_stamp' => 0,
            'submit_time'    => date('Y-m-d H:i:s', time() - 60), // 默认 1 分钟前提交
            'order_state'    => 'PENDINGPAY',
            'order_msg'      => '待付款',
            'pay_lostarea'   => '',
            'pay_lostlocation' => '',
            'pay_petname'    => '',
            'pay_furcolor'   => '',
            'pay_pettype'    => '',
            'pay_petsex'     => '',
            'pay_petsize'    => '',
            'pay_content'    => '',
            'pay_photos'     => '',
            'pay_species'    => 'CAT',
            'pay_name'       => '测试',
            'trade_state'    => 'NOTPAY',
        ];
        $row = array_merge($defaults, $overrides);
        $this->db->insert('wx_submitted_info', $row);
        return $orderNumber;
    }

    public function testSecondSessionCannotPayWithDifferentPublicationConsent(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $phone = '13900139000';
        $handoff = new class extends PaymentCheckoutAnonymousHandoff {
            protected function createGateway(string $method): ?PaymentGateway
            {
                return new PaymentCheckoutCaptureGateway();
            }
        };
        try {
            foreach (['1', '0'] as $consent) {
                $this->bootRequestContext('POST');
                $id = CheckoutGuard::issueCheckout($order, $phone, 138.00, 'standard', [
                    'auto_public_authorized' => $consent, 'species' => 'DOG',
                    'summary' => [
                        'species' => 'DOG', 'description' => '走失', 'contact_name' => '主人',
                        'contact_phone' => $phone, 'photos' => ['/app/upload/dog.jpg'],
                    ],
                ]);
                $this->replacePost(['checkout_id' => $id, 'pay_method' => 'alipay']);
                $result = $handoff->checkout(new Request());
                if ($consent === '1') {
                    self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
                } else {
                    self::assertSame(409, $result->status);
                    self::assertFalse(wxc_test_checkout_awaiting($id));
                }
            }
            $versions = $this->db->getAllStrict(
                'SELECT v.immediate_public_authorized FROM wx_pet_delivery_versions v '
                . 'JOIN wx_pet_deliveries d ON d.id = v.delivery_id WHERE d.out_trade_no = ?', [$order]
            );
            self::assertCount(1, $versions);
            self::assertSame(1, (int) $versions[0]['immediate_public_authorized']);
        } finally {
            $delivery = $this->db->getRowStrict('SELECT id FROM wx_pet_deliveries WHERE out_trade_no = ?', [$order]);
            if ($delivery) {
                $this->db->delete('wx_pet_delivery_versions', 'delivery_id = ?', [$delivery['id']]);
            }
            $this->db->delete('wx_pet_deliveries', 'out_trade_no = ?', [$order]);
            $this->db->delete('wx_payment_intents', 'out_trade_no = ?', [$order]);
        }
    }

    public function testResumePendingOrderRebuildsCheckoutWithFreshToken(): void
    {
        $openid = 'oTEST_RESUME_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;
        $orderNumber = $this->insertOrder($openid, [
            'pay_name' => '张先生',
            'pay_species' => 'DOG',
            'pay_petname' => '豆豆',
            'pay_pettype' => '柯基',
            'pay_petsex' => '公',
            'pay_petsize' => '小型',
            'pay_furcolor' => '黄白色',
            'pay_losttime' => '2026-07-09',
            'pay_lostarea' => '上海市 浦东新区',
            'pay_lostlocation' => '世纪公园一号门',
            'pay_content' => '戴蓝色项圈，见到请联系。',
            'pay_photos' => json_encode(
                ['/app/upload/dog-1.jpg', '/app/upload/dog-2.jpg'],
                JSON_UNESCAPED_SLASHES
            ),
        ]); // 默认 PENDINGPAY + 1min 前提交

        try {
            $this->resetRequestGlobals();
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
            $this->resetEnvDetectorCache();
            $_SESSION['OPENID'] = $openid;
            $_GET['order_number'] = $orderNumber;
            $_GET['method'] = 'alipay';
            // 不传 agreement_token → CheckoutGuard::verify 失败 → 走 resume 路径

            self::assertSame($openid, (string) ($_SESSION['OPENID'] ?? ''), '测试 session 必须保留 owner');
            self::assertNotNull(
                $this->db->getRow('SELECT openid FROM wx_users WHERE openid = ?', [$openid]),
                '测试 owner 必须存在于用户表'
            );
            self::assertSame($openid, Auth::getCurrentOpenId(), '测试 owner 必须为有效会话主体');

            $response = $this->makeController()->checkout();

            self::assertSame(302, $this->getResponseStatus($response),
                'resume pending 订单应 302 重定向');
            $headers = $this->getResponseHeaders($response);
            $location = $headers['Location'] ?? '';
            self::assertStringContainsString('/app/payment/checkout', $location, 'redirect 应回 checkout');
            self::assertStringContainsString('checkout_id=', $location, '应只带 opaque checkout_id');
            self::assertStringNotContainsString('agreement_token=', $location);
            self::assertStringNotContainsString('phone=', $location);
            self::assertStringNotContainsString('order_number=' . $orderNumber, $location);
            parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
            self::assertSame('alipay', $query['method'] ?? null);
            $entry = wxc_test_live_checkout_row((string) ($query['checkout_id'] ?? ''));
            self::assertIsArray($entry);
            self::assertSame($orderNumber, $entry['order_number']);
            self::assertSame('13900139000', $entry['phone']);
            self::assertSame('DOG', $entry['species']);
            self::assertSame('alipay', $entry['method'] ?? null);
            self::assertSame([
                'contact_name' => '张先生',
                'contact_phone' => '13900139000',
                'species' => 'DOG',
                'pet_name' => '豆豆',
                'breed' => '柯基',
                'gender' => '公',
                'size' => '小型',
                'color' => '黄白色',
                'lost_date' => '2026-07-09',
                'lost_area' => '上海市 浦东新区',
                'lost_location' => '世纪公园一号门',
                'description' => '戴蓝色项圈，见到请联系。',
                'photos' => ['/app/upload/dog-1.jpg', '/app/upload/dog-2.jpg'],
            ], $entry['summary']);

            $this->replaceGet([
                'checkout_id' => (string) $query['checkout_id'],
                'method' => 'alipay',
            ]);
            $checkout = $this->makeController()->checkout();
            self::assertSame(200, $this->getResponseStatus($checkout));
            $html = $this->getResponseContent($checkout);
            foreach (['张先生', '豆豆', '柯基', '公', '小型', '黄白色', '2026-07-09', '上海市 浦东新区', '世纪公园一号门', '2 张照片'] as $expected) {
                self::assertStringContainsString($expected, $html);
            }
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumePendingOrderReturnToHomeRestoresThisOrderAndRepostKeepsOrderNumber(): void
    {
        $openid = 'oTEST_RESUME_HOME_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;
        $photo = 'https://img.weixunchong.com/doudou-1.jpg';
        $orderNumber = $this->insertOrder($openid, [
            'pay_plan' => 138,
            'vip_days' => 3,
            'pay_name' => '张先生',
            'pay_species' => 'DOG',
            'pay_petname' => '豆豆',
            'pay_pettype' => '柯基',
            'pay_petsex' => '公',
            'pay_petsize' => '小型',
            'pay_furcolor' => '黄白色',
            'pay_losttime' => '2026-07-09',
            'pay_lostarea' => '上海市 浦东新区',
            'pay_lostlocation' => '世纪公园一号门',
            'pay_content' => '戴蓝色项圈，见到请联系。',
            'pay_photos' => json_encode([$photo], JSON_UNESCAPED_SLASHES),
        ]);

        try {
            $this->resetRequestGlobals();
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
            $this->resetEnvDetectorCache();
            $_SESSION['OPENID'] = $openid;
            $_SESSION[HomePrefillService::SESSION_KEY] = [
                'pet_name' => '小白',
                'lost_location' => '另一只宠物的旧草稿',
                'contact_phone' => '13800138000',
                'captured_at' => time(),
            ];
            $_GET['order_number'] = $orderNumber;
            $_GET['method'] = 'alipay';

            $resume = $this->makeController()->checkout();
            self::assertSame(302, $this->getResponseStatus($resume));
            parse_str((string) parse_url($this->getResponseHeaders($resume)['Location'] ?? '', PHP_URL_QUERY), $resumeQuery);
            $resumeCheckoutId = (string) ($resumeQuery['checkout_id'] ?? '');
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $resumeCheckoutId);

            $this->replaceGet(['checkout_id' => $resumeCheckoutId, 'method' => 'alipay']);
            $checkout = $this->makeController()->checkout();
            self::assertSame(200, $this->getResponseStatus($checkout));
            self::assertStringContainsString('豆豆', $this->getResponseContent($checkout));

            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/';
            $this->replaceGet([]);
            $home = (new HomeController(new Request()))->index([]);
            self::assertSame(200, $this->getResponseStatus($home));
            $homeHtml = $this->getResponseContent($home);
            $prefill = $this->extractAppDataJson($homeHtml)['homePrefill'] ?? null;
            self::assertIsArray($prefill);
            self::assertSame('豆豆', $prefill['pet_name'] ?? null);
            self::assertSame('世纪公园一号门', $prefill['lost_location'] ?? null);
            self::assertSame('13900139000', $prefill['contact_phone'] ?? null);
            self::assertSame('张先生', $prefill['contact_name'] ?? null);
            self::assertSame('上海市 浦东新区', $prefill['lost_area'] ?? null);
            self::assertSame('2026-07-09', $prefill['lost_date'] ?? null);
            self::assertSame('柯基', $prefill['breed'] ?? null);
            self::assertSame('黄白色', $prefill['color'] ?? null);
            self::assertSame('公', $prefill['gender'] ?? null);
            self::assertSame('小型', $prefill['size'] ?? null);
            self::assertSame('DOG', $prefill['species'] ?? null);
            self::assertSame('戴蓝色项圈，见到请联系。', $prefill['description'] ?? null);
            self::assertSame([$photo], $prefill['photos'] ?? null);
            self::assertSame('standard', $prefill['plan_type'] ?? null);
            self::assertArrayNotHasKey('captured_at', $prefill);
            self::assertArrayNotHasKey('order_number', $prefill);
            foreach (['豆豆', '世纪公园一号门', '13900139000', '张先生'] as $expected) {
                self::assertStringContainsString($expected, $homeHtml);
            }
            self::assertStringNotContainsString($orderNumber, $homeHtml);
            self::assertStringNotContainsString($resumeCheckoutId, $homeHtml);
            self::assertStringNotContainsString('小白', $homeHtml);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/app/buy';
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'DOG',
                'pet_name' => '豆豆改',
                'breed' => '柯基',
                'gender' => '公',
                'size' => '小型',
                'color' => '黄白色',
                'lost_date' => '2026-07-09',
                'lost_area' => '上海市 浦东新区',
                'lost_location' => '世纪公园一号门',
                'contact_name' => '张先生',
                'contact_phone' => '13900139000',
                'description' => '戴蓝色项圈，见到请联系。',
                'pay_photos' => [$photo],
                'auto_use' => '1',
            ]);
            $buy = (new BuyController(new Request()))->pay([]);
            self::assertSame(302, $this->getResponseStatus($buy));
            $buyLocation = $this->getResponseHeaders($buy)['Location'] ?? '';
            self::assertMatchesRegularExpression('#^/app/payment/checkout\?checkout_id=[a-f0-9]{32}$#', $buyLocation);
            parse_str((string) parse_url($buyLocation, PHP_URL_QUERY), $buyQuery);
            $buyCheckoutId = (string) ($buyQuery['checkout_id'] ?? '');
            self::assertNotSame($resumeCheckoutId, $buyCheckoutId);
            $buyEntry = wxc_test_live_checkout_row($buyCheckoutId);
            self::assertIsArray($buyEntry);
            self::assertSame($orderNumber, $buyEntry['order_number']);
            self::assertSame('豆豆改', $buyEntry['summary']['pet_name'] ?? null);
            $rows = $this->db->getAll(
                'SELECT order_number FROM wx_submitted_info WHERE openid = ?',
                [$openid]
            );
            self::assertSame([$orderNumber], array_column($rows, 'order_number'));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumePendingOrderOfAnotherOwnerDoesNotPrefillHome(): void
    {
        $ownerOpenid = 'oTEST_RESUME_PREF_OWNER_' . bin2hex(random_bytes(4));
        $otherOpenid = 'oTEST_RESUME_PREF_OTHER_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($ownerOpenid, [
            'pay_petname' => '豆豆',
            'pay_lostlocation' => '世纪公园一号门',
        ]);
        $this->seedActiveUser($otherOpenid);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $otherOpenid;
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'select']);

            $response = $this->makeController()->checkout();
            self::assertSame(302, $this->getResponseStatus($response));
            self::assertSame('/app/buy', $this->getResponseHeaders($response)['Location'] ?? '');

            $_SERVER['REQUEST_URI'] = '/app/';
            $this->replaceGet([]);
            $home = (new HomeController(new Request()))->index([]);
            $homeHtml = $this->getResponseContent($home);
            $appData = $this->extractAppDataJson($homeHtml);
            self::assertArrayNotHasKey('homePrefill', $appData);
            self::assertStringNotContainsString('豆豆', $homeHtml);
            self::assertStringNotContainsString('世纪公园一号门', $homeHtml);
            self::assertStringNotContainsString($orderNumber, $homeHtml);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumePendingOrderRefusesNewCheckoutWhilePriorHandoffAwaitsConfirmation(): void
    {
        $openid = 'oTEST_RESUME_LOCK_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $firstCheckoutId = CheckoutGuard::issueCheckout(
                $orderNumber,
                '13900139000',
                138.0,
                'standard',
                ['method' => 'alipay']
            );
            self::assertTrue(wxc_test_lock_checkout($firstCheckoutId));
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'alipay']);

            $response = $this->makeController()->checkout();

            self::assertSame(409, $this->getResponseStatus($response));
            self::assertStringContainsString('付款结果正在确认', $this->getResponseContent($response));
            self::assertTrue(wxc_test_checkout_awaiting($firstCheckoutId));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumePendingOrderRejectsDifferentOwnerWithoutIssuingCheckoutProof(): void
    {
        $ownerOpenid = 'oTEST_RESUME_OWNER_' . bin2hex(random_bytes(4));
        $otherOpenid = 'oTEST_RESUME_OTHER_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($ownerOpenid);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $otherOpenid;
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'select']);

            $response = $this->makeController()->checkout();

            self::assertSame(302, $this->getResponseStatus($response));
            $location = $this->getResponseHeaders($response)['Location'] ?? '';
            self::assertSame('/app/buy', $location);
            self::assertStringNotContainsString($orderNumber, $location);
            self::assertStringNotContainsString('checkout_id=', $location);
            self::assertStringNotContainsString('phone=', $location);
            self::assertStringNotContainsString('agreement_token=', $location);
            self::assertSame([], $_SESSION['wxc_checkout_entries'] ?? []);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumePendingOrderWithoutIdentityDoesNotIssueCheckoutProof(): void
    {
        $ownerOpenid = 'oTEST_RESUME_ANON_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($ownerOpenid);

        try {
            $this->bootRequestContext('GET');
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'select']);

            $response = $this->makeController()->checkout();

            self::assertSame(302, $this->getResponseStatus($response));
            self::assertSame('/app/buy', $this->getResponseHeaders($response)['Location'] ?? '');
            self::assertSame([], $_SESSION['wxc_checkout_entries'] ?? []);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #410：表单提交成功即立待支付订单 —— 出现在「我的订单」并可从列表续付。
     */
    public function testBuySubmitCreatesVisiblePendingOrderResumableFromList(): void
    {
        $openid = 'oTEST_BUY_PENDING_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $photo = 'https://img.weixunchong.com/pending-1.jpg';

        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;
        $this->replacePost([
            'csrf_token' => CsrfProtection::refreshToken(),
            'agreement_confirmed' => '1',
            'plan_type' => 'standard',
            'species' => 'CAT',
            'pet_name' => '旺财',
            'breed' => '金毛',
            'gender' => '公',
            'size' => '大型',
            'color' => '金色',
            'lost_date' => '2026-09-28',
            'lost_area' => '上海市 徐汇区',
            'lost_location' => '漕河泾开发区',
            'contact_name' => '李女士',
            'contact_phone' => '13900139001',
            'description' => '待支付订单立单测试',
            'pay_photos' => [$photo],
        ]);

        $buy = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($buy));
        $buyLocation = $this->getResponseHeaders($buy)['Location'] ?? '';
        parse_str((string) parse_url($buyLocation, PHP_URL_QUERY), $buyQuery);
        $checkoutId = (string) ($buyQuery['checkout_id'] ?? '');
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $checkoutId);
        $entry = wxc_test_live_checkout_row($checkoutId);
        self::assertIsArray($entry);
        $orderNumber = (string) $entry['order_number'];

        try {
            // 提交即立单：wx_submitted_info 出现 owner 绑定的待支付行
            $row = $this->db->getRow(
                'SELECT * FROM wx_submitted_info WHERE order_number = ? AND openid = ?',
                [$orderNumber, $openid]
            );
            self::assertIsArray($row, '提交成功后订单行必须存在');
            self::assertSame('PENDINGPAY', $row['order_state']);
            self::assertSame('13900139001', $row['pay_number']);
            self::assertSame('旺财', $row['pay_petname']);
            self::assertSame('李女士', $row['pay_name']);
            self::assertSame('CAT', $row['pay_species']);
            self::assertSame('金毛', $row['pay_pettype']);
            self::assertSame('公', $row['pay_petsex']);
            self::assertSame('大型', $row['pay_petsize']);
            self::assertSame('金色', $row['pay_furcolor']);
            self::assertSame('2026-09-28', $row['pay_losttime']);
            self::assertSame('上海市 徐汇区', $row['pay_lostarea']);
            self::assertSame('漕河泾开发区', $row['pay_lostlocation']);
            self::assertSame('待支付订单立单测试', $row['pay_content']);
            self::assertSame([$photo], json_decode((string) $row['pay_photos'], true));
            self::assertSame(138.0, (float) $row['pay_plan']);
            self::assertSame(3, (int) $row['vip_days']);
            self::assertSame(0, (int) $row['pay_time_stamp']);

            // 「我的订单」可见，落在待支付 tab
            $page = (new OrderListProjection(new OrderRepository($this->db)))
                ->pageForOpenid($openid, 'pending_pay', '', time());
            self::assertSame([$orderNumber], array_column($page['orders'], 'order_number'));

            // 「继续支付」落到有效收银台，摘要与提交一致
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'alipay']);
            $resume = $this->makeController()->checkout();
            self::assertSame(302, $this->getResponseStatus($resume));
            $resumeLocation = $this->getResponseHeaders($resume)['Location'] ?? '';
            self::assertStringContainsString('/app/payment/checkout?checkout_id=', $resumeLocation);
            parse_str((string) parse_url($resumeLocation, PHP_URL_QUERY), $resumeQuery);
            $this->replaceGet(['checkout_id' => (string) $resumeQuery['checkout_id'], 'method' => 'alipay']);
            $checkout = $this->makeController()->checkout();
            self::assertSame(200, $this->getResponseStatus($checkout));
            $checkoutHtml = $this->getResponseContent($checkout);
            self::assertStringContainsString('旺财', $checkoutHtml);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #411：窗口外的待支付订单续付，渲染「已关闭 + 重新购买」而非裸 404/静默回首页。
     */
    public function testResumeExpiredPendingOrderShowsClosedPageWithRepurchase(): void
    {
        $openid = 'oTEST_CLOSED_EXP_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid, [
            'submit_time' => date('Y-m-d H:i:s', time() - 7200), // 远超 1800s 续付窗口
        ]);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'alipay']);
            $response = $this->makeController()->checkout();

            self::assertSame(410, $this->getResponseStatus($response));
            $html = $this->getResponseContent($response);
            self::assertStringContainsString('已关闭', $html);
            self::assertStringContainsString('重新购买', $html);
            self::assertStringContainsString('/app/', $html);
            self::assertStringNotContainsString('没有进行中的订单', $html);
            // 已关闭订单不该再提示"付款结果以异步通知为准/请勿重复付款"
            self::assertStringNotContainsString('请勿重复付款', $html);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #411：存储态已取消的订单同样落「已关闭」页。
     */
    public function testResumeStoredCanceledOrderShowsClosedPage(): void
    {
        $openid = 'oTEST_CLOSED_CXL_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid, ['order_state' => 'CANCELED']);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'alipay']);
            $response = $this->makeController()->checkout();

            self::assertSame(410, $this->getResponseStatus($response));
            self::assertStringContainsString('已关闭', $this->getResponseContent($response));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #411：他人已关闭订单不得泄露——非属主续付仍走原静默路径，看不到「已关闭」页。
     */
    public function testResumeClosedOrderOfAnotherOwnerDoesNotLeak(): void
    {
        $ownerOpenid = 'oTEST_CLOSED_OWN_' . bin2hex(random_bytes(4));
        $otherOpenid = 'oTEST_CLOSED_OTH_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($ownerOpenid, [
            'submit_time' => date('Y-m-d H:i:s', time() - 7200),
        ]);
        $this->seedActiveUser($otherOpenid);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $otherOpenid;
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'alipay']);
            $response = $this->makeController()->checkout();

            self::assertSame(302, $this->getResponseStatus($response));
            self::assertSame('/app/buy', $this->getResponseHeaders($response)['Location'] ?? '');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #411：历史 /app/buy?order_number=… 续付链接，命中已关闭订单时给「已关闭」页而非 404。
     */
    public function testLegacyBuyResumeLinkForClosedOrderShowsClosedPage(): void
    {
        $openid = 'oTEST_CLOSED_LGC_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid, [
            'pay_number' => '13900139000',
            'submit_time' => date('Y-m-d H:i:s', time() - 7200),
        ]);

        try {
            $this->bootRequestContext('GET');
            $_SERVER['REQUEST_URI'] = '/app/buy';
            $_SESSION['OPENID'] = $openid;
            $this->replaceGet([
                'order_number' => $orderNumber,
                'plan_type' => 'standard',
                'phone' => '13900139000',
                'agreement_token' => 'stale-token',
                'method' => 'alipay',
            ]);

            $response = (new BuyController(new Request()))->pay([]);

            self::assertSame(410, $this->getResponseStatus($response));
            $html = $this->getResponseContent($response);
            self::assertStringContainsString('已关闭', $html);
            self::assertStringContainsString('重新购买', $html);
            self::assertStringNotContainsString('没有进行中的订单', $html);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #411：查无此单（非属主/不存在）保持原 404——不借「已关闭」页泄露订单存在性。
     */
    public function testLegacyBuyResumeLinkForUnknownOrderKeeps404(): void
    {
        $openid = 'oTEST_CLOSED_UNK_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $unknown = date('YmdHis') . bin2hex(random_bytes(4));

        $this->bootRequestContext('GET');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;
        $this->replaceGet([
            'order_number' => $unknown,
            'plan_type' => 'standard',
            'phone' => '13900139000',
            'agreement_token' => 'stale-token',
            'method' => 'alipay',
        ]);

        $response = (new BuyController(new Request()))->pay([]);

        self::assertSame(404, $this->getResponseStatus($response));
        self::assertStringContainsString('没有进行中的订单', $this->getResponseContent($response));
    }

    /**
     * #412：提交成功→回退复投，续用同一订单号与收银台路径，不产生第二笔订单。
     */
    public function testBuyRepostAfterSubmitReusesSamePendingOrder(): void
    {
        $openid = 'oTEST_REPOST_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;

        $postForm = function (): void {
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'CAT',
                'pet_name' => '旺财',
                'breed' => '金毛',
                'gender' => '公',
                'size' => '大型',
                'color' => '金色',
                'lost_date' => '2026-09-28',
                'lost_area' => '上海市 徐汇区',
                'lost_location' => '漕河泾开发区',
                'contact_name' => '李女士',
                'contact_phone' => '13900139001',
                'description' => '复投幂等测试',
                'pay_photos' => ['https://img.weixunchong.com/repost-1.jpg'],
            ]);
        };

        $postForm();
        $first = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($first));
        parse_str((string) parse_url($this->getResponseHeaders($first)['Location'] ?? '', PHP_URL_QUERY), $q1);
        $firstRow = wxc_test_live_checkout_row((string) ($q1['checkout_id'] ?? ''));
        self::assertIsArray($firstRow);
        $orderNumber = (string) $firstRow['order_number'];

        try {
            // 回退复投：同一 session 再提交同一表单
            $postForm();
            $second = (new BuyController(new Request()))->pay([]);
            self::assertSame(302, $this->getResponseStatus($second));
            parse_str((string) parse_url($this->getResponseHeaders($second)['Location'] ?? '', PHP_URL_QUERY), $q2);
            $secondRow = wxc_test_live_checkout_row((string) ($q2['checkout_id'] ?? ''));
            self::assertIsArray($secondRow);
            self::assertSame($orderNumber, (string) $secondRow['order_number'], '复投必须续用同一订单号');

            $rows = $this->db->getAll(
                'SELECT order_number FROM wx_submitted_info WHERE openid = ?',
                [$openid]
            );
            self::assertSame([$orderNumber], array_column($rows, 'order_number'), '复投不得另立订单');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #412：provider 已接手（付款确认中）时复投不得再发收银台——409 防重复扣款。
     */
    public function testBuyRepostWhileProviderHandoffPendingIsRejected(): void
    {
        $openid = 'oTEST_REPOST_AWT_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;

        $postForm = function (): void {
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'CAT',
                'pet_name' => '旺财',
                'contact_phone' => '13900139001',
                'contact_name' => '李女士',
                'lost_date' => '2026-09-28',
                'lost_area' => '上海市 徐汇区',
            ]);
        };

        $postForm();
        $first = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($first));
        parse_str((string) parse_url($this->getResponseHeaders($first)['Location'] ?? '', PHP_URL_QUERY), $q1);
        $firstCheckoutId = (string) ($q1['checkout_id'] ?? '');
        $firstRow = wxc_test_live_checkout_row($firstCheckoutId);
        self::assertIsArray($firstRow);
        $orderNumber = (string) $firstRow['order_number'];

        try {
            // 模拟 provider handoff 已发出、等待异步 callback
            self::assertTrue(wxc_test_lock_checkout($firstCheckoutId), '前置：首笔收银台应能被锁定为付款确认中');

            $postForm();
            $second = (new BuyController(new Request()))->pay([]);

            self::assertSame(409, $this->getResponseStatus($second), '付款确认中复投不得再发收银台');
            self::assertStringContainsString('请勿重复付款', $this->getResponseContent($second));

            $rows = $this->db->getAll(
                'SELECT order_number FROM wx_submitted_info WHERE openid = ?',
                [$openid]
            );
            self::assertSame([$orderNumber], array_column($rows, 'order_number'), '复投不得另立订单');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * 用户取消未确认支付后，首页再提交必须回到收银台，而不是付款确认死页。
     */
    public function testBuyRepostAfterAbortingUnconfirmedAttemptReopensCheckout(): void
    {
        $openid = 'oTEST_REPOST_ABT_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;

        $postForm = function (): void {
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'CAT',
                'pet_name' => '旺财',
                'contact_phone' => '13900139001',
                'contact_name' => '李女士',
                'lost_date' => '2026-09-28',
                'lost_area' => '上海市 徐汇区',
            ]);
        };

        $postForm();
        $first = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($first));
        parse_str((string) parse_url($this->getResponseHeaders($first)['Location'] ?? '', PHP_URL_QUERY), $q1);
        $firstCheckoutId = (string) ($q1['checkout_id'] ?? '');
        $firstRow = wxc_test_live_checkout_row($firstCheckoutId);
        self::assertIsArray($firstRow);
        $orderNumber = (string) $firstRow['order_number'];

        try {
            self::assertTrue(wxc_test_lock_checkout($firstCheckoutId));

            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'checkout_id' => $firstCheckoutId,
            ]);
            $_SERVER['REQUEST_URI'] = '/app/payment/checkout/abort-attempt';
            $abort = (new PaymentCheckoutController(new Request()))->abortAttempt([]);
            self::assertSame(200, $this->getResponseStatus($abort), '取消未确认尝试必须成功');
            self::assertStringContainsString('"ok":true', $this->getResponseContent($abort));

            $postForm();
            $_SERVER['REQUEST_URI'] = '/app/buy';
            $second = (new BuyController(new Request()))->pay([]);

            self::assertSame(302, $this->getResponseStatus($second), '取消后复投须再发收银台');
            self::assertStringNotContainsString('请勿重复付款', $this->getResponseContent($second));
            parse_str((string) parse_url($this->getResponseHeaders($second)['Location'] ?? '', PHP_URL_QUERY), $q2);
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) ($q2['checkout_id'] ?? ''));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber]);
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /**
     * #412：wx_payment_intents.status=created（provider 已接手、回执未到）时，
     * 即使本会话没有 CheckoutWindow latch，复投也必须拦停为 409（跨会话兜底）。
     */
    public function testBuyRepostWithServerSideIntentIsRejectedWithoutSessionLatch(): void
    {
        $openid = 'oTEST_REPOST_INT_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;

        $postForm = function (): void {
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'CAT',
                'pet_name' => '旺财',
                'contact_phone' => '13900139001',
                'contact_name' => '李女士',
                'lost_date' => '2026-09-28',
                'lost_area' => '上海市 徐汇区',
            ]);
        };

        $postForm();
        $first = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($first));
        parse_str((string) parse_url($this->getResponseHeaders($first)['Location'] ?? '', PHP_URL_QUERY), $q1);
        $firstRow = wxc_test_live_checkout_row((string) ($q1['checkout_id'] ?? ''));
        self::assertIsArray($firstRow);
        $orderNumber = (string) $firstRow['order_number'];

        try {
            // 跨会话场景：无 session latch，但 intent 表已有 created 行（provider 已接手）。
            $this->db->executeTestSql(
                "INSERT INTO wx_payment_intents (out_trade_no, channel, amount, plan_type, phone, owner_openid, status) VALUES (?, 'alipay', 138, 'standard', '13900139001', ?, 'created')",
                [$orderNumber, $openid]
            );

            $postForm();
            $second = (new BuyController(new Request()))->pay([]);

            self::assertSame(409, $this->getResponseStatus($second), '服务端 intent in-flight 也必须拦停复投');
            self::assertStringContainsString('请勿重复付款', $this->getResponseContent($second));

            $rows = $this->db->getAll(
                'SELECT order_number, order_state FROM wx_submitted_info WHERE openid = ?',
                [$openid]
            );
            self::assertSame([$orderNumber], array_column($rows, 'order_number'), '复投不得另立订单');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber]);
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    /** @dataProvider cancellationPrincipals */
    public function testBrowserAbortCannotPermitAnotherPurchaseWhileProviderOutcomeUnknown(bool $anonymous): void
    {
        $openid = $anonymous ? '' : 'oTEST_ABORT_' . bin2hex(random_bytes(4));
        if ($openid !== '') { $this->seedActiveUser($openid); }
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;

        $postForm = function (): void {
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'CAT',
                'pet_name' => '旺财',
                'contact_phone' => '13900139001',
                'contact_name' => '李女士',
                'description'=>'请帮忙留意',
                'pay_photos'=>['https://img.weixunchong.com/pet.jpg'],
                'lost_date' => '2026-09-28',
                'lost_area' => '上海市 徐汇区',
            ]);
        };

        $postForm();
        $first = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($first));
        parse_str((string) parse_url($this->getResponseHeaders($first)['Location'] ?? '', PHP_URL_QUERY), $q1);
        $firstRow = wxc_test_live_checkout_row((string) ($q1['checkout_id'] ?? ''));
        self::assertIsArray($firstRow);
        $orderNumber = (string) $firstRow['order_number'];

        try {
            // 跨会话场景：无 session latch，但 intent 表已有 created 行（provider 已接手）。
            $this->db->executeTestSql(
                "INSERT INTO wx_payment_intents (out_trade_no, channel, amount, plan_type, phone, owner_openid, status) VALUES (?, 'alipay', 138, 'standard', '13900139001', ?, 'created')",
                [$orderNumber, $openid !== '' ? $openid : null]
            );
            self::assertTrue(wxc_test_lock_checkout((string) $q1['checkout_id']));
            $this->replacePost(['csrf_token'=>CsrfProtection::refreshToken(),'checkout_id'=>(string) $q1['checkout_id']]);
            $abort=(new PaymentCheckoutController(new Request()))->abortAttempt([]);
            self::assertSame(200,$this->getResponseStatus($abort));
            self::assertTrue(CheckoutWindow::pendingForOrder($orderNumber), 'Browser exit must preserve an uncertain provider latch');

            $postForm();
            $_POST['contact_phone']='13900139002';
            $second = (new BuyController(new Request()))->pay([]);

            self::assertSame(409, $this->getResponseStatus($second), '服务端 intent in-flight 也必须拦停复投');
            self::assertStringContainsString('请勿重复付款', $this->getResponseContent($second));

            $rows = $this->db->getAll(
                'SELECT order_number, order_state FROM wx_submitted_info WHERE openid = ?',
                [$openid]
            );
            self::assertSame($anonymous ? [] : [$orderNumber], array_column($rows, 'order_number'), '复投不得另立订单');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber]);
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function cancellationPrincipals(): array { return [[false],[true]]; }

    /**
     * #412：改动表单字段（手机号）后复投——绑定订单不可复用，旧未付单被超驰
     * 取消（已关闭），新单立为新待支付行；同一属主至多一笔可支付单。
     */
    public function testBuyRepostWithChangedPhoneSupersedesPendingOrder(): void
    {
        $openid = 'oTEST_REPOST_CHG_' . bin2hex(random_bytes(4));
        $this->seedActiveUser($openid);
        $this->bootRequestContext('POST');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;

        $postForm = function (string $phone): void {
            $this->replacePost([
                'csrf_token' => CsrfProtection::refreshToken(),
                'agreement_confirmed' => '1',
                'plan_type' => 'standard',
                'species' => 'CAT',
                'pet_name' => '旺财',
                'contact_phone' => $phone,
                'contact_name' => '李女士',
                'lost_date' => '2026-09-28',
                'lost_area' => '上海市 徐汇区',
            ]);
        };

        $postForm('13900139001');
        $first = (new BuyController(new Request()))->pay([]);
        self::assertSame(302, $this->getResponseStatus($first));
        parse_str((string) parse_url($this->getResponseHeaders($first)['Location'] ?? '', PHP_URL_QUERY), $q1);
        $firstRow = wxc_test_live_checkout_row((string) ($q1['checkout_id'] ?? ''));
        self::assertIsArray($firstRow);
        $oldOrder = (string) $firstRow['order_number'];

        $newOrder = '';
        try {
            $postForm('13800138000');
            $second = (new BuyController(new Request()))->pay([]);
            self::assertSame(302, $this->getResponseStatus($second));
            parse_str((string) parse_url($this->getResponseHeaders($second)['Location'] ?? '', PHP_URL_QUERY), $q2);
            $secondRow = wxc_test_live_checkout_row((string) ($q2['checkout_id'] ?? ''));
            self::assertIsArray($secondRow);
            $newOrder = (string) $secondRow['order_number'];
            self::assertNotSame($oldOrder, $newOrder, '字段改动后的复投必须另立订单号');

            $rows = $this->db->getAll(
                'SELECT order_number, order_state, pay_number FROM wx_submitted_info WHERE openid = ? ORDER BY order_number',
                [$openid]
            );
            self::assertCount(2, $rows, '超驰后：旧单已关闭 + 新单待支付，共两行');
            $byNumber = [];
            foreach ($rows as $row) {
                $byNumber[(string) $row['order_number']] = $row;
            }
            self::assertSame('CANCELED', $byNumber[$oldOrder]['order_state'] ?? '', '旧未付单须被超驰取消');
            self::assertSame('PENDINGPAY', $byNumber[$newOrder]['order_state'] ?? '', '新单须为待支付');
            self::assertSame('13800138000', $byNumber[$newOrder]['pay_number'] ?? '', '新单载荷须为本次提交');
        } finally {
            foreach ([$oldOrder, $newOrder] as $n) {
                if ($n !== '') {
                    $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$n]);
                }
            }
        }
    }

    /**
     * #411：旧式 /app/buy 链接对「已登录属主 + 可支付订单」直接走统一续付口径，
     * 不再被失效 agreement_token 甩进 404。
     */
    public function testLegacyBuyResumeOwnerPayableOrderIgnoresDeadToken(): void
    {
        $openid = 'oTEST_LEGACY_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid, [
            'pay_number' => '13900139001',
            'pay_plan' => 138,
            'vip_days' => 3,
        ]);
        $this->bootRequestContext('GET');
        $_SERVER['REQUEST_URI'] = '/app/buy';
        $_SESSION['OPENID'] = $openid;
        $this->replaceGet([
            'order_number' => $orderNumber,
            'plan_type' => 'standard',
            'method' => 'alipay',
            'phone' => '13900139001',
            'agreement_token' => 'dead-token',
        ]);

        try {
            $response = (new BuyController(new Request()))->pay([]);
            self::assertSame(302, $this->getResponseStatus($response), '属主可支付订单必须续付成功');
            $location = (string) ($this->getResponseHeaders($response)['Location'] ?? '');
            self::assertStringContainsString('/app/payment/checkout?checkout_id=', $location);
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testCheckoutProofFailsClosedInFreshSession(): void
    {
        $openid = 'oTEST_RESUME_SESSION_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $this->replaceGet(['order_number' => $orderNumber, 'method' => 'select']);
            $resume = $this->makeController()->checkout();
            self::assertSame(302, $this->getResponseStatus($resume));
            parse_str((string) parse_url($this->getResponseHeaders($resume)['Location'] ?? '', PHP_URL_QUERY), $query);
            $checkoutId = (string) ($query['checkout_id'] ?? '');
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $checkoutId);

            $this->bootRequestContext('GET');
            $this->replaceGet(['checkout_id' => $checkoutId, 'method' => 'select']);
            $response = $this->makeController()->checkout();

            self::assertSame(400, $this->getResponseStatus($response));
            self::assertStringContainsString('支付会话已失效', $this->getResponseContent($response));
            self::assertNull(wxc_test_live_checkout_row($checkoutId));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumePaidOrderRedirectsToOrders(): void
    {
        $openid = 'oTEST_PAID_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;
        $orderNumber = $this->insertOrder($openid, [
            'pay_time_stamp' => time() - 100, // 已支付
            'order_state'    => 'USING',
        ]);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $_GET['order_number'] = $orderNumber;
            // 不传 agreement_token → 走 resume → resolveEffectivePayTimestamp > 0

            $response = $this->makeController()->checkout();

            self::assertSame(302, $this->getResponseStatus($response));
            $headers = $this->getResponseHeaders($response);
            $location = $headers['Location'] ?? '';
            self::assertSame('/app/orders', $location,
                '已支付订单 resume 只能跳用户中心，不能把订单号作为私有成功页凭据');
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumeOutOfWindowOrderShowsClosedRecovery(): void
    {
        $openid = 'oTEST_EXPIRED_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;
        // 提交时间 > 30min ago → 不在 resume window 内
        $orderNumber = $this->insertOrder($openid, [
            'submit_time' => date('Y-m-d H:i:s', time() - 3600),
        ]);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $_GET['order_number'] = $orderNumber;

            $response = $this->makeController()->checkout();

            self::assertSame(410, $this->getResponseStatus($response));
            self::assertStringContainsString('已关闭', $this->getResponseContent($response));
            self::assertStringContainsString('重新购买', $this->getResponseContent($response));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumeCanceledOrderShowsClosedRecovery(): void
    {
        $openid = 'oTEST_CANCELED_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;
        $orderNumber = $this->insertOrder($openid, [
            'order_state' => 'CANCELED',
        ]);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $_GET['order_number'] = $orderNumber;

            $response = $this->makeController()->checkout();

            self::assertSame(410, $this->getResponseStatus($response));
            self::assertStringContainsString('已关闭', $this->getResponseContent($response));
            self::assertStringContainsString('重新购买', $this->getResponseContent($response));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    public function testResumeNonExistentOrderFallsBackToBuy(): void
    {
        $openid = 'oTEST_NOEXIST_' . bin2hex(random_bytes(4));
        $_SESSION['OPENID'] = $openid;

        $this->bootRequestContext('GET');
        $_SESSION['OPENID'] = $openid;
        $_GET['order_number'] = '20260427121212aaaaaaaa'; // 14 数字 + 8 hex 但不存在

        $response = $this->makeController()->checkout();

        self::assertSame(302, $this->getResponseStatus($response));
        $headers = $this->getResponseHeaders($response);
        self::assertSame('/app/buy', $headers['Location'] ?? '',
            '不存在订单应 fallback /app/buy');
    }

    public function testResumeInvalidPersistedPhoneShowsClosedRecovery(): void
    {
        $openid = 'oTEST_BADPHONE_' . bin2hex(random_bytes(4));
        $orderNumber = $this->insertOrder($openid, ['pay_number' => '123']);

        try {
            $this->bootRequestContext('GET');
            $_SESSION['OPENID'] = $openid;
            $_GET['order_number'] = $orderNumber;

            $response = $this->makeController()->checkout();

            self::assertSame(410, $this->getResponseStatus($response));
            self::assertStringContainsString('已关闭', $this->getResponseContent($response));
            self::assertStringContainsString('重新购买', $this->getResponseContent($response));
        } finally {
            $this->db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        }
    }

    // ── BUG-1 regression (2026-05-02)：跨支付方式切换时 auto_use / species 必须透传 ──
    // 独立网关页（pages/payment/wechat|alipay|wechat_jsapi）2026-07-03 删除后，
    // 跨方式切换 = 收银台半屏面板关闭重选（auto_use/species 留在 checkout 表单 hidden 字段），
    // 5 个死页面 fallback-URL 渲染测试随页面一并移除；保留 source-grep 测试守住
    // CheckoutHandoff 向统一下单页注入 autoUse/species。

    private function renderPaymentViewWithData(string $view, array $data): string
    {
        require_once APP_ROOT . '/core/View.php';
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        return View::renderPartial($view, $data);
    }

    public function testAllHandlersInjectAutoUseAndSpeciesIntoView(): void
    {
        $this->bootRequestContext('GET');
        $orderNumber = '20260721120000abcdef12';
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replaceGet([
            'order_number' => $orderNumber,
            'phone' => $phone,
            'plan_type' => 'standard',
            'agreement_token' => $token,
            'auto_use' => '1',
            'species' => 'CAT',
        ]);

        $response = $this->makeController()->checkout();
        $html = $this->getResponseContent($response);
        self::assertStringContainsString('name="auto_use" value="1"', $html);
        self::assertStringContainsString('name="species" value="CAT"', $html);
        self::assertStringContainsString('猫咪', $html);
    }

    // ─────────────────────────────────────────────────────────────
    // Select 视图：下单页（2026-06-02）
    //
    // GET /payment/checkout 默认只展示金额与支付方式，不预生成 mwebUrl /
    // alipayForm / JSAPI payload。用户点击「立即支付」后 POST pay_method，
    // CheckoutHandoff 再按当前 UA 选择具体 provider handoff。
    // ─────────────────────────────────────────────────────────────

    private function selectViewDefaultData(array $overrides = []): array
    {
        $methods = [
            [
                'key' => 'alipay',
                'label' => '支付宝支付',
                'desc' => '',
                'method' => 'alipay',
                'icon' => '支',
                'tone' => 'alipay',
            ],
            [
                'key' => 'wechat_h5',
                'label' => '微信支付',
                'desc' => '',
                'method' => 'wechat_h5',
                'icon' => '微',
                'tone' => 'wechat',
            ],
        ];

        $summary = [
            'planType' => 'standard',
            'planName' => '测试服务',
            'validDays' => 7,
            'price' => 9.9,
            'phone' => '13900139000',
            'maskedPhone' => '139****9000',
            'contactName' => '王大拿',
            'species' => 'CAT',
            'speciesLabel' => '猫咪',
            'petName' => '豆包',
            'breed' => '狸花猫',
            'gender' => '公',
            'color' => '橘白',
            'size' => '中型',
            'lostDate' => '2026-06-01',
            'lostArea' => '上海市 浦东新区',
            'lostLocation' => '世纪公园北门',
            'photoCount' => 3,
            'autoUse' => 1,
        ];

        return array_merge([
            'context' => 'mobile',
            'methods' => $methods,
            'summary' => $summary,
            'defaultMethodKey' => 'alipay',
            'orderNumber' => '20260602123456abcdef01',
            'orderName' => '测试服务',
            'price' => 9.9,
            'phone' => '13900139000',
            'planType' => 'standard',
            'agreementToken' => 'test_token',
            'autoUse' => 1,
            'species' => 'CAT',
        ], $overrides);
    }

    public function testSelectViewRendersCashierAndBothPaymentMethods(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'checkoutId' => 'co_test_select',
        ]));

        self::assertStringContainsString('weui-pay', $html, '应用 weui-pay 容器');
        self::assertStringContainsString('id="checkoutCountdownLabel">请在', $html);
        self::assertStringContainsString('id="checkoutCountdownSuffix">内支付', $html);
        self::assertStringContainsString('id="checkoutCountdownAnnouncement" class="u-offscreen" role="status" aria-live="polite"', $html);
        self::assertStringNotContainsString('id="checkoutCountdown" aria-hidden="true"', $html);
        self::assertMatchesRegularExpression('/role="timer" aria-label="交易剩余时间 [^"]+"/', $html);
        self::assertStringContainsString('支付方式', $html);
        self::assertStringContainsString('立即支付 ¥9.90', $html);
        self::assertStringContainsString('checkoutCountdown', $html);
        self::assertStringContainsString('¥</small>9.90', $html);
        self::assertSame(1, preg_match_all('/<h1\b/i', $html), 'checkout 必须恰有一个 h1');
        self::assertStringContainsString('class="weui-header bg-white checkout-topbar"', $html);
        self::assertStringContainsString('class="checkout-back" href="/app/" referrerpolicy="no-referrer" aria-label="返回修改服务信息"><span class="icon icon-109" aria-hidden="true"></span></a>', $html);
        self::assertStringNotContainsString('微寻宠', $html);
        self::assertStringNotContainsString('微寻宠收银台', $html);
        self::assertStringContainsString('服务信息', $html);
        self::assertStringContainsString('测试服务 · 豆包', $html);
        self::assertSame(
            0,
            substr_count($html, '支付成功后补全信息，即可生成寻宠素材。')
        );
        self::assertStringNotContainsString('支付成功后生成寻宠服务权益', $html);
        self::assertSame(
            1,
            substr_count($html, '付款确认后将开始生成寻宠素材。')
        );
        self::assertStringNotContainsString('class="checkout-edit-link"', $html);
        self::assertStringContainsString('查看其他信息（8 项）', $html);
        self::assertStringContainsString('支付超时通知', $html);
        self::assertStringContainsString('重新打开收银台', $html);
        self::assertStringNotContainsString('确认付款结果', $html);
        self::assertStringNotContainsString('id="checkoutTimeoutExit"', $html);
        self::assertStringNotContainsString('未扣款，已填信息已保留。', $html);
        self::assertStringNotContainsString('href="/app/orders"', $html);
        self::assertStringContainsString('王大拿', $html);
        self::assertStringContainsString('139****9000', $html);
        self::assertStringContainsString('豆包', $html);
        self::assertStringContainsString('狸花猫', $html);
        self::assertStringContainsString('橘白', $html);
        self::assertStringContainsString('3 张照片', $html);
        self::assertStringNotContainsString('暂不支付', $html);
        self::assertStringNotContainsString(View::displayId('20260602123456abcdef01'), $html);

        self::assertStringContainsString('<form id="paymentSelectForm"', $html);
        self::assertStringContainsString('method="post" action="/app/payment/checkout"', $html);
        self::assertStringContainsString('name="checkout_id" value="co_test_select"', $html);
        self::assertStringNotContainsString('name="order_number"', $html);
        self::assertStringNotContainsString('name="plan_type"', $html);
        self::assertStringNotContainsString('name="phone"', $html);
        self::assertStringNotContainsString('name="agreement_token"', $html);
        self::assertStringNotContainsString('name="auto_use"', $html);
        self::assertStringNotContainsString('name="species"', $html);
        self::assertStringContainsString('name="pay_method"', $html);
        self::assertStringContainsString('value="alipay" data-tone="alipay" data-button-label="立即支付 ¥9.90"', $html);
        self::assertStringContainsString('value="wechat_h5" data-tone="wechat" data-button-label="立即支付 ¥9.90"', $html);
        self::assertMatchesRegularExpression('/name="pay_method"[^>]*value="alipay"[^>]*checked/', $html);
        self::assertMatchesRegularExpression('/name="pay_method"[^>]*value="wechat_h5"/', $html);
        preg_match_all('/id="payMethod_([a-z0-9_]+)"/', $html, $methodMatches);
        self::assertSame(['alipay', 'wechat_h5'], $methodMatches[1]);
        self::assertStringContainsString('payment-brand-icon--wechat" viewBox="0 0 1024 1024"', $html);
        self::assertStringContainsString('M896.002399 0 127.997601 0C57.597193 0 0 57.597193', $html);
        self::assertStringContainsString('payment-brand-icon--alipay" viewBox="165 165 695 695"', $html);
        self::assertStringNotContainsString('跳转微信' . '完成付款', $html);
        self::assertStringNotContainsString('跳转支付宝完成付款', $html);
        self::assertStringNotContainsString('打开支付宝后扫码付款', $html);

        self::assertStringNotContainsString('wx.tenpay.com', $html, '未拉起支付前不应预生成微信 mwebUrl');
        self::assertStringNotContainsString('mapi.alipay.com', $html, '未拉起支付前不应内嵌支付宝表单');
        self::assertStringNotContainsString('wechatJsapiPaymentData', $html);
    }

    public function testSelectViewRendersUrgentCountdownCopy(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'checkoutId' => 'co_test_urgent_countdown',
            'remainingSeconds' => 35,
        ]));

        self::assertStringContainsString('id="checkoutCountdownLabel">支付即将超时，请在', $html);
        self::assertStringContainsString('id="checkoutCountdownSuffix">内支付', $html);
        self::assertStringContainsString('id="checkoutCountdown"', $html);
        self::assertStringContainsString('>00:35<', $html);
        self::assertStringNotContainsString('id="checkoutCountdown" hidden', $html);
    }

    public function testSelectViewRendersExpiredCountdownCopy(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'checkoutId' => 'co_test_expired_countdown',
            'remainingSeconds' => 0,
        ]));

        self::assertStringContainsString('id="checkoutCountdownLabel">付款时间已过。请刷新页面查看付款结果。', $html);
        self::assertStringContainsString('id="checkoutCountdownSuffix">', $html);
        self::assertStringNotContainsString('id="checkoutCountdownSuffix">内支付', $html);
        self::assertStringContainsString('id="checkoutCountdown" data-remaining-seconds="0"', $html);
        self::assertStringContainsString('id="checkoutCountdown" data-remaining-seconds="0" data-total-seconds="0"', $html);
        self::assertMatchesRegularExpression('/id="checkoutCountdown"[^>]* hidden/', $html);
        self::assertStringNotContainsString('>00:00<', $html);
    }

    public function testSelectViewRendersNonAutoUseCopyExclusively(): void
    {
        $data = $this->selectViewDefaultData([
            'autoUse' => 0,
            'checkoutId' => 'co_test_non_auto_use',
        ]);
        $data['summary']['autoUse'] = 0;

        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $data);

        self::assertSame(
            1,
            substr_count($html, '付款确认后将开始生成寻宠素材。')
        );
        self::assertStringNotContainsString('自动核销', $html);
        self::assertStringNotContainsString('发布页', $html);
    }

    public function testSelectViewHonorsWechatOnlyContext(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'context' => 'wechat_inapp',
            'methods' => [[
                'key' => 'wechat_jsapi',
                'label' => '微信支付',
                'desc' => '',
                'method' => 'wechat_jsapi',
                'icon' => '微',
                'tone' => 'wechat',
            ]],
            'defaultMethodKey' => 'wechat_jsapi',
        ]));

        self::assertStringContainsString('微信支付', $html);
        self::assertStringNotContainsString('公众号内直接调起支付', $html);
        self::assertStringNotContainsString('支付宝支付', $html);
        self::assertMatchesRegularExpression('/name="pay_method"[^>]*type="hidden"[^>]*value="wechat_jsapi"/', $html);
    }

    public function testDirectJsapiGatewayRendersVisiblePanelForRuntimeScript(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'openGateway' => true,
            'gatewayType' => 'wechat_jsapi',
            'gateway' => [
                'type' => 'wechat_jsapi',
                'jsApiParameters' => json_encode(['timeStamp' => '123'], JSON_UNESCAPED_SLASHES),
            ],
            'checkoutId' => 'co_test_jsapi',
            'jsApiParameters' => json_encode(['timeStamp' => '123'], JSON_UNESCAPED_SLASHES),
        ]));

        foreach (['wechatJsapiPaymentData', 'statusAnnouncement', 'countdownText', 'statusBlock', 'payNowButton'] as $needle) {
            self::assertStringContainsString($needle, $html);
        }
        self::assertStringContainsString('payment-cashier--jsapi', $html);
        self::assertStringNotContainsString('id="statusText"', $html, 'jsapi 面板不再渲染与 statusAnnouncement 重复的状态行');
        self::assertStringContainsString('微信支付剩余时间', $html);
        self::assertStringContainsString('等待打开微信支付', $html);
        self::assertStringNotContainsString('id="statusText" role="status"', $html);
        self::assertStringContainsString('id="statusBlock" role="status" aria-live="polite" aria-atomic="true"', $html);
    }

    public function testSelectViewPcWechatNativeOnlyShowsWechatPayText(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'context' => 'pc',
            'methods' => [[
                'key' => 'wechat_native',
                'label' => '微信支付',
                'desc' => '',
                'method' => 'wechat_native',
                'icon' => '扫',
                'tone' => 'wechat',
            ]],
            'defaultMethodKey' => 'wechat_native',
        ]));

        self::assertStringContainsString('微信支付', $html);
        self::assertStringNotContainsString('微信扫码支付', $html);
        self::assertStringNotContainsString('展示二维码，微信扫一扫', $html);
        self::assertStringNotContainsString('checkout-method__meta', $html);
        self::assertMatchesRegularExpression('/name="pay_method"[^>]*type="hidden"[^>]*value="wechat_native"/', $html);
    }

    public function testSelectViewPcAlipayOnlyShowsAlipayPayText(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'context' => 'pc',
            'methods' => [[
                'key' => 'alipay',
                'label' => '支付宝支付',
                'desc' => '',
                'method' => 'alipay',
                'icon' => '支',
                'tone' => 'alipay',
            ]],
            'defaultMethodKey' => 'alipay',
        ]));

        self::assertStringContainsString('支付宝支付', $html);
        self::assertStringNotContainsString('打开支付宝后扫码付款', $html);
        self::assertStringNotContainsString('跳转支付宝完成付款', $html);
        self::assertStringNotContainsString('checkout-method__meta', $html);
        self::assertMatchesRegularExpression('/name="pay_method"[^>]*type="hidden"[^>]*value="alipay"/', $html);
    }

    public function testSelectViewHonorsAlipayOnlyContext(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'context' => 'alipay_inapp',
            'methods' => [[
                'key' => 'alipay',
                'label' => '支付宝支付',
                'desc' => '支付宝内完成付款',
                'method' => 'alipay',
                'icon' => '支',
                'tone' => 'alipay',
            ]],
            'defaultMethodKey' => 'alipay',
        ]));

        self::assertStringContainsString('支付宝支付', $html);
        self::assertStringNotContainsString('微信支付', $html);
        self::assertMatchesRegularExpression('/name="pay_method"[^>]*type="hidden"[^>]*value="alipay"/', $html);
    }

    public function testSelectViewDisablesSubmitWhenNoMethodsProvided(): void
    {
        $html = $this->renderPaymentViewWithData('pages/payment/checkout', $this->selectViewDefaultData([
            'methods' => [],
        ]));

        self::assertStringContainsString('weui-btn_disabled', $html);
        self::assertMatchesRegularExpression('/id="xcPayConfirm"[^>]*disabled/', $html);
        self::assertStringNotContainsString('name="pay_method"', $html);
    }

    public function testPaymentSelectJsOnlySubmitsAfterChosenMethod(): void
    {
        $checkoutJs = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-checkout.js');

        self::assertStringContainsString("document.getElementById('paymentSelectForm')", $checkoutJs);
        self::assertStringContainsString('input[name="pay_method"]:checked', $checkoutJs);
        self::assertStringContainsString('function syncPayButtonLabel()', $checkoutJs);
        self::assertStringContainsString("checked.getAttribute('data-button-label')", $checkoutJs);
        self::assertStringContainsString('checkoutCountdown', $checkoutJs);
        self::assertStringNotContainsString('checkoutGatewayMask', $checkoutJs);
        self::assertStringContainsString('announcedCountdownMilestones', $checkoutJs);
        self::assertStringContainsString('seconds === 60 || seconds === 10 || seconds === 0', $checkoutJs);
        self::assertStringContainsString('result.redirect || pageData.successUrl', $checkoutJs);
        self::assertStringContainsString('lockSubmit()', $checkoutJs);
        self::assertStringContainsString('btn.disabled = true', $checkoutJs);
        self::assertStringNotContainsString('waitForDeliveredVoucher', $checkoutJs);
    }

    public function testPaymentPollerCompletesOnlyAfterPaymentConfirmed(): void
    {
        $pollerJs = (string) file_get_contents(APP_ROOT . '/assets/js/pages/payment-status-poller.js');
        self::assertStringContainsString('json.payment_confirmed === true', $pollerJs);
        self::assertStringContainsString("finish(json.voucher_code || '');", $pollerJs);
        self::assertStringNotContainsString("json.status === 'paid_processing'", $pollerJs);
        self::assertStringNotContainsString("json.status === 'paid' && json.voucher_code", $pollerJs);

        foreach (['payment-wechat-jsapi.js', 'payment-wechat.js'] as $file) {
            $pageJs = (string) file_get_contents(APP_ROOT . '/assets/js/pages/' . $file);
            self::assertStringContainsString('WXCPaymentPoller.createStatusPoller', $pageJs,
                $file . ' 须委托共享 poller，不得自建轮询状态机');
            self::assertStringNotContainsString('json.status', $pageJs,
                $file . ' 不得自带终态判断（防止与 poller 口径漂移）');
        }
    }

    public function testPaymentStatusPollingHasRetryBudgetBeyondExactCadence(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/PaymentController.php');
        $e2e = (string) file_get_contents(APP_ROOT . '/tests/e2e/payment-check-status.js');

        self::assertStringContainsString("isRateLimitExceeded('check_status', 10, 30)", $source);
        self::assertStringContainsString("->header('Retry-After', '30')", $source);
        self::assertStringNotContainsString('res.status === 403 || res.status === 429', $e2e);
        self::assertStringNotContainsString('res.status === 400 || res.status === 429', $e2e);
    }
}

final class PaymentCheckoutOwnerProbeHandoff extends CheckoutHandoff
{
    /** @var array<int,string> */
    public array $events = [];
    private ?string $authResult;
    private bool $clearSession;
    private bool $throwOnDraft;

    public function __construct(?string $authResult, bool $clearSession, bool $throwOnDraft)
    {
        $this->authResult = $authResult;
        $this->clearSession = $clearSession;
        $this->throwOnDraft = $throwOnDraft;
    }

    protected function getAuthenticatedOpenId(): ?string
    {
        $this->events[] = 'auth';
        if ($this->clearSession) {
            unset($_SESSION['OPENID']);
        }
        return $this->authResult;
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        $this->events[] = 'draft:' . $ownerOpenid;
        if ($this->throwOnDraft) {
            throw new RuntimeException('draft lookup probe');
        }
        return null;
    }
}

class PaymentCheckoutAnonymousHandoff extends CheckoutHandoff
{
    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        return null;
    }
}

final class PaymentCheckoutMethodCaptureHandoff extends PaymentCheckoutAnonymousHandoff
{
    protected function createGateway(string $method): ?PaymentGateway
    {
        // Method resolution is independent of local signing credentials.
        return new PaymentCheckoutCaptureGateway();
    }

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        return 'checkout-method-owner';
    }

    public string $method = '';

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        $this->method = $method;
        return false;
    }
}

final class PaymentCheckoutDraftCaptureHandoff extends CheckoutHandoff
{
    private ?string $ownerOpenid;
    public ?int $draftId = null;

    public function __construct(?string $ownerOpenid)
    {
        $this->ownerOpenid = $ownerOpenid;
    }

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return $this->ownerOpenid === null
            ? ['state' => 'anonymous', 'openid' => '']
            : ['state' => 'active', 'openid' => $this->ownerOpenid];
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        $this->draftId = $draftId;
        return true;
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        return true;
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        return new PaymentCheckoutCaptureGateway();
    }
}

final class PaymentCheckoutCaptureGateway implements PaymentGateway
{
    public function build(CheckoutContext $ctx): array
    {
        return [
            'type' => 'alipay',
            'theme' => 'alipay',
            'gateway' => ['mode' => 'pc', 'payForm' => '<form></form>'],
            'extraJs' => [],
        ];
    }
}

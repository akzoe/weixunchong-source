<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/BuyController.php';
require_once __DIR__ . '/../../controllers/OrderController.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/tests/unit/support/checkout_window_lookup.php';

/**
 * BuyController::successPage — H5 匿名分支渲染契约（PR-4）
 *
 * 三条核心断言：
 *   1) user_openid IS NULL 的卡券请求 → 200 HTML（不再 302）
 *   2) 视图含订单号 / 卡券码 / 单一主操作 / POST 领取入口
 *   3) claim_token_hash 只在 CSRF POST 调用后填充，GET 渲染保持只读
 *
 * 反向断言（regression）：user_openid 非空时仍走旧 redirect 路径（不渲染匿名页）。
 */
final class BuyControllerSuccessPageTest extends IntegrationTestCase
{
    /** @var string[] 待清理的 voucher_code 列表 */
    private array $createdVoucherCodes = [];

    /** @var string[] 待清理的正式 order_number 列表 */
    private array $createdOrderNumbers = [];

    /** @var string[] 待清理的新交付订单号 */
    private array $createdDeliveryOrderNumbers = [];

    /** @var string[] 待清理的 legacy 凭证补偿失败订单号 */
    private array $createdLegacyFailureOrderNumbers = [];

    private string $rateLimitDir = '';
    private string $originalRateLimitDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        $appConfig = require APP_ROOT . '/config/app.php';
        View::init($appConfig['view']);

        $this->originalRateLimitDir = $this->rateLimiterStorageDir();
        $this->rateLimitDir = APP_ROOT . '/tmp/' . date('YmdHis') . '_buy_success_rate_limit_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->rateLimitDir, 0775, true);
        $this->setRateLimiterStorageDir($this->rateLimitDir);
        $this->resetRateLimiterState();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy/success';
        $_SERVER['REMOTE_ADDR'] = '10.250.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit-' . bin2hex(random_bytes(8));
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && !empty($this->createdDeliveryOrderNumbers)) {
            $placeholders = rtrim(
                str_repeat('?,', count($this->createdDeliveryOrderNumbers)),
                ','
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_pet_delivery_jobs WHERE delivery_id IN (SELECT id FROM wx_pet_deliveries WHERE out_trade_no IN ({$placeholders}))",
                $this->createdDeliveryOrderNumbers
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_pet_delivery_versions WHERE delivery_id IN (SELECT id FROM wx_pet_deliveries WHERE out_trade_no IN ({$placeholders}))",
                $this->createdDeliveryOrderNumbers
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_pet_deliveries WHERE out_trade_no IN ({$placeholders})",
                $this->createdDeliveryOrderNumbers
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_payment_intents WHERE out_trade_no IN ({$placeholders})",
                $this->createdDeliveryOrderNumbers
            );
        }
        if (isset($this->db) && !empty($this->createdLegacyFailureOrderNumbers)) {
            $placeholders = rtrim(
                str_repeat('?,', count($this->createdLegacyFailureOrderNumbers)),
                ','
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_pending_vouchers WHERE out_trade_no IN ({$placeholders})",
                $this->createdLegacyFailureOrderNumbers
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_payment_intents WHERE out_trade_no IN ({$placeholders})",
                $this->createdLegacyFailureOrderNumbers
            );
        }
        if (isset($this->db) && !empty($this->createdVoucherCodes)) {
            $placeholders = rtrim(str_repeat('?,', count($this->createdVoucherCodes)), ',');
            $this->db->executeTestSql(
                "DELETE FROM wx_voucher WHERE voucher_code IN ({$placeholders})",
                $this->createdVoucherCodes
            );
        }
        if (isset($this->db) && !empty($this->createdOrderNumbers)) {
            $placeholders = rtrim(str_repeat('?,', count($this->createdOrderNumbers)), ',');
            $this->db->executeTestSql(
                "DELETE FROM wx_submitted_info WHERE order_number IN ({$placeholders})",
                $this->createdOrderNumbers
            );
        }
        if (isset($this->db)) {
            $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', ['oPAYMENT_RETURN_OWNER']);
        }
        $this->createdVoucherCodes = [];
        $this->createdOrderNumbers = [];
        $this->createdDeliveryOrderNumbers = [];
        $this->createdLegacyFailureOrderNumbers = [];
        $this->setRateLimiterStorageDir($this->originalRateLimitDir);
        $this->resetRateLimiterState();
        $this->removeTree($this->rateLimitDir);
        $this->rateLimitDir = '';

        $this->resetRequestGlobals();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }

        parent::tearDown();
    }

    public function testAnonymousVoucherRendersSuccessView(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('wechat', '13812345678');
        $orderNumber = $this->seedCheckoutGuardForVoucher($voucherCode, '13812345678');

        $_GET['voucher_code'] = $voucherCode;
        $controller = new BuyController(new Request());
        $response = $controller->successPage([]);

        $status = $this->statusCode($response);
        $body   = $this->body($response);

        self::assertSame(200, $status, '匿名 voucher 应渲染 200，不应 302 跳转');
        self::assertStringContainsString($voucherCode, $body, '页面应展示卡券码');
        self::assertStringContainsString('付款成功', $body, '页面应包含成功标题');
        self::assertStringContainsString('id="qrcode"', $body, '应包含微信扫码引导 QR 容器');
        self::assertSame(1, substr_count($body, 'weui-btn_primary'), '成功页运行时只应有一个主操作');
        self::assertSame(1, substr_count($body, 'weui-btn_default'), '成功页应有一个独立返回操作');
        self::assertStringContainsString('id="successExitAction"', $body);
        self::assertStringContainsString('>返回首页</a>', $body);
        self::assertStringContainsString('assets/css/common.css', $body, '应加载公共 CSS');
        self::assertStringNotContainsString('css/pages/', $body, '不应加载页面专属 CSS');
        self::assertStringContainsString('js/pages/buy-success.js', $body, '应加载页面专属 JS');
        self::assertStringContainsString('assets/weui/js/qrcode.js', $body, '应加载 qrcode.js');
        self::assertStringContainsString('noindex', $body, '匿名成功页应 noindex');
        self::assertStringContainsString('data-claim-endpoint="/app/buy/claim-token"', $body, '应有 POST 领取入口');
        self::assertStringContainsString('data-order-number="' . $orderNumber . '"', $body, '应绑定当前订单号');
        self::assertStringNotContainsString('/app/voucher/claim?', $body, 'GET 渲染不应直接签发 claim_token');
        self::assertStringNotContainsString('/app/phone', $body, '不应再出现旧手机号绑定入口');
    }

    public function testPostIssuesClaimTokenSideEffect(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('alipay', '13900001234');
        $orderNumber = $this->seedCheckoutGuardForVoucher($voucherCode, '13900001234');

        $before = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertEmpty($before['claim_token_hash'] ?? '', '签发前 hash 应为空');

        $_GET['voucher_code'] = $voucherCode;
        (new BuyController(new Request()))->successPage([]);
        $afterGet = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertEmpty($afterGet['claim_token_hash'] ?? '', 'GET 渲染后 hash 仍应为空');

        $post = $this->postClaimToken($voucherCode, $orderNumber);
        self::assertSame(200, $this->statusCode($post));
        $postPayload = json_decode($this->body($post), true);
        self::assertIsArray($postPayload);
        self::assertStringContainsString('/app/voucher/claim?', (string) ($postPayload['claimUrl'] ?? ''));

        $after = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertNotEmpty($after['claim_token_hash'] ?? '', 'POST 后 claim_token_hash 应被填充');
        self::assertSame(64, strlen((string) $after['claim_token_hash']), 'sha256 hex 长度应为 64');
    }

    public function testAnonymousSuccessRefreshKeepsClaimQrAfterCheckoutGuardConsumed(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('alipay', '13900004567');
        $orderNumber = $this->seedCheckoutGuardForVoucher($voucherCode, '13900004567');

        $_GET['voucher_code'] = $voucherCode;
        $first = (new BuyController(new Request()))->successPage([]);
        $firstBody = $this->body($first);

        self::assertSame(200, $this->statusCode($first));
        self::assertStringContainsString('data-claim-endpoint="/app/buy/claim-token"', $firstBody, '首次成功页应展示 POST 领取入口');
        self::assertNotSame('', CheckoutGuard::getPhone($orderNumber), 'GET 成功页不应消费 checkout guard');

        $post = $this->postClaimToken($voucherCode, $orderNumber);
        self::assertSame(200, $this->statusCode($post));
        self::assertSame('', CheckoutGuard::getPhone($orderNumber), 'POST 生成 claim QR 后应消费 checkout guard');

        $hashAfterFirst = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );

        $second = (new BuyController(new Request()))->successPage([]);
        $secondBody = $this->body($second);

        self::assertSame(200, $this->statusCode($second), '同 session 刷新匿名成功页仍应可查看领取入口');
        self::assertStringContainsString('/app/voucher/claim?', $secondBody, '刷新后应复显同一个 claim QR');
        self::assertSame('', CheckoutGuard::getPhone($orderNumber), '刷新不应恢复已消费的 checkout guard');

        $hashAfterSecond = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertSame($hashAfterFirst['claim_token_hash'], $hashAfterSecond['claim_token_hash']);
    }

    public function testAnonymousVoucherWithoutCheckoutSessionCannotIssueClaimToken(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('alipay', '13900002222');

        $_GET['voucher_code'] = $voucherCode;
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(403, $this->statusCode($response));
        $after = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertEmpty($after['claim_token_hash'] ?? '', '无 checkout session 不应签发 claim_token');
    }

    public function testSuccessPageRejectsMismatchedSessionOpenid(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('wechat', '13800009999');
        $ownerOpenid = 'oOWNER_' . bin2hex(random_bytes(6));
        $this->db->update(
            'wx_voucher',
            ['user_openid' => $ownerOpenid],
            'voucher_code = ?',
            [$voucherCode]
        );

        $_SESSION['OPENID'] = 'oOTHER_' . bin2hex(random_bytes(6));
        $_GET['voucher_code'] = $voucherCode;

        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(403, $this->statusCode($response));
        $body = $this->body($response);
        self::assertStringContainsString('暂时无法确认支付结果', $body);
        self::assertStringNotContainsString('支付已收到', $body);
        self::assertStringContainsString('请勿重复付款', $body);
        self::assertStringContainsString('href="/app/"', $body);
        self::assertStringContainsString('href="/app/orders"', $body, '已登录会话的 403 恢复页须有第二入口');
    }

    public function testClaimTokenRateLimitedAfterBurst(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('alipay', '13900003333');
        $orderNumber = $this->seedCheckoutGuardForVoucher($voucherCode, '13900003333');
        $_SERVER['REMOTE_ADDR'] = '10.99.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit-rate-limit-' . bin2hex(random_bytes(8));

        $last = null;
        for ($i = 0; $i < 21; $i++) {
            $last = $this->postClaimToken($voucherCode, $orderNumber);
        }

        self::assertNotNull($last);
        self::assertSame(429, $this->statusCode($last));
        $payload = json_decode($this->body($last), true);
        self::assertIsArray($payload);
        self::assertStringContainsString('频繁', (string) ($payload['message'] ?? ''));
    }

    public function testOpenidBoundVoucherRequiresMatchingSessionSubject(): void
    {
        $voucherCode = $this->seedAnonymousVoucher('wechat', '13800001111');

        // 把这条 voucher 改成有 openid 的微信用户（保留其余字段）
        $this->db->update(
            'wx_voucher',
            ['user_openid' => 'oWX_TEST_BUY_PR4'],
            'voucher_code = ?',
            [$voucherCode]
        );

        $_GET['voucher_code'] = $voucherCode;
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(403, $this->statusCode($response), '已绑定 openid 的卡券不能被无会话 voucher_code 访问');
        self::assertStringNotContainsString('付款成功', $this->body($response));
        self::assertStringNotContainsString('href="/app/orders"', $this->body($response));
    }

    public function testOrdinaryPendingVoucherReturnFollowsToPendingUseList(): void
    {
        [$voucherCode, $outTradeNo] = $this->seedBoundVoucher(0, '');

        $_SESSION['OPENID'] = 'oPAYMENT_RETURN_OWNER';
        $this->replaceGet(['out_trade_no' => $outTradeNo]);
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/orders?status=pending_use', $this->location($response));
        self::assertStringNotContainsString($outTradeNo, $this->location($response));

        $this->replaceGet(['status' => 'pending_use']);
        $_SERVER['REQUEST_URI'] = '/app/orders?status=pending_use';
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();
        $target = (new OrderController(new Request()))->list();

        self::assertSame(200, $this->statusCode($target));
        self::assertStringContainsString(substr($voucherCode, -6), $this->body($target));
    }

    public function testUsedVoucherReturnFollowsToSubmittedOrderDetail(): void
    {
        [$voucherCode, $outTradeNo] = $this->seedBoundVoucher(0, '');
        $submittedOrderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $orderId = $this->db->insert('wx_submitted_info', [
            'order_number' => $submittedOrderNumber,
            'openid' => 'oPAYMENT_RETURN_OWNER',
            'pay_time_stamp' => time(),
            'submit_time' => date('Y-m-d H:i:s'),
            'vip_days' => 3,
            'pay_plan' => 138.00,
            'pay_petname' => '回跳测试宠物',
            'pay_number' => '13812345678',
            'pay_species' => 'CAT',
            'pay_photos' => '[]',
            'pay_content' => '',
            'trade_state' => 'SUCCESS',
            'order_state' => 'USING',
        ]);
        $this->createdOrderNumbers[] = $submittedOrderNumber;
        $this->db->update(
            'wx_voucher',
            ['status' => VoucherStatus::USED, 'order_id' => $orderId],
            'voucher_code = ?',
            [$voucherCode]
        );

        $_SESSION['OPENID'] = 'oPAYMENT_RETURN_OWNER';
        $this->replaceGet(['out_trade_no' => $outTradeNo]);
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/order?n=' . $submittedOrderNumber, $this->location($response));
        self::assertStringNotContainsString($outTradeNo, $this->location($response));

        $this->replaceGet(['n' => $submittedOrderNumber]);
        $_SERVER['REQUEST_URI'] = '/app/order?n=' . $submittedOrderNumber;
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit';
        $this->resetEnvDetectorCache();
        $target = (new OrderController(new Request()))->detail();

        self::assertSame(200, $this->statusCode($target));
        self::assertStringContainsString($submittedOrderNumber, $this->body($target));
    }

    public function testGatewayReturnBeforeVoucherCreationRequiresCheckoutGuard(): void
    {
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $this->replaceGet(['order_number' => $orderNumber]);

        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(403, $this->statusCode($response), '无 checkout session 的 order_number 不能进入 processing 成功页');
        self::assertStringNotContainsString('支付结果确认中', $this->body($response));
    }

    public function testGatewayReturnBeforeVoucherCreationRendersProcessingViewWithCheckoutGuard(): void
    {
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13800008888',
            138.0,
            'standard'
        );
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $response = (new BuyController(new Request()))->successPage([]);
        $body = $this->body($response);

        self::assertSame(200, $this->statusCode($response), '同 session 收银台返回时可渲染处理中页');
        self::assertStringContainsString('凭证正在生成', $body);
        self::assertStringNotContainsString('支付结果确认中', $body);
        self::assertStringContainsString($orderNumber, $body);
        self::assertStringContainsString(
            'href="/app/buy/success?checkout_id=' . $checkoutId . '"',
            $body,
            '处理中页刷新只能使用 checkout_id'
        );
        self::assertStringContainsString(
            'data-checkout-id="' . $checkoutId . '"',
            $body,
            '处理中页轮询只能使用 checkout_id'
        );
        self::assertStringNotContainsString(
            'data-poll-endpoint="/app/buy/claim-status" data-order-number=',
            $body
        );
        self::assertStringContainsString('刷新查看结果', $body);
        self::assertStringContainsString('class="weui-loading"', $body, '处理中页必须提供活动加载反馈');
        self::assertStringContainsString('id="successExitAction"', $body, '处理中页必须保留独立退出路径');
        self::assertStringNotContainsString('href="/app/orders"', $body, '匿名处理中用户不应被送往需要 OpenID 的订单列表');
        self::assertStringNotContainsString('/app/order?n=', $body);
    }

    public function testPendingVoucherRedirectsBoundOpenidToPendingUseList(): void
    {
        [$voucherCode, $outTradeNo] = $this->seedBoundVoucher(1, 'CAT');

        $_SESSION['OPENID'] = 'oPAYMENT_RETURN_OWNER';
        $this->replaceGet(['out_trade_no' => $outTradeNo]);
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/orders?status=pending_use', $this->location($response));
        self::assertStringNotContainsString($outTradeNo, $this->location($response));
        self::assertStringNotContainsString('/app/publish', $this->location($response));
        unset($voucherCode);
    }

    public function testPendingVoucherWithoutSpeciesAlsoGoesToPendingUseList(): void
    {
        [$voucherCode, $outTradeNo] = $this->seedBoundVoucher(1, '');

        $_SESSION['OPENID'] = 'oPAYMENT_RETURN_OWNER';
        $this->replaceGet(['out_trade_no' => $outTradeNo]);
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/orders?status=pending_use', $this->location($response));
        self::assertStringNotContainsString($outTradeNo, $this->location($response));
        unset($voucherCode);
    }

    public function testPendingDogVoucherGoesToPendingUseList(): void
    {
        [$voucherCode] = $this->seedBoundVoucher(1, 'DOG');

        $_SESSION['OPENID'] = 'oPAYMENT_RETURN_OWNER';
        $this->replaceGet(['voucher_code' => $voucherCode]);
        $response = (new BuyController(new Request()))->successPage([]);

        self::assertSame(302, $this->statusCode($response));
        self::assertSame('/app/orders?status=pending_use', $this->location($response));
        self::assertStringNotContainsString('/app/publish', $this->location($response));
    }

    private function seedManagedDelivery(string $status): string
    {
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(8));
        $this->createdDeliveryOrderNumbers[] = $orderNumber;
        $paymentIntentId = $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $orderNumber,
            'channel' => 'alipay',
            'amount' => 138.00,
            'plan_type' => 'standard',
            'phone' => '13900007890',
            'owner_openid' => null,
            'status' => 'matched',
        ]);
        $deliveryId = $this->db->insert('wx_pet_deliveries', [
            'payment_intent_id' => $paymentIntentId,
            'out_trade_no' => $orderNumber,
            'owner_openid' => null,
            'contact_phone' => '13900007890',
            'plan_type' => 'standard',
            'auto_public_authorized' => 0,
            'status' => $status,
            'current_version' => 1,
        ]);
        $this->db->insert('wx_pet_delivery_versions', [
            'delivery_id' => $deliveryId,
            'version_number' => 1,
            'snapshot_json' => json_encode([
                'species' => 'DOG',
                'photos' => ['https://img.weixunchong.com/pet.jpg'],
                'description' => '请帮忙留意。',
                'contact_name' => '王女士',
                'contact_phone' => '13900007890',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $orderNumber;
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

    public function testManagedDeliveryRefundedSuccessDoesNotOfferMaterialAccessOrClaimRecovery(): void
    {
        $orderNumber = $this->seedManagedDelivery(PetMaterialDelivery::REFUNDED);
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13900007890',
            138.0,
            'standard'
        );
        $this->replaceGet(['checkout_id' => $checkoutId]);

        $response = (new BuyController(new Request()))->successPage([]);
        $body = $this->body($response);

        self::assertSame(200, $this->statusCode($response));
        self::assertStringContainsString('退款已完成', $body);
        self::assertStringNotContainsString('付款成功', $body);
        self::assertStringNotContainsString('寻宠素材正在生成', $body);
        self::assertStringNotContainsString('weui-loading', substr($body, strpos($body, 'id="successHeroIcon"') - 100, 200));
        self::assertStringNotContainsString('claim_recovery=', $body);
        self::assertStringNotContainsString('/app/user/materials', $body);
        self::assertStringContainsString('返回首页', $body);
        self::assertEmpty($_SESSION['wxc_managed_delivery_claim_recoveries'] ?? []);
    }

    public function testManagedDeliverySuccessRequiresMatchingCheckoutId(): void
    {
        $orderNumber = $this->seedManagedDelivery(PetMaterialDelivery::GENERATING);
        $voucherCode = $this->seedAnonymousVoucher('alipay', '13900007890');
        $this->db->update(
            'wx_voucher',
            ['out_trade_no' => $orderNumber],
            'voucher_code = ?',
            [$voucherCode]
        );
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13900007890',
            138.0,
            'standard'
        );

        $this->replaceGet([
            'checkout_id' => $checkoutId,
            'order_number' => '20260101000000deadbeefdeadbeef',
            'voucher_code' => $voucherCode,
        ]);
        $response = (new BuyController(new Request()))->successPage([]);
        $body = $this->body($response);

        self::assertSame(200, $this->statusCode($response));
        self::assertStringContainsString('付款成功', $body);
        self::assertStringContainsString('寻宠素材正在生成', $body);
        self::assertMatchesRegularExpression('~/app/user/materials\?claim_recovery=[a-f0-9]{32}~', $body);
        self::assertStringContainsString('前往领取素材', $body);
        self::assertStringNotContainsString('20260101000000deadbeefdeadbeef', $body);
        foreach (['data-claim-endpoint', 'id="qrcode"', '/app/publish', '/app/voucher', $voucherCode] as $legacyOrPrivateValue) {
            self::assertStringNotContainsString($legacyOrPrivateValue, $body);
        }
        $voucher = $this->db->getRow(
            'SELECT claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertEmpty($voucher['claim_token_hash'] ?? '');
    }

    public function testManagedDeliverySuccessRejectsMissingInvalidAndCrossSessionCheckoutId(): void
    {
        $orderNumber = $this->seedManagedDelivery(PetMaterialDelivery::GENERATING);
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13900007891',
            138.0,
            'standard'
        );

        foreach ([
            ['order_number' => $orderNumber],
            ['checkout_id' => bin2hex(random_bytes(16))],
        ] as $query) {
            $this->replaceGet($query);
            $response = (new BuyController(new Request()))->successPage([]);
            self::assertSame(403, $this->statusCode($response));
            self::assertStringContainsString('请从原支付页面进入', $this->body($response));
            self::assertStringNotContainsString('寻宠素材正在生成', $this->body($response));
        }

        $this->resetRequestGlobals();
        $this->replaceGet(['checkout_id' => $checkoutId]);
        $response = (new BuyController(new Request()))->successPage([]);
        self::assertSame(403, $this->statusCode($response));
        self::assertStringContainsString('请从原支付页面进入', $this->body($response));
    }

    public function testLegacyFailureRecoveryKeepsOnlySameSessionOrderContext(): void
    {
        [$orderNumber, $checkoutId, $secrets] = $this->seedLegacyFailureRecovery();
        $this->replaceGet(['checkout_id' => $checkoutId]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy/claim-status';

        $statusResponse = (new BuyController(new Request()))->claimStatus([]);
        self::assertSame(200, $this->statusCode($statusResponse));
        $statusPayload = json_decode($this->body($statusResponse), true);
        self::assertSame(['success', 'state', 'recoveryUrl'], array_keys($statusPayload));
        self::assertSame(true, $statusPayload['success']);
        self::assertSame('failed', $statusPayload['state']);
        self::assertMatchesRegularExpression(
            '#^/app/buy/payment-recovery\?recovery_id=[a-f0-9]{32}$#',
            (string) $statusPayload['recoveryUrl']
        );
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $this->body($statusResponse));
        }

        parse_str((string) parse_url((string) $statusPayload['recoveryUrl'], PHP_URL_QUERY), $query);
        $recoveryId = (string) ($query['recovery_id'] ?? '');
        $this->replaceGet(['recovery_id' => $recoveryId]);
        $_SERVER['REQUEST_URI'] = '/app/buy/payment-recovery?recovery_id=' . $recoveryId;
        $firstRecovery = (new BuyController(new Request()))->paymentRecovery([]);
        $firstBody = $this->body($firstRecovery);

        self::assertSame(200, $this->statusCode($firstRecovery));
        self::assertSame('no-referrer', $this->header($firstRecovery, 'Referrer-Policy'));
        self::assertSame('no-store', $this->header($firstRecovery, 'Cache-Control'));
        self::assertStringContainsString('noindex,nofollow', $firstBody);
        self::assertStringContainsString($orderNumber, $firstBody);
        self::assertStringContainsString('data-copy-target="#recoveryOrderNumber"', $firstBody);
        self::assertStringContainsString('请保存订单号，联系客服时提供。', $firstBody);
        self::assertStringContainsString('客服联系方式暂不可用', $firstBody);
        self::assertStringNotContainsString('href="/app/user"', $firstBody);
        self::assertStringNotContainsString('前往人工核验', $firstBody);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $firstBody);
        }

        $this->replaceGet([]);
        $_SERVER['REQUEST_URI'] = '/app/';
        $this->replaceGet(['recovery_id' => $recoveryId]);
        $_SERVER['REQUEST_URI'] = '/app/buy/payment-recovery?recovery_id=' . $recoveryId;
        $laterRecovery = (new BuyController(new Request()))->paymentRecovery([]);
        self::assertSame(200, $this->statusCode($laterRecovery));
        self::assertStringContainsString($orderNumber, $this->body($laterRecovery));

        $this->resetRequestGlobals();
        $this->replaceGet(['recovery_id' => $recoveryId]);
        $_SERVER['REQUEST_URI'] = '/app/buy/payment-recovery?recovery_id=' . $recoveryId;
        $crossSessionRecovery = (new BuyController(new Request()))->paymentRecovery([]);
        self::assertSame(403, $this->statusCode($crossSessionRecovery));
        self::assertStringNotContainsString($orderNumber, $this->body($crossSessionRecovery));
    }

    public function testLegacyFailureRecoveryRejectsOrderNumberAndExpiredProof(): void
    {
        [$orderNumber, $checkoutId] = $this->seedLegacyFailureRecovery();
        $this->replaceGet(['checkout_id' => $checkoutId]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy/claim-status';
        $statusPayload = json_decode(
            $this->body((new BuyController(new Request()))->claimStatus([])),
            true
        );
        self::assertIsArray($statusPayload);
        parse_str((string) parse_url((string) $statusPayload['recoveryUrl'], PHP_URL_QUERY), $query);
        $recoveryId = (string) ($query['recovery_id'] ?? '');

        $this->replaceGet(['order_number' => $orderNumber]);
        $_SERVER['REQUEST_URI'] = '/app/buy/payment-recovery?order_number=' . $orderNumber;
        $orderNumberOnly = (new BuyController(new Request()))->paymentRecovery([]);
        self::assertSame(403, $this->statusCode($orderNumberOnly));

        $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId]['expires_at'] = time() - 1;
        $this->replaceGet(['recovery_id' => $recoveryId]);
        $_SERVER['REQUEST_URI'] = '/app/buy/payment-recovery?recovery_id=' . $recoveryId;
        $expired = (new BuyController(new Request()))->paymentRecovery([]);
        self::assertSame(403, $this->statusCode($expired));
        self::assertStringNotContainsString($orderNumber, $this->body($expired));
    }

    public function testManagedDeliveryClaimEndpointsRejectBeforeLegacySideEffects(): void
    {
        $orderNumber = $this->seedManagedDelivery(PetMaterialDelivery::GENERATING);
        $voucherCode = $this->seedAnonymousVoucher('alipay', '13900007892');
        $this->db->update(
            'wx_voucher',
            ['out_trade_no' => $orderNumber],
            'voucher_code = ?',
            [$voucherCode]
        );
        $checkoutId = CheckoutGuard::issueCheckout(
            $orderNumber,
            '13900007892',
            138.0,
            'standard'
        );

        $this->replacePost([
            'checkout_id' => $checkoutId,
            'order_number' => $orderNumber,
            'voucher_code' => $voucherCode,
            'csrf_token' => CsrfProtection::getToken(),
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/buy/claim-token';
        $claimToken = (new BuyController(new Request()))->claimToken([]);

        self::assertSame(410, $this->statusCode($claimToken));
        self::assertStringContainsString('不需要领取凭证', $this->body($claimToken));
        self::assertIsArray(wxc_test_live_checkout_row($checkoutId));
        $voucher = $this->db->getRow(
            'SELECT claim_token_hash, user_phone FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertEmpty($voucher['claim_token_hash'] ?? '');
        self::assertSame('13900007892', (string) ($voucher['user_phone'] ?? ''));

        $this->replaceGet(['checkout_id' => $checkoutId]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy/claim-status';
        $claimStatus = (new BuyController(new Request()))->claimStatus([]);
        self::assertSame(410, $this->statusCode($claimStatus));
        self::assertStringContainsString('不需要领取凭证', $this->body($claimStatus));
    }

    /** @return array{0:string,1:string,2:string[]} */
    private function seedLegacyFailureRecovery(): array
    {
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(8));
        $phone = '13900001234';
        $transactionId = '4200' . date('YmdHis') . bin2hex(random_bytes(8));
        $callbackData = 'callback-secret-' . bin2hex(random_bytes(8));
        $lastError = 'retry-secret-' . bin2hex(random_bytes(8));
        $this->createdLegacyFailureOrderNumbers[] = $orderNumber;

        $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $orderNumber,
            'channel' => 'alipay',
            'amount' => 138.00,
            'plan_type' => 'standard',
            'phone' => $phone,
            'owner_openid' => null,
            'status' => 'matched',
        ]);
        $this->db->insert('wx_pending_vouchers', [
            'transaction_id' => $transactionId,
            'out_trade_no' => $orderNumber,
            'openid' => 'oLegacyFailure' . bin2hex(random_bytes(4)),
            'amount' => 138.00,
            'source' => 'alipay',
            'callback_data' => $callbackData,
            'last_error' => $lastError,
            'status' => PendingVoucherStatus::FAILED,
        ]);

        return [
            $orderNumber,
            CheckoutGuard::issueCheckout($orderNumber, $phone, 138.0, 'standard'),
            [$phone, $transactionId, $callbackData, $lastError, '138.00', 'alipay'],
        ];
    }

    /**
     * 用 VoucherService 创建一张匿名 voucher（user_openid 存为 NULL），返回 voucher_code。
     */
    private function seedAnonymousVoucher(string $source, string $phone): string
    {
        $txn   = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $res   = VoucherService::createVoucher(
            '', 138.0, $txn, $source, $order, '127.0.0.1', $phone
        );
        self::assertTrue($res['success'], 'seed voucher 应成功创建');
        $code = (string) $res['voucher_code'];
        $this->createdVoucherCodes[] = $code;
        return $code;
    }

    private function seedCheckoutGuardForVoucher(string $voucherCode, string $phone): string
    {
        $row = $this->db->getRow('SELECT out_trade_no FROM wx_voucher WHERE voucher_code = ?', [$voucherCode]);
        $orderNumber = (string) ($row['out_trade_no'] ?? '');
        self::assertNotSame('', $orderNumber);
        CheckoutGuard::issue($orderNumber, $phone);
        $this->replaceGet(['order_number' => $orderNumber]);
        return $orderNumber;
    }

    /** @return array{0:string,1:string} voucher_code, out_trade_no */
    private function seedBoundVoucher(int $autoUse, string $species): array
    {
        $now = date('Y-m-d H:i:s');
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', ['oPAYMENT_RETURN_OWNER']);
        $this->db->insert('wx_users', [
            'openid' => 'oPAYMENT_RETURN_OWNER',
            'username' => '',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);

        $txn = '4200' . date('YmdHis') . bin2hex(random_bytes(4));
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $res = VoucherService::createVoucher(
            'oPAYMENT_RETURN_OWNER',
            138.0,
            $txn,
            'wechat',
            $order,
            '127.0.0.1',
            '13812345678',
            ['auto_use' => $autoUse, 'species' => $species]
        );
        self::assertTrue($res['success'], 'seed bound voucher 应成功创建');
        $code = (string) $res['voucher_code'];
        $this->createdVoucherCodes[] = $code;
        return [$code, $order];
    }

    private function postClaimToken(string $voucherCode, string $orderNumber): Response
    {
        $this->replaceGet([]);
        $this->replacePost([
            'voucher_code' => $voucherCode,
            'order_number' => $orderNumber,
            'csrf_token' => CsrfProtection::getToken(),
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/buy/claim-token';

        $response = (new BuyController(new Request()))->claimToken([]);

        $this->replacePost([]);
        $this->replaceGet(['voucher_code' => $voucherCode, 'order_number' => $orderNumber]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/buy/success';
        return $response;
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

    private function rateLimiterStorageDir(): string
    {
        $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, 'storageDir'));
        return (string) $property->getValue();
    }

    private function setRateLimiterStorageDir(string $directory): void
    {
        $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, 'storageDir'));
        $property->setValue(null, $directory);
    }

    private function resetRateLimiterState(): void
    {
        foreach (['backendFailureCount' => 0, 'lastCleanupAt' => 0] as $name => $value) {
            $property = wxc_test_accessible(new ReflectionProperty(RateLimiter::class, $name));
            $property->setValue(null, $value);
        }
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($path);
    }

    private function resetEnvDetectorCache(): void
    {
        $ref = new ReflectionClass(EnvDetector::class);
        $prop = wxc_test_accessible($ref->getProperty('cached'));
        $prop->setValue(null, null);
    }

    private function header(Response $response, string $name): string
    {
        $ref = new ReflectionClass($response);
        $prop = wxc_test_accessible($ref->getProperty('headers'));
        $headers = $prop->getValue($response);
        return (string) ($headers[$name] ?? '');
    }

    private function location(Response $response): string
    {
        $ref = new ReflectionClass($response);
        $prop = wxc_test_accessible($ref->getProperty('headers'));
        $headers = $prop->getValue($response);
        return (string) ($headers['Location'] ?? '');
    }
}

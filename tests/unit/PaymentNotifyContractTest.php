<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/AlipayNotifyHandler.php';
require_once __DIR__ . '/../../core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * PaymentNotifyContractTest —— Notify 路径的负面签名契约（W5 sign-off · R1 部分实现）
 *
 * QXS 审查标记 AP-3（采样盲点）：Phase 9 改了 NotifyHandler 的 INSERT 路径，
 * 但负面契约（"非法签名→不入业务"）测试覆盖为零。
 *
     * 已覆盖：
 *   - alipay × 缺 sign / 缺 sign_type × Handler 出口 / Service 入口 = 4 cell
 *   - wechat V3 × 缺 Wechatpay-Signature 头 = 1 cell（纯 header guard）
 *   - wechat V3 × timestamp 超出 300s = 1 cell（早于证书读取，无需 fixture）
 *
     *   - alipay × 错签
     *   - wechat V3 × 错签 / 证书序列号不匹配
 */
/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PaymentNotifyContractTest extends TestCase
{
    private $previousDatabaseInstance = null;
    private array $previousEnvConfig = [];

    /** @var array<int,string> */
    private array $fixtureFiles = [];

    /** @var array<int,string> */
    private array $v2ReplayBaseline = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousEnvConfig = EnvConfig::all();
        $this->v2ReplayBaseline = $this->v2ReplayMarkerFiles();
        EnvConfig::setForTesting([
            'ALIPAY_APP_ID' => 'payment-notify-contract-app',
            'ALIPAY_PUBLIC_KEY' => '',
            'MCHID' => 'payment-notify-contract-mch',
            'WECHAT_APP_ID' => 'payment-notify-contract-wechat',
            'API_KEY' => 'payment-notify-contract-v2-key',
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
        ]);
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        EnvConfig::setForTesting($this->previousEnvConfig);
        foreach ($this->fixtureFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->fixtureFiles = [];
        self::assertSame(
            [],
            array_values(array_diff($this->v2ReplayMarkerFiles(), $this->v2ReplayBaseline)),
            'V2 callback tests must not leave fresh replay markers behind'
        );
        $this->v2ReplayBaseline = [];
        parent::tearDown();
    }

    public function testAlipayHandlerRejectsParamsMissingSign(): void
    {
        $result = AlipayNotifyHandler::handle([
            'out_trade_no' => 'TEST_NO_SIGN',
            'trade_no'     => 'ALI_TXN_001',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
        ]);
        $this->assertSame('fail', $result, '缺 sign 必须被拒绝');
    }

    public function testAlipayHandlerRejectsParamsMissingSignType(): void
    {
        $result = AlipayNotifyHandler::handle([
            'sign'         => 'somefakebase64signature',
            'out_trade_no' => 'TEST_NO_TYPE',
            'trade_no'     => 'ALI_TXN_002',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
        ]);
        $this->assertSame('fail', $result, '缺 sign_type 必须被拒绝');
    }

    public function testAlipayRefundNotifyRootRejectsMissingSign(): void
    {
        $this->assertFalse(
            AlipayNotifyHandler::verifyRefundNotify([
                'out_trade_no' => 'X',
                'trade_status' => 'TRADE_SUCCESS',
            ]),
            'verifyNotify 缺 sign 必须 false'
        );
    }

    public function testAlipayRefundNotifyRootRejectsMissingSignType(): void
    {
        $this->assertFalse(
            AlipayNotifyHandler::verifyRefundNotify(['sign' => 'abc', 'out_trade_no' => 'X']),
            'verifyNotify 缺 sign_type 必须 false'
        );
    }

    public function testAlipayRefundRootRejectsWrongButPresentSignature(): void
    {
        [$privateKey, $publicKeyBody] = $this->generateRsaFixture();
        $params = [
            'app_id' => 'alipay-fixture-app',
            'out_trade_no' => 'WXC202606060001',
            'trade_no' => 'ALI_FIXTURE_001',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
            'notify_time' => date('Y-m-d H:i:s'),
            'sign_type' => 'RSA2',
        ];

        $signedParams = $params;
        $signedParams['sign'] = $this->signAlipayFixture($params, $privateKey);
        $tamperedParams = $signedParams;
        $tamperedParams['total_amount'] = '2.00';

        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'ALIPAY_APP_ID' => 'alipay-fixture-app',
            'ALIPAY_PUBLIC_KEY' => $publicKeyBody,
        ]));

        self::assertTrue(AlipayNotifyHandler::verifyRefundNotify($signedParams), 'fixture sanity: valid RSA2 notify must verify');
        self::assertFalse(AlipayNotifyHandler::verifyRefundNotify($tamperedParams), 'wrong-but-present Alipay signature must be rejected');
    }

    public function testAlipayRefundNotifyRejectsMissingTimestampAfterSignature(): void
    {
        [$privateKey, $publicKeyBody] = $this->generateRsaFixture();
        $params = [
            'app_id' => 'alipay-fixture-app',
            'out_trade_no' => 'WXC202606060002',
            'trade_no' => 'ALI_FIXTURE_002',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
            'sign_type' => 'RSA2',
        ];
        $params['sign'] = $this->signAlipayFixture($params, $privateKey);

        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'ALIPAY_APP_ID' => 'alipay-fixture-app',
            'ALIPAY_PUBLIC_KEY' => $publicKeyBody,
        ]));

        self::assertFalse(
            AlipayNotifyHandler::verifyRefundNotify($params),
            'refund notify missing timestamp must be rejected after signature verification'
        );
    }

    public function testAlipayRefundNotifyRejectsStaleTimestampAfterSignature(): void
    {
        [$privateKey, $publicKeyBody] = $this->generateRsaFixture();
        $params = [
            'app_id' => 'alipay-fixture-app',
            'out_trade_no' => 'WXC202606060003',
            'trade_no' => 'ALI_FIXTURE_003',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
            'notify_time' => date('Y-m-d H:i:s', time() - 90000),
            'sign_type' => 'RSA2',
        ];
        $params['sign'] = $this->signAlipayFixture($params, $privateKey);

        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'ALIPAY_APP_ID' => 'alipay-fixture-app',
            'ALIPAY_PUBLIC_KEY' => $publicKeyBody,
        ]));

        self::assertFalse(
            AlipayNotifyHandler::verifyRefundNotify($params),
            'refund notify with timestamp older than 24h must be rejected'
        );
    }

    public function testAlipayReprintWithMissingVoucherCodeFailsClosed(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(AlipayNotifyHandler::class, 'reprintAmountCheck'));
        $method->setAccessible(true);

        $result = $method->invoke(null, ['is_reprint' => true, 'voucher_code' => ''], [
            'amount' => 1.0,
            'out_trade_no' => 'WXC_REPRINT_EMPTY_CODE',
        ]);

        self::assertSame('mismatch', $result, 'reprint without voucher_code must not return ok');
    }

    public function testWechatV3ValidateRejectsRequestMissingSignatureHeader(): void
    {
        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $k) {
            if (strpos($k, 'HTTP_WECHATPAY') === 0) {
                unset($_SERVER[$k]);
            }
        }

        $_SERVER['HTTP_WECHATPAY_SERIAL'] = 'FAKE_SERIAL';
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = (string) time();
        $_SERVER['HTTP_WECHATPAY_NONCE'] = 'FAKE_NONCE';

        try {
            self::assertSame(
                ['code' => 'FAIL', 'message' => '签名错误'],
                json_decode($this->handleWechatInput('{}'), true),
                'V3 root 缺 Wechatpay-Signature 头必须 fail closed'
            );
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    public function testWechatRawBodySeamKeepsFailClosedConfigContract(): void
    {
        $currentConfig = EnvConfig::all();
        EnvConfig::setForTesting([]);
        $error = null;

        try {
            $this->handleWechatInput('{}');
        } catch (RuntimeException $caught) {
            $error = $caught;
        } finally {
            EnvConfig::setForTesting($currentConfig);
        }

        self::assertInstanceOf(RuntimeException::class, $error);
        self::assertSame('支付配置文件不存在', $error->getMessage());
    }

    public function testWechatV3ValidateRejectsStaleTimestamp(): void
    {
        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $k) {
            if (strpos($k, 'HTTP_WECHATPAY') === 0) {
                unset($_SERVER[$k]);
            }
        }
        $_SERVER['HTTP_WECHATPAY_SERIAL']    = 'FAKE_SERIAL';
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = 'FAKE_SIG_BASE64';
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = (string) (time() - 1000);
        $_SERVER['HTTP_WECHATPAY_NONCE']     = 'FAKE_NONCE';

        try {
            self::assertSame(
                ['code' => 'FAIL', 'message' => '签名错误'],
                json_decode($this->handleWechatInput('{}'), true),
                'V3 root timestamp 偏离 >60s 必须 fail closed'
            );
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    public function testWechatV3ValidateRejectsWrongSignatureAndCertificateSerialMismatch(): void
    {
        $body = '{"id":"wx-fixture","resource":{"associated_data":"transaction","nonce":"nonce12345678","ciphertext":"ciphertext"}}';
        $timestamp = (string) time();
        $nonce = 'notify-fixture-nonce';
        [$privateKey, $certPath, $serial] = $this->generateWechatCertificateFixture();

        $validSignature = $this->signWechatV3Fixture($timestamp, $nonce, $body, $privateKey);
        self::assertTrue(
            $this->validateWechatV3Fixture($body, $timestamp, $nonce, $serial, $validSignature, $certPath),
            'fixture sanity: valid WeChat V3 signature/cert should verify'
        );

        self::assertFalse(
            $this->validateWechatV3Fixture($body, $timestamp, $nonce, $serial, $this->tamperBase64Signature($validSignature), $certPath),
            'wrong-but-present WeChat V3 signature must be rejected'
        );
        self::assertFalse(
            $this->validateWechatV3Fixture($body, $timestamp, $nonce, '00' . $serial, $validSignature, $certPath),
            'WeChat V3 certificate serial mismatch must be rejected'
        );
    }

    public function testLegacyNotifyScriptsAreGoneFromDisk(): void
    {
        foreach (['controllers/notify-voucher.php', 'controllers/notify-voucher-alipay.php'] as $relativePath) {
            self::assertFileDoesNotExist(APP_ROOT . '/' . $relativePath, $relativePath . ' must stay deleted; nginx still returns 410');
        }
    }

    public function testNotifyCircuitBreakerIsScopedPerEndpoint(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/PaymentNotifyController.php');
        $settlement = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php');

        foreach (['SCOPE_WECHAT_PAY', 'SCOPE_ALIPAY_PAY'] as $constant) {
            self::assertStringContainsString($constant, $controller);
        }

        self::assertStringContainsString('recordTemporaryError($scope)', $controller);
        self::assertStringContainsString('shouldBreak($scope)', $controller);
        self::assertMatchesRegularExpression('/paymentNotifyFailure\(\s*\'wechat\',\s*self::SCOPE_WECHAT_PAY/s', $controller);
        self::assertMatchesRegularExpression('/paymentNotifyFailure\(\s*\'alipay\',\s*self::SCOPE_ALIPAY_PAY/s', $controller);
        self::assertStringContainsString("public const PROVIDER_WECHAT = 'wechat'", $settlement);
        self::assertStringContainsString("public const PROVIDER_ALIPAY = 'alipay'", $settlement);
        self::assertStringContainsString('$scope = $provider . \'_refund\'', $settlement);
        self::assertStringContainsString('recordTemporaryFailure($scope)', $settlement);
        self::assertStringContainsString('shouldBreak($scope)', $settlement);
        $suffix = bin2hex(random_bytes(4));
        $scope = 'payment/notify ' . $suffix;
        $stateFile = APP_ROOT . '/tmp/notify_circuit_breaker_payment_notify_' . $suffix . '.json';
        try {
            (new NotifyCircuitBreaker())->reset($scope);
            self::assertFileExists($stateFile);
            $state = json_decode((string) file_get_contents($stateFile), true);
            self::assertIsArray($state);
            self::assertSame(0, $state['count']);
            self::assertArrayHasKey('window_start', $state);
        } finally {
            @unlink($stateFile);
        }
    }

    public function testPaymentNotifyRootsAndCheckoutSharePaymentIntentContract(): void
    {
        foreach ([AlipayNotifyHandler::class, WechatNotifyHandler::class] as $rootClass) {
            self::assertTrue(class_exists($rootClass), $rootClass . ' root must be available to callers and tests');
        }

        $checkout = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        self::assertStringContainsString('recordPaymentIntent', $checkout);
        self::assertStringContainsString('if (!$this->recordPaymentIntent', $checkout);
        self::assertStringContainsString("['error' => '支付请求创建失败，请稍后重试', 'status' => 503]", $checkout);
    }

    public function testNotifyRootsFailClosedWhenFreshCallbackHasNoIntent(): void
    {
        $wechatDb = new PaymentAmountGuardDatabaseStub();
        $this->setDatabaseInstance($wechatDb);
        $wechat = $this->handleWechatV2([
            'out_trade_no' => 'WXC_ROOT_NO_INTENT_WX',
            'transaction_id' => 'WX_ROOT_NO_INTENT',
            'openid' => 'oROOTNOINTENT',
            'total_fee' => '13800',
        ]);
        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $wechat);

        $alipayDb = new PaymentAmountGuardDatabaseStub();
        $this->setDatabaseInstance($alipayDb);
        self::assertSame('fail', $this->handleSignedAlipay([
            'out_trade_no' => 'WXC_ROOT_NO_INTENT_ALI',
            'trade_no' => 'ALI_ROOT_NO_INTENT',
            'total_amount' => '138.00',
        ]));
    }

    public function testAlipayRefundNotifyReturnsFailForInvalidSignature(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/PaymentNotifyController.php');
        $method = $this->extractMethodSource($controller, 'notifyAlipayRefund');
        $settlement = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php');

        self::assertStringContainsString(
            '$payload = $this->verifyAlipayRefundNotify($postData) ? $postData : null;',
            $method
        );
        self::assertStringContainsString(
            "->content(\$result->shouldAcknowledge() ? 'success' : 'fail')",
            $method
        );
        $invalidBranch = $this->extractMethodSource($settlement, 'validatePayload');
        self::assertStringContainsString('if ($payload === null)', $invalidBranch);
        self::assertStringContainsString(
            "new RefundNotifySettlementResult(false, 'invalid_signature', '签名错误')",
            $invalidBranch
        );
    }

    public function testPaymentAmountGuardRejectsMissingIntentAndRecordsAudit(): void
    {
        $db = new PaymentAmountGuardDatabaseStub();
        $this->setDatabaseInstance($db);

        $response = null;
        $paymentLog = $this->withPaymentLog(function () use (&$response): void {
            $response = $this->handleWechatV2([
                'out_trade_no' => 'WXC202605300001',
                'transaction_id' => 'TEST_AMOUNT_MISSING',
                'openid' => 'oTEST_AMOUNT',
                'total_fee' => '13800',
            ]);
        });

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', (string) $response);
        self::assertSame(1, count($db->inserts));
        self::assertSame('wx_pending_vouchers', $db->inserts[0]['table']);
        self::assertSame('wechat_pay_amount_intent_missing', $db->inserts[0]['data']['source']);
        self::assertSame('failed', $db->inserts[0]['data']['status']);
        // 运维告警依赖 "[PaymentAmountGuard] <msg> order=<脱敏单号>" 日志形态，前缀顺序不可变。
        self::assertStringContainsString(
            '[PaymentAmountGuard] payment intent missing for callback order=WXC202***',
            $paymentLog
        );
    }

    public function testPaymentAmountGuardRejectsMissingOutTradeNoAndRecordsAudit(): void
    {
        $db = new PaymentAmountGuardDatabaseStub();
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'transaction_id' => 'TEST_AMOUNT_NO_ORDER',
            'openid' => 'oTEST_AMOUNT',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
        self::assertSame(1, count($db->inserts));
        self::assertSame('wechat_pay_amount_order_missing', $db->inserts[0]['data']['source']);
        self::assertSame('failed', $db->inserts[0]['data']['status']);
    }

    public function testPaymentAmountGuardRejectsIntentLookupExceptionAndRecordsAudit(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(true);
        $this->setDatabaseInstance($db);

        $response = null;
        $paymentLog = $this->withPaymentLog(function () use (&$response): void {
            $response = $this->handleSignedAlipay([
                'out_trade_no' => 'WXC202605300002',
                'trade_no' => 'TEST_AMOUNT_ERROR',
                'total_amount' => '198.00',
            ]);
        });

        self::assertSame('fail', $response);
        self::assertSame(1, count($db->inserts));
        self::assertSame('alipay_amount_guard_error', $db->inserts[0]['data']['source']);
        self::assertSame(
            'payment intent check failed: simulated payment intent lookup failure',
            $db->inserts[0]['data']['last_error']
        );
        self::assertStringContainsString(
            '[PaymentAmountGuard] payment intent check failed: simulated payment intent lookup failure order=WXC202***',
            $paymentLog
        );
    }

    public function testPaymentAmountGuardMarksMatchedIntent(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202605300003',
            'transaction_id' => 'TEST_AMOUNT_MATCHED',
            'openid' => 'oTEST_AMOUNT',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        self::assertSame('matched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testPaymentAmountGuardRejectsCrossChannelCallback(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, [
            'channel' => 'wechat_h5',
            'amount' => '138.00',
        ]);
        $this->setDatabaseInstance($db);

        $response = null;
        $paymentLog = $this->withPaymentLog(function () use (&$response): void {
            $response = $this->handleSignedAlipay([
                'out_trade_no' => 'WXC202607230000',
                'trade_no' => 'TEST_CHANNEL_MISMATCH',
                'total_amount' => '138.00',
            ]);
        });

        self::assertSame('fail', $response, '跨渠道同金额回调也必须 fail closed');
        self::assertSame('alipay_channel_mismatch', $db->inserts[0]['data']['source'] ?? null);
        self::assertSame('mismatched', $db->updates[0]['data']['status'] ?? null);
        // 审计/告警必须带 expected=<intent> actual=<callback> 结构化对账信息。
        self::assertSame(
            'payment intent channel mismatch: expected=wechat_h5 actual=alipay',
            $db->inserts[0]['data']['last_error'] ?? null
        );
        self::assertStringContainsString(
            '[PaymentAmountGuard] payment intent channel mismatch: expected=wechat_h5 actual=alipay order=WXC202***',
            $paymentLog
        );
    }

    public function testPaymentAmountGuardRejectsExactOneCentDifference(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay', 'amount' => '1.00']);
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202607230001',
            'trade_no' => 'TEST_AMOUNT_ONE_CENT',
            'total_amount' => '1.01',
        ]);

        self::assertSame('fail', $response, '支付金额以分为单位，差额 0.01 元也必须 fail closed');
        self::assertSame('alipay_amount_mismatch', $db->inserts[0]['data']['source'] ?? null);
        self::assertSame('mismatched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testPaymentAmountGuardRejectsTwoCentDifference(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay', 'amount' => '1.00']);
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202607230002',
            'trade_no' => 'TEST_AMOUNT_TWO_CENTS',
            'total_amount' => '1.02',
        ]);

        self::assertSame('fail', $response, '差额 0.02 元必须 fail closed');
        self::assertSame('alipay_amount_mismatch', $db->inserts[0]['data']['source'] ?? null);
        self::assertSame('mismatched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testPaymentAmountGuardRejectsAmountMismatchAndRecordsAudit(): void
    {
        // 防金额篡改核心分支：下单意图 138 元，回调声称仅付 99 元 → 必须 fail closed。
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);

        $response = null;
        $paymentLog = $this->withPaymentLog(function () use (&$response): void {
            $response = $this->handleWechatV2([
                'out_trade_no' => 'WXC202605300004',
                'transaction_id' => 'TEST_AMOUNT_MISMATCH',
                'openid' => 'oTEST_AMOUNT',
                'total_fee' => '9900',
            ]);
        });

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', (string) $response, '金额不匹配必须 fail closed，拒绝发券');
        self::assertSame(1, count($db->inserts));
        self::assertSame('wx_pending_vouchers', $db->inserts[0]['table']);
        self::assertSame('wechat_pay_amount_mismatch', $db->inserts[0]['data']['source']);
        self::assertSame('failed', $db->inserts[0]['data']['status']);
        self::assertSame(
            'payment intent amount mismatch: expected=138 actual=99',
            (string) $db->inserts[0]['data']['last_error']
        );
        self::assertStringContainsString(
            '[PaymentAmountGuard] payment intent amount mismatch: expected=138 actual=99 order=WXC202***',
            $paymentLog
        );
        self::assertSame('mismatched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testPaymentAmountGuardRejectsWechatCallbackForAlipayIntent(): void
    {
        // 对称方向的渠道校验：支付宝 intent 收到微信回调同样必须 fail closed。
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay', 'amount' => '138.00']);
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202607230010',
            'transaction_id' => 'TEST_CHANNEL_CROSS_' . bin2hex(random_bytes(4)),
            'openid' => 'oTEST_CROSS',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response, '微信回调不得匹配支付宝 intent');
        self::assertSame('wechat_pay_channel_mismatch', $db->inserts[0]['data']['source'] ?? null);
        self::assertSame('mismatched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testPaymentAmountGuardMatchesFractionalCentByRoundedFen(): void
    {
        // 支付宝 total_amount 允许分以下小数；意图 29.51 元与回调 29.505 元
        // 按 round 后同为 2951 分 → 应判定一致；floor 会产生一分漂移。
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay', 'amount' => '29.51']);
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202607230011',
            'trade_no' => 'TEST_AMOUNT_HALF_FEN',
            'total_amount' => '29.505',
        ]);

        self::assertSame('success', $response, '分位对齐的金额校验必须一致');
        self::assertSame('matched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testVerifiedCallbackStoresTrimmedProviderTransactionId(): void
    {
        $db = new PaymentManagedDeliveryCallbackStub(
            [
                'id' => '81',
                'channel' => 'wechat_h5',
                'amount' => '138.00',
                'provider_transaction_id' => null,
            ],
            ['id' => 701, 'status' => 'awaiting_payment', 'current_version' => 1]
        );
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202607230012',
            'transaction_id' => ' TEST_TXN_PAD ',
            'openid' => 'oTEST_TXN',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        $intentUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_payment_intents'
                && array_key_exists('provider_transaction_id', $u['data']);
        }));
        self::assertNotEmpty($intentUpdates);
        self::assertSame('TEST_TXN_PAD', $intentUpdates[0]['data']['provider_transaction_id'] ?? null);
        self::assertSame('id = ? AND provider_transaction_id IS NULL', $intentUpdates[0]['where']);
        self::assertSame([81], $intentUpdates[0]['params']);
        self::assertArrayHasKey('payment_confirmed_at', $intentUpdates[0]['data']);
    }

    public function testVerifiedCallbackTrimsPaddedOutTradeNoBeforeIntentLookup(): void
    {
        // 回调单号带空白时必须 trim 后再查 intent，否则命中不到既有记录 → fail closed。
        $db = new PaymentManagedDeliveryCallbackStub(
            [
                'id' => 85,
                'channel' => 'wechat_h5',
                'amount' => '138.00',
                'provider_transaction_id' => null,
            ],
            ['id' => 706, 'status' => 'awaiting_payment', 'current_version' => 1]
        );
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => ' WXC202607230013 ',
            'transaction_id' => 'TEST_TXN_OTN_PAD',
            'openid' => 'oTEST_OTN',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        $intentQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'provider_transaction_id FROM wx_payment_intents WHERE out_trade_no = ?') !== false;
        }));
        self::assertNotEmpty($intentQueries);
        self::assertSame(['WXC202607230013'], $intentQueries[0]['params']);
    }

    public function testVerifiedCallbackFailsWhenTransactionIdMissing(): void
    {
        // 托管交付路径下 transaction_id 为空 → recordVerifiedCallback 必须拒绝，
        // 交付确认整体 fail closed 触发微信重试。
        $db = new PaymentManagedDeliveryCallbackStub(
            [
                'id' => 83,
                'channel' => 'wechat_h5',
                'amount' => '138.00',
                'provider_transaction_id' => null,
            ],
            ['id' => 703, 'status' => 'awaiting_payment', 'current_version' => 1]
        );
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202607230014',
            'openid' => 'oTEST_NO_TXN',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
    }

    public function testVerifiedCallbackFailsWhenIntentRowHasNoId(): void
    {
        $db = new PaymentManagedDeliveryCallbackStub(
            [
                'id' => null,
                'channel' => 'wechat_h5',
                'amount' => '138.00',
                'provider_transaction_id' => null,
            ],
            ['id' => 704, 'status' => 'awaiting_payment', 'current_version' => 1]
        );
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202607230015',
            'transaction_id' => 'TEST_TXN_NOID_' . bin2hex(random_bytes(4)),
            'openid' => 'oTEST_NOID',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
    }

    public function testVerifiedCallbackAcceptsPaddedStoredTransactionId(): void
    {
        // 存储值带空白时必须 trim 后与回调交易号比对，否则幂等重放被误判为冲突。
        $db = new PaymentManagedDeliveryCallbackStub(
            [
                'id' => 84,
                'channel' => 'wechat_h5',
                'amount' => '138.00',
                'provider_transaction_id' => ' TEST_TXN_SAME ',
            ],
            ['id' => 705, 'status' => 'awaiting_payment', 'current_version' => 1]
        );
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202607230016',
            'transaction_id' => 'TEST_TXN_SAME',
            'openid' => 'oTEST_SAME',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
    }

    public function testVerifiedCallbackRejectsConflictingProviderTransactionId(): void
    {
        // 同一订单号若已被别的微信交易号核验过，二次回调必须 fail closed，
        // 不能静默覆盖 provider_transaction_id。
        $db = new PaymentManagedDeliveryCallbackStub(
            [
                'id' => 82,
                'channel' => 'wechat_h5',
                'amount' => '138.00',
                'provider_transaction_id' => 'WX_EXISTING_TXN',
            ],
            ['id' => 702, 'status' => 'awaiting_payment', 'current_version' => 1]
        );
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202607230013',
            'transaction_id' => 'TEST_TXN_CONFLICT_' . bin2hex(random_bytes(4)),
            'openid' => 'oTEST_CONFLICT',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
        $intentWrites = array_filter($db->updates, static function (array $u): bool {
            return $u['table'] === 'wx_payment_intents'
                && array_key_exists('provider_transaction_id', $u['data']);
        });
        self::assertSame([], array_values($intentWrites), '冲突回调不得改写 provider_transaction_id');
    }

    public function testPaymentAmountGuardMismatchResetsCircuitFailures(): void
    {
        // 金额不一致属于"已处理的 DB 成功"路径：必须重置熔断失败计数，
        // 否则历史故障会错误地使后续回调 fail closed。
        $serviceKey = 'payment_amount_guard_db';
        \CircuitBreaker::reset($serviceKey);
        try {
            for ($i = 0; $i < 4; $i++) {
                \CircuitBreaker::recordFailure($serviceKey);
            }

            $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'wechat_pay', 'amount' => '50.00']);
            $this->setDatabaseInstance($db);
            $response = $this->handleWechatV2([
                'out_trade_no' => 'WXC_CIRCUIT_MISMATCH',
                'transaction_id' => 'TEST_CIRCUIT_TXN',
                'openid' => 'oTEST_CIRCUIT',
                'total_fee' => '13800',
            ]);
            self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);

            for ($i = 0; $i < 4; $i++) {
                \CircuitBreaker::recordFailure($serviceKey);
            }
            self::assertFalse(
                \CircuitBreaker::isOpen($serviceKey),
                '已处理的金额不一致回调必须重置熔断失败计数'
            );
        } finally {
            \CircuitBreaker::reset($serviceKey);
            @unlink(APP_ROOT . '/tmp/circuit_breaker/' . $serviceKey . '.json');
        }
    }

    public function testPaymentAmountGuardCircuitOpenCallbackRecordsTripMetric(): void
    {
        // 熔断开启期间到达的回调必须 recordCircuitBreakerTrip 打点，
        // 监控面板的 circuit_breaker_trips 是唯一的"回调被 fail closed"信号。
        $serviceKey = 'payment_amount_guard_db';
        $metricsDir = APP_ROOT . '/tmp/metrics/' . $serviceKey;
        \CircuitBreaker::reset($serviceKey);
        foreach (glob($metricsDir . '/*.json') ?: [] as $metricFile) {
            @unlink($metricFile);
        }
        try {
            for ($i = 0; $i < 5; $i++) {
                \CircuitBreaker::recordFailure($serviceKey);
            }
            self::assertTrue(\CircuitBreaker::isOpen($serviceKey));

            $db = new PaymentAmountGuardDatabaseStub();
            $this->setDatabaseInstance($db);
            $response = $this->handleWechatV2([
                'out_trade_no' => 'WXC_CIRCUIT_OPEN',
                'transaction_id' => 'TEST_CIRCUIT_OPEN_TXN',
                'openid' => 'oTEST_OPEN',
                'total_fee' => '13800',
            ]);

            self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
            self::assertSame(
                'wechat_pay_amount_guard_circuit_open',
                $db->inserts[0]['data']['source'] ?? null
            );
            self::assertGreaterThanOrEqual(
                1,
                \MetricsCollector::aggregate($serviceKey)['circuit_breaker_trips'],
                '熔断开启回调必须上报 circuit_breaker_trips 指标'
            );
        } finally {
            \CircuitBreaker::reset($serviceKey);
            @unlink(APP_ROOT . '/tmp/circuit_breaker/' . $serviceKey . '.json');
            foreach (glob($metricsDir . '/*.json') ?: [] as $metricFile) {
                @unlink($metricFile);
            }
            @rmdir($metricsDir);
        }
    }

    public function testPaymentAmountGuardTreatsMissingAmountAsZeroYuan(): void
    {
        // 历史意图行缺 amount 列时 ?? 0 归一：零金额回调应 matched 而非 mismatch。
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay']);
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202607230099',
            'trade_no' => 'TEST_ZERO_AMOUNT',
            'total_amount' => '0.00',
        ]);

        self::assertSame('success', $response, '缺省 amount 的意图必须按 0 元对齐');
        self::assertSame('matched', $db->updates[0]['data']['status'] ?? null);
    }

    public function testPendingVoucherAuditPersistsFullAttachDataShape(): void
    {
        // 补偿审计落库的 callback_data.attach_data 必须是完整四键形态
        // （phone/auto_use/species/draft_id），缺键会在 queue:process 回放时丢上下文。
        // 经根接缝 handleWechatV2 驱动：Internal/PendingVoucherRepository 不得被测试直接引用。
        $db = new PaymentAmountGuardDatabaseStub();
        $this->setDatabaseInstance($db);

        $this->handleWechatV2([
            'out_trade_no' => 'WXC_ATTACH_SHAPE',
            'openid' => 'oTEST_ATTACH',
            'total_fee' => '13800',
        ]);

        self::assertSame('wx_pending_vouchers', $db->inserts[0]['table'] ?? null);
        $callback = json_decode((string) ($db->inserts[0]['data']['callback_data'] ?? ''), true);
        self::assertIsArray($callback);
        $attach = $callback['attach_data'] ?? null;
        self::assertIsArray($attach);
        foreach (['phone', 'auto_use', 'species', 'draft_id'] as $key) {
            self::assertArrayHasKey($key, $attach);
        }
    }

    public function testPendingVoucherAuditKeyDerivesFromSourceAndOrder(): void
    {
        $db = new PaymentAmountGuardDatabaseStub();
        $this->setDatabaseInstance($db);

        $this->handleWechatV2([
            'out_trade_no' => ' WXC_PVX_KEY_001 ',
            'openid' => 'oTEST_PVX',
            'total_fee' => '13800',
        ]);

        $row = $db->inserts[0]['data'];
        self::assertSame(
            'pvx_' . substr(hash('sha256', 'wechat_pay_amount_intent_missing' . "\n" . 'WXC_PVX_KEY_001'), 0, 60),
            $row['transaction_id'] ?? null,
            '缺 transaction_id 的补偿审计必须以 source+out_trade_no 派生幂等键'
        );
    }


    public function testAlipayPermanentCreateFailureRecordsDeadLetterBeforeAcknowledgement(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay', 'amount' => '1000000.00']);
        $this->setDatabaseInstance($db);
        $result = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202606060002',
            'trade_no' => 'ALI_PERM_001',
            'total_amount' => '1000000.00',
        ]);

        self::assertSame('success', $result);
        self::assertSame(1, count($db->inserts));
        self::assertSame('alipay_permanent_error', $db->inserts[0]['data']['source']);
        self::assertSame('failed', $db->inserts[0]['data']['status']);
    }

    public function testWechatPermanentCreateFailureRecordsDeadLetterBeforeAcknowledgement(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);
        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202606060003',
            'openid' => 'oWXPERM',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        self::assertSame(1, count($db->inserts));
        self::assertSame('wechat_pay_permanent_error', $db->inserts[0]['data']['source']);
        self::assertSame('failed', $db->inserts[0]['data']['status']);
        self::assertStringContainsString('参数缺失', (string) $db->inserts[0]['data']['last_error']);
        self::assertSame(138.0, $db->inserts[0]['data']['amount']);
        $callbackData = json_decode((string) $db->inserts[0]['data']['callback_data'], true);
        self::assertSame(138, $callbackData['amount'] ?? null);
        self::assertArrayHasKey('transaction_id', $callbackData, 'callback_data 必须保留 transaction_id 供补偿对账');
    }

    public function testManagedDeliveryConfirmationRunsOnlyAfterAmountGuard(): void
    {
        $wechat = (string) file_get_contents(
            APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php'
        );
        $alipay = (string) file_get_contents(
            APP_ROOT . '/core/modules/PaymentOperations/AlipayNotifyHandler.php'
        );

        self::assertStringContainsString('return self::failResponse', $wechat);
        self::assertStringContainsString("return 'fail';", $alipay);
    }

    public function testWechatManagedDeliveryStartsJobsWithoutCreatingVoucher(): void
    {
        $db = new ManagedDeliveryNotifyDatabaseStub('wechat_pay');
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202608100001',
            'transaction_id' => 'WX_DELIVERY_001',
            'openid' => 'oManagedWechat',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        // 渠道证据、交付转换与作业入队必须共用一个提交点：证据失败时
        // 不允许出现「已生成但无渠道事实」的半提交状态。
        self::assertSame(['update:wx_payment_intents', 'begin', 'update:wx_payment_intents', 'update:wx_pet_deliveries', 'insert:wx_pet_delivery_jobs', 'insert:wx_pet_delivery_jobs', 'insert:wx_pet_delivery_jobs', 'commit'], $db->calls);
        self::assertCount(3, $db->inserts);
        foreach ($db->inserts as $insert) {
            self::assertSame('wx_pet_delivery_jobs', $insert['table']);
        }
        self::assertSame([], $db->insertIgnores);
    }

    public function testAlipayManagedDeliveryStartsJobsWithoutCreatingVoucher(): void
    {
        $db = new ManagedDeliveryNotifyDatabaseStub('alipay');
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202608100002',
            'trade_no' => 'ALI_DELIVERY_001',
            'total_amount' => '138.00',
        ]);

        self::assertSame('success', $response);
        self::assertCount(3, $db->inserts);
        foreach ($db->inserts as $insert) {
            self::assertSame('wx_pet_delivery_jobs', $insert['table']);
        }
        self::assertSame([], $db->insertIgnores);
    }

    public function testWechatManagedDeliveryFailureRequestsRetryWithoutVoucherFallback(): void
    {
        $db = new ManagedDeliveryNotifyDatabaseStub('wechat_pay', true);
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202608100003',
            'transaction_id' => 'WX_DELIVERY_FAIL_001',
            'openid' => 'oManagedWechat',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
        self::assertStringContainsString('交付确认失败', $response);
        self::assertSame([], $db->inserts);
        self::assertSame([], $db->insertIgnores);
        self::assertContains('rollback', $db->calls);
    }

    public function testAlipayManagedDeliveryFailureRequestsRetryWithoutVoucherFallback(): void
    {
        $db = new ManagedDeliveryNotifyDatabaseStub('alipay', true);
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202608100004',
            'trade_no' => 'ALI_DELIVERY_FAIL_001',
            'total_amount' => '138.00',
        ]);

        self::assertSame('fail', $response);
        self::assertSame([], $db->inserts);
        self::assertSame([], $db->insertIgnores);
        self::assertContains('rollback', $db->calls);
    }

    public function testWechatUnmanagedPaymentKeepsHistoricalVoucherPath(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202608100005',
            'transaction_id' => 'WX_LEGACY_001',
            'openid' => 'oLegacyWechat',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        self::assertContains('wx_voucher', array_column($db->inserts, 'table'));
        self::assertNotContains('wx_pet_delivery_jobs', array_column($db->inserts, 'table'));
    }

    public function testAlipayMetricsRecordSuccessForManagedDelivery(): void
    {
        $db = new ManagedDeliveryNotifyDatabaseStub('alipay');
        $this->setDatabaseInstance($db);
        $baseline = count($this->alipayMetrics('success'));

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202608100010',
            'trade_no' => 'ALI_DELIVERY_METRIC_001',
            'total_amount' => '138.00',
        ]);

        self::assertSame('success', $response);
        self::assertSame([1], $this->newAlipayMetrics('success', $baseline), '托管交付成功必须记录 success=1');
    }

    public function testAlipayMetricsRecordSuccessForPermanentCreateFailure(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['channel' => 'alipay', 'amount' => '1000000.00']);
        $this->setDatabaseInstance($db);
        $baseline = count($this->alipayMetrics('success'));

        $result = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202606060010',
            'trade_no' => 'ALI_PERM_METRIC_001',
            'total_amount' => '1000000.00',
        ]);

        self::assertSame('success', $result);
        self::assertSame([1], $this->newAlipayMetrics('success', $baseline), '死信已持久化的回调必须记录 success=1');
    }

    public function testAlipayRefundNotifyPrefersTimestampFieldOverNotifyTime(): void
    {
        [$privateKey, $publicKeyBody] = $this->generateRsaFixture();
        $params = [
            'app_id' => 'alipay-root-contract-app',
            'sign_type' => 'RSA2',
            'timestamp' => date('Y-m-d H:i:s'),
            'notify_time' => date('Y-m-d H:i:s', time() - 90000),
        ];
        $params['sign'] = $this->signAlipayFixture($params, $privateKey);

        $currentConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($currentConfig, [
            'ALIPAY_APP_ID' => 'alipay-root-contract-app',
            'ALIPAY_PUBLIC_KEY' => $publicKeyBody,
        ]));

        try {
            self::assertTrue(
                AlipayNotifyHandler::verifyRefundNotify($params),
                'timestamp 字段有效时不得以 notify_time 覆盖优先级'
            );
        } finally {
            EnvConfig::setForTesting($currentConfig);
        }
    }

    public function testAlipayReprintAmountCheckRoundsHalfCentCallback(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_voucher') !== false ? ['price' => '2.68'] : null;
        });
        $this->setDatabaseInstance($db);
        $method = wxc_test_accessible(new ReflectionMethod(AlipayNotifyHandler::class, 'reprintAmountCheck'));
        $method->setAccessible(true);

        $result = $method->invoke(null, ['is_reprint' => true, 'voucher_code' => 'VC-HALF-1'], [
            'amount' => 2.675,
            'out_trade_no' => 'WXC_REPRINT_HALF_CENT',
        ]);

        self::assertSame('ok', $result, '半分边界必须按 round 而非 floor 对齐 DB 金额');
    }

    public function testAlipayUnmanagedPaymentKeepsHistoricalVoucherPath(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, [
            'channel' => 'alipay',
            'amount' => '138.00',
        ]);
        $this->setDatabaseInstance($db);

        $response = $this->handleSignedAlipay([
            'out_trade_no' => 'WXC202608100006',
            'trade_no' => 'ALI_LEGACY_001',
            'total_amount' => '138.00',
        ]);

        self::assertSame('success', $response);
        self::assertContains('wx_voucher', array_column($db->inserts, 'table'));
        self::assertNotContains('wx_pet_delivery_jobs', array_column($db->inserts, 'table'));
    }

    public function testWechatMetricsRecordFailureForInvalidV2Signature(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);
        $baseline = count($this->wechatMetrics('success'));

        $response = $this->handleWechatV2WithForgedSignature([
            'out_trade_no' => 'WXC202609990001',
            'transaction_id' => 'WX_METRIC_BADSIG',
            'openid' => 'oMetricBadSig',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
        self::assertSame([0], $this->newWechatMetrics('success', $baseline), '验签失败必须记录 success=0');
    }

    public function testWechatMetricsRecordSuccessForReplayedCallback(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);
        $fields = [
            'out_trade_no' => 'WXC202609990002',
            'transaction_id' => 'WX_METRIC_REPLAY',
            'openid' => 'oMetricReplay',
            'total_fee' => '13800',
            'nonce_str' => 'fixednonce0001',
        ];
        self::assertStringContainsString(
            '<return_code><![CDATA[SUCCESS]]>',
            $this->handleWechatV2($fields)
        );

        $baseline = count($this->wechatMetrics('success'));
        $response = $this->handleWechatV2($fields);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        self::assertSame([1], $this->newWechatMetrics('success', $baseline), '幂等回放必须记录 success=1');
    }

    public function testWechatMetricsRecordSuccessForNonSuccessTradeState(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);
        $baseline = count($this->wechatMetrics('success'));

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202609990003',
            'transaction_id' => 'WX_METRIC_PENDING',
            'openid' => 'oMetricPending',
            'total_fee' => '13800',
            'trade_state' => 'USERPAYING',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        self::assertSame([1], $this->newWechatMetrics('success', $baseline), '非成功状态的兼容 success 响应必须记录 success=1');
    }

    public function testWechatMetricsRecordSuccessAndLatencyOnSuccessfulVoucherPath(): void
    {
        $db = new PaymentAmountGuardDatabaseStub(false, ['amount' => '138.00']);
        $this->setDatabaseInstance($db);
        $baselineSuccess = count($this->wechatMetrics('success'));
        $baselineLatency = count($this->wechatMetrics('latency'));

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202609990004',
            'transaction_id' => 'WX_METRIC_OK',
            'openid' => 'oMetricOk',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        self::assertSame([1], $this->newWechatMetrics('success', $baselineSuccess));
        self::assertCount(1, $this->newWechatMetrics('latency', $baselineLatency), '成功回调必须记录 latency 样本');
    }

    public function testWechatNonPermanentCreateFailureQueuesRetryInsteadOfDeadLetter(): void
    {
        $db = new class(false, ['amount' => '138.00']) extends PaymentAmountGuardDatabaseStub {
            public function insert($table, $data)
            {
                if ((string) $table === 'wx_voucher') {
                    throw new RuntimeException('Deadlock found when trying to get lock');
                }
                return parent::insert($table, $data);
            }
        };
        $this->setDatabaseInstance($db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC202609990005',
            'transaction_id' => 'WX_METRIC_RETRY',
            'openid' => 'oMetricRetry',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $response);
        $pending = array_values(array_filter(
            $db->insertIgnores,
            static function (array $row): bool { return $row['table'] === 'wx_pending_vouchers'; }
        ));
        self::assertNotEmpty($pending, '非永久错误必须入补偿队列');
        $last = end($pending);
        self::assertSame('pending', $last['data']['status'] ?? null);
        self::assertSame('wechat_pay', $last['data']['source'] ?? null);
    }

    /** @return array<int,int|float> */
    private function alipayMetrics(string $type): array
    {
        $windowId = (int) (floor(time() / 60) * 60);
        $file = APP_ROOT . '/tmp/metrics/alipay_notify/' . $windowId . '.json';
        if (!is_file($file)) {
            return [];
        }
        $window = json_decode((string) file_get_contents($file), true);
        $values = $window['metrics'][$type] ?? [];
        return is_array($values) ? $values : [];
    }

    /** @return array<int,int|float> */
    private function newAlipayMetrics(string $type, int $baselineCount): array
    {
        return array_slice($this->alipayMetrics($type), $baselineCount);
    }

    /** @return array<int,int|float> */
    private function wechatMetrics(string $type): array
    {
        $windowId = (int) (floor(time() / 60) * 60);
        $file = APP_ROOT . '/tmp/metrics/wechat_notify/' . $windowId . '.json';
        if (!is_file($file)) {
            return [];
        }
        $window = json_decode((string) file_get_contents($file), true);
        $values = $window['metrics'][$type] ?? [];
        return is_array($values) ? $values : [];
    }

    /** @return array<int,int|float> */
    private function newWechatMetrics(string $type, int $baselineCount): array
    {
        return array_slice($this->wechatMetrics($type), $baselineCount);
    }

    /** @param array<string,string> $fields */
    private function handleWechatV2WithForgedSignature(array $fields): string
    {
        $payload = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'trade_state' => 'SUCCESS',
            'nonce_str' => bin2hex(random_bytes(8)),
        ], $fields);
        $payload['sign'] = strtoupper(md5('forged-signature'));

        $xml = '<xml>';
        foreach ($payload as $key => $value) {
            $xml .= '<' . $key . '><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $value) . ']]></' . $key . '>';
        }
        $xml .= '</xml>';
        return $this->handleWechatInput($xml);
    }

    /** @param array<string,string> $fields */
    private function handleWechatV2(array $fields): string
    {
        $payload = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'trade_state' => 'SUCCESS',
            'nonce_str' => bin2hex(random_bytes(8)),
        ], $fields);
        $signingFields = $payload;
        ksort($signingFields);
        $parts = [];
        foreach ($signingFields as $key => $value) {
            if ($key !== 'sign' && $value !== '') {
                $parts[] = $key . '=' . $value;
            }
        }
        $apiKey = (string) (EnvConfig::all()['API_KEY'] ?? '');
        $payload['sign'] = strtoupper(md5(implode('&', $parts) . '&key=' . $apiKey));
        // 生产在生成 replay marker 前会 trim 三个字段，测试以同样规范化定位 marker。
        $replayFile = APP_ROOT . '/tmp/wxpay_notify_v2_replay/' . hash(
            'sha256',
            trim((string) ($payload['transaction_id'] ?? '')) . "\n"
                . trim((string) ($payload['out_trade_no'] ?? '')) . "\n"
                . trim((string) ($payload['sign'] ?? ''))
        ) . '.seen';
        if (is_file($replayFile)) {
            self::assertTrue(unlink($replayFile), 'stale V2 replay marker must be removable before callback');
        }
        $this->fixtureFiles[] = $replayFile;

        $xml = '<xml>';
        foreach ($payload as $key => $value) {
            self::assertMatchesRegularExpression('/^[a-z_]+$/', $key);
            $xml .= '<' . $key . '><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $value) . ']]></' . $key . '>';
        }
        $xml .= '</xml>';

        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$key]);
            }
        }

        try {
            $response = $this->handleWechatInput($xml);
            if (strpos($response, '<return_code><![CDATA[SUCCESS]]>') !== false) {
                self::assertFileExists($replayFile, 'successful V2 callback must create its replay marker');
            }
            return $response;
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    private function handleWechatInput(string $body): string
    {
        return PhpInputFixture::withBody($body, static function (): string {
            return WechatNotifyHandler::handle();
        });
    }

    /**
     * 重定向 Logger 到隔离目录执行回调，返回 payment channel 日志全文。
     * 用于断言 [PaymentAmountGuard] 告警形态（前缀 + 消息 + order= 脱敏单号）。
     */
    private function withPaymentLog(callable $driver): string
    {
        $logDir = APP_ROOT . '/tmp/payment_notify_test_logs_' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $driver();
            $file = $logDir . '/payment.log';
            return is_file($file) ? (string) file_get_contents($file) : '';
        } finally {
            Logger::reset();
            foreach (glob($logDir . '/*.log') ?: [] as $logFile) {
                @unlink($logFile);
            }
            @rmdir($logDir);
        }
    }

    /** @param array<string,string> $fields */
    private function handleSignedAlipay(array $fields): string
    {
        [$privateKey, $publicKeyBody] = $this->generateRsaFixture();
        $params = array_merge([
            'app_id' => 'alipay-root-contract-app',
            'trade_status' => 'TRADE_SUCCESS',
            'notify_time' => date('Y-m-d H:i:s'),
            'sign_type' => 'RSA2',
        ], $fields);
        $params['sign'] = $this->signAlipayFixture($params, $privateKey);

        $currentConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($currentConfig, [
            'ALIPAY_APP_ID' => 'alipay-root-contract-app',
            'ALIPAY_PUBLIC_KEY' => $publicKeyBody,
        ]));

        try {
            return AlipayNotifyHandler::handle($params);
        } finally {
            EnvConfig::setForTesting($currentConfig);
        }
    }

    private function setDatabaseInstance($db): void
    {
        wxc_test_database_instance_property()->setValue(null, $db);
    }

    /**
     * @return array{0:string,1:string}
     */
    private function generateRsaFixture(): array
    {
        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($private);

        $details = openssl_pkey_get_details($private);
        self::assertIsArray($details);
        $publicPem = (string) ($details['key'] ?? '');

        openssl_pkey_export($private, $privatePem);
        $publicBody = trim(str_replace(
            ['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\r", "\n"],
            '',
            $publicPem
        ));

        return [(string) $privatePem, $publicBody];
    }

    private function signAlipayFixture(array $params, string $privateKey): string
    {
        unset($params['sign']);
        unset($params['sign_type']);
        ksort($params);
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value !== null && trim((string) $value) !== '' && substr((string) $value, 0, 1) !== '@') {
                $parts[] = $key . '=' . $value;
            }
        }

        $ok = openssl_sign(implode('&', $parts), $signature, $privateKey, OPENSSL_ALGO_SHA256);
        self::assertTrue($ok);
        return base64_encode($signature);
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    private function generateWechatCertificateFixture(): array
    {
        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($private);

        $csr = openssl_csr_new(['commonName' => 'wxpay-notify-fixture'], $private, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, null, $private, 1, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($cert);

        openssl_pkey_export($private, $privatePem);
        openssl_x509_export($cert, $certPem);
        $certPath = APP_ROOT . '/tmp/wxpay-notify-fixture-' . bin2hex(random_bytes(4)) . '.pem';
        if (!is_dir(dirname($certPath))) {
            mkdir(dirname($certPath), 0755, true);
        }
        file_put_contents($certPath, $certPem);
        $this->fixtureFiles[] = $certPath;

        $info = openssl_x509_parse($certPem);
        self::assertIsArray($info);
        $serial = strtoupper((string) ($info['serialNumberHex'] ?? ''));
        self::assertNotSame('', $serial, 'fixture certificate must expose serialNumberHex');

        return [(string) $privatePem, $certPath, $serial];
    }

    private function signWechatV3Fixture(string $timestamp, string $nonce, string $body, string $privateKey): string
    {
        $message = $timestamp . "\n" . $nonce . "\n" . $body . "\n";
        $ok = openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        self::assertTrue($ok);
        return base64_encode($signature);
    }

    private function tamperBase64Signature(string $signature): string
    {
        self::assertNotSame('', $signature);
        $replacement = $signature[0] === 'A' ? 'B' : 'A';
        return $replacement . substr($signature, 1);
    }

    private function validateWechatV3Fixture(
        string $body,
        string $timestamp,
        string $nonce,
        string $serial,
        string $signature,
        string $certPath
    ): bool {
        $currentConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($currentConfig, [
            'MCHID' => 'wxpay-fixture-mch',
            'WECHAT_APP_ID' => 'wxpay-fixture-app',
            'API_KEY' => 'wxpay-v2-fixture-key',
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => $certPath,
        ]));

        $replayDir = APP_ROOT . '/tmp/wxpay_notify_replay';
        if (!is_dir($replayDir)) {
            mkdir($replayDir, 0755, true);
        }
        $replayFile = $replayDir . '/' . hash('sha256', $nonce . "\n" . $body) . '.seen';
        file_put_contents($replayFile, (string) time());
        $this->fixtureFiles[] = $replayFile;

        $serverBackup = $_SERVER;
        $_SERVER['HTTP_WECHATPAY_SERIAL'] = $serial;
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = $signature;
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = $timestamp;
        $_SERVER['HTTP_WECHATPAY_NONCE'] = $nonce;

        try {
            $response = json_decode($this->handleWechatInput($body), true);
            return is_array($response) && ($response['code'] ?? '') === 'SUCCESS';
        } finally {
            $_SERVER = $serverBackup;
            EnvConfig::setForTesting($currentConfig);
        }
    }

    /** @return array<int,string> */
    private function v2ReplayMarkerFiles(): array
    {
        $files = glob(APP_ROOT . '/tmp/wxpay_notify_v2_replay/*.seen');
        if ($files === false) {
            return [];
        }
        sort($files);
        return $files;
    }

    private function extractMethodSource(string $source, string $methodName): string
    {
        $needle = 'function ' . $methodName;
        $methodPos = strpos($source, $needle);
        self::assertNotFalse($methodPos, "{$methodName} method must exist");

        $bodyStart = strpos($source, '{', (int) $methodPos);
        self::assertNotFalse($bodyStart, "{$methodName} body must start with brace");

        $depth = 1;
        $i = ((int) $bodyStart) + 1;
        while ($i < strlen($source) && $depth > 0) {
            $ch = $source[$i];
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
            }
            $i++;
        }

        return substr($source, (int) $bodyStart, $i - (int) $bodyStart);
    }
}

final class ManagedDeliveryNotifyDatabaseStub extends RecordingFakeDatabase
{
    private string $channel;
    private bool $failDeliveryLookup;

    public function __construct(string $channel, bool $failDeliveryLookup = false)
    {
        $this->channel = $channel;
        $this->failDeliveryLookup = $failDeliveryLookup;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        if ($this->failDeliveryLookup && (string) $table === 'wx_pet_deliveries') {
            throw new RuntimeException('simulated managed delivery transition failure');
        }
        return parent::update($table, $data, $where, $whereParams);
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        if (strpos($sql, 'FROM wx_payment_intents') !== false) {
            return [
                'id' => 701,
                'out_trade_no' => (string) ($params[0] ?? ''),
                'channel' => $this->channel,
                'plan_type' => 'standard',
                'phone' => '13800138000',
                'status' => 'created',
                'amount' => '138.00',
            ];
        }
        if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
            return [
                'id' => 801,
                'out_trade_no' => (string) ($params[0] ?? ''),
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
                'auto_public_authorized' => 0,
                'current_version' => 1,
                'public_version' => null,
            ];
        }
        return null;
    }
}

class PaymentAmountGuardDatabaseStub extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    private ?array $intent;

    private bool $throwOnIntentLookup;

    public function __construct(bool $throwOnIntentLookup = false, ?array $intent = null)
    {
        $this->throwOnIntentLookup = $throwOnIntentLookup;
        $this->intent = $intent;
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
        }
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return null;
        }
        if (strpos($sql, 'FROM wx_payment_intents') === false) {
            return null;
        }
        if ($this->throwOnIntentLookup) {
            $this->throwOnIntentLookup = false;
            throw new RuntimeException('simulated payment intent lookup failure');
        }
        if ($this->intent === null) {
            return null;
        }
        return array_merge([
            'id' => 1,
            'out_trade_no' => $params[0] ?? '',
            'channel' => 'wechat_pay',
            'plan_type' => 'standard',
            'phone' => '13800138000',
            'status' => 'created',
        ], $this->intent);
    }

    public function insertIgnore($table, $data)
    {
        $this->inserts[] = ['table' => (string) $table, 'data' => $data];
        return parent::insertIgnore($table, $data);
    }
}

final class PaymentManagedDeliveryCallbackStub extends PaymentAmountGuardDatabaseStub
{
    /** @var array<string,mixed>|null */
    private ?array $delivery;

    public function __construct(?array $intent, ?array $delivery)
    {
        parent::__construct(false, $intent);
        $this->delivery = $delivery;
    }

    public function getRow($sql, $params = [])
    {
        if (strpos((string) $sql, 'FROM wx_pet_deliveries') !== false) {
            return $this->delivery;
        }
        return parent::getRow($sql, $params);
    }
}

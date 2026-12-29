<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/AlipayService.php';

/** 测试子类：protected curlPost/sign/verifySign 是既有 seam，fake transport 直接覆盖。 */
final class AlipayServiceStub extends AlipayService
{
    /** @var callable(string,string):string|false */
    public $responder;

    /** @var array{url:string,data:string}|null */
    public $lastPost;

    protected function curlPost($url, $data)
    {
        $this->lastPost = ['url' => $url, 'data' => (string) $data];
        return ($this->responder)($url, $data);
    }

    public function callParentCurlPost(string $url, string $data)
    {
        return parent::curlPost($url, $data);
    }

    public function exposedSign(string $data, string $signType = 'RSA2'): string
    {
        return $this->sign($data, $signType);
    }

    /** @return bool|int */
    public function exposedVerifySign(string $data, string $sign, string $signType = 'RSA2')
    {
        return $this->verifySign($data, $sign, $signType);
    }
}

/**
 * AlipayServiceCoverageTest —— 刻画 AlipayService 的公共分支。
 *
 * 覆盖：配置加载异常、doWapPay/doPagePay 表单与签名、金额 number_format、
 * passback_params、timeout_express 钳位、verifyNotify 各拒绝分支、
 * sign() 的 PEM/PKCS8/PKCS1/空钥/坏钥/RSA 路径、verifySign 的
 * 空公钥/坏公钥/坏 base64/算法不匹配/openssl -1、doRefund 响应解析
 * 失败与上下文校验、ALIPAY_GATEWAY 白名单回退、curlPost 真网络失败。
 *
 * 不覆盖并说明：
 *   - L207-208 "缺少退款资金变更凭据"：validateRefundGatewayResponse 已保证
 *     refund_fee 为与期望一致的正数，故 fundChange!=Y && refundFee<=0 不可达。
 *   - L378-379 openssl_sign 失败：openssl_pkey_get_private 已验证密钥合法，
 *     合法 RSA key 下 sign 不会失败，无 seam 注入 EVP 内部错误。
 *   - L463-465 curl_exec 返回 false 但 errno==0：libcurl 语义上 errno!=0
 *     才有 false，无法确定性构造。
 */
final class AlipayServiceCoverageTest extends TestCase
{
    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var array<string,string|false> */
    private array $previousProxyEnv = [];

    private string $rsaPrivatePem = '';
    private string $rsaPrivateBody = '';
    private string $rsaPublicBody = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_ali_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $this->previousEnvConfig = EnvConfig::all();

        $priv = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($priv);
        openssl_pkey_export($priv, $pem);
        $this->rsaPrivatePem = $pem;
        $this->rsaPrivateBody = $this->pemBody($pem);
        $details = openssl_pkey_get_details($priv);
        self::assertIsArray($details);
        $this->rsaPublicBody = $this->pemBody($details['key']);

        $this->setAlipayEnv([]);
    }

    protected function tearDown(): void
    {
        $this->restoreProxyEnv();
        EnvConfig::setForTesting($this->previousEnvConfig);
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── 配置加载 ──────────────────────────────────────────────────

    public function testLoadConfigThrowsOnEmptyConfig(): void
    {
        EnvConfig::setForTesting([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('支付宝配置文件格式错误');
        new AlipayServiceStub();
    }

    public function testLoadConfigWarnsWhenAppIdMissing(): void
    {
        $this->setAlipayEnv(['ALIPAY_APP_ID' => null]);
        new AlipayServiceStub();

        self::assertLogContains('ALIPAY_APP_ID 未配置');
    }

    // ── 支付表单（doWapPay / doPagePay）─────────────────────────────

    public function testDoWapPayBuildsSignedFormWithMoneyAndAttach(): void
    {
        $service = $this->service();
        $html = $service
            ->setTotalFee('138')
            ->setOutTradeNo('WXC_ALI_001')
            ->setOrderName('信息技术服务')
            ->setPhone('13900139000')
            ->setAutoUse(1)
            ->setSpecies('cat')
            ->setDraftId(7)
            ->doWapPay();

        self::assertStringContainsString('alipaysubmit', $html);
        self::assertStringContainsString('https://openapi.alipay.com/gateway.do?charset=utf-8', $html);
        self::assertStringContainsString("document.forms['alipaysubmit'].submit()", $html, 'autoSubmit 默认开启');

        $params = $this->extractFormParams($html);
        self::assertSame('alipay.trade.wap.pay', $params['method']);
        self::assertSame('ali-app-001', $params['app_id']);
        self::assertSame('RSA2', $params['sign_type']);
        self::assertNotEmpty($params['sign']);

        $biz = json_decode($params['biz_content'], true);
        self::assertIsArray($biz);
        self::assertSame('WXC_ALI_001', $biz['out_trade_no']);
        self::assertSame('QUICK_WAP_WAY', $biz['product_code']);
        self::assertSame('138.00', $biz['total_amount'], '金额必须格式化为两位小数');
        self::assertSame('信息技术服务', $biz['subject']);
        self::assertSame('5m', $biz['timeout_express'], '默认 300s → 5m');

        $passback = [];
        parse_str(urldecode($biz['passback_params']), $passback);
        self::assertSame('13900139000', $passback['p']);
        self::assertSame('1', $passback['au']);
        self::assertSame('CAT', $passback['sp'], 'species 必须大写截断');
        self::assertSame('7', $passback['d']);
    }

    public function testDoPagePayWithoutAutoSubmitOmitsScriptTag(): void
    {
        $service = $this->service();
        $html = $service
            ->setTotalFee('0.995')
            ->setOutTradeNo('WXC_ALI_002')
            ->setOrderName('n')
            ->doPagePay(false);

        $params = $this->extractFormParams($html);
        $biz = json_decode($params['biz_content'], true);
        self::assertSame('alipay.trade.page.pay', $params['method']);
        self::assertSame('FAST_INSTANT_TRADE_PAY', $biz['product_code']);
        self::assertSame('1.00', $biz['total_amount'], '0.995 必须四舍五入为 1.00');
        self::assertArrayNotHasKey('passback_params', $biz, '无 attach 字段时不得出现 passback_params');
        self::assertStringNotContainsString('<script>', $html, 'autoSubmit=false 不得带自动提交脚本');
    }

    public function testTimeoutExpressClampsBelowSixtySeconds(): void
    {
        $this->setAlipayEnv(['PAYMENT_TIMEOUT' => '10']);
        $biz = $this->payBizContent();
        self::assertSame('1m', $biz['timeout_express'], '下限 60s → 1m');
    }

    public function testTimeoutExpressClampsAboveOneDay(): void
    {
        $this->setAlipayEnv(['PAYMENT_TIMEOUT' => '99999']);
        $biz = $this->payBizContent();
        self::assertSame('1440m', $biz['timeout_express'], '上限 86400s → 1440m');
    }

    public function testTimeoutExpressRoundsUpPartialMinutes(): void
    {
        $this->setAlipayEnv(['PAYMENT_TIMEOUT' => '90']);
        $biz = $this->payBizContent();
        self::assertSame('2m', $biz['timeout_express'], '90s 必须向上取整为 2m');
    }

    // ── verifyNotify ──────────────────────────────────────────────

    public function testVerifyNotifyRejectsMissingSign(): void
    {
        $service = $this->service();
        self::assertFalse($service->verifyNotify(['app_id' => 'ali-app-001']));
        self::assertLogContains('缺少 sign 或 sign_type');
    }

    public function testVerifyNotifyRejectsBadSignature(): void
    {
        $service = $this->service();
        self::assertFalse($service->verifyNotify([
            'app_id' => 'ali-app-001',
            'sign' => base64_encode('bad-signature'),
            'sign_type' => 'RSA2',
        ]));
        self::assertLogContains('verifyNotify 签名验证失败');
    }

    public function testVerifyNotifyRejectsForeignAppId(): void
    {
        $service = $this->service();
        $params = [
            'app_id' => 'other-app',
            'trade_no' => 'T123',
        ];
        $params['sign'] = $this->alipaySign($params);
        $params['sign_type'] = 'RSA2';

        self::assertFalse($service->verifyNotify($params));
        self::assertLogContains("app_id 不匹配: 收到 'other-app'");
    }

    public function testVerifyNotifyAcceptsValidSignedParams(): void
    {
        $service = $this->service();
        $params = [
            'app_id' => 'ali-app-001',
            'trade_no' => 'T123',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->alipaySign($params);
        $params['sign_type'] = 'RSA2';

        self::assertTrue($service->verifyNotify($params));
    }

    // ── sign() 路径 ───────────────────────────────────────────────

    public function testSignThrowsWhenPrivateKeyEmpty(): void
    {
        $this->setAlipayEnv(['ALIPAY_PRIVATE_KEY' => '']);
        $service = new AlipayServiceStub();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('支付宝私钥未配置');
        $service->exposedSign('data');
    }

    public function testSignAcceptsBase64Pkcs8KeyBody(): void
    {
        $service = $this->service();
        // 不带 BEGIN 标记 → PKCS#8 包裹后可用
        $service2 = $this->serviceWith(['ALIPAY_PRIVATE_KEY' => $this->rsaPrivateBody]);
        $signature = $service2->exposedSign('payload');

        self::assertNotEmpty($signature);
        self::assertSame(1, openssl_verify(
            'payload',
            (string) base64_decode($signature, true),
            "-----BEGIN PUBLIC KEY-----\n{$this->rsaPublicBody}\n-----END PUBLIC KEY-----",
            OPENSSL_ALGO_SHA256
        ));
    }

    public function testSignFallsBackToPkcs1WhenPkcs8WrapFails(): void
    {
        // 坏钥：PKCS#8 包裹失败 → PKCS#1 包裹也失败 → 私钥格式错误
        $service = $this->serviceWith(['ALIPAY_PRIVATE_KEY' => 'not-a-real-key']);
        try {
            $service->exposedSign('payload');
            self::fail('must throw');
        } catch (Exception $e) {
            self::assertSame('私钥格式错误', $e->getMessage());
        }
        self::assertLogContains('RSA 私钥格式错误');
    }

    public function testSignWithNonRsa2UsesDefaultAlgorithm(): void
    {
        $service = $this->service();
        $signature = $service->exposedSign('payload', 'RSA');

        self::assertSame(1, openssl_verify(
            'payload',
            (string) base64_decode($signature, true),
            "-----BEGIN PUBLIC KEY-----\n{$this->rsaPublicBody}\n-----END PUBLIC KEY-----",
            OPENSSL_ALGO_SHA1
        ), 'RSA(signType!=RSA2) 必须走默认 SHA1 签名');
    }

    // ── verifySign() 路径 ─────────────────────────────────────────

    public function testVerifySignFailsWhenPublicKeyEmpty(): void
    {
        $service = $this->serviceWith(['ALIPAY_PUBLIC_KEY' => '']);
        self::assertFalse($service->exposedVerifySign('d', base64_encode('s')));
        self::assertLogContains('支付宝公钥为空');
    }

    public function testVerifySignFailsOnMalformedPublicKey(): void
    {
        $service = $this->serviceWith(['ALIPAY_PUBLIC_KEY' => 'not-a-key']);
        $result = $this->withSuppressedWarnings(static function () use ($service) {
            return $service->exposedVerifySign('d', base64_encode('s'));
        });
        self::assertFalse($result);
        self::assertLogContains('支付宝公钥格式错误');
    }

    public function testVerifySignFailsOnInvalidBase64Signature(): void
    {
        $service = $this->service();
        self::assertFalse($service->exposedVerifySign('d', '%%%not-base64%%%'));
        self::assertLogContains('签名 base64 解码失败');
    }

    public function testVerifySignWithNonRsa2VerifiesSha1(): void
    {
        $service = $this->service();
        $signature = $service->exposedSign('payload', 'RSA');
        self::assertTrue($service->exposedVerifySign('payload', $signature, 'RSA'));
    }

    public function testVerifySignLogsInternalErrorOnKeyAlgoMismatch(): void
    {
        // EC 公钥 + RSA2 验签 → openssl_verify 返回 -1（EVP 内部错误）
        $ec = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($ec);
        $details = openssl_pkey_get_details($ec);
        self::assertIsArray($details);
        $ecPubBody = $this->pemBody($details['key']);

        $service = $this->serviceWith(['ALIPAY_PUBLIC_KEY' => $ecPubBody]);
        $result = $this->withSuppressedWarnings(static function () use ($service) {
            return $service->exposedVerifySign('d', base64_encode('sig'));
        });
        self::assertFalse($result);
        self::assertLogContains('openssl_verify 错误');
    }

    // ── doRefund 响应解析与校验 ───────────────────────────────────

    public function testDoRefundFailsOnEmptyResponse(): void
    {
        $service = $this->service();
        $service->responder = static function (): string {
            return '';
        };
        $result = $service->doRefund('WXC_R_1', 'R1', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('网络请求失败', $result['message']);
        self::assertLogContains('doRefund 请求失败: 空响应');
    }

    public function testDoRefundFailsOnNonJsonResponse(): void
    {
        $service = $this->service();
        $service->responder = static function (): string {
            return 'not-json{';
        };
        $result = $service->doRefund('WXC_R_1', 'R1', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('响应解析失败', $result['message']);
    }

    public function testDoRefundFailsWhenResponseNodeKeyAbsent(): void
    {
        $service = $this->service();
        $service->responder = static function (): string {
            return '{"other_node":{"code":"10000"}}';
        };
        $result = $service->doRefund('WXC_R_1', 'R1', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('响应格式错误', $result['message']);
    }

    public function testDoRefundFailsWhenResponseNodeHasNoBrace(): void
    {
        $service = $this->service();
        // 合法 JSON：key 存在但其后没有 '{' → extract 返回 null
        $service->responder = static function (): string {
            return '{"alipay_trade_refund_response":null,"sign":"x","sign_type":"RSA2"}';
        };
        $result = $service->doRefund('WXC_R_1', 'R1', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('响应格式错误', $result['message']);
    }

    public function testDoRefundFailsWhenBraceInsideStringNeverCloses(): void
    {
        $service = $this->service();
        // 合法 JSON，但 '{' 出现在字符串值内：extract 从该 '{' 开始扫描，
        // 后续 '}' 都在引号态被跳过 → 循环耗尽返回 null
        $service->responder = static function (): string {
            return '{"alipay_trade_refund_response":"{x"}';
        };
        $result = $service->doRefund('WXC_R_1', 'R1', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('响应格式错误', $result['message']);
    }

    public function testDoRefundRejectsAppIdMismatch(): void
    {
        $service = $this->service();
        $service->responder = function (): string {
            return $this->signedRefundResponse([
                'code' => '10000', 'msg' => 'Success', 'app_id' => 'evil-app',
                'out_trade_no' => 'WXC_R_2', 'out_request_no' => 'R2',
                'refund_fee' => '10.00', 'fund_change' => 'Y', 'trade_no' => 'ALIT',
            ]);
        };
        $result = $service->doRefund('WXC_R_2', 'R2', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('支付宝退款响应上下文不匹配', $result['message']);
    }

    public function testDoRefundRejectsOutRequestNoMismatch(): void
    {
        $service = $this->service();
        $service->responder = function (): string {
            return $this->signedRefundResponse([
                'code' => '10000', 'msg' => 'Success', 'app_id' => 'ali-app-001',
                'out_trade_no' => 'WXC_R_3', 'out_request_no' => 'OTHER_NO',
                'refund_fee' => '10.00', 'fund_change' => 'Y', 'trade_no' => 'ALIT',
            ]);
        };
        $result = $service->doRefund('WXC_R_3', 'R3', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('支付宝退款响应上下文不匹配', $result['message']);
    }

    public function testDoRefundRejectsMissingRefundFee(): void
    {
        $service = $this->service();
        $service->responder = function (): string {
            return $this->signedRefundResponse([
                'code' => '10000', 'msg' => 'Success', 'app_id' => 'ali-app-001',
                'out_trade_no' => 'WXC_R_4', 'out_request_no' => 'R4',
                'fund_change' => 'Y', 'trade_no' => 'ALIT',
            ]);
        };
        $result = $service->doRefund('WXC_R_4', 'R4', 10.00);

        self::assertFalse($result['success']);
        self::assertSame('支付宝退款响应上下文不匹配', $result['message']);
    }

    public function testDoRefundSucceedsWithValidSignedResponse(): void
    {
        $service = $this->service();
        $service->responder = function (): string {
            return $this->signedRefundResponse([
                'code' => '10000', 'msg' => 'Success', 'app_id' => 'ali-app-001',
                'out_trade_no' => 'WXC_R_5', 'out_request_no' => 'R5',
                'refund_fee' => '10.00', 'fund_change' => 'Y',
                'trade_no' => 'ALIT999', 'buyer_logon_id' => 'buyer@example.com',
            ]);
        };
        $result = $service->doRefund('WXC_R_5', 'R5', 10.00);

        self::assertTrue($result['success']);
        self::assertSame('ALIT999', $result['refund_id']);
        self::assertSame('buyer@example.com', $result['buyer_logon_id']);

        // 请求金额字段断言：number_format 两位小数
        $posted = [];
        parse_str($service->lastPost['data'], $posted);
        $biz = json_decode($posted['biz_content'], true);
        self::assertSame('10.00', $biz['refund_amount']);
        self::assertSame('alipay.trade.refund', $posted['method']);
    }

    // ── 网关白名单 ────────────────────────────────────────────────

    public function testSandboxGatewayIsAccepted(): void
    {
        $service = $this->serviceWith(['ALIPAY_GATEWAY' => 'https://openapi-sandbox.alipay.com/gateway.do']);
        $html = $service->setTotalFee('1')->setOutTradeNo('N')->setOrderName('n')->doWapPay();

        self::assertStringContainsString('https://openapi-sandbox.alipay.com/gateway.do', $html);
    }

    public function testInvalidGatewayFallsBackToProduction(): void
    {
        $service = $this->serviceWith(['ALIPAY_GATEWAY' => 'https://evil.example.com/gateway']);
        $html = $service->setTotalFee('1')->setOutTradeNo('N')->setOrderName('n')->doWapPay();

        self::assertStringContainsString('https://openapi.alipay.com/gateway.do', $html);
        self::assertStringNotContainsString('evil.example.com', $html);
        self::assertLogContains('ALIPAY_GATEWAY 非法，已回退生产网关');
    }

    // ── curlPost 真网络失败（无 seam 的默认路径）────────────────────

    public function testCurlPostReturnsFalseWhenEndpointRefused(): void
    {
        $this->forceConnectionRefused();
        $service = $this->service();
        $result = $service->callParentCurlPost('https://openapi.alipay.com/gateway.do', 'a=b');

        self::assertFalse($result);
        self::assertLogContains('curlPost 失败');
    }

    // ── helpers ──────────────────────────────────────────────────

    /** @param array<string,string|null> $overrides */
    private function setAlipayEnv(array $overrides): void
    {
        $config = array_merge($this->previousEnvConfig, array_filter([
            'ALIPAY_APP_ID' => 'ali-app-001',
            'ALIPAY_PRIVATE_KEY' => $this->rsaPrivatePem,
            'ALIPAY_PUBLIC_KEY' => $this->rsaPublicBody,
            'ALIPAY_NOTIFY_URL' => 'https://merchant.example/app/notify/alipay',
            'ALIPAY_RETURN_URL' => 'https://merchant.example/app/return',
        ], static function ($v) {
            return $v !== null;
        }));
        foreach ($overrides as $key => $value) {
            if ($value === null) {
                unset($config[$key]);
            } else {
                $config[$key] = $value;
            }
        }
        EnvConfig::setForTesting($config);
    }

    private function service(): AlipayServiceStub
    {
        return new AlipayServiceStub();
    }

    /** @param array<string,string|null> $overrides */
    private function serviceWith(array $overrides): AlipayServiceStub
    {
        $this->setAlipayEnv($overrides);
        return new AlipayServiceStub();
    }

    /** @return array<string,string> 解析表单 hidden input（HTML 反转义后） */
    private function extractFormParams(string $html): array
    {
        preg_match_all("/<input type='hidden' name='([^']+)' value='([^']*)'\/>/", $html, $m, PREG_SET_ORDER);
        $params = [];
        foreach ($m as $match) {
            $params[html_entity_decode($match[1], ENT_QUOTES, 'UTF-8')]
                = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
        }
        self::assertNotEmpty($params, '表单必须包含隐藏字段');
        return $params;
    }

    /** @return array<string,mixed> */
    private function payBizContent(): array
    {
        $html = $this->service()
            ->setTotalFee('1')->setOutTradeNo('N')->setOrderName('n')->doWapPay();
        $params = $this->extractFormParams($html);
        $biz = json_decode($params['biz_content'], true);
        self::assertIsArray($biz);
        return $biz;
    }

    /** 模拟支付宝签名：ksort + k=v& + RSA2/SHA256 */
    private function alipaySign(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            if ($v !== '' && $v !== null && substr((string) $v, 0, 1) !== '@') {
                $parts[] = $k . '=' . $v;
            }
        }
        openssl_sign(implode('&', $parts), $sign, $this->rsaPrivatePem, OPENSSL_ALGO_SHA256);
        return base64_encode($sign);
    }

    /**
     * 构造带合法签名的退款响应：sign 覆盖响应节点的原始 JSON 字节，
     * 与生产 extractRefundResponseContent 提取的内容一致。
     *
     * @param array<string,string> $node
     */
    private function signedRefundResponse(array $node): string
    {
        $nodeJson = json_encode($node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        openssl_sign($nodeJson, $sign, $this->rsaPrivatePem, OPENSSL_ALGO_SHA256);
        return '{"alipay_trade_refund_response":' . $nodeJson
            . ',"sign":"' . base64_encode($sign) . '","sign_type":"RSA2"}';
    }

    private function pemBody(string $pem): string
    {
        return implode('', array_map('trim', array_filter(
            explode("\n", $pem),
            static function (string $line): bool {
                return $line !== '' && strpos($line, '-----') !== 0;
            }
        )));
    }

    /** @return mixed */
    private function withSuppressedWarnings(callable $fn)
    {
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    private function assertLogContains(string $needle): void
    {
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString($needle, $log);
    }

    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            $this->previousProxyEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->previousProxyEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->previousProxyEnv = [];
    }
}

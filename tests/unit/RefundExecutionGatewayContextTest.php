<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * RefundExecutionService 网关上下文契约：
 *  - 微信退款响应必须经签名 + 上下文（appid/mch_id/金额）双重校验后才允许同步成功
 *  - 缺退款单 ID 的资金不变量必须 fail-closed（非 deferred、终态隔离）
 * 通过 createProviderTransport/Configuration 测试缝注入受控 provider 应答。
 */
final class RefundExecutionGatewayContextTest extends TestCase
{
    private const API_KEY = 'CTX-TEST-API-KEY';
    private const APP_ID = 'wxAPPCTX';
    private const MCH_ID = 'mchCTX001';
    private const REQUEST_ID = 8;

    private $previousDatabaseInstance = null;
    private $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnv, [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]));
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        EnvConfig::setForTesting($this->previousEnv);
        parent::tearDown();
    }

    /** @param array<string,string> $fields */
    private function signedRefundXml(array $fields, string $apiKey = self::API_KEY): string
    {
        ksort($fields);
        $buff = '';
        foreach ($fields as $k => $v) {
            if ($k !== 'sign' && $v !== '') {
                $buff .= $k . '=' . $v . '&';
            }
        }
        $fields['sign'] = strtoupper(md5(trim($buff, '&') . '&key=' . $apiKey));
        $xml = '<xml>';
        foreach ($fields as $k => $v) {
            $xml .= '<' . $k . '><![CDATA[' . $v . ']]></' . $k . '>';
        }
        return $xml . '</xml>';
    }

    /** @param array<string,string> $overrides */
    private function validRefundResponse(array $overrides = [], string $apiKey = self::API_KEY): string
    {
        return $this->signedRefundXml(array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => self::APP_ID,
            'mch_id' => self::MCH_ID,
            'transaction_id' => 'TX-CTX-1',
            'out_refund_no' => 'RF-CTX-1',
            'total_fee' => '13800',
            'refund_fee' => '5000',
            'refund_id' => 'RID-CTX-1',
        ], $overrides), $apiKey);
    }

    private function voucher(array $overrides = []): array
    {
        return array_merge([
            'id' => 21,
            'voucher_code' => 'VC-CTX',
            'status' => 'used',
            'price' => 138.0,
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-CTX-1',
            'out_trade_no' => 'OT-CTX-1',
            'wx_refund_id' => '',
        ], $overrides);
    }

    private function preconditionRow(array $overrides = []): array
    {
        return array_merge([
            'id' => self::REQUEST_ID,
            'voucher_id' => 21,
            'status' => 'approved',
            'refund_no' => 'RF-CTX-1',
            'refund_amount' => 50.0,
            'last_error' => null,
            'dispatch_token' => null,
            'dispatch_started_at' => null,
            'voucher_row_id' => 21,
            'voucher_status' => 'used',
            'wx_refund_id' => '',
            'price' => 138.0,
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-CTX-1',
            'out_trade_no' => 'OT-CTX-1',
        ], $overrides);
    }

    private function intent(?array $voucher = null, ?float $amount = null, ?string $refundNo = null): RefundIntent
    {
        return new RefundIntent(
            RefundIntent::REVIEW_APPROVE,
            self::REQUEST_ID,
            $voucher ?? $this->voucher(),
            $refundNo ?? 'RF-CTX-1',
            $amount ?? 50.0,
            ['voucher_id' => 21, 'voucher_status' => 'used']
        );
    }

    private function alipayVoucher(): array
    {
        return $this->voucher([
            'payment_channel' => 'alipay',
            'wx_transaction_id' => '',
            'out_trade_no' => 'OT-CTX-1',
        ]);
    }

    /**
     * 构造支付宝同步退款应答 JSON。
     * @param array<string,mixed> $responseFields
     * @param array<string,mixed> $envelope
     */
    private function alipayResponse(array $responseFields = [], array $envelope = []): string
    {
        $inner = array_merge([
            'code' => '10000',
            'msg' => 'Success',
            'out_trade_no' => 'OT-CTX-1',
            'out_request_no' => 'RF-CTX-1',
            'refund_fee' => '50.00',
            'fund_change' => 'Y',
            'trade_no' => 'AT-CTX-1',
            'buyer_logon_id' => 'buyer@example.com',
        ], $responseFields);
        $json = json_encode($inner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);
        // 外层保留响应节点的原始 JSON 字节（doRefund 直接子串抽取），
        // 手工拼接而非二次 json_encode，避免转义形式漂移。
        $raw = '{"alipay_trade_refund_response":' . $json
            . ',"sign":"' . (string) ($envelope['sign'] ?? 'RESP-SIGN') . '"'
            . ',"sign_type":"' . (string) ($envelope['sign_type'] ?? 'RSA2') . '"'
            . '}';
        return $raw;
    }

    /**
     * @param string|callable|null $response
     * @return array{0:RefundExecutionContextDbStub,1:RefundExecutionTransportStub}
     */
    private function alipayFixture($response, ?callable $verifier = null): array
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow([
            'payment_channel' => 'alipay',
            'wx_transaction_id' => '',
        ]);
        wxc_test_database_instance_property()->setValue(null, $db);

        // 网关在父类构造期创建，verifier/response 必须经构造参数注入
        $service = new RefundExecutionTransportStub($db, $verifier, $response);
        return [$db, $service];
    }

    /**
     * outcome_unknown 路径把渠道消息写入 last_error（空格折叠为下划线）。
     */
    private function isolatedLastError(RecordingFakeDatabase $db): string
    {
        foreach (array_reverse($db->updates) as $update) {
            $lastError = (string) ($update['data']['last_error'] ?? '');
            if (strpos($lastError, 'outcome_unknown=') !== false) {
                return $lastError;
            }
        }
        return '';
    }

    public function testSignedContextMatchingRefundResponseSyncsSuccess(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        $service->transportResult = $this->validRefundResponse();

        $result = $service->execute($this->intent());

        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertTrue($result->success());
        // dispatch CAS claim 必须先写 ownership
        $claim = null;
        foreach ($db->updates as $update) {
            if (($update['data']['dispatch_token'] ?? null) !== null && $update['table'] === 'wx_refund_requests') {
                $claim = $update;
                break;
            }
        }
        self::assertNotNull($claim, 'dispatch claim must write ownership token before provider I/O');
        self::assertStringContainsString(
            RefundExecutionService::DISPATCH_PENDING_MARKER,
            (string) ($claim['data']['last_error'] ?? '')
        );
    }

    public function testWrongAppidResponseIsIsolatedEvenWhenSignatureValid(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        // 签名正确（覆盖伪造 appid）但上下文不匹配：必须按未知结果隔离，
        // 不允许把异渠道应答同步成成功。
        $service->transportResult = $this->validRefundResponse(['appid' => 'wxEVIL']);

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
        self::assertTrue($result->terminal());
    }

    public function testWrongMerchantIdResponseIsIsolatedEvenWhenSignatureValid(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        $service->transportResult = $this->validRefundResponse(['mch_id' => 'mchEVIL']);

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testMissingRequestIdIsTerminalNonDeferredInvariant(): void
    {
        $db = new RefundExecutionContextDbStub();
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        $intent = new RefundIntent(
            RefundIntent::REVIEW_APPROVE,
            0,
            $this->voucher(),
            'RF-NO-REQUEST',
            50.0,
            ['voucher_id' => 21]
        );

        $result = $service->execute($intent);

        self::assertSame('invariant_no_request', $result->outcome());
        self::assertFalse($result->success());
        self::assertFalse($result->deferred(), 'invariant violation must not be retried as deferred');
        self::assertTrue($result->terminal(), 'invariant violation must isolate as terminal');
        self::assertSame([], $db->updates, 'invariant path must not write dispatch ownership');
    }

    public function testWechatRefundFenRoundsHalfUpAndForwardsProviderArgs(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow([
            'price' => 138.005,
            'refund_amount' => 50.005,
        ]);
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        // total_fee=13801 / refund_fee=5001：round() 语义必须与 provider 期望金额一致
        $service->transportResult = $this->validRefundResponse([
            'total_fee' => '13801',
            'refund_fee' => '5001',
        ]);

        $result = $service->execute($this->intent(
            $this->voucher(['price' => 138.005]),
            50.005
        ));

        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertSame(1, count($service->wechatCalls));
        [$txId, $refundNo, $totalFen, $refundFen, $notifyUrl] = $service->wechatCalls[0];
        self::assertSame('TX-CTX-1', $txId);
        self::assertSame('RF-CTX-1', $refundNo);
        self::assertSame(13801, $totalFen, 'total fen must round half-up, not floor');
        self::assertSame(5001, $refundFen, 'refund fen must round half-up, not floor');
        self::assertStringEndsWith('/app/notify/wechat/refund', $notifyUrl);
    }

    public function testWechatZeroRefundAmountIsPreflightRejected(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow(['refund_amount' => 0.0]);
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        $service->transportResult = $this->validRefundResponse(['refund_fee' => '0']);

        $result = $service->execute($this->intent(null, 0.0));

        self::assertSame('gateway_preflight_deferred', $result->outcome());
        self::assertSame([], $service->wechatCalls, 'zero refund must never reach provider I/O');
        self::assertSame('preflight_rejected', $result->gatewayResult()['failure_type'] ?? '');
    }

    public function testWechatZeroPriceIsPreflightRejectedWithMissingAmountMessage(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow(['price' => 0.0]);
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);

        $result = $service->execute($this->intent($this->voucher(['price' => 0.0])));

        self::assertSame('gateway_preflight_deferred', $result->outcome());
        self::assertSame('原订单金额缺失，无法发起退款', $result->gatewayResult()['message'] ?? '');
        self::assertSame([], $service->wechatCalls);
    }

    public function testWechatMissingPriceIsPreflightRejectedWithMissingAmountMessage(): void
    {
        $voucher = $this->voucher();
        unset($voucher['price']);
        $precondition = $this->preconditionRow();
        unset($precondition['price']);

        $db = new RefundExecutionContextDbStub();
        $db->precondition = $precondition;
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);

        $result = $service->execute($this->intent($voucher));

        self::assertSame('gateway_preflight_deferred', $result->outcome());
        self::assertSame('原订单金额缺失，无法发起退款', $result->gatewayResult()['message'] ?? '');
        self::assertSame([], $service->wechatCalls);
    }

    public function testWechatSuccessNormalizationKeepsProviderMessageAndFields(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow();
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);
        $service->transportResult = $this->validRefundResponse();

        $result = $service->execute($this->intent());

        self::assertSame('gateway_success_synced', $result->outcome());
        $gateway = $result->gatewayResult();
        self::assertSame(true, $gateway['success']);
        self::assertSame('退款成功', $gateway['message']);
        self::assertSame('wechat', $gateway['provider']);
        self::assertSame('none', $gateway['failure_type']);
        self::assertSame('submitted', $gateway['completion']);
        self::assertSame('RID-CTX-1', $gateway['refund_id']);
    }

    public function testWechatPreflightFailureShapeIsComplete(): void
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow(['price' => 0.0]);
        wxc_test_database_instance_property()->setValue(null, $db);

        $service = new RefundExecutionTransportStub($db);

        $result = $service->execute($this->intent($this->voucher(['price' => 0.0])));

        $gateway = $result->gatewayResult();
        self::assertArrayHasKey('success', $gateway);
        self::assertSame(false, $gateway['success']);
        self::assertSame('wechat', $gateway['provider']);
        self::assertSame('preflight_rejected', $gateway['failure_type']);
        self::assertSame('none', $gateway['completion']);
    }

    public function testAlipaySignedValidRefundResponseSyncsCompleted(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertTrue($result->success());
        self::assertTrue($result->terminal());
        $gateway = $result->gatewayResult();
        self::assertSame('alipay', $gateway['provider']);
        self::assertSame('completed', $gateway['completion']);
        self::assertSame('退款成功', $gateway['message']);
        self::assertSame('AT-CTX-1', $gateway['refund_id']);
        self::assertSame(1, count($service->alipayCalls));
        self::assertSame('https://openapi.alipay.com/gateway.do', $service->alipayCalls[0]['url']);
    }

    public function testAlipayRequestCarriesContextAndSignatureParams(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse(),
            function () { return true; }
        );

        $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame(1, count($service->alipayCalls));
        parse_str($service->alipayCalls[0]['data'], $params);
        self::assertSame('controlled_app', $params['app_id'] ?? null);
        self::assertSame('alipay.trade.refund', $params['method'] ?? null);
        self::assertSame('JSON', $params['format'] ?? null);
        self::assertSame('utf-8', $params['charset'] ?? null);
        self::assertSame('RSA2', $params['sign_type'] ?? null);
        self::assertSame('1.0', $params['version'] ?? null);
        self::assertNotEmpty($params['timestamp'] ?? null);
        self::assertNotEmpty($params['sign'] ?? null);
        $biz = json_decode((string) ($params['biz_content'] ?? ''), true);
        self::assertSame('OT-CTX-1', $biz['out_trade_no'] ?? null);
        self::assertSame('RF-CTX-1', $biz['out_request_no'] ?? null);
        self::assertSame('50.00', $biz['refund_amount'] ?? null);
        self::assertSame('用户申请退款', $biz['refund_reason'] ?? null);
    }

    public function testAlipayMissingVerifierFailsClosedNotSuccess(): void
    {
        [, $service] = $this->alipayFixture($this->alipayResponse(), null);

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
        self::assertTrue($result->terminal());
    }

    public function testAlipayVerifierReceivesSignedContentSignAndSignType(): void
    {
        $seen = [];
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([], ['sign_type' => 'RSA1']),
            function (string $data, string $sign, string $signType) use (&$seen) {
                $seen = [$data, $sign, $signType];
                return true;
            }
        );

        $service->execute($this->intent($this->alipayVoucher()));

        self::assertCount(3, $seen);
        self::assertStringContainsString('"code":"10000"', $seen[0]);
        self::assertSame('RESP-SIGN', $seen[1]);
        self::assertSame('RSA1', $seen[2], 'sign_type must be forwarded verbatim to verifier');
    }

    public function testAlipayMissingSignReportsSignatureMissingNotGenericFailure(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse([], ['sign' => '']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertStringContainsString('outcome_unknown=支付宝退款响应签名缺失', $this->isolatedLastError($db));
    }

    public function testAlipayMismatchedOutTradeNoIsRejected(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(['out_trade_no' => 'OT-EVIL']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertStringContainsString('outcome_unknown=支付宝退款响应上下文不匹配', $this->isolatedLastError($db));
    }

    public function testAlipayNonNumericRefundFeeIsRejected(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(['refund_fee' => 'abc']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertStringContainsString('outcome_unknown=支付宝退款响应上下文不匹配', $this->isolatedLastError($db));
    }

    public function testAlipayMismatchedRefundFeeIsRejected(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(['refund_fee' => '40.00']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertStringContainsString('outcome_unknown=支付宝退款响应上下文不匹配', $this->isolatedLastError($db));
    }

    public function testAlipayZeroRefundAmountIsRejected(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(['refund_fee' => '0.00', 'fund_change' => 'Y']),
            function () { return true; }
        );
        $db->precondition['refund_amount'] = 0.0;

        $result = $service->execute($this->intent($this->alipayVoucher(), 0.0));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertStringContainsString('outcome_unknown=支付宝退款响应上下文不匹配', $this->isolatedLastError($db));
    }

    public function testAlipayFractionalFenRoundsHalfUpOnBothSides(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(['refund_fee' => '50.005']),
            function () { return true; }
        );
        $db->precondition['refund_amount'] = 50.005;

        $result = $service->execute($this->intent($this->alipayVoucher(), 50.005));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testAlipayFundChangeNonYStillSucceedsWhenFeePositive(): void
    {
        // 金额校验通过后 refundFee>0，资金凭据分支不得拦截成功应答。
        [, $service] = $this->alipayFixture(
            $this->alipayResponse(['fund_change' => 'N']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testAlipayBusinessRejectionClassifiesAndExposesResult(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => 'Refund amount not equal total',
            ]),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_failure_deferred', $result->outcome());
        self::assertTrue($result->deferred());
        $gateway = $result->gatewayResult();
        self::assertArrayHasKey('success', $gateway);
        self::assertSame(false, $gateway['success']);
        self::assertSame('business_rejected', $gateway['failure_type']);
        self::assertSame('40004', $gateway['provider_code']);
        self::assertSame('ACQ.REFUND_AMT_NOT_EQUAL_TOTAL', $gateway['provider_sub_code']);
        self::assertSame('Refund amount not equal total', $gateway['message']);
        self::assertSame('alipay', $gateway['provider']);
        self::assertSame('none', $gateway['completion']);
    }

    public function testAlipayMissingOutTradeNoIsPreflightRejectedWithCompleteShape(): void
    {
        [$db, $service] = $this->alipayFixture(
            $this->alipayResponse(),
            function () { return true; }
        );
        $db->precondition['out_trade_no'] = '';
        $voucher = $this->alipayVoucher();
        $voucher['out_trade_no'] = '';

        $result = $service->execute($this->intent($voucher));

        self::assertSame('gateway_preflight_deferred', $result->outcome());
        self::assertSame([], $service->alipayCalls, 'missing out_trade_no must never reach provider I/O');
        $gateway = $result->gatewayResult();
        self::assertArrayHasKey('success', $gateway);
        self::assertSame(false, $gateway['success']);
        self::assertSame('preflight_rejected', $gateway['failure_type']);
        self::assertSame('out_trade_no missing', $gateway['message']);
        self::assertSame('alipay', $gateway['provider']);
        self::assertSame('none', $gateway['completion']);
    }

    public function testAlipayTransportExceptionIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->alipayFixture(
            function () { throw new RuntimeException('network down'); },
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testAlipayBusinessRejectionUsesMsgWhenSubMsgAbsent(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'msg' => 'Refund amount not equal total',
            ]),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_failure_deferred', $result->outcome());
        self::assertSame('Refund amount not equal total', $result->gatewayResult()['message'] ?? null);
    }

    public function testAlipayEmptyStringValueDoesNotBreakExtraction(): void
    {
        // 空字符串值必须正确闭合引号状态，否则后续含 '}' 的字段会截断抽取
        [, $service] = $this->alipayFixture(
            $this->alipayResponse(['msg' => '', 'x_tail' => '}']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testAlipayEscapedQuoteInsideValueDoesNotBreakExtraction(): void
    {
        // \" 转义必须保持引号状态，否则引号配平漂移导致 '}' 被误计为结构括号
        [, $service] = $this->alipayFixture(
            $this->alipayResponse(['msg' => 'a"b', 'x_tail' => '}']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testAlipayBusinessRejectionTrimsFailureMessage(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => '  trimmed reason  ',
            ]),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('trimmed reason', $result->gatewayResult()['message'] ?? null);
    }

    public function testAlipayFailureMessageTruncatedAt200Chars(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => str_repeat('x', 250),
            ]),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame(str_repeat('x', 200), $result->gatewayResult()['message'] ?? null);
    }

    public function testAlipayFailureMessageTruncatesByCharactersNotBytes(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => str_repeat('退', 300),
            ]),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame(str_repeat('退', 200), $result->gatewayResult()['message'] ?? null);
    }

    public function testAlipayNonBusinessFailureIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->alipayFixture(
            $this->alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.OTHER_ERROR',
                'sub_msg' => 'other failure',
            ]),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testAlipayEmptyResponseIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->alipayFixture('', function () { return true; });

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testAlipayMalformedJsonResponseIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->alipayFixture('not-json', function () { return true; });

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testAlipayResponseWithoutRefundNodeIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->alipayFixture(
            '{"other":{"code":"10000"},"sign":"s"}',
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
    }

    public function testAlipayBraceInsideQuotedValueDoesNotBreakExtraction(): void
    {
        // 签名内容抽取必须正确处理字符串内的 '}' / '"' / 转义，
        // 不能提前截断导致合法应答被误判。
        [, $service] = $this->alipayFixture(
            $this->alipayResponse(['msg' => 'S}u"cc\\ess']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testAlipayFundChangeNormalizationUnobservableAfterContextPass(): void
    {
        // 上下文校验要求 refund_fee 与期望金额一致且 >0，因此走到资金凭据检查时
        // refundFee 恒 >0；fund_change 的 trim/strtoupper 细节不影响结果。
        [, $service] = $this->alipayFixture(
            $this->alipayResponse(['fund_change' => ' y ']),
            function () { return true; }
        );

        $result = $service->execute($this->intent($this->alipayVoucher()));

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    /** @return array{0:RefundExecutionContextDbStub,1:RefundExecutionTransportStub} */
    private function wechatFixture(array $wechatConfig = []): array
    {
        $db = new RefundExecutionContextDbStub();
        $db->precondition = $this->preconditionRow();
        wxc_test_database_instance_property()->setValue(null, $db);
        $service = new RefundExecutionTransportStub($db, null, '', $wechatConfig);
        return [$db, $service];
    }

    public function testWechatInvalidSignatureIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->wechatFixture();
        // 用错误 API key 签名：签名验不过必须 fail closed
        $service->transportResult = $this->validRefundResponse([], 'WRONG-KEY');

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testWechatEmptyApiKeyRejectsResponseEvenWithMatchingSignature(): void
    {
        [, $service] = $this->wechatFixture(['api_key' => '']);
        // 攻击者无法获得合法签名；即使响应以空 key 自签也必须 fail closed
        $service->transportResult = $this->validRefundResponse([], '');

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testWechatExpectedContextValuesAreTrimmedBeforeCompare(): void
    {
        [, $service] = $this->wechatFixture(['app_id' => ' ' . self::APP_ID . ' ']);
        $service->transportResult = $this->validRefundResponse();

        $result = $service->execute($this->intent());

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testWechatResultContextValuesAreTrimmedBeforeCompare(): void
    {
        [, $service] = $this->wechatFixture();
        $service->transportResult = $this->validRefundResponse(['mch_id' => ' ' . self::MCH_ID . ' ']);

        $result = $service->execute($this->intent());

        self::assertSame('gateway_success_synced', $result->outcome());
    }

    public function testWechatRefundFeeMismatchIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->wechatFixture();
        $service->transportResult = $this->validRefundResponse(['refund_fee' => '9999']);

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testWechatTotalFeeMismatchIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->wechatFixture();
        $service->transportResult = $this->validRefundResponse(['total_fee' => '9999']);

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testWechatBusinessRejectionExposesFailureShapeAndMessage(): void
    {
        [, $service] = $this->wechatFixture();
        $service->transportResult = $this->validRefundResponse([
            'result_code' => 'FAIL',
            'err_code' => 'REFUND_FEE_MISMATCH',
            'err_code_des' => 'fee mismatch description',
        ]);

        $result = $service->execute($this->intent());

        self::assertSame('gateway_failure_deferred', $result->outcome());
        $gateway = $result->gatewayResult();
        self::assertArrayHasKey('success', $gateway);
        self::assertSame(false, $gateway['success']);
        self::assertSame('business_rejected', $gateway['failure_type']);
        self::assertSame('REFUND_FEE_MISMATCH', $gateway['provider_code']);
        // 渠道层统一收敛失败消息为「微信退款失败」，provider 明细不外泄
        self::assertSame('微信退款失败', $gateway['message']);
    }

    public function testWechatNonBusinessErrCodeIsIsolatedAsUnknown(): void
    {
        [, $service] = $this->wechatFixture();
        $service->transportResult = $this->validRefundResponse([
            'result_code' => 'FAIL',
            'err_code' => 'SYSTEMERROR',
            'err_code_des' => 'system busy',
        ]);

        $result = $service->execute($this->intent());

        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }
}

final class RefundExecutionContextDbStub extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    public $precondition = null;

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];
        if (strpos($sql, 'wx_refund_requests') !== false && strpos($sql, 'wx_voucher') !== false) {
            return $this->precondition;
        }
        return null;
    }
}

final class RefundExecutionTransportStub extends RefundExecutionService
{
    /** @var mixed */
    public $transportResult = '';
    /** @var array<int, array<int,mixed>> */
    public $wechatCalls = [];
    /** @var string|callable|null */
    public $alipayResponse = '';
    /** @var callable|null */
    public $alipayVerifier = null;
    /** @var array<int, array{url:string,data:string}> */
    public $alipayCalls = [];
    /** @var array<string,mixed>|null */
    public $lastGatewayResult = null;
    /** @var array{api_key:string,app_id:string,merchant_id:string} */
    public $wechatProviderConfig = [
        'api_key' => 'CTX-TEST-API-KEY',
        'app_id' => 'wxAPPCTX',
        'merchant_id' => 'mchCTX001',
    ];

    /**
     * @param string|callable|null $alipayResponse
     * @param array{api_key?:string,app_id?:string,merchant_id?:string}|null $wechatConfig
     */
    public function __construct(
        RecordingFakeDatabase $db,
        ?callable $alipayVerifier = null,
        $alipayResponse = '',
        ?array $wechatConfig = null
    ) {
        // 父类构造期即构建网关，依赖必须先于 parent::__construct 就位
        $this->alipayVerifier = $alipayVerifier;
        $this->alipayResponse = $alipayResponse;
        if ($wechatConfig !== null) {
            $this->wechatProviderConfig = array_merge($this->wechatProviderConfig, $wechatConfig);
        }
        parent::__construct($db);
    }

    protected function dispatchGateway(RefundIntent $intent): array
    {
        $this->lastGatewayResult = parent::dispatchGateway($intent);
        return $this->lastGatewayResult;
    }

    protected function createProviderTransport(string $provider): ?callable
    {
        if ($provider === 'alipay') {
            return function (string $url, string $data) {
                $this->alipayCalls[] = ['url' => $url, 'data' => $data];
                return is_callable($this->alipayResponse)
                    ? ($this->alipayResponse)($url, $data)
                    : $this->alipayResponse;
            };
        }
        return function (...$args) {
            $this->wechatCalls[] = $args;
            return $this->transportResult;
        };
    }

    protected function createProviderConfiguration(string $provider): ?array
    {
        if ($provider === 'alipay') {
            $configuration = ['app_id' => 'controlled_app'];
            if ($this->alipayVerifier !== null) {
                $configuration['response_signature_verifier'] = $this->alipayVerifier;
            }
            return $configuration;
        }
        return $this->wechatProviderConfig;
    }
}

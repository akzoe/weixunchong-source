<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once APP_ROOT . '/tests/unit/support/ControlledRefundExecutionService.php';

final class RefundGatewayAdapterTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::reload();
        parent::tearDown();
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function alipayReasonCases(): iterable
    {
        yield RefundIntent::REVIEW_APPROVE => [RefundIntent::REVIEW_APPROVE, '用户申请退款'];
        yield RefundIntent::DIRECT_REFUND => [RefundIntent::DIRECT_REFUND, 'Admin manual refund'];
        yield RefundIntent::BATCH_REFUND => [RefundIntent::BATCH_REFUND, '30天未使用自动退款'];
        yield RefundIntent::CRON_RETRY => [RefundIntent::CRON_RETRY, '退款补偿重试'];
    }

    /** @dataProvider alipayReasonCases */
    public function testAlipayRootPassesIdentityAmountAndIntentReason(string $intentName, string $reason): void
    {
        $observed = [];
        [$result] = $this->execute('alipay', $intentName, static function (string $url, string $body) use (&$observed): string {
            parse_str($body, $params);
            $observed = ['url' => $url, 'params' => $params, 'biz' => json_decode((string) ($params['biz_content'] ?? ''), true)];
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '12.34', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        }, [
            'app_id' => 'app_123',
            'response_signature_verifier' => static function (): bool { return true; },
        ]);

        self::assertSame('https://openapi.alipay.com/gateway.do', $observed['url']);
        self::assertSame([
            'out_trade_no' => 'OUT-1', 'out_request_no' => 'RF-1',
            'refund_amount' => '12.34', 'refund_reason' => $reason,
        ], $observed['biz']);
        self::assertSame('app_123', $observed['params']['app_id'] ?? null, '公共参数必须携带 app_id');
        self::assertSame('alipay.trade.refund', $observed['params']['method'] ?? null);
        self::assertSame('JSON', $observed['params']['format'] ?? null);
        self::assertSame('utf-8', $observed['params']['charset'] ?? null);
        self::assertSame('RSA2', $observed['params']['sign_type'] ?? null);
        self::assertSame('1.0', $observed['params']['version'] ?? null);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', (string) ($observed['params']['timestamp'] ?? ''), '公共参数必须携带 timestamp');
        self::assertNotEmpty($observed['params']['sign'] ?? null, '请求必须携带签名');
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertSame('退款成功', $result->gatewayResult()['message'] ?? null);
        self::assertSame('ALI_REF_1', $result->gatewayResult()['refund_id'] ?? null);
    }

    /** @param array<string,mixed> $configuration */
    private function alipayGateway(callable $transport, array $configuration = []): AlipayRefundGateway
    {
        return new AlipayRefundGateway($transport, $configuration + [
            'app_id' => 'app_123',
            'response_signature_verifier' => static function (): bool { return true; },
        ]);
    }

    private function alipayIntent(float $amount = 12.34): RefundIntent
    {
        return new RefundIntent(RefundIntent::DIRECT_REFUND, 1, [
            'id' => 9, 'status' => 'pending', 'price' => $amount,
            'payment_channel' => 'alipay', 'out_trade_no' => 'OUT-1',
        ], 'RF-1', $amount);
    }

    public function testAlipayGatewayRejectsSignedSuccessWithWrongOutTradeNo(): void
    {
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'ORDER-OTHER',
                'out_request_no' => 'RF-1', 'refund_fee' => '12.34', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());

        self::assertFalse($result['success']);
        self::assertSame('支付宝退款响应上下文不匹配', $result['message'], 'out_trade_no 上下文不匹配必须隔离');
    }

    public function testAlipayGatewayRejectsSignedSuccessWithMismatchedRefundFee(): void
    {
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '11.11', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());

        self::assertFalse($result['success']);
        self::assertSame('支付宝退款响应上下文不匹配', $result['message'], 'refund_fee 不一致必须 fail closed');
    }

    public function testAlipayGatewayRoundsExpectedAndActualFen(): void
    {
        // 0.29 * 100 = 28.999999999999996：expected/actual 都必须 round 而非 floor
        $ok = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '0.29', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent(0.29));
        self::assertTrue($ok['success'], 'expected fen 必须 round(0.29*100)=29');

        $mismatched = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '0.295', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent(0.29));
        self::assertFalse($mismatched['success'], 'actual fen 必须 round(0.295*100)=30，与期望 29 不一致');
        self::assertSame('支付宝退款响应上下文不匹配', $mismatched['message']);
    }

    public function testAlipayGatewayAcceptsNonPositiveFundChangeWithPositiveRefundFee(): void
    {
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '12.34', 'fund_change' => 'N',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());

        self::assertTrue($result['success'], 'refund_fee 为正即视为资金凭据');
    }

    public function testAlipayGatewayKeepsNonAcqSubCodeAsUnknownFailure(): void
    {
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '40004',
                'sub_code' => 'ACQ.OTHER_REASON',
                'sub_msg' => '其它渠道拒绝原因',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());

        self::assertFalse($result['success']);
        self::assertSame('unknown', $result['failure_type'], '非 ACQ.REFUND_AMT_NOT_EQUAL_TOTAL 不得误判为业务拒绝');
    }

    public function testAlipayGatewayReportsMissingSignatureDistinctly(): void
    {
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '12.34', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ]]);
        })->refund($this->alipayIntent());

        self::assertFalse($result['success']);
        self::assertSame('支付宝退款响应签名缺失', $result['message'], '缺签名与验签失败必须区分');
    }

    public function testAlipayGatewayPassesProviderMessageThrough(): void
    {
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '40000',
                'msg' => '参数错误',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());

        self::assertFalse($result['success']);
        self::assertSame('参数错误', $result['message'], 'provider 消息必须原样透传');
    }

    public function testAlipayGatewayRejectsUnsignedResponseWhenVerifierMissing(): void
    {
        $gateway = new AlipayRefundGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '12.34', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'present']);
        }, ['app_id' => 'app_123']);

        $result = $gateway->refund($this->alipayIntent());
        self::assertFalse($result['success'], '缺 verifier 时必须按验签失败处理');
        self::assertSame('支付宝退款响应签名验证失败', $result['message']);
    }

    public function testAlipayGatewayClassifiesTimeoutCaseInsensitiveAndKeepsBusinessType(): void
    {
        $timeout = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '50000', 'msg' => 'NETWORK TIMEOUT after 30000ms',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());
        self::assertSame('timeout', $timeout['failure_type'], '超时关键词必须大小写不敏感');

        $business = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => 'refund timed out',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());
        self::assertSame('business_rejected', $business['failure_type'], '已有明确失败分类不得被超时关键词覆盖');
    }

    public function testAlipayGatewayRejectsZeroExpectedFenAsContextMismatch(): void
    {
        // expectedFen<=0 的"成功"响应必须 fail closed，不能因 actual 也为 0 放行
        $result = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '0.00', 'fund_change' => 'Y',
                'trade_no' => 'ALI_REF_1',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent(0.0));

        self::assertFalse($result['success'], '零金额退款成功响应不得放行');
        self::assertSame('支付宝退款响应上下文不匹配', $result['message']);
    }

    public function testAlipayGatewayTrimsAndTruncatesFailureMessageExactly(): void
    {
        $padded = $this->alipayGateway(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '50000', 'msg' => ' 余额不足 ',
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());
        self::assertSame('余额不足', $padded['message'], '失败消息必须 trim');

        $long = str_repeat('很', 250);
        $truncated = $this->alipayGateway(static function () use ($long): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '50000', 'msg' => $long,
            ], 'sign' => 'valid']);
        })->refund($this->alipayIntent());
        self::assertSame(str_repeat('很', 200), $truncated['message'], '失败消息必须按字符截断到 200');
    }

    public function testWechatGatewayRoundsSubYuanAmountsToFen(): void
    {
        $observed = null;
        $gateway = new WechatRefundGateway(static function (
            string $transactionId,
            string $refundNo,
            int $totalFen,
            int $refundFen
        ) use (&$observed): array {
            $observed = [$transactionId, $refundNo, $totalFen, $refundFen];
            return ['success' => true, 'refund_id' => 'WXR-1'];
        });
        $intent = new RefundIntent(RefundIntent::DIRECT_REFUND, 1, [
            'id' => 9, 'price' => 0.29, 'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-1', 'out_trade_no' => 'OT-1',
        ], 'RF-1', 0.29);

        $gateway->refund($intent);

        self::assertSame(['TX-1', 'RF-1', 29, 29], $observed, '0.29 元必须 round 到 29 分而非 floor');
    }

    public function testWechatGatewayPreflightRejectsZeroRefundAndMissingPrice(): void
    {
        $calls = 0;
        $gateway = new WechatRefundGateway(static function () use (&$calls): array {
            $calls++;
            return ['success' => true];
        });

        $zero = $gateway->refund(new RefundIntent(RefundIntent::DIRECT_REFUND, 1, [
            'id' => 9, 'price' => 12.34, 'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-1', 'out_trade_no' => 'OT-1',
        ], 'RF-1', 0.0));
        self::assertSame('preflight_rejected', $zero['failure_type']);
        self::assertSame('amount fen invalid', $zero['message']);

        $noPrice = $gateway->refund(new RefundIntent(RefundIntent::DIRECT_REFUND, 1, [
            'id' => 9, 'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-1', 'out_trade_no' => 'OT-1',
        ], 'RF-1', 1.0));
        self::assertSame('preflight_rejected', $noPrice['failure_type']);

        $reviewZeroPrice = $gateway->refund(new RefundIntent(RefundIntent::REVIEW_APPROVE, 1, [
            'id' => 9, 'price' => 0, 'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-1', 'out_trade_no' => 'OT-1',
        ], 'RF-1', 1.0));
        self::assertSame('原订单金额缺失，无法发起退款', $reviewZeroPrice['message'],
            '订单金额为零必须先命中金额缺失预检而非超额分支');
        self::assertSame(0, $calls, '金额预检失败不得触达渠道');
    }

    public function testWechatGatewayPassesMessageAndClassifiesTimeout(): void
    {
        $success = (new WechatRefundGateway(static function (): array {
            return ['success' => true, 'message' => '渠道已受理', 'refund_id' => 'WXR-1'];
        }))->refund($this->wechatIntent());
        self::assertSame('渠道已受理', $success['message'], 'provider 成功消息必须透传');
        self::assertSame('submitted', $success['completion']);

        $timeout = (new WechatRefundGateway(static function (): array {
            return ['success' => false, 'message' => 'network TIMEOUT out', 'failure_type' => 'unknown'];
        }))->refund($this->wechatIntent());
        self::assertSame('timeout', $timeout['failure_type'], '超时关键词必须大小写不敏感');

        $business = (new WechatRefundGateway(static function (): array {
            return ['success' => false, 'message' => '请求超时', 'failure_type' => 'business_rejected'];
        }))->refund($this->wechatIntent());
        self::assertSame('business_rejected', $business['failure_type'], '已有明确失败分类不得被超时关键词覆盖');
    }

    private function wechatIntent(): RefundIntent
    {
        return new RefundIntent(RefundIntent::DIRECT_REFUND, 1, [
            'id' => 9, 'price' => 12.34, 'payment_channel' => 'wechat',
            'wx_transaction_id' => 'TX-1', 'out_trade_no' => 'OT-1',
        ], 'RF-1', 12.34);
    }

    public function testAlipayRootNormalizesTimeoutAndSensitiveFailures(): void
    {
        foreach ([
            ['network timeout after 30000ms', null, 'timeout'],
            ['secret=must-not-leak', 'business_rejected', 'business_rejected'],
            ['Authorization: Bearer must-not-leak', 'business_rejected', 'business_rejected'],
        ] as [$message, $failureType, $expectedType]) {
            [$result, $db] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function () use ($message, $failureType): string {
                $response = ['code' => '50000', 'msg' => $message];
                if ($failureType === 'business_rejected') {
                    $response = [
                        'code' => '40004',
                        'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                        'sub_msg' => $message,
                    ];
                }
                return (string) json_encode([
                    'alipay_trade_refund_response' => $response,
                    'sign' => $failureType === 'business_rejected' ? 'valid' : 'invalid',
                ]);
            }, [
                'response_signature_verifier' => static function (string $signedBytes, string $sign): bool {
                    return $signedBytes !== '' && $sign === 'valid';
                },
            ]);

            if ($expectedType === 'timeout') {
                self::assertSame('dispatch_outcome_unknown', $result->outcome());
                self::assertStringContainsString(
                    RefundExecutionService::DISPATCH_PENDING_MARKER,
                    (string) ($db->updates[1]['data']['last_error'] ?? '')
                );
            } else {
                self::assertSame('gateway_failure_deferred', $result->outcome());
                self::assertSame($expectedType, $result->gatewayResult()['failure_type'] ?? null);
            }
            if (strpos($message, 'secret') !== false || strpos($message, 'Authorization') !== false) {
                self::assertSame('支付宝退款失败', $result->message());
                self::assertStringNotContainsString('must-not-leak', $result->message());
            }
        }
    }

    public function testAlipayRootKeepsExplicitBusinessRejectionOverTimeoutKeywords(): void
    {
        // 显式 business_rejected 不得被 message 中的 timeout 关键词改写为 timeout，
        // 否则渠道拒绝会错误折叠为 outcome_unknown 而非可延迟的业务拒绝。
        [$explicit, $db] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function (): string {
            return (string) json_encode([
                'alipay_trade_refund_response' => [
                    'code' => '40004',
                    'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                    'sub_msg' => 'request timed out upstream',
                ],
                'sign' => 'valid',
            ], JSON_UNESCAPED_UNICODE);
        }, [
            'response_signature_verifier' => static function (): bool { return true; },
        ]);
        self::assertSame('gateway_failure_deferred', $explicit->outcome());
        self::assertSame('business_rejected', $explicit->gatewayResult()['failure_type'] ?? null);
    }

    public function testAlipayRootSanitizesFailureMessageBoundaries(): void
    {
        // 空白消息、空消息、超长消息与多字节消息都必须归一化到安全边界。
        foreach ([
            ['   ', '支付宝退款失败'],
            ['', '支付宝退款失败'],
            [str_repeat('ab', 125), str_repeat('ab', 100)],
            ['退款失败原因说明' . str_repeat('x', 300), mb_substr('退款失败原因说明' . str_repeat('x', 300), 0, 200)],
        ] as [$subMsg, $expectedMessage]) {
            [$result] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function () use ($subMsg): string {
                return (string) json_encode([
                    'alipay_trade_refund_response' => [
                        'code' => '40004',
                        'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                        'sub_msg' => $subMsg,
                    ],
                    'sign' => 'valid',
                ], JSON_UNESCAPED_UNICODE);
            }, [
                'response_signature_verifier' => static function (): bool { return true; },
            ]);
            self::assertSame($expectedMessage, $result->message());
        }
    }

    public function testAlipayRootPreflightFailureAlwaysCarriesSuccessFlag(): void
    {
        [$missing] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function (): string {
            return '';
        }, [], '', 12.34);
        self::assertSame(false, $missing->gatewayResult()['success'] ?? null);
        self::assertSame('preflight_rejected', $missing->gatewayResult()['failure_type'] ?? null);
    }

    public function testAlipayRootFailsClosedWhenNoVerifierConfigured(): void
    {
        // 未注入 response_signature_verifier 时必须 fail closed；
        // verifySign 缺失回退为 true 会让伪造的退款成功响应直接入账。
        [$result] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '10000', 'app_id' => 'app_123', 'out_trade_no' => 'OUT-1',
                'out_request_no' => 'RF-1', 'refund_fee' => '12.34', 'fund_change' => 'Y',
                'trade_no' => 'ALI_FORGED',
            ], 'sign' => 'forged']);
        }, [
            'app_id' => 'app_123',
        ]);
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
    }

    public function testAlipayRootFailsClosedBeforeTransportAndHidesException(): void
    {
        $calls = 0;
        [$missing] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            throw new RuntimeException('credential=must-not-leak');
        }, [], '', 12.34);
        self::assertSame(0, $calls);
        self::assertSame('gateway_preflight_deferred', $missing->outcome());
        self::assertSame('out_trade_no missing', $missing->message());

        [$exception] = $this->execute('alipay', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            throw new RuntimeException('credential=must-not-leak');
        });
        self::assertSame(1, $calls);
        self::assertSame('dispatch_outcome_unknown', $exception->outcome());
        self::assertStringNotContainsString('credential', $exception->message());
    }

    public function testWechatRootConvertsAmountsAndUsesFixedNotifyUrl(): void
    {
        EnvConfig::setForTesting([
            'SITE_URL' => 'https://merchant.example/',
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $observed = null;
        [$result] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function (
            string $transactionId,
            string $refundNo,
            int $totalFen,
            int $refundFen,
            string $notifyUrl
        ) use (&$observed): string {
            $observed = [$transactionId, $refundNo, $totalFen, $refundFen, $notifyUrl];
            return self::wechatSuccessXml($transactionId, $refundNo, $totalFen, $refundFen);
        }, $this->wechatConfiguration(), 'OUT-1', 12.34, 12.35);

        self::assertSame(['WX-1', 'RF-1', 1235, 1234, 'https://merchant.example/app/notify/wechat/refund'], $observed);
        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertSame('退款成功', $result->gatewayResult()['message'] ?? null);
        self::assertSame('submitted', $result->gatewayResult()['completion'] ?? null);
        self::assertSame('WX_REF_1', $result->gatewayResult()['refund_id'] ?? null);
    }

    public function testWechatRootRoundsFenAmounts(): void
    {
        EnvConfig::setForTesting([
            'SITE_URL' => 'https://merchant.example/',
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $observed = null;
        $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function (
            string $transactionId,
            string $refundNo,
            int $totalFen,
            int $refundFen
        ) use (&$observed): string {
            $observed = [$totalFen, $refundFen];
            return self::wechatSuccessXml($transactionId, $refundNo, $totalFen, $refundFen);
        }, $this->wechatConfiguration(), 'OUT-1', 12.345, 12.345);

        self::assertSame([1235, 1235], $observed, '分位换算必须按 round() 而非 floor()');
    }

    public function testWechatRootRejectsZeroAmountsBeforeTransport(): void
    {
        $calls = 0;
        [$zeroPrice] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            return '';
        }, $this->wechatConfiguration(), 'OUT-1', 0.0, 0.0);
        self::assertSame(0, $calls);
        self::assertSame('amount fen invalid', $zeroPrice->message());

        [$zeroRefund] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            return '';
        }, $this->wechatConfiguration(), 'OUT-1', 0.0, 10.00);
        self::assertSame(0, $calls);
        self::assertSame('amount fen invalid', $zeroRefund->message());
    }

    public function testWechatRootKeepsExplicitBusinessRejectionOverTimeoutKeywords(): void
    {
        $key = $this->wechatConfiguration()['api_key'];
        [$explicit] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function () use ($key): string {
            return self::wechatSignedXml([
                'return_code' => 'SUCCESS', 'result_code' => 'FAIL',
                'err_code' => 'REFUND_FEE_MISMATCH', 'err_code_des' => 'request timed out upstream',
            ], $key);
        }, $this->wechatConfiguration());
        self::assertSame('gateway_failure_deferred', $explicit->outcome());
        self::assertSame('business_rejected', $explicit->gatewayResult()['failure_type'] ?? null);
    }

    public function testWechatRootPreflightFailureAlwaysCarriesSuccessFlag(): void
    {
        [$missing] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function (): string {
            return '';
        }, $this->wechatConfiguration(), 'OUT-1', 10.00, 10.00, '');
        self::assertSame(false, $missing->gatewayResult()['success'] ?? null);
        self::assertSame('preflight_rejected', $missing->gatewayResult()['failure_type'] ?? null);
    }

    public function testWechatRootValidatesBeforeTransportAndHidesException(): void
    {
        $calls = 0;
        [$invalid] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            throw new RuntimeException('certificate=must-not-leak');
        }, $this->wechatConfiguration(), 'OUT-1', 10.01, 10.00);
        self::assertSame(0, $calls);
        self::assertSame('amount fen invalid', $invalid->message());

        [$missing] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            throw new RuntimeException('certificate=must-not-leak');
        }, $this->wechatConfiguration(), 'OUT-1', 10.00, 10.00, '');
        self::assertSame(0, $calls);
        self::assertSame('wx_transaction_id missing', $missing->message());

        [$exception] = $this->execute('wechat', RefundIntent::DIRECT_REFUND, static function () use (&$calls): string {
            $calls++;
            throw new RuntimeException('certificate=must-not-leak');
        }, $this->wechatConfiguration(), 'OUT-1', 10.00, 10.00);
        self::assertSame(1, $calls);
        self::assertSame('dispatch_outcome_unknown', $exception->outcome());
        self::assertStringNotContainsString('certificate', $exception->message());
    }

    /**
     * @param callable $transport
     * @param array<string,mixed> $configuration
     * @return array{0:RefundExecutionResult,1:RecordingFakeDatabase}
     */
    private function execute(
        string $provider,
        string $intentName,
        callable $transport,
        array $configuration = [],
        string $outTradeNo = 'OUT-1',
        float $amount = 12.34,
        float $price = 12.34,
        string $transactionId = 'WX-1'
    ): array {
        if (EnvConfig::get('SITE_URL') !== 'https://merchant.example/') {
            EnvConfig::setForTesting([
                'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
                'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            ]);
        }
        $db = new RecordingFakeDatabase($this->snapshot($provider, $outTradeNo, $amount, $price, $transactionId));
        $service = new ControlledRefundExecutionService($db, $provider, $transport, $configuration);
        $intent = new RefundIntent($intentName, 1, [
            'id' => 9, 'status' => 'pending', 'price' => $price,
            'payment_channel' => $provider, 'wx_transaction_id' => $transactionId,
            'out_trade_no' => $outTradeNo, 'wx_refund_id' => 'RF-1',
        ], 'RF-1', $amount, ['voucher_id' => 9, 'voucher_status' => 'pending']);
        return [$service->execute($intent), $db];
    }

    /** @return array<string,mixed> */
    private function snapshot(
        string $provider,
        string $outTradeNo,
        float $amount,
        float $price,
        string $transactionId
    ): array {
        return [
            'id' => 1, 'voucher_id' => 9, 'voucher_row_id' => 9, 'status' => 'approved',
            'refund_no' => 'RF-1', 'refund_amount' => $amount, 'price' => $price,
            'voucher_status' => 'pending', 'payment_channel' => $provider,
            'wx_transaction_id' => $transactionId, 'out_trade_no' => $outTradeNo,
            'wx_refund_id' => 'RF-1', 'dispatch_token' => null, 'last_error' => null,
        ];
    }

    /** @return array<string,string> */
    private function wechatConfiguration(): array
    {
        return [
            'api_key' => 'wechat_api_key_12345678901234567890',
            'app_id' => 'wx_app_123',
            'merchant_id' => 'mch_123',
        ];
    }

    private static function wechatSuccessXml(string $transactionId, string $refundNo, int $totalFen, int $refundFen): string
    {
        $payload = [
            'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
            'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
            'transaction_id' => $transactionId, 'out_refund_no' => $refundNo,
            'refund_id' => 'WX_REF_1', 'refund_fee' => (string) $refundFen,
            'total_fee' => (string) $totalFen,
        ];
        $payload['sign'] = self::wechatSign($payload, 'wechat_api_key_12345678901234567890');
        $xml = '<xml>';
        foreach ($payload as $name => $value) {
            $xml .= '<' . $name . '><![CDATA[' . $value . ']]></' . $name . '>';
        }
        return $xml . '</xml>';
    }

    /** @param array<string,string> $payload */
    private static function wechatSignedXml(array $payload, string $key): string
    {
        $payload['sign'] = self::wechatSign($payload, $key);
        $xml = '<xml>';
        foreach ($payload as $name => $value) {
            $xml .= '<' . $name . '><![CDATA[' . $value . ']]></' . $name . '>';
        }
        return $xml . '</xml>';
    }

    /** @param array<string,string> $payload */
    private static function wechatSign(array $payload, string $key): string
    {
        unset($payload['sign']);
        ksort($payload);
        $parts = [];
        foreach ($payload as $name => $value) {
            if ($value !== '') {
                $parts[] = $name . '=' . $value;
            }
        }
        return strtoupper(md5(implode('&', $parts) . '&key=' . $key));
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once APP_ROOT . '/tests/unit/support/ControlledRefundExecutionService.php';

final class RefundGatewayResponseVerificationTest extends TestCase
{
    public function testAlipayRootRejectsSuccessfulResponseWithInvalidSignature(): void
    {
        $this->assertAlipayUnknown(static function (): string {
            return self::alipayResponse([
                'code' => '10000', 'msg' => 'Success', 'app_id' => 'app_123',
                'out_trade_no' => 'ORDER-1', 'out_request_no' => 'RF-1',
                'refund_fee' => '138.00', 'fund_change' => 'Y', 'trade_no' => 'ALI-1',
            ], 'tampered');
        }, static function (): bool { return false; });
    }

    public function testAlipayRootRejectsSignedSuccessWithAmountAndIdentityMismatch(): void
    {
        $this->assertAlipayUnknown(static function (): string {
            return self::alipayResponse([
                'code' => '10000', 'msg' => 'Success', 'app_id' => 'app_123',
                'out_trade_no' => 'ORDER-WRONG', 'out_request_no' => 'RF-1',
                'refund_fee' => '137.99', 'fund_change' => 'Y', 'trade_no' => 'ALI-1',
            ], 'valid');
        }, static function (): bool { return true; });
    }

    public function testAlipayRootClassifiesSignedBusinessRejectionAndReleasesOwnership(): void
    {
        [$result, $db] = $this->execute('alipay', static function (): string {
            return self::alipayResponse([
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => '退款请求被拒绝',
            ], 'valid');
        }, [
            'response_signature_verifier' => static function (string $content, string $sign): bool {
                return $sign === 'valid' && strpos($content, 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL') !== false;
            },
        ]);

        self::assertSame('gateway_failure_deferred', $result->outcome());
        self::assertFalse($result->terminal());
        self::assertSame('40004', $result->gatewayResult()['provider_code'] ?? null);
        self::assertSame('ACQ.REFUND_AMT_NOT_EQUAL_TOTAL', $result->gatewayResult()['provider_sub_code'] ?? null);
        self::assertNull($db->updates[1]['data']['dispatch_token'] ?? null);
    }

    public function testAlipayRootVerifiesOriginalEscapedResponseBytes(): void
    {
        $verified = '';
        $raw = '{"alipay_trade_refund_response":{"code":"40004","sub_code":"ACQ.REFUND_AMT_NOT_EQUAL_TOTAL","sub_msg":"\\u9000\\u6b3e\\/\\u62d2\\u7edd"},"sign":"valid"}';
        [$result] = $this->execute('alipay', static function () use ($raw): string {
            return $raw;
        }, [
            'response_signature_verifier' => static function (string $content) use (&$verified): bool {
                $verified = $content;
                return strpos($content, '\\u9000') !== false && strpos($content, '\\/') !== false;
            },
        ]);

        self::assertSame('gateway_failure_deferred', $result->outcome());
        self::assertStringContainsString('\\u9000', $verified);
        self::assertStringContainsString('\\/', $verified);
    }

    public function testAlipayRootLeavesUnsignedBusinessRejectionQuarantined(): void
    {
        $this->assertAlipayUnknown(static function (): string {
            return (string) json_encode(['alipay_trade_refund_response' => [
                'code' => '40004',
                'sub_code' => 'ACQ.REFUND_AMT_NOT_EQUAL_TOTAL',
                'sub_msg' => '退款请求被拒绝',
            ]], JSON_UNESCAPED_UNICODE);
        }, static function (): bool { return true; });
    }

    public function testWechatRootRejectsMissingSignatureAndRetainsOwnership(): void
    {
        [$result, $db] = $this->execute('wechat', static function (): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS',
                'result_code' => 'SUCCESS',
                'transaction_id' => 'WX-TX-1',
                'out_refund_no' => 'RF-1',
                'refund_fee' => '13800',
                'total_fee' => '13800',
            ]);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootClassifiesSignedBusinessRejectionAndReleasesOwnership(): void
    {
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'FAIL',
                'err_code' => 'REFUND_FEE_MISMATCH', 'err_code_des' => '退款金额不匹配',
            ], $key);
        }, $this->wechatConfiguration());

        self::assertSame('gateway_failure_deferred', $result->outcome());
        self::assertFalse($result->terminal());
        self::assertSame(false, $result->gatewayResult()['success'] ?? null);
        self::assertSame('REFUND_FEE_MISMATCH', $result->gatewayResult()['provider_code'] ?? null);
        self::assertNull($db->updates[1]['data']['dispatch_token'] ?? null);
    }

    public function testWechatRootLeavesUnknownSignedFailureQuarantined(): void
    {
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'FAIL',
                'err_code' => 'NEW_PROVIDER_ERROR',
            ], $key);
        }, $this->wechatConfiguration());

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootRejectsSignedSuccessWithAmountAndIdentityMismatch(): void
    {
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-WRONG',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13799', 'total_fee' => '13800',
            ], $key);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootRejectsUnsignedSuccessWithCompleteContext(): void
    {
        // 上下文字段齐全但缺 sign 的响应必须拒绝；
        // signatureMatches 短路为 true 会让伪造响应绕过签名门禁。
        [$result, $db] = $this->execute('wechat', static function (): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ]);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootRejectsSignedSuccessWithOnlyRefundFeeMismatch(): void
    {
        // 仅 refund_fee 不匹配时也必须拒绝：上下文全部正确，金额字段逐项比对不能少。
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13799', 'total_fee' => '13800',
            ], $key);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootRejectsSignedSuccessWithWrongAppid(): void
    {
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_evil_app', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ], $key);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootTrimsConfiguredAndResponseContextFields(): void
    {
        // expected/result 两侧关键字段都应 trim 后比对；否则带空白值的合法响应被误判为上下文不匹配。
        $key = $this->wechatConfiguration()['api_key'];
        [$result] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => ' WX-TX-1 ', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ], $key);
        }, array_merge($this->wechatConfiguration(), ['app_id' => ' wx_app_123 ']), 138.00, 138.00);

        self::assertSame('gateway_success_synced', $result->outcome());
        self::assertSame('WX-REFUND-1', $result->gatewayResult()['refund_id'] ?? null);
    }

    public function testWechatRootRejectsSignedSuccessWithWrongMerchantId(): void
    {
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_evil',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ], $key);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootRejectsWrongButPresentSignature(): void
    {
        // 签名存在但与商户密钥不符：必须按验签失败隔离，而不是按缺签名/直接放行
        [$result, $db] = $this->execute('wechat', static function (): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ], 'attacker_key_1234567890123456789012');
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);

        // 缺签名但上下文完整：验签必须 fail closed，不得放行成功
        [$unsigned, $unsignedDb] = $this->execute('wechat', static function (): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ]);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($unsigned, $unsignedDb);
    }

    public function testWechatRootRejectsSignedSuccessWithWrongRefundFeeOnly(): void
    {
        // 仅 refund_fee 不一致（total_fee 正确）：必须按上下文不匹配隔离
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => 'WX-TX-1', 'out_refund_no' => 'RF-1',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13799', 'total_fee' => '13800',
            ], $key);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        $this->assertUnknownOwnership($result, $db);
    }

    public function testWechatRootTrimsCdataValuesBeforeContextMatch(): void
    {
        // CDATA 空白填充必须 trim 后参与身份字段上下文校验
        $key = $this->wechatConfiguration()['api_key'];
        [$result, $db] = $this->execute('wechat', static function () use ($key): string {
            return self::wechatXml([
                'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS',
                'appid' => 'wx_app_123', 'mch_id' => 'mch_123',
                'transaction_id' => ' WX-TX-1 ', 'out_refund_no' => ' RF-1 ',
                'refund_id' => 'WX-REFUND-1', 'refund_fee' => '13800', 'total_fee' => '13800',
            ], $key);
        }, $this->wechatConfiguration(), 138.00, 138.00);

        self::assertSame('gateway_success_synced', $result->outcome(), 'CDATA 空白必须 trim 后再比对');
    }

    public function testMissingRequestIdIsTerminalAndNotDeferred(): void
    {
        // 资金不变量拒绝必须终态且不可延迟重试
        $intent = new RefundIntent(RefundIntent::DIRECT_REFUND, 0, [
            'id' => 9, 'status' => 'pending', 'price' => 12.34,
            'payment_channel' => 'wechat', 'wx_transaction_id' => 'WX-TX-1',
            'out_trade_no' => 'ORDER-1', 'wx_refund_id' => 'RF-1',
        ], 'RF-1', 12.34, ['voucher_id' => 9, 'voucher_status' => 'pending']);

        $service = new ControlledRefundExecutionService(
            new RecordingFakeDatabase(null),
            'wechat',
            static function (): string { return ''; }
        );
        $result = $service->execute($intent);

        self::assertFalse($result->success());
        self::assertSame('invariant_no_request', $result->outcome());
        self::assertFalse($result->deferred());
        self::assertTrue($result->terminal());
    }

    /** @param callable $transport @param callable $verifier */
    private function assertAlipayUnknown(callable $transport, callable $verifier): void
    {
        [$result, $db] = $this->execute('alipay', $transport, [
            'app_id' => 'app_123',
            'response_signature_verifier' => $verifier,
        ], 138.00, 138.00);
        $this->assertUnknownOwnership($result, $db);
    }

    private function assertUnknownOwnership(RefundExecutionResult $result, RecordingFakeDatabase $db): void
    {
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->success());
        self::assertTrue($result->terminal());
        self::assertNotEmpty($db->updates[0]['data']['dispatch_token'] ?? null);
        self::assertStringContainsString(
            RefundExecutionService::DISPATCH_PENDING_MARKER,
            (string) ($db->updates[1]['data']['last_error'] ?? '')
        );
    }

    /**
     * @param callable $transport
     * @param array<string,mixed> $configuration
     * @return array{0:RefundExecutionResult,1:RecordingFakeDatabase}
     */
    private function execute(
        string $provider,
        callable $transport,
        array $configuration = [],
        float $amount = 12.34,
        float $price = 12.34
    ): array {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $db = new RecordingFakeDatabase($this->snapshot($provider, $amount, $price));
        $service = new ControlledRefundExecutionService($db, $provider, $transport, $configuration);
        return [$service->execute($this->intent($provider, $amount, $price)), $db];
    }

    private static function alipayResponse(array $response, string $sign): string
    {
        return (string) json_encode([
            'alipay_trade_refund_response' => $response,
            'sign' => $sign,
        ], JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string,string> $payload */
    private static function wechatXml(array $payload, string $key = ''): string
    {
        if ($key !== '') {
            $payload['sign'] = self::wechatSign($payload, $key);
        }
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

    /** @return array<string,string> */
    private function wechatConfiguration(): array
    {
        return [
            'api_key' => 'wechat_api_key_12345678901234567890',
            'app_id' => 'wx_app_123',
            'merchant_id' => 'mch_123',
        ];
    }

    /** @return array<string,mixed> */
    private function snapshot(string $provider, float $amount, float $price): array
    {
        return [
            'id' => 1, 'voucher_id' => 9, 'voucher_row_id' => 9, 'status' => 'approved',
            'refund_no' => 'RF-1', 'refund_amount' => $amount, 'price' => $price,
            'voucher_status' => 'pending', 'payment_channel' => $provider,
            'wx_transaction_id' => 'WX-TX-1', 'out_trade_no' => 'ORDER-1',
            'wx_refund_id' => 'RF-1', 'dispatch_token' => null, 'last_error' => null,
        ];
    }

    private function intent(string $provider, float $amount, float $price): RefundIntent
    {
        return new RefundIntent(RefundIntent::DIRECT_REFUND, 1, [
            'id' => 9, 'status' => 'pending', 'price' => $price,
            'payment_channel' => $provider, 'wx_transaction_id' => 'WX-TX-1',
            'out_trade_no' => 'ORDER-1', 'wx_refund_id' => 'RF-1',
        ], 'RF-1', $amount, ['voucher_id' => 9, 'voucher_status' => 'pending']);
    }
}

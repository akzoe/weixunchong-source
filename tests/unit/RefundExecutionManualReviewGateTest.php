<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';

final class RefundExecutionManualReviewGateTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::reload();
        parent::tearDown();
    }

    public function testReviewApproveIsBlockedBeforeGatewayDispatch(): void
    {
        EnvConfig::setForTesting(['ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true]);

        $gateway = new class implements RefundGateway {
            public int $gatewayCalls = 0;

            public function refund(RefundIntent $intent): array
            {
                $this->gatewayCalls++;
                return ['success' => true, 'completion' => 'completed'];
            }
        };
        $db = new RecordingFakeDatabase();
        $service = new RefundExecutionService($db, [
            'alipay' => $gateway,
            'wechat' => $gateway,
        ]);

        $result = $service->execute(new RefundIntent(
            RefundIntent::REVIEW_APPROVE,
            0,
            ['payment_channel' => 'alipay', 'status' => 'pending', 'price' => 138.00],
            'RF_GATE_BLOCK',
            138.00,
            ['voucher_id' => 99]
        ));

        self::assertSame(0, $gateway->gatewayCalls);
        self::assertTrue($result->success());
        self::assertSame('manual_review_required', $result->outcome());
        self::assertStringContainsString('支付宝退款人工审核阀门', $result->message());
    }

    public function testGatewayPreconditionFailureNeverCallsGateway(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $db = new RecordingFakeDatabase(function (): array {
            throw new RuntimeException('database unavailable');
        });
        $gateway = new class implements RefundGateway {
            public int $gatewayCalls = 0;

            public function refund(RefundIntent $intent): array
            {
                $this->gatewayCalls++;
                return ['success' => true, 'completion' => 'submitted'];
            }
        };
        $service = new RefundExecutionService($db, [
            'alipay' => $gateway,
            'wechat' => $gateway,
        ]);
        $intent = new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            7,
            [
                'id' => 9,
                'price' => 138.00,
                'payment_channel' => 'wechat',
                'wx_transaction_id' => 'WX-9',
                'out_trade_no' => 'OUT-9',
            ],
            'RF-9',
            138.00,
            ['voucher_id' => 9]
        );

        $result = $service->execute($intent);

        self::assertSame(0, $gateway->gatewayCalls);
        self::assertFalse($result->success());
        self::assertSame('invariant_precondition_unavailable', $result->outcome());
    }

    public function testGatewayPreconditionBindingMismatchNeverCallsGateway(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'voucher_id' => 11,
            'voucher_row_id' => 11,
            'status' => 'approved',
            'refund_no' => 'RF-OTHER',
            'refund_amount' => 138.00,
            'price' => 138.00,
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'WX-9',
            'out_trade_no' => 'OUT-9',
        ]);
        $gateway = new class implements RefundGateway {
            public int $gatewayCalls = 0;

            public function refund(RefundIntent $intent): array
            {
                $this->gatewayCalls++;
                return ['success' => true, 'completion' => 'submitted'];
            }
        };
        $service = new RefundExecutionService($db, [
            'alipay' => $gateway,
            'wechat' => $gateway,
        ]);
        $intent = new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            7,
            [
                'id' => 9,
                'price' => 138.00,
                'payment_channel' => 'wechat',
                'wx_transaction_id' => 'WX-9',
                'out_trade_no' => 'OUT-9',
            ],
            'RF-9',
            138.00,
            ['voucher_id' => 9]
        );

        $result = $service->execute($intent);

        self::assertSame(0, $gateway->gatewayCalls);
        self::assertFalse($result->success());
        self::assertSame('invariant_precondition_mismatch', $result->outcome());
    }

    public function testUnknownGatewayFailureTypeKeepsDispatchOwnershipForManualReview(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $snapshot = [
            'id' => 7,
            'voucher_id' => 9,
            'voucher_row_id' => 9,
            'status' => 'approved',
            'refund_no' => 'RF-UNKNOWN-TYPE',
            'refund_amount' => 138.00,
            'price' => 138.00,
            'voucher_status' => 'pending',
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'WX-9',
            'out_trade_no' => 'OUT-9',
            'wx_refund_id' => 'RF-UNKNOWN-TYPE',
            'dispatch_token' => null,
            'last_error' => null,
        ];
        $db = new RecordingFakeDatabase($snapshot);
        $gateway = new class implements RefundGateway {
            public function refund(RefundIntent $intent): array
            {
                return [
                    'success' => false,
                    'message' => 'unrecognized adapter payload',
                    'failure_type' => 'transport_error_v2',
                ];
            }
        };
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            7,
            [
                'id' => 9,
                'status' => 'pending',
                'price' => 138.00,
                'payment_channel' => 'wechat',
                'wx_transaction_id' => 'WX-9',
                'out_trade_no' => 'OUT-9',
                'wx_refund_id' => 'RF-UNKNOWN-TYPE',
            ],
            'RF-UNKNOWN-TYPE',
            138.00,
            ['voucher_id' => 9]
        ));

        self::assertFalse($result->success());
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertCount(2, $db->updates);
        self::assertNotEmpty($db->updates[0]['data']['dispatch_token']);
        self::assertSame($db->updates[0]['data']['dispatch_token'], $db->updates[1]['params'][1]);
        self::assertNull($db->updates[1]['data']['next_retry_at']);
    }

    public function testMalformedGatewayFailureKeepsDispatchOwnershipForManualReview(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $snapshot = [
            'id' => 7,
            'voucher_id' => 9,
            'voucher_row_id' => 9,
            'status' => 'approved',
            'refund_no' => 'RF-MALFORMED',
            'refund_amount' => 138.00,
            'price' => 138.00,
            'voucher_status' => 'pending',
            'payment_channel' => 'wechat',
            'wx_transaction_id' => 'WX-9',
            'out_trade_no' => 'OUT-9',
            'wx_refund_id' => 'RF-MALFORMED',
            'dispatch_token' => null,
            'last_error' => null,
        ];
        $db = new RecordingFakeDatabase($snapshot);
        $gateway = new class implements RefundGateway {
            public function refund(RefundIntent $intent): array
            {
                return ['success' => false, 'message' => 'malformed provider result'];
            }
        };
        $service = new RefundExecutionService($db, ['wechat' => $gateway]);

        $result = $service->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            7,
            [
                'id' => 9,
                'status' => 'pending',
                'price' => 138.00,
                'payment_channel' => 'wechat',
                'wx_transaction_id' => 'WX-9',
                'out_trade_no' => 'OUT-9',
                'wx_refund_id' => 'RF-MALFORMED',
            ],
            'RF-MALFORMED',
            138.00,
            ['voucher_id' => 9]
        ));

        self::assertFalse($result->success());
        self::assertSame('dispatch_outcome_unknown', $result->outcome());
        self::assertFalse($result->deferred());
        self::assertTrue($result->terminal());
        self::assertSame('退款渠道结果尚未确认，已停止重复发起，请人工核对', $result->message());
        self::assertCount(2, $db->updates);
        self::assertNotEmpty($db->updates[0]['data']['dispatch_token']);
        self::assertSame($db->updates[0]['data']['dispatch_token'], $db->updates[1]['params'][1]);
        self::assertNull($db->updates[1]['data']['next_retry_at']);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, $db->updates[1]['data']['last_error']);
    }

    public function testUnknownChannelNeverUsesAnInjectedEmptyGatewayKey(): void
    {
        $gateway = new class implements RefundGateway {
            public int $gatewayCalls = 0;

            public function refund(RefundIntent $intent): array
            {
                $this->gatewayCalls++;
                return ['success' => true, 'completion' => 'submitted'];
            }
        };
        $db = new RecordingFakeDatabase(null);
        $service = new RefundExecutionService($db, ['' => $gateway]);

        $result = $service->execute(new RefundIntent(
            RefundIntent::CRON_RETRY,
            0,
            ['payment_channel' => 'unionpay', 'price' => 138.00],
            'RF_UNKNOWN_CHANNEL',
            138.00
        ));

        self::assertSame(0, $gateway->gatewayCalls);
        self::assertFalse($result->success());
        self::assertSame('unsupported_refund_channel', $result->outcome());
    }

    public function testCompleteFromNotifyBypassesManualReviewWithoutGatewayDispatch(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]);
        $db = new RecordingFakeDatabase([
            'id' => 7,
            'status' => 'completed',
        ]);
        $gateway = new class implements RefundGateway {
            public int $gatewayCalls = 0;
            public function refund(RefundIntent $intent): array
            {
                $this->gatewayCalls++;
                return ['success' => true, 'completion' => 'completed'];
            }
        };
        $service = new RefundExecutionService($db, ['wechat' => $gateway, 'alipay' => $gateway]);

        $result = $service->completeFromNotify(new RefundIntent(
            RefundIntent::NOTIFY_COMPLETE,
            7,
            ['id' => 9, 'payment_channel' => 'wechat'],
            'RF-NOTIFY-GATE',
            138.00,
            ['voucher_id' => 9]
        ), true, '');

        self::assertTrue($result->success());
        self::assertSame('notify_idempotent', $result->outcome());
        self::assertSame(0, $gateway->gatewayCalls);
    }
}

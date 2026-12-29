<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';

final class RefundManualReviewGateTest extends TestCase
{
    protected function tearDown(): void
    {
        EnvConfig::reload();
        parent::tearDown();
    }

    public function testValvesDefaultOffReachTheRootApprovalGuard(): void
    {
        EnvConfig::setForTesting([]);
        $gateway = $this->recordingGateway();
        $service = new RefundExecutionService(new RecordingFakeDatabase(null), ['wechat' => $gateway, 'alipay' => $gateway]);

        foreach (['wechat', 'alipay'] as $channel) {
            $result = $service->execute($this->intent($channel));
            self::assertSame('invariant_no_request', $result->outcome(), $channel);
        }
        self::assertSame(0, $gateway->calls);
    }

    public function testWechatValveBlocksOnlyCanonicalWechatBeforeDispatch(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]);
        $gateway = $this->recordingGateway();
        $service = new RefundExecutionService(new RecordingFakeDatabase(null), ['wechat' => $gateway, 'alipay' => $gateway]);

        $blocked = $service->execute($this->intent('wechat'));
        $variant = $service->execute($this->intent('WeChat'));
        $other = $service->execute($this->intent('alipay'));

        self::assertSame('manual_review_required', $blocked->outcome());
        self::assertStringContainsString('微信退款人工审核阀门', $blocked->message());
        self::assertSame('invariant_no_request', $variant->outcome());
        self::assertSame('invariant_no_request', $other->outcome());
        self::assertSame(0, $gateway->calls);
    }

    public function testAlipayValveBlocksCanonicalAlipayBeforeDispatch(): void
    {
        EnvConfig::setForTesting([
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]);
        $gateway = $this->recordingGateway();
        $service = new RefundExecutionService(new RecordingFakeDatabase(null), ['wechat' => $gateway, 'alipay' => $gateway]);

        $blocked = $service->execute($this->intent('alipay'));
        $other = $service->execute($this->intent('wechat'));

        self::assertSame('manual_review_required', $blocked->outcome());
        self::assertStringContainsString('支付宝退款人工审核阀门', $blocked->message());
        self::assertSame('invariant_no_request', $other->outcome());
        self::assertSame(0, $gateway->calls);
    }

    /** @dataProvider envBoolProvider */
    public function testPublicValveReadsNonBooleanEnvValues($raw, bool $expected): void
    {
        EnvConfig::setForTesting(['WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => $raw]);
        self::assertSame($expected, RefundManualReviewGate::isWechatManualReviewRequired());
        $message = RefundManualReviewGate::blockedMessageForVoucher(['payment_channel' => 'wechat']);
        if ($expected) {
            self::assertNotNull($message);
            self::assertStringContainsString('微信退款人工审核阀门', $message);
        } else {
            self::assertNull($message);
        }
    }

    /** @return array<string,array{0:mixed,1:bool}> */
    public static function envBoolProvider(): array
    {
        return [
            'true string' => ['true', true],
            'yes' => ['yes', true],
            'on' => ['on', true],
            'one' => ['1', true],
            'int 1' => [1, true],
            'false string' => ['false', false],
            'no' => ['no', false],
            'off' => ['off', false],
            'zero' => ['0', false],
            'int 0' => [0, false],
            'empty' => ['', false],
            'garbage' => ['maybe', false],
            'list' => [[true], false],
        ];
    }

    private function recordingGateway(): RefundGateway
    {
        return new class implements RefundGateway {
            public int $calls = 0;
            public function refund(RefundIntent $intent): array
            {
                $this->calls++;
                return ['success' => true, 'completion' => 'completed'];
            }
        };
    }

    private function intent(string $channel): RefundIntent
    {
        return new RefundIntent(
            RefundIntent::REVIEW_APPROVE,
            0,
            ['payment_channel' => $channel, 'status' => 'pending', 'price' => 138.00],
            'RF-MANUAL-' . $channel,
            138.00,
            ['voucher_id' => 99]
        );
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PaymentNotifyController.php';

final class PaymentNotifyControllerRescanTest extends TestCase
{
    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/notify/wechat';
    }

    public function testWechatPaymentControllerExceptionReturnsFailWithoutAckingSuccess(): void
    {
        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->wechatPaymentException = new RuntimeException('unclassified controller failure');

        $response = $controller->notifyWechat([]);
        $payload = json_decode($this->responseContent($response), true);

        self::assertSame('FAIL', $payload['code'] ?? null);
        self::assertStringNotContainsString('SUCCESS', $this->responseContent($response));
    }

    public function testAlipayPaymentControllerExceptionReturnsFailWithoutAckingSuccess(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/alipay';
        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->alipayPaymentException = new RuntimeException('unclassified controller failure');

        $response = $controller->notifyAlipay([]);

        self::assertSame('fail', $this->responseContent($response));
    }

    public function testCircuitBreakerAckRecordsDurableStopRetryAuditFirst(): void
    {
        $this->seedCircuitBreaker('wechat_pay', 9);

        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->rawBody = '<xml><out_trade_no>WXC2026060600ABCDEF</out_trade_no></xml>';
        $controller->wechatPaymentException = new RuntimeException('Connection refused while creating voucher');

        try {
            $response = $controller->notifyWechat([]);
        } finally {
            @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_wechat_pay.json');
        }

        $payload = json_decode($this->responseContent($response), true);
        self::assertSame('SUCCESS', $payload['code'] ?? null);
        self::assertSame('wechat_pay', $controller->stopRetryAudit['scope'] ?? null);
        self::assertStringContainsString('Connection refused', $controller->stopRetryAudit['message'] ?? '');
        self::assertSame($controller->rawBody, $controller->stopRetryAudit['rawBody'] ?? null);
    }

    public function testWechatTemporaryErrorBelowBreakerThresholdStillReturnsFail(): void
    {
        $this->seedCircuitBreaker('wechat_pay', 0);

        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->wechatPaymentException = new RuntimeException('Connection refused while creating voucher');

        try {
            $response = $controller->notifyWechat([]);
        } finally {
            @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_wechat_pay.json');
        }

        $payload = json_decode($this->responseContent($response), true);
        self::assertSame('FAIL', $payload['code'] ?? null, '熔断未触发时临时错误必须 FAIL 让网关重试');
        self::assertNull($controller->stopRetryAudit, '未熔断不得写停止重试审计');
    }

    public function testWechatNonTemporaryErrorStaysFailWhenBreakerTripped(): void
    {
        $this->seedCircuitBreaker('wechat_pay', 10);

        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->wechatPaymentException = new RuntimeException('unclassified controller failure');

        try {
            $response = $controller->notifyWechat([]);
        } finally {
            @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_wechat_pay.json');
        }

        $payload = json_decode($this->responseContent($response), true);
        self::assertSame('FAIL', $payload['code'] ?? null, '熔断状态下非临时错误仍须 FAIL——否则网关停止重投一条本可修复的回调');
        self::assertNull($controller->stopRetryAudit, '非临时错误不得写停止重试审计');
    }

    /** @return array<string,array{0:string}> */
    public static function temporaryErrorPatternProvider(): array
    {
        return [
            'deadlock' => ['Deadlock found when trying to get lock'],
            'lock_wait' => ['Lock wait timeout exceeded; try restarting transaction'],
            'conn_refused' => ['Connection refused while creating voucher'],
            'gone_away' => ['MySQL server has gone away'],
            'too_many_conn' => ['Too many connections'],
        ];
    }

    /**
     * @dataProvider temporaryErrorPatternProvider
     */
    public function testWechatEveryTemporaryPatternStopsRetryWhenBreakerTripped(string $message): void
    {
        $this->seedCircuitBreaker('wechat_pay', 10);

        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->rawBody = '<xml><out_trade_no>WXC2026060600ABCDEF</out_trade_no></xml>';
        $controller->wechatPaymentException = new RuntimeException($message);

        try {
            $response = $controller->notifyWechat([]);
        } finally {
            @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_wechat_pay.json');
        }

        $payload = json_decode($this->responseContent($response), true);
        self::assertSame('SUCCESS', $payload['code'] ?? null, "临时错误模式「{$message}」在熔断态必须 SUCCESS 停止重试");
        self::assertSame('wechat_pay', $controller->stopRetryAudit['scope'] ?? null);
    }

    public function testAlipayTemporaryErrorAcksSuccessWhenBreakerTripped(): void
    {
        $this->seedCircuitBreaker('alipay_pay', 10);

        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->alipayPaymentException = new RuntimeException('Lock wait timeout exceeded');

        try {
            $response = $controller->notifyAlipay([]);
        } finally {
            @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_alipay_pay.json');
        }

        self::assertSame('success', $this->responseContent($response), '熔断态临时错误须 success 停止重试');
        self::assertSame('alipay_pay', $controller->stopRetryAudit['scope'] ?? null);
    }

    public function testAlipayNonTemporaryErrorStaysFailWhenBreakerTripped(): void
    {
        $this->seedCircuitBreaker('alipay_pay', 10);

        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->alipayPaymentException = new RuntimeException('unclassified controller failure');

        try {
            $response = $controller->notifyAlipay([]);
        } finally {
            @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_alipay_pay.json');
        }

        self::assertSame('fail', $this->responseContent($response), '熔断状态下非临时错误仍须 fail');
        self::assertNull($controller->stopRetryAudit);
    }

    public function testWechatRefundContextMismatchReturnsFailGatewayBody(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/wechat/refund';
        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->rawBody = '<xml>refund fixture</xml>';
        $controller->wechatRefundPayload = [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_RESCAN_CTX',
            'out_trade_no' => 'ORDER_OTHER',
            'transaction_id' => 'WX_RESCAN_TXN',
            'refund_fee' => '13800',
        ];
        $controller->refundRow = $this->refundRow();

        $response = $controller->notifyWechatRefund([]);
        $body = $this->responseContent($response);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $body);
        self::assertStringContainsString('上下文不匹配', $body);
    }

    public function testAlipayRefundContextMismatchReturnsFailGatewayBody(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/alipay/refund';
        $_POST = [
            'out_biz_no' => 'RF_RESCAN_CTX',
            'out_trade_no' => 'ORDER_OTHER',
            'trade_no' => 'ALI_RESCAN_TXN',
            'refund_fee' => '138.00',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->alipayRefundVerify = true;
        $controller->refundRow = $this->refundRow();

        $response = $controller->notifyAlipayRefund([]);

        self::assertSame('fail', $this->responseContent($response));
    }

    public function testAlipayRefundInvalidSignatureStillReturnsFailGatewayBody(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/alipay/refund';
        $_POST = ['out_biz_no' => 'RF_INVALID_SIGNATURE'];
        $controller = new PaymentNotifyControllerRescanHarness(new Request());
        $controller->alipayRefundVerify = false;

        $response = $controller->notifyAlipayRefund([]);

        self::assertSame('fail', $this->responseContent($response));
    }

    /** @return array<string,mixed> */
    private function refundRow(): array
    {
        return [
            'id' => 10,
            'voucher_id' => 20,
            'status' => 'refunding',
            'refund_no' => 'RF_RESCAN_CTX',
            'refund_amount' => 138.00,
            'out_trade_no' => 'ORDER_EXPECTED',
            'wx_transaction_id' => 'WX_RESCAN_TXN',
            'price' => 138.00,
            'payment_channel' => 'wechat',
        ];
    }

    private function responseContent(Response $response): string
    {
        $prop = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        return (string) $prop->getValue($response);
    }

    private function seedCircuitBreaker(string $scope, int $count): void
    {
        $dir = APP_ROOT . '/tmp';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents(
            $dir . '/notify_circuit_breaker_' . $scope . '.json',
            json_encode(['count' => $count, 'window_start' => time()])
        );
    }
}

final class PaymentNotifyControllerRescanHarness extends PaymentNotifyController
{
    public ?Throwable $wechatPaymentException = null;
    public ?Throwable $alipayPaymentException = null;
    public string $rawBody = '';
    /** @var array<string,mixed>|null */
    public ?array $wechatRefundPayload = null;
    /** @var array<string,mixed>|null */
    public ?array $refundRow = null;
    public bool $alipayRefundVerify = false;
    /** @var array<string,string>|null */
    public ?array $stopRetryAudit = null;

    protected function handleWechatPaymentNotify(): string
    {
        if ($this->wechatPaymentException !== null) {
            throw $this->wechatPaymentException;
        }
        return parent::handleWechatPaymentNotify();
    }

    protected function handleAlipayPaymentNotify(array $postData): string
    {
        if ($this->alipayPaymentException !== null) {
            throw $this->alipayPaymentException;
        }
        return parent::handleAlipayPaymentNotify($postData);
    }

    protected function readNotifyRequestBody(): string
    {
        return $this->rawBody;
    }

    protected function parseWechatRefundNotify(string $rawBody): ?array
    {
        return $this->wechatRefundPayload;
    }

    protected function verifyAlipayRefundNotify(array $postData): bool
    {
        return $this->alipayRefundVerify;
    }

    protected function refundNotifySettlement(): RefundNotifySettlement
    {
        return new PaymentNotifyControllerSettlementHarness($this->refundRow);
    }

    protected function recordStopRetryAudit(string $scope, string $gateway, \Throwable $e, string $rawBody = '', array $postData = []): void
    {
        $this->stopRetryAudit = [
            'scope' => $scope,
            'gateway' => $gateway,
            'message' => $e->getMessage(),
            'rawBody' => $rawBody,
        ];
    }
}

final class PaymentNotifyControllerSettlementHarness extends RefundNotifySettlement
{
    /** @var array<string,mixed>|null */
    private ?array $refundRow;

    /** @param array<string,mixed>|null $refundRow */
    public function __construct(?array $refundRow)
    {
        $this->refundRow = $refundRow;
    }

    protected function loadRefundRequest(string $refundNo): ?array
    {
        return $this->refundRow;
    }
}

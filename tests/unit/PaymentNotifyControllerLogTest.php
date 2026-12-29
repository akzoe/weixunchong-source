<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PaymentNotifyController.php';

/**
 * PaymentNotifyControllerLogTest —— 回调异常路径的日志标签 + 熔断计数契约。
 *
 * RescanTest 钉响应体；本测试钉「哪条分支被走过」的证据：
 *   - 熔断 ACK 前日志标签必须是「熔断(停止重试)」且标签在消息之前
 *   - 未分类错误必须走「未分类(拒绝ACK)」分支且不记录临时错误计数
 *   - isTemporaryError 的误判（全 true / 取反 / Deadlock 模式丢失）在此显形
 */
final class PaymentNotifyControllerLogTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/notify/wechat';
        $this->tmpDir = sys_get_temp_dir() . '/wxc_notify_log_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_wechat_pay.json');
        @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_wechat_pay.json.lock');
        @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_alipay_pay.json');
        @unlink(APP_ROOT . '/tmp/notify_circuit_breaker_alipay_pay.json.lock');
    }

    public function testWechatBreakerTripLogsCircuitLabelBeforeMessage(): void
    {
        $this->seedBreaker('wechat_pay', 10);
        $controller = new PaymentNotifyControllerLogHarness(new Request());
        $controller->wechatPaymentException = new RuntimeException('Connection refused while creating voucher');

        $response = $controller->notifyWechat([]);
        $payload = json_decode($this->responseContent($response), true);

        self::assertSame('SUCCESS', $payload['code'] ?? null);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            '熔断(临时错误过多，停止重试): Connection refused while creating voucher',
            $log,
            '熔断日志标签必须先于异常消息出现（Concat 换序/删操作数/删调用均在此显形）'
        );
    }

    public function testWechatUnclassifiedErrorLogsUnclassifiedLabelAndRecordsNothing(): void
    {
        $this->seedBreaker('wechat_pay', 0);
        $controller = new PaymentNotifyControllerLogHarness(new Request());
        $controller->wechatPaymentException = new RuntimeException('unclassified controller failure');

        $response = $controller->notifyWechat([]);
        $payload = json_decode($this->responseContent($response), true);

        self::assertSame('FAIL', $payload['code'] ?? null);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            '未分类错误(拒绝ACK，触发重试): unclassified controller failure',
            $log,
            '未分类错误必须走未分类分支——isTemporaryError 误判会改写日志标签'
        );
        self::assertStringNotContainsString('临时错误(允许重试)', $log);
        self::assertSame(
            0,
            $this->breakerCount('wechat_pay'),
            '未分类错误不得向熔断器记录临时错误'
        );
    }

    public function testWechatNonTemporaryErrorStaysFailAndAuditsNothingWhenTripped(): void
    {
        $this->seedBreaker('wechat_pay', 10);
        $controller = new PaymentNotifyControllerLogHarness(new Request());
        $controller->wechatPaymentException = new RuntimeException('unclassified controller failure');

        $response = $controller->notifyWechat([]);
        $payload = json_decode($this->responseContent($response), true);

        self::assertSame('FAIL', $payload['code'] ?? null, '熔断态下非临时错误仍须 FAIL');
        self::assertNull($controller->stopRetryAudit);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('未分类错误(拒绝ACK，触发重试)', $log);
    }

    public function testAlipayUnclassifiedErrorLogsUnclassifiedLabelAndRecordsNothing(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/alipay';
        $this->seedBreaker('alipay_pay', 0);
        $controller = new PaymentNotifyControllerLogHarness(new Request());
        $controller->alipayPaymentException = new RuntimeException('unclassified controller failure');

        $response = $controller->notifyAlipay([]);

        self::assertSame('fail', $this->responseContent($response));
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            '未分类错误(拒绝ACK，触发重试): unclassified controller failure',
            $log
        );
        self::assertSame(0, $this->breakerCount('alipay_pay'));
    }

    public function testAlipayTemporaryErrorBelowThresholdLogsTemporaryLabel(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/alipay';
        $this->seedBreaker('alipay_pay', 0);
        $controller = new PaymentNotifyControllerLogHarness(new Request());
        $controller->alipayPaymentException = new RuntimeException('Connection refused while issuing voucher');

        $response = $controller->notifyAlipay([]);

        self::assertSame('fail', $this->responseContent($response));
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            '临时错误(允许重试): Connection refused while issuing voucher',
            $log,
            '熔断未触发时临时错误必须走临时分支并允许重试'
        );
        self::assertSame(1, $this->breakerCount('alipay_pay'), '临时错误必须向熔断器记录一次');
    }

    private function responseContent(Response $response): string
    {
        $prop = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        return (string) $prop->getValue($response);
    }

    private function seedBreaker(string $scope, int $count): void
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

    private function breakerCount(string $scope): int
    {
        $file = APP_ROOT . '/tmp/notify_circuit_breaker_' . $scope . '.json';
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return (int) ($state['count'] ?? 0);
    }
}

final class PaymentNotifyControllerLogHarness extends PaymentNotifyController
{
    public ?Throwable $wechatPaymentException = null;
    public ?Throwable $alipayPaymentException = null;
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
        return '';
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

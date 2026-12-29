<?php
/**
 * 支付回调专职控制器
 *
 * 从 PaymentController 中拆出的入站回调（webhook）处理，仅负责：
 * - 微信 V2/V3 支付成功回调
 * - 支付宝支付成功回调
 * - 微信退款回调（含红包提现尾款回调）
 * - 支付宝退款回调
 *
 * 与 checkout / polling 完全解耦，便于后续进一步隔离签名验证和幂等逻辑。
 * 原 PaymentController 内 isTemporaryError / refundResponse 辅助方法一并迁入。
 *
 * 熔断逻辑由 NotifyCircuit 模块统一管理，控制器通过
 * circuitBreaker() 懒加载注入。
 *
 * @since 2026-04-21
 */

require_once __DIR__ . '/../core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/AlipayNotifyHandler.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/WechatRefundNotifyParser.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/WechatNotifyRequest.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/NotifyFailureClassifier.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/RefundNotifySettlement.php';
require_once __DIR__ . '/../core/modules/NotifyCircuit/NotifyCircuitBreaker.php';

class PaymentNotifyController extends Controller
{
    /** @var NotifyCircuitBreaker|null */
    private ?NotifyCircuitBreaker $breaker = null;

    // 回调熔断 scope 常量
    private const SCOPE_WECHAT_PAY    = 'wechat_pay';
    private const SCOPE_ALIPAY_PAY    = 'alipay_pay';

    public function notifyWechat(array $params): Response
    {
        unset($params);
        try {
            $content = $this->handleWechatPaymentNotify();
            $contentType = strpos(ltrim($content), '<xml>') === 0
                ? 'text/xml; charset=utf-8'
                : 'application/json; charset=utf-8';
            return (new Response())
                ->header('Content-Type', $contentType)
                ->content($content);
        } catch (\Throwable $e) {
            return $this->paymentNotifyFailure(
                'wechat',
                self::SCOPE_WECHAT_PAY,
                $e,
                function () use ($e): void {
                    $this->recordStopRetryAudit(
                        self::SCOPE_WECHAT_PAY,
                        'wechat',
                        $e,
                        $this->readNotifyRequestBody()
                    );
                }
            );
        }
    }

    public function notifyAlipay(array $params): Response
    {
        unset($params);
        try {
            return (new Response())
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->content($this->handleAlipayPaymentNotify($this->request->post()));
        } catch (\Throwable $e) {
            return $this->paymentNotifyFailure(
                'alipay',
                self::SCOPE_ALIPAY_PAY,
                $e,
                function () use ($e): void {
                    $this->recordStopRetryAudit(
                        self::SCOPE_ALIPAY_PAY,
                        'alipay',
                        $e,
                        '',
                        $this->request->post()
                    );
                }
            );
        }
    }

    private function paymentNotifyFailure(
        string $gateway,
        string $scope,
        \Throwable $e,
        callable $stopRetryAudit
    ): Response {
        $breaker = $this->circuitBreaker();
        $isTemp = NotifyFailureClassifier::isTemporary($e);
        if ($isTemp) {
            $breaker->recordTemporaryError($scope);
        }
        $shouldBreak = $isTemp && $breaker->shouldBreak($scope);
        $label = $gateway === 'wechat' ? '微信' : '支付宝';

        if ($isTemp && !$shouldBreak) {
            Logger::channel('payment')->error('[PaymentNotifyController] ' . $label . '回调临时错误(允许重试): ' . $e->getMessage());
            return $this->paymentNotifyResponse($gateway, false);
        }
        if ($shouldBreak) {
            Logger::channel('payment')->error('[PaymentNotifyController] ' . $label . '回调熔断(临时错误过多，停止重试): ' . $e->getMessage());
            $stopRetryAudit();
            return $this->paymentNotifyResponse($gateway, true);
        }
        Logger::channel('payment')->error('[PaymentNotifyController] ' . $label . '回调未分类错误(拒绝ACK，触发重试): ' . $e->getMessage());
        return $this->paymentNotifyResponse($gateway, false);
    }

    /**
     * 微信退款回调处理
     */
    public function notifyWechatRefund(array $params): Response
    {
        unset($params);
        $rawBody = '';
        $responseFormat = WechatNotifyRequest::isV3() ? 'v3' : 'v2';
        $settlement = $this->refundNotifySettlement();
        try {
            $rawBody = $this->readNotifyRequestBody();
            $payload = $rawBody === '' ? [] : $this->parseWechatRefundNotify($rawBody);
            $result = $settlement->settle(
                RefundNotifySettlement::PROVIDER_WECHAT,
                $payload,
                $rawBody
            );
        } catch (\Throwable $e) {
            $result = $settlement->failed(
                RefundNotifySettlement::PROVIDER_WECHAT,
                $e,
                $rawBody
            );
        }

        return $this->refundResponse(
            $result->shouldAcknowledge() ? 'SUCCESS' : 'FAIL',
            $result->message(),
            $responseFormat
        );
    }

    /**
     * 支付宝退款回调处理
     */
    public function notifyAlipayRefund(array $params): Response
    {
        unset($params);
        $postData = $_POST;
        $settlement = $this->refundNotifySettlement();
        try {
            $payload = $this->verifyAlipayRefundNotify($postData) ? $postData : null;
            $result = $settlement->settle(
                RefundNotifySettlement::PROVIDER_ALIPAY,
                $payload
            );
        } catch (\Throwable $e) {
            $result = $settlement->failed(
                RefundNotifySettlement::PROVIDER_ALIPAY,
                $e,
                '',
                $postData
            );
        }

        return (new Response())
            ->header('Content-Type', 'text/plain')
            ->content($result->shouldAcknowledge() ? 'success' : 'fail');
    }

    private function paymentNotifyResponse(string $gateway, bool $acknowledge): Response
    {
        if ($gateway === 'wechat') {
            return (new Response())
                ->header('Content-Type', 'application/json; charset=utf-8')
                ->content(json_encode($acknowledge
                    ? ['code' => 'SUCCESS', 'message' => '成功']
                    : ['code' => 'FAIL', 'message' => '处理失败']));
        }

        return (new Response())
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->content($acknowledge ? 'success' : 'fail');
    }

    protected function handleWechatPaymentNotify(): string
    {
        return WechatNotifyHandler::handle();
    }

    protected function handleAlipayPaymentNotify(array $postData): string
    {
        return AlipayNotifyHandler::handle($postData);
    }

    protected function readNotifyRequestBody(): string
    {
        return (string) file_get_contents('php://input');
    }

    protected function parseWechatRefundNotify(string $rawBody): ?array
    {
        return WechatRefundNotifyParser::parse($rawBody);
    }

    protected function verifyAlipayRefundNotify(array $postData): bool
    {
        return AlipayNotifyHandler::verifyRefundNotify($postData);
    }

    /**
     * 熔断分支会 ACK 停止支付网关重试；ACK 前必须先落一个可人工复核的死信审计。
     */
    protected function recordStopRetryAudit(string $scope, string $gateway, \Throwable $e, string $rawBody = '', array $postData = []): void
    {
        if ($gateway === 'alipay') {
            AlipayNotifyHandler::recordStopRetryAudit($scope, $e, $postData);
            return;
        }
        WechatNotifyHandler::recordStopRetryAudit($scope, $e, $rawBody);
    }

    /**
     * 熔断器懒加载注入（依赖 NotifyCircuitBreaker）。
     */
    private function circuitBreaker(): NotifyCircuitBreaker
    {
        return $this->breaker ??= new NotifyCircuitBreaker();
    }

    private function refundResponse(string $code, string $message, string $format = 'v3'): Response
    {
        if ($format === 'v2') {
            $safeCode = $code === 'FAIL' ? 'FAIL' : 'SUCCESS';
            $safeMessage = str_replace(']]>', ']]]]><![CDATA[>', $message);
            return (new Response())
                ->header('Content-Type', 'text/xml; charset=utf-8')
                ->content('<xml><return_code><![CDATA[' . $safeCode . ']]></return_code><return_msg><![CDATA[' . $safeMessage . ']]></return_msg></xml>');
        }

        return (new Response())
            ->header('Content-Type', 'application/json; charset=utf-8')
            ->content(json_encode(['code' => $code, 'message' => $message]));
    }

    protected function refundNotifySettlement(): RefundNotifySettlement
    {
        return new RefundNotifySettlement();
    }

}

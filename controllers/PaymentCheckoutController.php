<?php

require_once __DIR__ . '/../core/Controller.php';
require_once __DIR__ . '/../core/modules/Csrf/CsrfProtection.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/CheckoutHandoff.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/CheckoutHandoffResult.php';
require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Response.php';

class PaymentCheckoutController extends Controller
{
    private CheckoutHandoff $handoff;

    public function __construct(Request $request, ?CheckoutHandoff $handoff = null)
    {
        parent::__construct($request);
        $this->handoff = $handoff ?? new CheckoutHandoff();
    }

    public function checkout(array $params = []): Response
    {
        if ($this->request->isPost()) {
            if ($limited = $this->rateLimit('payment_checkout')) {
                return $limited;
            }
            if (!CsrfProtection::verify()) {
                CsrfProtection::reportFailure();
                return $this->respond($this->handoff->invalidCsrf($this->request));
            }
        }

        return $this->respond($this->handoff->checkout($this->request));
    }

    public function restart(array $params = []): Response
    {
        if (!CsrfProtection::verify()) {
            CsrfProtection::reportFailure();
            return $this->respond($this->handoff->invalidCsrf($this->request));
        }
        if ($limited = $this->rateLimit('payment_checkout_restart', 5, 60)) {
            return $limited;
        }

        return $this->respond($this->handoff->restart($this->request));
    }

    public function abortAttempt(array $params = []): Response
    {
        unset($params);
        if (!CsrfProtection::verify()) {
            CsrfProtection::reportFailure();
            return (new Response())->json(['ok' => false], 403);
        }
        if ($limited = $this->rateLimit('payment_checkout_abort', 20, 60)) {
            return $limited;
        }

        try {
            $ok = $this->handoff->abortUnconfirmedAttempt($this->request);
        } catch (Throwable $error) {
            Logger::channel('payment')->warning('[PaymentCheckoutController] cancellation state unavailable');
            return (new Response())->json(['ok'=>false], 503);
        }

        return (new Response())->json(['ok' => $ok], $ok ? 200 : 400);
    }

    private function respond(CheckoutHandoffResult $result): Response
    {
        if ($result->kind === CheckoutHandoffResult::REDIRECT) {
            return $this->redirect($result->location, $result->status);
        }
        if ($result->kind === CheckoutHandoffResult::ERROR) {
            return $this->renderPaymentView('pages/payment/recovery', $this->recoveryPageData($result))
                ->status($result->status);
        }
        if ($result->view === 'pages/payment/checkout') {
            return $this->renderPaymentView($result->view, $result->data)->status($result->status);
        }

        return $this->viewBare($result->view, $result->data)->status($result->status);
    }

    /** @return array<string,mixed> */
    private function recoveryPageData(CheckoutHandoffResult $result): array
    {
        $amount = (float) ($result->data['amount'] ?? 0);
        $closed = !empty($result->data['closed']);
        $title = $closed
            ? '订单已关闭'
            : ($result->status === 410 ? '支付会话已过期' : '暂时无法打开支付方式');

        return [
            'pageTitle' => $title . ' - 微寻宠',
            'title' => $title,
            'message' => $result->message,
            'amount' => $amount,
            'methodLabel' => trim((string) ($result->data['methodLabel'] ?? '')),
            'recoveryUrl' => '/app/',
            'recoveryLabel' => $closed ? '重新购买' : '返回首页，稍后确认',
            'closed' => $closed,
            'extraJs' => [],
        ];
    }

    /** @param array<string,mixed> $data */
    private function renderPaymentView(string $view, array $data): Response
    {
        $content = View::renderPartial($view, $data);
        $html = View::renderPartial('layouts/payment', array_merge($data, [
            'pageContent' => $content,
        ]));

        return (new Response())->html($html);
    }
}

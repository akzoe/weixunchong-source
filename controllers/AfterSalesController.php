<?php

require_once __DIR__ . '/../core/modules/AfterSalesIntake/AfterSalesIntake.php';

class AfterSalesController extends Controller
{
    public function apply(): Response
    {
        $openid = $this->requireAuthRedirect();
        if ($openid instanceof Response) {
            return $openid;
        }

        $orderNumber = $this->request->query('order_number', '');
        $intake = new AfterSalesIntake(Database::getInstance());
        $inspection = $intake->inspect($orderNumber, $openid);
        $preconditionResponse = $this->inspectionResponse($inspection, $orderNumber);
        if ($preconditionResponse !== null) {
            return $preconditionResponse;
        }

        $errorMessage = null;
        $fieldErrors = [];
        $formValues = [
            'phone' => (string) ($inspection->order()['pay_number'] ?? ''),
        ];
        $responseStatus = 200;

        if ($this->request->method() === 'POST') {
            CsrfProtection::verifyOrDie();
            $formValues = $intake->formValuesForDisplay($this->rawApplyFormValues());
            $rateLimitMessage = null;
            if ($response = $this->rateLimit(
                'aftersales_apply',
                5,
                ConfigLoader::getTimeout('rate_limit.aftersales_apply', 3600)
            )) {
                if ($this->wantsJsonResponse()) {
                    return $response;
                }
                $rateLimitMessage = '请求过于频繁，请稍后再试';
            } elseif (!RateLimiter::check(
                'aftersales_apply_' . md5($openid),
                5,
                ConfigLoader::getTimeout('rate_limit.aftersales_apply', 3600)
            )) {
                if ($this->wantsJsonResponse()) {
                    return $this->error('申请过于频繁，请稍后再试', 429);
                }
                $rateLimitMessage = '申请过于频繁，请稍后再试';
            }

            if ($rateLimitMessage !== null) {
                $errorMessage = $rateLimitMessage;
                $responseStatus = 429;
            } else {
                $formValues = $this->rawApplyFormValues();
                $result = $intake->submit($orderNumber, $openid, $formValues);
                $formValues = $result->formValues();
                $fieldErrors = $result->fieldErrors();
                if ($result->outcome() === AfterSalesIntakeResult::ACCEPTED
                    || ($result->outcome() === AfterSalesIntakeResult::ALREADY_APPLIED
                        && $result->message() === null)) {
                    return $this->redirect('/app/order?n=' . urlencode($orderNumber));
                }
                $stateChangeResponse = $this->inspectionResponse($result, $orderNumber);
                if ($stateChangeResponse !== null) {
                    return $stateChangeResponse;
                }
                $errorMessage = $result->message() ?? '申请失败，请稍后重试';
            }
        }

        $aftersalesConfig = ConfigLoader::load('aftersales');
        $response = $this->view('pages/after-sales/apply', [
            'pageTitle' => '申请退款或人工处理 - 微寻宠',
            'noindex' => true,
            'order_number' => $orderNumber,
            'order' => $inspection->order(),
            'error_message' => $errorMessage,
            'field_errors' => $fieldErrors,
            'form_values' => $formValues,
            'issueTypes' => $aftersalesConfig['issue_types'] ?? [],
            'requestTypes' => $aftersalesConfig['request_types'] ?? [],
            'extraJs' => ['js/components/textarea-counter.js', 'js/pages/aftersales-apply.js'],
        ]);

        return $responseStatus === 200 ? $response : $response->status($responseStatus);
    }

    private function inspectionResponse(AfterSalesIntakeResult $result, string $orderNumber): ?Response
    {
        if ($result->outcome() === AfterSalesIntakeResult::READY
            || $result->outcome() === AfterSalesIntakeResult::INVALID_INPUT
            || $result->outcome() === AfterSalesIntakeResult::DUPLICATE_REFUND) {
            return null;
        }
        if ($result->outcome() === AfterSalesIntakeResult::ALREADY_APPLIED) {
            if ($result->message() === null) {
                return $this->redirect('/app/order?n=' . urlencode($orderNumber));
            }
            return $this->eligibilityFailureResponse(
                '订单状态已变化，请返回订单详情核对',
                409,
                [
                    'title' => '订单状态已变化',
                    'desc' => '另一请求可能已提交售后申请。请返回订单详情核对当前结果，避免重复提交。',
                    'primaryActionUrl' => '/app/order?n=' . urlencode($orderNumber),
                    'primaryActionLabel' => '返回订单详情',
                    'secondaryActionUrl' => '/app/orders',
                    'secondaryActionLabel' => '查看我的订单',
                    'errorCode' => '409',
                ]
            );
        }
        if ($result->outcome() === AfterSalesIntakeResult::INVALID_ORDER) {
            return $this->eligibilityFailureResponse(
                '订单号格式无效',
                400,
                [
                    'title' => '缺少订单信息',
                    'desc' => '请从订单详情页进入售后申请。',
                    'trackPage' => 'aftersales-apply-missing-order',
                    'primaryActionUrl' => '/app/orders',
                    'primaryActionLabel' => '选择我的订单',
                    'secondaryActionUrl' => '/app/',
                    'secondaryActionLabel' => '返回首页',
                    'errorCode' => '400',
                ]
            );
        }
        if ($result->outcome() === AfterSalesIntakeResult::NOT_FOUND) {
            return $this->eligibilityFailureResponse(
                '订单不存在或不属于您',
                404,
                [
                    'title' => '没找到这个订单',
                    'desc' => '订单状态或归属可能已经变化。请返回我的订单重新选择。',
                    'trackPage' => 'aftersales-apply-order-not-found',
                    'primaryActionUrl' => '/app/orders',
                    'primaryActionLabel' => '查看我的订单',
                    'secondaryActionUrl' => '/app/',
                    'secondaryActionLabel' => '返回首页',
                ]
            );
        }
        if ($result->outcome() === AfterSalesIntakeResult::MANAGED_DELIVERY) {
            return $this->eligibilityFailureResponse(
                '托管订单请从订单详情申请人工处理',
                409,
                [
                    'title' => '请使用本单人工处理',
                    'desc' => '现行托管订单不能走历史售后表单。请返回订单详情申请人工处理。',
                    'primaryActionUrl' => '/app/order?n=' . urlencode($orderNumber),
                    'primaryActionLabel' => '返回订单详情',
                    'secondaryActionUrl' => '/app/orders',
                    'secondaryActionLabel' => '查看我的订单',
                    'errorCode' => '409',
                ]
            );
        }
        if ($result->outcome() === AfterSalesIntakeResult::UNPAID) {
            return $this->eligibilityFailureResponse(
                '订单尚未支付，无法申请售后',
                400,
                [
                    'title' => '订单尚未支付',
                    'desc' => '订单状态已经变化，仅已支付订单可申请售后。请返回订单详情核对。',
                    'trackPage' => 'aftersales-apply-unpaid-order',
                    'primaryActionUrl' => '/app/order?n=' . urlencode($orderNumber),
                    'primaryActionLabel' => '返回订单详情',
                    'secondaryActionUrl' => '/app/orders',
                    'secondaryActionLabel' => '查看我的订单',
                    'errorCode' => '400',
                ]
            );
        }

        if ($this->wantsJsonResponse()) {
            return $this->error($result->message() ?? '申请失败，请稍后重试', 500);
        }
        return $this->viewBare('error/404', [
            'title' => '售后申请暂未提交',
            'desc' => '系统暂时无法完成申请，请返回订单详情核对状态后再试。',
            'primaryActionUrl' => '/app/order?n=' . urlencode($orderNumber),
            'primaryActionLabel' => '返回订单详情',
            'secondaryActionUrl' => '/app/orders',
            'secondaryActionLabel' => '查看我的订单',
            'errorCode' => '500',
        ])->status(500);
    }

    private function eligibilityFailureResponse(string $message, int $status, array $page): Response
    {
        if ($this->wantsJsonResponse()) {
            return $this->error($message, $status);
        }
        return $this->viewBare('error/404', $page)->status($status);
    }

    /** @return array<string,mixed> */
    private function rawApplyFormValues(): array
    {
        return [
            'issue_types' => $this->request->post('aftersales_issue_type', []),
            'phone' => $this->request->post('aftersales_contact_phone', ''),
            'description' => $this->request->post('aftersales_description', ''),
            'request_type' => $this->request->post('aftersales_request_type', ''),
            'request_amount' => $this->request->post('aftersales_request_amount', ''),
        ];
    }

}

<?php

require_once __DIR__ . '/../core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php';

class ManagedAfterSalesController extends Controller
{
    public function apply(): Response
    {
        $openid = $this->requireAuthRedirect('/app/user/materials');
        if ($openid instanceof Response) {
            return $openid;
        }

        $locator = $this->locator();
        if ($locator === null) {
            return $this->unavailableResponse();
        }
        $deliveryId = $locator['delivery_id'];
        $versionNumber = $locator['version_number'];
        $service = $this->afterSales();
        $projection = $service->ownerProjection($deliveryId, $versionNumber, (string) $openid);
        if (($projection['kind'] ?? '') === 'unavailable') {
            return $this->unavailableResponse();
        }

        $errorMessage = '';
        $formValue = '';
        $responseStatus = 200;
        if ($this->request->method() === 'POST') {
            CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', $this->wantsJsonResponse());
            if ($response = $this->rateLimit('managed_aftersales_apply', 5, 3600)) {
                return $response;
            }
            if (!RateLimiter::check('managed_aftersales_apply_' . md5((string) $openid), 5, 3600)) {
                if ($this->wantsJsonResponse()) {
                    return $this->error('申请过于频繁，请稍后再试', 429);
                }
                return $this->viewResponse(
                    $projection,
                    '',
                    '请求过于频繁，请稍后再试',
                    429,
                    $deliveryId,
                    $versionNumber,
                    (string) $openid
                );
            }
            $formValue = (string) $this->request->post('request_message', '');
            $result = $service->submitForOwner($deliveryId, $versionNumber, (string) $openid, $formValue);
            if (($result['kind'] ?? '') === 'accepted') {
                if ($this->wantsJsonResponse()) {
                    return $this->json(['success' => true, 'message' => (string) $result['message']], 200);
                }
                return $this->redirect($this->pageUrl($deliveryId, $versionNumber) . '&submitted=1');
            }
            if (($result['kind'] ?? '') === 'unavailable') {
                return $this->unavailableResponse();
            }
            $errorMessage = (string) ($result['message'] ?? '暂时无法提交，请稍后重试。');
            $responseStatus = 422;
        }

        return $this->viewResponse($projection, $formValue, $errorMessage, $responseStatus, $deliveryId, $versionNumber, (string) $openid);
    }

    private function viewResponse(
        array $projection,
        string $formValue,
        string $errorMessage,
        int $status,
        int $deliveryId,
        int $versionNumber,
        string $openid
    ): Response
    {
        // #479：渲染前复核属主绑定的可核对身份；验签+属主任一失守均不渲染页面。
        $subject = $this->afterSales()->ownerSubject($deliveryId, $versionNumber, $openid);
        if (($subject['kind'] ?? '') !== 'subject') {
            return $this->unavailableResponse();
        }
        $afterSalesToken = $this->afterSales()->issueWorkspaceToken($deliveryId, $versionNumber);
        if ($afterSalesToken === '') {
            return $this->unavailableResponse();
        }
        $response = $this->view('pages/managed-after-sales/apply', [
            'pageTitle' => '申请人工处理 - 微寻宠',
            'noindex' => true,
            'projection' => $projection,
            'subject' => $subject,
            'afterSalesToken' => $afterSalesToken,
            'formValue' => $formValue,
            'errorMessage' => $errorMessage,
            'justSubmitted' => (string) $this->request->query('submitted', '') === '1',
            'extraJs' => ['js/components/textarea-counter.js'],
        ]);
        return $status === 200 ? $response : $response->status($status);
    }

    private function unavailableResponse(): Response
    {
        if ($this->wantsJsonResponse()) {
            return $this->error('暂时无法找到可处理的素材。', 404);
        }
        return $this->viewBare('error/404', [
            'title' => '暂时无法找到可处理的素材',
            'desc' => '素材可能尚未认领或链接已失效。请从订单详情重新进入。',
            'primaryActionUrl' => '/app/orders',
            'primaryActionLabel' => '查看我的订单',
            'secondaryActionUrl' => '',
        ])->status(404);
    }

    protected function afterSales(): PetMaterialAfterSales
    {
        return new PetMaterialAfterSales(Database::getInstance());
    }

    /** @return array{delivery_id:int,version_number:int}|null */
    private function locator(): ?array
    {
        try {
            return $this->afterSales()->redeemWorkspaceToken((string) $this->request->query('t', ''));
        } catch (Throwable $error) {
            Logger::channel('default')->warning('[ManagedAfterSalesController::locator] unavailable: ' . $error->getMessage());
            return null;
        }
    }

    private function pageUrl(int $deliveryId, int $versionNumber): string
    {
        $token = $this->afterSales()->issueWorkspaceToken($deliveryId, $versionNumber);
        return '/app/delivery/aftersales?t=' . rawurlencode($token);
    }
}

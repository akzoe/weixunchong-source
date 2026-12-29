<?php
/**
 * Voucher Controller 共享 Helper 方法
 *
 * 用于 VoucherUseController、VoucherRefundController、VoucherClaimController
 */
trait VoucherControllerTrait
{
    /**
     * 获取当前用户标识 [openid, phone]
     * 微信环境下只用 openid；非微信才回退 phone
     */
    private function getUserIdentity(): array
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';
        $identity = Auth::currentIdentity();
        if ($identity['is_wechat']) {
            return [$identity['openid'], null];
        }
        return [null, $identity['phone']];
    }

    private function hasIdentity(array $identity): bool
    {
        return $identity[0] || $identity[1];
    }

    private function authRequiredResponse(string $returnUrl, bool $expectsJson): Response
    {
        $loginUrl = '/app/login?return=' . rawurlencode($returnUrl);
        if ($expectsJson) {
            return $this->json([
                'success' => false,
                'message' => '登录已过期，请重新登录',
                'redirect' => $loginUrl,
            ], 401);
        }
        return $this->redirect($loginUrl);
    }
}

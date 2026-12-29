<?php

class AuthController extends Controller
{
    public function wechat(): Response
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';

        $returnUrl = $this->request->query('return');
        $returnUrl = is_string($returnUrl) ? $returnUrl : '';

        // 只有微信身份具备目标页能力时才跳过授权；phone-only 会话仍需取得 OpenID。
        if (Auth::getCurrentOpenId() !== null) {
            return $this->redirect(Auth::sanitizeRedirectUrl($returnUrl, '/app/'));
        }

        if ($returnUrl !== '') {
            Auth::setRedirectUrl($returnUrl);
        }

        return $this->view('pages/auth/wechat', [
            'pageTitle' => '微寻宠',
            'extraJs' => ['js/pages/auth-wechat.js'],
            'loginReturnUrl' => $returnUrl !== '' ? Auth::sanitizeRedirectUrl($returnUrl, '/app/') : '',
        ]);
    }

    public function start(): Response
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';

        $requireUserInfo = filter_var(
            (string) ($this->request->query('userinfo', '0')),
            FILTER_VALIDATE_BOOLEAN
        );

        $returnUrl = $this->request->query('return');
        $returnUrl = is_string($returnUrl) ? $returnUrl : null;

        return $this->redirect(Auth::beginWechatOAuth($requireUserInfo, $returnUrl));
    }

    public function callback(): Response
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';

        try {
            return $this->redirect(Auth::handleWechatCallback());
        } catch (AccountDeletedException $e) {
            Logger::channel('default')->warning('[AuthController] OAuth callback rejected: ' . $e->getMessage());
            return $this->viewBare('error/403', [
                'pageTitle' => '账号已注销 - 微寻宠',
                'title' => '该微信账号已注销',
                'desc' => '无法重新登录；如需协助请联系客服。',
                'primaryActionUrl' => '/app/',
                'primaryActionLabel' => '返回首页',
                'secondaryActionUrl' => '/app/public/legal/agreement.html#contact',
                'secondaryActionLabel' => '联系客服',
            ])->status(403);
        } catch (InvalidArgumentException $e) {
            Logger::channel('default')->warning('[AuthController] OAuth callback rejected: ' . $e->getMessage());
            return $this->callbackErrorPage(
                '登录已失效',
                '登录请求已过期或无效。',
                '请重新发起登录；若仍失败，可先返回首页稍后再试。',
                'auth-callback-invalid'
            );
        } catch (Throwable $e) {
            Logger::channel('default')->error('[AuthController] OAuth callback failed: ' . $e->getMessage());
            return $this->callbackErrorPage(
                '微信登录失败',
                '登录暂时不可用。',
                '请重新发起登录；若仍失败，可先返回首页稍后再试。',
                'auth-callback-error'
            );
        }
    }

    private function callbackErrorPage(string $title, string $desc, string $note, string $trackPage): Response
    {
        return $this->viewBare('error/404', [
            'title' => $title,
            'desc' => $desc,
            'note' => $note,
            'trackPage' => $trackPage,
            'errorCode' => '400',
            'showOrderAction' => false,
            'primaryActionUrl' => '/app/login',
            'primaryActionLabel' => '重新登录',
            'secondaryActionUrl' => '/app/',
            'secondaryActionLabel' => '返回首页',
        ])->status(400);
    }
}

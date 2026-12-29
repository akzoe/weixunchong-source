<?php

require_once __DIR__ . '/../core/modules/AccountActions/AccountActionProjection.php';
require_once __DIR__ . '/../core/modules/AccountPage/AccountPageProjection.php';
require_once __DIR__ . '/../core/modules/AccountTermination/AccountTerminationLifecycle.php';
require_once __DIR__ . '/../core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../core/modules/PetMaterialClaim/PetMaterialClaim.php';
require_once __DIR__ . '/../core/modules/PetMaterialRefund/PetMaterialRefund.php';
require_once __DIR__ . '/../core/modules/PetMaterialClues/PetMaterialClues.php';
require_once __DIR__ . '/../core/modules/OrderList/OrderListProjection.php';

class AccountController extends Controller
{
    public function settings(): Response
    {
        $openid = $this->requireAuthRedirect();
        if ($openid instanceof Response) {
            return $openid;
        }

        // views: display only —— admin 后台链接的票据签名在此计算，视图仅消费 URL
        $adminDashboardUrl = $this->adminDashboardUrlForOpenid((string) $openid);

        $profile = AccountPageProjection::profileForOpenid(Database::getInstance(), (string) $openid);
        $accountProjectionUnavailable = false;
        try {
            $accountProjection = AccountActionProjection::buildForOpenid((string) $openid);
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::settings] account projection unavailable: ' . $e->getMessage());
            $accountProjectionUnavailable = true;
            $accountProjection = AccountActionProjection::buildForRows([], []);
            $accountProjection['primary_action'] = [
                'key' => 'retry_account_projection',
                'label' => '刷新账户记录',
                'url' => '/app/user',
                'description' => '账户记录暂时无法加载，请刷新后重试。',
                'priority' => 100,
            ];
        }

        $deletionPresentation = $this->accountTerminationLifecycle()->preflight((string) $openid)->toPresentation();
        $accountProjectionPage = AccountPageProjection::build(
            $profile,
            $accountProjection,
            $accountProjectionUnavailable,
            $adminDashboardUrl,
            $deletionPresentation
        );

        return $this->view('pages/account/settings', [
            'pageTitle' => '我的 - 微寻宠',
            'noindex' => true,
            'accountProjectionPage' => $accountProjectionPage,
            'extraJs' => ['js/pages/account-settings.js', 'js/pages/account-materials.js'],
        ]);
    }

    public function materials(): Response
    {
        $openid = $this->requireAuthRedirect('/app/user/materials');
        if ($openid instanceof Response) {
            return $openid;
        }

        $requestedOrder = trim((string) $this->request->query('n', ''));
        if ($requestedOrder !== '' && !InputFilter::validateOrderNumber($requestedOrder)) {
            $requestedOrder = '';
        }
        $claimCheckout = $this->opaqueIdQuery('claim_checkout');
        $claimRecovery = $this->opaqueIdQuery('claim_recovery');
        if ($claimRecovery === '') {
            try {
                $claimRecovery = $this->materialClaim()->activeRecoveryId();
            } catch (Throwable $e) {
                Logger::channel('default')->warning('[AccountController::materials] claim recovery unavailable: ' . $e->getMessage());
            }
        }
        $downloadFeedback = (string) $this->request->query('download', '');
        if ($downloadFeedback !== 'failed') {
            $downloadFeedback = '';
        }
        $keepWorkspace = $claimCheckout !== '' || $claimRecovery !== ''
            || ($downloadFeedback === 'failed' && $requestedOrder === '');
        if (!$keepWorkspace) {
            return $this->redirect($this->materialsEntryLocation((string) $openid, $requestedOrder));
        }

        $workspace = $this->petMaterialDelivery()->loadOwnerWorkspace((string) $openid, $requestedOrder ?: null);
        $workspace = AccountPageProjection::enrichMaterialWorkspace(
            $workspace,
            (string) $openid,
            [$this->petMaterialRefund(), 'ownerProjection'],
            [$this->petMaterialClues(), 'listForOwner']
        );

        $materialsUrl = '/app/user/materials?workspace=1';
        if ($requestedOrder !== '') {
            $materialsUrl .= '&n=' . rawurlencode($requestedOrder);
        }

        $response = $this->view('pages/account/materials', AccountPageProjection::materialWorkspaceViewData(
            $workspace,
            $materialsUrl,
            [
                'claimCheckout' => $claimCheckout,
                'claimRecovery' => $claimRecovery,
                'downloadFeedback' => $downloadFeedback,
            ]
        ));
        if ($claimRecovery !== '') {
            $response->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }
        return $response;
    }

    public function downloadMaterial(): Response
    {
        $openid = $this->requireAuthRedirect('/app/user/materials');
        if ($openid instanceof Response) {
            return $openid;
        }
        $token = (string) $this->request->query('t', '');
        try {
            $url = $this->petMaterialDelivery()->redeemPrivateArtifactToken($token, (string) $openid);
            return $this->redirect($url);
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::downloadMaterial] unavailable: ' . $e->getMessage());
            // #477：验签成立且属主可解析时回到该单工作区保上下文；签名无效或
            // 属主不可安全求得时，继续落在保守的公共恢复页。绝不读用户传入 n。
            $orderNumber = '';
            try {
                $orderNumber = $this->petMaterialDelivery()->ownedOutTradeNoForDownloadToken($token, (string) $openid);
            } catch (Throwable $resolveError) {
                Logger::channel('default')->warning(
                    '[AccountController::downloadMaterial] owner resolve failed: '
                    . get_class($resolveError) . ': ' . $resolveError->getMessage()
                );
                $orderNumber = '';
            }
            if ($orderNumber !== '' && InputFilter::validateOrderNumber($orderNumber)) {
                return $this->redirect(
                    '/app/order?n=' . rawurlencode($orderNumber) . '&download=failed'
                );
            }
            return $this->redirect('/app/user/materials?download=failed');
        }
    }

    public function publicMaterialAction(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_public_action', 10, 600)) {
            return $response;
        }

        try {
            $delivery = $this->petMaterialDelivery();
            $locator = $delivery->redeemWorkspacePublicActionToken(
                (string) $this->request->post('t', ''),
                (string) $openid
            );
            $result = $this->runOwnerPublicAction($delivery, $locator, (string) $openid);
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::publicMaterialAction] unavailable: ' . $e->getMessage());
            return $this->json(['success' => false, 'message' => '暂时无法更新公开状态，请刷新后重试。'], 422);
        }

        $payload = ['success' => true, 'message' => '公开状态已更新。'];
        if (!empty($result['public_id'])) {
            $payload['public_url'] = '/p/' . (string) $result['public_id'];
        }
        return $this->json($payload);
    }

    public function clueAction(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_clue_action', 20, 600)) {
            return $response;
        }

        try {
            $locator = $this->petMaterialDelivery()->redeemWorkspacePublicActionToken(
                (string) $this->request->post('t', ''),
                (string) $openid
            );
            $result = $this->petMaterialClues()->actForOwner(
                $locator['delivery_id'],
                $locator['version_number'],
                (string) $openid,
                (int) $this->request->post('clue_id', '0'),
                (string) $this->request->post('action', '')
            );
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::clueAction] unavailable: ' . get_class($e) . ': ' . $e->getMessage());
            return $this->json(['success' => false, 'message' => '暂时无法处理这条线索，请刷新后重试。'], 422);
        }

        if (($result['kind'] ?? '') !== 'accepted') {
            return $this->json(['success' => false, 'message' => (string) ($result['message'] ?? '暂时无法处理这条线索，请刷新后重试。')], 422);
        }
        return $this->json(['success' => true, 'message' => (string) $result['message']]);
    }

    public function requestMaterialExpedite(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_expedite', 3, 600)) {
            return $response;
        }

        try {
            $delivery = $this->petMaterialDelivery();
            $locator = $delivery->redeemWorkspacePublicActionToken(
                (string) $this->request->post('t', ''),
                (string) $openid
            );
            $result = $delivery->requestExpediteForOwner(
                $locator['delivery_id'],
                $locator['version_number'],
                (string) $openid
            );
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::requestMaterialExpedite] unavailable: ' . $e->getMessage());
            return $this->json(['success' => false, 'message' => '暂时无法提交催促，请稍后重试。'], 422);
        }

        return $this->json([
            'success' => true,
            'message' => !empty($result['requested']) ? '已催促处理，请留意「我的」。' : '已记录催促，请留意「我的」。',
        ]);
    }

    public function requestMaterialUpdate(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_update', 5, 3600)) {
            return $response;
        }

        try {
            $delivery = $this->petMaterialDelivery();
            $locator = $delivery->redeemWorkspacePublicActionToken(
                (string) $this->request->post('t', ''),
                (string) $openid
            );
            $overlay = [];
            foreach (['lost_location', 'lost_area', 'lost_date', 'description', 'pet_name', 'breed', 'gender', 'color', 'size', 'species'] as $field) {
                $value = InputFilter::sanitizeString((string) $this->request->post($field, ''), $field === 'description' ? 2000 : 120);
                if ($value !== '') {
                    $overlay[$field] = $field === 'lost_area' ? View::lostAreaStored($value) : $value;
                }
            }
            $result = $delivery->requestOwnerUpdate(
                $locator['delivery_id'],
                (string) $openid,
                $overlay,
                InputFilter::sanitizeString((string) $this->request->post('update_reason', ''), 200)
            );
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::requestMaterialUpdate] unavailable: ' . $e->getMessage());
            return $this->json(['success' => false, 'message' => '暂时无法提交更新，请核对内容后重试。'], 422);
        }

        return $this->json([
            'success' => true,
            'message' => '已提交更新。公开页仍显示当前版本，生成完成后再公开。',
            'version_number' => (int) ($result['version_number'] ?? 0),
        ]);
    }

    public function requestMaterialClaimOtp(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_claim_request', 3, 600)) {
            return $response;
        }

        try {
            $recoveryId = (string) $this->request->post('recovery_id', '');
            $result = $recoveryId !== ''
                ? $this->materialClaim()->requestOtpFromRecovery(
                    $recoveryId,
                    (string) $openid,
                    session_id(),
                    $this->request->ip()
                )
                : $this->materialClaim()->requestOtpFromCheckout(
                    (string) $this->request->post('checkout_id', ''),
                    (string) $openid,
                    session_id(),
                    $this->request->ip()
                );
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::requestMaterialClaimOtp] unavailable: ' . $e->getMessage());
            $result = ['kind' => 'unavailable'];
        }

        if (($result['kind'] ?? '') === 'otp_sent') {
            return $this->json(['success' => true, 'message' => '验证码已发送，请在十分钟内完成认领。']);
        }
        if (($result['kind'] ?? '') === 'sms_unavailable') {
            return $this->json(['success' => false, 'message' => '验证码服务暂未配置，请稍后再试。'], 503);
        }
        return $this->json(['success' => false, 'message' => '暂时无法处理，请核对信息后重试。'], 422);
    }

    public function verifyMaterialClaimOtp(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_claim_verify', 10, 600)) {
            return $response;
        }

        try {
            $recoveryId = (string) $this->request->post('recovery_id', '');
            $result = $recoveryId !== ''
                ? $this->materialClaim()->claimFromRecovery(
                    $recoveryId,
                    (string) $this->request->post('otp', ''),
                    (string) $openid,
                    session_id(),
                    $this->request->ip()
                )
                : $this->materialClaim()->claimFromCheckout(
                    (string) $this->request->post('checkout_id', ''),
                    (string) $this->request->post('otp', ''),
                    (string) $openid,
                    session_id(),
                    $this->request->ip()
                );
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::verifyMaterialClaimOtp] unavailable: ' . $e->getMessage());
            $result = ['kind' => 'unavailable'];
        }

        if (($result['kind'] ?? '') === 'claimed') {
            return $this->json(['success' => true, 'message' => '认领成功，正在刷新我的素材。']);
        }
        return $this->json(['success' => false, 'message' => '暂时无法处理，请核对信息后重试。'], 422);
    }

    public function requestMaterialRecoveryOtp(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_claim_request', 3, 600)) {
            return $response;
        }

        try {
            $this->materialClaim()->requestOtp(
                (string) $this->request->post('order_number', ''),
                (string) $this->request->post('phone', ''),
                (string) $openid,
                session_id(),
                $this->request->ip()
            );
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::requestMaterialRecoveryOtp] unavailable: ' . get_class($e));
        }
        return $this->json(['success' => true, 'message' => '如果信息匹配且订单可找回，原手机号会收到验证码。请在十分钟内验证。']);
    }

    public function verifyMaterialRecoveryOtp(): Response
    {
        $openid = $this->requireMaterialsAuthJson();
        if ($openid instanceof Response) {
            return $openid;
        }
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($response = $this->rateLimit('material_claim_verify', 10, 600)) {
            return $response;
        }

        try {
            $result = $this->materialClaim()->claim(
                (string) $this->request->post('order_number', ''),
                (string) $this->request->post('phone', ''),
                (string) $this->request->post('otp', ''),
                (string) $openid,
                session_id(),
                $this->request->ip()
            );
            if (($result['kind'] ?? '') === 'claimed') {
                return $this->json(['success' => true, 'message' => '已绑定当前微信，正在打开订单。']);
            }
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[AccountController::verifyMaterialRecoveryOtp] unavailable: ' . get_class($e));
        }
        return $this->json(['success' => false, 'message' => '暂时无法找回，请核对订单号、原手机号和验证码，或联系客服。'], 422);
    }

    protected function materialClaim()
    {
        return new PetMaterialClaim();
    }

    protected function petMaterialDelivery()
    {
        return new PetMaterialDelivery();
    }

    protected function petMaterialRefund()
    {
        return new PetMaterialRefund();
    }

    protected function petMaterialClues()
    {
        return new PetMaterialClues();
    }

    private function opaqueIdQuery(string $key): string
    {
        $value = trim((string) $this->request->query($key, ''));
        return ($value !== '' && preg_match('/^[a-f0-9]{32}$/', $value) === 1) ? $value : '';
    }

    /**
     * Compat entry for retired materials list: unique owned delivery, else in-progress list.
     */
    private function materialsEntryLocation(string $openid, string $requestedOrder): string
    {
        $owned = [];
        foreach ($this->petMaterialDelivery()->ownerActiveOutTradeNos($openid) as $outTradeNo) {
            $outTradeNo = trim((string) $outTradeNo);
            if (InputFilter::validateOrderNumber($outTradeNo)) {
                $owned[$outTradeNo] = true;
            }
        }
        if ($requestedOrder !== '' && isset($owned[$requestedOrder])) {
            return '/app/order?n=' . rawurlencode($requestedOrder);
        }
        if (count($owned) === 1) {
            return '/app/order?n=' . rawurlencode((string) array_key_first($owned));
        }

        return '/app/orders?status=in_use';
    }

    /**
     * @param object $delivery
     * @param array<string,mixed> $locator
     * @return array<string,mixed>
     */
    private function runOwnerPublicAction($delivery, array $locator, string $openid): array
    {
        $action = (string) $this->request->post('action', '');
        $shareContact = (string) $this->request->post('share_contact', '') === '1';
        $id = $locator['delivery_id'];
        $version = $locator['version_number'];
        $handlers = [
            'publish' => static function () use ($delivery, $id, $version, $openid, $shareContact): array {
                return $delivery->publishForOwner($id, $version, $openid, $shareContact);
            },
            'reopen' => static function () use ($delivery, $id, $version, $openid, $shareContact): array {
                return $delivery->reopenForOwner($id, $version, $openid, $shareContact);
            },
            'hide_contact' => static function () use ($delivery, $id, $version, $openid): array {
                return $delivery->hidePublicContactForOwner($id, $version, $openid);
            },
            'close' => static function () use ($delivery, $id, $version, $openid): array {
                return $delivery->closePublicForOwner($id, $version, $openid);
            },
            'recovered' => static function () use ($delivery, $id, $version, $openid): array {
                return $delivery->markRecoveredForOwner($id, $version, $openid);
            },
            'withdraw_update' => static function () use ($delivery, $id, $version, $openid): array {
                return $delivery->withdrawPendingUpdateForOwner($id, $version, $openid);
            },
        ];
        if (!isset($handlers[$action])) {
            throw new InvalidArgumentException('pet material public action is invalid');
        }
        return $handlers[$action]();
    }

    protected function accountTerminationLifecycle(): AccountTerminationLifecycle
    {
        return new AccountTerminationLifecycle(Database::getInstance());
    }


    public function submitDelete(): Response
    {
        if (!Auth::isLoggedIn()) {
            return $this->json(['success' => false, 'msg' => '未登录'], 401);
        }

        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);

        if ($r = $this->rateLimit('account_delete')) { return $r; }

        $openid = Auth::getCurrentOpenId();
        if (!$openid) {
            return $this->json(['success' => false, 'msg' => '未登录'], 401);
        }

        $termination = $this->accountTerminationLifecycle()->terminate((string) $openid);
        if (!$termination->isTerminated()) {
            $payload = ['success' => false, 'msg' => $termination->message()];
            $presentation = $termination->toPresentation();
            if ($termination->state() === 'blocked') {
                $payload['fix_url'] = $presentation['fix_url'];
                $payload['fix_label'] = $presentation['fix_label'];
            }
            return $this->json($payload, $termination->state() === 'blocked' ? 422 : 500);
        }

        Auth::logout();

        return $this->json(['success' => true, 'msg' => '账号已注销']);
    }

    public function logout(): Response
    {
        CsrfProtection::verifyOrDie();
        Auth::logout();
        if ($this->request->isAjax()) {
            return $this->json([
                'success' => true,
                'msg' => '已退出登录',
                'redirect' => '/app/',
            ]);
        }
        return $this->redirect('/app/');
    }
}

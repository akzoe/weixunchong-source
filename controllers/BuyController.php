<?php

require_once __DIR__ . '/../core/modules/PaymentOperations/CheckoutHandoff.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/CheckoutWindow.php';
require_once __DIR__ . '/../core/modules/PaymentOperations/PaymentReturn.php';
require_once __DIR__ . '/../core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../core/modules/PetMaterialClaim/PetMaterialClaim.php';
require_once __DIR__ . '/../core/modules/AccountPage/AccountPageProjection.php';
require_once __DIR__ . '/../core/modules/Submission/SubmissionService.php';

/**
 * 购卡控制器
 */
class BuyController extends Controller
{
    public function pay(array $params): Response
    {
        unset($params);
        if ($this->request->isPost()) {
            CsrfProtection::verifyOrDie();
            return $this->startPostedCheckout();
        }
        return $this->resumeLegacyCheckout();
    }

    private function startPostedCheckout(): Response
    {
        if ($r = $this->rateLimit('buy_pay')) { return $r; }

        if (!$this->isAgreementConfirmed($this->request->post('agreement_confirmed', ''))) {
            return $this->agreementRequiredError();
        }

        $planType = $this->request->post('plan_type', 'standard');
        $phone = $this->request->post('contact_phone', '');

        if (!InputFilter::validatePhone($phone)) {
            return $this->error('手机号格式不正确');
        }
        if (!is_string($planType) || !ConfigLoader::isValidPlan($planType)) {
            return $this->error('无效的服务套餐类型', 400);
        }
        $plan = ConfigLoader::getPurchasePlans()[$planType] ?? null;
        if ($plan === null) {
            return $this->error('该工具包暂不可购买。请返回首页重新选择，已有订单可从「我的订单」查看。', 409);
        }
        $amount = (float) ($plan['price'] ?? 0);
        $openid = (string) (Auth::getCurrentOpenId() ?? '');
        $handoff = new CheckoutHandoff();
        $boundOrderNumber = HomePrefillService::restoreOrderNumber();
        $orderNumber = null;
        if ($boundOrderNumber !== '' && $handoff->paymentInFlight($boundOrderNumber)) {
            return $this->errorPage(409, '付款结果正在确认',
                '请勿重复付款。请返回支付应用核对，或稍后刷新页面确认。',
                '请保留收银台链接，稍后刷新付款结果；仍未确认可联系售后核对。');
        }
        if ($boundOrderNumber !== '' && $openid !== '') {
            $orderNumber = $handoff->reusablePendingPayOrderNumber($boundOrderNumber, $openid, $phone, $planType);
            if ($orderNumber === null) {
                // 绑定订单已不可复用（过期/已付/字段被本次提交改动）——字段不一致时
                // 超驰取消旧未付单，保证同一属主至多一笔可支付单且不撞 intent 断言。
                $handoff->supersedePendingPayOrder($boundOrderNumber, $openid);
                HomePrefillService::clearRestoreOrderNumber();
            }
        }
        if ($orderNumber === null) {
            $orderNumber = VoucherService::generateOrderNumber();
        }

        HomePrefillService::store($this->request);

        // 自动核销参数
        $autoUseRaw = $this->request->post('auto_use', '');
        $autoUse = in_array(strtolower(trim((string)$autoUseRaw)), ['1', 'true', 'on', 'yes'], true) ? 1 : 0;
        $autoPublicAuthorized = $this->isAgreementConfirmed($this->request->post('auto_public_authorized', ''));
        $speciesRaw = strtoupper(trim((string)$this->request->post('species', '')));
        $species = in_array($speciesRaw, ['CAT', 'DOG'], true) ? $speciesRaw : '';

        $checkoutExtras = [];
        $summary = HomePrefillService::getRaw();
        if (is_array($summary)) {
            $checkoutExtras['summary'] = $summary;
        }
        if ($autoPublicAuthorized) {
            $checkoutExtras['auto_public_authorized'] = '1';
        }
        if ($autoUse) {
            $checkoutExtras['auto_use'] = '1';
            if ($species !== '') {
                $checkoutExtras['species'] = $species;
            }
        }

        // #412 复投复用：同一订单号时把已立订单行的表单载荷刷新为本次提交
        // （非身份字段改动随新提交生效；phone/plan 一致才走到这里）。
        if ($openid !== '' && $orderNumber === $boundOrderNumber) {
            SubmissionService::refreshPendingPayOrder(
                $openid,
                $orderNumber,
                $phone,
                $planType,
                is_array($summary) ? $summary : [],
                $species
            );
        }

        // #410 提交即立单：新订单号先立待支付订单行，再发收银台。
        // 顺序不可换——先发收银台再立单会在立单失败时留下无订单的支付会话；
        // 先立单后失败则留下一笔可从「我的订单」续付的待支付订单（可恢复）。
        // 匿名（无 openid）不立行：无可归属主体，订单仍在核销/领取环节物化。
        if ($openid !== '' && $orderNumber !== $boundOrderNumber) {
            try {
                SubmissionService::createPendingPayOrder(
                    $openid,
                    $orderNumber,
                    $phone,
                    $planType,
                    is_array($summary) ? $summary : [],
                    $species
                );
            } catch (Throwable $e) {
                Logger::channel('payment')->error(
                    '[BuyController] pending order create failed: ' . $e->getMessage()
                );
                return $this->error('订单创建失败，请稍后重试', 503);
            }
        }

        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, $amount, $planType, $checkoutExtras);
        if ($checkoutId === '') {
            return $this->error('支付请求创建失败，请稍后重试', 503);
        }

        // #412：把本笔订单号绑进恢复会话，回退复投经 reusablePendingPayOrderNumber 复用。
        if (is_array($summary)) {
            HomePrefillService::restoreThisOrder($summary, $orderNumber);
        }

        // 付款前 preview 中转页废弃（owner 决策 2026-05-02）—— 朋友圈广告
        // 预览改为付款后在订单详情页查看（/wxpreview/{order_number}）。
        // /buy/preview 路由 + preview()/previewConfirm() 方法保留为死代码，
        // 未来可恢复 Try-Before-Buy 路线（重新启用入口即可）。
        return $this->redirect('/app/payment/checkout?' . http_build_query(['checkout_id' => $checkoutId]));
    }

    private function resumeLegacyCheckout(): Response
    {
        $queryParams = $this->request->query();
        if (isset($queryParams['payment_method']) && !isset($queryParams['method'])) {
            $queryParams['method'] = CheckoutHandoff::normalizeLegacyPaymentMethod(
                $queryParams['payment_method'],
                $this->request
            );
        }

        $orderNumber = trim((string) ($queryParams['order_number'] ?? ''));
        $planType = (string) ($queryParams['plan_type'] ?? '');
        $phone = trim((string) ($queryParams['phone'] ?? ''));
        $agreementToken = trim((string) ($queryParams['agreement_token'] ?? ''));

        // #411/#409：已登录属主的续付与收银台共用同一 resolve 口径——旧链接里
        // 失效的 agreement_token / 套餐参数不再把属主订单甩进 404。
        $openid = (string) (Auth::getCurrentOpenId() ?? '');
        if ($openid !== '' && InputFilter::validateOrderNumber($orderNumber)) {
            $resumeResult = (new CheckoutHandoff())->resumeOrder(
                $orderNumber,
                $openid,
                $planType,
                (string) ($queryParams['method'] ?? '')
            );
            if ($resumeResult !== null) {
                return $this->respondHandoff($resumeResult);
            }
        }

        if (
            $orderNumber === '' ||
            $phone === '' ||
            !InputFilter::validateOrderNumber($orderNumber) ||
            !InputFilter::validatePhone($phone)
        ) {
            return $this->checkoutSessionExpiredPage($orderNumber);
        }

        if (!ConfigLoader::isValidPlan($planType)) {
            return $this->checkoutSessionExpiredPage($orderNumber);
        }
        $plan = ConfigLoader::getPlans($planType);
        $amount = (float) ($plan['price'] ?? 0);

        if (!CheckoutGuard::verify($orderNumber, $agreementToken, $phone, $amount)) {
            return $this->checkoutSessionExpiredPage($orderNumber);
        }

        $checkoutId = CheckoutGuard::issueCheckout($orderNumber, $phone, $amount, $planType, [
            'method' => (string) ($queryParams['method'] ?? ''),
            'auto_use' => (string) ($queryParams['auto_use'] ?? ''),
            'auto_public_authorized' => (string) ($queryParams['auto_public_authorized'] ?? ''),
            'species' => (string) ($queryParams['species'] ?? ''),
        ]);
        if ($checkoutId === '') {
            return $this->checkoutSessionExpiredPage($orderNumber);
        }
        return $this->redirect('/app/payment/checkout?' . http_build_query(['checkout_id' => $checkoutId]));
    }

    /**
     * 把 CheckoutHandoffResult 适配成 HTTP Response（仅本控制器用到的两类）。
     */
    private function respondHandoff(CheckoutHandoffResult $result): Response
    {
        if ($result->kind === CheckoutHandoffResult::REDIRECT) {
            return $this->redirect($result->location, $result->status);
        }
        if (!empty($result->data['closed'])) {
            return $this->closedOrderPage();
        }
        return $this->errorPage($result->status, '', '', $result->message);
    }

    /**
     * 收银会话失效友好页（取代 GET /buy 失败时静默 redirect 回首页）。
     * checkout_id 过期 / 参数缺失 / 校验失败时，给出"会话已过期 + 回首页重下单"提示，
     * 而非把用户无声甩回首页（用户旅程审计 P1：静默驱逐链）。
     */
    private function checkoutSessionExpiredPage(string $orderNumber = ''): Response
    {
        // #411：属主订单存在但已不可续付时给「已关闭 + 重新购买」落点页；
        // 查无此单（含非属主）保持 404，不借落点泄露订单存在性。
        if (InputFilter::validateOrderNumber($orderNumber)) {
            $openid = (string) (Auth::getCurrentOpenId() ?? '');
            if ($openid !== '' && (new CheckoutHandoff())->closedOrderExists($orderNumber, $openid)) {
                return $this->closedOrderPage();
            }
        }
        return $this->errorPage(
            404,
            '没有进行中的订单',
            '支付会话可能已过期或链接有误，请回首页重新发起下单。'
        );
    }

    private function closedOrderPage(): Response
    {
        return (new Response())->html(View::renderPartial('error/404', [
            'title' => '订单已关闭',
            'desc' => '该订单因超时未支付已关闭。',
            'note' => '订单未支付，不会产生扣款。如需购买，请重新提交。',
            'errorCode' => '410',
            'trackPage' => 'order-closed',
            'primaryActionUrl' => '/app/',
            'primaryActionLabel' => '重新购买',
            'secondaryActionUrl' => '/app/orders',
            'secondaryActionLabel' => '查看我的订单',
        ]), 410);
    }

    /**
     * 支付结果枢纽：待交付与匿名领取渲染结果页，已绑定凭证进入后续业务页。
     *   - voucher 尚未落库 → checkout proof 保护的处理中页
     *   - 匿名 voucher → 微信绑定页
     *   - pending 卡券 → 待使用列表（发布已删除，仅退款）；其余 → 订单详情或列表
     */
    public function successPage(array $params): Response
    {
        unset($params);
        $voucherCode = trim((string) ($this->request->query('voucher_code') ?? ''));
        $checkoutId = trim((string) ($this->request->query('checkout_id') ?? ''));
        $orderNumber = trim((string) (
            $this->request->query('order_number')
            ?? $this->request->query('out_trade_no')
            ?? ''
        ));

        $resolved = $this->resolveSuccessCheckout($checkoutId, $orderNumber);
        if ($resolved['error'] instanceof Response) {
            return $resolved['error'];
        }
        $checkout = $resolved['checkout'];
        $managedClaimCheckout = $resolved['managed_claim'];
        $orderNumber = $resolved['order_number'];

        $delivery = ['kind' => 'unmanaged'];
        if (is_array($checkout)) {
            $delivery = $this->petMaterialDelivery()
                ->loadPaymentReturnProjection($orderNumber);
        }
        if (($delivery['kind'] ?? '') === 'managed') {
            if ($managedClaimCheckout && (string) ($delivery['status'] ?? '') === PetMaterialDelivery::AWAITING_PAYMENT) {
                return $this->paymentRecoveryError(
                    '正在确认付款结果',
                    '请稍后从支付页面返回查看付款结果。'
                );
            }
            return $this->renderPetMaterialDeliverySuccess(
                (string) ($delivery['status'] ?? ''),
                $checkoutId,
                $orderNumber
            );
        }

        $result = $this->paymentReturn()->resolve(
            $voucherCode,
            $orderNumber,
            (string) ($_SESSION['OPENID'] ?? '')
        );

        if ($result['kind'] === 'processing') {
            if (!is_array($checkout)) {
                return $this->paymentRecoveryError(
                    '请从原支付页面进入',
                    '请返回原支付页面查看本次付款结果。'
                );
            }
            return $this->renderProcessingSuccess(
                (string) $result['order_number'],
                $checkoutId
            );
        }
        if ($result['kind'] === 'anonymous') {
            return $this->renderAnonymousSuccess(
                $result['voucher'],
                (string) $result['claim_token'],
                (bool) $result['can_request_claim_token'],
                $checkoutId
            );
        }
        if ($result['kind'] === 'redirect') {
            return $this->redirect((string) $result['location']);
        }

        Logger::channel('payment')->warning(
            '[BuyController::successPage] 支付回跳被拒绝: order='
            . LogSanitizer::orderNumber($orderNumber)
            . ', reason=' . (string) ($result['reason'] ?? 'unknown')
        );
        return $this->paymentRecoveryError(
            (string) ($result['title'] ?? '暂时无法确认支付结果'),
            (string) ($result['description'] ?? '请返回首页重新进入。')
        );
    }

    public function paymentRecovery(array $params): Response
    {
        unset($params);
        $recoveryId = trim((string) ($this->request->query('recovery_id') ?? ''));
        $result = $this->paymentReturn()->legacyRecovery($recoveryId);
        $kind = (string) ($result['kind'] ?? '');
        if (!in_array($kind, ['processing', 'needs_manual_review'], true)) {
            return $this->paymentRecoveryError(
                '恢复入口不可用',
                '请返回首页；如需核对，请在原支付页面重新进入。'
            );
        }

        $needsManualReview = $kind === 'needs_manual_review';
        return $this->view('pages/buy/success', [
            'pageTitle' => '付款结果 - 微寻宠',
            'noindex' => true,
            'isPaymentRecovery' => true,
            'isProcessing' => !$needsManualReview,
            'recoveryTitle' => $needsManualReview ? '订单需要人工核验' : '订单正在处理中',
            'recoveryMessage' => $needsManualReview
                ? '凭证暂时未能生成。付款结果只以支付渠道异步通知为准，请勿重复付款。'
                : '订单仍在处理中。请保留本页，稍后重新打开查看结果；请勿重复付款。',
            'orderNumber' => $needsManualReview ? (string) ($result['order_number'] ?? '') : '',
            'supportItems' => $needsManualReview ? AccountPageProjection::customerSupportItems() : [],
        ])->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store');
    }

    protected function paymentRecoveryError(string $title, string $desc): Response
    {
        // 匿名回跳没有 OpenID，订单列表会再次要求登录，故只对已登录会话给出第二入口
        $loggedIn = trim((string) ($_SESSION['OPENID'] ?? '')) !== '';
        return $this->viewBare('error/403', [
            'pageTitle' => $title . ' - 微寻宠',
            'title' => $title,
            'desc' => $desc,
            'message' => '请勿重复付款；返回首页不会触发新的扣款。',
            'primaryActionUrl' => '/app/',
            'primaryActionLabel' => '返回首页',
            'secondaryActionUrl' => $loggedIn ? '/app/orders' : '',
            'secondaryActionLabel' => '查看我的订单',
        ])->status(403);
    }

    protected function renderPetMaterialDeliverySuccess(string $status, string $checkoutId, string $orderNumber = ''): Response
    {
        $copy = $this->petMaterialDeliverySuccessCopy($status);
        $canIssueClaimRecovery = $copy['paid'] && $status !== PetMaterialDelivery::REFUNDED;
        $receiptOrder = $canIssueClaimRecovery && InputFilter::validateOrderNumber($orderNumber) ? $orderNumber : '';
        $deliveryWorkspaceUrl = '/app/';
        $deliveryWorkspaceLabel = '返回首页';
        if ($canIssueClaimRecovery) {
            if ($receiptOrder !== '') {
                $deliveryWorkspaceUrl = '/app/order?n=' . rawurlencode($orderNumber);
                $deliveryWorkspaceLabel = '查看订单详情';
            } else {
                $deliveryWorkspaceUrl = '/app/orders?status=in_use';
                $deliveryWorkspaceLabel = '查看进行中订单';
            }
        } elseif (!$copy['paid'] && $checkoutId !== '') {
            $deliveryWorkspaceUrl = '/app/buy/success?' . http_build_query(['checkout_id' => $checkoutId]);
            $deliveryWorkspaceLabel = '刷新查看结果';
        }
        if ($canIssueClaimRecovery) {
            try {
                $claimRecovery = $this->petMaterialClaim()->issueRecoveryFromCheckout($checkoutId);
                if ($claimRecovery !== '') {
                    $deliveryWorkspaceUrl = '/app/user/materials?' . http_build_query(['claim_recovery' => $claimRecovery]);
                    $deliveryWorkspaceLabel = '前往领取素材';
                }
            } catch (Throwable $e) {
                Logger::channel('payment')->warning('[BuyController::renderPetMaterialDeliverySuccess] claim recovery unavailable: ' . $e->getMessage());
            }
        }

        return $this->view('pages/buy/success', [
            'pageTitle' => $copy['headline'] . ' - 微寻宠',
            'noindex' => true,
            'deliveryMode' => true,
            'orderNumber' => $receiptOrder,
            'supportItems' => $canIssueClaimRecovery ? AccountPageProjection::customerSupportItems() : [],
            'deliveryHeadline' => $copy['headline'],
            'deliveryDescription' => $copy['description'],
            'deliveryWorkspaceUrl' => $deliveryWorkspaceUrl,
            'deliveryWorkspaceLabel' => $deliveryWorkspaceLabel,
            'deliveryRefunded' => $status === PetMaterialDelivery::REFUNDED,
        ])->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** @return array{headline:string,description:string,paid:bool} */
    private function petMaterialDeliverySuccessCopy(string $status): array
    {
        $paid = $status !== PetMaterialDelivery::AWAITING_PAYMENT;
        $headline = $paid ? '付款成功' : '正在确认付款结果';
        $description = $paid
            ? '寻宠素材正在生成，请稍后在微信里的「我的」查看。'
            : '请勿重复付款，付款确认后会开始生成寻宠素材。';
        if ($status === PetMaterialDelivery::REFUNDED) {
            return [
                'headline' => '退款已完成',
                'description' => '退款已完成，寻宠素材访问已关闭。',
                'paid' => $paid,
            ];
        }
        $ready = '寻宠素材已生成，请在微信里的「我的」查看订单。';
        $readyPrivate = '素材已生成但未公开，请在「我的」里打开素材页点「公开此版本」。';
        $hidden = '寻宠素材仍可在微信里的「我的」查看，公开联系人已隐藏。';
        $byStatus = [
            PetMaterialDelivery::READY_PRIVATE => $readyPrivate,
            PetMaterialDelivery::PUBLIC => $ready,
            PetMaterialDelivery::GENERATION_FAILED => '付款已确认，素材生成暂时失败。可在微信里的「我的」催促加急。',
            PetMaterialDelivery::RECOVERED => '付款已确认，寻宠已找回，公开联系人已停止展示。',
            PetMaterialDelivery::CLOSED => '付款已确认，素材交付已关闭。',
            PetMaterialDelivery::CONTACT_HIDDEN => $hidden,
            PetMaterialDelivery::EXPIRED => $hidden,
        ];
        if (isset($byStatus[$status])) {
            $description = $byStatus[$status];
        }
        return [
            'headline' => $headline,
            'description' => $description,
            'paid' => $paid,
        ];
    }

    private function renderProcessingSuccess(string $orderNumber, string $checkoutId): Response
    {
        return $this->view('pages/buy/success', [
            'pageTitle'    => '付款处理中 - 微寻宠',
            'noindex'      => true,
            'orderNumber'  => $orderNumber,
            'checkoutId'   => $checkoutId,
            'voucherCode'  => '',
            'price'        => 0.0,
            'planName'     => '',
            'claimUrl'     => '',
            'canRequestClaimToken' => false,
            'legacyRecoveryId' => $this->paymentReturn()->issueLegacyFailureRecoverySeed($checkoutId),
            'isProcessing' => true,
            'extraJs'      => ['weui/js/qrcode.js', 'js/pages/buy-success.js'],
        ]);
    }

    protected function canRenderProcessingSuccess(string $orderNumber): bool
    {
        return InputFilter::validateOrderNumber($orderNumber)
            && CheckoutGuard::getPhone($orderNumber) !== '';
    }

    /**
     * 交付状态轮询（处理中页专用，只读）GET /buy/claim-status
     * 三态：ready（voucher 已落库）/ failed（补偿队列终态失败）/ pending（其余处理中）。
     * 防护与处理中页同款：订单号格式 + CheckoutGuard phone proof，无主体访问 403。
     */
    public function claimStatus(array $params): Response
    {
        unset($params);
        if ($r = $this->rateLimit('buy_claim_status', 30, 60)) {
            return $r;
        }

        $checkoutId = trim((string) ($this->request->query('checkout_id') ?? ''));
        $recoveryId = trim((string) ($this->request->query('recovery_id') ?? ''));
        $orderNumber = trim((string) ($this->request->query('order_number') ?? ''));
        $checkout = null;
        if ($checkoutId !== '') {
            $checkout = $this->liveCheckoutRow($checkoutId);
            if (!is_array($checkout) && $recoveryId === '') {
                return $this->claimStatusForbidden();
            }
            if (is_array($checkout)) {
                $orderNumber = trim((string) ($checkout['order_number'] ?? ''));
            }
        }
        if ($checkout === null && $recoveryId === '') {
            return $this->claimStatusForbidden();
        }
        if ($checkout !== null && (!InputFilter::validateOrderNumber($orderNumber) || !$this->canRenderProcessingSuccess($orderNumber))) {
            return $this->claimStatusForbidden();
        }

        if ($checkout !== null) {
            $delivery = $this->petMaterialDelivery()->loadPaymentReturnProjection($orderNumber);
            if (($delivery['kind'] ?? '') === 'managed') {
                return $this->json([
                    'success' => false,
                    'message' => '该订单不需要领取凭证，请在微信里的「我的」查看。',
                ], 410);
            }
        }

        $legacyStatus = $this->paymentReturn()->legacyClaimStatus($checkoutId, $recoveryId);
        return $this->legacyClaimStatusResponse($legacyStatus);
    }

    /** @param array<string,mixed> $legacyStatus */
    private function legacyClaimStatusResponse(array $legacyStatus): Response
    {
        if (($legacyStatus['kind'] ?? '') === 'ready') {
            return $this->json(['success' => true, 'state' => 'ready']);
        }
        if (($legacyStatus['kind'] ?? '') === 'failed') {
            return $this->json([
                'success' => true,
                'state' => 'failed',
                'recoveryUrl' => '/app/buy/payment-recovery?' . http_build_query([
                    'recovery_id' => (string) ($legacyStatus['recovery_id'] ?? ''),
                ]),
            ]);
        }
        if (($legacyStatus['kind'] ?? '') === 'pending') {
            return $this->json(['success' => true, 'state' => 'pending']);
        }
        return $this->claimStatusForbidden();
    }

    private function claimStatusForbidden(): Response
    {
        $dest = strtolower((string) $this->request->header('Sec-Fetch-Dest', ''));
        if (in_array($dest, ['document', 'iframe'], true)) {
            return $this->paymentRecoveryError(
                '请从原支付页面进入',
                '请返回原支付页面查看本次付款结果。'
            );
        }

        return $this->json(['success' => false, 'message' => '请从原支付页面查看'], 403);
    }

    public function claimToken(array $params): Response
    {
        unset($params);
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($r = $this->rateLimit('buy_claim_token', 20, 60)) {
            return $r;
        }

        $checkoutId = trim((string) $this->request->post('checkout_id', ''));
        $orderNumber = trim((string) $this->request->post('order_number', ''));
        $checkout = null;
        if ($checkoutId !== '') {
            $checkout = $this->liveCheckoutRow($checkoutId);
            if (!is_array($checkout)) {
                return $this->json(['success' => false, 'message' => '请从原支付页面查看'], 403);
            }
            $orderNumber = trim((string) ($checkout['order_number'] ?? ''));
        }

        if (!$this->canRenderProcessingSuccess($orderNumber)) {
            return $this->json(['success' => false, 'message' => '请从原支付页面查看'], 403);
        }

        $delivery = $this->petMaterialDelivery()->loadPaymentReturnProjection($orderNumber);
        if (($delivery['kind'] ?? '') === 'managed') {
            return $this->json([
                'success' => false,
                'message' => '该订单不需要领取凭证，请在微信里的「我的」查看。',
            ], 410);
        }

        $result = $this->paymentReturn()->issueClaim(
            (string) $this->request->post('voucher_code', ''),
            $orderNumber
        );
        if ($result['kind'] !== 'claim') {
            return $this->json(
                ['success' => false, 'message' => (string) $result['message']],
                (int) $result['status']
            );
        }

        return $this->json(['success' => true, 'claimUrl' => (string) $result['claim_url']]);
    }

    /**
     * H5 匿名用户（无 wechat openid）的支付成功页。展示订单基本信息 +
     * 渲染 claim 链接二维码：用户在微信内扫码完成 OAuth → 自动把 voucher 与
     * 同订单 wx_submitted_info 绑定到该 OpenID（取代旧短信/手机号绑定流程）。
     */
    private function renderAnonymousSuccess(
        array $voucher,
        ?string $claimToken = null,
        bool $canRequestClaimToken = false,
        string $checkoutId = ''
    ): Response
    {
        $plans = ConfigLoader::getPlans();
        $planKey = (string) ($voucher['plan_type'] ?? '');
        $planName = isset($plans[$planKey]['name']) ? (string) $plans[$planKey]['name'] : $planKey;

        $voucherCode = (string) ($voucher['voucher_code'] ?? '');
        $claimUrl = '';
        if ($claimToken !== null && $claimToken !== '' && $voucherCode !== '') {
            require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';
            $claimUrl = VoucherClaimService::buildClaimUrl($voucherCode, $claimToken);
        }

        return $this->view('pages/buy/success', [
            'pageTitle'    => '付款成功 - 微寻宠',
            'noindex'      => true,
            'voucherCode'  => $voucherCode,
            'orderNumber'  => (string) ($voucher['out_trade_no'] ?? ''),
            'checkoutId'   => $checkoutId,
            'price'        => (float) ($voucher['price'] ?? 0),
            'planName'     => $planName,
            'claimUrl'     => $claimUrl,
            'canRequestClaimToken' => $canRequestClaimToken,
            'extraJs'      => ['weui/js/qrcode.js', 'js/pages/buy-success.js'],
        ]);
    }

    /**
     * @return array{checkout:?array,managed_claim:bool,order_number:string,error:?Response}
     */
    protected function resolveSuccessCheckout(string $checkoutId, string $orderNumber): array
    {
        if ($checkoutId === '') {
            return [
                'checkout' => null,
                'managed_claim' => false,
                'order_number' => $orderNumber,
                'error' => null,
            ];
        }
        $checkout = CheckoutWindow::liveSessionRow($checkoutId);
        $managedClaimCheckout = false;
        if (!is_array($checkout)) {
            $id = CheckoutId::parse($checkoutId);
            if ($id instanceof CheckoutId) {
                $claim = CheckoutWindow::openForClaim($id);
                $checkout = $claim instanceof ClaimProof ? $claim->toArray() : null;
                $managedClaimCheckout = is_array($checkout);
            }
        }
        if (!is_array($checkout)) {
            return [
                'checkout' => null,
                'managed_claim' => false,
                'order_number' => $orderNumber,
                'error' => $this->paymentRecoveryError(
                    '请从原支付页面进入',
                    '本次支付页面已失效，请返回首页重新进入。'
                ),
            ];
        }
        return [
            'checkout' => $checkout,
            'managed_claim' => $managedClaimCheckout,
            'order_number' => trim((string) ($checkout['order_number'] ?? '')),
            'error' => null,
        ];
    }

    protected function liveCheckoutRow(string $checkoutId): ?array
    {
        return CheckoutWindow::liveSessionRow($checkoutId);
    }

    protected function petMaterialDelivery()
    {
        return new PetMaterialDelivery();
    }

    protected function paymentReturn()
    {
        return new PaymentReturn();
    }

    protected function petMaterialClaim()
    {
        return new PetMaterialClaim();
    }

    private function isAgreementConfirmed($value): bool
    {
        if (is_array($value)) {
            return false;
        }

        $normalized = strtolower(trim((string) $value));
        return in_array($normalized, ['1', 'true', 'on', 'yes'], true);
    }

    private function agreementRequiredError(): Response
    {
        return $this->error('请先阅读并同意用户协议、隐私政策和工具使用声明');
    }

    // M3 (2026-05-03): 删除 preview() / previewConfirm() / extractDistrict()
    //   废弃决策 owner 2026-05-02：朋友圈预览改为付款后在订单详情页查看（/wxpreview/{order_number}）。
    //   配套删除：config/routes/buy.php 的 /buy/preview + /buy/preview/confirm 路由、
    //   tests/integration/BuyControllerPreviewTest.php、views/pages/buy/preview.php。
    //   PosterController::extractDistrict 是独立实现（区分逗号分隔与汉字识别），不受影响。
}

<?php

require_once __DIR__ . '/CheckoutHandoffResult.php';
require_once __DIR__ . '/CheckoutGuard.php';
require_once __DIR__ . '/CheckoutWindow.php';
require_once __DIR__ . '/Internal/CheckoutResumeOutcome.php';
require_once __DIR__ . '/Internal/CheckoutResumeService.php';
require_once __DIR__ . '/Internal/CheckoutPageModel.php';
require_once __DIR__ . '/CheckoutContext.php';
require_once __DIR__ . '/PaymentGateway.php';
require_once __DIR__ . '/Internal/DraftRepository.php';
require_once __DIR__ . '/Internal/PaymentGatewayFactory.php';
require_once __DIR__ . '/Internal/PaymentMethodCatalog.php';
require_once __DIR__ . '/../../Request.php';
require_once __DIR__ . '/../../Config.php';
require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/../../EnvDetector.php';
require_once __DIR__ . '/../../helper/ViewHelper.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/Internal/PaymentIntentRepository.php';
require_once __DIR__ . '/../Authentication/Auth.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';
require_once __DIR__ . '/../HomePrefill/HomePrefillService.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';

/**
 * Owns checkout state and provider handoff decisions behind one request/result interface.
 */
class CheckoutHandoff
{
    /**
     * Normalize the legacy buy-entry payment method without exposing the
     * internal catalog to HTTP adapters.
     *
     * @param mixed $value
     */
    public static function normalizeLegacyPaymentMethod($value, Request $request): string
    {
        $context = PaymentMethodCatalog::resolveContext($request->userAgent(), EnvDetector::detect());
        return PaymentMethodCatalog::normalizeLegacyEntry($value, $context);
    }

    public function checkout(Request $request): CheckoutHandoffResult
    {
        $safeMethod = in_array(strtoupper($request->method()), ['GET', 'HEAD'], true);
        $checkoutSession = $this->resolveCheckoutSession($request);
        $checkoutId = $this->extractCheckoutId($request, $checkoutSession);

        // Handle GET request with checkout ID
        $getCheckoutResult = $this->handleGetCheckoutRequest($safeMethod, $checkoutSession, $checkoutId, $request);
        if ($getCheckoutResult !== null) {
            return $getCheckoutResult;
        }

        // Handle awaiting payment state
        $awaitingResult = $this->handleAwaitingPaymentState($checkoutSession, $checkoutId);
        if ($awaitingResult !== null) {
            return $awaitingResult;
        }

        // Process main checkout flow
        return $this->processCheckoutFlow($request, $checkoutSession, $checkoutId, $safeMethod);
    }

    private function extractCheckoutId(Request $request, $checkoutSession): string
    {
        $checkoutId = trim((string) $request->query('checkout_id', ''));
        if ($request->isPost()) {
            $checkoutId = trim((string) $request->post('checkout_id', $checkoutId));
        }
        return $checkoutId;
    }

    private function handleGetCheckoutRequest(bool $safeMethod, $checkoutSession, string $checkoutId, Request $request): ?CheckoutHandoffResult
    {
        if (!$safeMethod || !empty($checkoutSession) || $checkoutId === '') {
            return null;
        }

        $parsed = CheckoutId::parse($checkoutId);
        if ($parsed === null) {
            return CheckoutHandoffResult::error(400, '支付会话已失效，请返回首页重新确认');
        }

        $view = CheckoutWindow::inspectGet($parsed);
        if ($view->kind === BrowserCheckout::FOLLOW) {
            return CheckoutHandoffResult::redirect(
                '/app/payment/checkout?' . http_build_query(['checkout_id' => $view->followId()->value()]),
                303
            );
        }

        if ($view->kind === BrowserCheckout::AWAITING) {
            return CheckoutHandoffResult::error(
                409,
                '付款结果正在确认，请勿重复付款。请返回支付应用核对，或稍后刷新页面确认。'
            );
        }

        if ($view->kind === BrowserCheckout::GRACE) {
            return $this->buildExpiredCheckoutPage($request, $view->graceAccess()->toArray(), $checkoutId);
        }

        return CheckoutHandoffResult::error(400, '支付会话已失效，请返回首页重新确认');
    }

    private function handleAwaitingPaymentState($checkoutSession, string $checkoutId): ?CheckoutHandoffResult
    {
        $pendingId = CheckoutId::parse($checkoutId);
        if (!is_array($checkoutSession) || $checkoutSession === [] || !($pendingId instanceof CheckoutId)) {
            return null;
        }

        if (CheckoutWindow::inspectGet($pendingId)->kind === BrowserCheckout::AWAITING) {
            return CheckoutHandoffResult::error(
                409,
                '付款结果正在确认，请勿重复付款。请返回支付应用核对，或稍后刷新页面确认。',
                $this->recoveryData($checkoutId, '', (float) ($checkoutSession['amount'] ?? 0))
            );
        }

        return null;
    }

    private function processCheckoutFlow(Request $request, $checkoutSession, string $checkoutId, bool $safeMethod): CheckoutHandoffResult
    {
        $input = $this->collectCheckoutInput($request, $checkoutSession);
        $orderNumber = $input['orderNumber'];

        $validationError = $this->validateCheckoutInput($input, $safeMethod);
        if ($validationError !== null) {
            return $validationError;
        }

        $pricing = $this->resolvePricing($checkoutSession, $input['planType']);
        $agreementError = $this->resolveAgreementFailure($request, $input, $pricing['price'], $safeMethod);
        if ($agreementError !== null) {
            return $agreementError;
        }

        $owner = $this->resolvePaymentIntentOwner();
        if ($owner['state'] === 'unavailable') {
            return CheckoutHandoffResult::error(
                503,
                '暂时无法确认当前账号，请稍后重试',
                $this->recoveryData($input['checkoutId'], $input['requestedMethod'], $pricing['price'])
            );
        }

        $draftId = $this->resolveCheckoutDraftId($checkoutSession, $owner['openid']);

        if ($request->isPost() && $input['requestedMethod'] === '') {
            return CheckoutHandoffResult::error(400, '请选择支付方式');
        }

        $selection = $this->computeMethodSelection($request, $input['requestedMethod']);
        $sessionIssuanceResult = $this->handleCheckoutSessionIssuance($request, $input, $selection, $pricing, $draftId, $checkoutSession);
        if ($sessionIssuanceResult !== null) {
            return $sessionIssuanceResult;
        }

        $jsapiOpenid = $this->resolveJsapiOpenidIfNeeded($request, $selection, $orderNumber, $pricing, $input, $draftId);
        if ($jsapiOpenid === null && $request->isPost() && $selection['method'] === 'wechat_jsapi') {
            return CheckoutHandoffResult::error(
                500,
                '微信授权失败，请稍后重试',
                $this->recoveryData($input['checkoutId'], $selection['method'], $pricing['price'])
            );
        }

        $gateway = $this->resolveGatewayBundle(
            $request,
            $selection['method'],
            $orderNumber,
            $pricing['planType'],
            $pricing['price'],
            $pricing['orderName'],
            $input,
            $checkoutSession,
            $draftId,
            $owner['openid'],
            $jsapiOpenid
        );

        if (isset($gateway['error'])) {
            return CheckoutHandoffResult::error(
                (int) ($gateway['status'] ?? 500),
                (string) $gateway['error'],
                $this->recoveryData($input['checkoutId'], $selection['method'], $pricing['price'])
            );
        }

        return $this->projectCheckoutPage(
            $request,
            $orderNumber,
            $pricing['planType'],
            $pricing['price'],
            $pricing['orderName'],
            $input,
            $selection['activeMethod'],
            $checkoutSession,
            $gateway
        );
    }

    /**
     * @return array{planType:string,price:float,orderName:string}
     */
    private function resolvePricing($checkoutSession, string $requestedPlanType): array
    {
        $planType = ConfigLoader::isValidPlan($requestedPlanType) ? $requestedPlanType : 'standard';
        $plans = ConfigLoader::getPlans();
        $plan = $plans[$planType];
        $price = is_numeric($checkoutSession['amount'] ?? null)
            ? (float) $checkoutSession['amount']
            : (float) $plan['price'];
        return [
            'planType' => $planType,
            'price' => $price,
            'orderName' => (string) $plan['name'],
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @param array{method:string,activeMethod:string} $selection
     * @param array{planType:string,price:float,orderName:string} $pricing
     */
    private function handleCheckoutSessionIssuance(Request $request, array &$input, array $selection, array $pricing, ?string $draftId, &$checkoutSession): ?CheckoutHandoffResult
    {
        if (!$request->isPost() || $selection['method'] === 'select' || $input['checkoutId'] !== '') {
            return null;
        }

        $issued = $this->issueCheckoutSession(
            $input,
            $selection['method'],
            $pricing['planType'],
            $pricing['price'],
            $draftId
        );

        if (isset($issued['error'])) {
            return CheckoutHandoffResult::error($issued['status'], $issued['error']);
        }

        $input['checkoutId'] = $issued['checkoutId'];
        $input['agreementToken'] = $issued['agreementToken'];
        $checkoutSession = $issued['checkoutSession'];

        return null;
    }

    /**
     * @param array{method:string,activeMethod:string} $selection
     * @param array{planType:string,price:float,orderName:string} $pricing
     * @param array<string,mixed> $input
     */
    private function resolveJsapiOpenidIfNeeded(Request $request, array $selection, string $orderNumber, array $pricing, array $input, ?string $draftId): ?string
    {
        if (!$request->isPost() || $selection['method'] !== 'wechat_jsapi') {
            return '';
        }

        return $this->resolveWechatJsapiOpenId($this->createCheckoutContext(
            $orderNumber,
            $pricing['planType'],
            $pricing['price'],
            $pricing['orderName'],
            $input,
            $draftId
        ));
    }

    /** @param array<string,mixed> $input */
    private function validateCheckoutInput(array $input, bool $safeMethod): ?CheckoutHandoffResult
    {
        if ($input['phone'] !== '' && !InputFilter::validatePhone($input['phone'])) {
            return CheckoutHandoffResult::error(400, '手机号格式不正确');
        }
        if ($input['orderNumber'] !== '' && !InputFilter::validateOrderNumber($input['orderNumber'])) {
            return CheckoutHandoffResult::error(400, '订单号格式不正确');
        }
        if ($input['orderNumber'] === '') {
            return $safeMethod
                ? CheckoutHandoffResult::redirect('/app/buy')
                : CheckoutHandoffResult::error(400, '订单号不能为空');
        }
        return null;
    }

    /** @param array<string,mixed> $input */
    private function resolveAgreementFailure(Request $request, array $input, float $price, bool $safeMethod): ?CheckoutHandoffResult
    {
        if (CheckoutGuard::verify($input['orderNumber'], $input['agreementToken'], $input['phone'], $price)) {
            return null;
        }
        if ($request->isGet()) {
            $resume = $this->buildResumeResult($input['orderNumber'], $input['planType'], $input['requestedMethod']);
            if ($resume !== null) {
                return $resume;
            }
        }
        return $safeMethod
            ? CheckoutHandoffResult::redirect('/app/buy')
            : CheckoutHandoffResult::error(403, '请先同意协议并从购买页进入支付');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{checkoutId:string,agreementToken:string,checkoutSession:array<string,mixed>}|array{error:string,status:int}
     */
    private function issueCheckoutSession(array $input, string $method, string $planType, float $price, ?int $draftId): array
    {
        $extras = [
            'method' => $method,
            'auto_use' => $input['autoUse'],
            'auto_public_authorized' => $input['autoPublicAuthorized'] ? '1' : '0',
        ];
        if ($input['species'] !== '') {
            $extras['species'] = $input['species'];
        }
        if ($draftId !== null && $draftId > 0) {
            $extras['draft_id'] = $draftId;
        }
        $summary = HomePrefillService::getRaw();
        if (is_array($summary)) {
            $extras['summary'] = $summary;
        }

        $checkoutId = CheckoutGuard::issueCheckout(
            $input['orderNumber'],
            $input['phone'],
            $price,
            $planType,
            $extras
        );
        $checkoutSession = CheckoutWindow::liveSessionRow($checkoutId) ?? [];
        if ($checkoutId === '' || empty($checkoutSession)) {
            return ['error' => '支付请求创建失败，请稍后重试', 'status' => 503];
        }
        return [
            'checkoutId' => $checkoutId,
            'agreementToken' => (string) ($checkoutSession['agreement_token'] ?? ''),
            'checkoutSession' => $checkoutSession,
        ];
    }

    public function restart(Request $request): CheckoutHandoffResult
    {
        $id = CheckoutId::parse((string) $request->post('checkout_id', ''));
        if ($id === null) {
            return CheckoutHandoffResult::error(
                410,
                '支付会话已失效，请返回首页重新确认服务信息。'
            );
        }

        $decision = CheckoutWindow::resume($id);
        if ($decision->redirectId() !== null) {
            return CheckoutHandoffResult::redirect(
                '/app/payment/checkout?' . http_build_query(['checkout_id' => $decision->redirectId()->value()]),
                303
            );
        }
        if ($decision->isAwaitingConfirmation()) {
            return CheckoutHandoffResult::error(
                409,
                '付款结果正在确认，请勿重复付款。请返回支付应用核对，或稍后刷新页面确认。'
            );
        }

        return CheckoutHandoffResult::error(
            410,
            '支付会话已失效，请返回首页重新确认服务信息。'
        );
    }

    public function invalidCsrf(Request $request): CheckoutHandoffResult
    {
        $checkoutId = trim((string) $request->post('checkout_id', ''));
        if ($checkoutId !== '' && CheckoutWindow::liveSessionRow($checkoutId) !== null) {
            return CheckoutHandoffResult::redirect(
                '/app/payment/checkout?' . http_build_query(['checkout_id' => $checkoutId]),
                303
            );
        }

        return CheckoutHandoffResult::page('error/403', [
            'pageTitle' => '支付页面已过期 - 微寻宠',
            'title' => '支付页面已过期',
            'desc' => '请返回首页重新确认服务信息和支付方式。',
            'message' => '刚才的付款结果尚未确认。请核对支付应用，稍后重新进入服务入口确认。',
            'primaryActionUrl' => '/app/',
            'primaryActionLabel' => '返回首页',
            'secondaryActionUrl' => '',
        ], 403);
    }

    protected function generateOrderNumber(): string
    {
        return VoucherService::generateOrderNumber();
    }

    public function reusablePendingPayOrderNumber(
        string $orderNumber,
        string $openid,
        string $phone = '',
        string $planType = ''
    ): ?string {
        return (new CheckoutResumeService())->reusablePendingPayOrderNumber($orderNumber, $openid, $phone, $planType);
    }

    /**
     * #411：属主订单存在但已不可续付（已关闭）——区别于「查无此单」，
     * 供旧式 /app/buy 续付链接选择「已关闭」落点页而非裸 404。
     */
    public function closedOrderExists(string $orderNumber, string $openid): bool
    {
        return (new CheckoutResumeService())->closedOrderExists($orderNumber, $openid);
    }

    /**
     * #412：provider 已接手待回执（会话 latch，或未在本会话取消的 wx_payment_intents.created）。
     */
    public function paymentInFlight(string $orderNumber): bool
    {
        return (new CheckoutResumeService())->paymentInFlight($orderNumber);
    }

    /**
     * #412：取消属主的未付待支付订单（字段不一致复投时的超驰动作）。
     */
    public function supersedePendingPayOrder(string $orderNumber, string $openid): bool
    {
        return (new CheckoutResumeService())->supersedePendingPayOrder($orderNumber, $openid);
    }

    /**
     * 旧式 /app/buy?order_number 续付对已登录属主的收口（#411）：与
     * /app/payment/checkout 的续付分支共用同一 resolve → result 映射。
     */
    public function resumeOrder(string $orderNumber, string $openid, string $requestedPlanType, string $method): ?CheckoutHandoffResult
    {
        $outcome = (new CheckoutResumeService())->resolve($orderNumber, $openid, $requestedPlanType, $method);
        return $this->mapResumeOutcome($outcome);
    }

    private function restoreHomePrefillFromCheckout(string $checkoutId): void
    {
        $row = CheckoutWindow::liveSessionRow($checkoutId);
        if (!is_array($row) || $row === []) {
            return;
        }

        $summary = is_array($row['summary'] ?? null) ? $row['summary'] : [];
        $summary['contact_phone'] = (string) ($row['phone'] ?? '');
        $summary['plan_type'] = (string) ($row['plan_type'] ?? '');
        HomePrefillService::restoreThisOrder($summary, (string) ($row['order_number'] ?? ''));
    }

    /** @return array{checkoutId:string,method:string,methodLabel:string,amount:float} */
    private function recoveryData(string $checkoutId, string $method, float $amount): array
    {
        return [
            'checkoutId' => $checkoutId,
            'method' => $method,
            'methodLabel' => PaymentMethodCatalog::labelFor($method),
            'amount' => $amount,
        ];
    }

    private function buildResumeResult(
        string $orderNumber,
        string $requestedPlanType,
        string $method
    ): ?CheckoutHandoffResult {
        $openid = $this->getAuthenticatedOpenId();
        if ($openid === null || $openid === '') {
            return null;
        }

        $outcome = $this->resolveResumeOutcome($orderNumber, $openid, $requestedPlanType, $method);
        return $this->mapResumeOutcome($outcome);
    }

    private function mapResumeOutcome(?CheckoutResumeOutcome $outcome): ?CheckoutHandoffResult
    {
        if ($outcome === null) {
            return null;
        }
        if ($outcome->isPaid()) {
            return CheckoutHandoffResult::redirect('/app/orders');
        }
        if ($outcome->kind === CheckoutResumeOutcome::CLOSED) {
            // #411：属主已关闭订单给明确落点页，不再静默甩回首页或裸 404。
            return CheckoutHandoffResult::error(
                410,
                '订单因超时未支付已关闭，如需购买请重新提交。',
                ['closed' => true]
            );
        }
        if ($outcome->kind === CheckoutResumeOutcome::PENDING_CONFIRMATION) {
            return CheckoutHandoffResult::error(
                409,
                '付款结果正在确认，请勿重复付款。请返回支付应用核对，或稍后刷新页面确认。'
            );
        }

        $this->restoreHomePrefillFromCheckout($outcome->checkoutId);

        $query = ['checkout_id' => $outcome->checkoutId];
        if ($outcome->method !== '') {
            $query['method'] = $outcome->method;
        }
        return CheckoutHandoffResult::redirect('/app/payment/checkout?' . http_build_query($query));
    }

    protected function resolveResumeOutcome(
        string $orderNumber,
        string $openid,
        string $requestedPlanType,
        string $method
    ): ?CheckoutResumeOutcome {
        return (new CheckoutResumeService())->resolve($orderNumber, $openid, $requestedPlanType, $method);
    }

    /** @param array<string,mixed> $checkoutSession */
    private function buildExpiredCheckoutPage(
        Request $request,
        array $checkoutSession,
        string $checkoutId
    ): CheckoutHandoffResult {
        $orderNumber = (string) ($checkoutSession['order_number'] ?? '');
        $planType = (string) ($checkoutSession['plan_type'] ?? 'standard');
        if (
            $orderNumber === ''
            || !InputFilter::validateOrderNumber($orderNumber)
            || !ConfigLoader::isValidPlan($planType)
        ) {
            return CheckoutHandoffResult::redirect('/app/buy');
        }

        $plan = ConfigLoader::getPlans($planType);
        $input = [
            'phone' => (string) ($checkoutSession['phone'] ?? ''),
            'agreementToken' => (string) ($checkoutSession['agreement_token'] ?? ''),
            'checkoutId' => $checkoutId,
            'autoUse' => (int) ($checkoutSession['auto_use'] ?? 0),
            'autoPublicAuthorized' => self::sessionAllowsPublication($checkoutSession),
            'species' => (string) ($checkoutSession['species'] ?? ''),
        ];
        $gateway = ['type' => '', 'payload' => [], 'open' => false, 'extraJs' => [], 'theme' => 'wechat'];
        $activeMethod = PaymentMethodCatalog::normalize(
            $request->query('method'),
            $this->resolveSelectContext($request)
        );

        return $this->projectCheckoutPage(
            $request,
            $orderNumber,
            $planType,
            (float) ($plan['price'] ?? 0),
            (string) ($plan['name'] ?? '寻宠服务'),
            $input,
            $activeMethod,
            $checkoutSession,
            $gateway
        );
    }

    /**
     * @param array{phone:string,agreementToken:string,checkoutId:string,autoUse:int,species:string} $input
     * @param array<string,mixed> $checkoutSession
     * @param array<string,mixed> $gateway
     */
    private function projectCheckoutPage(
        Request $request,
        string $orderNumber,
        string $planType,
        float $price,
        string $orderName,
        array $input,
        string $activeMethod,
        array $checkoutSession,
        array $gateway
    ): CheckoutHandoffResult {
        $context = $this->resolveSelectContext($request);
        $methods = PaymentMethodCatalog::methodsFor($context);
        $gatewayType = (string) ($gateway['type'] ?? '');
        $remainingSeconds = CheckoutGuard::remainingSeconds($orderNumber);
        $expiresAt = (int) ($checkoutSession['expires_at'] ?? 0);
        if ($expiresAt <= 0 && $remainingSeconds > 0) {
            $expiresAt = time() + $remainingSeconds;
        }

        $facts = new CheckoutPageFacts(
            $context,
            $orderNumber,
            $planType,
            $price,
            $orderName,
            (string) ($input['phone'] ?? ''),
            (string) ($input['agreementToken'] ?? ''),
            (string) ($input['checkoutId'] ?? ''),
            (int) ($input['autoUse'] ?? 0),
            (string) ($input['species'] ?? ''),
            $activeMethod,
            $methods,
            PaymentMethodCatalog::contextHint($context),
            PaymentMethodCatalog::gatewayTitleFor($gatewayType),
            PaymentMethodCatalog::defaultKey($context, $methods, $activeMethod),
            $remainingSeconds,
            $expiresAt,
            $expiresAt > 0 ? $expiresAt + CheckoutWindow::restartGraceSeconds() : 0,
            ($checkoutSession['restart_status'] ?? '') === 'created'
                ? '新支付会话已创建，请重新选择支付方式。'
                : '',
            (int) intdiv(CheckoutWindow::payTtlSeconds(), 60),
            Config::getSiteUrl('/app/buy/success?' . http_build_query(['checkout_id' => (string) ($input['checkoutId'] ?? '')])),
            $this->checkoutSummary($planType, $orderName, $price, $input, $checkoutSession),
            $gateway
        );

        return CheckoutHandoffResult::page('pages/payment/checkout', CheckoutPageModel::build($facts));
    }

    /**
     * @param array{phone?:string,autoUse?:int,species?:string} $input
     * @param array<string,mixed> $checkoutSession
     * @return array<string,mixed>
     */
    private function checkoutSummary(
        string $planType,
        string $orderName,
        float $price,
        array $input,
        array $checkoutSession
    ): array {
        $prefill = is_array($checkoutSession['summary'] ?? null)
            ? $checkoutSession['summary']
            : (empty($checkoutSession) ? (HomePrefillService::getRaw() ?? []) : []);
        $plan = ConfigLoader::getPlans($planType);
        $species = strtoupper(trim((string) ($prefill['species'] ?? ($input['species'] ?? ''))));
        if (!in_array($species, ['CAT', 'DOG'], true)) {
            $species = (string) ($input['species'] ?? '');
        }

        $photos = [];
        foreach (is_array($prefill['photos'] ?? null) ? $prefill['photos'] : [] as $url) {
            if (is_scalar($url) && (string) $url !== '') {
                $photos[] = (string) $url;
            }
        }

        $phone = (string) ($input['phone'] ?? '');
        return [
            'planType' => $planType,
            'planName' => $orderName,
            'validDays' => (int) ($plan['days'] ?? 0),
            'publicDays' => PetMaterialDelivery::PUBLIC_DAYS,
            'autoPublicAuthorized' => self::sessionAllowsPublication($checkoutSession),
            'price' => $price,
            'phone' => $phone,
            'maskedPhone' => InputFilter::validatePhone($phone) ? ViewHelper::maskPhone($phone) : '',
            'contactName' => (string) ($prefill['contact_name'] ?? ''),
            'species' => $species,
            'speciesLabel' => $species === 'DOG' ? '狗狗' : ($species === 'CAT' ? '猫咪' : '宠物'),
            'petName' => (string) ($prefill['pet_name'] ?? ''),
            'breed' => (string) ($prefill['breed'] ?? ''),
            'gender' => (string) ($prefill['gender'] ?? ''),
            'color' => (string) ($prefill['color'] ?? ''),
            'size' => (string) ($prefill['size'] ?? ''),
            'lostDate' => (string) ($prefill['lost_date'] ?? ''),
            'lostArea' => View::lostAreaDisplay((string) ($prefill['lost_area'] ?? '')),
            'lostLocation' => (string) ($prefill['lost_location'] ?? ''),
            'description' => (string) ($prefill['description'] ?? ''),
            'photoCount' => count($photos),
            'autoUse' => (int) ($input['autoUse'] ?? 0),
        ];
    }

    /**
     * @param array{phone:string,agreementToken:string,checkoutId:string,autoUse:int,autoPublicAuthorized:bool,species:string} $input
     * @return array{type:string,payload:array<string,mixed>,open:bool,extraJs:array<int,string>,theme:string,error?:string,status?:int}
     */
    private function resolveGatewayBundle(
        Request $request,
        string $method,
        string $orderNumber,
        string $planType,
        float $price,
        string $orderName,
        array $input,
        array $checkoutSession,
        ?int $draftId,
        string $ownerOpenid,
        string $jsapiOpenid
    ): array {
        $bundle = ['type' => '', 'payload' => [], 'open' => false, 'extraJs' => [], 'theme' => 'wechat'];
        if (!($request->isPost() && $method !== 'select')) {
            return $bundle;
        }

        try {
            $this->assertPetMaterialPrerequisites((array) ($checkoutSession['summary'] ?? []), $input['phone'], $ownerOpenid === '');
        } catch (InvalidArgumentException $error) {
            return $bundle + ['error'=>$error->getMessage(), 'status'=>400];
        } catch (RuntimeException $error) {
            Logger::channel('payment')->warning('[CheckoutHandoff] material admission unavailable: ' . $error->getMessage());
            return $bundle + ['error'=>$error->getMessage(), 'status'=>503];
        }

        // This builds a local signed form; it is not handed to the browser until all persistence gates pass.
        if ($method === 'alipay') {
            $built = $this->buildGatewayPayload(
                $method, $orderNumber, $planType, $price, $orderName, $input, $draftId, $jsapiOpenid
            );
            if (isset($built['error'])) {
                return $bundle + [
                    'error' => (string) $built['error'],
                    'status' => (int) ($built['status'] ?? 500),
                ];
            }
        }

        try {
            $db = Database::getInstance();
            $db->beginTransaction();
            $lockedId = null;
            try {
                if (!$this->recordPaymentIntent(
                    $orderNumber, $method, $price, $planType, $input['phone'], $ownerOpenid, $draftId
                )) {
                    return $bundle + ['error' => '支付请求创建失败，请稍后重试', 'status' => 503];
                }

                if (!$this->createPetMaterialDelivery(
                    $orderNumber, $planType, $input['phone'], $checkoutSession['summary'] ?? null,
                    self::sessionAllowsPublication($checkoutSession), $ownerOpenid
                )) {
                    return $bundle + ['error' => '寻宠资料保存失败，请稍后重试', 'status' => 503];
                }

                $lockedId = $this->lockCheckoutForProvider($input['checkoutId']);
                if ($lockedId === null) {
                    return $bundle + ['error' => '付款结果正在确认，请勿重复付款。请返回支付应用核对，或稍后刷新页面确认。', 'status' => 409];
                }
                $db->commit();
            } catch (DomainException $error) {
                return $bundle + ['error' => '该订单已提交付款，请先核对付款结果，勿重复付款。', 'status' => 409];
            } finally {
                if ($db->inTransaction()) {
                    $db->rollback();
                    if ($lockedId !== null) {
                        CheckoutWindow::releaseProviderLock($lockedId);
                    }
                }
            }
        } catch (Throwable $error) {
            Logger::channel('payment')->error('[CheckoutHandoff] checkout transaction failed: ' . $error->getMessage());
            return $bundle + ['error' => '支付请求创建失败，请稍后重试', 'status' => 503];
        }

        // WeChat may submit the order even if building the gateway response fails.
        if ($method !== 'alipay') {
            $built = $this->buildGatewayPayload(
                $method, $orderNumber, $planType, $price, $orderName, $input, $draftId, $jsapiOpenid
            );
            if (isset($built['error'])) {
                return $bundle + [
                    'error' => (string) $built['error'],
                    'status' => (int) ($built['status'] ?? 500),
                ];
            }
        }

        $bundle['type'] = (string) ($built['type'] ?? '');
        $bundle['payload'] = is_array($built['gateway'] ?? null) ? $built['gateway'] : [];
        $bundle['extraJs'] = is_array($built['extraJs'] ?? null) ? $built['extraJs'] : [];
        $bundle['theme'] = (string) ($built['theme'] ?? 'wechat');
        $bundle['open'] = $bundle['type'] !== '';
        return $bundle;
    }

    /**
     * @param array{phone:string,agreementToken:string,checkoutId:string,autoUse:int,species:string} $input
     * @return array<string,mixed>
     */
    private function buildGatewayPayload(
        string $method,
        string $orderNumber,
        string $planType,
        float $price,
        string $orderName,
        array $input,
        ?int $draftId,
        string $jsapiOpenid = ''
    ): array {
        $context = $this->createCheckoutContext(
            $orderNumber,
            $planType,
            $price,
            $orderName,
            $input,
            $draftId
        );

        if ($method === 'wechat_jsapi') {
            if ($jsapiOpenid === '') {
                return ['error' => '微信授权失败，请稍后重试', 'status' => 500];
            }
            $context->openid = $jsapiOpenid;
        }

        $gateway = $this->createGateway($method);
        return $gateway === null
            ? ['error' => '不支持的支付方式', 'status' => 400]
            : $gateway->build($context);
    }

    /**
     * @param array{phone:string,agreementToken:string,checkoutId:string,autoUse:int,species:string} $input
     */
    private function createCheckoutContext(
        string $orderNumber,
        string $planType,
        float $price,
        string $orderName,
        array $input,
        ?int $draftId
    ): CheckoutContext {
        return new CheckoutContext(
            $orderNumber,
            $planType,
            $price,
            $orderName,
            $input['phone'],
            $input['agreementToken'],
            $input['checkoutId'],
            $input['autoUse'],
            $input['species'],
            $draftId
        );
    }

    protected function createGateway(string $method): ?PaymentGateway
    {
        return PaymentGatewayFactory::create(
            $method,
            $this->createProviderService($method),
            $this->createProviderTransport($method),
            $this->createProviderConfiguration($method)
        );
    }

    protected function createProviderService(string $method): ?object
    {
        unset($method);
        return null;
    }

    protected function createProviderTransport(string $method): ?callable
    {
        unset($method);
        return null;
    }

    /** @return array<string,mixed>|null */
    protected function createProviderConfiguration(string $method): ?array
    {
        unset($method);
        return null;
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        try {
            (new PaymentIntentRepository())->recordIntent(
                $orderNumber,
                $method,
                $price,
                $planType,
                $phone,
                $ownerOpenid,
                $draftId
            );
            return true;
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[CheckoutHandoff] payment intent record failed: ' . $e->getMessage());
            return false;
        }
    }

    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void
    {
        if (EnvConfig::get('ENV', 'production') !== 'testing') {
            PetMaterialDelivery::assertCheckoutPrerequisites($snapshot, $phone, $anonymous);
        }
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        if (!is_array($summary)) {
            return false;
        }

        try {
            $delivery = (new PetMaterialDelivery())->createAwaitingPayment(
                $orderNumber,
                $planType,
                $phone,
                $summary,
                $autoPublicAuthorized,
                $ownerOpenid
            );
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[CheckoutHandoff] pet material delivery snapshot failed: ' . $e->getMessage());
            return false;
        }
        if (!$delivery['created']) {
            throw new DomainException('Payment handoff already recorded for this delivery');
        }
        return true;
    }

    protected function resolveWechatJsapiOpenId(CheckoutContext $context): ?string
    {
        try {
            $params = $context->checkoutId !== ''
                ? ['checkout_id' => $context->checkoutId, 'method' => 'wechat_jsapi']
                : [
                    'order_number' => $context->orderNumber,
                    'plan_type' => $context->planType,
                    'phone' => $context->phone,
                    'method' => 'wechat_jsapi',
                    'agreement_token' => $context->agreementToken,
                    'auto_use' => $context->autoUse,
                    'species' => $context->species,
                ];
            Auth::setRedirectUrl(Config::getSiteUrl('/app/payment/checkout?' . http_build_query($params)));
            return Auth::requireWechatAuth();
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[CheckoutHandoff] jsapi openid resolve failed: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array<string,mixed> */
    private function resolveCheckoutSession(Request $request): array
    {
        $checkoutId = trim((string) $request->query('checkout_id', ''));
        if ($request->isPost()) {
            $posted = $request->post('checkout_id', null);
            if ($posted !== null) {
                $checkoutId = trim((string) $posted);
            }
        }
        $entry = CheckoutWindow::liveSessionRow($checkoutId);
        return is_array($entry) ? $entry : [];
    }

    private function lockCheckoutForProvider(string $checkoutId): ?CheckoutId
    {
        $id = CheckoutId::parse($checkoutId);
        return $id !== null && CheckoutWindow::lockForProvider($id) ? $id : null;
    }

    /**
     * Browser wait cancellation is not evidence that a provider order is unpaid.
     * Only a local window with no uncertain durable intent may be unlocked.
     */
    public function abortUnconfirmedAttempt(Request $request): bool
    {
        $id = CheckoutId::parse((string) $request->post('checkout_id', ''));
        if ($id === null) {
            return false;
        }
        $orderNumber = CheckoutWindow::orderNumberFor($id);
        if ($orderNumber !== '' && (new CheckoutResumeService())->providerOutcomePending($orderNumber)) {
            // Exit the browser wait without changing channel truth or its latch.
            return true;
        }
        $released = CheckoutWindow::releaseProviderLock($id);
        return $orderNumber !== '' || $released;
    }

    /**
     * @param array<string,mixed> $checkoutSession
     * @return array{orderNumber:string,planType:string,phone:string,requestedMethod:string,agreementToken:string,checkoutId:string,autoUse:int,species:string}
     */
    private function collectCheckoutInput(Request $request, array $checkoutSession): array
    {
        $requestedMethod = $this->resolveCheckoutMethod($request);
        if (!$request->isPost() && $requestedMethod === 'select' && isset($checkoutSession['method'])) {
            $requestedMethod = PaymentMethodCatalog::normalizePosted($checkoutSession['method'], $this->resolveSelectContext($request));
        }

        $species = strtoupper(trim((string) $this->checkoutParam($request, 'species', '', $checkoutSession)));
        if (!in_array($species, ['CAT', 'DOG'], true)) {
            $species = '';
        }

        return [
            'orderNumber' => (string) $this->checkoutParam($request, 'order_number', '', $checkoutSession),
            'planType' => (string) $this->checkoutParam($request, 'plan_type', 'standard', $checkoutSession),
            'phone' => (string) $this->checkoutParam($request, 'phone', '', $checkoutSession),
            'requestedMethod' => $requestedMethod,
            'agreementToken' => (string) $this->checkoutParam($request, 'agreement_token', '', $checkoutSession),
            'checkoutId' => (string) ($checkoutSession['checkout_id'] ?? ''),
            'autoUse' => (int) $this->checkoutParam($request, 'auto_use', 0, $checkoutSession),
            'autoPublicAuthorized' => $checkoutSession === [] && $request->isPost()
                ? $this->isTruthy($request->post('auto_public_authorized', '0'))
                : self::sessionAllowsPublication($checkoutSession),
            'species' => $species,
        ];
    }

    private static function sessionAllowsPublication(array $session): bool
    {
        return in_array($session['auto_public_authorized'] ?? null, ['1', 1, true], true);
    }

    /** @param array<string,mixed> $checkoutSession */
    private function checkoutParam(Request $request, string $key, $default, array $checkoutSession)
    {
        if (array_key_exists($key, $checkoutSession)) {
            return $checkoutSession[$key];
        }
        if ($request->isPost()) {
            $posted = $request->post($key, null);
            if ($posted !== null) {
                return $posted;
            }
        }
        return $request->query($key, $default);
    }

    private function isTruthy($value): bool
    {
        if (is_array($value)) {
            return false;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    private function resolveCheckoutMethod(Request $request): string
    {
        $context = $this->resolveSelectContext($request);
        if ($request->isPost()) {
            return PaymentMethodCatalog::normalizePosted($request->post('pay_method', ''), $context);
        }

        $method = PaymentMethodCatalog::normalize($request->query('method'), $context);
        if ($method !== '') {
            return $method;
        }
        $legacy = PaymentMethodCatalog::normalize($request->query('payment_method'), $context);
        if ($legacy !== '') {
            return $legacy;
        }
        $legacyMode = PaymentMethodCatalog::normalizeLegacyMode($request->query('mode'));
        return $legacyMode !== '' ? $legacyMode : 'select';
    }

    /** @return array{method:string,activeMethod:string} */
    private function computeMethodSelection(Request $request, string $requestedMethod): array
    {
        if ($request->isPost()) {
            $method = ($requestedMethod === '' || $requestedMethod === 'select') ? 'select' : $requestedMethod;
            return ['method' => $method, 'activeMethod' => $method === 'select' ? '' : $method];
        }
        if ($requestedMethod !== '' && $requestedMethod !== 'select') {
            return ['method' => 'select', 'activeMethod' => $requestedMethod];
        }
        return ['method' => 'select', 'activeMethod' => ''];
    }

    private function resolveSelectContext(Request $request): string
    {
        return PaymentMethodCatalog::resolveContext($request->userAgent(), EnvDetector::detect());
    }

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        $sessionOpenid = trim((string) ($_SESSION['OPENID'] ?? ''));
        try {
            $openid = trim((string) ($this->getAuthenticatedOpenId() ?? ''));
        } catch (Throwable $e) {
            Logger::channel('payment')->error('[CheckoutHandoff] intent owner resolution failed: ' . $e->getMessage());
            return ['state' => 'unavailable', 'openid' => ''];
        }
        if ($openid !== '') {
            return ['state' => 'active', 'openid' => $openid];
        }
        return $sessionOpenid !== ''
            ? ['state' => 'unavailable', 'openid' => '']
            : ['state' => 'anonymous', 'openid' => ''];
    }

    protected function getAuthenticatedOpenId(): ?string
    {
        return Auth::getCurrentOpenId();
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        if ($ownerOpenid === '') {
            return null;
        }
        return (new DraftRepository())->findLatestActiveIdByOpenid($ownerOpenid);
    }

    /** @param array<string,mixed> $checkoutSession */
    private function resolveCheckoutDraftId(array $checkoutSession, string $ownerOpenid): ?int
    {
        $draftId = (int) ($checkoutSession['draft_id'] ?? 0);
        return $draftId > 0 ? $draftId : $this->resolveActiveDraftId($ownerOpenid);
    }
}

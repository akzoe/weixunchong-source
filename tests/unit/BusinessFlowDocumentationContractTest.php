<?php

use PHPUnit\Framework\TestCase;

final class BusinessFlowDocumentationContractTest extends TestCase
{
    private const EVIDENCE_SOURCES = [
        'config/routes.php',
        'config/routes/auth.php',
        'config/routes/buy.php',
        'config/routes/voucher.php',
        'config/routes/payment.php',
        'config/routes/order.php',
        'config/routes/poster.php',
        'config/routes/delivery.php',
        'config/routes/account.php',
        'config/timeouts.php',
        'admin/config/routes.php',
        'core/modules/AdminPage/AdminPageDefinition.php',
        'core/modules/AdminCompensation/AdminCompensation.php',
        'core/modules/AdminCompensation/AdminCompensationRefunds.php',
        'controllers/BuyController.php',
        'controllers/PaymentCheckoutController.php',
        'controllers/PaymentNotifyController.php',
        'controllers/VoucherUseController.php',
        'controllers/OrderController.php',
        'controllers/PosterController.php',
        'controllers/ManagedPublicController.php',
        'controllers/ManagedAfterSalesController.php',
        'controllers/AccountController.php',
        'core/modules/PublicPoster/PublicPoster.php',
        'controllers/VoucherClaimController.php',
        'controllers/VoucherRefundController.php',
        'core/modules/VoucherRefundIntake/VoucherRefundIntake.php',
        'controllers/AfterSalesController.php',
        'admin/controllers/RefundController.php',
        'admin/controllers/AdminManagedAfterSalesController.php',
        'admin/controllers/ManagedRefundController.php',
        'admin/controllers/OrderController.php',
        'admin/controllers/SystemController.php',
        'admin/controllers/HomeController.php',
        'admin/DashboardController.php',
        'admin/index.php',
        'core/modules/AfterSalesIntake/AfterSalesIntake.php',
        'core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php',
        'core/modules/PetMaterialRefund/PetMaterialRefund.php',
        'core/modules/PaymentOperations/CheckoutHandoff.php',
        'core/modules/PaymentOperations/CheckoutWindow.php',
        'core/modules/PaymentOperations/Internal/CheckoutResumeService.php',
        'core/modules/PaymentOperations/Internal/CheckoutResumeOutcome.php',
        'core/modules/PaymentOperations/Internal/PaymentIntentRepository.php',
        'core/modules/PaymentOperations/Internal/PaymentAmountGuard.php',
        'core/modules/PaymentOperations/Internal/PendingVoucherRepository.php',
        'core/modules/OrderRecords/OrderRepository.php',
        'core/modules/OrderRecords/OrderTimeline.php',
        'core/modules/OrderBenefits/OrderBenefitService.php',
        'core/modules/PetMaterialDelivery/PetMaterialDelivery.php',
        'core/modules/PetMaterialDelivery/PrivateArtifactPurge.php',
        'core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php',
        'core/modules/PetMaterialClaim/PetMaterialClaim.php',
        'core/modules/PetMaterialClues/PetMaterialClues.php',
        'core/cli/commands/ProcessPetMaterialDeliveriesCommand.php',
        'core/cli/commands/ExpirePublicPetMaterialDeliveriesCommand.php',
        'core/modules/SmsDelivery/SmsDelivery.php',
        'core/cli/commands/RecoverExpeditedPetMaterialDeliveriesCommand.php',
        'core/modules/PaymentOperations/CheckoutGuard.php',
        'core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php',
        'core/modules/PaymentOperations/AdminRefundReview.php',
        'core/modules/PaymentOperations/AdminDirectRefund.php',
        'core/modules/PaymentOperations/ManagedRefundExecution.php',
        'core/modules/PaymentOperations/RefundNotifySettlement.php',
        'core/modules/PaymentOperations/WechatNotifyHandler.php',
        'core/modules/PaymentOperations/AlipayNotifyHandler.php',
        'core/modules/PaymentOperations/PendingVouchersProcessor.php',
        'core/modules/PaymentOperations/RefundExecutionService.php',
        'core/modules/PaymentOperations/RefundsRetryProcessor.php',
        'core/modules/RefundRecords/RefundRequestRepository.php',
        'core/modules/VoucherRecords/VoucherRepository.php',
        'core/modules/Submission/SubmissionService.php',
        'core/modules/VoucherLifecycle/VoucherClaimService.php',
        'core/cli/commands/ProcessPendingVouchersCommand.php',
        'core/cli/commands/ProcessRefundsCommand.php',
        'core/cli/commands/MonitorBacklogCommand.php',
        'core/cli/commands/AuditInvariantsCommand.php',
        'core/modules/AdminHealth/AdminHealthInterface.php',
        'core/modules/AdminSecurity/AdminOpService.php',
        'core/modules/RateLimit/RateLimiter.php',
        'core/modules/RuntimeHealth/RuntimeHealthCollector.php',
        'core/modules/RuntimeHealth/Internal/DatabaseRuntimeHealthCollector.php',
        'core/modules/RuntimeHealth/RuntimeHealthSnapshot.php',
        'bin/console',
        'deploy/nginx-rewrite.conf',
        'tools/verify-db-schema.php',
        'tasks/crontab.example',
    ];

    private function flow(): string
    {
        $path = dirname(__DIR__, 2) . '/docs/flow-business.mmd';
        $this->assertFileExists($path);
        return (string) file_get_contents($path);
    }

    private function has(string $needle): void
    {
        $this->assertStringContainsString($needle, $this->flow(), 'Missing documented business fact: ' . $needle);
    }

    private function lacks(string $needle): void
    {
        $this->assertStringNotContainsString($needle, $this->flow(), 'Obsolete or misleading flow edge remains: ' . $needle);
    }

    private function source(string $relativePath): string
    {
        $this->assertContains($relativePath, self::EVIDENCE_SOURCES, 'Unapproved evidence source: ' . $relativePath);
        $path = dirname(__DIR__, 2) . '/' . $relativePath;
        $this->assertFileExists($path);
        return (string) file_get_contents($path);
    }

    private function sourceHas(string $relativePath, string $needle): void
    {
        $this->assertStringContainsString(
            $needle,
            $this->source($relativePath),
            'Runtime fact drifted in ' . $relativePath . ': ' . $needle
        );
    }

    private function hasBackedBy(string $flowNeedle, string $relativePath, string $sourceNeedle): void
    {
        $this->has($flowNeedle);
        $this->sourceHas($relativePath, $sourceNeedle);
    }

    public function testEvidenceComesFromRuntimeStructureRatherThanPresentationCopy(): void
    {
        foreach (self::EVIDENCE_SOURCES as $source) {
            $this->assertStringNotContainsString('/views/', '/' . $source);
            $this->assertStringNotContainsString('/assets/', '/' . $source);
        }

        foreach (['buy', 'voucher', 'payment', 'order', 'auth', 'poster'] as $module) {
            $this->sourceHas('config/routes.php', "'" . $module . "'");
        }
    }

    public function testG03IdentityPurchaseAndCheckout(): void
    {
        $this->sourceHas('config/routes/auth.php', "\$router->get('/login/start', 'Auth@start'");
        $this->sourceHas('controllers/BuyController.php', 'HomePrefillService::store');
        $this->sourceHas('config/routes/buy.php', "\$router->any('/buy', 'Buy@pay'");
        $this->sourceHas('controllers/BuyController.php', 'CsrfProtection::verifyOrDie');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutGuard.php', 'class CheckoutGuard');
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php', 'wechat_inapp');
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php', 'wechat_jsapi');
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php', 'alipay_inapp');
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php', 'wechat_native');
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php', "'mobile'");
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php', 'wechat_h5');
        $this->lacks('alt 微信环境');
        $this->has('checkout/restart');
        $this->has('checkout/abort-attempt');
        $this->sourceHas('config/routes/payment.php', "\$router->post('/payment/checkout/restart', 'PaymentCheckout@restart'");
        $this->sourceHas('config/routes/payment.php', "\$router->post('/payment/checkout/abort-attempt', 'PaymentCheckout@abortAttempt'");
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'private function buildGatewayPayload');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'private function resolveCheckoutMethod');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'PaymentMethodCatalog::resolveContext($request->userAgent(), EnvDetector::detect())');
    }

    public function testG04PaymentIntentAmountCallbackAndIdempotency(): void
    {
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'recordPaymentIntent');
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', 'PaymentAmountGuard::acceptsCallback');
        $this->sourceHas('core/modules/PaymentOperations/AlipayNotifyHandler.php', 'PaymentAmountGuard::acceptsCallback');
        $this->sourceHas('controllers/PaymentNotifyController.php', 'WechatNotifyHandler::handle()');
        $this->sourceHas('controllers/PaymentNotifyController.php', 'AlipayNotifyHandler::handle($postData)');
        $this->lacks('Gateway-->>Notify: async callback');
        $this->lacks('Gateway-->>Notify: Signed payment callback');
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', 'VoucherService::createVoucher');
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', "\$payload['out_trade_no']");
        $this->lacks('仅验签即发券');
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/wechat', 'PaymentNotify@notifyWechat'");
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/alipay', 'PaymentNotify@notifyAlipay'");
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', 'public static function handle');
        $this->sourceHas('core/modules/PaymentOperations/AlipayNotifyHandler.php', 'public static function handle');
    }

    public function testG05VoucherCompensationAndClaimStatus(): void
    {
        $this->sourceHas('core/modules/PaymentOperations/PendingVouchersProcessor.php', 'wx_pending_vouchers');
        $this->sourceHas('core/cli/commands/ProcessPendingVouchersCommand.php', "protected static \$defaultName = 'queue:process'");
        $this->sourceHas('core/cli/commands/ProcessPendingVouchersCommand.php', 'PendingVouchersProcessor::run($this->batchLimit($input, 50))');
        $this->lacks('failed/dead-letter');
        $this->lacks('Voucher-->>Cron: Queue compensation when delivery is pending');
        $this->lacks('Cron->>Voucher: Retry pending voucher / refund work');
        $this->sourceHas('bin/console', '$app->add(new ProcessPendingVouchersCommand())');
    }

    public function testG06SuccessRoutingAndAnonymousClaim(): void
    {
        $this->sourceHas('controllers/BuyController.php', 'public function successPage');
        $this->sourceHas('controllers/VoucherUseController.php', '/app/orders?status=pending_use');
        $this->lacks('/app/publish');
        $this->sourceHas('config/routes/buy.php', "\$router->post('/buy/claim-token', 'Buy@claimToken'");
        $this->sourceHas('config/routes/voucher.php', "\$router->post('/voucher/claim', 'VoucherClaim@claim'");
        $this->sourceHas('controllers/VoucherClaimController.php', '$openid = $this->requireAuthRedirect()');
        $this->sourceHas('controllers/VoucherClaimController.php', 'VoucherClaimService::claim($code, $token, (string) $openid)');
        $this->sourceHas('core/modules/VoucherLifecycle/VoucherClaimService.php', 'bindClaimOpenidIfEmpty($voucherCode, $openid, $now)');
        $this->sourceHas('core/modules/VoucherRecords/VoucherRepository.php', "'claim_token_hash' => null");
        $this->sourceHas('core/modules/VoucherRecords/VoucherRepository.php', "'voucher_code = ? AND user_openid IS NULL'");
        $this->lacks('/app/phone');
    }

    public function testG07PendingVoucherIsRefundOnlyAndHistoricalRedeemHasNoHttp(): void
    {
        $this->sourceHas('controllers/VoucherUseController.php', "return \$this->redirect('/app/orders?status=pending_use');");
        $this->sourceHas('core/modules/VoucherRefundIntake/VoucherRefundIntake.php', '待使用凭证仅支持全额退款');
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'public static function redeemVoucher');
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'findByCodeAndOpenidForUpdate');
        $this->lacks('POST /app/publish/submit');
        $this->lacks('POST /app/voucher/redeem');
        $this->lacks('PublishController');
        $voucherRoutes = $this->source('config/routes/voucher.php');
        self::assertStringNotContainsString('/voucher/redeem', $voucherRoutes);
        $loader = $this->source('config/routes.php');
        self::assertStringNotContainsString("'publish'", $loader);
        $use = $this->source('controllers/VoucherUseController.php');
        self::assertStringNotContainsString('SubmissionService::redeemForSubject', $use);
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'lockActiveAccount($openid)');
        $submission = $this->source('core/modules/Submission/SubmissionService.php');
        self::assertLessThan(
            strpos($submission, 'findByCodeAndOpenidForUpdate'),
            strpos($submission, 'lockActiveAccount($openid)'),
            'redeemVoucher must lock account before voucher FOR UPDATE'
        );
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'insertFromVoucherRedemption');
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'VoucherStatus::PENDING');
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'VoucherStatus::USED');
    }

    public function testG08PrivateOrdersAndPublicMaterialBoundary(): void
    {
        $this->sourceHas('config/routes/order.php', "\$router->get('/order', 'Order@detail'");
        $this->sourceHas('config/routes/order.php', "\$router->get('/orders', 'Order@list'");
        $this->sourceHas('config/routes/order.php', "\$router->post('/order/sync', 'Order@syncStatus'");
        $this->sourceHas('controllers/OrderController.php', 'findDetailByOrderNumberAndOpenid');
        $this->has('/page/{order}.html');
        $this->has('/haibao/a4/{order}');
        $this->has('/haibao/phone/{order}');
        $this->sourceHas('deploy/nginx-rewrite.conf', 'PosterController');
        $this->sourceHas('config/routes/poster.php', "\$router->get('/poster/page/{order:[A-Za-z0-9]+}'");
        $this->sourceHas('core/modules/PublicPoster/PublicPoster.php', "trade_state = 'SUCCESS'");
        $this->sourceHas('core/modules/PublicPoster/PublicPoster.php', 'order_state = \'USING\'');
        $this->has('公开页无 OpenID、pay_name 和支付明细');
        $this->has('历史十位数字编号仅 PublicPoster 接受，不扩大现行购买/认领编号');
        $this->has('照片与分享元数据不输出上传源路径');
        $this->sourceHas('core/modules/PublicPoster/PublicPoster.php', 'public function loadPhoto');
        $this->sourceHas('core/modules/PublicPoster/PublicPoster.php', 'RasterImageSource');
    }

    public function testG09RefundEntrySeparation(): void
    {
        $this->has('/app/voucher/refund');
        $this->has('/app/aftersales');
        $this->sourceHas('core/modules/VoucherRefundIntake/VoucherRefundIntake.php', '待使用凭证仅支持全额退款');
        $this->sourceHas('config/routes/voucher.php', "\$router->any('/voucher/refund', 'VoucherRefund@request'");
        $this->sourceHas('config/routes/order.php', "\$router->any('/aftersales', 'AfterSales@apply'");
        $this->sourceHas('controllers/VoucherRefundController.php', 'VoucherRefundIntake');
        $this->sourceHas('core/modules/VoucherRefundIntake/VoucherRefundIntake.php', 'lockActiveAccount($openid)');
        $refundIntake = $this->source('core/modules/VoucherRefundIntake/VoucherRefundIntake.php');
        self::assertLessThan(
            strpos($refundIntake, 'findByCodeForRefundSubject'),
            strpos($refundIntake, 'lockActiveAccount($openid)'),
            'submitFullRefund must lock account before voucher FOR UPDATE'
        );
        $this->sourceHas('controllers/VoucherRefundController.php', 'new RefundRequestRepository($db)');
        $this->sourceHas('controllers/AfterSalesController.php', 'new AfterSalesIntake(Database::getInstance())');
        $this->sourceHas('core/modules/AfterSalesIntake/AfterSalesIntake.php', 'insertPending');
        $this->sourceHas('core/modules/RefundRecords/RefundRequestRepository.php', "'status' => 'pending'");
        $this->lacks('Refund->>Admin: 创建 wx_refund_requests');
        $this->lacks('Refund->>Admin: 事务创建 wx_refund_requests');
        $this->lacks('Admin->>Order: Review order, refund, and health state');
    }

    public function testG10AdminRefundCallbacksRecoveryAndHealth(): void
    {
        $this->lacks('RefundController / 人工审核者');
        $this->lacks('RefundExecution->>Cron: bin/console refund:process');
        $this->lacks('Admin->>Order: Review order, refund, and health state');
        $this->lacks('Cron->>Voucher: Retry pending voucher / refund work');
        $this->lacks('Health-->>RefundExecution:');
        $this->lacks('Health-->>Reviewer:');
        $this->lacks('RefundExecution->>Refund: voucher=refunding');
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'page' => 'refund_review'");
        $this->sourceHas('admin/controllers/RefundController.php', 'public function review()');
        $this->sourceHas('admin/config/routes.php', 'return AdminPageDefinition::routerConfig()');
        $this->sourceHas('admin/controllers/RefundController.php', 'AdminRefundReview');
        $this->sourceHas('core/modules/PaymentOperations/AdminRefundReview.php', "'status'        => 'approved'");
        $this->sourceHas('core/modules/PaymentOperations/AdminRefundReview.php', "'refund_no'     => \$refundNo");
        $this->sourceHas('core/modules/PaymentOperations/RefundExecutionService.php', "(\$snapshot['status'] ?? '') !== 'approved'");
        $this->sourceHas('core/modules/PaymentOperations/RefundExecutionService.php', 'gatewayPreconditionMatchesIntent');
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/wechat/refund', 'PaymentNotify@notifyWechatRefund'");
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/alipay/refund', 'PaymentNotify@notifyAlipayRefund'");
        $this->sourceHas('core/modules/PaymentOperations/RefundsRetryProcessor.php', 'RefundExecutionService::EXTERNAL_SUCCESS_MARKER');
        $this->sourceHas('bin/console', '$app->add(new ProcessRefundsCommand())');
        $this->sourceHas('bin/console', '$app->add(new MonitorBacklogCommand())');
        $this->sourceHas('bin/console', '$app->add(new AuditInvariantsCommand())');
        $this->sourceHas('core/cli/commands/ProcessRefundsCommand.php', "protected static \$defaultName = 'refund:process'");
        $this->sourceHas('core/cli/commands/ProcessRefundsCommand.php', 'RefundsRetryProcessor::run($this->batchLimit($input, 50))');
        $this->sourceHas('core/cli/commands/MonitorBacklogCommand.php', "protected static \$defaultName = 'backlog:monitor'");
        $this->sourceHas('core/cli/commands/MonitorBacklogCommand.php', 'BacklogMonitor::run()');
        $this->sourceHas('core/cli/commands/AuditInvariantsCommand.php', "protected static \$defaultName = 'audit:invariants'");
        $this->sourceHas('core/cli/commands/AuditInvariantsCommand.php', '19 项只读不变量');
        $this->sourceHas('core/cli/commands/AuditInvariantsCommand.php', 'return Command::FAILURE');
    }

    public function testDecisionGraphPinsLiveLineWriteAuthorityAndHistoricFirewall(): void
    {
        $this->has('subgraph liveLine');
        $this->has('subgraph writeAuthority');
        $this->has('subgraph historicFirewall');
        $this->has('fail-close 不回落到卡券');
        $this->has('停且不扣款');
        $this->has('验签且金额一致');
        $this->has('cbPaid -->|"否"| rejectCb');
        $this->lacks('writeBoth');
        $this->lacks('Intent与交付行同时写下');
        $this->lacks('物料给属主 /user/materials');
        $this->has('付款结果 /app/buy/success');
        $this->has('属主订单 /app/order');
        $this->has('delivery:process wx_pet_delivery_jobs 成品回执');
        $this->has('check-status poll is not payment truth');
        $this->has('不回写 Intent 与交付行');
        $this->has('领取与补偿队列仍在代码');
        $this->has('optional extraJs by payment context');
        $this->has('cbPaid -->|"退款回调"| refundExec');
        $this->has('修素材不建退款');
        $this->has('无法交付且已授权');
        $this->has('单笔退款执行');
        $this->has('公开页无支付身份');
        $this->has('已付但无交付行');
        $this->has('禁止接入现行产线');
        $this->has('/p/{public_id}');
        $this->has('/user/materials');
        $this->has('Dual delivery');
        $this->hasBackedBy('wx_payment_intents', 'core/modules/PaymentOperations/Internal/PaymentIntentRepository.php', 'wx_payment_intents');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'function createAwaitingPayment');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'function confirmVerifiedPaymentIfManaged');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'wx_pet_delivery_jobs');
        $this->sourceHas('core/cli/commands/ProcessPetMaterialDeliveriesCommand.php', "protected static \$defaultName = 'delivery:process'");
        $this->sourceHas('controllers/BuyController.php', 'public function successPage');
        $this->sourceHas('controllers/AccountController.php', 'materialsEntryLocation');
        $flow = $this->flow();
        $this->assertStringNotContainsString('浏览器成功回跳', $flow);
        $this->assertStringNotContainsString('success return（仅浏览器提示', $flow);
        $this->assertStringNotContainsString('sequenceDiagram', $flow);
        $this->assertDoesNotMatchRegularExpression('/^sequenceDiagram/m', $flow);
    }

    public function testCallbackForkSplitWritesPendingOrderAndNonTruthMarks(): void
    {
        $flow = $this->flow();

        // #428：cbPaid 与 payCb 是同一支付/退款回调事实——图上只允许一个节点，
        // 跨分区（liveLine / writeAuthority / historicFirewall）复用同一节点或显式连边。
        $this->has('cbPaid{"支付或退款回调 验签且金额一致"}');
        $this->assertSame(1, substr_count($flow, 'cbPaid{'), '回调节点只能声明一次');
        $this->lacks('payCb');
        $this->has('charge --> cbPaid');
        $this->has('cbPaid --> moneyState');
        $this->has('cbPaid -->|"退款回调"| refundExec');
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/wechat', 'PaymentNotify@notifyWechat'");
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/alipay', 'PaymentNotify@notifyAlipay'");
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/wechat/refund', 'PaymentNotify@notifyWechatRefund'");
        $this->sourceHas('config/routes/payment.php', "\$router->post('/notify/alipay/refund', 'PaymentNotify@notifyAlipayRefund'");

        // 「有交付行？」分流：managed 去向接入现行产线 subgraph，unmanaged 去向接入
        // historicFirewall subgraph——这条分流边是旧产线防火墙的实际边界。
        $this->has('hasRow{"有交付行？"}');
        $this->assertSame(1, substr_count($flow, 'hasRow{'), '交付行分流判定只能声明一次');
        $livePos = strpos($flow, 'subgraph liveLine');
        $authorityPos = strpos($flow, 'subgraph writeAuthority');
        $firewallPos = strpos($flow, 'subgraph historicFirewall');
        $managedPos = strpos($flow, 'hasRow -->|"有 managed"| queueJobs');
        $unmanagedPos = strpos($flow, 'hasRow -->|"无 unmanaged"| voucherIssue');
        $this->assertNotFalse($livePos);
        $this->assertNotFalse($authorityPos);
        $this->assertNotFalse($firewallPos);
        $this->assertNotFalse($managedPos, 'managed 分流边缺失');
        $this->assertNotFalse($unmanagedPos, 'unmanaged 分流边缺失');
        $this->assertGreaterThan($livePos, $managedPos, 'managed 去向须落在现行产线 subgraph 内');
        $this->assertLessThan($authorityPos, $managedPos, 'managed 去向须落在现行产线 subgraph 内');
        $firewallEnd = strpos($flow, "\n    end", $firewallPos);
        $this->assertNotFalse($firewallEnd);
        $this->assertGreaterThan($firewallPos, $unmanagedPos, 'unmanaged 去向须落在 historicFirewall subgraph 内');
        $this->assertLessThan($firewallEnd, $unmanagedPos, 'unmanaged 去向须落在 historicFirewall subgraph 内');
        $this->hasBackedBy('交付行 jobs 入队 wx_pet_delivery_jobs', 'core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'wx_pet_delivery_jobs');
        $this->hasBackedBy('翻转 wx_submitted_info 待支付为已付', 'core/modules/OrderRecords/OrderRepository.php', 'markPendingPayOrderPaid');
        $this->hasBackedBy('matched 与 provider 证据', 'core/modules/PaymentOperations/Internal/PaymentAmountGuard.php', "'matched'");
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentIntentRepository.php', 'provider_transaction_id');
        $this->sourceHas('core/modules/PaymentOperations/Internal/PaymentIntentRepository.php', 'payment_confirmed_at');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', "['kind' => 'unmanaged']");
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', "['kind' => 'managed']");
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', 'VoucherService::createVoucher');
        $this->sourceHas('core/modules/PaymentOperations/AlipayNotifyHandler.php', 'VoucherService::createVoucher');
        $this->hasBackedBy('wx_pending_vouchers 补偿队列', 'core/modules/PaymentOperations/Internal/PendingVoucherRepository.php', 'wx_pending_vouchers');
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', 'enqueueRetry');
        $this->sourceHas('core/modules/PaymentOperations/AlipayNotifyHandler.php', 'enqueueRetry');

        // writeBoth 拆成「Intent 写入 → 交付行写入」两步，任一失败即停且不扣款（fail-close）。
        $this->has('writeIntent["Intent 写入 wx_payment_intents"]');
        $this->has('writeRow["交付行写入 wx_pet_deliveries"]');
        $this->has('writeIntent -->|"失败"| halt');
        $this->has('writeRow -->|"失败"| halt');
        $handoff = $this->source('core/modules/PaymentOperations/CheckoutHandoff.php');
        $intentPos = strpos($handoff, 'recordPaymentIntent(');
        $deliveryPos = strpos($handoff, 'createPetMaterialDelivery(');
        $this->assertNotFalse($intentPos, '缺少 recordPaymentIntent 调用');
        $this->assertNotFalse($deliveryPos, '缺少 createPetMaterialDelivery 调用');
        $this->assertLessThan($deliveryPos, $intentPos, 'Intent 写入必须先于交付行写入');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'function createAwaitingPayment');

        // wx_submitted_info 待支付立单（#410 提交即立单）：仅已登录属主立单。
        $this->has('wx_submitted_info 待支付立单');
        $this->has('仅已登录属主');
        $this->sourceHas('controllers/BuyController.php', 'SubmissionService::createPendingPayOrder(');
        $this->sourceHas('controllers/BuyController.php', "if (\$openid !== '' && \$orderNumber !== \$boundOrderNumber)");
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'insertPendingPayOrder');
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'OrderState::PENDINGPAY');
        $this->sourceHas('core/modules/OrderRecords/OrderRepository.php', 'wx_submitted_info');

        // 浏览器回跳与 check-status 轮询只读投影/非支付真相——注释登记，不上渲染节点。
        $this->has('浏览器回跳');
        $this->has('非支付真相');
        $this->has('check-status 轮询');
        $this->has('check-status poll is not payment truth');
        $this->assertStringNotContainsString('回跳[', $flow);
        $this->assertStringNotContainsString('回跳{', $flow);
        $this->assertStringNotContainsString('回跳 -->', $flow);
        $this->assertStringNotContainsString('check-status 轮询[', $flow);
        $this->assertStringNotContainsString('check-status 轮询{', $flow);
    }

    public function testPendingOrderLifecycleResumeReuseSupersedeCloseAndWindowEdges(): void
    {
        $flow = $this->flow();

        // #429 待支付单生命周期：立单→续付/复用→supersede 或关闭的去向全部落图，
        // 节点名复用 #428 主干（pendingOrder/canWrite/ownerOrder/charge），无同义重复节点。
        $this->assertSame(1, substr_count($flow, 'pendingOrder['), '待支付立单节点复用既有声明 不得重复');
        $this->assertSame(1, substr_count($flow, 'resumeGate{'), '续付/复用判定只能声明一次');
        $this->assertSame(1, substr_count($flow, 'supersede['), '超驰节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'closedPage['), '关闭页节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'waitConfirm['), '付款确认等待节点只能声明一次');
        $this->has('pendingOrder -->|"同一属主续付复投"| resumeGate{"续付或复用判定 字段一致才复用"}');
        $this->has('resumeGate -->|"字段一致 复用同单号"| canWrite');
        $this->has('resumeGate -->|"字段不一致"| supersede["超驰取消旧未付单 同一属主至多一笔可支付单"]');
        $this->has('supersede -->|"立新待支付单"| pendingOrder');
        $this->has('resumeGate -.->|"只读投影 非支付真相 已付导航"| ownerOrder');
        $this->has('resumeGate -->|"在途待回执"| waitConfirm["付款确认等待 不发起平行扣款"]');
        $this->has('charge -->|"provider 已接手未回执"| waitConfirm');
        $this->has('resumeGate -->|"不可续付"| closedPage["订单已关闭 落点重新购买"]');
        $this->has('pendingOrder -->|"超时未付"| closedPage');

        // 续付/复用/超驰/关闭页运行时钉：复投入口先拦 in-flight 再判可复用，
        // 字段不一致走超驰取消旧未付单，超时/已取消落「订单已关闭 + 重新购买」页。
        $this->sourceHas('controllers/BuyController.php', 'paymentInFlight($boundOrderNumber)');
        $this->sourceHas('controllers/BuyController.php', 'reusablePendingPayOrderNumber');
        $this->sourceHas('controllers/BuyController.php', 'supersedePendingPayOrder($boundOrderNumber, $openid)');
        $this->sourceHas('controllers/BuyController.php', 'SubmissionService::refreshPendingPayOrder(');
        $this->sourceHas('controllers/BuyController.php', 'closedOrderExists');
        $this->sourceHas('controllers/BuyController.php', 'closedOrderPage');
        $this->sourceHas('controllers/BuyController.php', "'订单已关闭'");
        $this->sourceHas('controllers/BuyController.php', "'重新购买'");
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'function reusablePendingPayOrderNumber');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'function supersedePendingPayOrder');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'function closedOrderExists');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'function paymentInFlight');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'isResumePayable($order)');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeOutcome.php', 'const PENDING_CONFIRMATION');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeOutcome.php', 'const CLOSED');
        $this->sourceHas('core/modules/Submission/SubmissionService.php', 'function refreshPendingPayOrder');
        $this->sourceHas('core/modules/OrderRecords/OrderRepository.php', 'cancelPendingPayOrder');
        $this->sourceHas('core/modules/OrderRecords/OrderRepository.php', 'updatePendingPayOrderFields');
        $this->sourceHas('core/modules/OrderRecords/OrderRepository.php', 'OrderState::CANCELED');
        $this->sourceHas('core/modules/OrderRecords/OrderTimeline.php', 'function isResumePayable');
        $this->sourceHas('core/modules/OrderRecords/OrderTimeline.php', 'payment.order_resume_window');
        $this->sourceHas('config/timeouts.php', 'payment.order_resume_window');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', '订单因超时未支付已关闭，如需购买请重新提交。');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', '付款结果正在确认，请勿重复付款');

        // checkout/restart：延长支付窗口而非新订单——同一 checkout 续期
        // （ResumeDecision::extended + renewExpiry）或跟随后继 checkout_id，不另立单。
        // 图上措辞用「不立新单」：FrontendJourneyNarrativeContractTest 负向 regex
        // 禁止 checkout/restart 同行出现「新订单」字样。
        $this->has('pendingOrder -->|"checkout/restart 延长支付窗口不立新单"| pendingOrder');
        $this->sourceHas('config/routes/payment.php', "\$router->post('/payment/checkout/restart', 'PaymentCheckout@restart'");
        $this->sourceHas('controllers/PaymentCheckoutController.php', 'public function restart');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'CheckoutWindow::resume($id)');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutWindow.php', 'ResumeDecision::extended($id)');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutWindow.php', 'CheckoutGuard::renewExpiry');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutWindow.php', 'restarted_checkout_id');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutGuard.php', 'function renewExpiry');

        // checkout/abort-attempt：仅无渠道未决意图时释放本地 latch；
        // 浏览器取消不构成未支付证明，created/mismatched 继续阻断重新下单。
        $this->has('waitConfirm -->|"checkout/abort-attempt 退出等待 不解除渠道未决"| resumeGate');
        $this->sourceHas('config/routes/payment.php', "\$router->post('/payment/checkout/abort-attempt', 'PaymentCheckout@abortAttempt'");
        $this->sourceHas('controllers/PaymentCheckoutController.php', 'public function abortAttempt');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'function abortUnconfirmedAttempt');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'CheckoutWindow::releaseProviderLock($id)');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutHandoff.php', 'providerOutcomePending($orderNumber)');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutWindow.php', 'function releaseProviderLock');
        $this->sourceHas('core/modules/PaymentOperations/CheckoutWindow.php', 'function pendingForOrder');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'function providerOutcomePending');
        $this->sourceHas('core/modules/PaymentOperations/Internal/CheckoutResumeService.php', 'PaymentIntentStatus::CREATED');
    }

    public function testDeliveryRowStateMachineSkeletonAndAutoPublicBranch(): void
    {
        $flow = $this->flow();
        $delivery = 'core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

        // 十态枚举全列（渲染节点或 %% 注释），DELIVERY_STATUSES 常量与 DB ENUM 为事实源。
        foreach ([
            'awaiting_payment', 'generating', 'ready_private', 'generation_failed', 'public',
            'contact_hidden', 'recovered', 'closed', 'expired', 'refunded',
        ] as $status) {
            $this->has($status);
        }
        $this->has('十态枚举');
        $this->sourceHas($delivery, 'public const DELIVERY_STATUSES');
        $this->sourceHas(
            'tools/verify-db-schema.php',
            "enum('awaiting_payment','generating','ready_private','generation_failed','public','contact_hidden','recovered','closed','expired','refunded')"
        );

        // 骨架状态节点各声明一次（d<State> 命名给后续票留接边位）。
        foreach (['dAwaitingPayment', 'dGenerating', 'dReadyPrivate', 'dGenerationFailed', 'dPublic'] as $node) {
            $this->assertSame(1, substr_count($flow, $node . '['), $node . ' 状态节点只能声明一次');
        }

        // 主干：交付行落行 awaiting_payment →（验签回调确认已付）generating。
        $this->hasBackedBy(
            'writeRow -->|"交付行落行"| dAwaitingPayment',
            $delivery,
            "'status' => self::AWAITING_PAYMENT"
        );
        $this->hasBackedBy(
            'dAwaitingPayment -->|"验签回调确认已付 managed"| dGenerating',
            $delivery,
            'function moveToGenerating'
        );
        $this->sourceHas($delivery, '[$deliveryId, self::AWAITING_PAYMENT]');
        $this->sourceHas('core/modules/PaymentOperations/WechatNotifyHandler.php', 'ManagedPaymentConfirmation::confirm(');
        $this->sourceHas('core/modules/PaymentOperations/AlipayNotifyHandler.php', 'ManagedPaymentConfirmation::confirm(');

        // 三份成品回执齐备（page/phone/a4 jobs 全 succeeded 且 receipt 字段齐）是 ready 唯一判据。
        $this->has('dGenerating -->|"worker delivery:process 三份成品回执齐备"| dReadyPrivate');
        $this->sourceHas($delivery, 'private function aggregateDeliveryStatus');
        $this->sourceHas($delivery, "'receipt_json'");
        $this->sourceHas($delivery, "AND j.artifact_checksum IS NOT NULL AND j.artifact_bytes > 0) = 3");
        $this->sourceHas($delivery, 'return self::READY_PRIVATE;');
        $this->sourceHas('core/cli/commands/ProcessPetMaterialDeliveriesCommand.php', "protected static \$defaultName = 'delivery:process'");

        // generation_failed 作为可达状态接入（worker 终态失败；催促回路由后续票补）。
        $this->has('dGenerating -->|"worker 终态失败"| dGenerationFailed');
        $this->sourceHas($delivery, "'status' => self::GENERATION_FAILED");
        $this->sourceHas($delivery, 'reopenEscalationAfterTerminalFailure');

        // immediate_public_authorized 自动公开：授权版本三回执齐时系统边直转 public，
        // 不经过属主确认节点；属主手动发布须过 pubChoice。
        $this->has('dReadyPrivate -->|"immediate_public_authorized 系统直转 不经属主确认"| dPublic');
        $this->has('dReadyPrivate -->|"无即时授权 待属主决定"| pubChoice');
        $this->has('pubChoice -->|"属主发布 随机public_id 30天expires_at 选公开联系方式"| dPublic');
        $this->sourceHas($delivery, 'currentVersionAllowsImmediatePublic');
        $this->sourceHas($delivery, 'publishReadyVersionWithImmediateConsent');
        $this->sourceHas($delivery, 'version_immediate_public');
        $this->sourceHas($delivery, 'SELECT immediate_public_authorized FROM wx_pet_delivery_versions');
        $this->sourceHas($delivery, 'function publishForOwner');
    }

    public function testOwnerPublicLifecycleHideCloseRecoverExpireReopenAndReminder(): void
    {
        $flow = $this->flow();
        $delivery = 'core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

        // #431：属主侧公开生命周期接入 d<State> 节点，每态只声明一次。
        foreach (['dContactHidden', 'dRecovered', 'dClosed', 'dExpired'] as $node) {
            $this->assertSame(1, substr_count($flow, $node . '['), $node . ' 状态节点只能声明一次');
        }

        // publish：属主发布写随机 32 位 public_id + 30 天 expires_at + 属主选公开联系方式。
        $this->hasBackedBy(
            'pubChoice -->|"属主发布 随机public_id 30天expires_at 选公开联系方式"| dPublic',
            $delivery,
            'function publishForOwner'
        );
        $this->sourceHas($delivery, 'bin2hex(random_bytes(16))');
        self::assertSame(30, PetMaterialDelivery::PUBLIC_DAYS);
        $this->sourceHas($delivery, "date('Y-m-d H:i:s', time() + self::PUBLIC_DAYS * 86400)");
        $this->sourceHas($delivery, "'public_contact_enabled' => \$shareContact ? 1 : 0");

        // hide contact：public → contact_hidden（源态含 contact_hidden 幂等）；恢复联系方式
        // 无直接回边，经 closed|recovered|expired 终态后 reopen 回 public。
        $this->has('dPublic -->|"属主隐藏联系方式"| dContactHidden');
        $this->assertSame(0, preg_match('/dContactHidden\s*(?:-->|-\.->)\s*(\|[^|]*\|\s*)?dPublic\b/', $flow), 'contact_hidden 不得直接回 public 边');
        $this->sourceHas($delivery, 'function hidePublicContactForOwner');
        $this->sourceHas($delivery, 'function transitionPublicForOwner');
        $this->sourceHas($delivery, "'contact_hidden_at'");
        $this->sourceHas($delivery, 'self::PUBLIC, self::CONTACT_HIDDEN');

        // close / recovered：public 与 contact_hidden 都能由属主关闭或标记找回；
        // close 清 public_id，recovered 清 expires_at 留 public_id（找回页仍可读）。
        $this->has('dPublic -->|"属主关闭 清public_id"| dClosed');
        $this->has('dContactHidden -->|"属主关闭 清public_id"| dClosed');
        $this->has('dPublic -->|"属主标记找回 清expires_at 留public_id"| dRecovered');
        $this->has('dContactHidden -->|"属主标记找回 清expires_at 留public_id"| dRecovered');
        $this->sourceHas($delivery, 'function closePublicForOwner');
        $this->sourceHas($delivery, "'closed_at'");
        $this->sourceHas($delivery, "'public_id' => null");
        $this->sourceHas($delivery, 'function markRecoveredForOwner');
        $this->sourceHas($delivery, "'recovered_at'");
        $this->sourceHas($delivery, "'expires_at' => null");

        // expired：cron delivery:expire-public 到期关闭 public|contact_hidden 清 public_id；
        // 到期前 24h 耐久提醒队列发短信 best-effort，提醒失败不阻断到期关闭。
        $this->has('expiryRemind["wx_pet_delivery_public_expiry_reminders 到期提醒"]');
        $this->has('dPublic -->|"到期前24h cron 耐久提醒队列入队 短信best-effort"| expiryRemind');
        $this->has('dContactHidden -->|"到期前24h cron 耐久提醒队列入队"| expiryRemind');
        $this->has('dPublic -->|"cron delivery:expire-public 到期关闭 清public_id 提醒失败不阻断"| dExpired');
        $this->has('dContactHidden -->|"cron delivery:expire-public 到期关闭 清public_id"| dExpired');
        $expiry = 'core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';
        $this->sourceHas($expiry, 'function expireDueDeliveries');
        $this->sourceHas($expiry, 'function queueDuePublicExpiryReminders');
        $this->sourceHas($expiry, 'wx_pet_delivery_public_expiry_reminders');
        $this->sourceHas($expiry, 'INTERVAL 24 HOUR');
        $this->sourceHas($expiry, 'function processPublicExpiryReminders');
        $this->sourceHas($expiry, 'sendForManagedDeliveryExpiryReminder');
        $this->sourceHas('core/modules/SmsDelivery/SmsDelivery.php', 'sendForManagedDeliveryExpiryReminder');
        $this->sourceHas('core/cli/commands/ExpirePublicPetMaterialDeliveriesCommand.php', "'delivery:expire-public'");
        $this->sourceHas('core/cli/commands/ExpirePublicPetMaterialDeliveriesCommand.php', 'queueDuePublicExpiryReminders');
        $this->sourceHas('core/cli/commands/ExpirePublicPetMaterialDeliveriesCommand.php', 'processPublicExpiryReminders');
        $this->sourceHas('core/cli/commands/ExpirePublicPetMaterialDeliveriesCommand.php', 'expireDueDeliveries');
        $this->sourceHas('bin/console', 'ExpirePublicPetMaterialDeliveriesCommand');
        $this->sourceHas('tasks/crontab.example', 'delivery:expire-public');

        // reopen：closed|recovered|expired → public 属主重开，重签 public_id 与 30 天窗口，
        // 并清掉该交付行的提醒行；contact_hidden 只能经终态后重开，不能直接恢复。
        $this->has('dClosed -->|"属主重开 重签public_id 30天窗口"| dPublic');
        $this->has('dRecovered -->|"属主重开 重签public_id 30天窗口"| dPublic');
        $this->has('dExpired -->|"属主重开 重签public_id 30天窗口"| dPublic');
        $this->sourceHas($delivery, 'function reopenForOwner');
        $this->sourceHas($delivery, "status IN ('closed', 'recovered', 'expired')");
        $this->sourceHas($delivery, 'pet material delivery cannot be republished');

        // 属主公开动作 HTTP 面：POST /user/materials/public 由 workspace token
        // 定位交付行+版本，派发到模块根的 publish/reopen/hide/close/recovered 函数。
        $this->sourceHas('config/routes/account.php', "'/user/materials/public'");
        $this->sourceHas('controllers/AccountController.php', 'redeemWorkspacePublicActionToken');
        $this->sourceHas('controllers/AccountController.php', 'publishForOwner');
        $this->sourceHas('controllers/AccountController.php', 'reopenForOwner');
        $this->sourceHas('controllers/AccountController.php', 'hidePublicContactForOwner');
        $this->sourceHas('controllers/AccountController.php', 'closePublicForOwner');
        $this->sourceHas('controllers/AccountController.php', 'markRecoveredForOwner');
    }

    public function testWriteAuthorityManagedRefundFourGatesAndVoucherLine(): void
    {
        $flow = $this->flow();

        // #434：humanFix→refundExec 单边展开为托管售后-退款四道门——
        // 属主建案 pending → admin claim processing → resolved(handled|unable_to_deliver)
        // → managed-refunds approve 写 wx_pet_delivery_refunds(approved)。
        // 「无法交付决定」与「退款审批」必须是图上可辨的两道门。
        $this->has('humanFix -->|"属主 /app/delivery/aftersales 建案"| caseOpen["售后案 wx_pet_delivery_aftersales pending"]');
        $this->has('caseOpen -->|"admin claim 接单"| caseWork["售后案 processing"]');
        $this->has('caseWork -->|"complete 记 handled"| caseHandled["售后案 resolved handled 不动资金"]');
        $this->has('caseWork -->|"authorizeUnavailable"| caseUnable["已授权决定 resolved resolution_code=unable_to_deliver decision_by/at/note 非空 决定不等于退款"]');
        $this->has('caseUnable -->|"无法交付且已授权 退款审批是另一道门 需 Intent matched 与 provider 证据非空"| refundLedger["退款账 wx_pet_delivery_refunds 账态 approved/retry_pending/refunding/reconciliation_required/failed_review/completed"]');
        $this->has('refundLedger -->|"dispatch 或 refund:process 消费 wx_refund_requests 与 wx_pet_delivery_refunds 双账"| refundExec["单笔退款执行"]');
        $this->has('cbPaid -->|"退款回调"| refundExec');
        $this->has('refundExec -->|"回调或同步成功结算"| settleRefund["closeForCompletedRefund 撤公开 jobs cancel artifact 进 purge 队列"]');
        $this->has('settleRefund --> deliveryRefunded["交付行 refunded 终态"]');
        $this->lacks('humanFix -->|"无法交付且已授权"| refundExec');
        $this->assertSame(1, substr_count($flow, 'deliveryRefunded['), 'refunded 终态节点只能声明一次');
        $this->assertNotFalse(strpos($flow, 'caseUnable -->|"无法交付且已授权'), '无法交付决定是退款审批之前的独立闸门');

        // 属主建案入口与案状态链。
        $this->sourceHas('config/routes/delivery.php', "'/delivery/aftersales'");
        $this->sourceHas('controllers/ManagedAfterSalesController.php', 'submitForOwner');
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', 'wx_pet_delivery_aftersales');
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "private const PENDING = 'pending'");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "private const PROCESSING = 'processing'");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', 'claimForAdmin');
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', 'completeForAdmin');
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', 'authorizeUnavailableForAdmin');
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "'resolution_code' => 'handled'");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "'resolution_code' => 'unable_to_deliver'");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "'decision_by' => \$admin");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "'decision_at' => \$now");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', "'decision_note' => \$decisionNote");
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', 'claimForAdmin');
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', 'completeForAdmin');
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', 'authorizeUnavailableForAdmin');
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'action_query' => 'claim'");
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'action_query' => 'complete'");
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'action_query' => 'unavailable'");

        // managed-refunds approve 是另一道门：消费已授权决定 + Intent matched + provider 证据。
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'managed-refunds'");
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'action_query' => 'approve'");
        $this->sourceHas('admin/controllers/ManagedRefundController.php', 'approveAuthorizedCase');
        $this->sourceHas('admin/controllers/ManagedRefundController.php', "guardAdminWriteAction('admin_managed_refunds_', 10)");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', 'approveAuthorizedCase');
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', 'wx_pet_delivery_refunds');
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "'status' => self::APPROVED");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "!== 'resolved'");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "!== 'unable_to_deliver'");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "\$row['decision_by']");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "\$row['decision_at']");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "\$row['decision_note']");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "!== 'matched'");
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', 'provider_transaction_id');
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', 'payment_confirmed_at');

        // 账态机与 dispatch/refund:process 重试；回调或同步成功才结算。
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', 'wx_pet_delivery_refunds');
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', 'function retryDue');
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', 'function dispatchApproved');
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', 'function settleFromNotify');
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', "'retry_pending'");
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', "'refunding'");
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', "'reconciliation_required'");
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', "'failed_review'");
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', "'completed'");
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', 'closeForCompletedRefund');
        $this->sourceHas('core/modules/PaymentOperations/RefundNotifySettlement.php', 'wx_pet_delivery_refunds');
        $this->sourceHas('core/modules/PaymentOperations/RefundNotifySettlement.php', 'settleFromNotify');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'function closeForCompletedRefund');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', "'status' => self::REFUNDED");
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', "'refund_completed'");
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', 'private_access_revoked_at');
        $this->sourceHas('core/modules/PetMaterialDelivery/PrivateArtifactPurge.php', 'wx_pet_delivery_artifact_purges');

        // voucher 线三类 admin 写权：订单页直退、退款审核审批、运维页批量补偿（scope token ≤10/批）。
        $this->has('orderRefund["订单页直退 wx_refund_requests approved"] -->|"二级密码 逐笔 审计"| refundExec');
        $this->has('refundReview["退款审核审批 approve/reject wx_refund_requests"] -->|"二级密码 逐笔 审计 无批量批准"| refundExec');
        $this->has('opsComp["运维页批量补偿 scope token 单批不超10笔"] -->|"二级密码授权 审计 scope 漂移拒绝"| refundExec');
        $this->sourceHas('admin/controllers/OrderController.php', 'AdminDirectRefund');
        $this->sourceHas('admin/controllers/OrderController.php', "validateSecurePost('sec_password')");
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'action_query' => 'refund'");
        $this->sourceHas('core/modules/PaymentOperations/AdminDirectRefund.php', 'wx_refund_requests');
        $this->sourceHas('core/modules/PaymentOperations/AdminDirectRefund.php', "=> 'approved'");
        $this->sourceHas('core/modules/PaymentOperations/AdminDirectRefund.php', 'AdminOpService::log');
        $this->sourceHas('admin/controllers/RefundController.php', "validateSecurePost('sec_password')");
        $this->sourceHas('admin/controllers/RefundController.php', 'AdminRefundReview');
        $this->sourceHas('core/modules/PaymentOperations/AdminRefundReview.php', "'status'        => 'approved'");
        $this->sourceHas('core/modules/PaymentOperations/AdminRefundReview.php', "'refund_no'     => \$refundNo");
        $this->sourceHas('admin/controllers/SystemController.php', "validateAuthorizationProof('compensation_execute')");
        $this->sourceHas('admin/controllers/SystemController.php', 'scope_token');
        $this->sourceHas('admin/controllers/SystemController.php', 'AdminCompensationRefunds');
        $this->sourceHas('core/modules/AdminCompensation/AdminCompensationRefunds.php', 'REFUND_BATCH_MAX_SIZE = 10');
        $this->sourceHas('core/modules/AdminCompensation/AdminCompensationRefunds.php', 'AdminCompensation::verifySnapshot');
        $this->sourceHas('core/modules/AdminCompensation/AdminCompensationRefunds.php', 'AdminOpService::log');
        $this->sourceHas('core/modules/AdminCompensation/AdminCompensation.php', 'verifySnapshot');
        $this->sourceHas('core/modules/AdminCompensation/AdminCompensation.php', "'scope_drift'");

        // refund:process 同时消费两条退款账。
        $this->sourceHas('core/cli/commands/ProcessRefundsCommand.php', "protected static \$defaultName = 'refund:process'");
        $this->sourceHas('core/cli/commands/ProcessRefundsCommand.php', 'RefundsRetryProcessor::run($this->batchLimit($input, 50))');
        $this->sourceHas('core/modules/PaymentOperations/RefundsRetryProcessor.php', 'wx_refund_requests');
        $this->sourceHas('core/modules/PaymentOperations/RefundsRetryProcessor.php', 'ManagedRefundExecution');
        $this->sourceHas('core/modules/PaymentOperations/RefundsRetryProcessor.php', 'retryDue');
    }

    public function testAdminOperationsLoopSignalsGateAndBlindSpotsRegistered(): void
    {
        $flow = $this->flow();
        $health = 'core/modules/AdminHealth/AdminHealthInterface.php';

        // #435 今日工作运营环渲染在 writeAuthority 分区内：今日工作台
        // （健康信号采集→计数任务→深链队列页）→ 管理动作统一过门 → 写回业务表。
        // 写权目标复用既有节点（orderRefund/refundReview/opsComp/caseWork/refundLedger
        // 与 liveLine 内 adminCandidate 管理员替代），refundExec 仍是资金写回的
        // 收口节点，不新增同义节点。
        $this->assertSame(1, substr_count($flow, 'opsBoard['), '今日工作台节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'opsGate{'), '管理动作统一过门节点只能声明一次');
        $this->has('opsBoard["今日工作台 homeBoard 健康信号采集→计数任务→深链队列页"] -.->|"只读投影 非支付真相 信号驱动运营节奏"| opsGate{"管理动作统一过门 登录 二级密码 限流 AdminOpService 审计"}');
        foreach (['orderRefund', 'refundReview', 'opsComp', 'caseWork', 'refundLedger', 'adminCandidate'] as $writeNode) {
            $this->has('opsGate -->|"审计动作写回业务表"| ' . $writeNode);
        }
        $this->has('opsGate -.->|"写回结果计入下一轮信号采集 运营环闭合"| opsBoard');
        $authorityPos = strpos($flow, 'subgraph writeAuthority');
        $firewallPos = strpos($flow, 'subgraph historicFirewall');
        $boardPos = strpos($flow, 'opsBoard[');
        $gatePos = strpos($flow, 'opsGate{');
        $this->assertNotFalse($authorityPos);
        $this->assertNotFalse($firewallPos);
        $this->assertNotFalse($boardPos);
        $this->assertNotFalse($gatePos);
        $this->assertGreaterThan($authorityPos, $boardPos, '今日工作台节点须落在 writeAuthority 分区内');
        $this->assertLessThan($firewallPos, $boardPos, '今日工作台节点须落在 writeAuthority 分区内');
        $this->assertGreaterThan($authorityPos, $gatePos, '统一过门节点须落在 writeAuthority 分区内');
        $this->assertLessThan($firewallPos, $gatePos, '统一过门节点须落在 writeAuthority 分区内');

        // 工作台事实源：homeBoard → health_signals + tasks（count>0 或未采集才上板）→ 深链队列页。
        $this->sourceHas('admin/controllers/HomeController.php', 'AdminHealthInterface::homeBoard');
        $this->sourceHas($health, 'public static function homeBoard');
        $this->sourceHas($health, "'health_signals'");
        $this->sourceHas($health, "'tasks'");
        $this->sourceHas($health, "if (\$signal['count'] === null)");
        $this->sourceHas($health, "if ((int) \$signal['count'] <= 0)");
        $this->sourceHas($health, "'primary_action'");
        $this->sourceHas($health, 'adminDeepLink');
        foreach (['queue_pending', 'queue_failed', 'generation_failed', 'escalations_pending', 'payments_attention'] as $task) {
            $this->sourceHas($health, "'task' => '$task'");
        }
        $this->sourceHas($health, "'task' => 'runtime'");
        $this->sourceHas($health, "adminDeepLink('refund', ['status' => 'pending'])");
        $this->sourceHas($health, "adminDeepLink('aftersales', ['status' => 'pending'])");

        // 信号清单与 AdminHealthInterface 当前实现一致（十三键登记于文内注释；
        // 含 managed_aftersales_pending 与 managed delivery operations 八信号）。
        $this->has('queue_pending queue_failed refund_pending managed_aftersales_pending generation_failed stale_jobs escalations_pending reminders_attention purges_attention managed_refund_pending managed_refunds_attention payments_attention disk');
        foreach ([
            'queue_pending', 'queue_failed', 'refund_pending', 'managed_aftersales_pending',
            'generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention',
            'purges_attention', 'disk_free_mb',
        ] as $signalKey) {
            $this->sourceHas($health, "'" . $signalKey . "'");
        }
        $this->sourceHas($health, "'disk' => self::diskSignal");
        $this->sourceHas('core/modules/RuntimeHealth/RuntimeHealthCollector.php', 'managedDeliveryOperations');
        $this->sourceHas('core/modules/RuntimeHealth/RuntimeHealthSnapshot.php', "['generation_failed', 'stale_jobs', 'escalations_pending', 'reminders_attention', 'purges_attention', 'managed_refund_pending', 'managed_refunds_attention', 'payments_attention']");

        // 管理动作统一过门四要件：登录（admin_logged_in + admin_role 实时复核）
        // + 二级密码 + 限流 + AdminOpService 审计。
        $this->sourceHas('admin/index.php', "\$_SESSION['admin_logged_in']");
        $this->sourceHas('admin/DashboardController.php', 'function validateSecurePost');
        $this->sourceHas('admin/DashboardController.php', 'function guardAdminWriteAction');
        $this->sourceHas('admin/DashboardController.php', 'RateLimiter::check($rateKeyPrefix . $this->adminUsername()');
        $this->sourceHas('admin/DashboardController.php', 'function recheckAdminRoleLive');
        $this->sourceHas('admin/DashboardController.php', 'AdminOpService::verifySecondaryPassword');
        $this->sourceHas('admin/DashboardController.php', 'RateLimiter::check');
        $this->sourceHas('core/modules/AdminSecurity/AdminOpService.php', 'function verifySecondaryPassword');
        $this->sourceHas('core/modules/AdminSecurity/AdminOpService.php', 'public static function log');
        $this->sourceHas('core/modules/AdminSecurity/AdminOpService.php', 'admin_audit_');
        $this->sourceHas('core/modules/RateLimit/RateLimiter.php', 'class RateLimiter');
        $this->sourceHas('core/modules/RateLimit/RateLimiter.php', 'public static function check');

        // 六个写权入口过同一门（二级密码或授权证明 + 限流 + 审计写日志）；
        // adminCandidate 入口 AdminManagedAfterSalesController::candidate 同一过门。
        $this->sourceHas('admin/controllers/OrderController.php', "RateLimiter::check('admin_refund_op_'");
        $this->sourceHas('admin/controllers/RefundController.php', 'RateLimiter::check');
        $this->sourceHas('admin/controllers/SystemController.php', "RateLimiter::check('execute_refund_'");
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', "guardAdminWriteAction('admin_managed_aftersales_', 20)");
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', 'public function candidate');
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', 'createAdminCandidateVersion');
        $this->sourceHas('core/modules/PetMaterialDelivery/PetMaterialDelivery.php', "'action' => 'admin_candidate'");
        $this->sourceHas('admin/controllers/ManagedRefundController.php', "guardAdminWriteAction('admin_managed_refunds_', 10)");
        $this->sourceHas('core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php', 'AdminOpService::log');
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', 'AdminOpService::log');

        $this->has('素材退款待审批 pending_approval 与 reconciliation_required/failed_review 独立计数并深链 managed-refunds');
        $this->has('今日确认购买额：历史 wx_voucher.purchase_time');
        $this->sourceHas($health, "adminDeepLink('managed-refunds'");
        $this->sourceHas($health, 'public static function todayPaidGmv');
        $this->sourceHas($health, 'i.payment_confirmed_at >= ?');
        $this->sourceHas('core/modules/RuntimeHealth/Internal/DatabaseRuntimeHealthCollector.php', 'ManagedRefundExecution::ATTENTION_SQL');
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', 'ManagedRefundExecution::ATTENTION_SQL');
        $this->sourceHas('core/modules/PaymentOperations/ManagedRefundExecution.php', "r.status IN ('reconciliation_required', 'failed_review')");
        $this->has('attention 同时列出超过 10 分钟未确认');
        $this->sourceHas('core/modules/PetMaterialRefund/PetMaterialRefund.php', "'AND r.id IS NULL '");
        $this->sourceHas($health, "self::adminDeepLink('refund', ['status' => 'pending'])");
        $this->sourceHas('core/cli/commands/AuditInvariantsCommand.php', 'wx_voucher / wx_refund_requests / wx_submitted_info');
        $this->sourceHas('core/cli/commands/AuditInvariantsCommand.php', 'wx_pet_delivery_refunds');
        $this->sourceHas('core/cli/commands/AuditInvariantsCommand.php', 'getAllStrict');
        $this->sourceHas($health, 'public static function todayVoucherGmv');
        $this->sourceHas($health, 'FROM wx_voucher');
    }

    public function testVersionSuccessionAuditAndExpediteRecoveryLoop(): void
    {
        $flow = $this->flow();
        $delivery = 'core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

        // #432 版本后继：owner_update（actor owner）与 admin_candidate（actor admin）
        // 都立后继版本并重排三份 jobs；admin_candidate 仅入队候选，公开仍看当前公开版本；
        // withdraw 撤回未发布更新回滚 public_version 或 v1；后继 publish 分 owner/system 两 actor。
        $this->assertSame(1, substr_count($flow, 'succVer['), '后继版本节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'adminCandidate['), '管理员替代节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'verAudit['), 'version_actions 审计节点只能声明一次');
        $this->has('pubChoice -->|"属主改资料 owner_update actor owner"| succVer["后继版本 v+1 重排三份 jobs 公开仍看当前公开版本"]');
        $this->has('adminCandidate["管理员替代 admin_candidate actor admin 仅入队候选"] -->|"立后继版本"| succVer');
        $this->has('succVer -->|"未公开行 三份 jobs 入队生成"| dGenerating');
        $this->has('succVer -->|"已公开或隐藏行 后继 jobs 入队 原交付行状态不变"| successorJobs["后继三份作业 公开仍看当前公开版本"]');
        $this->has('successorJobs -->|"当前后继三回执齐 属主发布或该版本即时公开授权"| switchPublicVersion["切换 public_version 属主可重选联系方式 原行态 public_id 到期保留"]');
        $this->has('switchPublicVersion -.->|"只读投影 非支付真相 后继公开版本"| publicPage');
        $this->lacks('succVer -->|"三份 jobs 入队生成"| dGenerating');
        $this->assertSame(1, substr_count($flow, 'successorJobs['), '后继作业节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'switchPublicVersion['), '公开版本切换节点只能声明一次');
        $this->has('succVer -->|"属主撤回 withdraw actor owner 取消后继 jobs 回滚 public_version 或 v1"| pubChoice');
        $this->lacks('succVer -->|"后继 publish actor owner 属主发布 或 actor system 即时公开授权"| dPublic');
        $this->has('succVer -->|"授权审计"| verAudit["wx_pet_delivery_version_actions"]');

        // 运行时钉：两类后继入口、撤回与发布各自记 version_actions 且 actor_kind 可辨。
        $this->sourceHas($delivery, 'function requestOwnerUpdate');
        $this->sourceHas($delivery, "'action' => 'owner_update'");
        $this->sourceHas($delivery, "'actor_kind' => 'owner'");
        $this->sourceHas($delivery, 'function createAdminCandidateVersion');
        $this->sourceHas($delivery, "'action' => 'admin_candidate'");
        $this->sourceHas($delivery, "'actor_kind' => 'admin'");
        $this->sourceHas($delivery, 'function enqueueSuccessorVersion');
        $this->sourceHas($delivery, 'function enqueueMaterialJobs');
        $this->sourceHas($delivery, 'wx_pet_delivery_versions');
        $this->sourceHas($delivery, 'function withdrawPendingUpdateForOwner');
        $this->sourceHas($delivery, "'cancel_reason' => 'owner_withdraw'");
        $this->sourceHas($delivery, "'withdraw', 'owner'");
        $this->sourceHas($delivery, 'function publishForOwner');
        $this->sourceHas($delivery, "'publish', 'owner'");
        $this->sourceHas($delivery, "'version_immediate_public'");
        $this->sourceHas($delivery, 'wx_pet_delivery_version_actions');
        $this->sourceHas('controllers/AccountController.php', 'requestOwnerUpdate(');
        $this->sourceHas('controllers/AccountController.php', 'withdrawPendingUpdateForOwner(');
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', 'createAdminCandidateVersion');
        $this->sourceHas('core/modules/AdminPage/AdminPageDefinition.php', "'action_query' => 'candidate'");
        $this->sourceHas('config/routes/account.php', "\$router->post('/user/materials/update', 'Account@requestMaterialUpdate')");
        $this->sourceHas('config/routes/account.php', "\$router->post('/user/materials/public', 'Account@publicMaterialAction')");

        // #432 催促闭环：worker 终态失败自动立案或重开 pending → 属主催促写
        // requested_by_openid → delivery:recover-expedited cron 重排 queued 翻回
        // generating 单转 processing → 恢复成功 resolved；再次终态失败走同一条
        // dGenerating → dGenerationFailed → escPend 重开边。
        $this->assertSame(1, substr_count($flow, 'escPend['), '催促升级单节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'escReq['), '已催促节点只能声明一次');
        $this->assertSame(1, substr_count($flow, 'escDone['), '升级单 resolved 节点只能声明一次');
        $this->has('dGenerationFailed -->|"终态失败自动立案或重开 pending"| escPend["催促升级单 wx_pet_delivery_escalations"]');
        $this->has('escPend -->|"属主催促 /user/materials/expedite 写 requested_by_openid 幂等"| escReq["已催促 requested"]');
        $this->has('escReq -->|"delivery:recover-expedited cron 失败 jobs 重排 queued 交付行翻回 generating 单转 processing"| dGenerating');
        $this->has('dReadyPrivate -->|"恢复成功 升级单 resolved"| escDone["升级单 resolved"]');
        $this->sourceHas($delivery, 'reopenEscalationAfterTerminalFailure');
        $this->sourceHas($delivery, 'wx_pet_delivery_escalations');
        $this->sourceHas($delivery, 'function requestExpediteForOwner');
        $this->sourceHas($delivery, 'requested_by_openid');
        $this->sourceHas($delivery, 'function recoverPendingExpedites');
        $this->sourceHas($delivery, 'function recoverExpeditedDelivery');
        $this->sourceHas($delivery, 'function resolveSuccessfulExpedite');
        $this->sourceHas($delivery, "'status' => 'processing'");
        $this->sourceHas($delivery, "'status' => 'resolved'");
        $this->sourceHas('core/cli/commands/RecoverExpeditedPetMaterialDeliveriesCommand.php', "protected static \$defaultName = 'delivery:recover-expedited'");
        $this->sourceHas('core/cli/commands/RecoverExpeditedPetMaterialDeliveriesCommand.php', 'recoverPendingExpedites');
        $this->sourceHas('bin/console', '$app->add(new RecoverExpeditedPetMaterialDeliveriesCommand())');
        $this->sourceHas('config/routes/account.php', "\$router->post('/user/materials/expedite', 'Account@requestMaterialExpedite')");
        $this->sourceHas('controllers/AccountController.php', 'requestExpediteForOwner(');
    }

    public function testAnonymousClaimRecoveryAndPublicCluePaths(): void
    {
        $flow = $this->flow();
        $claim = 'core/modules/PetMaterialClaim/PetMaterialClaim.php';
        $clues = 'core/modules/PetMaterialClues/PetMaterialClues.php';

        // #433 新节点各声明一次；复用既有 workspace/publicPage 不重复声明。
        foreach (['claimRecovery', 'claimOtp', 'claimBind', 'clueRow', 'reportedClues', 'adminReportedClues', 'workspace', 'publicPage'] as $node) {
            $this->assertSame(1, substr_count($flow, $node . '['), $node . ' 状态节点只能声明一次');
        }
        $this->assertSame(1, substr_count($flow, 'clueDisposition{'), 'clueDisposition 决策节点只能声明一次');

        // 匿名已付 → claim_recovery 导航入口：只读投影，不是支付写入方，不是授权。
        $this->has('payResult -.->|"只读投影 非支付真相 匿名已付且未绑定属主导航"| claimRecovery["claim_recovery 恢复入口 /app/user/materials 订单号/手机号不是授权"]');
        $this->has('claimRecovery -.->|"只读投影 非支付真相 进入认领工作区"| workspace');
        $this->sourceHas('controllers/BuyController.php', 'issueRecoveryFromCheckout');
        $this->sourceHas('controllers/BuyController.php', "'claim_recovery' => \$claimRecovery");
        $this->sourceHas('controllers/AccountController.php', "opaqueIdQuery('claim_recovery')");

        // 认领 OTP：当前微信属主请求验证码；600 秒 HMAC；限流表；owner_openid IS NULL 单次绑定。
        $this->has('workspace -->|"当前微信属主请求验证码 存储手机号匹配"| claimOtp["短时 HMAC OTP 600秒 wx_pet_delivery_binding_candidates 限流 wx_pet_delivery_claim_limits"]');
        $this->has('claimOtp -->|"OTP校验 当前会话与微信绑定 CAS"| claimBind["owner_openid IS NULL 单次绑定 owner_openid"]');
        $this->has('claimBind -.->|"只读投影 非支付真相 认领成功导航"| workspace');
        // B 匿名根分支：匿名不立 wx_submitted_info，仅已登录属主经 pendingOrder 立单。
        $this->has('snapshot -->|"匿名不立 wx_submitted_info"| canWrite');
        $this->has('pendingOrder["wx_submitted_info 待支付立单 仅已登录属主"]');
        $this->sourceHas('controllers/BuyController.php', "if (\$openid !== '' && \$orderNumber !== \$boundOrderNumber) {");
        $this->sourceHas($claim, 'private const OTP_TTL_SECONDS = 600');
        $this->sourceHas($claim, "hash_hmac('sha256'");
        $this->sourceHas($claim, 'public function requestOtp(');
        $this->sourceHas($claim, 'public function claim(');
        $this->sourceHas($claim, 'wx_pet_delivery_binding_candidates');
        $this->sourceHas($claim, 'wx_pet_delivery_claim_limits');
        $this->sourceHas($claim, "'id = ? AND owner_openid IS NULL'");
        $this->sourceHas($claim, "['owner_openid' => \$facts['openid']]");
        $this->sourceHas('controllers/AccountController.php', 'function requestMaterialClaimOtp');
        $this->sourceHas('controllers/AccountController.php', 'function verifyMaterialClaimOtp');
        $this->sourceHas('config/routes/account.php', "'/user/materials/claim/request'");
        $this->sourceHas('config/routes/account.php', "'/user/materials/claim/verify'");

        // 访客线索：独立表 wx_pet_delivery_clues，非生成作业；public|contact_hidden 未到期链接；每小时 visitor 上限；属主处置。
        $this->has('publicPage -->|"访客提交 visitor_hash 每小时最多3条"| clueRow["wx_pet_delivery_clues 独立记录 非生成作业"]');
        $this->has('clueRow -.->|"只读投影 非支付真相 属主私有读取"| workspace');
        $this->has('workspace -->|"属主 useful/archive/report"| clueDisposition{"线索处置"}');
        $this->has('clueDisposition -->|"useful/archive"| clueRow');
        $this->has('clueDisposition -->|"report"| reportedClues["reported 线索"]');
        $this->sourceHas('controllers/ManagedPublicController.php', 'function submitClue');
        $this->sourceHas('controllers/ManagedPublicController.php', 'PetMaterialClues::visitorHash');
        $this->sourceHas($clues, 'wx_pet_delivery_clues');
        $this->sourceHas($clues, "AND status IN ('public', 'contact_hidden') ");
        $this->sourceHas($clues, 'INTERVAL 1 HOUR');
        $this->sourceHas($clues, "['n'] ?? 0) >= 3");
        $this->sourceHas($clues, 'public function actForOwner(');
        $this->sourceHas($clues, 'private function ownerActionStatus(');
        $this->sourceHas($clues, "'report'");

        // reported 线索只读投影到管理员素材售后页，不进 opsBoard 今日工作台。
        $this->has('reportedClues -.->|"管理员只读投影 素材售后页可见"| adminReportedClues["管理员素材售后页 reported线索只读列表"]');
        $this->lacks('reportedClues -.->|"管理员只读投影 素材售后页可见"| opsBoard');
        $this->sourceHas($clues, "WHERE status = 'reported'");
        $this->sourceHas($clues, 'public function listReportedForAdmin(');
        $this->sourceHas('admin/controllers/AdminManagedAfterSalesController.php', "'reported_clues' => \$reportedClues");
    }

    public function testStructuralCloseoutActorsReadProjectionsTableSetAndFilemapMarker(): void
    {
        $flow = $this->flow();
        $architecture = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/architecture.mmd');
        $lines = preg_split("/\r\n|\n|\r/", $flow);

        // 18 张现行表：冻结字面集合；流程 %% live tables 与架构 Database 节点各自抽取后都必须等于它，并由 verify-db-schema 背书。
        $expectedTables = [
            'wx_payment_intents', 'wx_pet_deliveries', 'wx_pet_delivery_jobs', 'wx_pet_delivery_versions',
            'wx_pet_delivery_version_actions', 'wx_pet_delivery_aftersales', 'wx_pet_delivery_refunds',
            'wx_pet_delivery_escalations', 'wx_pet_delivery_binding_candidates', 'wx_pet_delivery_claim_limits',
            'wx_pet_delivery_artifact_purges', 'wx_pet_delivery_public_expiry_reminders', 'wx_pet_delivery_clues', 'wx_sms_notices',
            'wx_pending_vouchers', 'wx_submitted_info', 'wx_voucher', 'wx_refund_requests',
        ];
        sort($expectedTables);
        $liveLines = array_values(array_filter($lines, function (string $line): bool {
            return strpos($line, '%% live tables ') === 0;
        }));
        $this->assertCount(1, $liveLines, '%% live tables 登记必须恰好一条');
        $liveLine = $liveLines[0];
        preg_match_all('/wx_[a-z_]+/', $liveLine, $liveMatches);
        $flowTables = array_values(array_unique($liveMatches[0]));
        sort($flowTables);
        $this->assertSame($expectedTables, $flowTables, '流程 live tables 与冻结 18 表集合不一致');
        $this->assertSame(1, preg_match('/Records --> Database\["([^"]+)"\]/', $architecture, $archMatch));
        $archTables = explode('<br/>', $archMatch[1]);
        sort($archTables);
        $this->assertSame($expectedTables, $archTables, '架构 Database 节点与冻结 18 表集合不一致');
        foreach ($expectedTables as $table) {
            $this->sourceHas('tools/verify-db-schema.php', "'" . $table . "',");
        }

        // 六类角色：classDef 存在、代表性节点按冻结映射分类；其余主节点归 system，且每个声明节点恰好一个类。
        $palettes = [
            'owner' => '#e8f5e9,stroke:#237a44',
            'visitor' => '#fff3e0,stroke:#a35608',
            'admin' => '#e3f2fd,stroke:#2465a5',
            'system' => '#f3f4f4,stroke:#596164',
            'provider' => '#fdeeed,stroke:#ac3b35',
            'cron' => '#fff8d6,stroke:#887019',
        ];
        foreach ($palettes as $actor => $palette) {
            $this->has('classDef ' . $actor . ' fill:' . $palette . ',color:#1d2328');
        }
        $classified = [];
        preg_match_all('/^\s*class\s+(\S+)\s+(\w+)\s*$/m', $flow, $classMatches, PREG_SET_ORDER);
        foreach ($classMatches as $classMatch) {
            foreach (explode(',', $classMatch[1]) as $node) {
                $this->assertArrayNotHasKey($node, $classified, '节点重复分类: ' . $node);
                $classified[$node] = $classMatch[2];
            }
        }
        $expectedActors = [
            'owner' => ['snapshot', 'pendingOrder', 'resumeGate', 'pubChoice', 'ownerOrder', 'workspace', 'clueDisposition', 'escReq'],
            'visitor' => ['publicPage'],
            'admin' => ['adminCandidate', 'opsBoard', 'opsGate', 'orderRefund', 'refundReview', 'opsComp', 'caseWork', 'caseUnable', 'adminReportedClues'],
            'provider' => ['charge', 'cbPaid'],
            'cron' => ['worker', 'expiryRemind'],
        ];
        foreach ($expectedActors as $actor => $nodes) {
            $assigned = array_keys(array_filter($classified, function (string $value) use ($actor): bool {
                return $value === $actor;
            }));
            sort($assigned);
            sort($nodes);
            $this->assertSame($nodes, $assigned, $actor . ' 角色分类漂移');
        }
        $this->assertSame('system', $classified['dPublic']);
        $this->assertSame('system', $classified['claimRecovery']);
        $this->assertSame('system', $classified['deliveryRefunded']);

        $declared = [];
        foreach ($lines as $line) {
            if (strpos($line, '%%') === 0 || trim($line) === '' || preg_match('/^\s*(subgraph|end|flowchart|classDef|class)\b/', $line)) {
                continue;
            }
            $stripped = preg_replace('/"[^"]*"/', '""', $line);
            preg_match_all('/([A-Za-z][A-Za-z0-9_]*)\s*[\[{(]/', $stripped, $declMatches);
            foreach ($declMatches[1] as $id) {
                $declared[] = $id;
            }
        }
        $this->assertSame(count($declared), count(array_unique($declared)), '主节点重复声明');
        $declaredIds = array_values(array_unique($declared));
        $classifiedIds = array_keys($classified);
        sort($declaredIds);
        sort($classifiedIds);
        $this->assertSame($declaredIds, $classifiedIds, '主节点与角色分类不完全覆盖');

        // 只读投影边改为虚线并显式标注；真实状态迁移边保持实线（上方 has 与 lacks 已钉住）。
        $this->has('intentFacts -.->|"只读投影 非支付真相 付款结果回跳"| payResult');
        $this->has('payResult -.->|"只读投影 非支付真相 导航"| ownerOrder');
        $this->has('worker -.->|"只读投影 非支付真相 成品回执导航"| workspace');
        $this->has('workspace -.->|"只读投影 非支付真相 公开页导航"| publicPage');
        $this->has('clueRow -.->|"只读投影 非支付真相 属主私有读取"| workspace');
        $this->lacks('intentFacts --> payResult');
        $this->lacks('payResult --> ownerOrder');
        $this->lacks('worker --> workspace');
        $this->lacks('workspace --> publicPage');
        $this->lacks('clueRow -->|"属主私有读取"| workspace');
        $this->has('ownerOrder -.->|"只读投影 非支付真相 公开决定入口"| pubChoice');
        $this->lacks('ownerOrder --> pubChoice');
        $this->lacks('-->|"信号驱动运营节奏"| opsGate');
        $this->lacks('claimBind -->|"认领成功"| workspace');
        $this->lacks('resumeGate -->|"已付"| ownerOrder');

        // 浏览器回跳与 check-status 只在 %% 登记中出现，不得成为渲染节点或边。
        foreach ($lines as $line) {
            if (strpos($line, '%%') === 0) {
                continue;
            }
            $this->assertStringNotContainsString('浏览器回跳', $line, '浏览器回跳不得上渲染图');
            $this->assertStringNotContainsString('check-status', $line, 'check-status 不得上渲染图');
        }

        // 页面清单区隔：标记唯一，位于 FILEMAP 段内、首条 PAGE 记录之前；PAGE 键不重复。
        $marker = '%% 区隔：页面清单 SSOT，非决策图';
        $this->assertSame(1, substr_count($flow, $marker), '区隔标记必须唯一');
        $headingPos = strpos($flow, '%% FILEMAP SURFACE REGISTRY');
        $markerPos = strpos($flow, $marker);
        $pagePos = strpos($flow, '%% PAGE key=');
        $this->assertNotFalse($headingPos, '缺少 FILEMAP SURFACE REGISTRY 标题');
        $this->assertNotFalse($markerPos, '缺少区隔标记');
        $this->assertNotFalse($pagePos, '缺少 PAGE 记录');
        $this->assertGreaterThan($headingPos, $markerPos);
        $this->assertLessThan($pagePos, $markerPos, '区隔标记必须位于 PAGE 记录之前');
        $pageKeys = [];
        foreach ($this->parseTaggedRecords($flow, 'PAGE') as $page) {
            $pageKeys[] = $page['key'];
        }
        $this->assertSame(count($pageKeys), count(array_unique($pageKeys)), 'PAGE 记录键重复声明');
    }

    public function testSuccessorPublicationPreservesRowStateAndRequiresThreeReceipts(): void
    {
        $source = $this->source('core/modules/PetMaterialDelivery/PetMaterialDelivery.php');
        $span = static function (string $from, string $to) use ($source): string {
            $start = strpos($source, $from);
            $end = strpos($source, $to);
            self::assertNotFalse($start, '缺少方法起点 ' . $from);
            self::assertNotFalse($end, '缺少方法终点 ' . $to);
            self::assertGreaterThan($start, $end, '方法顺序漂移 ' . $from);

            return substr($source, $start, $end - $start);
        };

        // 后继入队：未公开行才转 generating；已公开或隐藏行状态不变，仅 current_version 前移。
        $successor = $span('private function enqueueSuccessorVersion(', 'private function enqueueMaterialJobs(');
        $this->assertStringContainsString("if (!in_array(\$status, [self::PUBLIC, self::CONTACT_HIDDEN], true)) {", $successor);
        $this->assertStringContainsString("\$deliveryUpdate['status'] = self::GENERATING;", $successor);

        // 属主切换已公开版本：三回执守卫 + 原行 status/public_id 不写入，仅改 public_version 与联系方式。
        $owner = $span('public function publishForOwner(', 'public function requestOwnerUpdate(');
        $this->assertStringContainsString('artifact_bytes > 0) = 3', $owner);
        $this->assertStringContainsString("AND public_version <> ? ' . \$jobGuard", $owner);
        $this->assertStringContainsString("return ['status' => \$status, 'published' => true, 'public_id' => \$publicId];", $owner);

        // 即时公开授权：仅 generating/generation_failed 行直转 public；已公开行只换 public_version。
        $consent = $span('private function publishReadyVersionWithImmediateConsent(', 'private function generationEligiblePredicate(');
        $this->assertStringContainsString("status IN ('generating', 'generation_failed')", $consent);
        $switchStart = strpos($consent, "['public_version' => \$versionNumber],");
        $this->assertNotFalse($switchStart, '缺少已公开行切换分支');
        $switchTail = substr($consent, $switchStart);
        $this->assertStringContainsString("status IN ('public', 'contact_hidden') ", $switchTail);
        $this->assertStringNotContainsString("'status' => self::PUBLIC", $switchTail);
        $this->assertStringNotContainsString("'public_id'", $switchTail);
    }

    public function testVisiblePageAndScriptInventoryAlignsToFilemap(): void
    {
        $flow = $this->flow();
        $byPath = $this->filemapByPath();
        $byFid = [];
        foreach ($byPath as $path => $fid) {
            $byFid[$fid] = $path;
        }

        $pages = $this->parseTaggedRecords($flow, 'PAGE');
        $scripts = $this->parseTaggedRecords($flow, 'SCRIPT');
        $shells = $this->parseTaggedRecords($flow, 'SHELL');
        $entries = $this->parseTaggedRecords($flow, 'ENTRY');

        $requiredPageKeys = [
            'home', 'login', 'checkout', 'recovery', 'success', 'orders', 'order',
            'account', 'materials', 'public_material', 'recovered', 'managed_aftersales',
            'historical_aftersales', 'voucher_claim', 'voucher_claim_error', 'voucher_entry_error',
            'voucher_refund', 'poster_page', 'poster_a4', 'poster_phone', 'wxpreview',
            'legal_agreement', 'legal_privacy', 'legal_vas', 'admin_login', 'admin_login_error',
            'admin_home', 'admin_orders', 'admin_refund', 'admin_aftersales',
            'admin_managed_refunds', 'admin_system',
        ];
        $pageKeys = [];
        foreach ($pages as $page) {
            $this->assertArrayHasKey('key', $page);
            $this->assertArrayHasKey('view', $page);
            $this->assertArrayHasKey('fid', $page);
            $this->assertArrayHasKey($page['view'], $byPath, 'PAGE view missing from filemap: ' . $page['view']);
            $this->assertSame($byPath[$page['view']], $page['fid'], 'PAGE fid drifted for ' . $page['view']);
            $pageKeys[] = $page['key'];
        }
        foreach ($requiredPageKeys as $key) {
            $this->assertContains($key, $pageKeys, 'Missing %% PAGE key=' . $key);
        }

        $this->assertNotEmpty($shells);
        foreach (array_merge($shells, $scripts, $entries) as $record) {
            $pathKey = isset($record['view']) ? 'view' : 'path';
            $this->assertArrayHasKey($pathKey, $record);
            $path = $record[$pathKey];
            $this->assertArrayHasKey('fid', $record);
            $this->assertArrayHasKey($path, $byPath, 'Registry path missing from filemap: ' . $path);
            $this->assertSame($byPath[$path], $record['fid'], 'Registry fid drifted for ' . $path);
            $this->assertArrayHasKey($record['fid'], $byFid);
        }

        $this->assertContains('home', $this->scriptParents($scripts));
        $this->assertContains('checkout', $this->scriptParents($scripts));
        $this->assertContains('admin_refund', $this->scriptParents($scripts));

        $pageByKey = [];
        foreach ($pages as $page) {
            $pageByKey[$page['key']] = $page;
        }
        $this->assertSame('/app/payment/checkout', $pageByKey['recovery']['path'] ?? '');
        $this->assertSame('/p/{public_id}', $pageByKey['recovered']['path'] ?? '');
        $this->assertSame('/app/voucher/claim', $pageByKey['voucher_claim_error']['path'] ?? '');
        $this->lacks('checkout_recovery');
        $this->lacks('_recovered');
        $this->lacks('/voucher/claim_error');
        $this->sourceHas('config/routes/payment.php', "\$router->any('/payment/checkout', 'PaymentCheckout@checkout'");
        $this->sourceHas('config/routes/delivery.php', 'ManagedPublic@show');
        $this->sourceHas('config/routes/voucher.php', "\$router->get('/voucher/claim', 'VoucherClaim@claim'");
        $this->sourceHas('controllers/PaymentCheckoutController.php', "pages/payment/recovery");
        $this->sourceHas('controllers/ManagedPublicController.php', "pages/delivery/recovered");
        $this->sourceHas('controllers/VoucherClaimController.php', 'pages/voucher/claim-error');

        $a4Scripts = [];
        foreach ($scripts as $script) {
            if (($script['parent'] ?? '') === 'poster_a4') {
                $a4Scripts[] = $script['path'] ?? '';
            }
        }
        $this->assertContains('assets/weui/js/qrcode.js', $a4Scripts);
        $this->assertContains('track.php', $a4Scripts);
    }

    /**
     * @return array<string,string>
     */
    private function filemapByPath(): array
    {
        $path = dirname(__DIR__, 2) . '/filemap.tsv';
        $this->assertFileExists($path);
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $this->assertNotFalse($lines);
        $this->assertNotEmpty($lines);
        $header = explode("\t", (string) $lines[0]);
        $fidIdx = array_search('fid', $header, true);
        $pathIdx = array_search('path', $header, true);
        $this->assertNotFalse($fidIdx);
        $this->assertNotFalse($pathIdx);
        $map = [];
        for ($i = 1, $n = count($lines); $i < $n; $i++) {
            $cols = explode("\t", (string) $lines[$i]);
            if (!isset($cols[$fidIdx], $cols[$pathIdx]) || $cols[$pathIdx] === '') {
                continue;
            }
            $map[$cols[$pathIdx]] = $cols[$fidIdx];
        }
        $this->assertNotEmpty($map);

        return $map;
    }

    /**
     * @return list<array<string,string>>
     */
    private function parseTaggedRecords(string $flow, string $tag): array
    {
        $records = [];
        $prefix = '%% ' . $tag . ' ';
        foreach (preg_split("/\r\n|\n|\r/", $flow) as $line) {
            if (strpos($line, $prefix) !== 0) {
                continue;
            }
            $payload = substr($line, strlen($prefix));
            $record = [];
            foreach (preg_split('/\s+/', $payload) as $token) {
                if ($token === '' || strpos($token, '=') === false) {
                    continue;
                }
                [$name, $value] = explode('=', $token, 2);
                $record[$name] = $value;
            }
            $this->assertNotEmpty($record, 'Empty ' . $tag . ' record: ' . $line);
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param list<array<string,string>> $scripts
     * @return list<string>
     */
    private function scriptParents(array $scripts): array
    {
        $parents = [];
        foreach ($scripts as $script) {
            if (isset($script['parent'])) {
                $parents[] = $script['parent'];
            }
        }

        return $parents;
    }
}

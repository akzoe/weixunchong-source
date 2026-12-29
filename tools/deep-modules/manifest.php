<?php

declare(strict_types=1);

return [
    'version' => 1,
    'inventory_roots' => ['core', 'controllers', 'admin'],
    'modules_root' => 'core/modules',
    'modules' => [
        'AccountActions' => [
            'root' => ['core/account/AccountActionProjection.php'],
        ],
        'AccountPage' => [
            'root' => ['core/account/AccountPageProjection.php'],
        ],
        'AccountSubject' => [
            'root' => ['core/account/AccountSubjectWriteGuard.php'],
        ],
        'AccountTermination' => [
            'root' => [
                'core/account/AccountTerminationLifecycle.php',
                'core/account/AccountTerminationResult.php',
            ],
        ],
        'AfterSalesIntake' => [
            'root' => [
                'core/aftersales/AfterSalesIntake.php',
                'core/aftersales/AfterSalesIntakeResult.php',
            ],
        ],
        'AlertFiltering' => [
            'root' => ['core/monitoring/AlertFilter.php'],
        ],
        'RuntimeMetrics' => [
            'root' => ['core/monitoring/MetricsCollector.php'],
        ],
        'RuntimeHealth' => [
            'root' => [
                'core/monitoring/HealthCheck.php',
                'core/monitoring/RuntimeHealthCollector.php',
                'core/monitoring/RuntimeHealthFact.php',
                'core/monitoring/RuntimeHealthSnapshot.php',
            ],
            'internal' => ['core/monitoring/DatabaseRuntimeHealthCollector.php'],
        ],
        'ProviderCircuit' => [
            'root' => ['core/stability/CircuitBreaker.php'],
        ],
        'NotifyCircuit' => [
            'root' => [
                'core/stability/CircuitStateStore.php',
                'core/stability/NotifyCircuitBreaker.php',
            ],
            'internal' => ['core/stability/FileCircuitStateStore.php'],
            'test_fixture' => [
                'core/stability/InMemoryCircuitStateStore.php' => 'tests/support/InMemoryCircuitStateStore.php',
            ],
        ],
        'Authentication' => [
            'root' => ['core/security/Auth.php', 'core/security/AccountDeletedException.php'],
        ],
        'Csrf' => [
            'root' => ['core/security/CsrfProtection.php'],
        ],
        'AdminTicket' => [
            'root' => ['core/security/DashboardTicket.php'],
        ],
        'InputSafety' => [
            'root' => ['core/security/InputFilter.php', 'core/security/RasterImageSource.php'],
        ],
        'LogPrivacy' => [
            'root' => ['core/security/LogSanitizer.php'],
        ],
        'RateLimit' => [
            'root' => ['core/security/RateLimiter.php'],
        ],
        'HttpSecurityHeaders' => [
            'root' => ['core/security/SecurityHeaders.php'],
        ],
        'ImageUpload' => [
            'root' => ['core/upload/ImageUpload.php'],
        ],
        'UploadAuthorization' => [
            'root' => ['core/security/UploadToken.php'],
        ],
        'Logging' => [
            'root' => ['core/logging/Logger.php'],
            'internal' => ['core/logging/ChannelLogger.php'],
        ],
        'BacklogMonitoring' => [
            'root' => [
                'core/maintenance/BacklogMonitor.php',
                'core/maintenance/AlertWebhook.php',
            ],
        ],
        'DraftMaintenance' => [
            'root' => ['core/maintenance/DraftGarbageCollector.php'],
        ],
        'HistoricalMaintenance' => [
            'root' => ['core/maintenance/HistoricalDataCleaner.php'],
        ],
        'ErrorReporting' => [
            'root' => ['core/maintenance/SentryBootstrap.php'],
        ],
        'OrderRecords' => [
            'root' => [
                'core/model/AftersalesState.php',
                'core/model/OrderFoundingChannel.php',
                'core/model/OrderState.php',
                'core/model/OrderTimeline.php',
                'core/repository/OrderRepository.php',
            ],
        ],
        'OrderList' => [
            'root' => ['core/service/OrderListProjection.php'],
        ],
        'HomePrefill' => [
            'root' => [
                'core/model/HomeFormFields.php',
                'core/service/HomePrefillService.php',
            ],
            'absorbed' => ['core/service/PrefillSanitizer.php'],
        ],
        'PaymentOperations' => [
            'root' => [
                'core/payment/AdminDirectRefund.php',
                'core/payment/AdminRefundReview.php',
                'core/payment/ManagedRefundExecution.php',
                'core/payment/ManagedPaymentConfirmation.php',
                'core/payment/NotifyFailureClassifier.php',
                'core/payment/PaymentMetadataCodec.php',
                'core/model/PendingVoucherStatus.php',
                'core/payment/AlipayNotifyHandler.php',
                'core/payment/CheckoutContext.php',
                'core/payment/CheckoutGuard.php',
                'core/payment/CheckoutWindow.php',
                'core/payment/CheckoutHandoff.php',
                'core/payment/CheckoutHandoffResult.php',
                'core/payment/PaymentGateway.php',
                'core/payment/PaymentReturn.php',
                'core/payment/PendingVouchersProcessor.php',
                'core/payment/RefundExecutionResult.php',
                'core/payment/RefundExecutionService.php',
                'core/payment/RefundOutcomeGuidance.php',
                'core/payment/RefundGateway.php',
                'core/payment/RefundIntent.php',
                'core/payment/RefundNotifySettlement.php',
                'core/payment/RefundNotifySettlementResult.php',
                'core/payment/RefundsRetryProcessor.php',
                'core/payment/WechatNotifyHandler.php',
                'core/payment/WechatNotifyRequest.php',
                'core/payment/WechatRefundNotifyParser.php',
                'core/payment/WxpayJsapiService.php',
            ],
            'internal' => [
                'core/repository/PaymentIntentRepository.php',
                'core/repository/PendingVoucherRepository.php',
                'core/payment/AlipayGateway.php',
                'core/payment/AlipayRefundGateway.php',
                'core/payment/AlipayService.php',
                'core/payment/CheckoutResumeOutcome.php',
                'core/payment/CheckoutResumeService.php',
                'core/payment/CheckoutPageModel.php',
                'core/repository/DraftRepository.php',
                'core/payment/NotifyStopRetryAudit.php',
                'core/payment/PaymentAmountGuard.php',
                'core/payment/PaymentGatewayFactory.php',
                'core/payment/PaymentMethodCatalog.php',
                'core/payment/RefundManualReviewGate.php',
                'core/payment/WechatH5Gateway.php',
                'core/payment/WechatJsapiGateway.php',
                'core/payment/WechatNativeGateway.php',
                'core/payment/WechatRefundGateway.php',
                'core/payment/WechatRefundResponseVerifier.php',
                'core/payment/WechatRefundService.php',
                'core/payment/WxpayBase.php',
                'core/payment/WxpayH5Service.php',
                'core/payment/WxpayJsapiProvider.php',
                'core/payment/WxpayNativeService.php',
                'core/payment/WxpayNotifyService.php',
            ],
        ],
        'VoucherRecords' => [
            'root' => [
                'core/model/VoucherStatus.php',
                'core/repository/VoucherRepository.php',
            ],
        ],
        'VoucherLifecycle' => [
            'root' => [
                'core/service/AdminVoucherVerification.php',
                'core/model/VoucherEntity.php',
                'core/service/VoucherClaimService.php',
                'core/service/VoucherService.php',
            ],
            'absorbed' => ['core/helper/VoucherHelper.php'],
        ],
        'RefundRecords' => [
            'root' => ['core/repository/RefundRequestRepository.php'],
        ],
        'VoucherRefundIntake' => [
            'root' => [
                'core/voucher-refund/VoucherRefundIntake.php',
                'core/voucher-refund/VoucherRefundIntakeResult.php',
            ],
        ],
        'Submission' => [
            'root' => ['core/service/SubmissionService.php'],
            'internal' => [
                'core/service/AiPolishService.php',
            ],
        ],
        'SmsDelivery' => [
            'root' => ['core/service/SmsDelivery.php'],
            'internal' => ['core/service/SmsService.php', 'core/service/SmsNoticeQueue.php'],
        ],
        'PetMaterialClaim' => [
            'root' => ['core/service/PetMaterialClaim.php'],
        ],
        'MomentsStudio' => [
            'root' => ['core/service/MomentsStudioService.php'],
        ],
        'PublicPoster' => [
            'root' => ['core/poster/PublicPoster.php'],
        ],
        'OrderBenefits' => [
            'root' => ['core/service/OrderBenefitService.php'],
        ],
        'DraftPreview' => [
            'root' => ['core/service/PreviewService.php'],
        ],
        'DraftRecords' => [
            'root' => ['core/service/DraftRecords.php'],
        ],
        'PetMaterialDelivery' => [
            'root' => [
                'core/service/PetMaterialDelivery.php',
                'core/service/PetMaterialArtifactStore.php',
                'core/service/PetMaterialRenderer.php',
                'core/service/PetMaterialSourceImage.php',
                'core/service/PrivateArtifactPurge.php',
                'core/service/PublicExpiryMaintenance.php',
            ],
            'internal' => [
                'core/service/OwnerWorkspaceProjection.php',
            ],
        ],
        'PetMaterialClues' => [
            'root' => ['core/service/PetMaterialClues.php'],
        ],
        'PetMaterialAfterSales' => [
            'root' => ['core/service/PetMaterialAfterSales.php'],
        ],
        'PetMaterialRefund' => [
            'root' => ['core/service/PetMaterialRefund.php'],
        ],
        'SearchSubmission' => [
            'root' => ['core/service/SearchSubmitService.php'],
        ],
        'HttpErrorRecovery' => [
            'root' => ['core/http/ServerErrorRecovery.php'],
        ],
        'AdminCollection' => [
            'root' => ['admin/AdminCollectionWorkbench.php'],
            'internal' => [
                'admin/AdminFilterState.php',
                'admin/AdminCollectionPresentation.php',
            ],
        ],
        'AdminHealth' => [
            'root' => ['admin/AdminHealthInterface.php'],
        ],
        'AdminPage' => [
            'root' => ['admin/AdminPageDefinition.php'],
        ],
        'AdminSecurity' => [
            'root' => [
                'admin/services/AdminActor.php',
                'admin/services/AdminOpService.php',
                'admin/services/DashboardConfig.php',
                'admin/services/WechatAdministrator.php',
            ],
        ],
        'AdminCompensation' => [
            'root' => [
                'admin/AdminCompensation.php',
                'admin/AdminCompensationRefunds.php',
            ],
        ],
    ],
    // check-references 台账：零生产调用方的 classlike 文件在此挂名（path => 保留理由）。
    // 双向闭合：未挂名即红；挂名后一旦有了调用方同样转红（须删声明）。
    'unreferenced' => [
    ],
    'excluded_groups' => [
        [
            'role' => 'framework',
            'reason' => 'Cross-module MVC, configuration, database, request, response, routing, or view infrastructure; moving it adds no hidden business authority and risks runtime contracts.',
            'paths' => [
                'core/Config.php',
                'core/ConfigLoader.php',
                'core/Controller.php',
                'core/Database.php',
                'core/EnvConfig.php',
                'core/EnvDetector.php',
                'core/Request.php',
                'core/OpaqueTokenCodec.php',
                'core/Response.php',
                'core/Router.php',
                'core/SessionBootstrap.php',
                'core/View.php',
            ],
        ],
        [
            'role' => 'adapter',
            'reason' => 'CLI composition or command adapter; reusable policy already crosses a module root, while the invariant audit remains a single operational authority.',
            'paths' => [
                'core/cli/ConsoleKernel.php',
                'core/cli/WxcCommand.php',
                'core/cli/commands/AuditInvariantsCommand.php',
                'core/cli/commands/CleanupHistoricalDataCommand.php',
                'core/cli/commands/MonitorBacklogCommand.php',
                'core/cli/commands/ProcessPetMaterialDeliveriesCommand.php',
                'core/cli/commands/ExpirePublicPetMaterialDeliveriesCommand.php',
                'core/cli/commands/PurgePetMaterialArtifactsCommand.php',
                'core/cli/commands/RecoverExpeditedPetMaterialDeliveriesCommand.php',
                'core/cli/commands/ProcessPendingVouchersCommand.php',
                'core/cli/commands/ProcessSmsNoticesCommand.php',
                'core/cli/commands/ProcessRefundsCommand.php',
                'core/cli/commands/SearchStatusCommand.php',
                'core/cli/commands/SubmitSearchCommand.php',
                'controllers/ManagedPublicController.php',
            ],
        ],
        [
            'role' => 'controller-support',
            'reason' => 'Private HTTP identity and response mapping shared by voucher controller adapters; no independent business authority.',
            'paths' => ['core/controller/VoucherControllerTrait.php'],
        ],
        [
            'role' => 'legacy-vocabulary',
            'reason' => 'Unmigrated pre-module constants/formatter vocabulary; referenced by production code but carrying no independent business authority.',
            'paths' => [
                'core/helper/ViewHelper.php',
                'core/model/PaymentIntentStatus.php',
            ],
        ],
        [
            'role' => 'adapter',
            'reason' => 'Admin dispatcher or HTTP security base adapter that consumes AdminPage and AdminSecurity roots.',
            'paths' => [
                'admin/AdminRouter.php',
                'admin/DashboardController.php',
            ],
        ],
        [
            'role' => 'controller-support',
            'reason' => 'Read-only workspace JSON projection for the admin HTTP adapter; it selects display fields and delegates phone masking to ViewHelper without owning business or funds authority.',
            'paths' => ['admin/AdminWorkspaceResponse.php'],
        ],
        [
            'role' => 'adapter',
            'reason' => 'Final admin HTTP/page adapter; certification requires collection, health, funds, compensation, and audit policy to cross the named roots without changing funds gates.',
            'paths' => [
                'admin/controllers/HomeController.php',
                'admin/controllers/AdminManagedAfterSalesController.php',
                'admin/controllers/ManagedRefundController.php',
                'admin/controllers/OrderController.php',
                'admin/controllers/RefundController.php',
                'admin/controllers/SystemController.php',
            ],
        ],
        [
            'role' => 'adapter',
            'reason' => 'Existing thin HTTP/session/view adapter over the selected account, aftersales, authentication, home, or checkout root.',
            'paths' => [
                'controllers/AccountController.php',
                'controllers/AfterSalesController.php',
                'controllers/AuthController.php',
                'controllers/HomeController.php',
                'controllers/ManagedAfterSalesController.php',
                'controllers/PaymentCheckoutController.php',
            ],
        ],
        [
            'role' => 'adapter',
            'reason' => 'Final HTTP/callback adapter after upload, payment, draft, order, poster, claim, refund, or redemption policy is absorbed by the named module root.',
            'paths' => [
                'controllers/ApiController.php',
                'controllers/BuyController.php',
                'controllers/DraftController.php',
                'controllers/OrderController.php',
                'controllers/PaymentController.php',
                'controllers/PaymentNotifyController.php',
                'controllers/PosterController.php',
                'controllers/UploadController.php',
                'controllers/VoucherClaimController.php',
                'controllers/VoucherRefundController.php',
                'controllers/VoucherUseController.php',
            ],
        ],
    ],
    'procedural_groups' => [
        [
            'role' => 'entrypoint',
            'reason' => 'Private server-to-server WeChat administrator bridge; reached only by the loopback nginx listener and validates the shared key before any session or admin action.',
            'paths' => ['admin/wechat.php'],
        ],
        [
            'role' => 'config',
            'reason' => 'Admin configuration or route array; runtime caller but not a class-like module candidate.',
            'paths' => [
                'admin/config/config.php',
                'admin/config/routes.php',
            ],
        ],
        [
            'role' => 'entrypoint',
            'reason' => 'Admin health endpoint or application entrypoint; reached by nginx/cron, not by in-repo callers.',
            'paths' => [
                'admin/health.php',
                'admin/index.php',
            ],
        ],
        [
            'role' => 'view',
            'reason' => 'Presentation-only admin PHP view/layout/component; remains a covered runtime caller where applicable.',
            'paths' => [
                'admin/views/auth/error.php',
                'admin/views/auth/notice.php',
                'admin/views/components/health-signals.php',
                'admin/views/components/pagination.php',
                'admin/views/home/index.php',
                'admin/views/managed-aftersales/index.php',
                'admin/views/managed-refunds/index.php',
                'admin/views/layout/_ticket-helper.php',
                'admin/views/layout/footer.php',
                'admin/views/layout/header.php',
                'admin/views/layout/sidebar.php',
                'admin/views/orders/index.php',
                'admin/views/refund/index.php',
                'admin/views/system/index.php',
            ],
        ],
        [
            'role' => 'entrypoint',
            'reason' => 'Thin or legacy callback/login/preview script with no named class-like declaration; remains a covered runtime caller.',
            'paths' => [
                'controllers/weixin/callback.php',
                'controllers/weixin/index.php',
                'controllers/weixin/login.php',
                'controllers/wxpreview/index.php',
            ],
        ],
        [
            'role' => 'entrypoint',
            'reason' => 'Procedural Alipay query compatibility script with no named class-like declaration.',
            'paths' => ['core/payment/alipay/query-simple.php'],
        ],
    ],
];

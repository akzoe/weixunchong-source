<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DeepModulesGateContractTest extends TestCase
{
    public function testInventoryClassifiesEveryProductionFile(): void
    {
        $result = $this->runCommand([
            PHP_BINARY,
            'tools/deep-modules/check-inventory.php',
            '--format=json',
            '--require-complete',
        ]);

        self::assertSame(0, $result['exit'], $result['output']);
        $payload = json_decode($result['output'], true);
        self::assertIsArray($payload);
        self::assertSame(0, $payload['unclassified_total']);
        self::assertSame(0, $payload['procedural_unclassified_total']);
        self::assertSame(0, $payload['duplicate_total']);
        self::assertSame(0, $payload['stale_total']);
        self::assertSame($payload['eligible_total'], $payload['migrated_total']);
        self::assertNotEmpty($payload['modules']);
    }

    public function testPaymentOperationsFoundationUsesCallerRequiredRootTypes(): void
    {
        $manifest = require dirname(__DIR__, 2) . '/tools/deep-modules/manifest.php';
        $payment = $manifest['modules']['PaymentOperations'];

        self::assertContains('core/payment/CheckoutPageModel.php', $payment['internal']);
        foreach ([
            'core/payment/AdminDirectRefund.php',
            'core/payment/AdminRefundReview.php',
            'core/payment/PaymentMetadataCodec.php',
            'core/payment/CheckoutContext.php',
            'core/payment/PaymentGateway.php',
            'core/payment/RefundGateway.php',
        ] as $root) {
            self::assertContains($root, $payment['root']);
            self::assertNotContains($root, $payment['internal']);
        }
    }

    public function testVoucherLifecycleIncludesAdminVerificationRoot(): void
    {
        $manifest = require dirname(__DIR__, 2) . '/tools/deep-modules/manifest.php';

        self::assertContains(
            'core/service/AdminVoucherVerification.php',
            $manifest['modules']['VoucherLifecycle']['root']
        );
    }

    public function testPaymentCheckoutWaveUsesLockedRootAndInternalRoles(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'core/payment/CheckoutContext.php' => 'core/modules/PaymentOperations/CheckoutContext.php',
            'core/payment/CheckoutGuard.php' => 'core/modules/PaymentOperations/CheckoutGuard.php',
            'core/payment/CheckoutWindow.php' => 'core/modules/PaymentOperations/CheckoutWindow.php',
            'core/payment/CheckoutHandoff.php' => 'core/modules/PaymentOperations/CheckoutHandoff.php',
            'core/payment/CheckoutHandoffResult.php' => 'core/modules/PaymentOperations/CheckoutHandoffResult.php',
            'core/payment/PaymentGateway.php' => 'core/modules/PaymentOperations/PaymentGateway.php',
            'core/payment/WxpayJsapiService.php' => 'core/modules/PaymentOperations/WxpayJsapiService.php',
            'core/payment/WxpayJsapiProvider.php' => 'core/modules/PaymentOperations/Internal/WxpayJsapiProvider.php',
            'core/payment/AlipayGateway.php' => 'core/modules/PaymentOperations/Internal/AlipayGateway.php',
            'core/payment/CheckoutResumeOutcome.php' => 'core/modules/PaymentOperations/Internal/CheckoutResumeOutcome.php',
            'core/payment/CheckoutResumeService.php' => 'core/modules/PaymentOperations/Internal/CheckoutResumeService.php',
            'core/repository/DraftRepository.php' => 'core/modules/PaymentOperations/Internal/DraftRepository.php',
            'core/payment/PaymentGatewayFactory.php' => 'core/modules/PaymentOperations/Internal/PaymentGatewayFactory.php',
            'core/payment/PaymentMethodCatalog.php' => 'core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php',
            'core/payment/WechatH5Gateway.php' => 'core/modules/PaymentOperations/Internal/WechatH5Gateway.php',
            'core/payment/WechatJsapiGateway.php' => 'core/modules/PaymentOperations/Internal/WechatJsapiGateway.php',
            'core/payment/WechatNativeGateway.php' => 'core/modules/PaymentOperations/Internal/WechatNativeGateway.php',
            'core/payment/WxpayH5Service.php' => 'core/modules/PaymentOperations/Internal/WxpayH5Service.php',
            'core/payment/WxpayNativeService.php' => 'core/modules/PaymentOperations/Internal/WxpayNativeService.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must use its locked PaymentOperations role');
        }
    }

    public function testPaymentCallbackAndPendingWaveUsesLockedRoots(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'core/model/PendingVoucherStatus.php' => 'core/modules/PaymentOperations/PendingVoucherStatus.php',
            'core/payment/AlipayNotifyHandler.php' => 'core/modules/PaymentOperations/AlipayNotifyHandler.php',
            'core/payment/PendingVouchersProcessor.php' => 'core/modules/PaymentOperations/PendingVouchersProcessor.php',
            'core/payment/WechatNotifyHandler.php' => 'core/modules/PaymentOperations/WechatNotifyHandler.php',
            'core/payment/WechatRefundNotifyParser.php' => 'core/modules/PaymentOperations/WechatRefundNotifyParser.php',
            'core/payment/PaymentAmountGuard.php' => 'core/modules/PaymentOperations/Internal/PaymentAmountGuard.php',
            'core/payment/WxpayNotifyService.php' => 'core/modules/PaymentOperations/Internal/WxpayNotifyService.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must use its locked PaymentOperations role');
            self::assertStringNotContainsString(
                'class_alias(',
                (string) file_get_contents($root . '/' . $target),
                $target . ' must not expose a compatibility alias'
            );
        }

        self::assertSame(0, (wxc_test_accessible(new ReflectionMethod(WechatNotifyHandler::class, 'handle')))->getNumberOfParameters());
        self::assertSame(0, (wxc_test_accessible(new ReflectionMethod(WechatRefundNotifyParser::class, 'parseV3')))->getNumberOfParameters());

        foreach (['core', 'controllers', 'admin', 'views', 'config'] as $productionRoot) {
            $productionFiles = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $productionRoot, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($productionFiles as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                self::assertStringNotContainsString(
                    'WechatNotifyService',
                    (string) file_get_contents($file->getPathname()),
                    $file->getPathname() . ' must not restore the retired callback alias'
                );
            }
        }

    }

    public function testVoucherRefundIntakeExposesItsCallerFacingOutcome(): void
    {
        $root = dirname(__DIR__, 2);
        $intake = $root . '/core/modules/VoucherRefundIntake/VoucherRefundIntake.php';
        $result = $root . '/core/modules/VoucherRefundIntake/VoucherRefundIntakeResult.php';

        self::assertFileExists($intake);
        self::assertFileExists($result);
        self::assertFileDoesNotExist($root . '/core/modules/VoucherRefundIntake/Internal/VoucherRefundIntakeResult.php');
        self::assertStringContainsString("'/VoucherRefundIntakeResult.php'", (string) file_get_contents($intake));

        $manifest = require $root . '/tools/deep-modules/manifest.php';
        self::assertContains('core/voucher-refund/VoucherRefundIntake.php', $manifest['modules']['VoucherRefundIntake']['root']);
        self::assertContains('core/voucher-refund/VoucherRefundIntakeResult.php', $manifest['modules']['VoucherRefundIntake']['root']);
        self::assertNotContains(
            'core/voucher-refund/VoucherRefundIntakeResult.php',
            $manifest['modules']['VoucherRefundIntake']['internal'] ?? []
        );
    }

    public function testPaymentRefundWaveUsesLockedRoots(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'core/payment/RefundExecutionResult.php' => 'core/modules/PaymentOperations/RefundExecutionResult.php',
            'core/payment/RefundExecutionService.php' => 'core/modules/PaymentOperations/RefundExecutionService.php',
            'core/payment/RefundGateway.php' => 'core/modules/PaymentOperations/RefundGateway.php',
            'core/payment/RefundIntent.php' => 'core/modules/PaymentOperations/RefundIntent.php',
            'core/payment/RefundNotifySettlement.php' => 'core/modules/PaymentOperations/RefundNotifySettlement.php',
            'core/payment/RefundNotifySettlementResult.php' => 'core/modules/PaymentOperations/RefundNotifySettlementResult.php',
            'core/payment/RefundsRetryProcessor.php' => 'core/modules/PaymentOperations/RefundsRetryProcessor.php',
            'core/payment/AlipayRefundGateway.php' => 'core/modules/PaymentOperations/Internal/AlipayRefundGateway.php',
            'core/payment/RefundManualReviewGate.php' => 'core/modules/PaymentOperations/Internal/RefundManualReviewGate.php',
            'core/payment/WechatRefundGateway.php' => 'core/modules/PaymentOperations/Internal/WechatRefundGateway.php',
            'core/payment/WechatRefundResponseVerifier.php' => 'core/modules/PaymentOperations/Internal/WechatRefundResponseVerifier.php',
            'core/payment/WechatRefundService.php' => 'core/modules/PaymentOperations/Internal/WechatRefundService.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must use its locked PaymentOperations role');
            self::assertStringNotContainsString(
                'class_alias(',
                (string) file_get_contents($root . '/' . $target),
                $target . ' must not expose a compatibility alias'
            );
        }

        foreach (['core', 'controllers', 'admin', 'views', 'config'] as $productionRoot) {
            $productionFiles = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $productionRoot, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($productionFiles as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                foreach (array_keys($moves) as $retiredPath) {
                    foreach ([$retiredPath, 'payment/' . basename($retiredPath)] as $retiredReference) {
                        self::assertStringNotContainsString(
                            $retiredReference,
                            $source,
                            $file->getPathname() . ' must not load a retired refund path'
                        );
                    }
                }
            }
        }

    }

    public function testPaymentSharedImplementationWaveStaysHiddenBehindNineteenRoots(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'core/repository/PaymentIntentRepository.php' => 'core/modules/PaymentOperations/Internal/PaymentIntentRepository.php',
            'core/repository/PendingVoucherRepository.php' => 'core/modules/PaymentOperations/Internal/PendingVoucherRepository.php',
            'core/payment/AlipayService.php' => 'core/modules/PaymentOperations/Internal/AlipayService.php',
            'core/payment/WxpayBase.php' => 'core/modules/PaymentOperations/Internal/WxpayBase.php',
            'core/payment/NotifyStopRetryAudit.php' => 'core/modules/PaymentOperations/Internal/NotifyStopRetryAudit.php',
        ];
        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain live');
            self::assertFileExists($root . '/' . $target, $target . ' must remain hidden implementation');
            self::assertStringNotContainsString('class_alias(', (string) file_get_contents($root . '/' . $target));
        }

        $forbidden = [
            '/Internal/PaymentIntentRepository.php',
            '/Internal/PendingVoucherRepository.php',
            '/Internal/AlipayService.php',
            '/Internal/WxpayBase.php',
            '/Internal/NotifyStopRetryAudit.php',
            'new PaymentIntentRepository',
            'new PendingVoucherRepository',
            'new AlipayService',
            'new WxpayBase',
            'new NotifyStopRetryAudit',
            'extends AlipayService',
            'extends WxpayBase',
            'ReflectionClass(PaymentIntentRepository',
            'ReflectionClass(PendingVoucherRepository',
            'ReflectionClass(AlipayService',
            'ReflectionClass(WxpayBase',
            'ReflectionClass(NotifyStopRetryAudit',
        ];
        foreach (['controllers', 'admin', 'views', 'config'] as $callerRoot) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $callerRoot, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || $file->getPathname() === __FILE__) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                foreach ($forbidden as $dependency) {
                    self::assertStringNotContainsString($dependency, $source, $file->getPathname() . ' must cross a PaymentOperations root');
                }
            }
        }
    }

    public function testAccountAndRecordWaveUsesLockedModuleRootInterfaces(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'core/account/AccountActionProjection.php' => 'core/modules/AccountActions/AccountActionProjection.php',
            'core/account/AccountPageProjection.php' => 'core/modules/AccountPage/AccountPageProjection.php',
            'core/account/AccountTerminationLifecycle.php' => 'core/modules/AccountTermination/AccountTerminationLifecycle.php',
            'core/account/AccountTerminationResult.php' => 'core/modules/AccountTermination/AccountTerminationResult.php',
            'core/aftersales/AfterSalesIntake.php' => 'core/modules/AfterSalesIntake/AfterSalesIntake.php',
            'core/aftersales/AfterSalesIntakeResult.php' => 'core/modules/AfterSalesIntake/AfterSalesIntakeResult.php',
            'core/model/AftersalesState.php' => 'core/modules/OrderRecords/AftersalesState.php',
            'core/model/OrderState.php' => 'core/modules/OrderRecords/OrderState.php',
            'core/repository/OrderRepository.php' => 'core/modules/OrderRecords/OrderRepository.php',
            'core/model/VoucherStatus.php' => 'core/modules/VoucherRecords/VoucherStatus.php',
            'core/repository/VoucherRepository.php' => 'core/modules/VoucherRecords/VoucherRepository.php',
            'core/repository/RefundRequestRepository.php' => 'core/modules/RefundRecords/RefundRequestRepository.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must form the caller-facing module interface');
        }
    }

    public function testServiceJourneyWaveUsesLockedModuleInterfacesAndAbsorbsHelpers(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'core/model/HomeFormFields.php' => 'core/modules/HomePrefill/HomeFormFields.php',
            'core/service/HomePrefillService.php' => 'core/modules/HomePrefill/HomePrefillService.php',
            'core/model/VoucherEntity.php' => 'core/modules/VoucherLifecycle/VoucherEntity.php',
            'core/service/VoucherClaimService.php' => 'core/modules/VoucherLifecycle/VoucherClaimService.php',
            'core/service/VoucherService.php' => 'core/modules/VoucherLifecycle/VoucherService.php',
            'core/service/SubmissionService.php' => 'core/modules/Submission/SubmissionService.php',
            'core/service/AiPolishService.php' => 'core/modules/Submission/Internal/AiPolishService.php',
            'core/service/MomentsStudioService.php' => 'core/modules/MomentsStudio/MomentsStudioService.php',
            'core/service/OrderBenefitService.php' => 'core/modules/OrderBenefits/OrderBenefitService.php',
            'core/service/PreviewService.php' => 'core/modules/DraftPreview/PreviewService.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must use its canonical module path');
        }

        self::assertFileDoesNotExist($root . '/core/service/PrefillSanitizer.php');
        self::assertFileDoesNotExist($root . '/core/helper/VoucherHelper.php');
    }

    public function testAdminAssemblyWaveUsesLockedModuleRootInterfaces(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'admin/AdminCompensationRefunds.php' => 'core/modules/AdminCompensation/AdminCompensationRefunds.php',
            'admin/AdminHealthInterface.php' => 'core/modules/AdminHealth/AdminHealthInterface.php',
            'admin/AdminPageDefinition.php' => 'core/modules/AdminPage/AdminPageDefinition.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must form the caller-facing module interface');
        }

        $callers = [
            'admin/config/routes.php' => 'core/modules/AdminPage/AdminPageDefinition.php',
            'admin/views/layout/header.php' => 'core/modules/AdminPage/AdminPageDefinition.php',
            'admin/views/layout/sidebar.php' => 'core/modules/AdminPage/AdminPageDefinition.php',
            'admin/controllers/HomeController.php' => 'core/modules/AdminHealth/AdminHealthInterface.php',
            'admin/controllers/SystemController.php' => 'core/modules/AdminHealth/AdminHealthInterface.php',
        ];
        self::assertStringContainsString(
            'core/modules/AdminCompensation/AdminCompensationRefunds.php',
            (string) file_get_contents($root . '/admin/controllers/SystemController.php')
        );

        foreach ($callers as $caller => $canonicalRoot) {
            $source = (string) file_get_contents($root . '/' . $caller);
            self::assertStringContainsString($canonicalRoot, $source, $caller . ' must load the canonical module root');
            foreach ([
                "__DIR__ . '/../AdminHealthInterface.php'",
                "__DIR__ . '/../AdminPageDefinition.php'",
                "__DIR__ . '/../../AdminPageDefinition.php'",
            ] as $historicalRequire) {
                self::assertStringNotContainsString($historicalRequire, $source, $caller . ' must not load a historical Admin path');
            }
        }
    }

    public function testAdminCollectionWaveUsesOneRootInterfaceAndHiddenImplementation(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'admin/AdminCollectionWorkbench.php' => 'core/modules/AdminCollection/AdminCollectionWorkbench.php',
            'admin/AdminFilterState.php' => 'core/modules/AdminCollection/Internal/AdminFilterState.php',
            'admin/AdminCollectionPresentation.php' => 'core/modules/AdminCollection/Internal/AdminCollectionPresentation.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must use its locked module role');
        }

        foreach (['admin/controllers/OrderController.php', 'admin/controllers/RefundController.php'] as $caller) {
            $source = (string) file_get_contents($root . '/' . $caller);
            self::assertStringContainsString(
                'core/modules/AdminCollection/AdminCollectionWorkbench.php',
                $source,
                $caller . ' must load the collection root interface'
            );
        }

    }

    public function testAdminSecurityWaveUsesThreeRootInterfacesAndCanonicalCallers(): void
    {
        $root = dirname(__DIR__, 2);
        $moves = [
            'admin/services/AdminActor.php' => 'core/modules/AdminSecurity/AdminActor.php',
            'admin/services/DashboardConfig.php' => 'core/modules/AdminSecurity/DashboardConfig.php',
            'admin/services/AdminOpService.php' => 'core/modules/AdminSecurity/AdminOpService.php',
        ];

        foreach ($moves as $source => $target) {
            self::assertFileDoesNotExist($root . '/' . $source, $source . ' must not remain as a forwarding layer');
            self::assertFileExists($root . '/' . $target, $target . ' must form the caller-facing module interface');
        }

        $callers = [
            'admin/DashboardController.php' => 'core/modules/AdminSecurity/AdminOpService.php',
            'admin/index.php' => 'core/modules/AdminSecurity/DashboardConfig.php',
        ];

        foreach ($callers as $caller => $canonicalRoot) {
            $source = (string) file_get_contents($root . '/' . $caller);
            self::assertStringContainsString($canonicalRoot, $source, $caller . ' must load the canonical AdminSecurity root');
            self::assertStringNotContainsString('/services/AdminOpService.php', $source, $caller . ' must not load the historical service path');
            self::assertStringNotContainsString('/services/DashboardConfig.php', $source, $caller . ' must not load the historical service path');
        }

        $orderController = (string) file_get_contents($root . '/admin/controllers/OrderController.php');
        $businessRoots = [
            'core/modules/PaymentOperations/AdminDirectRefund.php',
            'core/modules/VoucherLifecycle/AdminVoucherVerification.php',
        ];
        foreach ($businessRoots as $businessRoot) {
            self::assertStringContainsString(
                $businessRoot,
                $orderController,
                'OrderController must load its caller-facing business root'
            );
        }

        foreach ([
            'core/modules/PaymentOperations/AdminDirectRefund.php',
            'core/modules/VoucherLifecycle/AdminVoucherVerification.php',
        ] as $businessRoot) {
            $source = (string) file_get_contents($root . '/' . $businessRoot);
            self::assertStringContainsString(
                '../AdminSecurity/AdminOpService.php',
                $source,
                $businessRoot . ' must own its AdminSecurity dependency'
            );
            self::assertStringNotContainsString(
                '/services/AdminOpService.php',
                $source,
                $businessRoot . ' must not load the historical service path'
            );
        }
    }

    public function testComposerExposesDynamicBoundaryAndCycleCommands(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true
        );

        self::assertIsArray($composer);
        self::assertSame(
            'php tools/deep-modules/check-inventory.php --format=summary',
            $composer['scripts']['deep-modules:inventory']
        );
        self::assertStringContainsString(
            '--production-roots=core,controllers,admin,views,config',
            $composer['scripts']['deep-modules:boundaries']
        );
        self::assertStringContainsString(
            '--entrypoints=index.php,track.php,bin/console',
            $composer['scripts']['deep-modules:boundaries']
        );
        self::assertSame(
            'php tools/deep-modules/check-module-cycles.php --modules-root=core/modules',
            $composer['scripts']['deep-modules:cycles']
        );
        self::assertSame(
            'bash tools/deep-modules/probe-php74.sh',
            $composer['scripts']['deep-modules:probe-php74']
        );
        self::assertStringContainsString(
            'tools/deep-modules/check-references.php',
            $composer['scripts']['deep-modules:references']
        );
        self::assertSame(
            ['@deep-modules:inventory', '@deep-modules:boundaries', '@deep-modules:cycles', '@deep-modules:references'],
            $composer['scripts']['deep-modules']
        );

        $boundary = (string) file_get_contents(
            dirname(__DIR__, 2) . '/tools/deep-modules/check-module-boundaries.php'
        );
        self::assertStringContainsString('glob($modulesPath', $boundary);
        self::assertStringContainsString('--fail-on-uncovered', $boundary);
        self::assertStringNotContainsString('baseline', strtolower($boundary));

        $probe = (string) file_get_contents(
            dirname(__DIR__, 2) . '/tools/deep-modules/probe-php74.sh'
        );
        self::assertStringContainsString(
            'core/modules/PaymentOperations/DeepModulesTestInversionProbe.php',
            $probe,
            'The production-to-test probe must exercise production code inside a module'
        );
        foreach ([
            'production to test class',
            'production to test function',
            'production to test constant',
            'production includes test',
        ] as $probeLabel) {
            self::assertStringContainsString($probeLabel, $probe);
        }
    }

    public function testPublicCommandExecutesInventoryBoundaryAndCycleAnalyzers(): void
    {
        $root = dirname(__DIR__, 2);
        $composerPhar = $root . '/composer.phar';
        $command = is_file($composerPhar)
            ? [PHP_BINARY, $composerPhar, 'deep-modules']
            : ['composer', 'deep-modules'];
        $result = $this->runCommand($command);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('Deep-module inventory:', $result['output']);
        self::assertStringContainsString('Application boundary check passed', $result['output']);
        self::assertStringContainsString('Deep-module cycle check passed', $result['output']);
        self::assertStringContainsString('Deep-module references:', $result['output']);
    }

    /**
     * YAGNI 闸：零生产调用方的 classlike 必须删除或写入 manifest unreferenced
     * 声明（双向闭合——声明了又长出调用方同样红）；modules_root 下只允许
     * 含 .php 的模块目录与 README.md。
     */
    public function testReferencesGateReportsNoUndeclaredDeadClasslikesOrStrays(): void
    {
        $result = $this->runCommand([
            PHP_BINARY,
            'tools/deep-modules/check-references.php',
            '--format=json',
        ]);

        self::assertSame(0, $result['exit'], $result['output']);
        $payload = json_decode($result['output'], true);
        self::assertIsArray($payload);
        self::assertSame(0, $payload['undeclared_unreferenced_total']);
        self::assertSame(0, $payload['declared_now_referenced_total']);
        self::assertSame(0, $payload['stale_unreferenced_total']);
        self::assertSame(0, $payload['stray_dir_total']);
        self::assertSame(0, $payload['stray_file_total']);
        self::assertSame(0, $payload['parse_error_total']);
        self::assertGreaterThan(150, $payload['classlike_total']);
    }

    public function testReleaseVerificationRunsDeepModulesOnPinnedPhp74(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true
        );

        self::assertIsArray($composer);
        self::assertSame(
            'bash tools/ci-php74-deep-modules.sh',
            $composer['scripts']['ci:php74-deep-modules']
        );
        self::assertContains('@ci:php74-deep-modules', $composer['scripts']['ci']);
        self::assertLessThan(
            array_search('@ci:php74-syntax', $composer['scripts']['ci'], true),
            array_search('@ci:php74-deep-modules', $composer['scripts']['ci'], true)
        );
        self::assertFileExists(dirname(__DIR__, 2) . '/tools/ci-php74-deep-modules.sh');
    }

    /**
     * @param list<string> $parts
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $parts): array
    {
        $command = implode(' ', array_map('escapeshellarg', $parts)) . ' 2>&1';
        $lines = [];
        $exitCode = 0;
        exec($command, $lines, $exitCode);

        return [
            'exit' => $exitCode,
            'output' => implode("\n", $lines),
        ];
    }
}

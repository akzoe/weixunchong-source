<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ArchitectureDocumentationContractTest extends TestCase
{
    private const EVIDENCE_SOURCES = [
        'bin/console',
        'core/cli/ConsoleKernel.php',
        'tasks/crontab.example',
        'deploy/nginx-rewrite.conf',
        'config/routes.php',
        'config/routes/delivery.php',
        'core/Response.php',
        'admin/index.php',
        'admin/health.php',
        'core/modules/HttpSecurityHeaders/SecurityHeaders.php',
        'core/modules/RuntimeHealth/HealthCheck.php',
        'core/modules/AdminCollection/AdminCollectionWorkbench.php',
        'core/modules/AdminHealth/AdminHealthInterface.php',
        'core/modules/PaymentOperations/RefundsRetryProcessor.php',
        'core/cli/commands/ProcessPetMaterialDeliveriesCommand.php',
        'controllers/ManagedPublicController.php',
        'controllers/PosterController.php',
        'controllers/PaymentNotifyController.php',
        'controllers/PaymentController.php',
        'core/modules/Csrf/CsrfProtection.php',
        'core/modules/PaymentOperations/PaymentReturn.php',
        'core/modules/PaymentOperations/RefundNotifySettlement.php',
        'config/routes/payment.php',
    ];

    private function architecture(): string
    {
        $path = dirname(__DIR__, 2) . '/docs/architecture.mmd';
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function has(string $needle): void
    {
        $this->assertStringContainsString($needle, $this->architecture(), 'Missing documented architecture fact: ' . $needle);
    }

    private function lacks(string $needle): void
    {
        $this->assertStringNotContainsString($needle, $this->architecture(), 'Obsolete architecture fact remains: ' . $needle);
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

    public function testEvidenceComesFromRuntimeStructureRatherThanPresentationCopy(): void
    {
        foreach (self::EVIDENCE_SOURCES as $source) {
            $this->assertStringNotContainsString('/views/', '/' . $source);
            $this->assertStringNotContainsString('/assets/', '/' . $source);
        }
    }

    public function testDeletedCoreDirectoriesAreNotDocumented(): void
    {
        $this->lacks('core/security');
        $this->lacks('core/service');
        $this->lacks('core/repository');
        $this->lacks('core/monitoring');
        $this->lacks('6 cron commands');
        $this->has('core/modules');
        $this->sourceHas('config/routes.php', "'delivery'");
        $this->sourceHas('config/routes.php', "'api'");
        $this->sourceHas('config/routes.php', "'account'");
    }

    public function testConsoleRegistersCommandsAndKernelOnlyBoots(): void
    {
        $this->has('bin/console registers commands');
        $this->has('ConsoleKernel boot only');
        $this->has('12 commands: 11 cron + search:status');
        $this->has('search:status is read-only');
        $this->sourceHas('core/cli/ConsoleKernel.php', 'public static function boot()');
        $console = $this->source('bin/console');
        $this->assertStringContainsString('ConsoleKernel::boot();', $console);
        $this->assertStringContainsString('$app->add(new ProcessPetMaterialDeliveriesCommand())', $console);
        $this->assertStringContainsString('$app->add(new SearchStatusCommand())', $console);
        $this->assertSame(
            12,
            preg_match_all('/\$app->add\(new [A-Za-z0-9_]+Command\(\)\)/', $console),
            'bin/console must register exactly 12 commands'
        );
        $kernel = $this->source('core/cli/ConsoleKernel.php');
        $this->assertStringNotContainsString('$app->add', $kernel);
        $this->sourceHas('core/cli/commands/ProcessPetMaterialDeliveriesCommand.php', "protected static \$defaultName = 'delivery:process'");
        $crontab = $this->source('tasks/crontab.example');
        foreach ([
            'queue:process',
            'delivery:process',
            'delivery:expire-public',
            'delivery:purge-artifacts',
            'delivery:recover-expedited',
            'sms:process',
            'refund:process',
            'backlog:monitor',
            'db:cleanup',
            'search:submit',
            'audit:invariants',
        ] as $command) {
            $this->assertStringContainsString($command, $crontab, 'crontab missing ' . $command);
        }
        $this->assertStringNotContainsString('search:status', $crontab);
    }

    public function testPublicMaterialsSplitHistoricPosterAndManagedPublicId(): void
    {
        $this->has('public whitelist: page + haibao');
        $this->has('public whitelist: /p/{public_id}');
        $this->has('PosterController');
        $this->has('ManagedPublicController');
        $this->sourceHas('deploy/nginx-rewrite.conf', '/p/');
        $this->sourceHas('deploy/nginx-rewrite.conf', 'PosterController');
        $this->sourceHas('config/routes/delivery.php', 'ManagedPublic@show');
        $this->sourceHas('controllers/ManagedPublicController.php', 'class ManagedPublicController');
        $this->sourceHas('controllers/PosterController.php', 'class PosterController');
    }

    public function testThinLegacyAndSecurityAndHealthWiring(): void
    {
        $this->has('wxpreview + weixin 302 + notify 410 + track.php');
        $this->has('SecurityHeaders via Response::send');
        $this->has('SecurityHeaders::send in admin/index.php');
        $this->has('RuntimeHealth HealthCheck');
        $this->has('AdminCollectionWorkbench');
        $this->has('RefundsRetryProcessor');
        $this->has('PetMaterialDelivery');
        $this->has('Browser return is not payment truth');
        $this->has('18 front *Controller.php');
        $this->has('6 admin controllers');
        $this->has('CsrfProtection');
        $this->has('PaymentNotifyController');
        $this->has('GET /app/payment/check-status');
        $this->has('PaymentReturn');
        $this->has('RefundNotifySettlement');
        $this->has('Graph index excludes deploy/ and bin/');
        $this->has('wx_pet_delivery_jobs');
        $this->sourceHas('config/routes/payment.php', "\$router->get('/payment/check-status', 'Payment@checkStatus'");
        $this->sourceHas('controllers/PaymentNotifyController.php', 'class PaymentNotifyController');
        $this->sourceHas('controllers/PaymentController.php', 'function checkStatus');
        $this->sourceHas('core/modules/Csrf/CsrfProtection.php', 'class CsrfProtection');
        $this->sourceHas('core/modules/PaymentOperations/PaymentReturn.php', 'final class PaymentReturn');
        $this->sourceHas('core/modules/PaymentOperations/RefundNotifySettlement.php', 'class RefundNotifySettlement');
        $this->sourceHas('deploy/nginx-rewrite.conf', 'return 410');
        $this->sourceHas('deploy/nginx-rewrite.conf', '/app/login');
        $this->sourceHas('core/Response.php', 'SecurityHeaders::send()');
        $this->sourceHas('admin/index.php', 'SecurityHeaders::send()');
        $this->sourceHas('admin/health.php', 'HealthCheck::buildPayload');
        $this->sourceHas('core/modules/RuntimeHealth/HealthCheck.php', 'class HealthCheck');
        $this->sourceHas('core/modules/AdminCollection/AdminCollectionWorkbench.php', 'class AdminCollectionWorkbench');
        $this->sourceHas('core/modules/AdminHealth/AdminHealthInterface.php', 'class AdminHealthInterface');
        $this->sourceHas('core/modules/PaymentOperations/RefundsRetryProcessor.php', 'class RefundsRetryProcessor');
        $this->sourceHas('core/modules/HttpSecurityHeaders/SecurityHeaders.php', 'class SecurityHeaders');
    }

    public function testDesignLawMatchesLightWeuiAndSharedCommonCss(): void
    {
        $this->has('common.css is shared by front and admin visible pages');
        $this->has('Never Dark-mode');
        $this->has('--weui-BRAND');
        $this->has('--common-FG-BRAND');
        $this->has('不要按背景切换深色菜单');
        $this->lacks('WeUI demo');
        $this->lacks('深色或浅色菜单方案');
        $this->has('Updated: 2026-09-30');
    }
    public function testRuntimeDiagramPinsModuleRootsNotCoreService(): void
    {
        $path = dirname(__DIR__, 2) . '/docs/architecture.mmd';
        $this->assertFileExists($path);
        $arch = (string) file_get_contents($path);
        $head = explode('%% Design Law', $arch, 2)[0];
        $render = (string) preg_replace('/^%%.*$/m', '', $head);

        $this->assertStringContainsString('subgraph liveModules', $render);
        $this->assertStringContainsString('subgraph historicModules', $render);
        $this->assertStringContainsString('PaymentOperations', $render);
        $this->assertStringContainsString('PetMaterialDelivery', $render);
        $this->assertStringContainsString('AfterSalesIntake', $render);
        $this->assertStringContainsString('AccountActions', $render);
        $this->assertStringContainsString('AccountPage', $render);
        $this->assertStringContainsString('MomentsStudio', $render);
        $this->assertStringContainsString('VoucherLifecycle', $render);
        $this->assertStringContainsString('PublicPoster', $render);
        $this->assertStringContainsString('禁止汇流', $render);
        $this->assertStringContainsString('signed payment/refund notify', $render);
        $this->assertStringContainsString('adapter', $render);
        $this->assertStringContainsString('AdminHealth', $render);
        $this->assertStringContainsString('AdminCollection', $render);
        $this->assertStringContainsString('AdminCompensation', $render);
        $this->assertStringContainsString('AdminControllers --> PetMat', $render);
        $this->assertStringNotContainsString('AdminControllers --> AfterSales', $render);
        $this->assertStringContainsString('Commands --> Records', $render);
        $this->assertStringContainsString('Commands --> Database', $render);

        $this->assertStringNotContainsString('core/service', $render);
        $this->assertStringNotContainsString('core/payment gateways', $render);
        $this->assertStringNotContainsString('AdminControllers --> Repositories', $render);
        $this->assertStringNotContainsString('Controllers --> Services', $render);
        $this->assertStringNotContainsString('AdminCollectionPresentation', $render);
        $this->assertDoesNotMatchRegularExpression('/^sequenceDiagram/m', $render);
        $this->assertStringNotContainsString('浏览器成功回跳', $render);

        $flow = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/flow-business.mmd');
        $this->assertStringContainsString('subgraph liveLine', $flow);
        $this->assertStringContainsString('禁止接入现行产线', $flow);
    }

    public function testSignedNotifyConfirmsManagedDeliveryBeforeHistoricVoucher(): void
    {
        foreach ([
            'core/modules/PaymentOperations/WechatNotifyHandler.php',
            'core/modules/PaymentOperations/AlipayNotifyHandler.php',
        ] as $relative) {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
            $confirm = strpos($src, 'ManagedPaymentConfirmation::confirm(');
            $voucher = strpos($src, 'VoucherService::createVoucher');
            $this->assertNotFalse($confirm, $relative . ' must confirm managed delivery');
            $this->assertNotFalse($voucher, $relative . ' must keep historic voucher fallback');
            $this->assertLessThan(
                $voucher,
                $confirm,
                $relative . ' must not issue a voucher before Dual delivery confirmation'
            );
        }
    }

    public function testCoreServiceIsNotAProductionLayer(): void
    {
        $serviceDir = dirname(__DIR__, 2) . '/core/service';
        $this->assertDirectoryDoesNotExist($serviceDir);
    }

    public function testAccountAndAdminHomeAdaptersDoNotOwnSql(): void
    {
        $root = dirname(__DIR__, 2);
        $account = (string) file_get_contents($root . '/controllers/AccountController.php');
        $home = (string) file_get_contents($root . '/admin/controllers/HomeController.php');
        $this->assertStringContainsString('AccountPageProjection::profileForOpenid', $account);
        $this->assertStringNotContainsString('FROM wx_users', $account);
        $this->assertStringContainsString('AdminHealthInterface::homeBoard($this->db)', $home);
        $this->assertStringNotContainsString('FROM wx_voucher', $home);
    }

    public function testThinLegacyAndAdminCollectionsDoNotOwnLookupSql(): void
    {
        $root = dirname(__DIR__, 2);
        $preview = (string) file_get_contents($root . '/controllers/wxpreview/index.php');
        $refund = (string) file_get_contents($root . '/admin/controllers/RefundController.php');
        $orders = (string) file_get_contents($root . '/admin/controllers/OrderController.php');
        $this->assertStringContainsString('MomentsStudioService::paidUsingOrderForOwner', $preview);
        $this->assertStringNotContainsString('FROM wx_submitted_info', $preview);
        $this->assertStringContainsString('refundStatusSummary', $refund);
        $this->assertStringNotContainsString('FROM wx_refund_requests', $refund);
        $this->assertStringContainsString('voucherStatusCounts', $orders);
        $this->assertStringNotContainsString('GROUP BY status', $orders);
    }

    public function testAdminSystemAdapterDoesNotOwnIndexSql(): void
    {
        $system = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/controllers/SystemController.php');
        $this->assertStringContainsString('AdminHealthInterface::voucherIndexStatus', $system);
        $this->assertStringContainsString('AdminHealthInterface::runtimeEnvironment', $system);
        $this->assertStringContainsString('AdminHealthInterface::recentAdminLogs', $system);
        $this->assertStringNotContainsString('SHOW INDEX', $system);
        $this->assertStringNotContainsString('SELECT VERSION()', $system);
        $this->assertStringNotContainsString("glob(\$logDir", $system);
    }

    public function testSearchStatusCommandReadsThroughOrderRepository(): void
    {
        $command = (string) file_get_contents(dirname(__DIR__, 2) . '/core/cli/commands/SearchStatusCommand.php');
        $this->assertStringContainsString('OrderRepository', $command);
        $this->assertStringContainsString('countSearchSubmittedByDay', $command);
        $this->assertStringContainsString('sampleRecentSearchSubmittedOrderNumbers', $command);
        $this->assertDoesNotMatchRegularExpression('/\bFROM\s+wx_/i', $command);
    }

    public function testOnlyAuditInvariantsCommandOwnsCliWxSql(): void
    {
        $root = dirname(__DIR__, 2);
        $dir = $root . '/core/cli/commands';
        $allowed = 'AuditInvariantsCommand.php';
        foreach (scandir($dir) ?: [] as $name) {
            if (substr($name, -4) !== '.php') {
                continue;
            }
            $src = (string) file_get_contents($dir . '/' . $name);
            if ($name === $allowed) {
                foreach ([
                    'voucher_status_illegal',
                    'voucher_used_missing_use_time',
                    'voucher_refunded_missing_refund_time',
                    'voucher_refund_state_missing_request',
                    'refund_completed_voucher_still_active',
                    'refund_amount_out_of_range',
                    'refund_status_illegal',
                    'order_state_illegal',
                ] as $check) {
                    $this->assertStringContainsString("'" . $check . "'", $src, $name . ' missing ' . $check);
                }
                $this->assertMatchesRegularExpression('/\bFROM\s+wx_/i', $src);
                continue;
            }
            $this->assertDoesNotMatchRegularExpression(
                '/\bFROM\s+wx_/i',
                $src,
                $name . ' must call module roots instead of owning wx_* SQL'
            );
        }

        $arch = (string) file_get_contents($root . '/docs/architecture.mmd');
        $this->assertStringContainsString('audit:invariants is the read-only fund census', $arch);
    }

    public function testHttpAdaptersDoNotImportInternalOrOwnWxSql(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['controllers', 'admin/controllers'] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }
                $src = (string) file_get_contents($fileInfo->getPathname());
                $rel = ltrim(str_replace($root, '', $fileInfo->getPathname()), '/');
                $this->assertStringNotContainsString('/Internal/', $src, $rel . ' must call module roots only');
                $this->assertDoesNotMatchRegularExpression(
                    '/\bFROM\s+wx_/i',
                    $src,
                    $rel . ' must not own wx_* lookup SQL'
                );
            }
        }
    }

    public function testViewsConfigAndHealthDoNotImportInternal(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['views', 'config'] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }
                $src = (string) file_get_contents($fileInfo->getPathname());
                $rel = ltrim(str_replace($root, '', $fileInfo->getPathname()), '/');
                $this->assertStringNotContainsString('/Internal/', $src, $rel);
            }
        }
        $health = (string) file_get_contents($root . '/admin/health.php');
        $this->assertStringNotContainsString('/Internal/', $health);
    }

    public function testModuleRootsDoNotImportSiblingInternal(): void
    {
        $modules = dirname(__DIR__, 2) . '/core/modules';
        $files = glob($modules . '/*/*.php') ?: [];
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            $module = basename(dirname($file));
            $rel = 'core/modules/' . $module . '/' . basename($file);
            if (preg_match_all('#/[A-Za-z0-9_]+/Internal/#', $src, $matches)) {
                foreach ($matches[0] as $fragment) {
                    if (strpos($fragment, '/' . $module . '/Internal/') !== false) {
                        continue;
                    }
                    $this->fail($rel . ' imports sibling Internal: ' . $fragment);
                }
            }
        }

        $managed = (string) file_get_contents($modules . '/PaymentOperations/ManagedRefundExecution.php');
        $this->assertStringContainsString("__DIR__ . '/Internal/AlipayRefundGateway.php'", $managed);
        $this->assertStringNotContainsString('../PaymentOperations/Internal/', $managed);
    }
}

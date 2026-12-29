<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PublishSurfaceGoneContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    public function testPublishHttpSurfaceIsAbsent(): void
    {
        foreach ([
            'controllers/PublishController.php',
            'config/routes/publish.php',
            'views/pages/publish/form.php',
            'assets/js/publish-form.js',
            'assets/js/pages/publish-submit.js',
            'assets/js/pages/publish-persistence.js',
            'assets/js/pages/publish-feedback.js',
            'views/components/voucher/species-selector.php',
            'tools/e2e-chrome/groups/publish-integrity.js',
        ] as $relative) {
            self::assertFileDoesNotExist(self::ROOT . '/' . $relative, $relative . ' must stay deleted');
        }

        self::assertFileExists(self::ROOT . '/assets/js/pages/publish-city-picker.js');

        $routes = (string) file_get_contents(self::ROOT . '/config/routes.php');
        self::assertStringNotContainsString("'publish'", $routes);

        $voucherRoutes = (string) file_get_contents(self::ROOT . '/config/routes/voucher.php');
        self::assertStringNotContainsString('/voucher/redeem', $voucherRoutes);

        $list = (string) file_get_contents(self::ROOT . '/views/pages/order/list.php');
        self::assertStringNotContainsString('去填写', $list);
        self::assertStringNotContainsString('/app/publish', $list);

        foreach ([
            'core/Controller.php',
            'controllers/PaymentController.php',
            'core/modules/PaymentOperations/PaymentReturn.php',
            'controllers/VoucherUseController.php',
            'tools/dev-preview-hub.php',
            'tools/deep-modules/manifest.php',
            'tools/e2e-chrome/p02-p38-screenshots.js',
            'tools/e2e-chrome/interaction-points.js',
        ] as $relative) {
            self::assertStringNotContainsString('/app/publish', (string) file_get_contents(self::ROOT . '/' . $relative), $relative);
        }

        $sitemap = (string) file_get_contents(self::ROOT . '/sitemap.html');
        self::assertStringNotContainsString('href="/app/publish', $sitemap);
        self::assertStringNotContainsString('JS /app/assets/js/publish-form.js', $sitemap);
        self::assertStringContainsString('JS /app/assets/js/pages/publish-city-picker.js', $sitemap);
        self::assertStringContainsString('410 /app/publish', $sitemap);
        self::assertStringContainsString('410 /app/voucher/redeem', $sitemap);

        $manifest = (string) file_get_contents(self::ROOT . '/tools/deep-modules/manifest.php');
        self::assertStringNotContainsString('controllers/PublishController.php', $manifest);
    }
}

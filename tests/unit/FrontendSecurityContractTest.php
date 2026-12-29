<?php

use PHPUnit\Framework\TestCase;

final class FrontendSecurityContractTest extends TestCase
{
    public function testHomeDoesNotRetainNearbyBroadcastDataFlow(): void
    {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/assets/js/pages/home.js');
        $controller = (string) file_get_contents($root . '/controllers/HomeController.php');

        self::assertStringNotContainsString('renderNearbyItem(', $js);
        self::assertStringNotContainsString('/app/home/top-info', $js);
        self::assertStringNotContainsString('fetchTopInfo', $controller);
    }

    public function testFrontendFocusRingsRemainVisibleOnFormControls(): void
    {
        $weui = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/weui/css/weui.css');
        $common = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/css/common.css');

        // WeUI CSS defines form control base styles
        self::assertStringContainsString('.weui-input{', $weui);
        self::assertStringContainsString('.weui-textarea{', $weui);
        // Business CSS adds focus-visible styles with brand color
        self::assertStringContainsString(':focus-visible', $common);
        self::assertStringContainsString('var(--ds-primary)', $common);
    }

    public function testHomeAndOrderMarkupAvoidInvalidInlineBlockNesting(): void
    {
        $root = dirname(__DIR__, 2);
        $home = (string) file_get_contents($root . '/views/pages/home/index.php');
        $violations = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/views', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            $relative = substr($path, strlen($root) + 1);
            $source = (string) file_get_contents($path);
            if (preg_match('/<span\b[^>]*\bflow-row-main\b[^>]*>\s*<p\b/i', $source)) {
                $violations[] = $relative;
            }
        }

        self::assertStringNotContainsString('<button class="weui-cell weui-cell_access location-button" id="heroLocation" type="button">' . "\n" . '                    <div', $home);
        self::assertSame([], $violations, 'flow-row-main containing block children must use div, not span');
    }

    public function testRetiredLocationApiHasNoRouteOrControllerEntry(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = (string) file_get_contents($root . '/config/routes/api.php');
        $controller = (string) file_get_contents($root . '/controllers/ApiController.php');

        self::assertStringNotContainsString('/api/location', $routes);
        self::assertStringNotContainsString('function location(', $controller);
    }

    public function testWeuiDemoAssetsAreExcludedFromDeploy(): void
    {
        $deployignore = (string) file_get_contents(dirname(__DIR__, 2) . '/.deployignore');

        foreach (['assets/weui-v2/', 'assets/weui-v3/', 'assets/weui-v4/'] as $removedPackage) {
            self::assertStringContainsString($removedPackage, $deployignore);
        }
    }
}

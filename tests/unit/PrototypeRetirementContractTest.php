<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PrototypeRetirementContractTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testPrototypeDirectoryHasNoRouteOrController(): void
    {
        $routes = (string) file_get_contents(self::ROOT . '/config/routes/home.php');

        self::assertStringNotContainsString("'/prototypes'", $routes);
        self::assertStringNotContainsString('PrototypeDirectory@', $routes);
        self::assertFileDoesNotExist(self::ROOT . '/controllers/PrototypeDirectoryController.php');
        self::assertFileDoesNotExist(self::ROOT . '/views/pages/prototypes/index.php');

        $router = new Router();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/prototypes';
        $response = $router->dispatch(new Request());
        ob_start();
        $response->send();
        ob_end_clean();
        self::assertSame(404, http_response_code());
    }

    public function testRetiredPrototypeVariantsRemainAbsent(): void
    {
        foreach ([
            'admin/prototypes/login-home/AdminPrototypeData.php',
            'admin/prototypes/login-home/home-a.php',
            'admin/prototypes/login-home/home-b.php',
            'admin/prototypes/login-home/home-c.php',
            'admin/prototypes/login-home/login-a.php',
            'admin/prototypes/login-home/login-b.php',
            'admin/prototypes/login-home/login-c.php',
            'admin/prototypes/login-home/router.php',
            'admin/views/system/prototype-a.php',
            'admin/views/system/prototype-b.php',
            'admin/views/system/prototype-c.php',
            'views/pages/account/_prototype-a.php',
            'views/pages/account/_prototype-b.php',
            'views/pages/account/_prototype-c.php',
            'views/pages/account/_prototype-switcher.php',
            'views/pages/after-sales/apply-prototype-a.php',
            'views/pages/after-sales/apply-prototype-b.php',
            'views/pages/after-sales/apply-prototype-c.php',
            'views/pages/auth/wechat-prototype-a.php',
            'views/pages/auth/wechat-prototype-b.php',
            'views/pages/auth/wechat-prototype-c.php',
            'views/pages/home/index-prototype-a.php',
            'views/pages/home/index-prototype-b.php',
            'views/pages/home/index-prototype-c.php',
            'views/pages/poster/_prototype-qr.php',
            'views/pages/poster/a4-proto-a.php',
            'views/pages/poster/a4-proto-b.php',
            'views/pages/poster/a4-proto-c.php',
            'views/pages/poster/page-proto-a.php',
            'views/pages/poster/page-proto-b.php',
            'views/pages/poster/page-proto-c.php',
            'views/pages/poster/phone-proto-a.php',
            'views/pages/poster/phone-proto-b.php',
            'views/pages/poster/phone-proto-c.php',
            'views/pages/voucher/refund-prototype-a.php',
            'views/pages/voucher/refund-prototype-b.php',
            'views/pages/voucher/refund-prototype-c.php',
        ] as $path) {
            self::assertFileDoesNotExist(self::ROOT . '/' . $path, $path . ' must stay retired.');
        }
    }
}

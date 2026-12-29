<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ModuleDevMapContractTest extends TestCase
{
    public function testRouteLoaderRegistersCurrentRoutesAndLeavesRetiredRoutesAbsent(): void
    {
        $router = new Router();
        require dirname(__DIR__, 2) . '/config/routes.php';

        $routes = [
            ['GET', '/', 'Home@index'],
            ['POST', '/buy', 'Buy@pay'],
            ['GET', '/voucher', 'VoucherUse@use'],
            ['GET', '/payment/checkout', 'PaymentCheckout@checkout'],
            ['POST', '/payment/checkout', 'PaymentCheckout@checkout'],
            ['POST', '/payment/checkout/restart', 'PaymentCheckout@restart'],
            ['POST', '/payment/checkout/abort-attempt', 'PaymentCheckout@abortAttempt'],
            ['POST', '/notify/wechat/refund', 'PaymentNotify@notifyWechatRefund'],
            ['POST', '/notify/alipay/refund', 'PaymentNotify@notifyAlipayRefund'],
            ['POST', '/api/draft/save', 'Draft@save'],
            ['GET', '/user', 'Account@settings'],
            ['GET', '/order', 'Order@detail'],
            ['GET', '/login/start', 'Auth@start'],
            ['GET', '/delivery/public/' . str_repeat('a', 32), 'ManagedPublic@show'],
            ['GET', '/poster/page/12345678', 'Poster@page'],
            ['GET', '/publish', null],
            ['POST', '/publish', null],
            ['POST', '/voucher/redeem', null],
        ];

        $originalQuery = $_GET;
        $originalServer = $_SERVER;
        try {
            $_GET = [];
            foreach ($routes as [$method, $uri, $handler]) {
                $_SERVER['REQUEST_METHOD'] = $method;
                $_SERVER['REQUEST_URI'] = '/app' . $uri;
                self::assertSame($handler, $router->match(new Request())['handler'] ?? null, $method . ' ' . $uri);
            }
        } finally {
            $_GET = $originalQuery;
            $_SERVER = $originalServer;
        }
    }

    public function testDuneMapLinksCheckoutPageToItsControllerAndHandoff(): void
    {
        $map = json_decode((string) file_get_contents(APP_ROOT . '/.wf-dune/features.json'), true, 512, JSON_THROW_ON_ERROR);
        $entries = array_column($map['features'], 'entry');
        $index = array_search('GET /app/payment/checkout', $entries, true);
        self::assertNotFalse($index, '功能地图缺少 GET /app/payment/checkout');
        $feature = $map['features'][$index];
        self::assertSame('controllers/PaymentCheckoutController.php', $feature['entry_file']);
        self::assertSame('core/modules/PaymentOperations/CheckoutHandoff.php', $feature['implementation']);
        self::assertSame('composer-ci', $feature['check']);
    }

    public function testPhpstanBaselineHasNoStaleAlipayQuerySuppressions(): void
    {
        $baseline = (string) file_get_contents(dirname(__DIR__, 2) . '/phpstan-baseline.neon');
        $this->assertStringNotContainsString('query-simple.php', $baseline);
        $this->assertStringNotContainsString('ALIPAY_APP_ID', $baseline);
    }
}

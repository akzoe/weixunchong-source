<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 防回归：禁止重新引入 user_openid LIKE 'alipay_%' / 'alipay_' . buyer_id 启发式。
 *
 * 历史：2026-05-04 PR-2 用 wx_voucher.payment_channel 字段替代该启发式。
 *       该字段由 VoucherService::createVoucher 自动写入（来自 source 派生），
 *       支付宝回调不再合成 alipay_ 前缀的伪 openid。
 *
 * 任何后续改动若误把启发式塞回业务逻辑，会被本测试拦截。
 */
final class PaymentChannelHeuristicTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';

    /** @return array<string, array{0: string}> */
    public static function provideBusinessFiles(): array
    {
        return [
            'AlipayNotifyHandler'        => ['core/modules/PaymentOperations/AlipayNotifyHandler.php'],
            'DashboardHomeController'    => ['admin/controllers/HomeController.php'],
            'DashboardRefundController'  => ['admin/controllers/RefundController.php'],
            'DashboardSystemController'  => ['admin/controllers/SystemController.php'],
            'DashboardOrderController'   => ['admin/controllers/OrderController.php'],
        ];
    }

    /**
     * @dataProvider provideBusinessFiles
     */
    public function testFileDoesNotForgeAlipayOpenid(string $relPath): void
    {
        $path = self::APP_ROOT . '/' . $relPath;
        self::assertFileExists($path);
        $src = file_get_contents($path);
        self::assertIsString($src);

        self::assertDoesNotMatchRegularExpression(
            "/'alipay_'\\s*\\.\\s*\\\$?\\w+/",
            $src,
            "{$relPath} 不应再合成 'alipay_' . xxx 形式的伪 openid，请改用 payment_channel 字段"
        );

        self::assertDoesNotMatchRegularExpression(
            "/user_openid\\s+LIKE\\s+['\"]alipay_%/i",
            $src,
            "{$relPath} 不应再用 user_openid LIKE 'alipay_%' 启发式判断渠道，请改用 payment_channel 字段"
        );

        self::assertDoesNotMatchRegularExpression(
            "/strpos\\s*\\(\\s*\\\$\\w+\\['user_openid'\\][^,]*,\\s*['\"]alipay_['\"]/i",
            $src,
            "{$relPath} 不应再用 strpos(user_openid, 'alipay_') 启发式判断渠道，请改用 payment_channel 字段"
        );
    }
}

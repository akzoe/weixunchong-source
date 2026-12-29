<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Managed delivery 公开页（/p/{public_id} → delivery/public|recovered）契约。
 * archify checkout 终点「交付物料 /p/{id}」在此落视图；此前零直接测试引用。
 */
final class DeliveryPublicViewContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    public function testManagedPublicRouteAndControllerWireDeliveryViews(): void
    {
        $routes = (string) file_get_contents(self::ROOT . '/config/routes/delivery.php');
        $controller = (string) file_get_contents(self::ROOT . '/controllers/ManagedPublicController.php');

        self::assertStringContainsString("ManagedPublic@show", $routes);
        self::assertStringContainsString("ManagedPublic@submitClue", $routes);
        self::assertStringContainsString('/delivery/public/{publicId:[a-f0-9]{32}}', $routes);
        self::assertStringContainsString('/delivery/public/{publicId:[a-f0-9]{32}}/clue', $routes);
        self::assertStringContainsString("pages/delivery/recovered", $controller);
        self::assertStringContainsString("pages/delivery/public", $controller);
        self::assertStringContainsString("'canonicalUrl' => \$canonicalUrl", $controller);
        self::assertStringContainsString("'https://www.weixunchong.com/p/' . \$publicId", $controller);
        self::assertStringContainsString("'noindex' => true", $controller);
        self::assertStringContainsString('loadPublicProjectionById', $controller);
        self::assertStringContainsString("projection['kind']", $controller);
        self::assertStringContainsString("'js/pages/poster-photo-recovery.js'", $controller);
    }

    public function testPublicDeliveryViewExposesRegionNotPreciseLocationAndGatesContact(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/delivery/public.php');

        // #407 基线：区域标签为「走失地区」（vocabulary 统一）。
        self::assertStringContainsString('走失地区', $view);
        self::assertStringContainsString('$projection[\'region\']', $view);
        self::assertStringNotContainsString('lost_location', $view);
        self::assertStringNotContainsString('owner_openid', $view);
        self::assertStringNotContainsString('out_trade_no', $view);
        self::assertStringContainsString('$contactPhone !== \'\'', $view);
        self::assertStringContainsString('href="tel:', $view);
        self::assertStringContainsString('主人暂未公开联系方式', $view);
        self::assertStringContainsString('name="clue_body"', $view);
        self::assertStringContainsString('提交线索', $view);
        self::assertStringContainsString('View::e(', $view);
        self::assertStringContainsString("class=\"poster-photo\"", $view);
        self::assertStringContainsString('data-photo-frame', $view);
        self::assertStringContainsString('data-photo-image', $view);
        self::assertStringContainsString('data-photo-error', $view);
        self::assertStringContainsString('data-photo-retry', $view);
        self::assertStringContainsString('照片加载失败，请重试。', $view);
        self::assertStringContainsString('本页暂未提供照片，仍可根据下方特征协助寻找。', $view);
        self::assertStringContainsString('public-notice', $view);
        self::assertStringContainsString('flow-headline', $view);
        self::assertStringNotContainsString('weui-media-box__thumb', $view);
        self::assertStringContainsString("'CAT' ? '猫咪'", $view);
    }

    public function testRecoveredDeliveryViewIsTerminalAndContactFree(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/delivery/recovered.php');

        self::assertStringContainsString('已找回', $view);
        self::assertStringContainsString("View::component('page-header'", $view, '已找回页顶栏须复用 page-header 组件');
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $header = View::component('page-header', [
            'title' => '寻宠启事', 'titleTag' => 'p', 'titleAriaHidden' => true, 'titleClass' => '',
        ]);
        self::assertStringContainsString('aria-label="返回首页"', $header, '已找回页须保留返回首页路径');
        self::assertStringContainsString('href="/app/"', $header);
        self::assertStringContainsString('$projection[\'pet_name\']', $view);
        self::assertStringNotContainsString('contact_phone', $view);
        self::assertStringNotContainsString('tel:', $view);
        self::assertStringNotContainsString('clue_body', $view);
        self::assertStringNotContainsString('lost_location', $view);
        self::assertStringNotContainsString('region', $view);
    }
}

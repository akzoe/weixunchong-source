<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Browser-discovered broken-link examples and input limits must not regress. */
final class FunctionalNavigationFormBoundaryTest extends TestCase
{
    /** @return array<string,array{0:string}> */
    public static function contextDependentExamples(): array
    {
        $paths = [
            '/app/buy', '/app/buy/payment-recovery', '/app/buy/claim-status',
            '/app/buy/success', '/app/payment/checkout', '/app/payment/check-status',
            '/app/aftersales', '/app/delivery/aftersales', '/app/voucher/claim',
            '/app/voucher/XC00000000', '/app/voucher?code=XC00000000',
            '/app/api/draft/get', '/app/login/callback',
            '/app/poster/page/20260605000000abcdef01',
            '/app/poster/a4/20260605000000abcdef01',
            '/app/poster/phone/20260605000000abcdef01',
            '/app/delivery/public/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            '/app/order?n=20260605000000abcdef01',
            '/app/admin/index.php?dt_k=example&dt_t=0&dt_s=example',
            'https://www.weixunchong.com/p/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'https://www.weixunchong.com/page/20260605000000abcdef01.html',
            'https://www.weixunchong.com/haibao/a4/20260605000000abcdef01',
            'https://www.weixunchong.com/haibao/phone/20260605000000abcdef01',
            'https://www.weixunchong.com/wxpreview/20260605000000abcdef01',
        ];
        $cases = [];
        foreach ($paths as $path) {
            $cases[$path] = [$path];
        }
        return $cases;
    }

    /** @dataProvider contextDependentExamples */
    public function testContextDependentRouteExamplesAreNotClickable(string $url): void
    {
        $html = (string) file_get_contents(APP_ROOT . '/sitemap.html');
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringNotContainsString('href="' . $url . '"', $html, $url . ' needs valid owner/checkout evidence; do not advertise a broken example link.');
    }

    public function testOrderBenefitsUsesLiveOfficialSearchResourceEntry(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php');
        self::assertStringNotContainsString('ziyuan.baidu.com/college/courseinfo?id=2999', $source);
        self::assertStringContainsString('https://ziyuan.baidu.com/college/', $source);
    }

    public function testMaterialsCorrectionFieldsExposeServerLengthCaps(): void
    {
        $html = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        // PHP templates are not valid rendered HTML; assert source attributes per field.
        foreach (['lost_location' => 120, 'lost_area' => 120, 'lost_date' => 120, 'update_reason' => 200] as $name => $limit) {
            self::assertMatchesRegularExpression(
                '/name="' . preg_quote($name, '/') . '"\s+maxlength="' . $limit . '"/',
                $html,
                $name . ' must cap input before server-side sanitization'
            );
        }
        self::assertMatchesRegularExpression(
            '/name="description"\s+maxlength="2000"/',
            $html
        );
    }
}

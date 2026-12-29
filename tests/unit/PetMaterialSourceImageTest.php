<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialSourceImage.php';
final class PetMaterialSourceImageTest extends TestCase
{
    public function testLocalImageIsEmbeddedWithItsActualMimeAndAllContactFacts(): void
    {
        $result = (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PAGE, [
            'species'=>'CAT', 'pet_name'=>'<团团>', 'contact_name'=>'测试联系人', 'contact_phone'=>'13800138000',
            'lost_date'=>'2026-10-01', 'lost_area'=>'朝阳区', 'lost_location'=>'测试公园',
            'description'=>'完整描述末尾标记', 'photos'=>['/app/assets/img/banner-cat.png'],
        ]);
        $html = $result['content'];
        foreach (['data:image/png;base64,', '测试联系人', '13800138000', '2026-10-01', '测试公园', '完整描述末尾标记', '&lt;团团&gt;'] as $value) {
            self::assertStringContainsString($value, $html);
        }
        foreach (['/page/', 'track.php', 'https://img.', 'openid', '<script>'] as $value) {
            self::assertStringNotContainsString($value, $html);
        }
    }

    public function testRemoteImageUsesPinnedPublicAddressAndUpgradesHttp(): void
    {
        $calls=[];
        $reader=new PetMaterialSourceImage(static function ($url,$host,$ip) use (&$calls): array {
            $calls[]=[$url,$host,$ip];
            return ['status'=>200,'content'=>file_get_contents(APP_ROOT.'/assets/img/banner-cat.png')];
        },static function (): array { return [['ip'=>'93.184.216.34']]; });
        self::assertSame('image/png',$reader->read('http://img.weixunchong.com/test.png')['content_type']);
        self::assertSame([['https://img.weixunchong.com/test.png','img.weixunchong.com','93.184.216.34']],$calls);
    }

    /** @dataProvider refusedUrls */
    public function testUnsafeSourcesCannotReachTransport(string $url): void
    {
        $reader=new PetMaterialSourceImage(static function (): array { self::fail('transport must not run'); },static function (): array { self::fail('DNS must not run'); });
        $this->expectException(RuntimeException::class);
        $reader->read($url);
    }
    public function refusedUrls(): array
    {
        return array_map(static function ($url): array { return [$url]; },[
            'file:///etc/passwd','https://example.invalid/pet.png','https://u:p@img.weixunchong.com/pet.png',
            'https://img.weixunchong.com:8443/pet.png','/app/assets/img/../../../.env.php','//img.weixunchong.com/pet.png',
        ]);
    }

    /** @dataProvider refusedAddresses */
    public function testDnsCannotRouteApprovedHostToPrivateNetworks(string $ip): void
    {
        $reader=new PetMaterialSourceImage(static function (): array { self::fail('transport must not run'); },static function () use ($ip): array { return [['ip'=>'93.184.216.34'],['ip'=>$ip]]; });
        $this->expectException(RuntimeException::class);
        $reader->read('https://img.weixunchong.com/pet.png');
    }
    public function refusedAddresses(): array
    {
        return array_map(static function ($ip): array { return [$ip]; },['127.0.0.1','10.0.0.1','169.254.169.254','192.168.1.1','::1','fe80::1','fc00::1','::ffff:127.0.0.1']);
    }

    /** @dataProvider refusedResponses */
    public function testRedirectsMissingAndNonRasterResponsesAreRejected(int $status,string $content): void
    {
        $reader=new PetMaterialSourceImage(static function () use ($status,$content): array { return ['status'=>$status,'content'=>$content]; },static function (): array { return [['ip'=>'93.184.216.34']]; });
        $this->expectException(RuntimeException::class);
        $reader->read('https://img.weixunchong.com/pet.png');
    }
    public function refusedResponses(): array { return [[302,'redirect'],[404,''],[200,'<svg onload="alert(1)"></svg>']]; }
}

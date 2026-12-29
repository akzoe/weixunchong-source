<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once APP_ROOT.'/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT.'/core/modules/PaymentOperations/CheckoutHandoff.php';
final class PetMaterialCheckoutPrerequisitesTest extends TestCase
{
    private array $previous;
    private string $binary;
    protected function setUp(): void
    {
        $this->previous=EnvConfig::all(); $this->binary=sys_get_temp_dir().'/wxc-prerequisite-'.bin2hex(random_bytes(6));
        file_put_contents($this->binary,"#!/bin/sh\nexit 0\n"); chmod($this->binary,0700);
        EnvConfig::setForTesting(['ENV'=>'production','PET_MATERIAL_COS_SECRET_ID'=>'fixture-id','PET_MATERIAL_COS_SECRET_KEY'=>'fixture-key','PET_MATERIAL_COS_REGION'=>'fixture-region','PET_MATERIAL_COS_BUCKET'=>'fixture-bucket','PET_MATERIAL_RENDERER_BIN'=>$this->binary,'PET_MATERIAL_DOWNLOAD_SECRET'=>'fixture-download','PET_MATERIAL_CLAIM_SECRET'=>'fixture-claim']);
    }
    protected function tearDown(): void { EnvConfig::setForTesting($this->previous); unlink($this->binary);$_POST=[];$_SESSION=[]; }
    private function snapshot(int $count=1): array { return ['species'=>'CAT','description'=>'测试','contact_name'=>'测试','contact_phone'=>'13800138000','photos'=>array_fill(0,$count,'https://img.weixunchong.com/pet.png')]; }
    private function images(string $bytes,callable $decoder): PetMaterialSourceImage
    {
        return new PetMaterialSourceImage(static function () use ($bytes): array { return ['status'=>200,'content'=>$bytes]; },static function (): array { return [['ip'=>'93.184.216.34']]; },$decoder);
    }
    public function testValidSourcesAreActuallyDecodedBeforeAdmission(): void
    {
        $count=0; $bytes=file_get_contents(APP_ROOT.'/assets/img/banner-cat.png');
        $images=$this->images($bytes,static function ($content) use (&$count,$bytes): bool { self::assertSame($bytes,$content);$count++;return true; });
        PetMaterialDelivery::assertCheckoutPrerequisites($this->snapshot(2),'13800138000',false,$images);
        self::assertSame(2,$count);
    }
    public function testMetadataAloneCannotAdmitUndecodablePixels(): void
    {
        $images=$this->images(file_get_contents(APP_ROOT.'/assets/img/banner-cat.png'),static function (): bool { return false; });
        $this->expectException(InvalidArgumentException::class);$this->expectExceptionMessage('转换为 JPG 或 PNG');
        PetMaterialDelivery::assertCheckoutPrerequisites($this->snapshot(),'13800138000',false,$images);
    }
    public function testCombinedSizeMatchesRendererAndRejectsBeforeSecondDecode(): void
    {
        $count=0; $bytes=str_pad(file_get_contents(APP_ROOT.'/assets/img/banner-cat.png'),8*1024*1024,chr(0));
        $images=$this->images($bytes,static function () use (&$count): bool { $count++;return true; });
        try { PetMaterialDelivery::assertCheckoutPrerequisites($this->snapshot(2),'13800138000',false,$images);self::fail('Oversize material group must not be charged'); }
        catch(InvalidArgumentException $error){self::assertStringContainsString('照片合计过大',$error->getMessage());}
        self::assertSame(1,$count);
    }
    public function testUnavailableProductionDeliveryDoesNotRecordAnIntent(): void
    {
        EnvConfig::setForTesting(['ENV'=>'production']); $_SESSION=[];
        $_SERVER['REQUEST_METHOD']='POST';$_SERVER['HTTP_USER_AGENT']='PHPUnit';$_SERVER['HTTP_HOST']='localhost';
        $id=CheckoutGuard::issueCheckout('20261018000000abcdef12','13800138000',138.0,'standard',['summary'=>$this->snapshot()]);
        $_POST=['checkout_id'=>$id,'pay_method'=>'alipay'];
        $handoff=new PrerequisiteRecordingHandoff(); $result=$handoff->checkout(new Request());
        self::assertSame(503,$result->status);self::assertSame(0,$handoff->records);
    }
}
final class PrerequisiteRecordingHandoff extends CheckoutHandoff
{
    public int $records=0;
    protected function resolvePaymentIntentOwner(): array { return ['state'=>'anonymous','openid'=>'']; }
    protected function resolveActiveDraftId(string $ownerOpenid): ?int { return null; }
    protected function recordPaymentIntent(string $orderNumber,string $method,float $price,string $planType,string $phone,string $ownerOpenid,?int $draftId): bool { $this->records++;return false; }
}

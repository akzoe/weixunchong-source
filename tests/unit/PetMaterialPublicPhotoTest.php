<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/support/RecordingFakeDatabase.php';
require_once APP_ROOT.'/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
final class PetMaterialPublicPhotoTest extends TestCase
{
    private function row(): array
    {
        return ['status'=>'public','public_contact_enabled'=>1,'public_version'=>1,'snapshot_json'=>json_encode([
            'species'=>'CAT','description'=>'测试','contact_name'=>'测试','contact_phone'=>'13800138000',
            'photos'=>['https://img.weixunchong.com/uploads/private-owner-openid/pet.png'],
        ])];
    }
    public function testPublicProjectionContainsOnlyVersionBoundOpaquePhotoUrls(): void
    {
        $db=new RecordingFakeDatabase($this->row());
        $projection=(new PetMaterialDelivery($db))->loadPublicProjectionById(str_repeat('a',32));
        self::assertSame(['/p/'.str_repeat('a',32).'?photo=0&v=1'],$projection['photos']);
        self::assertStringNotContainsString('private-owner-openid',json_encode($projection));
        self::assertStringContainsString('immediate_public_authorized',$db->queries[0]['sql']);
        self::assertStringContainsString('payment_confirmed_at',$db->queries[0]['sql']);
    }
    /** @dataProvider invalidPhotoFacts */
    public function testInvalidPhotoFactsNeverReachStorage(int $index,int $version): void
    {
        $db=new RecordingFakeDatabase($this->row());
        $service=new PetMaterialDelivery($db,null,null,null,null,null,static function (): array { self::fail('storage must not run'); });
        self::assertSame(['kind'=>'not_found'],$service->loadPublicPhotoById(str_repeat('a',32),$index,$version));
    }
    public function invalidPhotoFacts(): array { return [[-1,1],[9,1],[0,0],[0,2],[1,1]]; }
    /** @dataProvider authorizationChanges */
    public function testStorageCompletionCannotOutliveItsPublicAuthorization(string $change): void
    {
        $row=$this->row(); $db=new RecordingFakeDatabase($row);
        $service=new PetMaterialDelivery($db,null,null,null,null,null,static function () use ($change,$row,$db): array {
            if ($change==='closed') { $db->setRowProvider(null); }
            elseif ($change==='version') { $row['public_version']=2; $db->setRowProvider($row); }
            elseif ($change==='recovered') { $row['status']='recovered'; $db->setRowProvider($row); }
            else { $facts=json_decode($row['snapshot_json'],true); $facts['photos']=['https://img.weixunchong.com/changed.png']; $row['snapshot_json']=json_encode($facts); $db->setRowProvider($row); }
            return ['content'=>'synthetic-raster-bytes','content_type'=>'image/png'];
        });
        self::assertSame(['kind'=>'not_found'],$service->loadPublicPhotoById(str_repeat('a',32),0,1));
        self::assertCount(2,$db->queries);
    }
    public function authorizationChanges(): array { return [['closed'],['version'],['recovered'],['source']]; }
    public function testStorageFailureReturnsNoSourceOrPrivateIdentifier(): void
    {
        $service=new PetMaterialDelivery(new RecordingFakeDatabase($this->row()),null,null,null,null,null,static function (): array { throw new RuntimeException('private-owner-openid'); });
        self::assertSame(['kind'=>'unavailable'],$service->loadPublicPhotoById(str_repeat('a',32),0,1));
    }
    public function testTooManyPhotographsAreRejectedBeforeAnyCheckoutWrites(): void
    {
        $db=new RecordingFakeDatabase(null);
        try {
            (new PetMaterialDelivery($db))->createAwaitingPayment('test-order','standard','13800138000',[
                'species'=>'CAT','description'=>'测试','contact_name'=>'测试','contact_phone'=>'13800138000',
                'photos'=>array_fill(0,10,'https://img.weixunchong.com/pet.png'),
            ],false);
            self::fail('checkout must reject unsupported photograph counts');
        } catch (InvalidArgumentException $error) { self::assertSame('pet material delivery checkout facts are invalid',$error->getMessage()); }
        self::assertSame([],$db->queries); self::assertSame([],$db->inserts);
    }
}

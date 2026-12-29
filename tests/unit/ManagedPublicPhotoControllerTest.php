<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once APP_ROOT.'/controllers/ManagedPublicController.php';
require_once __DIR__.'/support/RecordingFakeDatabase.php';
final class ManagedPublicPhotoControllerTest extends TestCase
{
    private string $dir;
    private $previousDb;
    private array $limiter=[];
    protected function setUp(): void
    {
        $this->dir=sys_get_temp_dir().'/wxc-public-photo-'.bin2hex(random_bytes(6)); mkdir($this->dir,0700);
        foreach (['storageDir','backendFailureCount','lastCleanupAt'] as $name) {
            $prop=wxc_test_accessible(new ReflectionProperty(RateLimiter::class,$name));
            $this->limiter[$name]=$prop->getValue();
            $prop->setValue(null,$name==='storageDir' ? $this->dir.'/' : 0);
        }
        $prop=wxc_test_accessible(new ReflectionProperty(Database::class,'instance')); $this->previousDb=$prop->getValue();
        $prop->setValue(null,new RecordingFakeDatabase([
            'status'=>'public','public_contact_enabled'=>0,'public_version'=>1,
            'snapshot_json'=>json_encode(['species'=>'CAT','description'=>'测试','contact_name'=>'测试','contact_phone'=>'13800138000','photos'=>['/app/assets/img/banner-cat.png']]),
        ]));
        View::init(['path'=>APP_ROOT.'/views','layout'=>'layouts/base']);
        $_SESSION=[]; $_GET=[]; $_POST=[]; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REMOTE_ADDR']='127.0.0.1';
    }
    protected function tearDown(): void
    {
        foreach ($this->limiter as $name=>$value) { wxc_test_accessible(new ReflectionProperty(RateLimiter::class,$name))->setValue(null,$value); }
        wxc_test_accessible(new ReflectionProperty(Database::class,'instance'))->setValue(null,$this->previousDb);
        foreach (glob($this->dir.'/*') ?: [] as $file) { unlink($file); } rmdir($this->dir);
        $_GET=[]; $_POST=[]; $_SESSION=[];
    }
    private function response(): Response { return (new ManagedPublicController(new Request()))->show(['publicId'=>str_repeat('a',32)]); }
    private function value(Response $response,string $name) { return wxc_test_accessible(new ReflectionProperty(Response::class,$name))->getValue($response); }
    public function testValidPhotoReturnsActualRasterBytesWithoutPublicCaching(): void
    {
        $_GET=['photo'=>'0','v'=>'1']; $response=$this->response();
        self::assertSame(200,$this->value($response,'statusCode'));
        $headers=$this->value($response,'headers');
        self::assertSame('image/png',$headers['Content-Type']);
        self::assertSame('no-store, max-age=0',$headers['Cache-Control']);
        self::assertSame('noindex, nofollow',$headers['X-Robots-Tag']);
        self::assertSame(file_get_contents(APP_ROOT.'/assets/img/banner-cat.png'),$this->value($response,'content'));
    }
    /** @dataProvider invalidQueries */
    public function testMalformedQueriesReturn404WithoutAnyLimitBucket(array $query): void
    {
        $_GET=$query; self::assertSame(404,$this->value($this->response(),'statusCode'));
        self::assertSame([],glob($this->dir.'/*') ?: []);
    }
    public function invalidQueries(): array { return [[['photo'=>[],'v'=>'1']],[['photo'=>'9','v'=>'1']],[['photo'=>'0','v'=>[]]],[['photo'=>'0','v'=>'0']],[['photo'=>'0','v'=>'2147483648']],[['photo'=>'0']]]; }
    public function testThrottledPhotoDoesNotQueryDeliveryOrReadStorage(): void
    {
        $_GET=['photo'=>'0','v'=>'1'];
        file_put_contents($this->dir.'/'.md5('public_photo_ip_'.hash('sha256','127.0.0.1')).'.txt',time().'|120');
        $db=Database::getInstance(); $response=$this->response();
        self::assertSame(429,$this->value($response,'statusCode'));
        self::assertSame('60',$this->value($response,'headers')['Retry-After']);
        self::assertSame([],$db->queries);
    }
}

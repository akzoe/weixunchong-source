<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/UploadController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/subprocess.php';

/**
 * UploadController 行为覆盖：
 * - apiImage：CSRF → api_upload 限流 → 登录态分流（image / h5Image）
 * - image：CSRF → openid 鉴权 → upload_image 限流 → handleUpload
 * - h5Image：CSRF → H5 token → upload_h5 / upload_h5_hourly / 会话时间戳三重限流
 * - handleUpload：缺参 400、上传错误透传 status、成功 {src}
 *
 * ImageUpload 是 final，经构造注入的 transport callable 替换真实 COS 传输；
 * openid 绑定上传会开 DB 事务（AccountSubjectWriteGuard），由 fake DB 承载。
 * CSRF 失败 exit 路径经 subprocess 观测。
 */
final class UploadControllerCoverageTest extends TestCase
{
    private const OPENID = 'oUploadUser000000000000001';

    /** 合法 1x1 PNG，可过 finfo + getimagesizefromstring 校验 */
    private const PNG_DATA_URI = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var list<array{0:string,1:string}> transport 收到的 (objectKey,type) */
    private array $transportCalls = [];

    /** @var callable(string,string,string):array */
    private $transportOk;

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/upload/image';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->transportCalls = [];
        $this->transportOk = function (string $objectKey, string $imgData, string $type): array {
            $this->transportCalls[] = [$objectKey, $type];
            return ['error' => null, 'status' => 200, 'url' => 'https://img.weixunchong.com/' . $objectKey];
        };
        $this->resetEnvDetector();
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        parent::tearDown();
    }

    // ---------- apiImage ----------

    public function testApiImageRejectsInvalidCsrfInSubprocess(): void
    {
        $result = wxc_test_controller_subprocess(
            'controllers/UploadController.php',
            '(new UploadController(new Request()))->apiImage([])'
        );

        self::assertStringContainsString('CSRF_INVALID', $result['stdout']);
        self::assertStringNotContainsString('NO-DIE', $result['stdout']);
    }

    public function testApiImageReturns429WhenRateLimited(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));
        $controller->exceededKeys[] = 'api_upload';

        $response = $controller->apiImage([]);

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('请求过于频繁', $this->bodyOf($response));
        self::assertSame([['api_upload', 5, 60]], $controller->limitCalls);
        self::assertSame(0, count($this->transportCalls));
    }

    public function testApiImageDelegatesLoggedInUserToWechatUpload(): void
    {
        $this->loginAs(self::OPENID);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['imgbase64'] = self::PNG_DATA_URI;
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));

        $response = $controller->apiImage([]);

        self::assertSame(200, $this->statusOf($response));
        self::assertSame(1, count($this->transportCalls));
        // openid 绑定路径：objectKey 目录 wechat/ + 日期 + openid
        self::assertStringContainsString('uploads/wechat/', $this->transportCalls[0][0]);
        self::assertStringContainsString(self::OPENID, $this->transportCalls[0][0]);
        self::assertSame('png', $this->transportCalls[0][1]);
    }

    public function testApiImageDelegatesAnonymousToH5Upload(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $_POST['imgbase64'] = self::PNG_DATA_URI;
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));

        $response = $controller->apiImage([]);

        self::assertSame(200, $this->statusOf($response));
        self::assertSame(1, count($this->transportCalls));
        self::assertStringContainsString('uploads/user/', $this->transportCalls[0][0]);
    }

    // ---------- image ----------

    public function testImageRejectsUnauthenticated(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->image();

        self::assertSame(401, $this->statusOf($response));
        self::assertStringContainsString('请先登录', $this->bodyOf($response));
        self::assertSame(0, count($this->transportCalls));
    }

    public function testImageReturns429WhenRateLimited(): void
    {
        $this->loginAs(self::OPENID);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));
        $controller->exceededKeys[] = 'upload_image';

        $response = $controller->image();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('上传过于频繁', $this->bodyOf($response));
        self::assertSame([['upload_image', 5, 60]], $controller->limitCalls);
    }

    public function testImageRejectsMissingImageData(): void
    {
        $this->loginAs(self::OPENID);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));

        $response = $controller->image();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('缺少图片数据', $this->bodyOf($response));
        self::assertSame(0, count($this->transportCalls));
    }

    public function testImageRejectsMalformedImageData(): void
    {
        $this->loginAs(self::OPENID);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['imgbase64'] = 'not-a-data-uri';

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->image();

        // ImageUpload 校验失败 → error 透传其 status
        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('Invalid image format', $this->bodyOf($response));
    }

    public function testImageMapsTransportErrorToItsStatus(): void
    {
        $this->loginAs(self::OPENID);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['imgbase64'] = self::PNG_DATA_URI;
        $failTransport = static function (): array {
            return ['error' => '图片上传失败，请稍后重试', 'status' => 503, 'url' => null];
        };

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($failTransport)))->image();

        self::assertSame(503, $this->statusOf($response));
        self::assertStringContainsString('图片上传失败', $this->bodyOf($response));
    }

    public function testImageReturnsSrcOnSuccess(): void
    {
        $this->loginAs(self::OPENID);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['imgbase64'] = self::PNG_DATA_URI;
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        });
        $this->injectDb($fake);

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->image();
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringStartsWith('https://img.weixunchong.com/uploads/wechat/', (string) $payload['src']);
        // openid 绑定上传须走事务锁账户
        self::assertContains('begin', $fake->calls);
        self::assertContains('commit', $fake->calls);
    }

    // ---------- h5Image ----------

    public function testH5ImageRejectsMissingUploadToken(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->h5Image();

        self::assertSame(403, $this->statusOf($response));
        self::assertStringContainsString('上传凭证无效', $this->bodyOf($response));
    }

    public function testH5ImageRejectsForgedUploadToken(): void
    {
        UploadToken::issueH5Token(); // session 就位后提交伪造 token
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = 'forged.token.value';

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->h5Image();

        self::assertSame(403, $this->statusOf($response));
    }

    public function testH5ImageReturns429OnMinuteLimit(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));
        $controller->exceededKeys[] = 'upload_h5';

        $response = $controller->h5Image();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('上传过于频繁', $this->bodyOf($response));
        self::assertSame([['upload_h5', 25, 60]], $controller->limitCalls);
    }

    public function testH5ImageReturns429OnHourlyIpLimit(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));
        $controller->exceededKeys[] = 'upload_h5_hourly';

        $response = $controller->h5Image();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('上传次数超限，请一小时后再试', $this->bodyOf($response));
        self::assertSame([['upload_h5', 25, 60], ['upload_h5_hourly', 99, 3600]], $controller->limitCalls);
    }

    public function testH5ImageReturns429WhenSessionQuotaFull(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $_SESSION['upload_timestamps'] = array_fill(0, 99, time());

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->h5Image();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('上传次数超限，请一小时后再试', $this->bodyOf($response));
    }

    public function testH5ImagePrunesStaleTimestampsAndUploads(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $_POST['imgbase64'] = self::PNG_DATA_URI;
        // 99 条过期时间戳应被过滤 → 不触发会话配额
        $_SESSION['upload_timestamps'] = array_fill(0, 99, time() - 4000);

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->h5Image();

        self::assertSame(200, $this->statusOf($response));
        self::assertSame(1, count($this->transportCalls));
        self::assertStringContainsString('uploads/user/', $this->transportCalls[0][0]);
        // 99 条过期被剔除 + 追加当前时间戳 = 1
        self::assertSame(1, count((array) $_SESSION['upload_timestamps']));
    }

    public function testH5ImageCatchesThrowableAndReturns500(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $controller = new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk));
        $controller->throwKeys[] = 'upload_h5';

        $response = $controller->h5Image();

        self::assertSame(500, $this->statusOf($response));
        self::assertStringContainsString('上传失败，请稍后再试', $this->bodyOf($response));
    }

    public function testH5ImageAppendsSessionTimestampOnSuccess(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['upload_token'] = UploadToken::issueH5Token();
        $_POST['imgbase64'] = self::PNG_DATA_URI;

        $response = (new UploadControllerCoverageDouble(new Request(), new ImageUpload($this->transportOk)))->h5Image();

        self::assertSame(200, $this->statusOf($response));
        self::assertSame(1, count((array) $_SESSION['upload_timestamps']));
    }

    // ---------- helpers ----------

    private function loginAs(string $openid): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger/8.0.49(0x18003037) iPhone';
        $this->resetEnvDetector();
        $_SESSION['OPENID'] = $openid;
        $_SESSION['_last_user_check'] = time();
    }

    private function resetEnvDetector(): void
    {
        wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'))->setValue(null, null);
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'))->setValue(null, $fake);
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        return (array) json_decode($this->bodyOf($response), true);
    }
}

final class UploadControllerCoverageDouble extends UploadController
{
    /** @var list<string> 视作已超限的限流 key */
    public array $exceededKeys = [];
    /** @var list<string> 调用时抛异常的限流 key（演练 h5Image 外层 catch） */
    public array $throwKeys = [];
    /** @var list<array{0:string,1:int,2:int}> */
    public array $limitCalls = [];

    protected function isRateLimitExceeded(string $key, int $limit = 10, int $window = 60): bool
    {
        $this->limitCalls[] = [$key, $limit, $window];
        if (in_array($key, $this->throwKeys, true)) {
            throw new RuntimeException('rate limiter backend exploded');
        }
        return in_array($key, $this->exceededKeys, true);
    }
}

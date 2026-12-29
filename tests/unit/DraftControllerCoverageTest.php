<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/DraftController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/subprocess.php';

/**
 * DraftController 行为覆盖：save/get/preview 三个 action 的
 * CSRF、JSON 鉴权、限流、参数校验、服务失败/成功映射。
 *
 * DB 一律 RecordingFakeDatabase（wx_users 行用于会话激活与
 * AccountSubjectWriteGuard 锁账户；wx_drafts 行驱动 get/preview）。
 * CSRF 失败路径 verifyOrDie() exit，经 subprocess 观测。
 */
final class DraftControllerCoverageTest extends TestCase
{
    private const OPENID = 'oDraftUser0000000000000001';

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
        $_SERVER['REQUEST_URI'] = '/app/api/draft/save';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        // 每个用例默认注入「查无此行」fake，避免跨用例静态泄漏；
        // 登录态用例自行 injectDb(authedFake) 覆盖。
        $this->injectDb(new RecordingFakeDatabase(null));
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

    // ---------- save() ----------

    public function testSaveRejectsInvalidCsrfInSubprocess(): void
    {
        $result = wxc_test_controller_subprocess(
            'controllers/DraftController.php',
            '(new DraftController(new Request()))->save([])'
        );

        self::assertStringContainsString('CSRF_INVALID', $result['stdout']);
        self::assertStringNotContainsString('NO-DIE', $result['stdout']);
    }

    public function testSaveRejectsUnauthenticatedJson(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);

        self::assertSame(401, $this->statusOf($response));
        $payload = $this->jsonOf($response);
        self::assertFalse($payload['success']);
        self::assertSame('请先登录', $payload['message']);
    }

    public function testSaveReturns429WhenRateLimited(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $controller = new DraftControllerCoverageDouble(new Request());
        $controller->rateLimitHit = true;

        $response = $controller->save([]);

        self::assertSame(429, $this->statusOf($response));
        self::assertSame([['draft_save', 20, 60]], $controller->rateLimitCalls);
    }

    public function testSaveRejectsInvalidPetType(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['pet_type'] = 'bird';
        $_POST['data'] = '{"pet_name":"Mochi"}';

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('无效的宠物类型', $this->bodyOf($response));
    }

    public function testSaveRejectsEmptyData(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['pet_type'] = 'cat';
        // data 缺失 → '' → 「请先填写内容再保存草稿」

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('请先填写内容再保存草稿', $this->bodyOf($response));
    }

    public function testSaveRejectsMalformedJsonData(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['data'] = '{broken json';

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('草稿内容格式有误', $this->bodyOf($response));
    }

    public function testSaveInsertsNewDraftAndReturnsId(): void
    {
        $this->loginAs(self::OPENID);
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return null; // wx_drafts 无既有行 → insert 路径
        });
        $fake->nextInsertId = 42;
        $this->injectDb($fake);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['pet_type'] = 'cat';
        $_POST['template_id'] = 'default';
        $_POST['data'] = '{"pet_name":"Mochi","contact_phone":"13800138000"}';

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertTrue($payload['success']);
        self::assertSame(42, $payload['data']['draft_id']);
        self::assertSame(1, count($fake->inserts));
        self::assertSame('wx_drafts', $fake->inserts[0]['table']);
        self::assertSame(self::OPENID, $fake->inserts[0]['data']['user_openid']);
        self::assertContains('commit', $fake->calls);
    }

    public function testSaveUpdatesExistingDraft(): void
    {
        $this->loginAs(self::OPENID);
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_drafts') !== false) {
                return ['id' => 7];
            }
            return null;
        });
        $this->injectDb($fake);
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['data'] = '{"pet_name":"Mochi"}';

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);
        $payload = $this->jsonOf($response);

        self::assertTrue($payload['success']);
        self::assertSame(7, $payload['data']['draft_id']);
        self::assertSame(1, count($fake->updates));
        self::assertSame('wx_drafts', $fake->updates[0]['table']);
        self::assertSame(0, count($fake->inserts));
    }

    public function testSaveMapsServiceFailureToError(): void
    {
        $this->loginAs(self::OPENID);
        // 会话激活（Auth::$db）正常，但业务库（Database::instance）wx_users 查无此行
        // → lockActiveAccount 抛异常 → save catch → 「保存失败，请重试」
        $this->injectDb($this->authedFake());
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))
            ->setValue(null, new RecordingFakeDatabase(null));
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['data'] = '{"pet_name":"Mochi"}';

        $response = (new DraftControllerCoverageDouble(new Request()))->save([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('保存失败', $this->bodyOf($response));
    }

    // ---------- get() ----------

    public function testGetRejectsUnauthenticatedJson(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/api/draft/get';

        $response = (new DraftControllerCoverageDouble(new Request()))->get([]);

        self::assertSame(401, $this->statusOf($response));
        self::assertStringContainsString('请先登录', $this->bodyOf($response));
    }

    public function testGetRejectsNonNumericDraftId(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/api/draft/get';
        $_GET['draft_id'] = 'abc';

        $response = (new DraftControllerCoverageDouble(new Request()))->get([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('无效的草稿ID', $this->bodyOf($response));
    }

    /**
     * draft_id=0：'0' 是 falsy 字符串，进入「未传 id」分支 → 查最新 active 草稿。
     * 无草稿时服务层失败 → 404（覆盖 `if ($rawDraftId)` false 分支）。
     */
    public function testGetZeroDraftIdFallsBackToLatestLookup(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['draft_id'] = '0';

        $response = (new DraftControllerCoverageDouble(new Request()))->get([]);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('还没有保存的草稿', $this->bodyOf($response));
    }

    public function testGetReturns404WhenNoDraft(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['draft_id'] = '9';

        $response = (new DraftControllerCoverageDouble(new Request()))->get([]);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('还没有保存的草稿', $this->bodyOf($response));
    }

    public function testGetReturnsDraftById(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_drafts') !== false) {
                return [
                    'id' => 5,
                    'user_openid' => self::OPENID,
                    'pet_type' => 'cat',
                    'template_id' => 'default',
                    'data' => '{"pet_name":"Mochi"}',
                    'preview_image' => null,
                    'status' => 'active',
                    'created_at' => '2026-01-01 00:00:00',
                    'updated_at' => '2026-01-02 00:00:00',
                ];
            }
            return null;
        }));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['draft_id'] = '5';

        $response = (new DraftControllerCoverageDouble(new Request()))->get([]);
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertTrue($payload['success']);
        self::assertSame(5, $payload['data']['id']);
        self::assertSame('Mochi', $payload['data']['data']['pet_name']);
    }

    public function testGetLatestActiveDraftWhenIdAbsent(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_drafts') !== false) {
                return ['id' => 8, 'data' => '{}', 'status' => 'active'];
            }
            return null;
        }));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        // 不传 draft_id → latest active 分支

        $response = (new DraftControllerCoverageDouble(new Request()))->get([]);

        self::assertSame(200, $this->statusOf($response));
        self::assertSame(8, $this->jsonOf($response)['data']['id']);
    }

    // ---------- preview() ----------

    public function testPreviewRejectsUnauthenticatedJson(): void
    {
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new DraftControllerCoverageDouble(new Request()))->preview([]);

        self::assertSame(401, $this->statusOf($response));
    }

    public function testPreviewReturns429WhenRateLimited(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $controller = new DraftControllerCoverageDouble(new Request());
        $controller->rateLimitHit = true;

        $response = $controller->preview([]);

        self::assertSame(429, $this->statusOf($response));
        self::assertSame([['draft_preview', 20, 60]], $controller->rateLimitCalls);
    }

    public function testPreviewRejectsMissingDraftId(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new DraftControllerCoverageDouble(new Request()))->preview([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('缺少草稿ID', $this->bodyOf($response));
    }

    public function testPreviewRejectsNonNumericDraftId(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb($this->authedFake());
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['draft_id'] = 'xyz';

        $response = (new DraftControllerCoverageDouble(new Request()))->preview([]);

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('无效的草稿ID', $this->bodyOf($response));
    }

    public function testPreviewReturns404WhenDraftMissing(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['draft_id'] = '3';

        $response = (new DraftControllerCoverageDouble(new Request()))->preview([]);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('草稿不存在', $this->bodyOf($response));
    }

    /**
     * 预览成功路径依赖 GD 生成占位图；当前环境无 GD 扩展时
     * PreviewService 抛 Error → 服务层 catch → 400「预览图生成失败」。
     * 该断言同时覆盖「服务返回 status 字段」映射分支。
     */
    public function testPreviewMapsGenerateFailureToServiceStatus(): void
    {
        $this->loginAs(self::OPENID);
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_drafts') !== false) {
                return ['id' => 3, 'data' => '{"pet_name":"Mochi","pay_photos":["/upload/sample.jpg"]}', 'status' => 'active'];
            }
            return null;
        }));
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['draft_id'] = '3';

        $response = (new DraftControllerCoverageDouble(new Request()))->preview([]);
        $payload = $this->jsonOf($response);

        // 有 GD → 成功（preview_url）；无 GD → 400「预览图生成失败」
        if (extension_loaded('gd')) {
            self::assertTrue($payload['success']);
            self::assertArrayHasKey('preview_url', $payload['data']);
            // 预览图是真文件产物（upload/previews/{id}_*.jpg），断言后清理
            foreach (glob(APP_ROOT . '/upload/previews/3_*.jpg') ?: [] as $file) {
                @unlink($file);
            }
        } else {
            self::assertFalse($payload['success']);
            self::assertSame(400, $this->statusOf($response));
            self::assertStringContainsString('预览图生成失败', (string) $payload['message']);
        }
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

    /** wx_users 有活跃用户行、其余查询一律无数据的 fake。 */
    private function authedFake(): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        });
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        return (array) json_decode($this->bodyOf($response), true);
    }
}

final class DraftControllerCoverageDouble extends DraftController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];
    public bool $rateLimitHit = false;

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return $this->rateLimitHit ? $this->error('请求过于频繁，请稍后再试', 429) : null;
    }
}

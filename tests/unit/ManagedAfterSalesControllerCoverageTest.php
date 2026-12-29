<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/ManagedAfterSalesController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/subprocess.php';

/**
 * ManagedAfterSalesController::apply() 行为覆盖：
 * - requireAuthRedirect('/app/user/materials') 未登录跳登录
 * - workspace token 定位（缺失/伪造 → unavailable）
 * - ownerProjection unavailable → 404（HTML 与 JSON 两态）
 * - GET 渲染申请表单（无工单 kind=none / 有工单 kind=case）
 * - POST：CSRF → 传输限流 → 主体限流（HTML 429 / JSON 429）→ submitForOwner
 *   → accepted 重定向 / JSON 成功、unavailable 404、其余 422 表单回填
 *
 * PetMaterialAfterSales 为 final 不可子类化：afterSales() seam 返回
 * 以 RecordingFakeDatabase + 固定 secret 构造的真实服务实例；
 * issueWorkspaceToken/redeemWorkspaceToken 走真实 AES-GCM 加解密回路。
 *
 * viewResponse 中 issueWorkspaceToken 返回 '' 的分支不可达：
 * locator 必经 redeemWorkspaceToken 产生合法 (delivery_id>0, version>0)，
 * 同一服务实例的 secret 恒定非空（否则 redeem 已先抛异常）——记为不可达。
 */
final class ManagedAfterSalesControllerCoverageTest extends TestCase
{
    private const OPENID = 'oMasUser0000000000000001';
    private const SECRET = 'test-aftersales-secret';
    private const DELIVERY_ID = 3;
    private const VERSION = 1;

    protected function setUp(): void
    {
        parent::setUp();
        // 本文件断言匿名跳转登录；本机 .env.php.test 的 DEBUG_AUTO_LOGIN 会让
        // Auth::getCurrentOpenId() 自动注入 TEST_OPENID，固定关闭保证匿名语义。
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/delivery/aftersales';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        $this->resetEnvDetector();
        // 会话激活校验走 Auth::$db / Database::instance —— 默认给活跃用户行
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
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        EnvConfig::resetForTesting();
        $this->resetEnvDetector();
        // 清掉主体限流键文件，避免用例间相互污染
        @unlink($this->rateLimitFile('managed_aftersales_apply_' . md5(self::OPENID)));
        parent::tearDown();
    }

    // ---------- 未登录 ----------

    public function testApplyRedirectsAnonymousToLogin(): void
    {
        $response = (new ManagedAfterSalesControllerDouble(new Request(), $this->service(null)))->apply();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(
            '/app/login?return=' . rawurlencode('/app/user/materials'),
            $this->headersOf($response)['Location'] ?? ''
        );
    }

    // ---------- locator / unavailable ----------

    public function testApplyWithoutTokenRenders404Html(): void
    {
        $this->loginAs(self::OPENID);

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $this->service(null)))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('暂时无法找到可处理的素材', $this->bodyOf($response));
    }

    public function testApplyWithForgedTokenRenders404Html(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['t'] = 'forged-token-value';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $this->service(null)))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('暂时无法找到可处理的素材', $this->bodyOf($response));
    }

    public function testApplyWithoutTokenReturnsJson404ForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $this->service(null)))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertFalse($this->jsonOf($response)['success']);
        self::assertSame('暂时无法找到可处理的素材。', $this->jsonOf($response)['message']);
    }

    public function testApplyReturns404WhenDeliveryNotOwned(): void
    {
        $this->loginAs(self::OPENID);
        // wx_pet_deliveries 无归属行 → ownerProjection → unavailable
        $service = $this->service(null);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('暂时无法找到可处理的素材', $this->bodyOf($response));
    }

    // ---------- GET 渲染 ----------

    public function testApplyGetRendersFormForOwnedDeliveryWithoutCase(): void
    {
        $this->loginAs(self::OPENID);
        $fake = $this->fakeForOwnedDelivery();
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('申请人工处理', $html);
        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertStringContainsString('aftersales', $html);
    }

    public function testApplyGetRendersExistingCaseProjection(): void
    {
        $this->loginAs(self::OPENID);
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_delivery_aftersales') !== false) {
                return [
                    'status' => 'pending',
                    'request_message' => '请尽快处理',
                    'user_message' => '',
                    'requested_at' => '2026-09-01 10:00:00',
                    'resolved_at' => null,
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'public'];
            }
            return null;
        });
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_GET['submitted'] = '1';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('已提交', $html);
        self::assertStringContainsString('请尽快处理', $html);
    }

    // ---------- #479：可核对身份 + 回本单入口 ----------

    /**
     * 验签 token + 属主成立后，页面必须显示宠物名 + 订单尾号，且返回入口
     * 指向本单素材工作区（不再是进行中订单列表）。覆盖 未申请/已提交/
     * 处理中/已完成 四态；多单并存时身份来自 token 定位的 delivery。
     */
    public function testApplyRendersSubjectIdentityAndBackToThisOrderInEveryState(): void
    {
        $this->loginAs(self::OPENID);
        $caseRows = [
            'none' => null,
            'pending' => [
                'status' => 'pending',
                'request_message' => '请尽快处理',
                'user_message' => '',
                'requested_at' => '2026-09-01 10:00:00',
                'resolved_at' => null,
            ],
            'processing' => [
                'status' => 'processing',
                'request_message' => '请尽快处理',
                'user_message' => '人工核对中',
                'requested_at' => '2026-09-01 10:00:00',
                'resolved_at' => null,
            ],
            'resolved' => [
                'status' => 'resolved',
                'request_message' => '请尽快处理',
                'user_message' => '已处理完成',
                'requested_at' => '2026-09-01 10:00:00',
                'resolved_at' => '2026-09-02 10:00:00',
            ],
        ];
        foreach ($caseRows as $caseStatus => $caseRow) {
            $fake = new RecordingFakeDatabase(static function (string $sql) use ($caseRow) {
                if (strpos($sql, 'wx_users') !== false) {
                    return ['openid' => self::OPENID, 'username' => '管'];
                }
                if (strpos($sql, 'wx_pet_delivery_aftersales') !== false) {
                    return $caseRow;
                }
                if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                    return [
                        'out_trade_no' => '20260604000000abcdef0a',
                        'snapshot_json' => '{"pet_name":"公开样例猫","contact_phone":"13800138010"}',
                    ];
                }
                if (strpos($sql, 'wx_pet_deliveries') !== false) {
                    return ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'public'];
                }
                return null;
            });
            $service = $this->service($fake);
            $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);

            $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();
            $html = $this->bodyOf($response);

            self::assertSame(200, $this->statusOf($response), $caseStatus);
            self::assertStringContainsString('公开样例猫', $html, $caseStatus . ' 缺宠物名');
            self::assertStringContainsString('订单尾号', $html, $caseStatus . ' 缺订单尾号标签');
            self::assertStringContainsString('cdef0a', $html, $caseStatus . ' 缺订单尾号值');
            self::assertStringContainsString(
                'href="/app/order?n=20260604000000abcdef0a#material-3"',
                $html,
                $caseStatus . ' 返回入口未回本单'
            );
            self::assertStringNotContainsString('/app/orders?status=in_use', $html, $caseStatus . ' 仍指向进行中订单列表');
            self::assertStringNotContainsString('13800138010', $html, $caseStatus . ' 泄露手机号');
            self::assertStringNotContainsString(self::OPENID, $html, $caseStatus . ' 泄露 openid');
            unset($_GET['t']);
        }
    }

    /** 多单并存：身份来自 token 定位的 delivery，互不串单。 */
    public function testApplySubjectFollowsTheTokenLocatedDelivery(): void
    {
        $this->loginAs(self::OPENID);
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return [
                    'out_trade_no' => '20260604000000abcdef11',
                    'snapshot_json' => '{"pet_name":"售后样例猫"}',
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'ready_private'];
            }
            return null;
        });
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);

        $html = $this->bodyOf((new ManagedAfterSalesControllerDouble(new Request(), $service))->apply());

        self::assertStringContainsString('售后样例猫', $html);
        self::assertStringContainsString('cdef11', $html);
        self::assertStringNotContainsString('cdef0a', $html);
    }

    /** 渲染前属主复核失败（delivery 消失/越权）→ 404，不渲染身份。 */
    public function testApplyReturns404WhenSubjectOwnershipFails(): void
    {
        $this->loginAs(self::OPENID);
        $reads = 0;
        $fake = new RecordingFakeDatabase(static function (string $sql) use (&$reads) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return null; // 属主复核 join 落空
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                $reads++;
                return ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'public'];
            }
            return null;
        });
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('暂时无法找到可处理的素材', $this->bodyOf($response));
    }

    // ---------- POST ----------

    public function testApplyPostRejectsInvalidCsrfInSubprocess(): void
    {
        $result = wxc_test_controller_subprocess(
            'controllers/ManagedAfterSalesController.php',
            '(new ManagedAfterSalesController(new Request()))->apply()',
            'EnvConfig::override("PET_MATERIAL_AFTERSALES_SECRET", "subproc-secret");'
            . '$_SERVER["HTTP_USER_AGENT"] = "MicroMessenger/8.0";'
            . 'if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }'
            . '$_SESSION["OPENID"] = "oMasSubproc000000000001";'
            . '$_GET["t"] = (new PetMaterialAfterSales($wxcFake, "subproc-secret"))->issueWorkspaceToken(3, 1);'
        );

        // 非 ajax → jsonResponse=false → echo 纯文本错误信息
        self::assertStringContainsString('CSRF验证失败', $result['stdout']);
        self::assertStringNotContainsString('NO-DIE', $result['stdout']);
    }

    public function testApplyPostAcceptedRedirectsWithSubmittedFlag(): void
    {
        $this->loginAs(self::OPENID);
        $fake = $this->fakeForOwnedDelivery();
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = '请帮我加急处理';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();
        $location = (string) ($this->headersOf($response)['Location'] ?? '');

        self::assertSame(302, $this->statusOf($response));
        self::assertStringStartsWith('/app/delivery/aftersales?t=', $location);
        self::assertStringEndsWith('&submitted=1', $location);
        // 真实写入路径：事务内 insert wx_pet_delivery_aftersales
        self::assertContains('commit', $fake->calls);
        self::assertSame(1, count($fake->inserts));
        self::assertSame('wx_pet_delivery_aftersales', $fake->inserts[0]['table']);
        self::assertSame('请帮我加急处理', $fake->inserts[0]['data']['request_message']);
    }

    public function testApplyPostAcceptedReturnsJsonForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $service = $this->service($this->fakeForOwnedDelivery());
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = '请尽快';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();
        $payload = $this->jsonOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertTrue($payload['success']);
        self::assertSame('已提交，等待人工处理。', $payload['message']);
    }

    public function testApplyPostEmptyMessageRenders422(): void
    {
        $this->loginAs(self::OPENID);
        $service = $this->service($this->fakeForOwnedDelivery());
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = '';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();
        $html = $this->bodyOf($response);

        self::assertSame(422, $this->statusOf($response));
        self::assertStringContainsString('请填写处理说明后再提交', $html);
    }

    public function testApplyPostUnavailableWhenDeliveryVanishes(): void
    {
        $this->loginAs(self::OPENID);
        // 第一次读（ownerProjection）有行，submit 的 FOR UPDATE 读不到 → unavailable
        $reads = 0;
        $fake = new RecordingFakeDatabase(static function (string $sql) use (&$reads) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                $reads++;
                return $reads === 1
                    ? ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'public']
                    : null;
            }
            return null;
        });
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = '帮我看看';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('暂时无法找到可处理的素材', $this->bodyOf($response));
    }

    public function testApplyPostExistingCaseAcceptedAsRedirect(): void
    {
        $this->loginAs(self::OPENID);
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_delivery_aftersales') !== false) {
                return [
                    'id' => 9,
                    'status' => 'processing',
                    'request_message' => 'x',
                    'user_message' => '',
                    'requested_at' => '2026-09-01 10:00:00',
                    'resolved_at' => null,
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'public'];
            }
            return null;
        });
        $service = $this->service($fake);
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = '重复提交';

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();

        // 已有工单 → caseOutcome kind=accepted → 幂等重定向
        self::assertSame(302, $this->statusOf($response));
        self::assertStringEndsWith('&submitted=1', (string) ($this->headersOf($response)['Location'] ?? ''));
        self::assertSame(0, count($fake->inserts));
    }

    public function testApplyPostTransportRateLimitReturns429(): void
    {
        $this->loginAs(self::OPENID);
        $service = $this->service($this->fakeForOwnedDelivery());
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = 'x';
        $controller = new ManagedAfterSalesControllerDouble(new Request(), $service);
        $controller->rateLimitHit = true;

        $response = $controller->apply();

        self::assertSame(429, $this->statusOf($response));
        self::assertSame([['managed_aftersales_apply', 5, 3600]], $controller->rateLimitCalls);
    }

    public function testApplyPostSubjectRateLimitRenders429Html(): void
    {
        $this->loginAs(self::OPENID);
        $service = $this->service($this->fakeForOwnedDelivery());
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = 'x';
        // 真实 RateLimiter 预耗尽主体维度配额（5/3600）
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::check('managed_aftersales_apply_' . md5(self::OPENID), 5, 3600);
        }

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('请求过于频繁', $this->bodyOf($response));
    }

    public function testApplyPostSubjectRateLimitReturns429Json(): void
    {
        $this->loginAs(self::OPENID);
        $service = $this->service($this->fakeForOwnedDelivery());
        $_GET['t'] = $service->issueWorkspaceToken(self::DELIVERY_ID, self::VERSION);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['request_message'] = 'x';
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::check('managed_aftersales_apply_' . md5(self::OPENID), 5, 3600);
        }

        $response = (new ManagedAfterSalesControllerDouble(new Request(), $service))->apply();

        self::assertSame(429, $this->statusOf($response));
        self::assertSame('申请过于频繁，请稍后再试', $this->jsonOf($response)['message']);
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

    /** 真实服务 + fake DB + 固定 workspace secret */
    private function service(?RecordingFakeDatabase $fake = null): PetMaterialAfterSales
    {
        return new PetMaterialAfterSales($fake ?? new RecordingFakeDatabase(null), self::SECRET);
    }

    /** 归属 delivery 存在、无既有工单的 fake。 */
    private function fakeForOwnedDelivery(): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => self::DELIVERY_ID, 'current_version' => self::VERSION, 'status' => 'public'];
            }
            return null; // wx_pet_delivery_aftersales → 无工单
        });
    }

    private function rateLimitFile(string $key): string
    {
        return wxc_test_rate_limit_dir() . md5($key) . '.txt';
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        return (array) json_decode($this->bodyOf($response), true);
    }
}

final class ManagedAfterSalesControllerDouble extends ManagedAfterSalesController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];
    public bool $rateLimitHit = false;
    private PetMaterialAfterSales $service;

    public function __construct(Request $request, PetMaterialAfterSales $service)
    {
        $this->service = $service;
        parent::__construct($request);
    }

    protected function afterSales(): PetMaterialAfterSales
    {
        return $this->service;
    }

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return $this->rateLimitHit ? $this->error('请求过于频繁，请稍后再试', 429) : null;
    }
}

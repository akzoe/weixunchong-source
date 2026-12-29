<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/VoucherRefundController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * VoucherRefundController 行为契约：
 *  - POST：限流 (5, 60s)、voucher_code/reason 归一化、原因长度 10..500 边界、
 *    submitFullRefund 的 openid/phone 主体传参、outcome→HTTP 状态映射
 *    （UNAVAILABLE→503，其余→409）。
 *  - GET：退款页 noindex、subject 绑定查询、voucher-refund.js。
 */
final class VoucherRefundControllerHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EnvConfig::override('DEBUG_MODE', false);
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/voucher/refund';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    public function testPostSubmitsFullRefundWithPhoneSubjectAndReturns200(): void
    {
        // 手机号主体：openid='' 时 phone 必须透传（L78 Coalesce → '' 会让查询直接落空 → 409）
        $_SESSION['user_phone'] = '13800138000';
        $this->post(['voucher_code' => 'XC12345678', 'refund_reason' => str_repeat('原', 10)]);

        $voucher = ['id' => 7, 'voucher_code' => 'XC12345678', 'status' => 'pending', 'price' => 9.9, 'user_phone' => '13800138000', 'expire_time' => '2099-01-01 00:00:00'];
        $fake = new RecordingFakeDatabase(static function (string $sql) use ($voucher) {
            return strpos($sql, 'wx_voucher') !== false ? $voucher : null;
        });
        $controller = new VoucherRefundControllerDouble(new Request());

        $response = $this->withFakeDatabase($fake, static function () use ($controller): Response {
            return $controller->request([]);
        });
        $payload = $this->json($response);

        self::assertSame(200, $this->status($response));
        self::assertTrue($payload['success']);
        self::assertSame([['voucher_refund', 5, 60]], $controller->rateLimitCalls);
        // 事务内按 voucher_code+user_phone 锁定卡券
        self::assertNotEmpty(array_filter($fake->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_voucher') !== false && in_array('13800138000', (array) $q['params'], true);
        }));
    }

    public function testPostMapsMissingVoucherTo409AndDbFailureTo503(): void
    {
        $_SESSION['user_phone'] = '13800138000';
        $this->post(['voucher_code' => 'XC12345678', 'refund_reason' => str_repeat('原', 10)]);

        // 卡券不存在 → conflict → 409（L92 Identical/Ternary、L94 Dec/Inc）
        $conflict = $this->withFakeDatabase(new RecordingFakeDatabase(null), static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        self::assertSame(409, $this->status($conflict));
        self::assertSame('凭证不存在或不属于您', $this->json($conflict)['message'] ?? '');

        // DB 异常 → UNAVAILABLE → 503
        $down = new RecordingFakeDatabase(static function (): void {
            throw new RuntimeException('db down');
        });
        $unavailable = $this->withFakeDatabase($down, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        self::assertSame(503, $this->status($unavailable));
    }

    public function testPostValidatesVoucherCodeAndReasonBoundaries(): void
    {
        $_SESSION['user_phone'] = '13800138000';
        $fake = new RecordingFakeDatabase(null);

        // L26 UnwrapTrim：voucher_code 须 trim 后校验
        $this->post(['voucher_code' => ' XC12345678 ', 'refund_reason' => str_repeat('原', 10)]);
        $r1 = $this->withFakeDatabase($fake, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        self::assertSame('凭证不存在或不属于您', $this->json($r1)['message'] ?? '');

        // L63 UnwrapTrim：reason 长度按 trim 后计算
        $this->post(['voucher_code' => 'XC12345678', 'refund_reason' => '  ' . str_repeat('原', 8)]);
        $r2 = $this->withFakeDatabase($fake, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        self::assertSame('请填写退款原因（至少 10 字，便于客服处理）', $this->json($r2)['message'] ?? '');

        // L67：reason 恰好 500 字必须放行（>= mutant 会拒绝）
        $this->post(['voucher_code' => 'XC12345678', 'refund_reason' => str_repeat('原', 500)]);
        $r3 = $this->withFakeDatabase($fake, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        self::assertSame('凭证不存在或不属于您', $this->json($r3)['message'] ?? '');

        // 501 字拒绝
        $this->post(['voucher_code' => 'XC12345678', 'refund_reason' => str_repeat('原', 501)]);
        $r4 = $this->withFakeDatabase($fake, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        self::assertSame('退款原因过长', $this->json($r4)['message'] ?? '');
    }

    public function testPartialRefundStillRunsInputValidationAndReturns200(): void
    {
        $_SESSION['user_phone'] = '13800138000';
        $this->post([
            'voucher_code' => '',
            'refund_reason' => str_repeat('原', 10),
            'refund_type' => 'partial',
        ]);

        $response = $this->withFakeDatabase(new RecordingFakeDatabase(null), static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });

        self::assertSame(200, $this->status($response));
        self::assertSame('缺少凭证码', $this->json($response)['message'] ?? '');
    }

    public function testGetRefundPageBindsSubjectAndRendersNoindexWithScript(): void
    {
        // openid 主体（is_wechat 路径）：L123 Coalesce → '' 会让 openid 查询落空
        $_SESSION['OPENID'] = 'oUser';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['voucher_code' => 'XC12345678'];

        $voucher = ['id' => 7, 'voucher_code' => 'XC12345678', 'status' => 'pending', 'price' => 9.9, 'user_phone' => '13800138000', 'expire_time' => '2099-01-01 00:00:00'];
        $fake = new RecordingFakeDatabase(static function (string $sql, array $params) use ($voucher) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['username' => '管'];
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return $voucher;
            }
            return null;
        });

        $response = $this->withFakeDatabase($fake, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        $html = $this->body($response);

        self::assertSame(200, $this->status($response));
        self::assertStringContainsString('确认提交退款申请', $html);
        self::assertStringNotContainsString('没找到这条记录', $html);
        // L149 TrueValue：退款页必须 noindex
        self::assertStringContainsString('noindex,nofollow', $html);
        // L157 ArrayItemRemoval：页面脚本必须加载（含 textarea-counter）
        // 模板含同名 HTML 注释，断言 <script src>?v= 形态
        self::assertStringContainsString('/js/pages/voucher-refund.js?v=', $html);
        self::assertStringContainsString('/js/components/textarea-counter.js?v=', $html);
        // L142：我的退款列表按 openid 主体 + LIMIT 10 绑定（limit 内联进 SQL）
        $listQuery = array_values(array_filter($fake->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_refund_requests') !== false && in_array('oUser', (array) $q['params'], true);
        }));
        self::assertNotEmpty($listQuery);
        self::assertStringContainsString('LIMIT 10', (string) $listQuery[0]['sql']);
    }

    public function testGetRefundPageBindsPhoneSubjectWhenNoOpenid(): void
    {
        // L123 Coalesce：phone 主体查询参数必须透传 —— '' ?? $phone → ''
        // 会让手机号主体的券查询落空，页面误显示「没找到这条记录」。
        unset($_SESSION['OPENID']);
        $_SESSION['user_phone'] = '13800138000';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['voucher_code' => 'XC12345678'];

        $voucher = ['id' => 7, 'voucher_code' => 'XC12345678', 'status' => 'pending', 'price' => 9.9, 'user_phone' => '13800138000', 'expire_time' => '2099-01-01 00:00:00'];
        $fake = new RecordingFakeDatabase(static function (string $sql, array $params) use ($voucher) {
            if (strpos($sql, 'wx_users') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                // 主体绑定：phone 必须作为参数传给券查询
                return in_array('13800138000', (array) $params, true) ? $voucher : null;
            }
            return null;
        });

        $response = $this->withFakeDatabase($fake, static function (): Response {
            return (new VoucherRefundControllerDouble(new Request()))->request([]);
        });
        $html = $this->body($response);

        self::assertSame(200, $this->status($response));
        self::assertStringContainsString('确认提交退款申请', $html);
        self::assertStringNotContainsString('没找到这条记录', $html);
    }

    /** @param array<string,string> $post */
    private function post(array $post): void
    {
        $_POST = $post + ['csrf_token' => CsrfProtection::refreshToken()];
    }

    /** @param callable():Response $run */
    private function withFakeDatabase(RecordingFakeDatabase $fake, callable $run): Response
    {
        $dbProp = wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'));
        $authProp = wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'));
        $previousDb = $dbProp->getValue();
        $previousAuth = $authProp->getValue();
        $dbProp->setValue(null, $fake);
        $authProp->setValue(null, $fake);
        try {
            return $run();
        } finally {
            $dbProp->setValue(null, $previousDb);
            $authProp->setValue(null, $previousAuth);
        }
    }

    private function status(Response $response): int
    {
        return (int) wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'))->getValue($response);
    }

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode($this->body($response), true);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

final class VoucherRefundControllerDouble extends VoucherRefundController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return null;
    }
}

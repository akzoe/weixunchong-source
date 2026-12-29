<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../core/modules/PublicPoster/PublicPoster.php';
require_once __DIR__ . '/../../controllers/PosterController.php';

/**
 * PosterController · 寻宠专页 / A4 海报 / 手机海报 集成测试
 *
 * 覆盖：
 *   - PublicPoster 公开数据投影
 *   - page() / a4() / phone() happy path（插测试订单 → 渲染 → 断言关键字段）
 *   - page() / a4() / phone() 404 路径（订单不存在 / 非公开订单号 / 未生效订单）
 *
 * 不覆盖：
 *   - nginx rewrite（/page/{order}.html → /app/poster/page/{order}）— nginx 层验证由 curl/nginx -t 完成
 *   - SEO meta 完整性（base layout 自带，由 base.php 单元保证）
 */
final class PosterControllerTest extends IntegrationTestCase
{
    private PosterController $controller;
    private string $testOrderNumber;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        $appConfig = require APP_ROOT . '/config/app.php';
        View::init($appConfig['view']);

        $this->bootRequestContext();
        $this->testOrderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $this->controller = new PosterController(new Request());
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && isset($this->testOrderNumber)) {
            $this->db->executeTestSql(
                'DELETE FROM wx_submitted_info WHERE order_number = ?',
                [$this->testOrderNumber]
            );
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }
        parent::tearDown();
    }

    // ── 公开数据投影 ────────────────────────────────────────────────────

    public function testExtractDistrictWithSpaceSeparated(): void
    {
        self::assertSame('清城区', $this->projectPoster(['pay_lostarea' => '广东省 清远市 清城区'])['district']);
    }

    public function testExtractDistrictWithSingleSegment(): void
    {
        self::assertSame('北京市', $this->projectPoster(['pay_lostarea' => '北京市'])['district']);
    }

    public function testExtractDistrictBlankReturnsBendi(): void
    {
        self::assertSame('本地', $this->projectPoster(['pay_lostarea' => ''])['district']);
        self::assertSame('本地', $this->projectPoster(['pay_lostarea' => '   '])['district']);
    }

    public function testParsePhotosJsonArray(): void
    {
        $this->assertPrivatePhotoProjection('["https://img.weixunchong.com/a.jpg","https://img.weixunchong.com/b.jpg"]');
    }

    public function testParsePhotosCommaSeparated(): void
    {
        $this->assertPrivatePhotoProjection('https://img.weixunchong.com/a.jpg, https://img.weixunchong.com/b.jpg');
    }

    private function assertPrivatePhotoProjection(string $stored): void
    {
        $this->seedOrder(['pay_photos' => $stored]);
        $seen = [];
        $poster = new PublicPoster(null, static function (string $source) use (&$seen): array {
            $seen[] = $source;
            return ['content' => file_get_contents(APP_ROOT . '/assets/img/logo.png'), 'content_type' => 'image/png'];
        });
        $data = $poster->load($this->testOrderNumber);
        self::assertCount(2, $data['photos']);
        foreach ($data['photos'] as $index => $url) {
            self::assertStringStartsWith('/app/poster/page/' . $this->testOrderNumber . '?photo=', $url);
            self::assertStringNotContainsString('.jpg', $url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('photo', $poster->loadPhoto($this->testOrderNumber, $index, $query['v'])['kind']);
        }
        self::assertSame(['https://img.weixunchong.com/a.jpg', 'https://img.weixunchong.com/b.jpg'], $seen);
    }

    public function testParsePhotosEmpty(): void
    {
        self::assertSame([], $this->projectPoster(['pay_photos' => ''])['photos']);
        self::assertSame([], $this->projectPoster(['pay_photos' => '   '])['photos']);
    }

    public function testSanitizePhoneStripsNonDigitsExceptPlusAndDash(): void
    {
        // 保留 + 和 -（tel: URI 协议规范允许，便于显示分隔），仅去汉字 / 字母 / 空格
        self::assertSame('138-0000-1234', $this->projectPoster(['pay_number' => '138-0000-1234abc'])['contactPhone']);
        self::assertSame('+8613800001234', $this->projectPoster(['pay_number' => '+86 138 0000 1234'])['contactPhone']);
        self::assertSame('13800001234', $this->projectPoster(['pay_number' => '138汉字0000xx1234'])['contactPhone']);
    }

    // ── happy path：page() / a4() / phone() ──────────────────────────────

    public function testPageHappyPathReturns200WithPetInfo(): void
    {
        $this->seedOrder([
            'pay_species' => 'DOG',
            'pay_petname' => '测试宠物可乐',
            'pay_lostarea' => '广东省 清远市 清城区',
            'pay_lostlocation' => '小区门口',
            'pay_number' => '13800001234',
            'pay_content' => '请求各位邻居帮忙留意。',
            'pay_photos' => '/uploads/test.jpg',
            'pay_petsex' => '公',
            'pay_furcolor' => '金黄',
            'pay_name' => '机主真名禁止外泄',
            'openid' => 'oPOSTER_LEAK_PROBE',
        ]);

        $response = $this->controller->page(['order' => $this->testOrderNumber]);
        $info = $this->extractResponseInfo($response);

        self::assertSame(200, $info['status']);
        self::assertStringContainsString('测试宠物可乐', $info['content']);
        self::assertStringContainsString('清城区', $info['content']);
        self::assertStringContainsString('13800001234', $info['content']);
        self::assertStringContainsString('狗狗', $info['content']);
        self::assertStringContainsString('急寻', $info['content']);
        // 应含 SEO og:image / og:title 由 base layout 注入
        self::assertStringContainsString('og:title', $info['content']);
        // PII 守护（端到端）：公开寻宠页严禁泄露机主真名 pay_name 与身份 openid
        self::assertStringNotContainsString('机主真名禁止外泄', $info['content'], '公开寻宠页严禁泄露 pay_name 机主真名（PII）');
        self::assertStringNotContainsString('oPOSTER_LEAK_PROBE', $info['content'], '公开寻宠页严禁泄露 openid');
    }

    public function testVisitorFacingShareAndA4UrlsUseRequestHostNotConfiguredSiteRoot(): void
    {
        $this->seedOrder([
            'pay_species' => 'DOG',
            'pay_petname' => '请求主机雪球',
            'pay_lostarea' => '广东省 清远市 清城区',
            'pay_lostlocation' => '小区门口',
            'pay_number' => '13800001234',
            'pay_content' => '请求各位邻居帮忙留意。',
        ]);

        EnvConfig::override('SITE_URL', 'http://localhost');
        $this->resetConfigCache();
        $_SERVER['HTTP_HOST'] = '127.0.0.1:8788';
        $_SERVER['SERVER_NAME'] = '127.0.0.1';
        $_SERVER['HTTPS'] = 'off';
        $this->controller = new PosterController(new Request());

        $page = $this->extractResponseInfo($this->controller->page(['order' => $this->testOrderNumber]));
        $a4 = $this->extractResponseInfo($this->controller->a4(['order' => $this->testOrderNumber]));
        $expected = 'http://127.0.0.1:8788/page/' . $this->testOrderNumber . '.html';

        self::assertSame(200, $page['status']);
        self::assertSame(200, $a4['status']);
        self::assertStringContainsString('data-share-url="' . $expected . '"', $page['content']);
        self::assertStringContainsString('class="poster-share__url flow-preview-value" href="' . $expected . '"', $page['content']);
        self::assertStringNotContainsString('data-share-url="http://localhost/page/', $page['content']);
        self::assertStringNotContainsString('class="poster-share__url flow-preview-value" href="http://localhost/page/', $page['content']);
        self::assertStringContainsString('rel="canonical" href="http://localhost/page/' . $this->testOrderNumber . '.html"', $page['content']);
        self::assertStringContainsString('data-qr="' . $expected . '"', $a4['content']);
        self::assertStringContainsString('href="' . $expected . '">查看公开寻宠页</a>', $a4['content']);
        self::assertStringNotContainsString('http://localhost/page/', $a4['content']);
    }

    public function testA4HappyPathReturns200WithPrintCss(): void
    {
        $this->seedOrder([
            'pay_species' => 'CAT',
            'pay_petname' => '布丁',
            'pay_lostarea' => '北京市 北京市 东城区',
            'pay_number' => '13800002345',
        ]);

        $response = $this->controller->a4(['order' => $this->testOrderNumber]);
        $info = $this->extractResponseInfo($response);

        self::assertSame(200, $info['status']);
        self::assertStringContainsString('布丁', $info['content']);
        self::assertStringContainsString('猫咪', $info['content']);
        self::assertStringContainsString('东城区', $info['content']);
        // A4 print CSS 标志
        self::assertStringContainsString('@page { size: A4 portrait', $info['content']);
        // toolbar 应提供真实打印操作和无需登录的返回路径
        self::assertStringContainsString('id="printPoster"', $info['content']);
        self::assertStringContainsString('打印或保存 PDF', $info['content']);
        self::assertStringContainsString('href="/page/', $info['content']);
        // 自包含视图：不应含 base layout 的 weui-page 容器
        self::assertStringNotContainsString('weui-page__bd', $info['content']);
    }

    /**
     * 回归：A4 海报「走失日」的年份必须取走失日期的年份，而非当前年份。
     * 旧 bug（a4.php）：$lostYearText = date('Y') 漏传 $lostTs，跨年查看时显示当前年。
     * 判别串用带空格的「2023 年」——keyinfo「走失时间」行原样显示 '2023-05-20'（不含此串），
     * 报头 a4-masthead__date 显示当前年（不含 2023），故「2023 年」仅在 $lostYearText 修对后出现。
     */
    public function testA4LostDateUsesLostYearNotCurrentYear(): void
    {
        $this->seedOrder([
            'pay_species' => 'CAT',
            'pay_petname' => '回归布丁',
            'pay_lostarea' => '北京市 北京市 东城区',
            'pay_losttime' => '2023-05-20',
            'pay_number' => '13800002346',
        ]);

        $response = $this->controller->a4(['order' => $this->testOrderNumber]);
        $info = $this->extractResponseInfo($response);

        self::assertSame(200, $info['status']);
        self::assertStringContainsString('2023 年', $info['content'], 'A4 走失日年份应为走失日期年份（2023），不得用当前年份');
    }

    public function testPhoneHappyPathReturns200WithFriendCircleStyle(): void
    {
        $this->seedOrder([
            'pay_species' => 'DOG',
            'pay_petname' => '多多',
            'pay_lostarea' => '天津市 天津市 津南区',
            'pay_number' => '13800003456',
        ]);

        $response = $this->controller->phone(['order' => $this->testOrderNumber]);
        $info = $this->extractResponseInfo($response);

        self::assertSame(200, $info['status']);
        self::assertStringContainsString('多多', $info['content']);
        self::assertStringContainsString('津南区', $info['content']);
        self::assertStringContainsString('长截屏', $info['content']);
        self::assertStringContainsString('href="/page/' . $this->testOrderNumber . '.html" aria-label="返回寻宠页">返回寻宠页</a>', $info['content']);
        self::assertStringNotContainsString('长按图片保存', $info['content']);
        // 自包含视图
        self::assertStringNotContainsString('weui-page__bd', $info['content']);
    }

    // ── 404 路径 ─────────────────────────────────────────────────────────

    public function testPageNotFoundForMissingOrder(): void
    {
        $response = $this->controller->page(['order' => '8888888888']);
        $info = $this->extractResponseInfo($response);
        self::assertSame(404, $info['status']);
        self::assertStringNotContainsString('href="/app/orders"', $info['content']);
        self::assertStringContainsString('href="/app/"', $info['content']);
    }

    public function testPageNotFoundForNonNumeric(): void
    {
        $response = $this->controller->page(['order' => 'abcdef']);
        $info = $this->extractResponseInfo($response);
        self::assertSame(404, $info['status']);
    }

    public function testPageNotFoundForRefundOrderNumber(): void
    {
        $response = $this->controller->page(['order' => 'RF' . $this->testOrderNumber]);
        $info = $this->extractResponseInfo($response);
        self::assertSame(404, $info['status']);
    }

    public function testPageNotFoundForUnpaidOrder(): void
    {
        $this->seedOrder([
            'pay_petname' => '未付款宠物',
            'trade_state' => 'NOTPAY',
            'order_state' => 'WAITING',
        ]);

        $response = $this->controller->page(['order' => $this->testOrderNumber]);
        $info = $this->extractResponseInfo($response);
        self::assertSame(404, $info['status']);
    }

    public function testA4NotFoundForMissingOrder(): void
    {
        $response = $this->controller->a4(['order' => '8888888889']);
        $info = $this->extractResponseInfo($response);
        self::assertSame(404, $info['status']);
    }

    public function testPhoneNotFoundForMissingOrder(): void
    {
        $response = $this->controller->phone(['order' => '8888888890']);
        $info = $this->extractResponseInfo($response);
        self::assertSame(404, $info['status']);
    }

    // ── 工具 ─────────────────────────────────────────────────────────────

    private function bootRequestContext(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/poster/page/test';
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = 'off';
    }

    /**
     * 插入测试订单到 wx_submitted_info。
     * tearDown 自动清理 testOrderNumber 行。
     */
    private function seedOrder(array $overrides): void
    {
        $defaults = [
            'openid' => 'oTEST_POSTER_' . bin2hex(random_bytes(4)),
            'pay_name' => '测试用户',
            'pay_number' => '13800000000',
            'pay_losttime' => '2026-04-25 10:00',
            'pay_lostarea' => '北京市 北京市 朝阳区',
            'pay_species' => 'DOG',
            'pay_lostlocation' => '小区门口',
            'pay_petname' => '测试宠物',
            'pay_furcolor' => '黄',
            'pay_pettype' => '混血',
            'pay_petsex' => '公',
            'pay_petsize' => '中型',
            'pay_photos' => '',
            'pay_content' => '',
            'pay_plan' => '128',
            'order_number' => $this->testOrderNumber,
            'submit_time' => date('Y-m-d H:i:s'),
            'pay_time' => date('Y-m-d H:i:s'),
            'pay_time_stamp' => time(),
            'trade_state' => 'SUCCESS',
            'order_state' => 'USING',
        ];
        $row = array_merge($defaults, $overrides);
        $this->db->insert('wx_submitted_info', $row);
    }

    private function projectPoster(array $overrides): array
    {
        $row = array_merge([
            'order_number' => '20260604000000abcdef01',
            'pay_species' => 'CAT',
            'pay_petname' => '爱宠',
            'pay_pettype' => '',
            'pay_petsex' => '',
            'pay_petsize' => '',
            'pay_furcolor' => '',
            'pay_losttime' => '2026-08-01',
            'pay_lostarea' => '北京市',
            'pay_lostlocation' => '',
            'pay_number' => '',
            'pay_content' => '请帮忙留意。',
            'pay_photos' => '',
            'ai_polished_text' => '',
        ], $overrides);
        $poster = new PublicPoster(static fn(string $orderNumber): ?array => $row);
        $result = $poster->load((string) $row['order_number']);
        self::assertIsArray($result);
        return $result;
    }

    /**
     * @return array{status:int, content:string}
     */
    private function extractResponseInfo(Response $response): array
    {
        $ref = new ReflectionClass($response);
        return [
            'status'  => (int) wxc_test_accessible($ref->getProperty('statusCode'))->getValue($response),
            'content' => (string) wxc_test_accessible($ref->getProperty('content'))->getValue($response),
        ];
    }
}

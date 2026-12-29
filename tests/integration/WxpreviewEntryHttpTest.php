<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * wxpreview 薄入口 HTTP 行为链（G17 整改 2026-07-03）。
 *
 * 薄入口是过程式脚本（header + exit），无法进程内调用；此前仅有静态 grep
 * 契约——改坏跳转目标或漏掉 exit 不会红。本测试起真实 php -S（dev router
 * 镜像 nginx 直入）+ 手工种 session 文件，行为断言四条路径：
 *   未登录 302 → /app/login；越权 302 → 404-cant-visit-others；
 *   未支付订单 404；本人 USING 订单 200 + 转义输出。
 */
final class WxpreviewEntryHttpTest extends IntegrationTestCase
{
    private static ?int $serverPid = null;
    private static string $base = '';
    private static string $sessionDir = '';

    private string $openid;
    private string $orderNumber;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $root = dirname(__DIR__, 2);
        $port = random_int(8790, 8850);
        self::$base = 'http://127.0.0.1:' . $port;
        self::$sessionDir = sys_get_temp_dir() . '/wxc-wxpreview-http-' . getmypid();
        if (!is_dir(self::$sessionDir)) {
            mkdir(self::$sessionDir, 0700, true);
        }

        $configPath = getenv('APP_CONFIG_PATH') ?: $root . '/.env.php.test';
        $errLog = self::$sessionDir . '/php-s-err.log';
        $cmd = sprintf(
            'APP_CONFIG_PATH=%s DEBUG_AUTO_LOGIN=0 ENV=testing php -d session.save_path=%s -S 127.0.0.1:%d -t %s %s >%s 2>&1 & echo $!',
            escapeshellarg($configPath),
            escapeshellarg(self::$sessionDir),
            $port,
            escapeshellarg($root),
            escapeshellarg($root . '/tools/php-dev-router.php'),
            escapeshellarg($errLog)
        );
        self::$serverPid = (int) trim((string) shell_exec($cmd));

        $error = PhpServerFixture::wait(
            self::$base . '/?__ping',
            'php-dev-router',
            $errLog,
            5.0
        );
        if ($error !== '') {
            self::fail($error);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverPid) {
            @posix_kill(self::$serverPid, 15);
        }
        foreach (glob(self::$sessionDir . '/sess_*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$sessionDir);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }
        $this->openid = 'test_wxp_' . bin2hex(random_bytes(8));
        $this->orderNumber = date('YmdHis') . bin2hex(random_bytes(4));
        $this->cleanupRecords();
        $this->seedUser($this->openid);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->cleanupRecords();
        }
        parent::tearDown();
    }

    public function testAnonymousRequestRedirectsToLoginWithReturnPath(): void
    {
        $this->seedOrder();

        $res = $this->httpGet('/wxpreview/' . $this->orderNumber);

        self::assertSame(302, $res['status'], '未登录必须 302');
        self::assertSame(
            '/app/login?return=' . rawurlencode('/wxpreview/' . $this->orderNumber),
            $res['location'],
            '必须跳登录并携带 return 回跳路径'
        );
    }

    public function testCrossAccountAccessReturnsNotFoundWithoutExistenceDisclosure(): void
    {
        $this->seedOrder();
        $intruderOpenid = 'test_wxp_intruder_' . bin2hex(random_bytes(4));
        $this->seedUser($intruderOpenid);
        $intruder = $this->seedSession($intruderOpenid);

        $res = $this->httpGet('/wxpreview/' . $this->orderNumber, $intruder);

        self::assertSame(404, $res['status'], '跨账户访问必须不泄露订单存在性');
    }

    public function testUnpaidOrderIsNotPreviewable(): void
    {
        $this->seedOrder(['trade_state' => 'NOTPAY', 'order_state' => 'PENDINGPAY']);
        $sessionId = $this->seedSession($this->openid);

        $res = $this->httpGet('/wxpreview/' . $this->orderNumber, $sessionId);

        self::assertSame(404, $res['status'], '未支付订单不得预览（moment of truth 仅付费可见）');
    }

    public function testOwnerSeesRenderedAdCardWithEscapedContent(): void
    {
        // XSS 探针写入走失地点：渲染输出必须为转义后形态
        $this->seedOrder(['pay_lostlocation' => '朝阳公园<script>alert(1)</script>']);
        $sessionId = $this->seedSession($this->openid);

        $res = $this->httpGet('/wxpreview/' . $this->orderNumber, $sessionId);

        self::assertSame(200, $res['status'], '本人 USING 订单必须可预览');
        self::assertStringContainsString('wxp-card', $res['body'], '广告卡结构缺失');
        self::assertStringContainsString('微寻宠同城', $res['body'], '品牌昵称缺失');
        self::assertStringContainsString('wxp-ad-flag', $res['body'], '广告标识缺失');
        self::assertStringContainsString('id="pcNotice"', $res['body'], 'PC 降级提示节点缺失');
        self::assertStringNotContainsString('<script>alert(1)</script>', $res['body'], '走失地点必须转义输出');
        self::assertStringContainsString('&lt;script&gt;', $res['body'], '应看到转义后的探针（证明经过 htmlspecialchars 而非被剥离后消失）');
        self::assertStringNotContainsString($this->openid, $res['body'], '不得泄露 openid');
    }

    private function seedUser(string $openid): void
    {
        $existing = $this->db->getRow('SELECT openid FROM wx_users WHERE openid = ?', [$openid]);
        if ($existing) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => 'wxpreview_http_test',
            'avatar_url' => '',
            'admin_role' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
    }

    /** 手工种 session 文件（与 php -S 的 session.save_path 同目录），返回 session id */
    private function seedSession(string $openid): string
    {
        $sessionId = 'wxctest' . bin2hex(random_bytes(13));
        file_put_contents(
            self::$sessionDir . '/sess_' . $sessionId,
            'OPENID|' . serialize($openid)
        );
        return $sessionId;
    }

    /** @return array{status:int,location:string,body:string} */
    private function httpGet(string $path, string $sessionId = ''): array
    {
        $appConfig = require dirname(__DIR__, 2) . '/config/app.php';
        $sessionName = (string) ($appConfig['session']['name'] ?? 'WEIXUNCHONG');

        $headers = "User-Agent: Mozilla/5.0 MicroMessenger PHPUnit\r\n";
        if ($sessionId !== '') {
            $headers .= 'Cookie: ' . $sessionName . '=' . $sessionId . "\r\n";
        }

        $body = (string) @file_get_contents(self::$base . $path, false, stream_context_create([
            'http' => [
                'timeout' => 10,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => $headers,
            ],
        ]));

        $status = 0;
        $location = '';
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
                $status = (int) $m[1];
            } elseif (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, strlen('Location:')));
            }
        }

        return ['status' => $status, 'location' => $location, 'body' => $body];
    }

    private function seedOrder(array $overrides = []): void
    {
        $row = array_merge([
            'order_number' => $this->orderNumber,
            'openid' => $this->openid,
            'pay_time_stamp' => time(),
            'trade_state' => 'SUCCESS',
            'order_state' => 'USING',
            'pay_plan' => 99.00,
            'pay_species' => 'DOG',
            'pay_district' => '朝阳区',
            'pay_losttime' => date('Y-m-d'),
            'pay_lostlocation' => '朝阳公园北门',
            'pay_photos' => '[]',
            'pay_content' => '',
            'pay_petname' => '测试宠物',
            'pay_number' => '13800138000',
            'aftersales_state' => 'NOT_APPLIED',
            'submit_time' => date('Y-m-d H:i:s'),
        ], $overrides);

        $this->db->insert('wx_submitted_info', $row);
    }

    private function cleanupRecords(): void
    {
        $this->db->delete('wx_submitted_info', 'openid = ?', [$this->openid]);
        $this->db->delete('wx_users', 'openid = ?', [$this->openid]);
    }
}

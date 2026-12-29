<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/OrderController.php';
require_once APP_ROOT . '/admin/views/layout/_ticket-helper.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AdminOrderController 刻画性覆盖测试（订单 collection + 直接退款 + 人工核验）。
 *
 * 覆盖：
 *  - index()：AdminCollectionWorkbench::orders 过滤组合、非法筛选短路、
 *    分页钳制（p 超页 → clamp 到 total_pages）、loadStatusStats 计数与未知状态丢弃；
 *  - refund()：secure-post 链、缺 id 200、限流 429、服务层三类返回
 *    （查无订单 / 渠道拒绝 / 已完成幂等回放——不触达真实渠道）；
 *  - verify()：secure-post 链、缺 id、限流、pending → used 成功路径 + 审计、
 *    非 pending 拒绝 + 回滚。
 *
 * FIXED: verify() 限流分支原先漏传 HTTP 429（同文件 refund() 与其余 admin
 *   限流分支均返回 429）——已在 OrderController.php 补上 `, 429`，
 *   testVerifyRateLimitedReturns429 为回归测试。
 *
 * 不可达分支说明：
 *  - refund() 的网关调用（dispatchDirectRefund）需要真实支付渠道，
 *    按任务约束不触达；其前置拒绝与幂等回放路径已覆盖；
 *  - loadStatusStats 的未知状态分支用 'legacy_unknown' 行覆盖 isset 防御。
 */
final class AdminOrderControllerCoverageTest extends TestCase
{
    private const SEC_PASSWORD = 'sec-ok-123';

    /** @var mixed */
    private $previousDbInstance;
    /** @var list<string> */
    private array $rateFilesCreated = [];
    private string $auditFile;
    private string $auditBefore = '';

    protected function setUp(): void
    {
        parent::setUp();
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousDbInstance = $prop->getValue();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = ['admin_auth_mode' => 'password', 'admin_username' => 'tester'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        EnvConfig::override('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH', password_hash(self::SEC_PASSWORD, PASSWORD_BCRYPT));
        // 角色守护豁免要求 APP_ENV=testing 且 !Config::isProduction()。
        EnvConfig::override('ENV', 'test');
        Config::reload();
        DashboardConfig::reload();
        $this->auditFile = APP_ROOT . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $this->auditBefore = is_file($this->auditFile) ? (string) file_get_contents($this->auditFile) : '';
    }

    protected function tearDown(): void
    {
        foreach ($this->rateFilesCreated as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->rateFilesCreated = [];
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        EnvConfig::resetForTesting();
        Config::reload();
        DashboardConfig::reload();
        parent::tearDown();
    }

    // ---------- helpers ----------

    private function controller(RecordingFakeDatabase $db): AdminOrderController
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
        return new AdminOrderController();
    }

    private function rateFile(string $key): string
    {
        return wxc_test_rate_limit_dir() . md5($key) . '.txt';
    }

    private function exhaustRateLimit(string $key, int $count): void
    {
        $dir = rtrim(wxc_test_rate_limit_dir(), '/');
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $file = $this->rateFile($key);
        file_put_contents($file, time() . '|' . $count);
        $this->rateFilesCreated[] = $file;
    }

    private function postSecure(array $extra = []): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'tok-' . bin2hex(random_bytes(4));
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = array_merge([
            'csrf_token' => $_SESSION['CSRF_TOKEN'],
            'sec_password' => self::SEC_PASSWORD,
        ], $extra);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function captureJson(callable $call): array
    {
        ob_start();
        $call();
        $raw = (string) ob_get_clean();
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, '必须输出 JSON：' . $raw);
        return ['status' => http_response_code(), 'body' => $decoded];
    }

    private function captureHtml(callable $call): string
    {
        ob_start();
        $call();
        return (string) ob_get_clean();
    }

    private function auditTail(): string
    {
        return is_file($this->auditFile)
            ? substr((string) file_get_contents($this->auditFile), strlen($this->auditBefore))
            : '';
    }

    /** index() 集合路由：COUNT + 列表 + GROUP BY 状态统计。 */
    private function collectionDb(int $total, array $rows = [], array $statusRows = []): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(
            static function (string $sql) use ($total): ?array {
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => $total] : null;
            },
            static function (string $sql) use ($rows, $statusRows): array {
                if (strpos($sql, 'GROUP BY status') !== false) {
                    return $statusRows;
                }
                return $rows;
            }
        );
    }

    // ---------- pageJs / index ----------

    public function testPageDefinitionDeclaresOrdersAsset(): void
    {
        self::assertSame('js/pages/orders.js', AdminPageDefinition::resolve('orders')['page_script']);
    }

    public function testIndexRendersEmptyCollectionWithStats(): void
    {
        $db = $this->collectionDb(0, [], [
            ['status' => 'pending', 'n' => 3],
            ['status' => 'used', 'n' => 5],
            ['status' => 'legacy_unknown', 'n' => 99], // 未知状态必须被丢弃
        ]);
        $controller = $this->controller($db);
        $_GET = [];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('未找到符合条件的订单', $html);
        self::assertStringContainsString('全部（8）', $html, 'total 必须只汇总已知状态');
        self::assertStringContainsString('待核验（3）', $html);
        self::assertStringContainsString('已核验（5）', $html);

        $list = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'ORDER BY id DESC') !== false;
        }));
        self::assertCount(1, $list);
        self::assertSame([20, 0], $list[0]['params'], '默认第 1 页 offset=0 pageSize=20');
    }

    public function testIndexPassesKeywordAndStatusAsParameters(): void
    {
        $row = [
            'id' => 7, 'voucher_code' => 'V-TEST-1', 'user_openid' => 'o_abc',
            'plan_type' => 'basic', 'price' => '138.00', 'status' => 'pending',
            'purchase_time' => '2026-09-20 10:00:00', 'user_phone' => '13800001111',
            'payment_channel' => 'wechat',
        ];
        $db = $this->collectionDb(1, [$row]);
        $controller = $this->controller($db);
        $_GET = ['status' => 'pending', 'keyword' => 'V-TEST'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        $count = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'COUNT(*) as total') !== false;
        }));
        self::assertCount(1, $count);
        self::assertSame(
            ['%V-TEST%', '%V-TEST%', '%V-TEST%', 'pending'],
            $count[0]['params'],
            '关键词必须三字段 LIKE 参数化 + 状态参数'
        );
        self::assertStringContainsString('V-TEST-1', $html);
        self::assertStringContainsString('核验', $html, 'pending 行必须给核验动作');
        self::assertStringContainsString('data-action="modal-open" data-modal="refund"', $html, 'pending 行必须给退款动作');
        self::assertStringContainsString('138****1111', $html, '手机号必须脱敏展示');
    }

    public function testIndexClampsPageBeyondTotal(): void
    {
        $db = $this->collectionDb(45);
        $controller = $this->controller($db);
        $_GET = ['p' => '99'];

        $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        $list = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'ORDER BY id DESC') !== false;
        }));
        // total=45/pageSize=20 → totalPages=3 → page 钳到 3 → offset 40
        self::assertSame([20, 40], array_slice($list[0]['params'], -2), '超页必须钳到 total_pages');
    }

    public function testIndexInvalidDateRangeSkipsQueries(): void
    {
        $db = $this->collectionDb(0);
        $controller = $this->controller($db);
        $_GET = ['date_from' => '2026-09-20', 'date_to' => '2026-09-01'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('请先修正筛选条件', $html);
        self::assertStringContainsString('开始日期不能晚于结束日期', $html);
        $countQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'COUNT(*) as total') !== false;
        }));
        self::assertSame([], $countQueries, '筛选非法时不得执行 COUNT 查询');
    }

    // ---------- refund ----------

    public function testRefundRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(405, $res['status']);
        self::assertSame('Method Not Allowed', $res['body']['message']);
    }

    public function testRefundRejectsInvalidCsrf(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'real-token';
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = ['csrf_token' => 'forged', 'sec_password' => self::SEC_PASSWORD];

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('CSRF验证失败', $res['body']['message']);
    }

    public function testRefundRejectsWrongSecondaryPassword(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['sec_password' => 'wrong-password', 'id' => 7]);
        $ip = (string) $_SERVER['REMOTE_ADDR'];
        $actor = AdminActor::current();
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_global_' . hash('sha256', $ip));
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_fail_' . hash('sha256', $actor . '|' . $ip . '|sec_password'));

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('二级密码验证失败', $res['body']['message']);
        self::assertStringContainsString('sec_password_failed', $this->auditTail());
    }

    public function testRefundMissingIdReturnsFailure(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['id' => 0]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(200, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('缺少订单编号，请返回订单列表后重试', $res['body']['message']);
    }

    public function testRefundRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['id' => 7]);
        $this->exhaustRateLimit('admin_refund_op_' . AdminActor::current(), 10);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，每分钟最多10次退款操作', $res['body']['message']);
    }

    public function testRefundMissingVoucherRollsBack(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['id' => 7]);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(200, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('订单不存在或已删除，请刷新列表后重新选择', $res['body']['message']);
        self::assertSame(['begin', 'rollback'], $db->calls, '查无订单必须回滚事务');
    }

    public function testRefundRejectsUnsupportedChannel(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_transaction_id') !== false) {
                return [
                    'id' => 7, 'voucher_code' => 'V-1', 'user_openid' => 'o1',
                    'price' => '138.00', 'status' => 'pending',
                    'wx_transaction_id' => null, 'wx_refund_id' => null,
                    'user_phone' => null, 'payment_channel' => 'bank', 'out_trade_no' => null,
                ];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['id' => 7]);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(200, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('不支持的退款支付渠道，请人工核对', $res['body']['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testRefundCompletedRequestIsIdempotentReplay(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return [
                    'id' => 11, 'refund_no' => 'R-EXISTING', 'status' => 'completed',
                    'last_error' => '', 'dispatch_token' => null,
                ];
            }
            if (strpos($sql, 'wx_transaction_id') !== false) {
                return [
                    'id' => 7, 'voucher_code' => 'V-1', 'user_openid' => 'o1',
                    'price' => '138.00', 'status' => 'pending',
                    'wx_transaction_id' => 'TX-1', 'wx_refund_id' => null,
                    'user_phone' => null, 'payment_channel' => 'wechat', 'out_trade_no' => null,
                ];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['id' => 7]);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->refund();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success'], '已完成退款必须幂等回放而不是再次发起');
        self::assertSame('退款已完成，无需重复处理', $res['body']['message']);
        self::assertSame('completed', $res['body']['outcome']);
        self::assertSame('refunded', $res['body']['next_state']);
        self::assertSame('R-EXISTING', $res['body']['refund_no']);
        self::assertSame([], $db->inserts, '幂等回放不得新建退款单');
        self::assertContains('rollback', $db->calls);
    }

    // ---------- verify ----------

    public function testVerifyRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->verify();
        });

        self::assertSame(405, $res['status']);
    }

    public function testVerifyMissingIdReturnsFailure(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['id' => '']);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->verify();
        });

        self::assertSame(200, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('缺少订单编号，请返回订单列表后重试', $res['body']['message']);
    }

    public function testVerifyRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['id' => 7]);
        $this->exhaustRateLimit('order_verify_' . AdminActor::current(), 10);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->verify();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，请稍后再试', $res['body']['message']);
    }

    public function testVerifyPendingVoucherSucceedsAndAudits(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return null; // 无 blocking 退款请求
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return ['voucher_code' => 'V-OK-1', 'status' => 'pending'];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['id' => 7]);
        $this->rateFilesCreated[] = $this->rateFile('order_verify_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->verify();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('订单已核验', $res['body']['message']);
        self::assertSame('completed', $res['body']['outcome']);
        self::assertSame('used', $res['body']['next_state']);
        self::assertSame('voucher:7', $res['body']['audit_ref']);
        self::assertSame('未发生资金变化', $res['body']['funds_effect']);

        self::assertSame('wx_voucher', $db->updates[0]['table']);
        self::assertSame('used', $db->updates[0]['data']['status']);
        self::assertArrayHasKey('use_time', $db->updates[0]['data'], '核验必须写 use_time');
        self::assertSame('id = ? AND status = ?', $db->updates[0]['where'], '必须 CAS 校验 pending 状态');
        self::assertSame(['begin', 'update:wx_voucher', 'commit'], $db->calls);
        self::assertStringContainsString('verify', $this->auditTail());
        self::assertStringContainsString('CODE:V-OK-1', $this->auditTail());
    }

    public function testVerifyNonPendingVoucherRejected(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_voucher') !== false) {
                return ['voucher_code' => 'V-USED', 'status' => 'used'];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['id' => 7]);
        $this->rateFilesCreated[] = $this->rateFile('order_verify_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->verify();
        });

        self::assertSame(200, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('订单已不在待核验状态，请刷新列表核对最新状态', $res['body']['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->updates, '非 pending 不得写卡券');
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/RefundController.php';
require_once APP_ROOT . '/admin/views/layout/_ticket-helper.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * RefundController 刻画性覆盖测试（退款审核工作台）。
 *
 * 覆盖：
 *  - index()：refunds collection + getStats 聚合渲染、status/keyword 参数化、
 *    分页钳制、非法筛选短路；
 *  - review()：secure-post 链（POST/CSRF/二级密码）、限流 429、
 *    request_id/action 校验 400、reject 缺备注 400+field、
 *    服务层拒绝 400（申请不存在）、reject 成功 200 + 审计 + 事务。
 *
 * 不可达分支说明：
 *  - index() 视图经 require_once 加载 → 同进程仅渲染一次，
 *    index 断言全部 @runInSeparateProcess；
 *  - approve 的网关派发（dispatchReviewApprove）需要真实支付渠道，
 *    按任务约束不触达；阶段 A 内所有前置拒绝路径已覆盖。
 */
final class AdminRefundControllerCoverageTest extends TestCase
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

    private function controller(RecordingFakeDatabase $db): RefundController
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
        return new RefundController();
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

    /**
     * index() 三条 SQL 路由：collection COUNT(LEFT JOIN) / 列表 / getStats 聚合(pending_amount)。
     */
    private function collectionDb(int $total, array $rows = [], array $stats = []): RecordingFakeDatabase
    {
        $stats = $stats === [] ? [
            'total' => $total, 'pending' => 0, 'approved' => 0, 'rejected' => 0,
            'completed' => 0, 'failed' => 0, 'refunding' => 0,
            'pending_amount' => '0.00', 'completed_amount' => '0.00',
        ] : $stats;

        return new RecordingFakeDatabase(
            static function (string $sql) use ($total, $stats): ?array {
                if (strpos($sql, 'pending_amount') !== false) {
                    return $stats;
                }
                if (strpos($sql, 'COUNT(*)') !== false) {
                    return ['total' => $total];
                }
                return null;
            },
            static function (string $sql) use ($rows): array {
                return strpos($sql, 'ORDER BY r.created_at DESC') !== false ? $rows : [];
            }
        );
    }

    // ---------- pageJs / index（require_once 视图 → 独立进程） ----------

    public function testPageDefinitionDeclaresRefundAsset(): void
    {
        self::assertSame('js/pages/refund.js', AdminPageDefinition::resolve('refund')['page_script']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexRendersStatsAndEmptyState(): void
    {
        $db = $this->collectionDb(0, [], [
            'total' => 9, 'pending' => 3, 'approved' => 1, 'rejected' => 1,
            'completed' => 3, 'failed' => 1, 'refunding' => 0,
            'pending_amount' => '276.00', 'completed_amount' => '414.00',
        ]);
        $controller = $this->controller($db);
        $_GET = [];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('全部（9）', $html);
        self::assertStringContainsString('待审（3）', $html);
        self::assertStringContainsString('已完成（3）', $html);
        self::assertStringContainsString('该状态下没有退款申请', $html);
        self::assertStringContainsString('查找退款', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexPendingRowRendersReviewActions(): void
    {
        $row = [
            'id' => 9, 'voucher_id' => 7, 'voucher_code' => 'V-RF-1',
            'refund_no' => null, 'refund_amount' => '138.00',
            'refund_reason' => '重复支付', 'status' => 'pending',
            'admin_note' => null, 'approved_by' => null, 'retry_count' => 0,
            'next_retry_at' => null, 'last_error' => null,
            'created_at' => '2026-09-20 10:00:00', 'approved_at' => null,
            'refund_time' => null, 'updated_at' => '2026-09-20 10:00:00',
            'plan_type' => 'basic', 'original_amount' => '138.00',
            'payment_channel' => 'wechat', 'expire_time' => null,
            'purchase_time' => '2026-09-19 09:00:00',
        ];
        $db = $this->collectionDb(1, [$row]);
        $controller = $this->controller($db);
        $_GET = ['status' => 'pending', 'keyword' => 'V-RF'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        $count = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'LEFT JOIN') !== false && strpos($q['sql'], 'COUNT(*)') !== false;
        }));
        self::assertCount(1, $count);
        self::assertSame(['pending', '%V-RF%', '%V-RF%'], $count[0]['params'], '状态 + 关键词必须参数化');
        self::assertStringContainsString('V-RF-1', $html);
        self::assertStringContainsString('连续审核', $html);
        self::assertStringContainsString('data-mode="approve"', $html);
        self::assertStringContainsString('data-mode="reject"', $html);
        self::assertStringContainsString('检查搜索结果', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexClampsPageBeyondTotal(): void
    {
        $db = $this->collectionDb(45);
        $controller = $this->controller($db);
        $_GET = ['p' => '99'];

        $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        $list = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'ORDER BY r.created_at DESC') !== false;
        }));
        // total=45/pageSize=20 → totalPages=3 → page 钳到 3 → offset 40
        self::assertSame([20, 40], array_slice($list[0]['params'], -2), '超页必须钳到 total_pages');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexInvalidAmountRangeSkipsCollectionQueries(): void
    {
        $db = $this->collectionDb(0);
        $controller = $this->controller($db);
        $_GET = ['amount_min' => '200', 'amount_max' => '10'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('请先修正筛选条件', $html);
        self::assertStringContainsString('最低金额不能高于最高金额', $html);
        $collectionQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'LEFT JOIN') !== false;
        }));
        self::assertSame([], $collectionQueries, '筛选非法时不得执行 collection 查询');
        $statsQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'pending_amount') !== false;
        }));
        self::assertCount(1, $statsQueries, '统计聚合仍须执行');
    }

    // ---------- review ----------

    public function testReviewRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(405, $res['status']);
        self::assertSame('Method Not Allowed', $res['body']['message']);
    }

    public function testReviewRejectsInvalidCsrf(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'real-token';
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = ['csrf_token' => 'forged', 'sec_password' => self::SEC_PASSWORD];

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('CSRF验证失败', $res['body']['message']);
    }

    public function testReviewRejectsWrongSecondaryPassword(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['sec_password' => 'wrong-password', 'request_id' => 9, 'action' => 'approve']);
        $ip = (string) $_SERVER['REMOTE_ADDR'];
        $actor = AdminActor::current();
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_global_' . hash('sha256', $ip));
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_fail_' . hash('sha256', $actor . '|' . $ip . '|sec_password'));

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('二级密码验证失败', $res['body']['message']);
    }

    public function testReviewRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['request_id' => 9, 'action' => 'approve']);
        $this->exhaustRateLimit('admin_refund_op_' . AdminActor::current(), 10);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，每分钟最多10次退款操作', $res['body']['message']);
    }

    public function testReviewInvalidRequestIdReturns400(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['request_id' => 0, 'action' => 'approve']);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(400, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('请求缺少退款单或操作类型，请刷新列表后重新选择', $res['body']['message']);
    }

    public function testReviewInvalidActionReturns400(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['request_id' => 9, 'action' => 'delete']);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(400, $res['status']);
        self::assertSame('请求缺少退款单或操作类型，请刷新列表后重新选择', $res['body']['message']);
    }

    public function testReviewRejectWithoutNoteReturns400WithField(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['request_id' => 9, 'action' => 'reject', 'admin_note' => '  ']);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(400, $res['status']);
        self::assertSame('admin_note', $res['body']['field'], '拒绝必须定位到 admin_note 字段');
        self::assertSame('请填写拒绝原因后再提交', $res['body']['message']);
    }

    public function testReviewApproveMissingRequestReturns400(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return null; // lockForAdminReview 查无申请
        });
        $controller = $this->controller($db);
        $this->postSecure(['request_id' => 9, 'action' => 'approve']);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(400, $res['status'], '服务层失败必须映射 HTTP 400');
        self::assertFalse($res['body']['success']);
        self::assertSame('退款申请不存在，请刷新列表后重新选择', $res['body']['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testReviewRejectSuccessCommitsAndAudits(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return [
                    'id' => 9, 'voucher_id' => 7, 'voucher_code' => 'V-RF-1',
                    'refund_amount' => '138.00', 'status' => 'pending',
                    'refund_no' => null, 'retry_count' => 0, 'last_error' => null,
                    'dispatch_token' => null, 'created_at' => '2026-09-20 10:00:00',
                ];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'id' => 7, 'voucher_code' => 'V-RF-1', 'status' => 'pending',
                    'price' => '138.00', 'payment_channel' => 'wechat',
                    'wx_transaction_id' => 'TX-1', 'out_trade_no' => 'OT-1',
                ];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['request_id' => 9, 'action' => 'reject', 'admin_note' => '不满足退款条件']);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('已拒绝退款申请', $res['body']['message']);
        self::assertSame('completed', $res['body']['outcome']);
        self::assertSame('rejected', $res['body']['next_state']);
        self::assertSame('refund-request:9', $res['body']['audit_ref']);
        self::assertSame('未发起退款，资金未变化', $res['body']['funds_effect']);
        self::assertSame('继续审核下一条', $res['body']['recommended_next_action']);

        self::assertSame('wx_refund_requests', $db->updates[0]['table']);
        self::assertSame('rejected', $db->updates[0]['data']['status']);
        self::assertSame('不满足退款条件', $db->updates[0]['data']['admin_note']);
        self::assertSame(AdminActor::current(), $db->updates[0]['data']['approved_by']);
        self::assertContains('commit', $db->calls);
        self::assertStringContainsString('refund_reject', $this->auditTail());
        self::assertStringContainsString('REQ_ID:9', $this->auditTail());
    }

    public function testReviewRejectOnProcessedRequestReturns400(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return [
                    'id' => 9, 'voucher_id' => 7, 'voucher_code' => 'V-RF-1',
                    'refund_amount' => '138.00', 'status' => 'rejected',
                    'refund_no' => null, 'retry_count' => 0, 'last_error' => null,
                    'dispatch_token' => null, 'created_at' => '2026-09-20 10:00:00',
                ];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['request_id' => 9, 'action' => 'reject', 'admin_note' => '原因']);
        $this->rateFilesCreated[] = $this->rateFile('admin_refund_op_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->review();
        });

        self::assertSame(400, $res['status']);
        self::assertSame('退款申请已处理，请刷新列表核对最新状态', $res['body']['message']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->updates, '已处理申请不得重复写');
    }
}

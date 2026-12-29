<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/AdminManagedAfterSalesController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * admin 侧 AdminManagedAfterSalesController 刻画性覆盖测试（素材售后人工队列）。
 *
 * 覆盖：
 *  - index()：status 白名单回退、页码钳制、案例列表 + 被举报线索、
 *    线索服务异常时的优雅降级；
 *  - claim()/complete()/unavailable()：secure-post 链（POST/CSRF/二级密码）、
 *    限流 429、invalid 409、unavailable 404、conflict 409、accepted 200 + 审计；
 *  - candidate()：入队替代版本成功路径（含 runInTransaction 写集）与异常 → 404；
 *  - respond()：accepted/unavailable/其它 → 200/404/409 三段映射与固定 funds_effect。
 *
 * 不可达分支说明：
 *  - respond() 中 `$result['message']` 兜底仅在服务返回缺 message 时触发，
 *    服务层所有分支均带 message，该兜底为防御性代码；
 *  - claim() 的 `update !== 1` 竞态分支需要行锁与更新结果不一致，
 *    fake DB 无法稳定复现真实竞态，属于防御性分支。
 */
final class AdminManagedAfterSalesControllerCoverageTest extends TestCase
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
        // 角色守护豁免要求 APP_ENV=testing 且 !Config::isProduction()；Config 缓存须 reload。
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

    private function controller(RecordingFakeDatabase $db): AdminManagedAfterSalesController
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
        return new AdminManagedAfterSalesController();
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

    /** postSecure + 登记本测试会触达的限流/审计文件。 */
    private function postSecureAndRegister(array $extra = []): void
    {
        $this->postSecure($extra);
        $this->rateFilesCreated[] = $this->rateFile('admin_managed_aftersales_' . AdminActor::current());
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

    /** index() 列表查询路由：COUNT + 行集 + 线索。 */
    private function listDb(int $total, array $cases = [], array $clues = []): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(
            static function (string $sql) use ($total, $clues): ?array {
                if (strpos($sql, 'wx_pet_delivery_clues') !== false) {
                    return ['total' => count($clues)];
                }
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => $total] : null;
            },
            static function (string $sql, array $params) use ($cases, $clues): array {
                if (strpos($sql, 'wx_pet_delivery_clues') !== false) {
                    return array_slice($clues, $params[1] ?? 0, $params[0] ?? 50);
                }
                if (strpos($sql, 'COUNT(*)') !== false) {
                    return [];
                }
                return $cases;
            }
        );
    }

    /** @return array<int, array{sql:string,params:array}> */
    private function listQueries(RecordingFakeDatabase $db): array
    {
        return array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_pet_delivery_aftersales') !== false;
        }));
    }

    // ---------- pageJs / index ----------

    public function testPageDefinitionDeclaresManagedAfterSalesAsset(): void
    {
        self::assertSame('js/pages/managed-aftersales.js', AdminPageDefinition::resolve('aftersales')['page_script']);
    }

    public function testIndexDefaultsToPendingStatus(): void
    {
        $db = $this->listDb(0);
        $controller = $this->controller($db);
        $_GET = [];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('当前没有对应的人工诉求', $html);
        self::assertStringContainsString('当前没有被举报线索', $html);
        $queries = $this->listQueries($db);
        self::assertCount(2, $queries, 'index 必须跑 COUNT + 列表两条查询');
        self::assertSame(['pending'], $queries[0]['params'], '默认状态必须按 pending 过滤');
        self::assertSame(['pending', 30, 0], $queries[1]['params'], '默认第 1 页 offset=0');
    }

    public function testIndexSanitizesStatusAndClampsPage(): void
    {
        $case = [
            'id' => 9, 'delivery_id' => 81, 'version_number' => 1,
            'status' => 'pending', 'request_message' => '找不到狗狗',
            'user_message' => null, 'requested_at' => '2026-09-20 10:00:00',
            'handled_at' => null, 'resolved_at' => null,
            'snapshot_json' => json_encode(['pet_name' => '豆豆']),
        ];
        $db = $this->listDb(45, [$case]);
        $controller = $this->controller($db);

        // status 非法 → 回退 pending；p=999 超过 total_pages=2 → 钳到第 2 页
        $_GET = ['status' => '../../etc', 'p' => '999'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        $queries = $this->listQueries($db);
        self::assertSame(['pending', 30, 30], $queries[1]['params'], '非法页码必须钳到 total_pages');
        self::assertStringContainsString('豆豆', $html);
        self::assertStringContainsString('条人工诉求', $html, 'total=45 必须渲染分页');
        self::assertStringContainsString('data-managed-aftersales-action="claim"', $html);
    }

    public function testIndexAllStatusDropsStatusFilter(): void
    {
        $db = $this->listDb(0);
        $controller = $this->controller($db);
        $_GET = ['status' => 'all'];

        $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        $queries = $this->listQueries($db);
        self::assertStringNotContainsString('a.status = ?', $queries[0]['sql']);
        self::assertSame([], $queries[0]['params'], 'all 状态不得带状态参数');
        self::assertSame([30, 0], $queries[1]['params']);
    }

    public function testIndexRendersReportedCluesAndAuditsReview(): void
    {
        $db = $this->listDb(0, [], [[
            'id' => 3, 'delivery_id' => 81, 'body' => '疑似违规线索内容',
            'contact_phone' => '139****0000', 'created_at' => '2026-09-21 08:00:00',
        ]]);
        $controller = $this->controller($db);
        $_GET = [];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('疑似违规线索内容', $html);
        self::assertStringContainsString('managed_clues_review', $this->auditTail(), '读取被举报线索必须写审计');
    }

    public function testReportedCluePaginationKeepsCaseFiltersAndAuditsOnlyVisibleIds(): void
    {
        $clues = [];
        for ($i = 1; $i <= 51; $i++) {
            $clues[] = ['id' => $i, 'body' => 'clue-' . $i, 'contact_phone' => 'private-contact'];
        }
        $db = $this->listDb(91, [['id' => 7, 'delivery_id' => 81, 'version_number' => 1, 'status' => 'processing']], $clues);
        $controller = $this->controller($db);
        $_GET = ['status' => 'processing', 'p' => '3', 'reported_p' => '2'];

        $html = $this->captureHtml([$controller, 'index']);

        self::assertStringContainsString('clue-51', $html);
        self::assertStringNotContainsString('clue-50', $html);
        self::assertStringContainsString('status=processing&amp;p=3&amp;reported_p=1#reported-clues', $html);
        self::assertStringContainsString('status=processing&amp;reported_p=2&amp;p=4', $html);
        self::assertStringContainsString('name="reported_p" value="2"', $html);
        self::assertStringContainsString('ACTION:managed_clues_review TARGET:ids=51' . "\n", $this->auditTail());
        self::assertStringNotContainsString('clue-51', $this->auditTail());
        self::assertStringNotContainsString('private-contact', $this->auditTail());
        self::assertSame(['processing', 30, 60], $this->listQueries($db)[1]['params']);
        $reportedQuery = end($db->queries);
        self::assertStringContainsString("WHERE status = 'reported' ORDER BY id ASC LIMIT ? OFFSET ?", $reportedQuery['sql']);
        self::assertSame([50, 50], $reportedQuery['params']);

        $_GET['reported_p'] = '-1';
        $html = $this->captureHtml([$controller, 'index']);
        self::assertStringContainsString('clue-50', $html);
        self::assertStringNotContainsString('clue-51', $html);
        self::assertStringContainsString('status=processing&amp;p=3&amp;reported_p=2#reported-clues', $html);
    }

    public function testWorkspaceShowsOnlyMaskedCluesFromRequestedPage(): void
    {
        $clues = array_fill(0, 50, ['id' => 1, 'body' => 'first']);
        $clues[] = ['id' => 51, 'body' => 'second', 'contact_phone' => '13000001234'];
        $controller = $this->controller($this->listDb(0, [], $clues));
        $_GET['reported_p'] = '2';
        $server = $_SERVER;
        try {
            $_SERVER['HTTP_ACCEPT'] = 'application/json';
            $_SERVER['HTTP_X_WXC_WORKSPACE'] = '1';
            $response = $this->captureJson([$controller, 'index']);
        } finally {
            $_SERVER = $server;
        }

        $data = $response['body']['data'];
        self::assertTrue($data['clues_available']);
        self::assertSame([51], array_column($data['reported_clues'], 'id'));
        self::assertSame('130****1234', $data['reported_clues'][0]['contact']);
        self::assertStringNotContainsString('13000001234', (string) json_encode($response));
    }

    public function testIndexDegradesGracefullyWhenCluesUnavailable(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => 0] : null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'wx_pet_delivery_clues') !== false) {
                    throw new RuntimeException('clues table gone');
                }
                return [];
            }
        );
        $controller = $this->controller($db);
        $_GET = [];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('举报线索暂时无法加载', $html);
        self::assertStringNotContainsString('当前没有被举报线索', $html);
        self::assertStringNotContainsString('clues table gone', $html);
        self::assertStringContainsString('当前没有对应的人工诉求', $html);
        self::assertStringNotContainsString('managed_clues_review', $this->auditTail());
    }

    // ---------- secure-post 链（以 claim 为代表，四个动作共用同一门） ----------

    public function testClaimRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(405, $res['status']);
        self::assertSame('Method Not Allowed', $res['body']['message']);
    }

    public function testClaimRejectsInvalidCsrf(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'real-token';
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = ['csrf_token' => 'forged', 'sec_password' => self::SEC_PASSWORD];

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('CSRF验证失败', $res['body']['message']);
    }

    public function testClaimRejectsWrongSecondaryPassword(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['sec_password' => 'wrong-password', 'case_id' => 5]);
        $ip = (string) $_SERVER['REMOTE_ADDR'];
        $actor = AdminActor::current();
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_global_' . hash('sha256', $ip));
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_fail_' . hash('sha256', $actor . '|' . $ip . '|sec_password'));

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('二级密码验证失败', $res['body']['message']);
        self::assertStringContainsString('sec_password_failed', $this->auditTail());
    }

    public function testClaimRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['case_id' => 5]);
        $this->exhaustRateLimit('admin_managed_aftersales_' . AdminActor::current(), 20);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，请稍后再试', $res['body']['message']);
    }

    // ---------- claim ----------

    public function testClaimInvalidCaseIdReturns409(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecureAndRegister(['case_id' => 0]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(409, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('invalid', $res['body']['outcome']);
        self::assertSame('请填写处理说明后再提交。', $res['body']['message']);
        self::assertSame('未发生退款或支付渠道调用', $res['body']['funds_effect']);
        self::assertSame('刷新当前队列后再试', $res['body']['recommended_next_action']);
    }

    public function testClaimMissingCaseReturns404(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return null; // lockCaseById 查无此案
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister(['case_id' => 5]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(404, $res['status']);
        self::assertSame('unavailable', $res['body']['outcome']);
        self::assertContains('rollback', $db->calls, '查无此案必须回滚事务');
    }

    public function testClaimNonPendingCaseReturns409Conflict(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5, 'delivery_id' => 81, 'version_number' => 1, 'status' => 'resolved', 'resolution_code' => 'handled'];
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister(['case_id' => 5]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(409, $res['status']);
        self::assertSame('conflict', $res['body']['outcome']);
        self::assertSame('COMPLETED', $res['body']['next_state'], '冲突响应必须携带当前真实状态');
        self::assertSame('当前状态已变化，请刷新后再试。', $res['body']['message']);
        self::assertContains('rollback', $db->calls);
    }

    public function testClaimPendingCaseAcceptedAndAudited(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5, 'delivery_id' => 81, 'version_number' => 1, 'status' => 'pending', 'resolution_code' => null];
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister(['case_id' => 5]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->claim();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('completed', $res['body']['outcome']);
        self::assertSame('IN_PROCESS', $res['body']['next_state']);
        self::assertSame('已接单，正在处理。', $res['body']['message']);
        self::assertSame('managed-aftersales:5', $res['body']['audit_ref']);
        self::assertSame('继续处理下一条人工诉求', $res['body']['recommended_next_action']);

        self::assertSame('wx_pet_delivery_aftersales', $db->updates[0]['table']);
        self::assertSame('processing', $db->updates[0]['data']['status']);
        self::assertSame(AdminActor::current(), $db->updates[0]['data']['handled_by']);
        self::assertSame(['begin', 'update:wx_pet_delivery_aftersales', 'commit'], $db->calls);
        self::assertStringContainsString('managed_aftersales_claim', $this->auditTail());
        self::assertStringContainsString('CASE:5', $this->auditTail());
    }

    // ---------- complete ----------

    public function testCompleteRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['case_id' => 5, 'user_message' => '已处理']);
        $this->exhaustRateLimit('admin_managed_aftersales_' . AdminActor::current(), 20);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->complete();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，请稍后再试', $res['body']['message']);
    }

    public function testCompleteMissingUserMessageReturns409(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecureAndRegister(['case_id' => 5, 'user_message' => '   ']);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->complete();
        });

        self::assertSame(409, $res['status']);
        self::assertSame('invalid', $res['body']['outcome']);
        self::assertSame('请填写处理说明后再提交。', $res['body']['message']);
    }

    public function testCompleteProcessingCaseAccepted(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5, 'delivery_id' => 81, 'version_number' => 1, 'status' => 'processing', 'resolution_code' => null];
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister([
            'case_id' => 5,
            'user_message' => '已重新生成并通知主人。',
            'admin_note' => '内部：线索已核对',
        ]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->complete();
        });

        self::assertSame(200, $res['status']);
        self::assertSame('completed', $res['body']['outcome']);
        self::assertSame('COMPLETED', $res['body']['next_state']);
        self::assertSame('已重新生成并通知主人。', $res['body']['message']);
        self::assertSame('managed-aftersales:5', $res['body']['audit_ref']);
        self::assertSame('handled', $db->updates[0]['data']['resolution_code']);
        self::assertSame('resolved', $db->updates[0]['data']['status']);
        self::assertStringContainsString('managed_aftersales_complete', $this->auditTail());
    }

    // ---------- unavailable ----------

    public function testUnavailableRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['case_id' => 5]);
        $this->exhaustRateLimit('admin_managed_aftersales_' . AdminActor::current(), 20);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->unavailable();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，请稍后再试', $res['body']['message']);
    }

    public function testUnavailableMissingDecisionNoteReturns409(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecureAndRegister(['case_id' => 5, 'user_message' => '对不起', 'decision_note' => '']);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->unavailable();
        });

        self::assertSame(409, $res['status']);
        self::assertSame('invalid', $res['body']['outcome']);
    }

    public function testUnavailableMissingDeliveryReturns404(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_aftersales') !== false) {
                return ['id' => 5, 'delivery_id' => 81, 'version_number' => 1, 'status' => 'processing', 'resolution_code' => null];
            }
            return null; // managedDeliveryForDecision 查不到交付
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister([
            'case_id' => 5,
            'user_message' => '暂时无法交付',
            'decision_note' => '主人要求停止',
        ]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->unavailable();
        });

        self::assertSame(404, $res['status']);
        self::assertSame('unavailable', $res['body']['outcome']);
        self::assertContains('rollback', $db->calls);
    }

    public function testUnavailableAcceptedCarriesRefundPendingState(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_aftersales') !== false) {
                return ['id' => 5, 'delivery_id' => 81, 'version_number' => 1, 'status' => 'processing', 'resolution_code' => null];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 81, 'owner_openid' => 'o1', 'current_version' => 1, 'status' => 'public'];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister([
            'case_id' => 5,
            'user_message' => '暂时无法交付，我们会尽快跟进。',
            'decision_note' => '素材源不可用',
        ]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->unavailable();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('REFUND_PENDING_APPROVAL', $res['body']['next_state'], '无法交付决定必须进入退款待审状态');
        self::assertSame('无法交付决定已记录，退款仍需单独审核。', $res['body']['message']);
        self::assertSame('无法交付决定已记录，退款仍需单独审核。', $res['body']['recommended_next_action']);
        self::assertSame('unable_to_deliver', $db->updates[0]['data']['resolution_code']);
        self::assertStringContainsString('managed_aftersales_unavailable_authorized', $this->auditTail());
        self::assertContains('commit', $db->calls);
    }

    // ---------- candidate ----------

    public function testCandidateEnqueuesSuccessorVersion(): void
    {
        $snapshot = json_encode([
            'species' => 'dog', 'pet_name' => '豆豆', 'description' => '旧描述',
            'contact_name' => '张女士', 'contact_phone' => '13800001111',
            'photos' => ['uploads/pet/1.jpg'],
        ]);
        $db = new RecordingFakeDatabase(static function (string $sql) use ($snapshot): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return ['id' => 7, 'status' => 'public', 'current_version' => 1, 'public_version' => 1, 'public_id' => 'pub1', 'contact_phone' => '13800001111'];
            }
            if (strpos($sql, 'snapshot_json FROM wx_pet_delivery_versions') !== false) {
                return ['snapshot_json' => $snapshot];
            }
            if (strpos($sql, 'MAX(version_number)') !== false) {
                return ['version_number' => 1];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister([
            'delivery_id' => 7,
            'replacement_note' => '新的寻宠说明',
            'authorization_source' => 'owner_ticket',
            'update_reason' => '主人工单要求',
        ]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->candidate();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('completed', $res['body']['outcome']);
        self::assertSame('public', $res['body']['next_state'], '公开中的素材入队后状态保持 public');
        self::assertSame('managed-candidate:2', $res['body']['audit_ref']);
        self::assertSame('等待生成完成后请主人公开，或确认即时公开授权', $res['body']['recommended_next_action']);

        $insertTables = array_column($db->inserts, 'table');
        self::assertContains('wx_pet_delivery_versions', $insertTables);
        self::assertSame(3, count(array_keys($insertTables, 'wx_pet_delivery_jobs')), '必须入队 3 种物料任务');
        self::assertContains('wx_pet_delivery_version_actions', $insertTables, '必须记录版本动作事实');
        self::assertSame(['begin', 'insert:wx_pet_delivery_versions'], array_slice($db->calls, 0, 2));
        self::assertContains('commit', $db->calls);
    }

    public function testCandidateExceptionReturns404Unavailable(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            throw new RuntimeException('delivery lock failed');
        });
        $controller = $this->controller($db);
        $this->postSecureAndRegister([
            'delivery_id' => 7,
            'replacement_note' => '新的寻宠说明',
            'authorization_source' => 'owner_ticket',
            'update_reason' => '主人工单要求',
        ]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->candidate();
        });

        self::assertSame(404, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('unavailable', $res['body']['outcome']);
        self::assertSame('暂时无法入队替代版本，请刷新后重试。', $res['body']['message']);
        self::assertSame('刷新当前队列后再试', $res['body']['recommended_next_action']);
    }
}

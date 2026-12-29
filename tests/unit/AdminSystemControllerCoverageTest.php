<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/SystemController.php';
require_once APP_ROOT . '/admin/views/layout/_ticket-helper.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * SystemController 刻画性覆盖测试（运维工作台：概览/补偿/日志/运行诊断）。
 *
 * 覆盖：
 *  - index() 四任务路由与非法 task 回退、健康信号汇总、索引/系统信息只读诊断、
 *    索引读取异常的 error 降级；
 *  - executeRefund()：authorization_proof 二次确认门（无效/缺失 → 403）、
 *    scope_token 漂移 → 409 + 审计、空候选 → 200 empty、限流 → 429；
 *  - getRefundStats()：secure-post 链 + review 统计 + 授权证明下发；
 *  - viewLogs()：limit 钳制；日志源 glob/解析在 AdminHealthInterface。
 *
 * 不可达分支说明：
 *  - parseSystemLogLine 三种 preg 分支 + RAW 兜底均经 viewLogs 覆盖；
 *  - sanitizeAdminLogText 脱敏细节由 SystemControllerSecurityTest 承担，本文件
 *    只走公共路径。
 */
final class AdminSystemControllerCoverageTest extends TestCase
{
    private const SEC_PASSWORD = 'test_sec_pass';
    private const LOG_DIR = APP_ROOT . '/logs';

    /** @var mixed */
    private $previousDbInstance;
    private $previousEnv = null;
    /** @var mixed */
    private $previousConfigPath;
    /** @var list<string> */
    private array $rateFilesCreated = [];
    /** @var list<string> */
    private array $logFilesCreated = [];
    private string $logDir;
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
        $_SESSION = [
            'admin_auth_mode' => 'password',
            'admin_username' => 'cov-admin',
            'admin_role' => 'admin',
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        // 二级密码夹具：secondary_password_hash = bcrypt('test_sec_pass')
        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . APP_ROOT . '/tests/integration/fixtures/dashboard_config_test.php');
        DashboardConfig::reload();

        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge(is_array($this->previousEnv) ? $this->previousEnv : [], [
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
        ]));
        Config::reload();

        $this->logDir = sys_get_temp_dir() . '/wxc_sysctl_logs_' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
        Logger::setLogDir($this->logDir);

        $this->auditFile = self::LOG_DIR . '/admin_audit_' . date('Y-m-d') . '.log';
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
        foreach ($this->logFilesCreated as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->logFilesCreated = [];
        Logger::reset();
        array_map('unlink', glob($this->logDir . '/*.log') ?: []);
        @rmdir($this->logDir);
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        if ($this->previousConfigPath === false) {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        }
        DashboardConfig::reload();
        Config::reload();
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        parent::tearDown();
    }

    // ---------- helpers ----------

    private function controller(RecordingFakeDatabase $db): SystemController
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
        return new SystemController(['base_path' => '/app/admin']);
    }

    private function rateFile(string $key): string
    {
        return wxc_test_rate_limit_dir() . md5($key) . '.txt';
    }

    private function rememberRateKey(string $key): void
    {
        $this->rateFilesCreated[] = $this->rateFile($key);
    }

    /**
     * 把 logs/ 下既有 admin*.log 挪到 .wxcstash，使日志视图只含探针文件。
     * RAW 行 timestamp 为空、排序沉底：环境审计文件随测试运行膨胀时，
     * 会把探针里的 RAW 行挤出 array_slice($entries, 0, $limit) 窗口。
     *
     * @return array<int,array{0:string,1:string}> [原路径, 暂存路径] 对
     */
    private function stashAmbientLogs(): array
    {
        $moved = [];
        foreach (glob(self::LOG_DIR . '/admin*.log') ?: [] as $file) {
            $stash = $file . '.wxcstash';
            if (@rename($file, $stash)) {
                $moved[] = [$file, $stash];
            }
        }
        return $moved;
    }

    /** @param array<int,array{0:string,1:string}> $moved */
    private function restoreAmbientLogs(array $moved): void
    {
        foreach ($moved as [$orig, $stash]) {
            @rename($stash, $orig);
        }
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

    /** POST + 合法 CSRF +（默认合法）二级密码。 */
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
     * 健康采集所需的最小 getRow 路由：ping / 队列 / 待审退款 / 售后 / 交付运维。
     * @param array<string,int> $counts
     */
    private function healthDb(array $counts = []): RecordingFakeDatabase
    {
        $counts = array_merge([
            'ping' => 1,
            'queue_pending' => 0,
            'queue_failed' => 0,
            'refund_pending' => 0,
            'aftersales_pending' => 0,
            'generation_failed' => 0,
            'stale_jobs' => 0,
            'escalations_pending' => 0,
            'reminders_attention' => 0,
            'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
        ], $counts);

        return new RecordingFakeDatabase(static function (string $sql) use ($counts): ?array {
            if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                return ['ping' => $counts['ping']];
            }
            if (strpos($sql, 'wx_pending_vouchers') !== false) {
                return ['pending_count' => $counts['queue_pending'], 'failed_count' => $counts['queue_failed']];
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return ['n' => $counts['refund_pending']];
            }
            if ((strpos($sql, 'wx_pet_delivery_aftersales') !== false && strpos($sql, 'AS generation_failed') === false)) {
                return ['n' => $counts['aftersales_pending']];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return [
                    'generation_failed' => $counts['generation_failed'],
                    'stale_jobs' => $counts['stale_jobs'],
                    'escalations_pending' => $counts['escalations_pending'],
                    'reminders_attention' => $counts['reminders_attention'],
                    'purges_attention' => $counts['purges_attention'], 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => $counts['payments_attention'],
                ];
            }
            return null;
        });
    }

    // ---------- pageJs / index ----------

    public function testPageDefinitionDeclaresSystemAsset(): void
    {
        self::assertSame('js/pages/system.js', AdminPageDefinition::resolve('system')['page_script']);
    }

    // index() 经 renderSystemIndex() 用 require_once 加载视图，
    // 同进程只能渲染一次 → index 断言全部走独立进程。

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexOverviewWithoutSignalsRendersEmptyState(): void
    {
        $controller = $this->controller($this->healthDb());
        $_GET = [];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('异常概览', $html);
        self::assertStringContainsString('当前没有需要处理的运行异常', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexOverviewRendersHealthSignals(): void
    {
        $controller = $this->controller($this->healthDb(['queue_pending' => 60, 'payments_attention' => 1]));
        $_GET = ['task' => 'overview'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('项运行信号需要检查', $html);
        self::assertStringContainsString('补偿队列待处理', $html);
        self::assertStringContainsString('href="?page=system&amp;task=payments_attention"', $html);
    }

    /**
     * @dataProvider reviewQueues
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testOperationalQueuesHaveDistinctReadOnlyDestinations(string $queue): void
    {
        $signals = AdminHealthInterface::fromSignals([
            'queue_pending' => 51, 'queue_failed' => 1, 'generation_failed' => 1, 'escalations_pending' => 1,
        ])->details();
        if (isset($signals[$queue])) {
            self::assertSame('?page=system&task=' . $queue, $signals[$queue]['route']);
        }
        $_GET = ['task' => $queue];
        $db = new RecordingFakeDatabase(null, [[
            'id' => 37, 'event_time' => '2026-12-01 10:00:00', 'source' => 'wechat_pay_channel_mismatch', 'phone' => '13800138000', 'last_error' => 'PRIVATE',
        ]]);
        $html = $this->captureHtml([$this->controller($db), 'index']);
        self::assertStringContainsString('记录 #37', $html);
        if ($queue === 'queue_failed') {
            self::assertStringContainsString('支付异常', $html);
            self::assertStringContainsString('source', $db->queries[0]['sql']);
        }
        self::assertStringContainsString('2026-12-01', $html);
        self::assertStringNotContainsString('13800138000', $html);
        self::assertStringNotContainsString('PRIVATE', $html);
        self::assertStringNotContainsString('execute-refund', $html);
        self::assertCount(1, $db->queries);
        self::assertSame([], $db->calls);
    }

    public static function reviewQueues(): array
    {
        return [['queue_pending'], ['queue_failed'], ['generation_failed'], ['escalations_pending'], ['legacy_contact'], ['legacy_expiry']];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexPaymentAttentionShowsOnlyMaskedReadOnlyDetails(): void
    {
        $db = new RecordingFakeDatabase(null, [[
            'id' => 93, 'order_tail' => '6789', 'status' => 'matched', 'channel' => 'wechat_pay',
            'created_at' => '2026-12-01 10:00:00', 'amount' => '138.00',
            'out_trade_no' => 'ORDER123456789', 'phone' => '13800138000', 'provider_transaction_id' => 'SECRET',
        ]]);
        $_GET = ['task' => 'payments_attention'];
        $html = $this->captureHtml([$this->controller($db), 'index']);
        foreach (['支付结果待核对', '****6789', '微信', '138.00', '渠道凭据不全', '验签', '返回异常概览'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        foreach (['ORDER123456789', '13800138000', 'SECRET', 'execute-refund', '<form'] as $text) {
            self::assertStringNotContainsString($text, $html);
        }
        self::assertCount(1, $db->queries);
        self::assertSame([], $db->calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexPaymentAttentionReadFailureIsNotAnEmptyQueue(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            throw new RuntimeException('private error');
        });
        $_GET = ['task' => 'payments_attention'];
        $html = $this->captureHtml([$this->controller($db), 'index']);
        self::assertStringContainsString('支付明细暂时无法读取', $html);
        self::assertStringNotContainsString('暂无待核对', $html);
        self::assertStringNotContainsString('private error', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexUnknownTaskFallsBackToOverview(): void
    {
        $controller = $this->controller($this->healthDb());
        $_GET = ['task' => '../../etc/passwd'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('data-operations-workspace="overview"', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexCompensationTaskRendersExecutePanel(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_GET = ['task' => 'compensation'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('资金补偿', $html);
        self::assertStringContainsString('data-action="execute-refund"', $html);
        self::assertStringContainsString('data-action="load-refund-stats"', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexLogsTaskRendersLogPanel(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_GET = ['task' => 'logs'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('data-action="load-logs"', $html);
        self::assertStringContainsString('审计日志', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexRuntimeTaskReportsHealthyIndexes(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'VERSION()') !== false) {
                    return ['version' => '8.0.36-test'];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'SHOW INDEX FROM wx_voucher') !== false) {
                    return [
                        ['Key_name' => 'idx_wx_transaction_id', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'wx_transaction_id'],
                        ['Key_name' => 'idx_out_trade_no', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'out_trade_no'],
                        ['Key_name' => '', 'Non_unique' => 1, 'Seq_in_index' => 1, 'Column_name' => 'ignored'],
                        ['Key_name' => 'idx_two_col', 'Non_unique' => 1, 'Seq_in_index' => 2, 'Column_name' => 'b'],
                        ['Key_name' => 'idx_two_col', 'Non_unique' => 1, 'Seq_in_index' => 1, 'Column_name' => 'a'],
                    ];
                }
                return [];
            }
        );
        $controller = $this->controller($db);
        $_GET = ['task' => 'runtime'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('8.0.36-test', $html);
        self::assertSame(2, substr_count($html, '正常：已创建'), '两个期望索引都应命中');
        self::assertStringContainsString('运行环境与索引', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexRuntimeTaskFlagsMissingIndex(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'VERSION()') !== false ? ['version' => '8.0.36-test'] : null;
            },
            static function (string $sql): array {
                return strpos($sql, 'SHOW INDEX FROM wx_voucher') !== false
                    ? [['Key_name' => 'idx_wx_transaction_id', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'wx_transaction_id']]
                    : [];
            }
        );
        $controller = $this->controller($db);
        $_GET = ['task' => 'runtime'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('警告：未创建', $html, '缺失索引必须提示走 migration');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIndexRuntimeTaskDegradesWhenIndexReadFails(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'VERSION()') !== false ? ['version' => '8.0.36-test'] : null;
            },
            static function (): array {
                throw new RuntimeException('SHOW INDEX failed');
            }
        );
        $controller = $this->controller($db);
        $_GET = ['task' => 'runtime'];

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('索引检查失败', $html);
        self::assertStringContainsString('检查失败：状态未确认', $html);
    }

    // ---------- executeRefund ----------

    public function testExecuteRefundRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->executeRefund();
        });

        self::assertSame(405, $res['status']);
        self::assertSame('Method Not Allowed', $res['body']['message']);
    }

    public function testExecuteRefundRejectsInvalidCsrf(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'real-token';
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = ['csrf_token' => 'forged'];

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->executeRefund();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('CSRF验证失败', $res['body']['message']);
    }

    public function testExecuteRefundRejectsMissingAuthorizationProof(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['authorization_proof' => 'not-a-proof']);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->executeRefund();
        });

        self::assertSame(403, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('authorization_required', $res['body']['outcome']);
        self::assertSame('confirmation_required', $res['body']['next_state']);
        self::assertSame('未调用退款渠道，资金未变化', $res['body']['funds_effect']);
    }

    public function testExecuteRefundRejectsDriftedScopeToken(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase(null, static function (): array {
            return []; // 候选为空
        }));
        $proof = AdminOpService::issueAuthorizationProof('compensation_execute');
        $this->postSecure([
            'authorization_proof' => $proof['proof'],
            'scope_token' => 'garbage-token',
        ]);
        $this->rememberRateKey('execute_refund_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->executeRefund();
        });

        self::assertSame(409, $res['status']);
        self::assertSame('scope_drift', $res['body']['outcome']);
        self::assertSame('资金补偿范围已变化，未执行任何资金操作', $res['body']['message']);
        self::assertStringContainsString('compensation_scope_rejected', $this->auditTail());
        self::assertStringContainsString('REASON:scope_invalid', $this->auditTail());
    }

    public function testExecuteRefundEmptyScopeSucceedsWithoutFundMovement(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase(null, static function (): array {
            return [];
        }));
        $proof = AdminOpService::issueAuthorizationProof('compensation_execute');
        $scopeToken = AdminCompensation::confirmableSnapshot([])['scope_token'];
        $this->postSecure([
            'authorization_proof' => $proof['proof'],
            'scope_token' => $scopeToken,
        ]);
        $this->rememberRateKey('execute_refund_' . AdminActor::current());

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->executeRefund();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('没有需要退款的卡券', $res['body']['message']);
        self::assertSame('empty', $res['body']['next_state']);
        self::assertSame('未发生资金变化', $res['body']['funds_effect']);
    }

    public function testExecuteRefundRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $proof = AdminOpService::issueAuthorizationProof('compensation_execute');
        $this->postSecure([
            'authorization_proof' => $proof['proof'],
            'scope_token' => 'irrelevant',
        ]);
        $this->exhaustRateLimit('execute_refund_' . AdminActor::current(), 5);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->executeRefund();
        });

        self::assertSame(429, $res['status']);
        self::assertSame('操作过于频繁，请稍后再试', $res['body']['message']);
    }

    // ---------- getRefundStats ----------

    public function testGetRefundStatsRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->getRefundStats();
        });

        self::assertSame(405, $res['status']);
    }

    public function testGetRefundStatsRejectsWrongSecondaryPassword(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['sec_password' => 'wrong-password']);
        // 二级密码失败路径写两个限流键 + 审计；登记清理
        $ip = (string) $_SERVER['REMOTE_ADDR'];
        $actor = AdminActor::current();
        $this->rememberRateKey('admin_sec_password_global_' . hash('sha256', $ip));
        $this->rememberRateKey('admin_sec_password_fail_' . hash('sha256', $actor . '|' . $ip . '|sec_password'));

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->getRefundStats();
        });

        self::assertSame(403, $res['status']);
        self::assertSame('二级密码验证失败', $res['body']['message']);
        self::assertStringContainsString('sec_password_failed', $this->auditTail());
    }

    public function testGetRefundStatsReturnsAggregateAndProof(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'SUM(CASE WHEN status') !== false) {
                    return [
                        'pending_count' => '3', 'pending_amount' => '414.00',
                        'expired_count' => '2', 'expired_amount' => '276.00',
                        'today_count' => '1', 'today_amount' => '138.00',
                    ];
                }
                return null;
            },
            static function (): array {
                return []; // 无补偿候选
            }
        );
        $controller = $this->controller($db);
        $this->postSecure();

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->getRefundStats();
        });

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame(3, $res['body']['stats']['pending_refund']['count']);
        self::assertEquals(414.0, $res['body']['stats']['pending_refund']['amount']);
        self::assertSame(2, $res['body']['stats']['expired_retry']['count']);
        self::assertEquals(276.0, $res['body']['stats']['expired_retry']['amount']);
        self::assertSame(1, $res['body']['stats']['today_refunded']['count']);
        self::assertEquals(138.0, $res['body']['stats']['today_refunded']['amount']);
        self::assertSame('expired', $res['body']['execution_scope']['status']);
        self::assertSame(10, $res['body']['execution_scope']['batch_limit']);
        self::assertSame(0, $res['body']['execution_scope']['selected_count']);
        self::assertNotEmpty($res['body']['execution_scope']['authorization_proof'], '必须下发会话绑定的执行授权证明');
        self::assertArrayHasKey('authorization_expires_at', $res['body']['execution_scope']);
    }

    // ---------- viewLogs ----------

    public function testViewLogsRejectsNonPost(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->viewLogs();
        });

        self::assertSame(405, $res['status']);
    }

    public function testViewLogsParsesAuditBracketAndRawLines(): void
    {
        // 先挪走环境日志再建探针，避免真实审计文件膨胀把 RAW 兜底行挤出 limit 窗口
        $movedAside = $this->stashAmbientLogs();
        try {
            $probe = self::LOG_DIR . '/admin_audit_2099-12-30.log';
            file_put_contents($probe, implode("\n", [
                '[2099-12-30 10:00:00] IP:abc123 USER:u1 ACTION:verify TARGET:ID:5 CODE:X',
                '[2099-12-30 10:01:00][warning][admin] [SystemController] DONE | executeRefund | User: op1 | did-thing req_id=deadbeef',
                '[2099-12-30 10:02:00][info][admin] plain message here req_id=cafe01',
                'this is a raw line without markers',
            ]) . "\n");
            $this->logFilesCreated[] = $probe;

            $controller = $this->controller(new RecordingFakeDatabase());
            $this->postSecure(['limit' => 50]);

            $res = $this->captureJson(static function () use ($controller): void {
                $controller->viewLogs();
            });
        } finally {
            $this->restoreAmbientLogs($movedAside);
        }

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        $logs = $res['body']['logs'];
        self::assertIsArray($logs);
        self::assertNotEmpty($logs);

        $byOperation = [];
        foreach ($logs as $entry) {
            $byOperation[$entry['operation']][] = $entry;
        }
        self::assertArrayHasKey('verify', $byOperation);
        $auditEntry = $byOperation['verify'][0];
        self::assertSame('AUDIT', $auditEntry['status']);
        self::assertSame('2099-12-30 10:00:00', $auditEntry['timestamp']);
        self::assertSame('u1', $auditEntry['user']);

        self::assertArrayHasKey('executeRefund', $byOperation, 'SystemController 内嵌格式必须解出操作名');
        self::assertSame('DONE', $byOperation['executeRefund'][0]['status']);
        self::assertSame('op1', $byOperation['executeRefund'][0]['user']);

        self::assertArrayHasKey('admin', $byOperation, '通用 bracket 日志必须落到第三段通道名');
        self::assertSame('info', $byOperation['admin'][0]['status']);

        $raw = array_values(array_filter($logs, static function (array $e): bool {
            return $e['status'] === 'RAW';
        }));
        self::assertNotEmpty($raw, '无法解析的行必须以 RAW 兜底');
    }

    public function testViewLogsClampsLimitToMinimumOne(): void
    {
        $probe = self::LOG_DIR . '/admin_audit_2099-12-31.log';
        file_put_contents($probe, "[2099-12-31 10:00:00] IP:a USER:b ACTION:verify TARGET:ID:1\n"
            . "[2099-12-31 10:01:00] IP:a USER:b ACTION:verify TARGET:ID:2\n");
        $this->logFilesCreated[] = $probe;

        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['limit' => -5]);

        $res = $this->captureJson(static function () use ($controller): void {
            $controller->viewLogs();
        });

        self::assertSame(200, $res['status']);
        self::assertCount(1, $res['body']['logs'], 'limit<1 必须钳到 1');
        self::assertSame('2099-12-31 10:01:00', $res['body']['logs'][0]['timestamp'], '必须按时间倒序取最新一条');
    }
}

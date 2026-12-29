<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/HomeController.php';
require_once APP_ROOT . '/admin/views/layout/_ticket-helper.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * DashboardHomeController 刻画性覆盖测试（admin 首页 60s 缓存 + 健康任务面板）。
 *
 * 覆盖：
 *  - index() 缓存命中（<60s 且 JSON 有效）→ 跳过 collectStats、零 DB 查询；
 *  - 缓存失效三种形态：缺文件 / mtime 过期 / 内容非法 JSON；
 *  - collectStats()：今日 GMV 全量口径（不按 status 过滤）、健康信号/任务组装、
 *    generated_at 从 queue_pending.updated_at 取值；
 *  - 缓存写失败 → admin warning 日志（不中断响应）；
 *  - 视图：tasks 非空/空两种渲染、'未采集' 状态提示。
 *
 * 缓存文件路径是生产固定值 tmp/dashboard_stats.cache（gitignored），
 * setUp/tearDown 记录原状并恢复，不留残迹。
 */
final class AdminHomeControllerCoverageTest extends TestCase
{
    private const CACHE_FILE = APP_ROOT . '/tmp/dashboard_stats.cache';

    /** @var mixed */
    private $previousDbInstance;
    /** @var array{existed:bool,content:string,mtime:int} */
    private array $cacheBefore;
    private string $logDir;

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
        // 角色守护豁免要求 APP_ENV=testing 且 !Config::isProduction()。
        EnvConfig::override('ENV', 'test');
        Config::reload();
        DashboardConfig::reload();

        $this->cacheBefore = [
            'existed' => is_file(self::CACHE_FILE),
            'content' => is_file(self::CACHE_FILE) ? (string) file_get_contents(self::CACHE_FILE) : '',
            'mtime' => is_file(self::CACHE_FILE) ? (int) filemtime(self::CACHE_FILE) : 0,
        ];
        if (is_file(self::CACHE_FILE)) {
            @unlink(self::CACHE_FILE);
        }

        $this->logDir = sys_get_temp_dir() . '/wxc_home_logs_' . getmypid();
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
        Logger::setLogDir($this->logDir);
    }

    protected function tearDown(): void
    {
        if (is_dir(self::CACHE_FILE)) {
            @rmdir(self::CACHE_FILE);
        } elseif (is_file(self::CACHE_FILE)) {
            @unlink(self::CACHE_FILE);
        }
        if ($this->cacheBefore['existed']) {
            file_put_contents(self::CACHE_FILE, $this->cacheBefore['content']);
            @touch(self::CACHE_FILE, $this->cacheBefore['mtime']);
        }
        Logger::reset();
        array_map('unlink', glob($this->logDir . '/*.log') ?: []);
        @rmdir($this->logDir);
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        EnvConfig::resetForTesting();
        Config::reload();
        DashboardConfig::reload();
        parent::tearDown();
    }

    // ---------- helpers ----------

    private function controller(RecordingFakeDatabase $db): DashboardHomeController
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
        return new DashboardHomeController();
    }

    private function captureHtml(callable $call): string
    {
        ob_start();
        $call();
        return (string) ob_get_clean();
    }

    /**
     * GMV + 健康采集所需的 getRow 路由。
     * @param array<string,int> $counts
     */
    private function statsDb($gmv, array $counts = []): RecordingFakeDatabase
    {
        $counts = array_merge([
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

        return new RecordingFakeDatabase(static function (string $sql) use ($gmv, $counts): ?array {
            if (strpos($sql, 'paid_purchases') !== false) {
                return $gmv === null ? null : ['gmv' => $gmv];
            }
            if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                return ['ping' => 1];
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
                    'purges_attention' => $counts['purges_attention'], 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0,
                ];
            }
            return null;
        });
    }

    private function seedCache(array $stats, int $ageSeconds = 0): void
    {
        file_put_contents(self::CACHE_FILE, json_encode($stats, JSON_UNESCAPED_UNICODE));
        if ($ageSeconds > 0) {
            touch(self::CACHE_FILE, time() - $ageSeconds);
        }
    }

    // ---------- tests ----------

    public function testIndexCacheMissCollectsStatsAndWritesCache(): void
    {
        $db = $this->statsDb('1234.50');
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('1,234.50', $html, 'GMV 必须 number_format 两位小数');
        self::assertStringContainsString('今日没有待处理事项。', $html, '全部健康信号正常时无待办');
        self::assertStringContainsString('健康信号更新时间', $html);
        self::assertFileExists(self::CACHE_FILE);
        $cached = json_decode((string) file_get_contents(self::CACHE_FILE), true);
        self::assertSame(1234.5, $cached['gmv_today_raw']);
        self::assertSame('1,234.50', $cached['gmv_today']);
        self::assertArrayHasKey('health_signals', $cached);
        self::assertArrayHasKey('generated_at', $cached);

        $gmvQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'paid_purchases') !== false;
        }));
        self::assertCount(1, $gmvQueries);
        self::assertStringNotContainsString("v.status", $gmvQueries[0]['sql'], '历史凭证购买额不按使用状态过滤');
        self::assertSame([date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00')], $gmvQueries[0]['params'], '两条产线均按付款确认日期计入');
    }

    public function testIndexCacheHitSkipsCollectAndUsesPayload(): void
    {
        $this->seedCache([
            'gmv_today' => '9,999.99',
            'gmv_today_raw' => 9999.99,
            'health_signals' => [],
            'tasks' => [[
                'name' => '缓存任务', 'priority' => 'low', 'impact' => '缓存影响',
                'value' => '3 条', 'route' => '?page=system', 'primary_action' => '查看',
            ]],
            'generated_at' => '2099-01-01 00:00:00',
        ]);
        $db = new RecordingFakeDatabase();
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('9,999.99', $html);
        self::assertStringContainsString('缓存任务', $html);
        self::assertStringContainsString('2099-01-01 00:00:00', $html);
        self::assertSame([], $db->queries, '缓存命中不得触发任何 DB 查询');
    }

    public function testIndexStaleCacheRecollectsAndOverwrites(): void
    {
        $this->seedCache([
            'gmv_today' => '0.01', 'gmv_today_raw' => 0.01,
            'health_signals' => [], 'tasks' => [], 'generated_at' => 'x',
        ], 120);
        $db = $this->statsDb('500.00');
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('500.00', $html, '过期缓存必须重新采集');
        $cached = json_decode((string) file_get_contents(self::CACHE_FILE), true);
        self::assertEquals(500.0, $cached['gmv_today_raw'], '新统计必须覆盖旧缓存');
    }

    public function testIndexInvalidJsonCacheFallsBackToCollect(): void
    {
        file_put_contents(self::CACHE_FILE, '{broken json');
        $db = $this->statsDb('66.00');
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('66.00', $html, '非法 JSON 缓存必须回退重新采集');
        $cached = json_decode((string) file_get_contents(self::CACHE_FILE), true);
        self::assertEquals(66.0, $cached['gmv_today_raw']);
    }

    public function testIndexCacheWriteFailureLogsAdminWarning(): void
    {
        // 把缓存路径变成 mtime 过期的目录：file_exists/filemtime 命中但跳过读取，
        // collectStats 后 file_put_contents('目录') 必然失败 → warning 分支。
        mkdir(self::CACHE_FILE, 0755);
        touch(self::CACHE_FILE, time() - 120);
        $db = $this->statsDb('88.00');
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('88.00', $html, '缓存写失败不得中断响应');
        $adminLog = $this->logDir . '/admin.log';
        self::assertFileExists($adminLog);
        self::assertStringContainsString(
            'failed to persist stats cache',
            (string) file_get_contents($adminLog),
            '写缓存失败必须记录 admin warning'
        );
    }

    public function testIndexRendersHealthTasksWhenSignalsExceed(): void
    {
        $db = $this->statsDb('10.00', ['queue_pending' => 60]);
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('当前有 ', $html);
        self::assertStringContainsString('补偿队列待处理', $html);
        self::assertStringContainsString('aria-label="优先处理"', $html, 'danger 信号必须映射 high 优先级');
        self::assertStringContainsString('data-primary-task', $html, '首个任务必须带主标记');
    }

    public function testIndexUncollectedSignalRendersNotice(): void
    {
        // queue 查询返回 null → collector 抛错 → fact unavailable → '未采集' 信号与任务，
        // 同时 logUnavailableFacts 写 admin warning。
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'paid_purchases') !== false) {
                return ['gmv' => '0.00'];
            }
            if (strpos($sql, 'SELECT 1 AS ping') !== false) {
                return ['ping' => 1];
            }
            if (strpos($sql, 'wx_pending_vouchers') !== false) {
                return null; // 采集失败 → RuntimeHealthFact unavailable
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return ['n' => 0];
            }
            if ((strpos($sql, 'wx_pet_delivery_aftersales') !== false && strpos($sql, 'AS generation_failed') === false)) {
                return ['n' => 0];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['generation_failed' => 0, 'stale_jobs' => 0, 'escalations_pending' => 0, 'reminders_attention' => 0, 'purges_attention' => 0, 'managed_refund_pending' => 0, 'managed_refunds_attention' => 0, 'payments_attention' => 0];
            }
            return null;
        });
        $controller = $this->controller($db);

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('健康信号未采集，不能判定正常', $html, '采集失败的信号必须升级为待办');
        self::assertStringContainsString('未采集', $html);
        $adminLog = (string) @file_get_contents($this->logDir . '/admin.log');
        self::assertStringContainsString('health fact unavailable', $adminLog, '采集失败必须写 admin warning');
    }

    public function testIndexCacheHitWithUncollectedGeneratedAt(): void
    {
        // '未采集' 分支只可能来自缓存回放：collectStats 总能拿到 capturedAt 时间戳。
        $this->seedCache([
            'gmv_today' => '0.00',
            'gmv_today_raw' => 0.0,
            'health_signals' => [],
            'tasks' => [],
            'generated_at' => '未采集',
        ]);
        $controller = $this->controller(new RecordingFakeDatabase());

        $html = $this->captureHtml(static function () use ($controller): void {
            $controller->index();
        });

        self::assertStringContainsString('部分状态未采集，请检查运行环境。', $html);
    }
}

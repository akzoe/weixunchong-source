<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 运维工具契约 —— #442 收口批共享契约测试文件。
 *
 * 本文件按「分区」组织，每份子票认领一段断言，docblock/分区注释保持共存：
 *   - #443 监控分区：生产健康监控收口的不变量——① tasks/crontab.example 必须含
 *     唯一规范 health-poll 声明行（示例 BASE、禁止生产 opt-in、--once、日志
 *     追加同行）；② tools/health-poll.sh 必须在新建采样 CSV 时写 `# base=`
 *     溯源行、每次运行向 health-heartbeat.log 留心跳、保留 `--check-heartbeat`
 *     检查分支且要求末行 exit=0（守卫拒退也写心跳，只看时间戳会误报健康）——
 *     结构断言之外另有两条子进程行为断言：守卫拒退路径在无 tmp/ 的沙箱里
 *     也必须落出心跳（tmp/ 非 git 事实，新 checkout 可能缺席），以及
 *     --check-heartbeat 对缺失/陈旧/非零末行必须非零退出且自身不写心跳；
 *     ③ 生产拒绝守卫保留（未 opt-in 时生产 BASE 仍被拒）。
 *   - #444 种子分区：tools/seed-admin-queues.php 的不变量——本地 host +
 *     DB_NAME 以 _test 结尾 + ENV=testing 三要素守卫（缺一即拒，例外放行
 *     仅 WXC_SEED_ALLOW_REMOTE=1 字面真值）、SEED- 显式标记、--purge 整批
 *     清除路径、approved 种子行写满 retry_count=5 防 cron 拉进退款通道。
 *
 * 断言风格沿仓库「契约测试读声明文件」先例（DevRouterRedirectContractTest /
 * SitemapContractTest 等）：结构断言钉不变量；守卫另加一条子进程行为断言
 * （exit 码 + 拒绝文案），不依赖真实 DB——守卫必须先于任何连接尝试触发。
 */
final class OpsToolingContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';
    private const SEED_SCRIPT = 'tools/seed-admin-queues.php';
    private const HEALTH_POLL_SCRIPT = 'tools/health-poll.sh';

    /** @var array<int,string> 行为断言创建的沙箱目录，tearDown 统一清理 */
    private array $sandboxes = [];

    public function testOnceSamplingFailureReturnsNonzeroAndCannotLeaveHealthyHeartbeat(): void
    {
        $sandbox = $this->makeHealthPollSandbox();
        mkdir($sandbox . '/bin', 0700);
        file_put_contents($sandbox . '/bin/curl', <<<'SH'
#!/bin/sh
case "$*" in
    *admin/health.php*) printf '{"status":"%s"}' "$HEALTH_FAKE_STATUS" ;;
    *this-is-404-test*) printf '404|0.01' ;;
    *) printf '200|0.01' ;;
esac
SH
        );
        chmod($sandbox . '/bin/curl', 0700);
        $env = ['PATH' => $sandbox . '/bin:' . getenv('PATH'), 'BASE' => 'http://127.0.0.1:8765',
            'HEALTH_FAKE_STATUS' => 'degraded', 'HEALTH_POLL_NOTIFY' => '0'];
        $failed = $this->runHealthPoll($sandbox, ['--once'], $env);
        self::assertSame(1, $failed['exit'], $failed['output']);
        self::assertStringContainsString('exit=1', (string) file_get_contents($sandbox . '/tmp/health-heartbeat.log'));
        self::assertSame(1, $this->runHealthPoll($sandbox, ['--check-heartbeat'], [])['exit']);
        $env['HEALTH_FAKE_STATUS'] = 'ok';
        $success = $this->runHealthPoll($sandbox, ['--once'], $env);
        self::assertSame(0, $success['exit'], $success['output']);
        self::assertSame(0, $this->runHealthPoll($sandbox, ['--check-heartbeat'], [])['exit']);
    }

    protected function tearDown(): void
    {
        foreach ($this->sandboxes as $dir) {
            $this->removeTree($dir);
        }
        $this->sandboxes = [];
        parent::tearDown();
    }

    // ======================================================================
    // 分区：生产健康监控收口（GitHub #443）
    // ======================================================================

    // ------------------------------------------------------------------
    // 监控分区 ①：crontab.example 规范 health-poll 声明行（三要素 + 日志追加同一行）
    // ------------------------------------------------------------------

    public function testCrontabDeclaresCanonicalHealthPollEntry(): void
    {
        $canonical = [];
        foreach ($this->nonCommentLines(self::REPO_ROOT . '/tasks/crontab.example') as $lineno => $line) {
            if (strpos($line, 'tools/health-poll.sh') === false) {
                continue;
            }
            self::assertStringNotContainsString('ALLOW_PROD_HEALTH_POLL', $line);
            self::assertStringNotContainsString('weixunchong.com', $line);
            $canonical[$lineno] = $line;
            foreach ([
                'BASE=https://example.invalid ',
                '--once',
                '>> tmp/health-cron.log 2>&1',
            ] as $needle) {
                self::assertStringContainsString(
                    $needle,
                    $line,
                    "crontab.example 第 {$lineno} 行 health-poll 声明缺 {$needle}——规范行必须同一行具备全部要素"
                );
            }
        }

        self::assertCount(
            1,
            $canonical,
            'crontab.example 必须恰好一行 health-poll 规范声明（多处声明会导致重建 cron 时口径漂移）'
        );
    }

    // ------------------------------------------------------------------
    // 监控分区 ②：health-poll.sh 采样溯源 + 心跳 + 陈旧度检查路径
    // ------------------------------------------------------------------

    public function testHealthPollWritesBaseProvenanceHeader(): void
    {
        self::assertSame(
            1,
            preg_match('/echo[^\n]*# base=\$BASE[^\n]*>>[^\n]*\$LOGFILE/', $this->healthPollScript()),
            'health-poll.sh 新建采样 CSV 时必须向 $LOGFILE 追加 `# base=$BASE` 溯源行'
                . '（DRIFT 归因不再靠猜延迟签名）'
        );
    }

    public function testHealthPollLeavesHeartbeatTrace(): void
    {
        $script = $this->healthPollScript();

        self::assertStringContainsString(
            'health-heartbeat.log',
            $script,
            'health-poll.sh 必须声明 tmp/health-heartbeat.log 心跳文件'
        );
        // 心跳必须在失败退出路径同样留痕：EXIT trap 是唯一不漏的挂点。
        self::assertSame(
            1,
            preg_match('/trap[^\n]*EXIT/', $script),
            '心跳写入必须挂在 EXIT trap 上，否则 cron 沙箱拒绝等失败路径不留痕'
        );
        self::assertSame(
            1,
            preg_match('/echo[^\n]*exit=\$[^\n]*base=\$BASE[^\n]*>>[^\n]*HEARTBEAT_LOG/', $script),
            '心跳行必须是 `<ISO时间> exit=<code> base=<BASE>` 追加写'
        );
        // cron 沙箱下写文件本身可能被拒——写入失败不得让脚本崩溃（|| true 兜底）。
        self::assertSame(
            1,
            preg_match('/>>[^\n]*HEARTBEAT_LOG[^\n]*\|\|\s*true/', $script),
            '心跳写入必须 `|| true` 兜底：沙箱拒绝写文件时不得阻断采样脚本'
        );
    }

    public function testHealthPollHasCheckHeartbeatBranch(): void
    {
        $script = $this->healthPollScript();

        self::assertStringContainsString(
            '--check-heartbeat',
            $script,
            'health-poll.sh 必须保留 --check-heartbeat 心跳陈旧度检查分支'
        );
        self::assertStringContainsString(
            'HEARTBEAT_MAX_AGE',
            $script,
            '--check-heartbeat 陈旧度阈值必须可 env 覆盖（默认 1800s = 2×15min）'
        );
        // 末行 exit=0 才算健康：守卫拒退（exit=2）等非零退出也写心跳，
        // 只看时间戳会把「最近一次运行被拒」误报为采样正常。
        self::assertStringContainsString(
            'exit=0',
            $script,
            '--check-heartbeat 必须校验末行 exit=0——非零退出路径的心跳不得判健康'
        );
        // --check-heartbeat 分支必须先于 EXIT trap 安装：检查路径刻意不留心跳，
        // 顺序颠倒会让监督者每次检查都把陈旧心跳刷成新鲜。
        self::assertLessThan(
            (int) strpos($script, "trap 'write_heartbeat"),
            (int) strpos($script, '--check-heartbeat'),
            '--check-heartbeat 分支必须先于 EXIT trap 武装——检查路径不得写心跳'
        );
    }

    /**
     * 行为断言：守卫拒退路径也必须留下心跳——「未设 opt-in 的误运行」恰是
     * 心跳最该留痕的失效模式。沙箱 cwd 刻意不带 tmp/（tmp/ 非 git 事实，
     * 新 checkout 可能缺席），钉住「tmp/ 就绪必须先于 EXIT trap 武装」。
     */
    public function testGuardRefusalStillLeavesHeartbeat(): void
    {
        $sandbox = $this->makeHealthPollSandbox();

        $result = $this->runHealthPoll($sandbox, ['--once'], [
            'BASE' => 'https://www.weixunchong.com',
            // 刻意不设 ALLOW_PROD_HEALTH_POLL——守卫必须拒退。
        ]);

        self::assertSame(2, $result['exit'], '生产 BASE 未 opt-in 必须以 exit 2 拒退');
        $heartbeat = $sandbox . '/tmp/health-heartbeat.log';
        self::assertFileExists(
            $heartbeat,
            '守卫拒退路径也必须落出心跳文件——无 tmp/ 时静默落空会把拒退误报为「从未运行」'
        );
        $line = trim((string) file_get_contents($heartbeat));
        self::assertMatchesRegularExpression('/exit=2/', $line, '心跳必须记录拒退退出码 exit=2');
        self::assertMatchesRegularExpression(
            '#base=https://www\.weixunchong\.com#',
            $line,
            '心跳行必须带 base= 溯源'
        );
    }

    /**
     * 行为断言：--check-heartbeat 陈旧度报告——文件缺失、心跳陈旧、末行
     * 非 exit=0 都必须非零退出；新鲜 exit=0 通过；检查路径自身不写心跳。
     */
    public function testCheckHeartbeatReportsStaleness(): void
    {
        $sandbox = $this->makeHealthPollSandbox();
        $heartbeat = $sandbox . '/tmp/health-heartbeat.log';

        // 无心跳文件 → 非零（缺失本身就是失效信号）。
        $missing = $this->runHealthPoll($sandbox, ['--check-heartbeat'], []);
        self::assertNotSame(0, $missing['exit'], '心跳文件缺失必须非零退出');
        self::assertFileDoesNotExist(
            $heartbeat,
            '--check-heartbeat 自身不得写心跳或创建文件——否则把「采样器死亡」刷成「刚心跳过」'
        );

        mkdir($sandbox . '/tmp', 0700, true);

        // 陈旧心跳（2h 前 exit=0，默认阈值 1800s）→ 非零。
        $staleTs = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
        file_put_contents($heartbeat, "{$staleTs} exit=0 base=http://127.0.0.1:8765\n");
        $stale = $this->runHealthPoll($sandbox, ['--check-heartbeat'], []);
        self::assertNotSame(0, $stale['exit'], '超过 HEARTBEAT_MAX_AGE_S 的陈旧心跳必须非零退出');

        // 新鲜但末行 exit≠0（守卫拒退痕）→ 非零：只看时间戳会误报健康。
        $freshTs = gmdate('Y-m-d\TH:i:s\Z');
        file_put_contents($heartbeat, "{$freshTs} exit=2 base=https://www.weixunchong.com\n");
        $refused = $this->runHealthPoll($sandbox, ['--check-heartbeat'], []);
        self::assertNotSame(0, $refused['exit'], '末行非 exit=0 的新鲜心跳必须非零退出');

        // 新鲜 exit=0 → 通过。
        file_put_contents($heartbeat, "{$freshTs} exit=0 base=http://127.0.0.1:8765\n");
        $fresh = $this->runHealthPoll($sandbox, ['--check-heartbeat'], []);
        self::assertSame(0, $fresh['exit'], '新鲜 exit=0 心跳必须通过检查');
    }

    // ------------------------------------------------------------------
    // 监控分区 ③：生产拒绝守卫保留（未 opt-in 时拒打生产）
    // ------------------------------------------------------------------

    public function testHealthPollKeepsProductionRefusalGuard(): void
    {
        $script = $this->healthPollScript();

        self::assertStringContainsString(
            'ALLOW_PROD_HEALTH_POLL',
            $script,
            'health-poll.sh 生产拒绝守卫不得移除'
        );
        self::assertStringContainsString(
            'Refusing to poll production',
            $script,
            'health-poll.sh 生产拒绝提示文案必须保留（防误击特性的可观测面）'
        );
        self::assertSame(
            1,
            preg_match('/ALLOW_PROD_HEALTH_POLL[\s\S]*?exit 2/', $script),
            '生产拒绝守卫必须以非零退出拒止（exit 2）'
        );
    }

    // ======================================================================
    // 分区：Admin 队列本地种子（GitHub #444）
    //   对象：tools/seed-admin-queues.php —— wx_voucher / wx_refund_requests
    //   两队列的 SEED- 标记种子，可幂等重放、可 --purge 整批清除。
    // ======================================================================

    /**
     * 不变量①（行为）：三要素缺一即拒——非本地 DB_HOST 必须拒绝执行且退出码非零。
     * 子进程注入远端 host + 隔离 HOME/APP_CONFIG_PATH，守卫在连接前触发，
     * 因此断言不依赖任何可用数据库。
     */
    public function testSeedScriptRefusesNonLocalDbHost(): void
    {
        $result = $this->runSeedScript([], [
            'DB_HOST' => '203.0.113.10',
        ]);

        self::assertNotSame(0, $result['exit'], '非本地 DB_HOST 必须以非零退出码拒绝');
        self::assertMatchesRegularExpression(
            '/WXC_SEED_ALLOW_REMOTE/',
            $result['output'],
            '拒绝文案必须给出显式放行 env 名，避免运维猜开关'
        );
    }

    /**
     * 不变量①（行为）：本地 host 但 DB_NAME 非 *_test 必须拒绝——
     * 对齐 tests/tools/seed-*.php 先例，种子只允许写测试库。
     */
    public function testSeedScriptRefusesNonTestDbName(): void
    {
        $result = $this->runSeedScript([], [
            'DB_HOST' => '127.0.0.1',
            'DB_NAME' => 'weixunchong_com',
            'ENV'     => 'testing',
        ]);

        self::assertNotSame(0, $result['exit'], 'DB_NAME 非 *_test 时即使本地 host 也必须拒绝');
        self::assertMatchesRegularExpression(
            '/DB_NAME/',
            $result['output'],
            '拒绝文案必须点出 DB_NAME 要素，便于运维直接定位'
        );
    }

    /**
     * 不变量①（行为）：本地 host + *_test 库但 ENV 非 testing 必须拒绝。
     */
    public function testSeedScriptRefusesNonTestingEnv(): void
    {
        $result = $this->runSeedScript([], [
            'DB_HOST' => '127.0.0.1',
            'DB_NAME' => 'weixunchong_test',
            'ENV'     => 'production',
        ]);

        self::assertNotSame(0, $result['exit'], 'ENV 非 testing 时必须拒绝');
        self::assertMatchesRegularExpression(
            "/ENV='production'/",
            $result['output'],
            '拒绝文案必须点出 ENV 要素实际值，便于运维直接定位'
        );
    }

    /**
     * 不变量①（行为）：放行开关仅字面 '1' 生效——'2'/'enabled'/'true'
     * 等近似真值一律不放行。
     */
    public function testSeedScriptOverrideAcceptsOnlyLiteralOne(): void
    {
        foreach (['2', 'enabled', 'true'] as $value) {
            $result = $this->runSeedScript([], [
                'DB_HOST' => '203.0.113.10',
                'DB_NAME' => 'weixunchong_test',
                'ENV'     => 'testing',
                'WXC_SEED_ALLOW_REMOTE' => $value,
            ]);
            self::assertNotSame(
                0,
                $result['exit'],
                "WXC_SEED_ALLOW_REMOTE={$value} 不得放行（仅字面 '1' 生效）"
            );
        }
    }

    /**
     * 不变量①（结构）：本地 host 白名单 + *_test 库名 + ENV=testing 三要素
     * 与显式放行 env 都必须是脚本内显式声明，且守卫读取的配置来自
     * EnvConfig（与 Database 同一配置源）。
     */
    public function testSeedScriptDeclaresLocalHostGuard(): void
    {
        $src = $this->seedSource();

        self::assertStringContainsString('127.0.0.1', $src, '守卫必须含 127.0.0.1 本地地址白名单');
        self::assertStringContainsString('localhost', $src, '守卫必须含 localhost 本地地址白名单');
        self::assertStringContainsString('WXC_SEED_ALLOW_REMOTE', $src, '守卫必须声明显式放行 env 开关');
        self::assertMatchesRegularExpression(
            '/EnvConfig::(get|all)/',
            $src,
            'DB_HOST 必须经 EnvConfig 读取，与 Database::getInstance() 同一配置源'
        );
        // 三要素另两腿：DB_NAME *_test 与 ENV=testing（EnvConfig 同键）。
        self::assertMatchesRegularExpression(
            '/EnvConfig::get\(\s*[\'"]DB_NAME[\'"]/',
            $src,
            'DB_NAME 必须经 EnvConfig 读取并校验 *_test 结尾'
        );
        self::assertMatchesRegularExpression(
            '/_test\$/',
            $src,
            'DB_NAME 校验必须是 *_test 结尾锚定（防 weixunchong_com 等生产库名通过）'
        );
        self::assertMatchesRegularExpression(
            '/EnvConfig::get\(\s*[\'"]ENV[\'"]/',
            $src,
            'ENV 必须经 EnvConfig 读取并校验 testing'
        );
        self::assertStringContainsString('testing', $src, '守卫必须校验 ENV=testing');
    }

    /**
     * 不变量②：种子行主体字段统一 SEED- 前缀标记，不与真实数据混淆。
     * 钉住四类主体字段各自的标记前缀字面量，以及 purge/重放共用的标记模式。
     */
    public function testSeedScriptMarksSubjectFieldsWithSeedPrefix(): void
    {
        $src = $this->seedSource();

        self::assertStringContainsString('SEED-', $src, '脚本必须含 SEED- 标记');
        foreach ([
            // voucher_code 由生成函数以 'SEED-' 前缀拼接派生（字面量不出现在源码）。
            'voucher_code'  => '/function\s+seedVoucherCode[^}]*[\'"]SEED-[\'"]\s*\./s',
            'user_openid'   => '/SEED-OPENID-/',              // 例：SEED-OPENID-V-R01
            'user_phone'    => '/SEED-TEL-/',                 // 例：SEED-TEL-V-R01
            'refund_reason' => '/[\'"]SEED-[^\'"]*[一-龥]/u', // SEED- 前缀的中文原因文本
        ] as $field => $pattern) {
            self::assertMatchesRegularExpression(
                $pattern,
                $src,
                "{$field} 种子值必须以 SEED- 前缀标记（匹配 {$pattern}）"
            );
        }
    }

    /**
     * 不变量③：--purge 路径存在——只按标记删除两表种子行，不做其他写。
     */
    public function testSeedScriptSupportsPurgePath(): void
    {
        $src = $this->seedSource();

        self::assertStringContainsString('--purge', $src, '脚本必须支持 --purge 参数');
        self::assertMatchesRegularExpression(
            '/purge|purgeSeed/i',
            $src,
            'purge 路径必须是具名代码路径，便于审查'
        );
        // 两表标记删除都必须存在（wx_refund_requests 先删，避免悬挂 voucher_id
        // 引用）。写入必经 Database::delete() 白名单助手——仓内无裸 DELETE 通道。
        self::assertMatchesRegularExpression(
            '/->delete\(\s*[\'"]wx_refund_requests[\'"]/',
            $src,
            'purge 必须删除 wx_refund_requests 行'
        );
        self::assertMatchesRegularExpression(
            '/->delete\(\s*[\'"]wx_voucher[\'"]/',
            $src,
            'purge 必须删除 wx_voucher 行'
        );
        self::assertStringContainsString('SEED-%', $src, '删除口径必须是 SEED-% 标记 LIKE 模式');
        self::assertLessThan(
            strpos($src, "->delete('wx_voucher'") ?: PHP_INT_MAX,
            strpos($src, "->delete('wx_refund_requests'") ?: 0,
            'wx_refund_requests 必须先于 wx_voucher 删除（外键引用方向）'
        );
    }

    /**
     * 覆盖矩阵钉住（#444 AC）：退款种子覆盖 pending/approved/rejected ×
     * 全额/低于原支付金额 × 含/不含部分退款诉求文本——#438 三种执行口径
     * （全额执行 / 按申请金额执行 / 诉求提示）各有可见行。
     */
    public function testSeedScriptCoversRefundMatrix(): void
    {
        $src = $this->seedSource();

        foreach (['pending', 'approved', 'rejected'] as $status) {
            self::assertMatchesRegularExpression(
                '/[\'"]' . $status . '[\'"]/',
                $src,
                "退款种子必须覆盖 status={$status}"
            );
        }
        // 部分退款诉求语义（AdminCollectionPresentation::PARTIAL_CLAIM_* 命中词）
        // 与无诉求文本的对照行必须同时存在。
        self::assertStringContainsString('部分退', $src, '种子原因须含部分退款诉求文本');
        self::assertStringContainsString('全额退款', $src, '种子原因须含无部分诉求的全额文本作对照');
    }

    /**
     * approved 种子行必须写满 retry_count=5：refund:process 拉取口径为
     * status='approved' AND retry_count<5——种子行保持 approved 可见，
     * 但永远不达自动拉取阈值，防 cron 把种子行带进真实退款通道。
     */
    public function testSeedApprovedRowsNeverReachRetryPullThreshold(): void
    {
        $src = $this->seedSource();

        self::assertMatchesRegularExpression(
            '/[\'"]retry_count[\'"]\s*=>[^,\n]*5/',
            $src,
            "approved 种子行必须显式写 retry_count=5（refund:process 仅拉取 retry_count<5 的 approved 行）"
        );
    }

    // ======================================================================
    // 分区：tools/ 顶层脚本零孤儿（2026-10-08 retro 收口批）
    // ======================================================================

    /**
     * 2026-10-08 retro 人工清点曾一次退役 22 个零引用工具文件——没有
     * 删除传感器时腐坏只能靠人肉盘点。本闸钉住「tools/ 顶层可执行脚本
     * 至少被仓内另一处按文件名引用」（文档/脚本/测试引用均算数——引用即
     * 接口声明）。子目录不在此闸：e2e-chrome 有 layout 契约、deep-modules
     * 有 manifest、phpunit/php74-bin 是依赖镜像。
     */
    public function testTopLevelToolScriptsStayReferenced(): void
    {
        $root = self::REPO_ROOT;
        $tools = [];
        foreach (['sh', 'php', 'js', 'py'] as $ext) {
            foreach (glob($root . '/tools/*.' . $ext) ?: [] as $file) {
                $tools[$file] = basename($file);
            }
        }
        self::assertNotEmpty($tools, 'tools/ 顶层脚本清单为空，闸本身失效');

        $excludedDirs = ['vendor', 'node_modules', 'tmp', 'logs', 'upload', '.git', '.codebase-memory', '.codegraph', '.phpunit.cache'];
        $surfaces = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $file) use ($excludedDirs): bool {
                    return !$file->isDir() || !in_array($file->getFilename(), $excludedDirs, true);
                }
            )
        );

        $orphans = $tools;
        foreach ($surfaces as $file) {
            $surface = $file->getPathname();
            $base = $file->getFilename();
            if ($base === 'filemap.tsv' || $base === '.deployignore' || !$file->isFile()) {
                continue;
            }
            $content = @file_get_contents($surface);
            if ($content === false) {
                continue;
            }
            foreach ($orphans as $tool => $name) {
                if ($surface !== $tool && strpos($content, $name) !== false) {
                    unset($orphans[$tool]);
                }
            }
            if ($orphans === []) {
                break;
            }
        }

        self::assertSame(
            [],
            array_values($orphans),
            'tools/ 顶层脚本零外部引用——接线到调用方、或退役：' . implode(', ', $orphans)
        );
    }

    // ----------------------------------------------------------------------
    // helpers
    // ----------------------------------------------------------------------

    private function healthPollScript(): string
    {
        $file = self::REPO_ROOT . '/' . self::HEALTH_POLL_SCRIPT;
        self::assertFileExists($file, 'tools/health-poll.sh 必须存在');
        return (string) file_get_contents($file);
    }

    /**
     * 隔离沙箱：拷一份 health-poll.sh 进去，cwd 即沙箱根——脚本内的 tmp/
     * 相对路径落在沙箱里，不触碰仓库真实 tmp/。刻意不预建 tmp/ 目录。
     */
    private function makeHealthPollSandbox(): string
    {
        $sandbox = sys_get_temp_dir() . '/wxc_hp_' . bin2hex(random_bytes(4));
        mkdir($sandbox, 0700, true);
        copy(self::REPO_ROOT . '/' . self::HEALTH_POLL_SCRIPT, $sandbox . '/health-poll.sh');
        $this->sandboxes[] = $sandbox;
        return $sandbox;
    }

    /**
     * 以隔离 env 子进程跑 health-poll.sh：env 仅 PATH/HOME + 覆盖项，
     * 刻意不含 ALLOW_PROD_HEALTH_POLL——防外层 env 泄漏穿过守卫。
     * 本文件只走守卫拒退与 --check-heartbeat 路径，均不触网。
     *
     * @param array<int,string> $args
     * @param array<string,string> $envOverrides
     * @return array{exit:int,output:string}
     */
    private function runHealthPoll(string $sandbox, array $args, array $envOverrides): array
    {
        $env = array_merge([
            'PATH' => (string) getenv('PATH'),
            'HOME' => $sandbox,
        ], $envOverrides);

        $proc = proc_open(
            array_merge(['bash', 'health-poll.sh'], $args),
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $sandbox,
            $env
        );
        self::assertIsResource($proc, 'health-poll.sh 子进程启动失败');
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1])
            . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'output' => $output];
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function seedSource(): string
    {
        $file = self::REPO_ROOT . '/' . self::SEED_SCRIPT;
        self::assertFileExists($file, 'tools/seed-admin-queues.php 必须存在');
        return (string) file_get_contents($file);
    }

    /**
     * 读声明文件并剥掉整行注释与空行——cron 条目只可能出现在非注释行。
     *
     * @return array<int,string> 行号（1 起）→ 行内容
     */
    private function nonCommentLines(string $file): array
    {
        self::assertFileExists($file);
        $lines = [];
        foreach (explode("\n", (string) file_get_contents($file)) as $i => $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || strpos($trimmed, '#') === 0) {
                continue;
            }
            $lines[$i + 1] = $line;
        }
        return $lines;
    }

    /**
     * 以隔离环境子进程跑种子脚本：清空 HOME（防解析真实 ~/.config）、
     * APP_CONFIG_PATH 指向空文件，env 覆盖数组传入 DB_* 变量。
     *
     * @param array<int,string> $args
     * @param array<string,string> $envOverrides
     * @return array{exit:int,output:string}
     */
    private function runSeedScript(array $args, array $envOverrides): array
    {
        $home = sys_get_temp_dir() . '/wxc_seed_home_' . bin2hex(random_bytes(4));
        mkdir($home, 0700, true);
        $env = array_merge([
            'PATH' => (string) getenv('PATH'),
            'HOME' => $home,
            'APP_CONFIG_PATH' => '/dev/null',
        ], $envOverrides);

        $proc = proc_open(
            array_merge([PHP_BINARY, self::REPO_ROOT . '/' . self::SEED_SCRIPT], $args),
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            self::REPO_ROOT,
            $env
        );
        self::assertIsResource($proc, '种子脚本子进程启动失败');
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1])
            . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        @rmdir($home);

        return ['exit' => $exit, 'output' => $output];
    }
}

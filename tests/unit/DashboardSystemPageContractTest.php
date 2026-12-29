<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/SystemController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * 统计功能级探针：绕过二级密码门（单测自管），注入 fake db 聚合行。
 */
final class RefundStatsProbeSystemController extends SystemController
{
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool
    {
        return true;
    }

    protected function validateAuthorizationProof(string $purpose, string $field = 'authorization_proof'): bool
    {
        return true;
    }

    public function injectDatabase($db): void
    {
        $this->db = $db;
    }
}

final class DashboardSystemPageContractTest extends TestCase
{
    private const CONTROLLER = APP_ROOT . '/admin/controllers/SystemController.php';
    private const JS         = APP_ROOT . '/admin/assets/js/pages/system.js';
    private const VIEW       = APP_ROOT . '/admin/views/system/index.php';

    /**
     * @param array<string,mixed>|null $row
     * @param array<int,array<string,mixed>> $candidateRows
     */
    private function statsJson(?array $row, array $candidateRows = []): array
    {
        $controller = (new ReflectionClass(RefundStatsProbeSystemController::class))->newInstanceWithoutConstructor();
        $db = new class($row, $candidateRows) extends RecordingFakeDatabase {
            /** @var array<int,array<string,mixed>> */
            private array $candidateRows;
            private int $candidateReadCount = 0;

            /** @param array<string,mixed>|null $row @param array<int,array<string,mixed>> $candidateRows */
            public function __construct(?array $row, array $candidateRows)
            {
                parent::__construct($row);
                $this->candidateRows = $candidateRows;
            }

            public function getAll($sql, $params = [])
            {
                return $this->candidateReadCount++ === 0 ? $this->candidateRows : [];
            }
        };
        $controller->injectDatabase($db);
        $previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . APP_ROOT . '/tests/integration/fixtures/dashboard_config_test.php');
        // getRefundStats 内部构造真实 RefundExecutionService → 支付网关读 EnvConfig；
        // 测试环境无 .env.php 时构造会抛错，注入最小配置走真实路径。
        EnvConfig::setForTesting([
            'ENV' => 'test',
            'SITE_URL' => 'https://example.test',
            'ALIPAY_APP_ID' => 'test-app-id',
            'ALIPAY_PRIVATE_KEY' => 'test-private-key',
            'ALIPAY_PUBLIC_KEY' => 'test-public-key',
            'ALIPAY_NOTIFY_URL' => 'https://example.test/notify/alipay',
            'ALIPAY_RETURN_URL' => 'https://example.test/return/alipay',
        ]);

        // json() 会调 header()/http_response_code()：CLI 已有输出时触发 headers-sent 警告，测试内静默
        set_error_handler(static fn() => true, E_WARNING);
        ob_start();
        try {
            $controller->getRefundStats();
        } finally {
            $output = (string) ob_get_clean();
            restore_error_handler();
            EnvConfig::resetForTesting();
            if ($previousConfigPath === false) {
                putenv('DASHBOARD_CONFIG_PATH');
            } else {
                putenv('DASHBOARD_CONFIG_PATH=' . $previousConfigPath);
            }
        }

        $decoded = json_decode($output, true);
        self::assertIsArray($decoded, 'getRefundStats 应输出合法 JSON，实际：' . $output);
        return $decoded;
    }

    public function testRefundStatsReturnsTheReviewableExecutionScope(): void
    {
        $response = $this->statsJson([
            'pending_count' => '0', 'pending_amount' => '0.00',
            'expired_count' => '12', 'expired_amount' => '1656.00',
            'today_count' => '1', 'today_amount' => '138.00',
        ], [
            ['id' => 71, 'voucher_code' => 'SYS_SCOPE_A', 'price' => '138.00', 'status' => 'expired'],
            ['id' => 72, 'voucher_code' => 'SYS_SCOPE_B', 'price' => '69.00', 'status' => 'expired'],
        ]);

        self::assertTrue($response['success']);
        self::assertSame('expired', $response['execution_scope']['status']);
        self::assertSame(10, $response['execution_scope']['batch_limit']);
        self::assertSame(12, $response['execution_scope']['eligible_count']);
        self::assertSame(1656.0, (float) $response['execution_scope']['eligible_amount']);
        self::assertSame(2, $response['execution_scope']['selected_count']);
        self::assertSame(207.0, (float) $response['execution_scope']['selected_amount']);
        self::assertSame(['SYS_SCOPE_A', 'SYS_SCOPE_B'], $response['execution_scope']['voucher_codes']);
        self::assertNotEmpty($response['execution_scope']['generated_at']);
    }

    /**
     * AC1 六项统计口径功能级：NULL 聚合（空表 SUM 全 NULL）必须归零、
     * 大数金额保持数值精度、count 恒为 int / amount 恒为数值。
     */
    public function testRefundStatsNormalizesNullAndLargeAggregates(): void
    {
        // 空表：SUM(...) 全 NULL → 三组 count=0 / amount=0
        $empty = $this->statsJson([
            'pending_count' => null, 'pending_amount' => null,
            'expired_count' => null, 'expired_amount' => null,
            'today_count' => null, 'today_amount' => null,
        ]);
        self::assertTrue($empty['success']);
        foreach (['pending_refund', 'expired_retry', 'today_refunded'] as $key) {
            self::assertSame(0, $empty['stats'][$key]['count'], "{$key} 空表 count 必须归零");
            self::assertSame(0.0, (float) $empty['stats'][$key]['amount'], "{$key} 空表 amount 必须归零");
        }

        // getRow 返回 false（异常空态）同样不得炸
        $none = $this->statsJson(null);
        self::assertTrue($none['success']);
        self::assertSame(0, $none['stats']['pending_refund']['count']);

        // 大数：DECIMAL 聚合以字符串返回也必须转数值
        $big = $this->statsJson([
            'pending_count' => '3', 'pending_amount' => '9999999.99',
            'expired_count' => '12', 'expired_amount' => '406.80',
            'today_count' => '250', 'today_amount' => '34567.05',
        ]);
        self::assertSame(3, $big['stats']['pending_refund']['count']);
        self::assertSame(9999999.99, (float) $big['stats']['pending_refund']['amount']);
        self::assertSame(12, $big['stats']['expired_retry']['count']);
        self::assertSame(250, $big['stats']['today_refunded']['count']);
        self::assertSame(34567.05, (float) $big['stats']['today_refunded']['amount']);
    }

    /**
     * AC1 三方映射：SQL 聚合别名 ↔ JSON 键 ↔ system.js setStat 前缀 ↔ view 六 DOM id
     * 任一侧改名即红，防「统计卡永远显示 -」的静默漂移。
     */
    public function testStatsPipelineKeysStayAlignedAcrossSqlJsonJsAndView(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $workflow = (string) file_get_contents(APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php');
        $js = (string) file_get_contents(self::JS);
        $view = (string) file_get_contents(self::VIEW);

        foreach (['pending_count', 'pending_amount', 'expired_count', 'expired_amount', 'today_count', 'today_amount'] as $alias) {
            self::assertStringContainsString('AS ' . $alias, $workflow, "SQL 聚合别名 {$alias} 缺失");
        }
        foreach (['pending_refund', 'expired_retry', 'today_refunded'] as $jsonKey) {
            self::assertMatchesRegularExpression("/'{$jsonKey}'\s+=>/", $workflow, "JSON 键 {$jsonKey} 缺失");
            self::assertStringContainsString('s.' . $jsonKey . '.count', $js, "system.js 未消费 {$jsonKey}.count");
            self::assertStringContainsString('s.' . $jsonKey . '.amount', $js, "system.js 未消费 {$jsonKey}.amount");
        }
        self::assertStringContainsString('->review([])', $controller, 'controller 须从补偿 interface 取得统计与执行范围');
        foreach (['pending', 'expired', 'today'] as $prefix) {
            self::assertStringContainsString("setStat('{$prefix}'", $js, "setStat 前缀 {$prefix} 缺失");
            self::assertStringContainsString('id="' . $prefix . 'Count"', $view, "view 缺 {$prefix}Count");
            self::assertStringContainsString('id="' . $prefix . 'Amount"', $view, "view 缺 {$prefix}Amount");
        }
        // 金额格式化：金额恒两位小数展示
        self::assertStringContainsString("'¥' + amount.toFixed(2)", $js, '金额须两位小数格式化');
    }

    /**
     * AC3 运维动作服务器侧：executeRefund 必须用途 proof 门开头并限流，
     * 资金审计与结果由 AdminCompensationRefunds interface 统一返回。
     */
    public function testExecuteRefundKeepsSecondaryPasswordRateLimitAndAudit(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $routes = require APP_ROOT . '/admin/config/routes.php';

        self::assertTrue($routes['system_actions']['executeRefund']['require_post'] ?? false, 'executeRefund 路由须 require_post');
        self::assertMatchesRegularExpression(
            "/public\s+function\s+executeRefund\s*\(\)\s*\{\s*if \(!\\\$this->validateAuthorizationProof\('compensation_execute'\)\)/",
            $controller,
            'executeRefund 必须以用途绑定 proof 门开头（绕过即红）'
        );
        self::assertStringContainsString("RateLimiter::check('execute_refund_'", $controller, '批量退款须限流');
        self::assertStringContainsString("->executeConfirmed(", $controller, 'controller 须调用补偿执行 interface');
        self::assertStringNotContainsString('AdminCompensation::verifySnapshot(', $controller);
    }

    /**
     * AC4 降级展示：空日志/取消确认/初始不加载三态钉死。
     */
    public function testLogViewerDegradationStatesAreVisible(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("container.textContent = '暂无操作日志'", $js, '空日志须显式空态');
        self::assertStringContainsString("notify('已取消安全确认', 'info')", $js, '取消确认须与敏感统计一致使用 info toast');
        self::assertStringNotContainsString("setResult(logsFeedback, false, '已取消安全确认')", $js, '取消不是失败，不得占用持久失败反馈');
        self::assertStringContainsString("container.textContent = '加载失败: ' + e.message", $js, '加载失败须可见');
        self::assertStringContainsString('点击“刷新日志”后输入二级密码查看。', $js, '初始态不得自动拉取敏感日志');
        self::assertStringNotContainsString('innerHTML', $js, '日志渲染禁 innerHTML（XSS 面归零，全 textContent/createElement）');
    }

    public function testSecureActionsCollectAndPostSecondaryPassword(): void
    {
        $js = (string) file_get_contents(self::JS);
        // MVP：optimizeDatabase 已删除，仅保留 manual 手工兑底退款
        self::assertStringContainsString("requestScopeConfirmation(scopeDescription)", $js);
        self::assertStringContainsString("requireReadAccessPassword('确认查看')", $js);
        self::assertStringContainsString("requireReadAccessPassword('确认加载')", $js);
        self::assertStringContainsString("confirmText: confirmText || '确认执行'", $js);
        self::assertStringContainsString("'本批次将处理 ' + scope.selected_count + ' 条，合计 ¥'", $js);
        self::assertGreaterThanOrEqual(1, substr_count($js, "body.append('sec_password', secPassword)"));
        self::assertDoesNotMatchRegularExpression('/\bconfirm\s*\(/', $js);
        self::assertDoesNotMatchRegularExpression('/\bprompt\s*\(/', $js);
    }

    public function testCompensationExecutionUsesPurposeProofAndSignedSnapshotInsteadOfRawPassword(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $dashboard = (string) file_get_contents(APP_ROOT . '/admin/DashboardController.php');
        $js = (string) file_get_contents(self::JS);
        $workflow = (string) file_get_contents(APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php');
        self::assertStringContainsString("issueAuthorizationProof('compensation_execute'", $workflow);
        self::assertStringContainsString("AdminCompensation::confirmableSnapshot(", $workflow);
        self::assertStringContainsString('AdminCompensationRefunds($this->db)', $controller);
        self::assertStringContainsString("->executeConfirmed(", $controller);
        self::assertStringContainsString("->review([])", $controller);
        self::assertStringContainsString("AdminOpService::consumeAuthorizationProof((string) (\$_POST[\$field] ?? ''), \$purpose)", $dashboard);
        self::assertStringContainsString('AdminCompensation::verifySnapshot(', $workflow);
        self::assertStringContainsString("(string) (\$_POST['scope_token'] ?? '')", $controller);
        self::assertStringContainsString("'outcome' => 'scope_drift'", $workflow);
        self::assertStringContainsString("body.append('authorization_proof', latestCompensationProof)", $js);
        self::assertStringContainsString("body.append('scope_token', latestCompensationScope.scope_token)", $js);
        self::assertStringNotContainsString('let readAccessPassword', $js);
        self::assertStringNotContainsString('readAccessPassword = secPassword', $js);
    }

    public function testOptimizeDatabaseIsRemoved(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $js = (string) file_get_contents(self::JS);
        $routes = require APP_ROOT . '/admin/config/routes.php';

        self::assertDoesNotMatchRegularExpression('/public\s+function\s+optimizeDatabase\s*\(/', $controller);
        self::assertStringNotContainsString("action=optimizeDatabase", $js);
        self::assertStringNotContainsString('optimize-db', $js, 'optimize-db data-action 已删除');
        self::assertArrayNotHasKey('optimizeDatabase', $routes['system_actions'] ?? []);
    }

    public function testDynamicSecondaryPasswordInputHasAccessibleName(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("input.setAttribute('aria-label', '二级密码')", $js);
        self::assertStringContainsString("label.setAttribute('for', inputId)", $js);
    }

    public function testRetryModeMapsToManualCompensation(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $refunds = (string) file_get_contents(APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php');
        // executeRefund 仅处理 expired；auto 补偿交给 cron `refund:process`。
        self::assertStringContainsString("['expired']", $refunds);
        self::assertStringNotContainsString("\$type = 'manual'", $controller);
        self::assertStringNotContainsString("\$rawType", $controller);
    }

    public function testRefundablePaymentConditionUsesExactCanonicalChannelsAndSurfacesUnknownChannels(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $workflow = (string) file_get_contents(APP_ROOT . '/core/modules/AdminCompensation/AdminCompensationRefunds.php');

        self::assertStringContainsString('REFUNDABLE_PAYMENT_CONDITION', $workflow);
        self::assertStringContainsString("BINARY payment_channel = 'alipay' AND out_trade_no IS NOT NULL", $workflow);
        self::assertStringContainsString("BINARY payment_channel = 'wechat' AND wx_transaction_id IS NOT NULL", $workflow);
        self::assertStringContainsString("BINARY payment_channel NOT IN ('alipay', 'wechat')", $workflow);
        self::assertStringContainsString('payment_channel IS NULL', $workflow);
        self::assertStringNotContainsString("WHERE status = ?\n                 AND wx_transaction_id IS NOT NULL", $workflow);
        self::assertStringNotContainsString('REFUNDABLE_PAYMENT_CONDITION', $controller);
    }

    public function testIndexStatusChecksVoucherTransactionUniqueness(): void
    {
        $health = (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php');
        $controller = (string) file_get_contents(self::CONTROLLER);

        self::assertStringContainsString("['wx_transaction_id'], 'unique' => true", $health);
        self::assertStringContainsString("['out_trade_no'], 'unique' => true", $health);
        self::assertStringContainsString('foreach ($expected as $key => $spec)', $health);
        self::assertStringContainsString("['columns']", $health);
        self::assertStringContainsString("['unique']", $health);
        self::assertStringContainsString('hasIndexOnColumns', $health);
        self::assertStringContainsString("((int) (\$row['Non_unique'] ?? 1)) === 0", $health);
        self::assertStringContainsString('AdminHealthInterface::voucherIndexStatus', $controller);
        self::assertStringContainsString('AdminHealthInterface::runtimeEnvironment', $controller);
        self::assertStringNotContainsString('SHOW INDEX FROM wx_voucher', $controller);
    }

    public function testVoucherStatsDoNotLinkToRefundRequestFilters(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/system/index.php');

        self::assertStringContainsString('aria-label="退款补偿统计"', $view);
        self::assertStringContainsString('?page=orders&amp;status=expired', $view);
        self::assertStringNotContainsString('?page=refund&amp;status=pending<?= dashboard_ticket_query() ?>" aria-label="查看待自动退款列表"', $view);
        self::assertStringNotContainsString('?page=refund&amp;status=failed<?= dashboard_ticket_query() ?>" aria-label="查看待补偿重试列表"', $view);
    }

    public function testRecentLogsReadAdminLogSources(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $health = (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php');
        self::assertStringContainsString('AdminHealthInterface::recentAdminLogs', $controller);
        self::assertStringContainsString("/admin.log", $health);
        self::assertStringContainsString("admin_audit_*.log", $health);
        self::assertStringNotContainsString("var/log/system_operations.log", $controller . $health);
        self::assertStringContainsString("parseSystemLogLine", $health);
        self::assertStringContainsString('readRecentLogLines', $health);
        self::assertStringNotContainsString('array_reverse(file($file', $health);
    }

    public function testRecentLogsAreBoundedAndSanitized(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $health = (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php');

        self::assertStringContainsString('max(1, min((int)($_POST[\'limit\'] ?? 50), 200))', $controller);
        self::assertStringContainsString('sanitizeAdminLogText', $health);
        self::assertStringContainsString('LogSanitizer::phone', $health);
        self::assertStringContainsString('LogSanitizer::openid', $health);
        self::assertStringContainsString('dt_k|dt_t|dt_s', $health);
        self::assertStringContainsString('secret|key', $health);
    }

    public function testRefundStatsFailureShowsVisibleResult(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("setResult(document.getElementById('statsFeedback'), false, '加载退款统计失败: ' + e.message)", $js);
        self::assertStringNotContainsString('console.error', $js);
    }

    public function testCompensationResultRendersPersistentBatchAndPerVoucherEvidence(): void
    {
        $js = (string) file_get_contents(self::JS);
        $view = (string) file_get_contents(self::VIEW);

        foreach (['compensationSummary', 'compensationDetails', 'compensationRecovery'] as $id) {
            self::assertStringContainsString('id="' . $id . '"', $view);
            self::assertStringContainsString("getElementById('{$id}')", $js);
        }
        foreach (['total', 'success', 'failed', 'skipped', 'voucher_code', 'refund_no', 'next_step'] as $field) {
            self::assertStringContainsString($field, $js);
        }
        self::assertStringContainsString('renderCompensationOutcome', $js);
        self::assertStringContainsString('const reviewCount =', $js);
        self::assertStringContainsString('data.success && reviewCount === 0', $js);
        self::assertStringContainsString('条结果需要复核', $js);
        self::assertStringContainsString('compensationEvidence(detail)', $js);
        self::assertStringContainsString("'退款号：'", $js);
        self::assertStringContainsString("'结果：'", $js);
        self::assertStringContainsString('网络失败', $js);
        self::assertStringContainsString('后台继续处理', $js);
        self::assertStringNotContainsString('location.reload()', $js);
    }

    public function testCompensationScopeIsPersistedBeforeExecution(): void
    {
        $js = (string) file_get_contents(self::JS);
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString('id="compensationScope"', $view);
        self::assertStringContainsString('处理范围尚未加载', $view);
        self::assertStringContainsString("getElementById('compensationScope')", $js);
        self::assertStringContainsString('renderCompensationScope(data.execution_scope)', $js);
        foreach (['eligible_count', 'eligible_amount', 'selected_count', 'selected_amount', 'batch_limit', 'voucher_codes', 'generated_at'] as $field) {
            self::assertStringContainsString($field, $js);
        }
        self::assertStringContainsString('selectedCount > 0', $js);
    }


    public function testRefundStatsAndLogsRequireSecondaryPasswordPost(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $js = (string) file_get_contents(self::JS);
        $routes = require APP_ROOT . '/admin/config/routes.php';

        self::assertTrue($routes['system_actions']['getRefundStats']['require_post'] ?? false);
        self::assertTrue($routes['system_actions']['viewLogs']['require_post'] ?? false);
        self::assertMatchesRegularExpression("/public\s+function\s+getRefundStats\s*\(\)\s*\{\s*if \(!\\\$this->validateSecurePost\('sec_password'\)\)/", $controller);
        self::assertMatchesRegularExpression("/public\s+function\s+viewLogs\s*\(\)\s*\{\s*if \(!\\\$this->validateSecurePost\('sec_password'\)\)/", $controller);
        self::assertStringContainsString("body.append('sec_password', secPassword)", $js);
        self::assertStringContainsString("method: 'POST'", $js);
        self::assertStringNotContainsString('loadRefundStats();
    loadLogs();', $js, '系统页不应在未二次确认时自动拉取退款统计和日志');
    }

    public function testSystemFetchPreservesForbiddenJsonErrorMessage(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('AdminSecureActions', $js);
        $secure = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        self::assertStringContainsString('parseJsonOrFallback', $secure);
        self::assertStringContainsString('shouldRefreshAuth', $secure);
        self::assertStringNotContainsString('resp.status === 401 || resp.status === 403', $js);
    }
}

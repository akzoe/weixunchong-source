<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ObservabilityContractTest extends TestCase
{
    private const WECHAT_API_KEY = 'observability-contract-v2-key';

    private string $tmpLogDir = '';
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'observability-contract-mch',
            'WECHAT_APP_ID' => 'observability-contract-app',
            'API_KEY' => self::WECHAT_API_KEY,
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
        ]));
        $this->tmpLogDir = sys_get_temp_dir() . '/wxc_observability_' . bin2hex(random_bytes(4));
        mkdir($this->tmpLogDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpLogDir);
        CircuitBreaker::reset('payment_amount_guard_db');
    }

    protected function tearDown(): void
    {
        CircuitBreaker::reset('payment_amount_guard_db');
        Logger::reset();
        foreach (glob($this->tmpLogDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if ($this->tmpLogDir !== '') {
            @rmdir($this->tmpLogDir);
        }
        EnvConfig::setForTesting($this->previousEnvConfig);
        parent::tearDown();
    }

    public function testPaymentAmountCircuitOpenLogIncludesMaskedOrderAndChannel(): void
    {
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure('payment_amount_guard_db');
        }

        $response = $this->handleSignedWechatV2Callback([
            'out_trade_no' => 'WXC2026060600ABCDEF',
            'transaction_id' => 'TXN202606060001',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $response);
        $log = (string) file_get_contents($this->tmpLogDir . '/payment.log');
        self::assertStringContainsString('Circuit breaker OPEN', $log);
        self::assertStringContainsString('order=WXC202***', $log);
        self::assertStringContainsString('channel=wechat_pay', $log);
    }

    public function testConsoleKernelBootstrapsMaintenanceSentryPath(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/cli/ConsoleKernel.php');

        self::assertStringContainsString("APP_ROOT . '/core/modules/ErrorReporting/SentryBootstrap.php'", $source);
        self::assertStringNotContainsString("APP_ROOT . '/core/SentryBootstrap.php'", $source);
    }

    public function testHealthCheckRecordsDiagnosticsAndDetailedMetrics(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php');

        self::assertStringContainsString('recordCheckError', $source);
        self::assertStringContainsString("Logger::channel('monitoring')", $source);
        self::assertStringContainsString("'check_errors' => \$checkErrors", $source);
        self::assertStringContainsString('MetricsCollector::aggregateAll()', $source);
        self::assertStringContainsString('AlertFilter::getAllAlerts()', $source);
    }

    public function testBacklogMonitorSanitizesPaymentIdentifiersBeforeLogging(): void
    {
        $safe = BacklogMonitor::sanitizeIssueForLog([
            'type' => 'pending_vouchers_overdue',
            'count' => 1,
            'threshold' => '30m',
            'samples' => [[
                'transaction_id' => '420000123456789012345',
                'out_trade_no' => 'WXC2026060600ABCDEF',
                'user_phone' => '13800138000',
                'openid' => 'oRawOpenidForLogTest',
                'last_error' => str_repeat('x', 300),
            ]],
        ]);

        $json = json_encode($safe, JSON_UNESCAPED_UNICODE);
        self::assertIsString($json);
        self::assertStringNotContainsString('420000123456789012345', $json);
        self::assertStringNotContainsString('WXC2026060600ABCDEF', $json);
        self::assertStringNotContainsString('13800138000', $json);
        self::assertStringNotContainsString('oRawOpenidForLogTest', $json);
        self::assertStringContainsString('420000***', $json);
        self::assertStringContainsString('WXC202***', $json);
        self::assertStringContainsString('138****8000', $json);
    }

    public function testMetricsAndAlertFilterAreWiredToRuntimeSurfaces(): void
    {
        foreach ([
            'core/modules/PaymentOperations/WechatNotifyHandler.php' => 'MetricsCollector::recordPaymentLatency',
            'core/modules/PaymentOperations/AlipayNotifyHandler.php' => 'MetricsCollector::recordPaymentLatency',
            'core/modules/PaymentOperations/RefundsRetryProcessor.php' => 'MetricsCollector::recordRetryCount',
            'core/modules/BacklogMonitoring/BacklogMonitor.php' => 'AlertFilter::shouldAlert',
            // 2026-07-02 递归审查：AlertFilter::cleanup 此前零调用方，>24h 的告警状态文件
            // 永久滞留并污染健康面板；钉死其挂载在 db:cleanup cron 上防回潮。
            'core/cli/commands/CleanupHistoricalDataCommand.php' => 'AlertFilter::cleanup',
        ] as $relative => $needle) {
            $source = (string) file_get_contents(APP_ROOT . '/' . $relative);
            self::assertStringContainsString($needle, $source, $relative);
        }
    }

    public function testMonitorBacklogCommandSanitizesStdoutIssueErrors(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/cli/commands/MonitorBacklogCommand.php');

        self::assertStringContainsString('BacklogMonitor::sanitizeIssueForLog($issue)', $source);
        self::assertStringNotContainsString("error={\$issue['error']}", $source);
    }

    public function testSearchStatusKeepsTlsPeerVerificationEnabled(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/cli/commands/SearchStatusCommand.php');

        self::assertStringContainsString('CURLOPT_SSL_VERIFYPEER, true', $source);
        self::assertStringContainsString('CURLOPT_SSL_VERIFYHOST, 2', $source);
    }

    public function testHealthPollPassesDetailedTokenOnlyAsHeader(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/tools/health-poll.sh');

        self::assertStringContainsString('-H "X-Health-Token: ${HEALTH_TOKEN}"', $source);
        self::assertStringContainsString('if [ -n "${HEALTH_TOKEN:-}" ]; then', $source);
        self::assertStringNotContainsString('health_headers[@]', $source);
        self::assertStringNotContainsString('?token=', $source);
    }

    public function testHealthPollRequiresExplicitProductionBase(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/tools/health-poll.sh');

        self::assertStringContainsString('BASE="${BASE:-http://127.0.0.1:8765}"', $source);
        self::assertStringContainsString('ALLOW_PROD_HEALTH_POLL', $source);
        self::assertStringNotContainsString('BASE="${BASE:-https://www.weixunchong.com}"', $source);
    }

    private function handleSignedWechatV2Callback(array $overrides): string
    {
        $params = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => 'observability-contract-app',
            'mch_id' => 'observability-contract-mch',
            'nonce_str' => bin2hex(random_bytes(8)),
            'openid' => 'oOBSERVABILITY_TEST',
            'total_fee' => '13800',
            'transaction_id' => 'OBS_TXN_' . bin2hex(random_bytes(6)),
            'out_trade_no' => 'OBS_ORDER_' . bin2hex(random_bytes(6)),
        ], $overrides);
        $params['sign'] = $this->signWechatV2Params($params);

        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$key]);
            }
        }

        try {
            return $this->handleWechatInput($this->wechatV2Xml($params));
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    private function handleWechatInput(string $body): string
    {
        return PhpInputFixture::withBody($body, static function (): string {
            return WechatNotifyHandler::handle();
        });
    }

    private function signWechatV2Params(array $params): string
    {
        unset($params['sign']);
        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value !== '' && !is_array($value)) {
                $pairs[] = $key . '=' . $value;
            }
        }

        return strtoupper(md5(implode('&', $pairs) . '&key=' . self::WECHAT_API_KEY));
    }

    private function wechatV2Xml(array $params): string
    {
        $xml = '<xml>';
        foreach ($params as $key => $value) {
            $xml .= '<' . $key . '><![CDATA[' . (string) $value . ']]></' . $key . '>';
        }
        return $xml . '</xml>';
    }
}

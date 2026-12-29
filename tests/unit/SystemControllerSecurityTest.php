<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';

final class SystemControllerSecurityTest extends TestCase
{
    public function testLogReaderRejectsPathsOutsideLogsDirectory(): void
    {
        $logDir = APP_ROOT . '/logs';
        self::assertSame([], AdminHealthInterface::readRecentLogLines($logDir, '/etc/passwd', 50));
        self::assertSame([], AdminHealthInterface::readRecentLogLines($logDir, APP_ROOT . '/logs/../.env.php', 50));
        self::assertSame([], AdminHealthInterface::readRecentLogLines($logDir, APP_ROOT . '/logs/../config/app.php', 50));
    }

    public function testLogReaderReadsFilesInsideLogsDirectory(): void
    {
        $logDir = APP_ROOT . '/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        $probe = $logDir . '/phpunit_probe_' . bin2hex(random_bytes(4)) . '.log';
        file_put_contents($probe, "line-one\nline-two\nline-three\n");

        try {
            $lines = AdminHealthInterface::readRecentLogLines($logDir, $probe, 2);
            self::assertSame(['line-two', 'line-three'], $lines, 'logs 目录内文件应读取末尾 N 行');
        } finally {
            @unlink($probe);
        }
    }

    public function testLogReaderUsesOnlyFixedLogSources(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php');
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/SystemController.php');
        self::assertDoesNotMatchRegularExpression('/glob\([^)]*\$_POST/', $source, '请求参数不得进 glob');
        self::assertDoesNotMatchRegularExpression('/\$logDir\s*\.[^;]*\$_POST/', $source, '请求参数不得拼接日志目录路径');
        self::assertStringContainsString("glob(\$logDir . '/admin_audit_*.log')", $source, '审计日志 glob 必须为固定模式');
        self::assertStringNotContainsString('glob(', $controller, '适配器不得再 glob 日志文件');
    }

    public function testLogReaderSkipsWhitespaceOnlyTrailingLine(): void
    {
        $logDir = APP_ROOT . '/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        $probe = $logDir . '/phpunit_ws_' . bin2hex(random_bytes(4)) . '.log';
        file_put_contents($probe, "line-a\nline-b\n   \n");

        try {
            $lines = AdminHealthInterface::readRecentLogLines($logDir, $probe, 1);
            self::assertSame(['line-b'], $lines, '纯空白尾行须回退到最近真实日志行');
        } finally {
            @unlink($probe);
        }
    }

    public function testLogReaderReadsWholeFileShorterThanWindow(): void
    {
        $logDir = APP_ROOT . '/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        $probe = $logDir . '/phpunit_short_' . bin2hex(random_bytes(4)) . '.log';
        file_put_contents($probe, "only-line\n");

        try {
            $lines = AdminHealthInterface::readRecentLogLines($logDir, $probe, 50);
            self::assertSame(['only-line'], $lines, '短文件须完整读出而非空集');
        } finally {
            @unlink($probe);
        }
    }

    public function testLogReaderTrailingBlankScanAlwaysTerminates(): void
    {
        $logDir = APP_ROOT . '/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        $probe = $logDir . '/phpunit_term_' . bin2hex(random_bytes(4)) . '.log';
        file_put_contents($probe, "line-a\nline-b\n   \n\n");

        try {
            $script = str_replace(
                ['__APP_ROOT__', '__PROBE__', '__LOG_DIR__'],
                [var_export(APP_ROOT, true), var_export($probe, true), var_export($logDir, true)],
                <<<'PHP'
<?php
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
set_time_limit(5);
echo json_encode(AdminHealthInterface::readRecentLogLines(__LOG_DIR__, __PROBE__, 1), JSON_UNESCAPED_UNICODE);
PHP
            );
            $result = wxc_test_run_php($script);
            self::assertSame(0, $result['code'], '回退扫描必须终止：' . $result['stderr']);
            self::assertSame(['line-b'], json_decode($result['stdout'], true));
        } finally {
            @unlink($probe);
        }
    }

    public function testLogSanitizerTruncatesAt500CharactersMultibyteSafe(): void
    {
        $ascii = 'Z' . str_repeat('a', 500);
        $cleanAscii = AdminHealthInterface::sanitizeAdminLogText($ascii);
        self::assertSame(500, strlen($cleanAscii), '501 字符输入须截到 500');
        self::assertStringStartsWith('Z', $cleanAscii, '截断起点必须是字符 0');

        $multibyte = str_repeat('测', 200);
        $cleanMb = AdminHealthInterface::sanitizeAdminLogText($multibyte);
        self::assertSame(200, mb_strlen($cleanMb), '多字节字符不得被字节级 substr 截断');
    }

    public function testLogSanitizerRedactsPiiAndSecrets(): void
    {
        $dirty = 'USER:13800138000 openid=oAbCdEfGhIjKlMn0123 sec_password=hunter2 ?dt_k=abcdef12 tx=420000000020260528000001';
        $clean = AdminHealthInterface::sanitizeAdminLogText($dirty);

        self::assertStringNotContainsString('13800138000', $clean, '手机号必须脱敏');
        self::assertStringNotContainsString('oAbCdEfGhIjKlMn0123', $clean, 'openid 必须脱敏');
        self::assertStringNotContainsString('hunter2', $clean, '二级密码值必须遮蔽');
        self::assertStringContainsString('sec_password=[redacted]', $clean);
        self::assertStringContainsString('dt_k=[redacted]', $clean, '后台票据必须遮蔽');
        self::assertStringNotContainsString('420000000020260528000001', $clean, '微信交易号必须脱敏');
    }
}

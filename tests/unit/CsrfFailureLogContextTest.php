<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/Csrf/CsrfProtection.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';

final class CsrfFailureLogContextTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = APP_ROOT . '/tmp/csrf_log_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $_POST = ['csrf_token' => 'sensitive-token-value'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/orders/submit?csrf_token=sensitive-token-value&next=/secret';
        $_SERVER['HTTP_USER_AGENT'] = 'UnitTestAgent/1.0 secret-token';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    }

    protected function tearDown(): void
    {
        $_POST = [];
        unset(
            $_SERVER['REQUEST_METHOD'],
            $_SERVER['REQUEST_URI'],
            $_SERVER['HTTP_USER_AGENT'],
            $_SERVER['REMOTE_ADDR']
        );
        Logger::reset();
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testFailureLogIncludesSanitizedContextWithoutToken(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(CsrfProtection::class, 'logFailure'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke(null);

        $content = (string) file_get_contents($this->tmpDir . '/default.log');

        $this->assertStringContainsString('method=POST', $content);
        $this->assertStringContainsString('path=/app/orders/submit', $content);
        $this->assertStringContainsString('ua_hash=' . substr(hash('sha256', 'UnitTestAgent/1.0 secret-token'), 0, 12), $content);
        $this->assertStringContainsString('ip_hash=' . substr(hash('sha256', '203.0.113.9'), 0, 12), $content);
        $this->assertStringContainsString('token_present=yes', $content);
        $this->assertStringNotContainsString('sensitive-token-value', $content);
        $this->assertStringNotContainsString('csrf_token', $content);
        $this->assertStringNotContainsString('UnitTestAgent/1.0', $content);
        $this->assertStringNotContainsString('203.0.113.9', $content);
    }

    /**
     * 审计行格式契约：固定前缀必须位于脱敏上下文之前，ua/ip 哈希固定 12 hex。
     * 拼接顺序对调或前缀丢失都会破坏 SIEM 侧按 '[CSRF] 验证失败' 的检索。
     */
    public function testFailureLogLineKeepsPrefixBeforeContextAndFixedHashWidth(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(CsrfProtection::class, 'logFailure'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke(null);

        $content = (string) file_get_contents($this->tmpDir . '/default.log');

        $this->assertMatchesRegularExpression(
            '/\[CSRF\] 验证失败 - method=POST path=\/app\/orders\/submit /',
            $content,
            '审计行必须是「[CSRF] 验证失败 - 」前缀 + 上下文，顺序与拼接都不得漂移'
        );
        $this->assertMatchesRegularExpression(
            '/ua_hash=[0-9a-f]{12} ip_hash=[0-9a-f]{12} /',
            $content,
            'ua/ip 哈希必须恰好 12 位 hex（截断长度是契约）'
        );
    }

    /**
     * reportFailure() 是给 verifyOrDie 之外的调用方（如显式 verify() 失败路径）
     * 留下的审计入口：调用后必须真的落盘，不能是空操作。
     */
    public function testReportFailureWritesAuditLine(): void
    {
        CsrfProtection::reportFailure();

        $content = (string) file_get_contents($this->tmpDir . '/default.log');
        $this->assertStringContainsString('[CSRF] 验证失败 - method=POST', $content);
    }

    /**
     * method 字段先 strtoupper 再做 /^[A-Z]{1,12}$/ 白名单：小写应归一化，
     * 带数字/符号前后缀的畸形值必须降级为 UNKNOWN，不能带原始字节进日志。
     */
    public function testFailureLogMethodIsNormalizedOrDropped(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(CsrfProtection::class, 'logFailure'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $logFile = $this->tmpDir . '/default.log';

        $_SERVER['REQUEST_METHOD'] = 'post';
        $method->invoke(null);
        $content = (string) file_get_contents($logFile);
        $this->assertStringContainsString('method=POST', $content, '小写 method 须归一化为大写');

        @unlink($logFile);
        $_SERVER['REQUEST_METHOD'] = '123POST';
        $method->invoke(null);
        $content = (string) file_get_contents($logFile);
        $this->assertStringContainsString('method=UNKNOWN', $content, '带数字前缀的 method 不得进日志');
        $this->assertStringNotContainsString('method=123POST', $content);

        @unlink($logFile);
        $_SERVER['REQUEST_METHOD'] = 'POST123';
        $method->invoke(null);
        $content = (string) file_get_contents($logFile);
        $this->assertStringContainsString('method=UNKNOWN', $content, '带数字后缀的 method 不得进日志');
        $this->assertStringNotContainsString('method=POST123', $content);
    }

    /**
     * path 160 字符是边界：恰好 160 不截断（无 '...'），161 才截断并追加 '...'。
     */
    public function testFailureLogTruncatesPathOnlyBeyond160Chars(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(CsrfProtection::class, 'logFailure'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $exact = '/' . str_repeat('a', 159); // 恰好 160 字符
        $_SERVER['REQUEST_URI'] = $exact;
        $method->invoke(null);
        $content = (string) file_get_contents($this->tmpDir . '/default.log');
        $this->assertStringContainsString('path=' . $exact . ' ua_hash=', $content, '恰好 160 字符的 path 不应被截断');
        $this->assertStringNotContainsString($exact . '...', $content);

        $over = '/' . str_repeat('b', 200); // 201 字符
        $_SERVER['REQUEST_URI'] = $over . '?x=1';
        $method->invoke(null);
        $content = (string) file_get_contents($this->tmpDir . '/default.log');
        $this->assertStringContainsString('path=' . substr($over, 0, 160) . '... ua_hash=', $content, '超过 160 字符的 path 须截断并标记省略号');
    }

    /**
     * ensureSession() 是无 session 环境下 token 可用性的根：
     * 删除 session_start() 后 getToken 写入的 $_SESSION 不落会话存储。
     * 用子进程观察 session_status() 的真实状态迁移（PHP_SESSION_NONE → ACTIVE）。
     */
    public function testGetTokenStartsSessionWhenNoneActive(): void
    {
        $code = <<<'PHP'
<?php
require APP_ROOT_PLACEHOLDER . '/tests/bootstrap.php';
echo 'before=' . session_status() . ';';
$token = CsrfProtection::getToken();
echo 'after=' . session_status() . ';len=' . strlen($token);
PHP;
        $code = str_replace('APP_ROOT_PLACEHOLDER', var_export(APP_ROOT, true), $code);

        $result = wxc_test_run_php($code);

        $this->assertSame(0, $result['code'], $result['stderr']);
        $this->assertStringContainsString('before=1;', $result['stdout'], '子进程初始应无活动 session');
        $this->assertStringContainsString('after=2;', $result['stdout'], 'getToken 必须启动 session');
        $this->assertStringContainsString('len=64', $result['stdout']);
    }
}

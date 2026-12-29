<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Front / Admin 会话隔离的真实进程测试。
 *
 * 前台子进程走 index.php 当前使用的 SessionBootstrap + config/session.php；
 * 后台子进程在运行时从 admin/index.php 提取实际 session 启动片段执行，
 * 不复制一份会与入口漂移的启动代码。
 *
 * 边界：SID 是 bearer 凭证，文件 session 存储也以 SID 为键；不同 session 名称
 * 只覆盖浏览器分别携带各自 cookie 的正常路径，不证明能改写后台 cookie 或
 * 已持有后台 SID 的攻击者会被名称隔离挡住。
 */
final class AdminSessionIsolationTest extends TestCase
{
    private string $sandbox = '';
    private string $childScript = '';

    public function testFrontAndAdminProcessesGetIndependentSessionNamesAndIds(): void
    {
        try {
            $this->createSandbox();
            $config = require APP_ROOT . '/config/app.php';

            $front = $this->runChild('front');
            $admin = $this->runChild('admin');

            self::assertSame(
                (string) $config['session']['name'],
                $front['name'],
                '前台必须使用 config/app.php 的 session 名称'
            );
            self::assertSame('ADMIN_SESSION', $admin['name'], '后台必须使用 admin/index.php 的实际 session 名称');
            self::assertMatchesRegularExpression('/^[A-Za-z0-9,-]{16,}$/', $front['id']);
            self::assertMatchesRegularExpression('/^[A-Za-z0-9,-]{16,}$/', $admin['id']);
            self::assertNotSame($front['id'], $admin['id'], '前台与后台必须得到不同的 session ID');
        } finally {
            $this->removeSandbox();
        }
    }

    public function testFrontForgeryAndAdminDataStayInTheirOwnSessions(): void
    {
        try {
            $this->createSandbox();

            $front = $this->runChild('front', [
                'OPENID' => 'attacker_openid',
                'admin_logged_in' => true,
                'admin_role' => 'forged-role',
                'admin_username' => 'forged-user',
            ]);
            $admin = $this->runChild('admin', ['admin_marker' => 'admin-only']);

            self::assertTrue($front['data']['admin_logged_in'] ?? null, '前置条件：攻击者已在前台 session 伪造后台标记');

            // 浏览器会把两个 cookie 都带给同域请求；各自只能读到自己的 session。
            $frontRead = $this->runChild('front', [], $front['id'], $admin['id']);
            $adminRead = $this->runChild('admin', [], $front['id'], $admin['id']);

            self::assertSame($front['id'], $frontRead['id'], '前台 session ID 不稳定');
            self::assertSame($admin['id'], $adminRead['id'], '后台 session ID 不稳定');

            self::assertSame('attacker_openid', $frontRead['data']['OPENID'] ?? null);
            self::assertTrue($frontRead['data']['admin_logged_in'] ?? null);
            self::assertSame('forged-role', $frontRead['data']['admin_role'] ?? null);
            self::assertArrayNotHasKey('admin_marker', $frontRead['data'], '后台数据泄漏到前台 session');

            self::assertSame('admin-only', $adminRead['data']['admin_marker'] ?? null);
            self::assertArrayNotHasKey('admin_logged_in', $adminRead['data'], '前台伪造的 admin_logged_in 进入了后台 session');
            self::assertArrayNotHasKey('admin_role', $adminRead['data']);
            self::assertArrayNotHasKey('admin_username', $adminRead['data']);
            self::assertArrayNotHasKey('OPENID', $adminRead['data']);
        } finally {
            $this->removeSandbox();
        }
    }

    private function createSandbox(): void
    {
        $tmpRoot = APP_ROOT . '/tmp';
        if (!is_dir($tmpRoot)) {
            mkdir($tmpRoot, 0755, true);
        }

        $this->sandbox = $tmpRoot . '/admin-session-isolation-' . getmypid() . '-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->sandbox, 0700), '无法创建测试 session 沙箱');

        $this->childScript = $this->sandbox . '/bootstrap.php';
        file_put_contents($this->childScript, <<<'PHP'
<?php
$root = (string) getenv('WXC_ROOT');
$mode = (string) getenv('WXC_MODE');
session_save_path((string) getenv('WXC_SESSION_DIR'));

$config = require $root . '/config/app.php';
$frontSid = (string) getenv('WXC_FRONT_SID');
if ($frontSid !== '') {
    $_COOKIE[(string) ($config['session']['name'] ?? '')] = $frontSid;
}
$adminSid = (string) getenv('WXC_ADMIN_SID');
if ($adminSid !== '') {
    $_COOKIE['ADMIN_SESSION'] = $adminSid;
}

if ($mode === 'front') {
    require $root . '/core/SessionBootstrap.php';
    SessionBootstrap::start($config, require $root . '/config/session.php');
} elseif ($mode === 'admin') {
    $source = (string) file_get_contents($root . '/admin/index.php');
    if (preg_match('/session_name\(\s*\'ADMIN_SESSION\'\s*\);\s.*?session_start\(\);/s', $source, $match) !== 1) {
        fwrite(STDERR, 'admin session bootstrap fragment not found');
        exit(2);
    }
    $isHttps = false;
    eval($match[0]);
} else {
    fwrite(STDERR, 'unknown mode: ' . $mode);
    exit(2);
}

$set = json_decode((string) getenv('WXC_SET'), true);
if (is_array($set)) {
    foreach ($set as $key => $value) {
        $_SESSION[$key] = $value;
    }
}

echo json_encode([
    'name' => session_name(),
    'id' => session_id(),
    'data' => $_SESSION,
], JSON_UNESCAPED_UNICODE);
session_write_close();
PHP
        );
    }

    /**
     * @return array{name: string, id: string, data: array<string, mixed>}
     */
    private function runChild(string $mode, array $data = [], string $frontSid = '', string $adminSid = ''): array
    {
        $env = [
            'WXC_ROOT' => APP_ROOT,
            'WXC_MODE' => $mode,
            'WXC_SESSION_DIR' => $this->sandbox,
            'WXC_SET' => (string) json_encode($data),
        ];
        if ($frontSid !== '') {
            $env['WXC_FRONT_SID'] = $frontSid;
        }
        if ($adminSid !== '') {
            $env['WXC_ADMIN_SID'] = $adminSid;
        }

        $process = proc_open(
            [PHP_BINARY, $this->childScript],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            APP_ROOT,
            $env
        );
        self::assertIsResource($process, '无法启动 session 子进程');

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, "session 子进程 {$mode} 失败: {$stderr}{$stdout}");

        $decoded = json_decode(trim($stdout), true);
        self::assertIsArray($decoded, "session 子进程 {$mode} 输出不是 JSON: {$stdout}{$stderr}");
        self::assertIsString($decoded['name'] ?? null);
        self::assertIsString($decoded['id'] ?? null);
        self::assertIsArray($decoded['data'] ?? null);

        return [
            'name' => $decoded['name'],
            'id' => $decoded['id'],
            'data' => $decoded['data'],
        ];
    }

    private function removeSandbox(): void
    {
        if ($this->sandbox === '' || !is_dir($this->sandbox)) {
            return;
        }
        foreach (glob($this->sandbox . '/*') ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            } elseif (is_dir($file)) {
                @rmdir($file);
            }
        }
        @rmdir($this->sandbox);
        $this->sandbox = '';
        $this->childScript = '';
    }
}

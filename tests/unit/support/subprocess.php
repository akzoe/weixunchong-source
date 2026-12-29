<?php

declare(strict_types=1);

/**
 * 子进程 runner：CsrfProtection::verifyOrDie() 命中失败分支时 exit()，
 * 无法在 PHPUnit 进程内观察。本 helper 把一段 PHP 代码写进临时文件，
 * 用 CLI `php` 单独执行并回传 stdout/stderr/exit code。
 * 覆盖率进程可能是 phpdbg；子进程必须走真正的 php，否则会停在 phpdbg prompt。
 *
 * @return array{stdout:string,stderr:string,code:int}
 */
function wxc_test_php_cli(): string
{
    $cli = PHP_BINDIR . '/php';
    if (is_file($cli) && is_executable($cli)) {
        return $cli;
    }
    if (is_string(PHP_BINARY) && PHP_BINARY !== '' && stripos(PHP_BINARY, 'phpdbg') === false) {
        return PHP_BINARY;
    }
    return $cli !== '' ? $cli : PHP_BINARY;
}

function wxc_test_run_php(string $code): array
{
    $file = tempnam(sys_get_temp_dir(), 'wxc_sub_') . '.php';
    file_put_contents($file, $code);

    $process = proc_open(
        [wxc_test_php_cli(), $file],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        @unlink($file);
        return ['stdout' => '', 'stderr' => 'proc_open failed', 'code' => -1];
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    @unlink($file);

    return ['stdout' => $stdout, 'stderr' => $stderr, 'code' => $code];
}

/**
 * 在子进程里直接调用控制器方法：注入 fake DB / 会话 / POST 环境后
 * 执行 $call 表达式；若未 exit 则输出 'NO-DIE:' 标记。
 * $extra 可追加会话/请求上下文（如 $_SESSION['OPENID']）。
 *
 * @param string $controllerPath 相对 APP_ROOT 的控制器文件
 * @param string $call           形如 "(new OrderController(new Request()))->syncStatus()"
 */
function wxc_test_controller_subprocess(string $controllerPath, string $call, string $extra = ''): array
{
    $root = var_export(APP_ROOT, true);
    $supportDir = var_export(dirname(__FILE__), true);
    $code = <<<PHP
<?php
require {$root} . '/tests/bootstrap.php';
require_once {$supportDir} . '/RecordingFakeDatabase.php';
\$wxcFake = new RecordingFakeDatabase(['username' => '管', 'admin_role' => ''], []);
\$wxcDb = new ReflectionProperty(Database::class, 'instance');
\$wxcDb->setAccessible(true);
\$wxcDb->setValue(null, \$wxcFake);
\$wxcAuth = new ReflectionProperty(Auth::class, 'db');
\$wxcAuth->setAccessible(true);
\$wxcAuth->setValue(null, \$wxcFake);
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['REQUEST_URI'] = '/app/x';
\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
\$_SERVER['HTTP_HOST'] = 'localhost';
\$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
{$extra}
require_once {$root} . '/{$controllerPath}';
\$wxcResponse = {$call};
echo 'NO-DIE:' . get_class(\$wxcResponse);
PHP;

    return wxc_test_run_php($code);
}

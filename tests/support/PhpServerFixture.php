<?php
declare(strict_types=1);

/**
 * php -S fixture 就绪探测：校验约定 ping 正文，失败时附 stderr 尾部。
 */
final class PhpServerFixture
{
    public static function wait(string $url, string $token, string $stderrPath = '', float $timeoutSeconds = 8.0): string
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $ctx = stream_context_create(['http' => [
            'timeout' => 0.2,
            'ignore_errors' => true,
        ]]);
        while (microtime(true) < $deadline) {
            $body = @file_get_contents($url, false, $ctx);
            if (is_string($body) && trim($body) === $token) {
                return '';
            }
            usleep(20000);
        }

        $tail = '';
        if ($stderrPath !== '' && is_file($stderrPath)) {
            $raw = (string) file_get_contents($stderrPath);
            $tail = substr($raw, -2000);
        }

        return 'php -S fixture 未就绪或响应不是约定 ping token'
            . ' url=' . $url
            . ' expected=' . $token
            . ($tail !== '' ? "\nstderr tail:\n" . $tail : "\n(no stderr file)");
    }
}

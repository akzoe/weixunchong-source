<?php

use PHPUnit\Framework\TestCase;

/**
 * nginx rewrite 站内跳转协议守卫。
 *
 * 背景：weixin legacy 入口的 `return 302 /app/login/...`
 * 用相对 URI，nginx 拼出 `http://` 绝对地址；会话 cookie 带 Secure 标志
 * 不随 HTTP 请求发送，微信 OAuth 回跳后 session/challenge 丢失
 * （missing_challenge），JSAPI 支付授权必败。站点强制 HTTPS，所有站内
 * return 301/302/307/308 必须显式 `https://$host` 保持协议一致（同 dashboard 301 块）。
 */
final class NginxRedirectSchemeContractTest extends TestCase
{
    public function testHomeCanonicalRedirectsKeepTheQueryAndRespectTlsOffload(): void
    {
        $conf = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx-rewrite.conf');
        $rules = preg_replace('/\s+/', ' ', $conf);
        $redirect = 'return 308 https://$host/app/$is_args$args;';
        self::assertStringContainsString('location = /app { ' . $redirect . ' }', $rules);
        self::assertStringContainsString(
            'location = /app/ { set $app_entry_protocols "$scheme:$http_x_forwarded_proto"; if ($app_entry_protocols ~ "^http:(http)?$") { '
            . $redirect . ' } }',
            $rules
        );
    }

    public function testAllInternalReturnRedirectsUseExplicitHttpsHost(): void
    {
        $conf = dirname(__DIR__, 2) . '/deploy/nginx-rewrite.conf';
        $this->assertFileExists($conf);

        $offenders = [];
        foreach (file($conf, FILE_IGNORE_NEW_LINES) as $lineNo => $line) {
            if (!preg_match('/return\s+30[1278]\s+(\S+)/', $line, $m)) {
                continue;
            }
            $target = rtrim($m[1], ';');
            if (strpos($target, 'https://$host') !== 0) {
                $offenders[] = sprintf('L%d: %s', $lineNo + 1, trim($line));
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "nginx 站内 return 301/302/307/308 必须显式 https://\$host（Secure cookie 在 http 跳转后丢失，OAuth 回跳会 missing_challenge）:\n"
                . implode("\n", $offenders)
        );
    }
}

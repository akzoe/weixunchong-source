<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/HttpErrorRecovery/ServerErrorRecovery.php';

/**
 * 浏览器 HTML 500 恢复必须覆盖用户可提交的 POST，不能掉进「回首页、不知道提交到哪」。
 * 支付回调与 JSON upload/api 不是这张 HTML 恢复表的服务对象。
 */
final class ServerErrorRecoveryRouteGuardTest extends TestCase
{
    /** @var string[] */
    private const NOTIFY_HANDLERS = [
        'PaymentNotify@notifyWechat',
        'PaymentNotify@notifyAlipay',
        'PaymentNotify@notifyWechatRefund',
        'PaymentNotify@notifyAlipayRefund',
    ];

    public function testBrowserPostRoutesHaveSpecificRecoveryNotGenericHome(): void
    {
        $generic = ServerErrorRecovery::forRequest('POST', '/app/unmapped-write-surface');
        self::assertSame('/app/', $generic['url']);
        self::assertSame('无法确认刚才提交到了哪一步。', $generic['hint']);

        $violations = [];
        foreach ($this->collectPostRoutes() as $route) {
            if (in_array($route['handler'], self::NOTIFY_HANDLERS, true)) {
                continue;
            }
            if ($this->isJsonMachinePath($route['path'])) {
                continue;
            }
            $uri = $this->exampleUri($route['path']);
            $recovery = ServerErrorRecovery::forRequest('POST', $uri);
            if ($recovery['hint'] === $generic['hint'] && $recovery['url'] === $generic['url'] && $recovery['label'] === $generic['label']) {
                $violations[] = $route['path'] . ' → ' . $route['handler'] . ' POST 500 仍用泛化回首页（' . $uri . '）';
            }
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    /**
     * @return list<array{path:string,handler:string}>
     */
    private function collectPostRoutes(): array
    {
        $out = [];
        $dir = APP_ROOT . '/config/routes';
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            if (preg_match_all(
                "/\\\$router->(post|any)\(\s*['\"]([^'\"]+)['\"]\s*,\s*['\"]([^'\"]+)['\"]/",
                $src,
                $matches,
                PREG_SET_ORDER
            )) {
                foreach ($matches as $hit) {
                    $out[] = ['path' => $hit[2], 'handler' => $hit[3]];
                }
            }
        }
        self::assertNotEmpty($out);
        return $out;
    }

    private function isJsonMachinePath(string $path): bool
    {
        return strpos($path, '/api/') === 0 || strpos($path, '/upload/') === 0;
    }

    private function exampleUri(string $path): string
    {
        $token = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $concrete = preg_replace(
            '/\{[A-Za-z_][A-Za-z0-9_]*:[^}]*\{[^}]*\}[^}]*\}/',
            $token,
            $path
        );
        $concrete = preg_replace(
            '/\{[A-Za-z_][A-Za-z0-9_]*(?::[^}]+)?\}/',
            $token,
            (string) $concrete
        );
        return '/app' . $concrete;
    }
}

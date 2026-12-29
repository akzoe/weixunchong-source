<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * dev 路由兼容重定向契约（#440 / #437-S3）。
 *
 * 三方同源钉住：deploy/nginx-rewrite.conf 的每条 `return 301/302`（示例规则）
 *   ⇄ tools/dev-redirects.php（单一声明表，dev 路由与本测试共同消费）
 *   ⇄ sitemap.html「17 · 兼容、301/302 与 410 附录」的导航行。
 * 任一处新增/变更兼容重定向而另一侧未同步，本测试即失败。
 *
 * 行为断言起真 `php -S` + php-dev-router 走 HTTP：CLI SAPI 下 header() 是空操作、
 * headers_list() 恒空，只有 cli-server 才能观测 status + Location。
 * POST /app/user/delete 与 /app/dashboardx 会穿到 index.php 应用层——断言仅要求
 * 「未发出兼容 301/302」，不依赖应用可用性（无 env/DB 时 4xx/5xx 同样成立）。
 */
final class DevRouterRedirectContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    private static string $tmpDir = '';
    /** @var resource|null */
    private static $serverProc = null;
    /** @var array<int,resource> */
    private static array $serverPipes = [];
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        self::$tmpDir = sys_get_temp_dir() . '/wxc_devredir_' . bin2hex(random_bytes(4));
        mkdir(self::$tmpDir, 0755, true);

        // 内核分配空闲端口（同 WxpreviewEndpointCoverageTest），避免撞陈旧 server。
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr(strrchr($address, ':'), 1);

        self::$serverProc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', APP_ROOT, APP_ROOT . '/tools/php-dev-router.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', self::$tmpDir . '/srv-out.log', 'a'],
                2 => ['file', self::$tmpDir . '/srv-err.log', 'a'],
            ],
            $pipes,
            APP_ROOT,
            [
                // HOME 钉到 tmp：穿透进 index.php 的请求不得解析到本机 ~/.config 真实配置。
                'PATH' => (string) getenv('PATH'),
                'HOME' => self::$tmpDir,
            ]
        );
        self::assertIsResource(self::$serverProc, 'php -S php-dev-router 启动失败');
        self::$serverPipes = $pipes;

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . self::$port . '/?__ping',
            'php-dev-router',
            self::$tmpDir . '/srv-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        self::$serverPipes = [];
        if (is_resource(self::$serverProc)) {
            proc_terminate(self::$serverProc);
            proc_close(self::$serverProc);
            self::$serverProc = null;
        }
        foreach (glob(self::$tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir(self::$tmpDir)) {
            @rmdir(self::$tmpDir);
        }
        parent::tearDownAfterClass();
    }

    // ------------------------------------------------------------------
    // 表形态：字段齐全、pattern 可编译且与声明路径自洽
    // ------------------------------------------------------------------

    public function testDevRedirectTableRowsAreWellFormed(): void
    {
        $rows = $this->devRedirects();
        self::assertNotEmpty($rows, 'tools/dev-redirects.php 不得为空表');

        foreach ($rows as $i => $row) {
            foreach (['match', 'path', 'pattern', 'method', 'status', 'target', 'suffix_group', 'preserve_query'] as $key) {
                self::assertArrayHasKey($key, $row, "dev 重定向表第 {$i} 行缺 {$key}");
            }
            self::assertContains($row['match'], ['exact', 'prefix', 'regex'], "第 {$i} 行 match");
            self::assertContains($row['status'], [301, 302], "第 {$i} 行 status 只允许 301/302 兼容跳转");
            self::assertNotFalse(@preg_match($row['pattern'], ''), "第 {$i} 行 pattern 必须可编译");
            self::assertIsBool($row['preserve_query'], "第 {$i} 行 preserve_query");
            self::assertTrue(
                $row['method'] === null || is_string($row['method']),
                "第 {$i} 行 method 只允许 null（任意方法）或方法名"
            );
            if ($row['match'] === 'exact') {
                self::assertSame(
                    1,
                    preg_match($row['pattern'], $row['path']),
                    "第 {$i} 行 exact 的 pattern 必须命中自身 path"
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // 同源钉住 ①：nginx-rewrite.conf ⇄ dev 表（双向，集合等价）
    // ------------------------------------------------------------------

    public function testDevTableCoversEveryNginxCompatRedirect(): void
    {
        $nginx = $this->nginxCompatRedirects();
        self::assertNotEmpty(
            $nginx,
            'deploy/nginx-rewrite.conf 未解析到任何 return 301/302——解析器与配置形态脱节'
        );

        $dev = array_map([$this, 'canonicalRedirect'], $this->devRedirects());
        self::assertNotEmpty($dev);

        self::assertEqualsCanonicalizing(
            $nginx,
            $dev,
            'tools/dev-redirects.php 必须与 deploy/nginx-rewrite.conf 的 return 301/302 逐条等价：'
                . 'nginx 新增兼容重定向而 dev 表未同步、或 dev 表多出无 nginx 依据的条目，均应失败'
        );
    }

    // ------------------------------------------------------------------
    // 同源钉住 ②：sitemap「17 · 兼容」⇄ dev 表（每条导航行须被表覆盖）
    // ------------------------------------------------------------------

    public function testDevTableCoversSitemapCompatSection(): void
    {
        $html = (string) file_get_contents(self::REPO_ROOT . '/sitemap.html');
        $start = strpos($html, 'id="sitemap-17"');
        self::assertIsInt($start, 'sitemap.html 缺「17 · 兼容」节');
        $end = strpos($html, '</section>', $start);
        self::assertIsInt($end);
        $section = substr($html, $start, $end - $start);

        preg_match_all(
            '#<a[^>]+href="([^"]+)"[^>]*>\s*<span[^>]*>\s*(30[12])\s+([^<]+?)\s*</span>\s*<span[^>]*>\s*→\s*([^<]+?)\s*</span>#',
            $section,
            $rows,
            PREG_SET_ORDER
        );
        self::assertNotEmpty($rows, 'sitemap「17 · 兼容」未解析到任何 301/302 导航行');

        $dev = $this->devRedirects();
        foreach ($rows as $row) {
            [, $href, $status, $declared, $target] = $row;
            $covered = false;
            foreach ($dev as $entry) {
                if (preg_match($entry['pattern'], $href) !== 1 || $entry['status'] !== (int) $status) {
                    continue;
                }
                if (substr($target, -2) === '/*') {
                    // 「→ /app/admin/*」= target + 任意后缀：要求 dev 行声明后缀透传
                    $covered = $entry['suffix_group'] !== null
                        && $entry['target'] === substr($target, 0, -2);
                } else {
                    $covered = $entry['target'] === $target;
                }
                if ($covered) {
                    break;
                }
            }
            self::assertTrue(
                $covered,
                sprintf('sitemap §17 宣称的 %s %s → %s 未被 dev 重定向表覆盖', $status, $declared, $target)
            );
        }
    }

    // ------------------------------------------------------------------
    // 行为：php -S + php-dev-router 真实 HTTP，status + Location 全对等

    // ------------------------------------------------------------------

    /**
     * @dataProvider compatRedirectProvider
     */
    public function testDevRouterEmitsNginxEquivalentRedirect(string $uri, int $status, string $location): void
    {
        $res = $this->httpRequest($uri);

        self::assertSame($status, $res['status'], $uri);
        self::assertSame($location, $this->locationHeader($res['headers']), $uri);
    }

    /** @return array<string,array{0:string,1:int,2:string}> */
    public static function compatRedirectProvider(): array
    {
        return [
            'GET /app/user/delete' => ['/app/user/delete', 301, '/app/user#delete-section'],
            'user/delete 丢弃 query（nginx 该条无 $is_args$args）' => ['/app/user/delete?from=nav', 301, '/app/user#delete-section'],
            'GET /app/dashboard' => ['/app/dashboard', 301, '/app/admin'],
            'GET /app/dashboard/ 保留尾斜杠' => ['/app/dashboard/', 301, '/app/admin/'],
            'dashboard 深层路径 + query' => ['/app/dashboard/orders?page=2&tab=a', 301, '/app/admin/orders?page=2&tab=a'],
            'GET weixin/index.php' => ['/app/controllers/weixin/index.php', 302, '/app/login'],
            'weixin/index.php + query' => ['/app/controllers/weixin/index.php?from=menu', 302, '/app/login?from=menu'],
            'GET weixin/login.php' => ['/app/controllers/weixin/login.php', 302, '/app/login/start'],
            'weixin/login.php 原始 query 不二次编码' => ['/app/controllers/weixin/login.php?next=%2Fapp%2Fuser', 302, '/app/login/start?next=%2Fapp%2Fuser'],
            'GET weixin/callback.php + query' => ['/app/controllers/weixin/callback.php?code=abc&state=s1', 302, '/app/login/callback?code=abc&state=s1'],
        ];
    }

    /**
     * 非 GET 方法不得触发 /app/user/delete 兼容 301——nginx `if ($request_method = GET)`
     * 之外的方法落入 rewrite 进 PHP 应用。应用不可用时的
     * 4xx/5xx 同样满足「未发出兼容重定向」。
     */
    public function testNonGetUserDeleteFallsThroughToPhpApp(): void
    {
        foreach (['POST', 'HEAD'] as $method) {
            $res = $this->httpRequest('/app/user/delete', $method);
            self::assertNotSame(301, $res['status'], $method . ' /app/user/delete 不得触发兼容 301');
            self::assertStringNotContainsString(
                'delete-section',
                $this->locationHeader($res['headers']),
                $method . ' /app/user/delete 不得重定向到 #delete-section'
            );
        }
    }

    /** weixin 三条 nginx location = 无方法条件：POST 同样 302。 */
    public function testWeixinRedirectAppliesToEveryMethod(): void
    {
        $res = $this->httpRequest('/app/controllers/weixin/login.php?x=1', 'POST');
        self::assertSame(302, $res['status']);
        self::assertSame('/app/login/start?x=1', $this->locationHeader($res['headers']));
    }

    /** ^/app/dashboard(/.*)?$ 段边界：/app/dashboardx 不命中，落进 PHP 应用。 */
    public function testDashboardRedirectKeepsSegmentBoundary(): void
    {
        $res = $this->httpRequest('/app/dashboardx');
        self::assertNotSame(301, $res['status']);
        self::assertStringNotContainsString('/app/adminx', $this->locationHeader($res['headers']));
    }

    /**
     * controllers/weixin/*.php 是仓库真实文件：重定向必须先于一切文件/应用透传命中
     * （nginx `location =` 遮蔽语义）。上游安全 deny（../、密钥文件名）保持在表之前。
     */
    public function testRedirectTableShadowsRealWeixinFilesBeforeAnyPassthrough(): void
    {
        foreach (['index.php', 'login.php', 'callback.php'] as $file) {
            self::assertFileExists(
                self::REPO_ROOT . '/controllers/weixin/' . $file,
                $file . ' 应作为真实文件被重定向表遮蔽（nginx location = 同款语义）'
            );
        }

        $router = (string) file_get_contents(self::REPO_ROOT . '/tools/php-dev-router.php');
        $tableAt = strpos($router, 'dev-redirects.php');
        self::assertIsInt($tableAt, 'dev router 必须消费 tools/dev-redirects.php 单一声明表');

        $firstPassthrough = strpos($router, "'/app/upload/h5'");
        self::assertIsInt($firstPassthrough);
        self::assertLessThan(
            $firstPassthrough,
            $tableAt,
            '重定向表必须位于所有 real-file/应用透传分支之前（weixin 真实文件遮蔽语义）'
        );

        $traversalDeny = strpos($router, '(?:^|/)\\.\\.');
        self::assertIsInt($traversalDeny);
        self::assertLessThan($tableAt, $traversalDeny, '路径穿越/密钥 deny 必须保持在重定向表之前');
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function devRedirects(): array
    {
        $file = self::REPO_ROOT . '/tools/dev-redirects.php';
        self::assertFileExists($file, 'tools/dev-redirects.php 单一声明表必须存在');
        $table = require $file;
        self::assertIsArray($table, 'tools/dev-redirects.php 必须 return 数组');
        return $table;
    }

    /**
     * dev 表行 → 与 nginx 归一化条目同形的规范键集（pattern 是 dev 执行细节，不进等价集）。
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function canonicalRedirect(array $row): array
    {
        return [
            'match' => $row['match'],
            'path' => $row['path'],
            'method' => $row['method'],
            'status' => $row['status'],
            'target' => $row['target'],
            'suffix_group' => $row['suffix_group'],
            'preserve_query' => $row['preserve_query'],
        ];
    }

    /**
     * 从 deploy/nginx-rewrite.conf 解析全部 `return 301/302` 及其 location/if 上下文，
     * 归一化为与 dev 表相同的七元组。新增任何 return 30x 都会被枚举进来——这正是
     * 「nginx 新增而 dev 未同步 → 失败」的漂移检测面。
     *
     * @return array<int,array<string,mixed>>
     */
    private function nginxCompatRedirects(): array
    {
        $conf = (string) file_get_contents(self::REPO_ROOT . '/deploy/nginx-rewrite.conf');
        // nginx 词法：# 仅在 token 起始（行首或空白后）开启注释；token 内的 #
        // 是字面量（/app/user#delete-section 必须保留，不得按行注释截断）。
        $conf = (string) preg_replace('/(^|\s)#[^\n]*/m', '$1', $conf);

        $entries = [];
        $stack = [];
        $buffer = '';
        foreach ($this->nginxTokens($conf) as $token) {
            if ($token === '{') {
                $stack[] = trim($buffer);
                $buffer = '';
            } elseif ($token === '}') {
                array_pop($stack);
                $buffer = '';
            } elseif ($token === ';') {
                $statement = trim($buffer);
                $buffer = '';
                if (preg_match('/^return\s+(30[12])\s+(\S+)$/', $statement, $m) === 1) {
                    $entries[] = $this->normalizeNginxRedirect((int) $m[1], $m[2], $stack);
                }
            } else {
                $buffer .= ' ' . $token;
            }
        }

        return $entries;
    }

    /**
     * 按 { } ; 切 token；双引号内不切（location ~ "..." 的正则可能含 {n} 等量词花括号）。
     *
     * @return array<int,string>
     */
    private function nginxTokens(string $conf): array
    {
        $tokens = [];
        $current = '';
        $inQuote = false;
        $length = strlen($conf);
        for ($i = 0; $i < $length; $i++) {
            $c = $conf[$i];
            if ($c === '"') {
                $inQuote = !$inQuote;
                $current .= $c;
                continue;
            }
            if (!$inQuote && ($c === '{' || $c === '}' || $c === ';')) {
                if (trim($current) !== '') {
                    $tokens[] = $current;
                }
                $tokens[] = $c;
                $current = '';
                continue;
            }
            $current .= $c;
        }
        if (trim($current) !== '') {
            $tokens[] = $current;
        }
        return $tokens;
    }

    /**
     * @param array<int,string> $context 语句的块上下文栈（外层 → 内层）
     * @return array<string,mixed>
     */
    private function normalizeNginxRedirect(int $status, string $rawTarget, array $context): array
    {
        $modifier = '';
        $path = '';
        $method = null;
        foreach (array_reverse($context) as $frame) {
            if ($path === '' && preg_match('/^location\s*(=|~\*?|\^~)?\s*(?:"([^"]+)"|(\S+))\s*$/', trim($frame), $lm) === 1) {
                $modifier = $lm[1];
                $path = $lm[2] !== '' ? $lm[2] : $lm[3];
            }
            if ($method === null && preg_match('/\$request_method\s*=\s*([A-Z]+)/', $frame, $mm) === 1) {
                $method = $mm[1];
            }
        }

        // https://$host/app/admin$1$is_args$args
        //   → target=/app/admin、suffix_group=1、preserve_query=true
        // https://$host/app/user#delete-section（无 $is_args$args）
        //   → target=/app/user#delete-section、preserve_query=false
        $target = $rawTarget;
        $preserveQuery = false;
        $suffixGroup = null;
        if (strpos($target, 'https://$host') === 0) {
            $target = substr($target, strlen('https://$host'));
        }
        if (substr($target, -strlen('$is_args$args')) === '$is_args$args') {
            $preserveQuery = true;
            $target = substr($target, 0, -strlen('$is_args$args'));
        }
        if (preg_match('/\$(\d+)$/', $target, $sm) === 1) {
            $suffixGroup = (int) $sm[1];
            $target = substr($target, 0, -strlen($sm[0]));
        }

        return [
            'match' => $modifier === '=' ? 'exact' : (strpos($modifier, '~') === 0 ? 'regex' : 'prefix'),
            'path' => $path,
            'method' => $method,
            'status' => $status,
            'target' => $target,
            'suffix_group' => $suffixGroup,
            'preserve_query' => $preserveQuery,
        ];
    }

    /** @return array{status:int,headers:array<int,string>,body:string} */
    private function httpRequest(string $path, string $method = 'GET'): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ]]);
        $body = @file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $ctx);
        $headers = $http_response_header ?? [];
        $status = 0;
        if (isset($headers[0]) && preg_match('#HTTP/\S+\s+(\d{3})#', $headers[0], $m) === 1) {
            $status = (int) $m[1];
        }
        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }

    /** @param array<int,string> $headers */
    private function locationHeader(array $headers): string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'Location:') === 0) {
                return trim(substr($h, 9));
            }
        }
        return '';
    }
}

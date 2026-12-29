<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * PHP 7.4.33 兼容契约闸 —— 全部 git 受控 .php 禁止出现 PHP 8-only 符号。
 *
 * 背景（事故链）：宿主 PHPUnit 跑在 PHP 8.x，`str_contains` 等调用照样通过；
 * `ci-php74-syntax` 只对 .deployignore 之外的部署负载跑 `php -l`（查语法、
 * 不查函数存在性，且 tests/tools 不在负载内）；phpstan `phpVersion: 70433`
 * 但 paths 只覆盖 core/controllers/admin。三层均静默时本测试兜底。
 *
 * 扫描方式：token_get_all 将注释/字符串/inline HTML 等长置空（保留换行，
 * 行列号稳定），禁样在字面量与注释里不误报——views 内嵌 JS 的 catch (e)、
 * HTML readonly 属性、断言样例串天然免疫。token 层标记 T_MATCH/T_ENUM/
 * T_READONLY/T_ATTRIBUTE/T_NULLSAFE_OBJECT_OPERATOR；正则层补函数调用
 * 与其余语法构造（命名参数、构造器提升、联合类型、非捕获 catch、
 * `=> throw`、`new (`、一等可调用 `(...)`）。
 *
 * 双 tokenizer 兼容：测试运行在 PHP 7.4.33（tools/php74-exec.sh，local 或
 * docker）。7.4 下 T_MATCH/T_ENUM/#[ 等 token 不存在，正则层兜底全部禁样；
 * `#[` 在 7.4 下词法为注释，以「注释以 `#[` 开头」补识别；8.x 下为
 * T_ATTRIBUTE token 并同时被 `#\[` 正则命中。
 */
final class Php74CompatContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    /** @var string[] 仅 PHP 8+ 存在的函数（调用形态禁用） */
    private const PHP8_ONLY_FUNCTIONS = [
        'str_contains', 'str_starts_with', 'str_ends_with',
        'get_debug_type', 'fdiv',
        'array_is_list', 'enum_exists', 'json_validate',
        'array_find', 'array_find_key', 'array_any', 'array_all',
    ];

    /**
     * 禁样一处定义：token = PHP 8 tokenizer 常量名（7.4 tokenizer 下不存在，
     * 由同条 regex 兜底）；scan = 目标代码变体 code|nameMasked|throwMasked。
     * PHP 关键字/函数名大小写不敏感，关键字类 regex 一律带 /i。
     *
     * @return array<string, array{token:?string,regex:string,scan:string}>
     */
    private static function bannedConstructs(): array
    {
        return [
            'PHP 8-only 函数调用' => [
                'token' => null,
                'regex' => '/(?<!->)(?<!::)(?<!\\\\)\b(' . implode('|', self::PHP8_ONLY_FUNCTIONS) . ')\s*\(/i',
                'scan' => 'code',
            ],
            'match 表达式 (PHP >= 8.0)' => [
                'token' => 'T_MATCH',
                'regex' => '/(?<!->)(?<!::)\bmatch\s*\(/i',
                'scan' => 'nameMasked',
            ],
            'enum 声明 (PHP >= 8.1)' => [
                'token' => 'T_ENUM',
                'regex' => '/\benum\s+[A-Za-z_]/i',
                'scan' => 'nameMasked',
            ],
            'readonly 修饰 (PHP >= 8.1)' => [
                'token' => 'T_READONLY',
                'regex' => '/\b(?:public|protected|private|readonly)\s+readonly\b|\breadonly\s+class\b|\breadonly\s+\$/i',
                'scan' => 'nameMasked',
            ],
            '#[ 属性 (PHP >= 8.0)' => [
                'token' => 'T_ATTRIBUTE',
                'regex' => '/#\[/',
                'scan' => 'code',
            ],
            '?-> nullsafe (PHP >= 8.0)' => [
                'token' => 'T_NULLSAFE_OBJECT_OPERATOR',
                'regex' => '/\?->/',
                'scan' => 'code',
            ],
            '命名参数 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/[(,]\s*[A-Za-z_]\w*:\s*[^:=>]/',
                'scan' => 'code',
            ],
            '构造器提升 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/__construct\s*\([^;{]*?\b(?:public|protected|private|readonly)\s+(?:readonly\s+)?[\w\\\\|&?]*\s*\$/i',
                'scan' => 'code',
            ],
            '联合类型参数 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/\bfunction\s*\w*\s*\([^;{]*\w+\s*\|\s*\??\w+\s*\$/i',
                'scan' => 'code',
            ],
            '联合类型返回 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/\)\s*:\s*\??[\w\\\\]+\s*\|\s*[\w\\\\]+/',
                'scan' => 'code',
            ],
            '联合/交叉类型属性 (PHP >= 8.0/8.1)' => [
                'token' => null,
                'regex' => '/\b(?:public|protected|private|var|static|readonly)\s+[\w\\\\?]*\w+\s*[|&]\s*[\w\\\\]+\s+\$/i',
                'scan' => 'code',
            ],
            '交叉类型 (PHP >= 8.1)' => [
                'token' => null,
                'regex' => '/[(,]\s*\w+\s*&\s*\w+\s*\$/i',
                'scan' => 'code',
            ],
            'mixed|never|static 形参 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/\bfunction\s*\w*\s*\([^;{]*\b(?:mixed|never|static)\s+\$/i',
                'scan' => 'code',
            ],
            'mixed|never|static 返回 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/\)\s*:\s*(?:mixed|never|static)\b/i',
                'scan' => 'code',
            ],
            '非捕获 catch (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/\bcatch\s*\([^)$]*\)/i',
                'scan' => 'code',
            ],
            'new (expr) 动态实例化 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/\bnew\s*\(/i',
                'scan' => 'code',
            ],
            '一等可调用 (PHP >= 8.1)' => [
                'token' => null,
                'regex' => '/\b\w++\s*\(\s*\.\.\.\s*\)/',
                'scan' => 'code',
            ],
            // throw 表达式：表达式位 throw 前必跟表达式运算符/定界符；
            // 语句位 throw 前是 { } ; ) 或行首。`:` 排除 `::`（静态调用 throw 方法名
            // 是 7.4 合法软保留词位）；`?`/`??`/`|`/`&`/`,`/`(`/`=`/`[`/`!`/`=>` 覆盖真实表达式位。
            'throw 表达式 (PHP >= 8.0)' => [
                'token' => null,
                'regex' => '/(?:=>|\?\??|\|+|&+|(?<!:):|[,(=\[!])\s*throw\b/i',
                'scan' => 'throwMasked',
            ],
        ];
    }

    /**
     * 扫描一段 PHP 源，返回违规列表（每项 [行号, 描述]）。
     * 注释/字符串/inline HTML 不参与匹配。
     *
     * @return list<array{0:int,1:string}>
     */
    private static function violationsIn(string $source): array
    {
        $hits = [];
        $constructs = self::bannedConstructs();
        $bannedTokens = [];
        foreach ($constructs as $reason => $c) {
            if ($c['token'] !== null && defined($c['token'])) {
                $bannedTokens[constant($c['token'])] = $reason;
            }
        }
        $blank = [
            T_COMMENT => true,
            T_DOC_COMMENT => true,
            T_CONSTANT_ENCAPSED_STRING => true,
            T_ENCAPSED_AND_WHITESPACE => true,
            T_INLINE_HTML => true,
        ];

        $code = '';
        $offset = 0;
        foreach (token_get_all($source) as $tok) {
            if (is_string($tok)) {
                $code .= $tok;
                $offset += strlen($tok);
                continue;
            }
            [$id, $text] = $tok;
            if (isset($bannedTokens[$id])) {
                $methodName = token_name($id) === 'T_MATCH'
                    && preg_match('/(?:\bfunction\s+&?|::|->)\s*$/i', $code) === 1;
                if (!$methodName) {
                    $hits[$offset] = $bannedTokens[$id];
                }
            }
            // PHP 7.4 tokenizer 下 `#[` 是注释（吞至行尾）——注释文本以 `#[` 开头即属性
            if (($id === T_COMMENT || $id === T_DOC_COMMENT) && strncmp($text, '#[', 2) === 0) {
                $hits[$offset] = '#[ 属性 (PHP >= 8.0)';
            }
            $code .= isset($blank[$id]) ? (string) preg_replace('/[^\n]/', ' ', $text) : $text;
            $offset += strlen($text);
        }

        // throw 表达式：`case 1: throw`/`default: throw` 是 7.4 合法形态，先置空标签再扫
        $codeForThrow = (string) preg_replace('/\b(?:case\b[^:;]*|default)\s*:/', ' ', $code);
        // match/enum/readonly 是软保留词：function 声明位（public function match）
        // 在 7.4 合法。声明名掩为等长空格（保留空白与换行，偏移不漂移）再跑三个模式。
        $codeMaskedNames = (string) preg_replace_callback(
            '/\bfunction(\s+&?)(\w+)(\s*(?=\())/i',
            static function (array $m): string {
                return 'function' . $m[1] . str_repeat(' ', strlen($m[2])) . $m[3];
            },
            $code
        );
        $targets = [
            'code' => $code,
            'nameMasked' => $codeMaskedNames,
            'throwMasked' => $codeForThrow,
        ];
        foreach ($constructs as $reason => $c) {
            if (preg_match_all($c['regex'], $targets[$c['scan']], $m, PREG_OFFSET_CAPTURE) === false) {
                self::fail($reason . ' 扫描失败，PCRE 错误码 ' . preg_last_error());
            }
            foreach ($m[0] as [$text, $at]) {
                $hits[$at] = $reason;
            }
        }

        $violations = [];
        foreach ($hits as $at => $reason) {
            $violations[] = [substr_count($code, "\n", 0, $at) + 1, $reason];
        }
        usort($violations, static function (array $a, array $b): int {
            return $a[0] <=> $b[0];
        });
        return $violations;
    }

    /**
     * @return list<string> 受控 .php 相对路径。
     * 首选 `git ls-files`（受控集天然排除 vendor/未跟踪）；worktree 经 Docker
     * 挂载时 .git 指针失效，退化为排除集目录扫描兜底。
     */
    private static function trackedPhpFiles(): array
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root, 'REPO_ROOT 解析失败');

        $out = (string) shell_exec(
            'git -c safe.directory=' . escapeshellarg('*')
            . ' -C ' . escapeshellarg($root)
            . ' ls-files -- "*.php" 2>/dev/null'
        );
        $files = array_values(array_filter(explode("\n", trim($out))));
        if ($files !== []) {
            return $files;
        }

        // 兜底仅排除非源码目录（运行时产物/依赖/缓存/私密）；.cursor/.github/.claude
        // 等 agent 目录可能含受控源码（如 .cursor/skills），不豁免。
        $skip = [
            '.git' => true, 'vendor' => true, 'node_modules' => true,
            'tmp' => true, 'logs' => true, 'upload' => true, 'rate_limit' => true,
            'ops' => true, 'coverage' => true,
            '.phpunit.cache' => true, '.deptrac.cache' => true,
            '.codebase-memory' => true, '.codegraph' => true,
            '.hermes' => true, '.idea' => true, '.vscode' => true,
        ];
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                static function ($entry) use ($skip): bool {
                    return !($entry->isDir() && isset($skip[$entry->getFilename()]));
                }
            )
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = substr($entry->getPathname(), strlen($root) + 1);
            }
        }
        sort($files, SORT_STRING);
        return $files;
    }

    public function testTrackedPhpFilesContainNoPhp8OnlyConstructs(): void
    {
        $files = self::trackedPhpFiles();
        self::assertGreaterThan(200, count($files), '受控 .php 扫描集异常为空');

        $report = [];
        $unreadable = [];
        foreach ($files as $rel) {
            $source = file_get_contents(self::REPO_ROOT . '/' . $rel);
            if ($source === false) {
                $unreadable[] = $rel;
                continue;
            }
            foreach (self::violationsIn($source) as [$line, $reason]) {
                $report[] = $rel . ':' . $line . ' ' . $reason;
            }
        }
        self::assertSame([], $unreadable, '受控文件不可读：' . implode(', ', $unreadable));
        self::assertSame([], $report, "受控代码含 PHP 8-only 符号：\n" . implode("\n", $report));
    }

    public function testLongIdentifierDoesNotHideFirstClassCallables(): void
    {
        $source = "<?php\nfunction " . str_repeat('a', 96) . "() {}\n"
            . 'strlen(...);' . "\n"
            . 'Service::handle(...);' . "\n"
            . '$object->handle(...);' . "\n"
            . '$handler(...);' . "\n"
            . 'dispatch(...$args);';
        self::assertSame([3, 4, 5, 6], array_column(self::violationsIn($source), 0));
    }

    public function testScannerFlagsEachBannedConstruct(): void
    {
        $samples = [
            'str_contains($a, $b);',
            'Str_Contains($a, $b);',
            'str_starts_with($a, $b);',
            '$y = match ($x) { 1 => 2, default => 3 };',
            '$y = MATCH ($x) { default => 1 };',
            'enum Foo { case Bar }',
            'ENUM Foo { case Bar }',
            'final class A { private readonly int $x; }',
            '$v = $o?->p;',
            'f(name: 1);',
            'function __construct(private int $x) {}',
            'function h(int|string $x) {}',
            'class P { private int|string $x; }',
            'class P { public static A&B $x; }',
            'function h2(A&B $x) {}',
            'function h3(mixed $x) {}',
            'function i(): int|float {}',
            'function j(): never {}',
            'try {} catch (RuntimeException) {}',
            '$o = new ($cls)();',
            '$f = strlen(...);',
            '$f = strlen (...);',
            '$r = $x ? throw new E() : 1;',
            '$r = $x ?: throw new E();',
            '$r = throw new E();',
            'foo(throw new E());',
            '$ok = $a && throw new E();',
            '$r = $x ?? throw new E();',
        ];
        foreach ($samples as $sample) {
            $src = "<?php\n" . $sample . "\n";
            self::assertNotSame(
                [],
                self::violationsIn($src),
                '禁样未命中：' . $sample
            );
        }
    }

    public function testScannerIgnoresCommentsStringsAndInlineHtml(): void
    {
        $immune = [
            '<?php // str_contains($a, $b);',
            '<?php /* match (x) {} enum Y readonly */',
            '<?php $doc = \'str_contains($a); f(name: 1);\';',
            '<?php $html = "<a readonly title=\'m\'>catch (e)</a>";',
            "<input readonly>\n<script>try{}catch(e){}</script>\n<?php echo 1;",
            '<?php try {} catch (RuntimeException $e) {}',
            '<?php switch ($x) { case 1: throw new E(); default: throw new E(); }',
            '<?php $r = f(...$args);',
            '<?php $m = $router->match($request);',
            '<?php Router::match($request);',
            '<?php class R { public function match($r) {} public static function enum($x) {} }',
            '<?php $o = new Foo();',
            '<?php $p = openssl_pkey_new(["private_key_bits" => 2048]);',
            '<?php $helper = openssl_pkey_new_from($x); $f = f_new_helper();',
            '<?php $x = $a ? $b->c : $d;',
            '<?php $v = My\\str_contains($a, $b);',
            '<?php $o->throw(); T::throw();',
            '<?php function f(int &$x) {}',
            '<?php fn(int $x): int => $x;',
        ];
        foreach ($immune as $src) {
            self::assertSame(
                [],
                self::violationsIn($src),
                '误报：' . str_replace("\n", '\n', $src)
            );
        }
    }
}

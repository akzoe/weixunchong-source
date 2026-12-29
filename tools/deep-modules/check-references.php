<?php

declare(strict_types=1);

/**
 * check-references — 生产代码引用普查（deep-modules 第四道闸）。
 *
 * 判定：盘上每个 classlike 文件必须至少有一个来自"其他生产文件"的调用方；
 * 否则进入 manifest 顶层 `unreferenced` 声明（path => reason），或被删除。
 * 双向闭合：声明了 unreferenced 却存在调用方同样失败（台账说谎）。
 *
 * 调用方识别（保守，宁可漏报不死报）：
 *   - AST：NameResolver 解析的全部 Name 节点（new / :: / extends / implements /
 *     instanceof / catch / 类型声明 / trait use / ::class）。
 *   - 字符串：本仓分发惯例
 *       'X@m'      → XController     （Router 字符串分发）
 *       'X::m'     → X               （callable 字符串）
 *       path/X.php → basename 命中已知类名（require 式装配）
 *       'X'        → 精确类名        （AdminPageDefinition 等表驱动）
 *   - 动态形态（class_exists($var)、new $var）静态不可见；确有活引用却误报时，
 *     用 manifest unreferenced 声明兜底并写明原因。
 *
 * 范围：仅 classlike 文件。procedural 入口（nginx/cron 直达）由 manifest
 * procedural_groups 与 routes 兜底，不在本检查责任内。
 *
 * stray：modules_root 直接子级中无 .php 的目录、或除 README.md 与 dotfile 外的
 * 散落文件，均非模块——本检查即守卫。
 */

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

$projectRoot = realpath(dirname(__DIR__, 2));
if ($projectRoot === false) {
    fwrite(STDERR, "Cannot resolve the project root.\n");
    exit(2);
}

$autoload = $projectRoot . '/vendor/autoload.php';
$manifestPath = __DIR__ . '/manifest.php';
if (!is_file($autoload) || !is_file($manifestPath)) {
    fwrite(STDERR, "Composer autoload or deep-module manifest is missing.\n");
    exit(2);
}
require $autoload;

$manifest = require $manifestPath;
if (!is_array($manifest)) {
    fwrite(STDERR, "Deep-module manifest must return an array.\n");
    exit(2);
}

/** @param mixed $value */
function referencesOption(array $options, string $name, $value): string
{
    $selected = isset($options[$name]) ? $options[$name] : $value;
    if (!is_string($selected) || $selected === '') {
        fwrite(STDERR, sprintf("--%s must be a non-empty value.\n", $name));
        exit(2);
    }

    return $selected;
}

function referencesStartsWith(string $value, string $prefix): bool
{
    return strncmp($value, $prefix, strlen($prefix)) === 0;
}

function referencesValidatePath(string $path, string $label): void
{
    if (
        preg_match('#^[A-Za-z0-9_./-]+$#D', $path) !== 1
        || referencesStartsWith($path, '/')
        || strpos($path, '..') !== false
        || strpos($path, '//') !== false
        || substr($path, -1) === '/'
    ) {
        fwrite(STDERR, sprintf("Unsupported %s path: %s\n", $label, $path));
        exit(2);
    }
}

/** @return list<string> */
function referencesCommaPaths(string $value, string $label): array
{
    $paths = explode(',', $value);
    foreach ($paths as $path) {
        referencesValidatePath($path, $label);
    }

    return $paths;
}

function referencesResolve(string $projectRoot, string $relativePath, string $label, bool $directory): string
{
    $resolvedPath = realpath($projectRoot . '/' . $relativePath);
    if ($resolvedPath === false || ($directory ? !is_dir($resolvedPath) : !is_file($resolvedPath))) {
        fwrite(STDERR, sprintf("%s does not exist: %s\n", $label, $relativePath));
        exit(2);
    }
    if (!referencesStartsWith($resolvedPath, $projectRoot . DIRECTORY_SEPARATOR)) {
        fwrite(STDERR, sprintf("%s resolves outside the project root.\n", $label));
        exit(2);
    }

    return $resolvedPath;
}

/** @return list<string> */
function referencesPhpFilesBelow(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $fileInfo) {
        if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'php') {
            $files[] = $fileInfo->getPathname();
        }
    }
    sort($files, SORT_STRING);

    return $files;
}

/** @return bool */
function referencesDirContainsPhp(string $dir): bool
{
    return referencesPhpFilesBelow($dir) !== [];
}

/**
 * @return array<string, string> 字面值 → 派生类名（仅限本仓分发惯例）
 */
function referencesDeriveStringCandidates(string $literal): array
{
    $candidates = [];
    if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)@[A-Za-z_]/', $literal, $m) === 1) {
        $candidates[] = $m[1] . 'Controller';
    }
    if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::/', $literal, $m) === 1) {
        $candidates[] = ltrim($m[1], '\\');
    }
    if (substr($literal, -4) === '.php') {
        $candidates[] = basename($literal, '.php');
    }
    $candidates[] = $literal;

    return $candidates;
}

final class ReferencesCollector extends NodeVisitorAbstract
{
    /** @var array<string, true> classlike 名 => 本文件声明 */
    public array $declarations = [];

    /** @var array<string, true> 解析后的符号引用 */
    public array $references = [];

    /** @var list<string> 字符串字面量（list：数字字面量做 key 会被强转 int） */
    public array $strings = [];

    public function enterNode(Node $node)
    {
        if ($node instanceof ClassLike && $node->name !== null && isset($node->namespacedName)) {
            $this->declarations[$node->namespacedName->toString()] = true;
        }
        if ($node instanceof Node\Name) {
            $resolvedName = $node->getAttribute('resolvedName');
            if ($resolvedName instanceof Node\Name) {
                $this->references[$resolvedName->toString()] = true;
            }
        }
        if ($node instanceof String_) {
            $this->strings[] = $node->value;
        }

        return null;
    }
}

$options = getopt('', [
    'production-roots:',
    'modules-root:',
    'entrypoints:',
    'format:',
]);

$productionRoots = referencesCommaPaths(
    referencesOption($options, 'production-roots', 'core,controllers,admin,config,views,database,tasks,public'),
    'production root'
);
$modulesRoot = referencesOption($options, 'modules-root', 'core/modules');
$entrypoints = referencesCommaPaths(
    referencesOption($options, 'entrypoints', 'index.php,track.php,bin/console,tools/alert-webhook.php'),
    'entrypoint'
);
$format = referencesOption($options, 'format', 'summary');
if (!in_array($format, ['summary', 'json'], true)) {
    fwrite(STDERR, "--format must be summary or json.\n");
    exit(2);
}

$modulesPath = referencesResolve($projectRoot, $modulesRoot, 'Modules root', true);

$scanFiles = [];
foreach ($productionRoots as $root) {
    foreach (referencesPhpFilesBelow(referencesResolve($projectRoot, $root, 'Production root', true)) as $file) {
        $scanFiles[$file] = true;
    }
}
foreach ($entrypoints as $entrypoint) {
    $scanFiles[referencesResolve($projectRoot, $entrypoint, 'Entrypoint', false)] = true;
}
$scanFiles = array_keys($scanFiles);
sort($scanFiles, SORT_STRING);

$parser = (new ParserFactory())->create(ParserFactory::PREFER_PHP7);

/** @var array<string, string> classlike => 声明文件 */
$declaredBy = [];
/** @var array<string, array<string, true>> 文件 => 声明的 classlike 集 */
$fileDeclarations = [];
/** @var array<string, array<string, true>> 文件 => 引用到的 classlike 集 */
$fileReferences = [];
$parseErrors = [];

foreach ($scanFiles as $file) {
    try {
        $statements = $parser->parse((string) file_get_contents($file));
    } catch (Throwable $e) {
        $parseErrors[] = substr($file, strlen($projectRoot) + 1) . ': ' . $e->getMessage();
        continue;
    }
    $collector = new ReferencesCollector();
    $traverser = new NodeTraverser();
    $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
    $traverser->addVisitor($collector);
    $traverser->traverse($statements ?? []);

    $relativePath = substr($file, strlen($projectRoot) + 1);
    foreach (array_keys($collector->declarations) as $name) {
        $declaredBy[$name] = $relativePath;
        $fileDeclarations[$relativePath][$name] = true;
    }
    $hits = $collector->references;
    foreach ($collector->strings as $literal) {
        foreach (referencesDeriveStringCandidates($literal) as $candidate) {
            $hits[$candidate] = true;
        }
    }
    $fileReferences[$relativePath] = $hits;
}

// 局限：模块间孤岛（A/B 互引但无外部调用方）不会被判死——本检查答的是
// "能否删此文件"，模块互引岛属另一判定，不在此 seam 内。
$unreferencedFiles = [];
foreach ($fileDeclarations as $file => $classlikes) {
    $deadNames = [];
    foreach (array_keys($classlikes) as $name) {
        $hasCaller = false;
        foreach ($fileReferences as $callerFile => $hits) {
            if ($callerFile !== $file && isset($hits[$name])) {
                $hasCaller = true;
                break;
            }
        }
        if (!$hasCaller) {
            $deadNames[] = $name;
        }
    }
    if ($deadNames === []) {
        continue;
    }
    sort($deadNames, SORT_STRING);
    $referencedNames = array_diff_key($classlikes, array_fill_keys($deadNames, true));
    if ($referencedNames === []) {
        $unreferencedFiles[$file] = $deadNames;
    }
}
ksort($unreferencedFiles, SORT_STRING);

// stray：modules_root 直接子级必须要么是含 .php 的模块目录，要么是 README.md/dotfile。
$strayDirs = [];
$strayFiles = [];
foreach (glob($modulesPath . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (!referencesDirContainsPhp($dir)) {
        $strayDirs[] = substr($dir, strlen($projectRoot) + 1);
    }
}
foreach (glob($modulesPath . '/*') ?: [] as $entry) {
    if (is_file($entry)) {
        $base = basename($entry);
        if ($base !== 'README.md' && substr($base, 0, 1) !== '.') {
            $strayFiles[] = substr($entry, strlen($projectRoot) + 1);
        }
    }
}
sort($strayDirs, SORT_STRING);
sort($strayFiles, SORT_STRING);

// manifest unreferenced 声明（path => reason）。
$declaredUnreferenced = $manifest['unreferenced'] ?? [];
if (!is_array($declaredUnreferenced)) {
    fwrite(STDERR, "manifest 'unreferenced' must be a map of path => reason.\n");
    exit(2);
}
$declaredPaths = array_keys($declaredUnreferenced);
$staleUnreferenced = [];
$declaredNowReferenced = [];
foreach ($declaredPaths as $path) {
    if (!is_string($path) || !is_string($declaredUnreferenced[$path])) {
        fwrite(STDERR, "manifest 'unreferenced' must map path => reason string.\n");
        exit(2);
    }
    if (!isset($fileDeclarations[$path])) {
        $staleUnreferenced[] = $path;
        continue;
    }
    if (!isset($unreferencedFiles[$path])) {
        $declaredNowReferenced[] = $path;
    }
}
sort($staleUnreferenced, SORT_STRING);
sort($declaredNowReferenced, SORT_STRING);

$undeclaredUnreferenced = array_diff_key($unreferencedFiles, array_fill_keys($declaredPaths, true));

$failures =
    count($undeclaredUnreferenced)
    + count($declaredNowReferenced)
    + count($staleUnreferenced)
    + count($strayDirs)
    + count($strayFiles)
    + count($parseErrors);

$payload = [
    'scanned_files' => count($scanFiles),
    'classlike_total' => count($declaredBy),
    'unreferenced_total' => count($unreferencedFiles),
    'undeclared_unreferenced_total' => count($undeclaredUnreferenced),
    'declared_unreferenced_total' => count($declaredPaths) - count($staleUnreferenced) - count($declaredNowReferenced),
    'stale_unreferenced_total' => count($staleUnreferenced),
    'declared_now_referenced_total' => count($declaredNowReferenced),
    'stray_dir_total' => count($strayDirs),
    'stray_file_total' => count($strayFiles),
    'parse_error_total' => count($parseErrors),
    'unreferenced_files' => $unreferencedFiles,
    'undeclared_unreferenced_files' => $undeclaredUnreferenced,
    'stale_unreferenced' => $staleUnreferenced,
    'declared_now_referenced' => $declaredNowReferenced,
    'stray_dirs' => $strayDirs,
    'stray_files' => $strayFiles,
    'parse_errors' => $parseErrors,
];

if ($format === 'json') {
    fwrite(STDOUT, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
} else {
    fwrite(STDOUT, sprintf(
        "Deep-module references: scanned=%d classlike=%d unreferenced=%d (declared=%d) stray_dirs=%d stray_files=%d parse_errors=%d.\n",
        $payload['scanned_files'],
        $payload['classlike_total'],
        $payload['unreferenced_total'],
        $payload['declared_unreferenced_total'],
        $payload['stray_dir_total'],
        $payload['stray_file_total'],
        $payload['parse_error_total']
    ));
    foreach ($undeclaredUnreferenced as $file => $names) {
        fwrite(STDOUT, '  unreferenced: ' . $file . ' (' . implode(', ', $names) . ")\n");
    }
    foreach ($declaredNowReferenced as $path) {
        fwrite(STDOUT, '  declared-but-referenced: ' . $path . "\n");
    }
    foreach ($staleUnreferenced as $path) {
        fwrite(STDOUT, '  stale-unreferenced: ' . $path . "\n");
    }
    foreach ($strayDirs as $dir) {
        fwrite(STDOUT, '  stray-dir: ' . $dir . "\n");
    }
    foreach ($strayFiles as $file) {
        fwrite(STDOUT, '  stray-file: ' . $file . "\n");
    }
}

exit($failures === 0 ? 0 : 1);

<?php

declare(strict_types=1);

namespace DeepModulesGate;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * @param mixed $value
 */
function optionValue(array $options, string $name, $value): string
{
    $selected = isset($options[$name]) ? $options[$name] : $value;
    if (!is_string($selected) || $selected === '') {
        fwrite(STDERR, sprintf("--%s must be a non-empty value.\n", $name));
        exit(2);
    }

    return $selected;
}

function startsWith(string $value, string $prefix): bool
{
    return strncmp($value, $prefix, strlen($prefix)) === 0;
}

function validateRelativePath(string $path, string $label): void
{
    if (
        preg_match('#^[A-Za-z0-9_./-]+$#D', $path) !== 1
        || startsWith($path, '/')
        || strpos($path, '..') !== false
        || strpos($path, '//') !== false
        || substr($path, -1) === '/'
    ) {
        fwrite(STDERR, sprintf("Unsupported %s path: %s\n", $label, $path));
        exit(2);
    }
}

/**
 * @return list<string>
 */
function commaSeparatedPaths(string $value, string $label): array
{
    $paths = explode(',', $value);
    if ($paths === []) {
        fwrite(STDERR, sprintf("%s must contain at least one path.\n", $label));
        exit(2);
    }
    foreach ($paths as $path) {
        validateRelativePath($path, $label);
    }

    return $paths;
}

function resolveInsideProject(
    string $projectRoot,
    string $relativePath,
    string $label,
    bool $directory
): string {
    $resolvedPath = realpath($projectRoot . '/' . $relativePath);
    if ($resolvedPath === false || ($directory ? !is_dir($resolvedPath) : !is_file($resolvedPath))) {
        fwrite(STDERR, sprintf("%s does not exist: %s\n", $label, $relativePath));
        exit(2);
    }
    if (!startsWith($resolvedPath, $projectRoot . DIRECTORY_SEPARATOR)) {
        fwrite(STDERR, sprintf("%s resolves outside the project root.\n", $label));
        exit(2);
    }

    return $resolvedPath;
}

final class EntrypointDependencyCollector extends NodeVisitorAbstract
{
    /** @var array<string, true> */
    public array $symbols = [];

    /** @var array<string, true> */
    public array $references = [];

    /** @var array<string, true> */
    public array $includedPathFragments = [];

    public function enterNode(Node $node)
    {
        if ($node instanceof ClassLike && isset($node->namespacedName)) {
            $this->symbols[$node->namespacedName->toString()] = true;
        }
        if ($node instanceof Function_ && isset($node->namespacedName)) {
            $this->symbols[$node->namespacedName->toString()] = true;
        }
        if ($node instanceof Const_) {
            foreach ($node->consts as $const) {
                if (isset($const->namespacedName)) {
                    $this->symbols[$const->namespacedName->toString()] = true;
                }
            }
        }
        if ($node instanceof Include_) {
            $finder = new NodeFinder();
            foreach ($finder->findInstanceOf($node->expr, String_::class) as $fragment) {
                $this->includedPathFragments[$fragment->value] = true;
            }
        }
        if ($node instanceof Name) {
            $resolvedName = $node->getAttribute('resolvedName');
            if ($resolvedName instanceof Name) {
                $this->references[$resolvedName->toString()] = true;
            }
        }

        return null;
    }
}

/**
 * @return list<string>
 */
function phpFilesBelow(string $root): array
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

/**
 * @param list<string> $productionPaths
 * @param list<string> $entrypoints
 */
function checkApplicationDependencies(
    string $projectRoot,
    string $modulesPath,
    string $testsPath,
    array $productionPaths,
    array $entrypoints
): int {
    $parser = (new ParserFactory())->create(ParserFactory::PREFER_PHP7);
    $productionDependencies = [];
    $collect = static function (string $file, bool $reuse) use ($parser, &$productionDependencies): EntrypointDependencyCollector {
        if (isset($productionDependencies[$file])) {
            return $productionDependencies[$file];
        }
        $statements = $parser->parse((string) file_get_contents($file));
        $collector = new EntrypointDependencyCollector();
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
        $traverser->addVisitor($collector);
        $traverser->traverse($statements ?? []);
        if ($reuse) {
            $productionDependencies[$file] = $collector;
        }

        return $collector;
    };

    $internalSymbols = [];
    foreach (phpFilesBelow($modulesPath) as $file) {
        $collector = $collect($file, true);

        $moduleRelative = substr($file, strlen($modulesPath) + 1);
        if (substr_count(str_replace('\\', '/', $moduleRelative), '/') <= 1) {
            continue;
        }
        $relativePath = substr($file, strlen($projectRoot) + 1);
        foreach (array_keys($collector->symbols) as $symbol) {
            $internalSymbols[$symbol] = $relativePath;
        }
    }

    $testSymbols = [];
    $testsRelative = str_replace('\\', '/', substr($testsPath, strlen($projectRoot) + 1));
    $testFiles = phpFilesBelow($testsPath);
    foreach ($testFiles as $file) {
        $collector = $collect($file, false);

        $relativePath = substr($file, strlen($projectRoot) + 1);
        foreach (array_keys($collector->symbols) as $symbol) {
            $testSymbols[$symbol] = $relativePath;
        }
    }

    $callerFiles = [];
    $productionFiles = [];
    foreach ($productionPaths as $productionPath) {
        foreach (phpFilesBelow($productionPath) as $file) {
            $productionFiles[$file] = true;
            if (!startsWith($file, $modulesPath . DIRECTORY_SEPARATOR)) {
                $callerFiles[$file] = true;
            }
        }
    }
    foreach ($entrypoints as $entrypoint) {
        $callerFiles[$projectRoot . '/' . $entrypoint] = true;
        $productionFiles[$projectRoot . '/' . $entrypoint] = true;
    }
    ksort($callerFiles, SORT_STRING);
    ksort($productionFiles, SORT_STRING);

    $violations = [];
    $collectViolations = static function (
        array $files,
        array $forbidden,
        ?string $forbiddenIncludeRoot = null
    ) use (
        $collect,
        $projectRoot,
        &$violations
    ): void {
        foreach ($files as $file) {
            $relativePath = substr($file, strlen($projectRoot) + 1);
            $collector = $collect($file, true);
            foreach (array_keys($collector->references) as $reference) {
                if (isset($forbidden[$reference])) {
                    $violations[] = sprintf(
                        '%s -> %s (%s)',
                        $relativePath,
                        $reference,
                        $forbidden[$reference]
                    );
                }
            }
            if ($forbiddenIncludeRoot !== null) {
                $marker = '/' . trim($forbiddenIncludeRoot, '/') . '/';
                foreach (array_keys($collector->includedPathFragments) as $fragment) {
                    $normalized = '/' . ltrim(str_replace('\\', '/', $fragment), '/');
                    if (strpos($normalized, $marker) !== false) {
                        $violations[] = sprintf(
                            '%s -> %s/* (include/require)',
                            $relativePath,
                            $forbiddenIncludeRoot
                        );
                    }
                }
            }
        }
    };

    $collectViolations(array_keys($callerFiles), $internalSymbols);
    $collectViolations(array_keys($productionFiles), $testSymbols, $testsRelative);
    // 测试可直测 Internal/：边界约束的是生产耦合，测试是验证工具。

    if ($violations !== []) {
        $violations = array_values(array_unique($violations));
        sort($violations, SORT_STRING);
    }

    if ($violations === []) {
        fwrite(STDOUT, sprintf("Application boundary check passed (%d production files).\n", count($productionFiles)));
        return 0;
    }
    fwrite(STDERR, sprintf("Application boundary check found %d violation(s):\n", count($violations)));
    foreach ($violations as $violation) {
        fwrite(STDERR, '  ' . $violation . "\n");
    }

    return 1;
}

$options = getopt('', [
    'production-roots:',
    'modules-root:',
    'tests-root:',
    'entrypoints:',
]);
$productionRoots = commaSeparatedPaths(
    optionValue($options, 'production-roots', 'core,controllers,admin'),
    'production root'
);
$modulesRoot = optionValue($options, 'modules-root', 'core/modules');
$testsRoot = optionValue($options, 'tests-root', 'tests');
$entrypoints = commaSeparatedPaths(
    optionValue($options, 'entrypoints', 'index.php,track.php'),
    'entrypoint'
);

validateRelativePath($modulesRoot, 'modules root');
validateRelativePath($testsRoot, 'tests root');
if (!array_filter($productionRoots, static function (string $root) use ($modulesRoot): bool {
    return startsWith($modulesRoot, $root . '/');
})) {
    fwrite(STDERR, "Modules root must be nested under a production root.\n");
    exit(2);
}

$projectRoot = realpath(dirname(__DIR__, 2));
if ($projectRoot === false) {
    fwrite(STDERR, "Cannot resolve the project root.\n");
    exit(2);
}

$productionPaths = [];
foreach ($productionRoots as $productionRoot) {
    $productionPaths[] = resolveInsideProject($projectRoot, $productionRoot, 'Production root', true);
}
$modulesPath = resolveInsideProject($projectRoot, $modulesRoot, 'Modules root', true);
$testsPath = resolveInsideProject($projectRoot, $testsRoot, 'Tests root', true);
foreach ($entrypoints as $entrypoint) {
    resolveInsideProject($projectRoot, $entrypoint, 'Entrypoint', false);
}

$moduleDirectories = glob($modulesPath . '/*', GLOB_ONLYDIR);
if ($moduleDirectories === false || $moduleDirectories === []) {
    fwrite(STDERR, sprintf("No module directories found under %s.\n", $modulesRoot));
    exit(2);
}

$moduleNames = array_map('basename', $moduleDirectories);
sort($moduleNames, SORT_NATURAL | SORT_FLAG_CASE);
foreach ($moduleNames as $moduleName) {
    if (preg_match('#^[A-Za-z_][A-Za-z0-9_]*$#D', $moduleName) !== 1) {
        fwrite(STDERR, sprintf("Module directory is not a PHP identifier: %s\n", $moduleName));
        exit(2);
    }
}

$layers = [];
$rulesets = [];
$publicLayerNames = [];
$internalLayerNames = [];
$pathPrefix = '(?:^|/)';
$modulesPattern = preg_quote($modulesRoot, '#');

foreach ($moduleNames as $moduleName) {
    $modulePattern = $modulesPattern . '/' . preg_quote($moduleName, '#');
    $publicLayerName = $moduleName . '.Public';
    $internalLayerName = $moduleName . '.Internal';
    $publicLayerNames[$moduleName] = $publicLayerName;
    $internalLayerNames[$moduleName] = $internalLayerName;
    $layers[] = [
        'name' => $publicLayerName,
        'collectors' => [[
            'type' => 'directory',
            'value' => $pathPrefix . $modulePattern . '/[^/]+[.]php$',
        ]],
    ];
    $layers[] = [
        'name' => $internalLayerName,
        'collectors' => [[
            'type' => 'directory',
            'value' => $pathPrefix . $modulePattern . '/.+/[^/]+[.]php$',
        ]],
    ];
}

$moduleHostRoots = array_values(array_filter(
    $productionRoots,
    static function (string $root) use ($modulesRoot): bool {
        return startsWith($modulesRoot, $root . '/');
    }
));
$applicationPatterns = [];
foreach ($productionRoots as $root) {
    if (!in_array($root, $moduleHostRoots, true)) {
        $applicationPatterns[] = preg_quote($root, '#') . '/.*[.]php$';
    }
}
foreach ($entrypoints as $entrypoint) {
    $applicationPatterns[] = preg_quote($entrypoint, '#') . '$';
}
$applicationPattern = $pathPrefix . '(?:' . implode('|', $applicationPatterns) . ')';
$applicationLayerName = 'Application';
$layers[] = [
    'name' => $applicationLayerName,
    'collectors' => [[
        'type' => 'directory',
        'value' => $applicationPattern,
    ]],
];

$coreInfrastructurePatterns = array_map(
    static function (string $root): string {
        return preg_quote($root, '#') . '/.*[.]php$';
    },
    $moduleHostRoots
);
$coreInfrastructureLayerName = 'CoreInfrastructure';
$layers[] = [
    'name' => $coreInfrastructureLayerName,
    'collectors' => [[
        'type' => 'bool',
        'must' => [[
            'type' => 'directory',
            'value' => $pathPrefix . '(?:' . implode('|', $coreInfrastructurePatterns) . ')',
        ]],
        'must_not' => [[
            'type' => 'directory',
            'value' => $pathPrefix . $modulesPattern . '/.*[.]php$',
        ]],
    ]],
];

$externalLayerName = 'External';
$layers[] = [
    'name' => $externalLayerName,
    'collectors' => [[
        'type' => 'classLike',
        'value' => '^(?:Nyholm|PHPUnit|PhpParser|Psr|Sentry|Symfony)\\\\',
    ]],
];

$allPublicLayerNames = array_values($publicLayerNames);
foreach ($moduleNames as $moduleName) {
    $rulesets[$publicLayerNames[$moduleName]] = array_merge(
        [$coreInfrastructureLayerName, $externalLayerName, $internalLayerNames[$moduleName]],
        $allPublicLayerNames
    );
    $rulesets[$internalLayerNames[$moduleName]] = array_merge(
        [$coreInfrastructureLayerName, $externalLayerName],
        $allPublicLayerNames
    );
}
$rulesets[$applicationLayerName] = array_merge(
    [$coreInfrastructureLayerName, $externalLayerName],
    $allPublicLayerNames
);
$rulesets[$coreInfrastructureLayerName] = array_merge([$externalLayerName], $allPublicLayerNames);
$paths = $productionRoots;
$config = [
    'deptrac' => [
        'paths' => $paths,
        'layers' => $layers,
        'ruleset' => $rulesets,
    ],
];

$encodedConfig = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($encodedConfig === false) {
    fwrite(STDERR, "Cannot encode the generated Deptrac configuration.\n");
    exit(2);
}

try {
    $randomSuffix = bin2hex(random_bytes(8));
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("Cannot create a temporary config name: %s\n", $error->getMessage()));
    exit(2);
}
$configPath = $projectRoot . '/.deptrac.deep-modules.' . $randomSuffix . '.yaml';
if (@file_put_contents($configPath, $encodedConfig . PHP_EOL, LOCK_EX) === false) {
    fwrite(STDERR, "Cannot write the temporary Deptrac configuration.\n");
    exit(2);
}
register_shutdown_function(static function () use ($configPath): void {
    if (is_file($configPath)) {
        @unlink($configPath);
    }
});

$deptracBinary = $projectRoot . '/vendor/bin/deptrac';
if (!is_file($deptracBinary)) {
    fwrite(STDERR, "Deptrac is missing; install the PHP 7.4 analyzer profile.\n");
    exit(2);
}

$command = escapeshellarg(PHP_BINARY)
    . ' ' . escapeshellarg($deptracBinary)
    . ' analyze --config-file=' . escapeshellarg($configPath)
    . ' --fail-on-uncovered --report-uncovered --no-progress';
passthru($command, $exitCode);
if ($exitCode !== 0) {
    exit($exitCode);
}

exit(checkApplicationDependencies(
    $projectRoot,
    $modulesPath,
    $testsPath,
    $productionPaths,
    $entrypoints
));

<?php

declare(strict_types=1);

namespace DeepModulesGate;

use FilesystemIterator;
use LogicException;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * @param array<string, list<string>> $graph
 * @return list<list<string>>
 */
function stronglyConnectedComponents(array $graph): array
{
    $index = 0;
    $indices = [];
    $lowLinks = [];
    $stack = [];
    $onStack = [];
    $components = [];

    $visit = function (string $module) use (
        &$visit,
        &$index,
        &$indices,
        &$lowLinks,
        &$stack,
        &$onStack,
        &$components,
        $graph
    ): void {
        $indices[$module] = $index;
        $lowLinks[$module] = $index;
        ++$index;
        $stack[] = $module;
        $onStack[$module] = true;

        foreach ($graph[$module] as $dependency) {
            if (!array_key_exists($dependency, $indices)) {
                $visit($dependency);
                $lowLinks[$module] = min($lowLinks[$module], $lowLinks[$dependency]);
            } elseif ($onStack[$dependency] ?? false) {
                $lowLinks[$module] = min($lowLinks[$module], $indices[$dependency]);
            }
        }

        if ($lowLinks[$module] !== $indices[$module]) {
            return;
        }

        $component = [];
        do {
            $member = array_pop($stack);
            if (!is_string($member)) {
                throw new LogicException('Cycle detector stack underflow.');
            }
            $onStack[$member] = false;
            $component[] = $member;
        } while ($member !== $module);

        sort($component, SORT_NATURAL | SORT_FLAG_CASE);
        $components[] = $component;
    };

    foreach (array_keys($graph) as $module) {
        if (!array_key_exists($module, $indices)) {
            $visit($module);
        }
    }

    return $components;
}

$options = getopt('', ['modules-root:']);
$modulesRoot = $options['modules-root'] ?? 'src/Modules';

if (!is_string($modulesRoot) || $modulesRoot === '') {
    fwrite(STDERR, "--modules-root must be a non-empty relative path.\n");
    exit(2);
}

$projectRoot = realpath(dirname(__DIR__, 2));
if ($projectRoot === false) {
    fwrite(STDERR, "Cannot resolve the project root.\n");
    exit(2);
}

$autoload = $projectRoot . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Composer autoload file is missing; run composer install first.\n");
    exit(2);
}
require $autoload;

if (!class_exists(ParserFactory::class)) {
    fwrite(STDERR, "nikic/php-parser is missing; install major 4 or 5 from the selected profile.\n");
    exit(2);
}

final class ModuleDependencyCollector extends NodeVisitorAbstract
{
    /** @var array<string, true> */
    public array $symbols = [];

    /** @var array<string, true> */
    public array $references = [];

    public function enterNode(Node $node)
    {
        if ($node instanceof ClassLike && isset($node->namespacedName)) {
            $this->symbols[$node->namespacedName->toString()] = true;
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

$modulesPath = realpath($projectRoot . '/' . $modulesRoot);
if ($modulesPath === false || !is_dir($modulesPath)) {
    fwrite(STDERR, sprintf("Modules root does not exist: %s\n", $modulesRoot));
    exit(2);
}

if (
    strncmp(
        $modulesPath,
        $projectRoot . DIRECTORY_SEPARATOR,
        strlen($projectRoot . DIRECTORY_SEPARATOR)
    ) !== 0
) {
    fwrite(STDERR, "Modules root resolves outside the project root.\n");
    exit(2);
}

$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($modulesPath, FilesystemIterator::SKIP_DOTS),
);
foreach ($iterator as $fileInfo) {
    if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'php') {
        $files[] = $fileInfo->getPathname();
    }
}
sort($files, SORT_NATURAL | SORT_FLAG_CASE);

if ($files === []) {
    fwrite(STDERR, sprintf("No PHP files found under %s.\n", $modulesRoot));
    exit(2);
}

$parserFactory = new ParserFactory();
if (method_exists($parserFactory, 'createForHostVersion')) {
    $parser = $parserFactory->createForHostVersion();
} else {
    $parser = $parserFactory->create(ParserFactory::PREFER_PHP7);
}
$fileData = [];
$symbolToModule = [];
$graph = [];

foreach ($files as $file) {
    $relativePath = substr($file, strlen($modulesPath) + 1);
    $segments = preg_split('#[\\\\/]#', $relativePath);
    $module = $segments[0] ?? '';
    if ($module === '') {
        fwrite(STDERR, sprintf("Cannot determine module for %s.\n", $file));
        exit(2);
    }

    if (!isset($graph[$module])) {
        $graph[$module] = [];
    }

    try {
        $statements = $parser->parse((string) file_get_contents($file));
    } catch (Throwable $error) {
        fwrite(STDERR, sprintf("Cannot parse %s: %s\n", $file, $error->getMessage()));
        exit(2);
    }

    if ($statements === null) {
        continue;
    }

    $collector = new ModuleDependencyCollector();
    $traverser = new NodeTraverser();
    $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
    $traverser->addVisitor($collector);
    $traverser->traverse($statements);

    foreach (array_keys($collector->symbols) as $symbol) {
        if (isset($symbolToModule[$symbol]) && $symbolToModule[$symbol] !== $module) {
            fwrite(STDERR, sprintf("Symbol %s is declared in multiple modules.\n", $symbol));
            exit(2);
        }
        $symbolToModule[$symbol] = $module;
    }

    $fileData[] = [
        'module' => $module,
        'references' => array_keys($collector->references),
    ];
}

foreach ($fileData as $data) {
    $sourceModule = $data['module'];
    foreach ($data['references'] as $reference) {
        $targetModule = $symbolToModule[$reference] ?? null;
        if ($targetModule === null || $targetModule === $sourceModule) {
            continue;
        }
        $graph[$sourceModule][$targetModule] = $targetModule;
    }
}

foreach ($graph as &$dependencies) {
    $dependencies = array_values($dependencies);
    sort($dependencies, SORT_NATURAL | SORT_FLAG_CASE);
}
unset($dependencies);
ksort($graph, SORT_NATURAL | SORT_FLAG_CASE);

$cycles = array_values(array_filter(
    stronglyConnectedComponents($graph),
    static function (array $component): bool {
        return count($component) > 1;
    }
));

if ($cycles === []) {
    $edgeCount = array_sum(array_map('count', $graph));
    fwrite(
        STDOUT,
        sprintf(
            "Deep-module cycle check passed (%d modules, %d cross-module dependencies).\n",
            count($graph),
            $edgeCount,
        ),
    );
    exit(0);
}

fwrite(STDERR, sprintf("Detected %d circular module group(s):\n", count($cycles)));
foreach ($cycles as $component) {
    $members = array_fill_keys($component, true);
    fwrite(STDERR, '  Modules: ' . implode(', ', $component) . "\n");
    foreach ($component as $sourceModule) {
        foreach ($graph[$sourceModule] as $targetModule) {
            if (isset($members[$targetModule])) {
                fwrite(STDERR, sprintf("    %s -> %s\n", $sourceModule, $targetModule));
            }
        }
    }
}
exit(1);

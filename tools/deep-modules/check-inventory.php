<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeTraverser;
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

final class InventoryClassLikeVisitor extends NodeVisitorAbstract
{
    public int $declarationCount = 0;

    public function enterNode(Node $node)
    {
        if ($node instanceof ClassLike && $node->name !== null) {
            ++$this->declarationCount;
        }

        return null;
    }
}

/**
 * @param mixed $value
 * @return list<string>
 */
function inventoryStringList($value, string $label): array
{
    if (!is_array($value)) {
        throw new RuntimeException($label . ' must be a list.');
    }

    $result = [];
    foreach ($value as $item) {
        if (!is_string($item) || $item === '') {
            throw new RuntimeException($label . ' contains an invalid path.');
        }
        $result[] = $item;
    }

    return $result;
}

function inventoryGroupRole(array $group, string $label): string
{
    $allowedRoles = ['framework', 'adapter', 'controller-support', 'view', 'config', 'entrypoint', 'legacy-vocabulary'];
    $role = $group['role'] ?? null;
    if (!is_string($role) || !in_array($role, $allowedRoles, true)) {
        $invalidRole = is_string($role) ? "'{$role}'" : gettype($role);
        throw new RuntimeException($label . ' group role ' . $invalidRole . ' must be one of: ' . implode(', ', $allowedRoles) . '.');
    }

    return $role;
}

/**
 * @param array<string, array<string, mixed>> $entries
 * @param array<string, int> $occurrences
 */
function addEligibleEntry(
    array &$entries,
    array &$occurrences,
    string $source,
    string $module,
    string $role,
    ?string $target
): void {
    $occurrences[$source] = ($occurrences[$source] ?? 0) + 1;
    if (!isset($entries[$source])) {
        $entries[$source] = [
            'source' => $source,
            'target' => $target,
            'module' => $module,
            'role' => $role,
        ];
    }
}

$options = getopt('', ['format:', 'require-complete']);
$format = $options['format'] ?? 'summary';
if (!is_string($format) || !in_array($format, ['summary', 'json'], true)) {
    fwrite(STDERR, "--format must be summary or json.\n");
    exit(2);
}
$requireComplete = array_key_exists('require-complete', $options);

try {
    $inventoryRoots = inventoryStringList($manifest['inventory_roots'] ?? null, 'inventory_roots');
    $modulesRoot = $manifest['modules_root'] ?? null;
    $modules = $manifest['modules'] ?? null;
    $excludedGroups = $manifest['excluded_groups'] ?? null;
    $proceduralGroups = $manifest['procedural_groups'] ?? null;
    if (!is_string($modulesRoot) || $modulesRoot === '' || !is_array($modules)) {
        throw new RuntimeException('modules_root or modules is invalid.');
    }
    if (!is_array($excludedGroups) || !is_array($proceduralGroups)) {
        throw new RuntimeException('Manifest exclusion groups are invalid.');
    }

    $eligible = [];
    $eligibleOccurrences = [];
    foreach ($modules as $module => $roles) {
        if (!is_string($module) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $module) !== 1) {
            throw new RuntimeException('Invalid module name in manifest.');
        }
        if (!is_array($roles)) {
            throw new RuntimeException('Module roles must be arrays.');
        }

        foreach (['root', 'internal', 'absorbed'] as $role) {
            foreach (inventoryStringList($roles[$role] ?? [], $module . '.' . $role) as $source) {
                $target = null;
                if ($role === 'root') {
                    $target = $modulesRoot . '/' . $module . '/' . basename($source);
                } elseif ($role === 'internal') {
                    $target = $modulesRoot . '/' . $module . '/Internal/' . basename($source);
                }
                addEligibleEntry($eligible, $eligibleOccurrences, $source, $module, $role, $target);
            }
        }

        $testFixtures = $roles['test_fixture'] ?? [];
        if (!is_array($testFixtures)) {
            throw new RuntimeException($module . '.test_fixture must be a map.');
        }
        foreach ($testFixtures as $source => $target) {
            if (!is_string($source) || $source === '' || !is_string($target) || $target === '') {
                throw new RuntimeException($module . '.test_fixture contains an invalid path.');
            }
            addEligibleEntry($eligible, $eligibleOccurrences, $source, $module, 'test_fixture', $target);
        }
    }

    $excluded = [];
    $excludedOccurrences = [];
    foreach ($excludedGroups as $group) {
        if (!is_array($group)) {
            throw new RuntimeException('Excluded group must be an array.');
        }
        $role = inventoryGroupRole($group, 'Excluded');
        $reason = $group['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '') {
            throw new RuntimeException('Excluded group must declare a reason.');
        }
        foreach (inventoryStringList($group['paths'] ?? null, 'excluded paths') as $path) {
            $excludedOccurrences[$path] = ($excludedOccurrences[$path] ?? 0) + 1;
            if (!isset($excluded[$path])) {
                $excluded[$path] = ['path' => $path, 'role' => $role, 'reason' => $reason];
            }
        }
    }

    $procedural = [];
    $proceduralOccurrences = [];
    foreach ($proceduralGroups as $group) {
        if (!is_array($group)) {
            throw new RuntimeException('Procedural group must be an array.');
        }
        $role = inventoryGroupRole($group, 'Procedural');
        $reason = $group['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '') {
            throw new RuntimeException('Procedural group must declare a reason.');
        }
        foreach (inventoryStringList($group['paths'] ?? null, 'procedural paths') as $path) {
            $proceduralOccurrences[$path] = ($proceduralOccurrences[$path] ?? 0) + 1;
            if (!isset($procedural[$path])) {
                $procedural[$path] = ['path' => $path, 'role' => $role, 'reason' => $reason];
            }
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Invalid deep-module manifest: ' . $error->getMessage() . "\n");
    exit(2);
}

$parser = (new ParserFactory())->create(ParserFactory::PREFER_PHP7);
$observedClasslike = [];
$observedProcedural = [];
$declarationTotal = 0;

foreach ($inventoryRoots as $root) {
    $rootPath = realpath($projectRoot . '/' . $root);
    if ($rootPath === false || !is_dir($rootPath)) {
        fwrite(STDERR, sprintf("Inventory root does not exist: %s\n", $root));
        exit(2);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootPath, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'php') {
            continue;
        }
        $absolutePath = $fileInfo->getPathname();
        $relativePath = substr($absolutePath, strlen($projectRoot) + 1);
        try {
            $statements = $parser->parse((string) file_get_contents($absolutePath));
        } catch (Throwable $error) {
            fwrite(STDERR, sprintf("Cannot parse %s: %s\n", $relativePath, $error->getMessage()));
            exit(2);
        }
        $visitor = new InventoryClassLikeVisitor();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($statements ?? []);
        if ($visitor->declarationCount > 0) {
            $observedClasslike[$relativePath] = $visitor->declarationCount;
            $declarationTotal += $visitor->declarationCount;
        } else {
            $observedProcedural[$relativePath] = true;
        }
    }
}
ksort($observedClasslike, SORT_STRING);
ksort($observedProcedural, SORT_STRING);

$recognizedClasslike = [];
$recognizedClasslikeOccurrences = [];
$migratedTotal = 0;
$stale = [];
$duplicate = [];
$dispositionOccurrences = [];
foreach ([$eligibleOccurrences, $excludedOccurrences, $proceduralOccurrences] as $occurrences) {
    foreach ($occurrences as $path => $count) {
        $dispositionOccurrences[$path] = ($dispositionOccurrences[$path] ?? 0) + $count;
    }
}
foreach ($dispositionOccurrences as $path => $count) {
    if ($count !== 1) {
        $duplicate[] = $path;
    }
}
$eligibleFiles = [];
foreach ($eligible as $source => $entry) {
    $target = $entry['target'];
    $sourceObserved = isset($observedClasslike[$source]);
    $targetObserved = is_string($target) && isset($observedClasslike[$target]);
    if ($sourceObserved) {
        $recognizedClasslike[$source] = true;
        $recognizedClasslikeOccurrences[$source] = ($recognizedClasslikeOccurrences[$source] ?? 0) + 1;
    }
    if ($targetObserved) {
        $recognizedClasslike[$target] = true;
        $recognizedClasslikeOccurrences[$target] = ($recognizedClasslikeOccurrences[$target] ?? 0) + 1;
    }
    if ($sourceObserved && $targetObserved) {
        $duplicate[] = $source . ' -> ' . $target;
    }

    $migrated = false;
    if (!$sourceObserved) {
        if ($entry['role'] === 'absorbed') {
            $migrated = true;
        } elseif ($entry['role'] === 'test_fixture') {
            $migrated = is_string($target) && is_file($projectRoot . '/' . $target);
        } else {
            $migrated = $targetObserved;
        }
    }
    if ($migrated) {
        ++$migratedTotal;
    } elseif (!$sourceObserved) {
        $stale[] = $source;
    }
    $eligibleFiles[] = $entry + ['migrated' => $migrated];
}

$excludedFiles = [];
foreach ($excluded as $path => $entry) {
    if (!isset($observedClasslike[$path])) {
        $stale[] = $path;
    } else {
        $recognizedClasslike[$path] = true;
        $recognizedClasslikeOccurrences[$path] = ($recognizedClasslikeOccurrences[$path] ?? 0) + 1;
    }
    $excludedFiles[] = $entry;
}

foreach ($procedural as $path => $entry) {
    if (!isset($observedProcedural[$path])) {
        $stale[] = $path;
    }
}

foreach ($recognizedClasslikeOccurrences as $path => $count) {
    if ($count !== 1) {
        $duplicate[] = $path;
    }
}

$unclassified = array_values(array_diff(array_keys($observedClasslike), array_keys($recognizedClasslike)));
$proceduralUnclassified = array_values(array_diff(array_keys($observedProcedural), array_keys($procedural)));
sort($unclassified, SORT_STRING);
sort($proceduralUnclassified, SORT_STRING);
$duplicate = array_values(array_unique($duplicate));
sort($duplicate, SORT_STRING);
sort($stale, SORT_STRING);
usort($eligibleFiles, static function (array $left, array $right): int {
    return strcmp($left['source'], $right['source']);
});
usort($excludedFiles, static function (array $left, array $right): int {
    return strcmp($left['path'], $right['path']);
});

$payload = [
    'classlike_total' => count($observedClasslike),
    'declaration_total' => $declarationTotal,
    'procedural_total' => count($observedProcedural),
    'eligible_total' => count($eligible),
    'migrated_total' => $migratedTotal,
    'excluded_total' => count($excluded),
    'unclassified_total' => count($unclassified),
    'procedural_unclassified_total' => count($proceduralUnclassified),
    'duplicate_total' => count($duplicate),
    'stale_total' => count($stale),
    'modules' => array_keys($modules),
    'eligible_files' => $eligibleFiles,
    'excluded_files' => $excludedFiles,
    'procedural_files' => array_values($procedural),
    'unclassified_files' => $unclassified,
    'procedural_unclassified_files' => $proceduralUnclassified,
    'duplicate_files' => $duplicate,
    'stale_files' => $stale,
];

$hasViolation = $payload['unclassified_total'] > 0
    || $payload['procedural_unclassified_total'] > 0
    || $payload['duplicate_total'] > 0
    || $payload['stale_total'] > 0
    || ($requireComplete && $migratedTotal !== count($eligible));

if ($format === 'json') {
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    printf(
        "Deep-module inventory: classlike=%d eligible=%d migrated=%d excluded=%d unclassified=%d procedural=%d procedural_unclassified=%d duplicate=%d stale=%d modules=%d.\n",
        $payload['classlike_total'],
        $payload['eligible_total'],
        $payload['migrated_total'],
        $payload['excluded_total'],
        $payload['unclassified_total'],
        $payload['procedural_total'],
        $payload['procedural_unclassified_total'],
        $payload['duplicate_total'],
        $payload['stale_total'],
        count($payload['modules'])
    );
    foreach (['unclassified_files', 'procedural_unclassified_files', 'duplicate_files', 'stale_files'] as $key) {
        foreach ($payload[$key] as $path) {
            fwrite(STDERR, sprintf("  %s: %s\n", $key, $path));
        }
    }
    if ($requireComplete && $migratedTotal !== count($eligible)) {
        fwrite(STDERR, sprintf("  incomplete migration: %d eligible files remain.\n", count($eligible) - $migratedTotal));
    }
}

exit($hasViolation ? 1 : 0);

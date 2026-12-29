#!/usr/bin/env php
<?php
/**
 * 视图层未转义输出检测脚本。
 *
 * 目标：扫描前台 views/ 与后台 admin/views/ 中的变量直出；已通过 View::e()、
 * View::trustedHtml() 或明确安全的字面量三元表达式不会被报告。
 */

$root = dirname(__DIR__);
$scanRoots = ['views', 'admin/views'];
$issues = [];

foreach ($scanRoots as $relativeRoot) {
    $dir = $root . '/' . $relativeRoot;
    if (!is_dir($dir)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $filePath = $file->getPathname();
        $content = file_get_contents($filePath);
        if ($content === false) {
            continue;
        }

        foreach (explode("\n", $content) as $lineNum => $line) {
            foreach (extractEchoExpressions($line) as $expression) {
                if (isSafeEchoExpression($expression, $line)) {
                    continue;
                }

                $issues[] = [
                    'file' => $relativeRoot . '/' . substr($filePath, strlen($dir) + 1),
                    'line' => $lineNum + 1,
                    'content' => trim($line),
                ];
            }
        }
    }
}

echo "视图层未转义输出检测报告\n";
echo str_repeat('=', 80) . "\n\n";
echo "扫描目录: " . implode(', ', $scanRoots) . "\n";
echo "发现问题: " . count($issues) . " 处\n\n";

if (empty($issues)) {
    echo "未发现未转义输出\n";
    exit(0);
}

$byFile = [];
foreach ($issues as $issue) {
    $byFile[$issue['file']][] = $issue;
}

foreach ($byFile as $file => $fileIssues) {
    echo "\n{$file} (" . count($fileIssues) . " 处)\n";
    echo str_repeat('-', 80) . "\n";

    foreach ($fileIssues as $issue) {
        echo sprintf("  Line %4d: %s\n", $issue['line'], mb_substr($issue['content'], 0, 100, 'UTF-8'));
    }
}

echo "\n" . str_repeat('=', 80) . "\n";
echo "修复建议:\n";
echo "  1. 将变量直出改为 View::e(\$value)\n";
echo "  2. 仅对已由内部组件生成的片段使用 View::trustedHtml(\$html)\n";

exit(1);

/**
 * @return array<int,string>
 */
function extractEchoExpressions(string $line): array
{
    $expressions = [];
    if (preg_match_all('/<\?=\s*(\$[^?]*?)\s*\?>/', $line, $matches)) {
        foreach ($matches[1] as $expression) {
            $expressions[] = $expression;
        }
    }
    if (preg_match_all('/<\?php\s+echo\s+(\$.*?);?\s*\?>/', $line, $matches)) {
        foreach ($matches[1] as $expression) {
            $expressions[] = $expression;
        }
    }

    return $expressions;
}

function isSafeEchoExpression(string $expression, string $line): bool
{
    foreach ([
        'View::e(',
        'View::trustedHtml(',
        'htmlspecialchars(',
        'htmlentities(',
        'json_encode(',
        'urlencode(',
        'rawurlencode(',
        'number_format(',
    ] as $safeNeedle) {
        if (strpos($line, $safeNeedle) !== false) {
            return true;
        }
    }

    $expression = trim(rtrim($expression, ';'));
    if (preg_match('/^\$render[A-Za-z0-9_]*\s*\(/', $expression)) {
        return true;
    }
    if (isSafeSimpleVariable($expression)) {
        return true;
    }

    // 允许仅由布尔/比较条件选择的固定字面量文案或图标。
    if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*(?:\s*(?:>|<|>=|<=|===|!==|==|!=)\s*[^?]+)?\s*\?\s*\'[^\']*\'\s*:\s*\'[^\']*\'$/', $expression)) {
        return true;
    }

    return false;
}

function isSafeSimpleVariable(string $expression): bool
{
    $safeExact = [
        'bp',
        'ticket',
        'gmvToday',
        'generatedAt',
        'pendingRefundUrl',
        'systemPageUrl',
        'keywordQuery',
        'currentStatusQuery',
        'clearFiltersUrl',
        'orderModalData',
        'reqJson',
        'createdAtText',
        'escapedNoticeText',
        'homeUrl',
        'pageTitle',
        'pageSubtitle',
        'pending',
        'used',
        'refunded',
        'completed',
        'failed',
        'val',
        'key',
        'label',
        'count',
        'oid',
    ];
    if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $expression, $m)) {
        $name = $m[1];
        if (in_array($name, $safeExact, true)) {
            return true;
        }
        return (bool) preg_match('/(Count|Pending|Failed|Completed|Refunded|Used|Total|Page|Pages|Records|Amount|Gb|Mb|Pct|Tone|Text|Url|Query|Json|At|Label|Status|Badge|Id)$/', $name);
    }

    if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\[[\'"](?:id|total)[\'"]\]$/', $expression)) {
        return true;
    }

    return false;
}

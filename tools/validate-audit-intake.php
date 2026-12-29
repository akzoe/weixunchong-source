<?php
declare(strict_types=1);

final class AuditIntakeValidator
{
    private const REQUIRED_FIELDS = [
        'affected_file_line' => ['affected file/line', 'affected file', 'file/line', 'location', '位置', '受影响文件/行', '文件/行'],
        'call_path' => ['call path', 'call chain', '调用路径', '调用链'],
        'prerequisite' => ['attack/failure prerequisite', 'attack prerequisite', 'failure prerequisite', 'prerequisite', '攻击/失败前提', '攻击前提', '失败前提', '前提条件'],
        'existing_defense' => ['existing defense', 'existing control', 'current defense', '现有防御', '已有防护', '现有保护', '现有控制'],
        'reproduction' => ['reproduction/test suggestion', 'repro/test suggestion', 'reproduction suggestion', 'test suggestion', '复现/测试建议', '复现建议', '测试建议'],
    ];

    private const SEVERITIES = ['critical', 'high'];

    /**
     * @return array<string,mixed>
     */
    public static function validateFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('Report file not found: ' . $path);
        }

        $text = file_get_contents($path);
        if ($text === false) {
            throw new RuntimeException('Unable to read report file: ' . $path);
        }

        return self::validateText($text, $path);
    }

    /**
     * @return array<string,mixed>
     */
    public static function validateText(string $text, string $source = '<memory>'): array
    {
        $blocks = self::parseCandidateBlocks($text);
        $summaryOnly = self::parseSummaryOnlyMentions($text, $blocks);
        $items = [];
        $counts = [
            'actionable' => 0,
            'backlog_unsupported' => 0,
            'backlog_summary_only' => count($summaryOnly),
        ];

        foreach ($blocks as $block) {
            $fields = self::extractFields($block['body']);
            $missing = self::missingFields($fields);
            $classification = empty($missing) ? 'actionable' : 'backlog_unsupported';
            $counts[$classification]++;

            $items[] = [
                'classification' => $classification,
                'severity' => $block['severity'],
                'title' => $block['title'],
                'line' => $block['line'],
                'missing_fields' => $missing,
            ];
        }

        foreach ($summaryOnly as $mention) {
            $items[] = [
                'classification' => 'backlog_summary_only',
                'severity' => $mention['severity'],
                'title' => $mention['title'],
                'line' => $mention['line'],
                'missing_fields' => array_keys(self::REQUIRED_FIELDS),
            ];
        }

        return [
            'source' => $source,
            'counts' => $counts,
            'items' => $items,
        ];
    }

    public static function template(): string
    {
        return implode("\n", [
            '### [High|Critical] Short candidate title',
            '**Affected file/line**: path/to/file.php:123',
            '**Call path**: entrypoint -> controller/service -> vulnerable branch',
            '**Attack/failure prerequisite**: concrete state, request, actor, race, or config needed',
            '**Existing defense**: checked guard/control, or "none found after checking <file/method>"',
            '**Reproduction/test suggestion**: smallest command, request, or PHPUnit/E2E case to confirm',
            '',
        ]);
    }

    /**
     * @param array<int,array{severity:string,title:string,line:int,body:string}> $blocks
     * @return array<int,array{severity:string,title:string,line:int}>
     */
    private static function parseSummaryOnlyMentions(string $text, array $blocks): array
    {
        $known = [];
        foreach ($blocks as $block) {
            $known[self::key($block['severity'], $block['title'])] = true;
        }

        $mentions = [];
        $lines = preg_split('/\R/u', $text) ?: [];
        foreach ($lines as $index => $line) {
            if (!preg_match('/^\s*[-*]\s*\*\*(Critical|High)\*\*\s*[:：]\s*(.+)$/iu', $line, $match)) {
                continue;
            }

            $severity = self::normalizeSeverity($match[1]);
            if ($severity === null) {
                continue;
            }

            foreach (self::splitSummaryTitles($match[2]) as $title) {
                $key = self::key($severity, $title);
                if (isset($known[$key])) {
                    continue;
                }
                $known[$key] = true;
                $mentions[] = [
                    'severity' => $severity,
                    'title' => $title,
                    'line' => $index + 1,
                ];
            }
        }

        return $mentions;
    }

    /**
     * @return array<int,string>
     */
    private static function splitSummaryTitles(string $text): array
    {
        $text = trim(strip_tags($text));
        $parts = preg_split('/[、；;]|(?:,\s+)/u', $text) ?: [];
        $titles = [];

        foreach ($parts as $part) {
            $part = trim($part);
            $part = preg_replace('/\s*[-—].*$/u', '', $part) ?? $part;
            if ($part !== '') {
                $titles[] = $part;
            }
        }

        return $titles;
    }

    /**
     * @return array<int,array{severity:string,title:string,line:int,body:string}>
     */
    private static function parseCandidateBlocks(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $blocks = [];
        $currentSeverity = null;
        $active = null;

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;

            if (preg_match('/^##\s+(.+)$/u', $line, $match)) {
                if ($active !== null) {
                    $blocks[] = $active;
                    $active = null;
                }
                $currentSeverity = self::severityFromSectionText($match[1]);
                continue;
            }

            if (preg_match('/^#{3,6}\s+(?:\d+[.、]\s*)?(?:\[(Critical|High)\]\s*)?(.+)$/iu', $line, $match)) {
                if ($active !== null) {
                    $blocks[] = $active;
                    $active = null;
                }

                $severity = isset($match[1]) && $match[1] !== ''
                    ? self::normalizeSeverity($match[1])
                    : ($currentSeverity ?: self::severityFromHeadingText($match[2]));

                if ($severity !== null) {
                    $active = [
                        'severity' => $severity,
                        'title' => self::normalizeTitle($match[2]),
                        'line' => $lineNumber,
                        'body' => '',
                    ];
                }
                continue;
            }

            if ($active !== null) {
                $active['body'] .= $line . "\n";
            }
        }

        if ($active !== null) {
            $blocks[] = $active;
        }

        return $blocks;
    }

    private static function severityFromSectionText(string $text): ?string
    {
        if (preg_match('/(Critical|High)/iu', $text, $match)) {
            return self::normalizeSeverity($match[1]);
        }

        return null;
    }

    private static function severityFromHeadingText(string $text): ?string
    {
        if (preg_match('/^\s*(Critical|High)\b/iu', $text, $match)) {
            return self::normalizeSeverity($match[1]);
        }

        return null;
    }

    private static function normalizeSeverity(string $severity): ?string
    {
        $severity = strtolower(trim($severity));
        return in_array($severity, self::SEVERITIES, true) ? ucfirst($severity) : null;
    }

    private static function normalizeTitle(string $title): string
    {
        $title = trim($title);
        $title = preg_replace('/\s*\([^)]*\)\s*$/u', '', $title) ?? $title;
        return trim($title);
    }

    /**
     * @return array<string,string>
     */
    private static function extractFields(string $body): array
    {
        $fields = [];
        $lines = preg_split('/\R/u', $body) ?: [];

        foreach ($lines as $line) {
            if (!preg_match('/^\s*(?:[-*]\s*)?(?:\*\*)?([^:*：]+?)(?:\*\*)?\s*[:：]\s*(.+?)\s*$/u', $line, $match)) {
                continue;
            }

            $field = self::canonicalField($match[1]);
            if ($field === null) {
                continue;
            }

            $value = trim($match[2]);
            if ($value === '' || self::isPlaceholder($value)) {
                continue;
            }

            $fields[$field] = $value;
        }

        return $fields;
    }

    private static function canonicalField(string $label): ?string
    {
        $label = strtolower(trim(str_replace(['**', '`'], '', $label)));
        foreach (self::REQUIRED_FIELDS as $field => $aliases) {
            foreach ($aliases as $alias) {
                if ($label === strtolower($alias)) {
                    return $field;
                }
            }
        }

        return null;
    }

    private static function isPlaceholder(string $value): bool
    {
        $normalized = strtolower(trim($value));
        return in_array($normalized, ['tbd', 'todo', 'n/a', 'na', '待补', '未确认', 'unknown', '?', '-'], true);
    }

    /**
     * @param array<string,string> $fields
     * @return array<int,string>
     */
    private static function missingFields(array $fields): array
    {
        $missing = [];
        foreach (array_keys(self::REQUIRED_FIELDS) as $field) {
            if (!isset($fields[$field])) {
                $missing[] = $field;
            }
        }

        if (isset($fields['affected_file_line']) && !self::hasFileLine($fields['affected_file_line'])) {
            $missing[] = 'affected_file_line';
        }

        return array_values(array_unique($missing));
    }

    private static function hasFileLine(string $value): bool
    {
        return preg_match('/(?:^|[\s`(])(?:[A-Za-z0-9_.-]+\/)*[A-Za-z0-9_.-]+\.[A-Za-z0-9_.-]+:[1-9][0-9]*(?:-[1-9][0-9]*)?(?:$|[\s`),;.])/u', $value) === 1;
    }

    private static function key(string $severity, string $title): string
    {
        return strtolower($severity) . ':' . preg_replace('/\s+/u', '', strtolower($title));
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = $_SERVER['argv'];
    array_shift($args);

    $json = false;
    $strict = false;
    $paths = [];

    foreach ($args as $arg) {
        if ($arg === '--json') {
            $json = true;
            continue;
        }
        if ($arg === '--strict') {
            $strict = true;
            continue;
        }
        if ($arg === '--template') {
            echo AuditIntakeValidator::template();
            exit(0);
        }
        if ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, "Usage: php tools/validate-audit-intake.php [--json] [--strict] [--template] <report.md>...\n");
            fwrite(STDOUT, "Unsupported High/Critical candidates are classified as backlog_unsupported.\n");
            exit(0);
        }
        $paths[] = $arg;
    }

    if ($paths === []) {
        fwrite(STDERR, "Usage: php tools/validate-audit-intake.php [--json] [--strict] [--template] <report.md>...\n");
        exit(2);
    }

    $results = [];
    $hasUnsupported = false;

    try {
        foreach ($paths as $path) {
            $result = AuditIntakeValidator::validateFile($path);
            $counts = $result['counts'];
            $hasUnsupported = $hasUnsupported
                || $counts['backlog_unsupported'] > 0
                || $counts['backlog_summary_only'] > 0;
            $results[] = $result;
        }
    } catch (RuntimeException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(2);
    }

    if ($json) {
        echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        foreach ($results as $result) {
            $counts = $result['counts'];
            echo "Audit intake validation: {$result['source']}\n";
            echo "actionable: {$counts['actionable']}\n";
            echo "backlog_unsupported: {$counts['backlog_unsupported']}\n";
            echo "backlog_summary_only: {$counts['backlog_summary_only']}\n";

            foreach ($result['items'] as $item) {
                if ($item['classification'] === 'actionable') {
                    continue;
                }
                $missing = implode(',', $item['missing_fields']);
                echo "- {$item['classification']} {$item['severity']} line {$item['line']}: {$item['title']} missing {$missing}\n";
            }
        }
    }

    exit($strict && $hasUnsupported ? 1 : 0);
}

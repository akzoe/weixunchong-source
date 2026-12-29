<?php
declare(strict_types=1);

final class MigrationTablePolicy
{
    public static function assertOwned(string $statement, string $filename): void
    {
        $sql = (string) preg_replace('/--[^\n]*(\n|$)|#[^\n]*(\n|$)|\/\*.*?\*\//s', ' ', $statement);
        $targets = [];
        $identifier = '((?:`[^`]+`|[A-Za-z0-9_$]+)(?:\s*\.\s*(?:`[^`]+`|[A-Za-z0-9_$]+))?)';
        $writePatterns = [
            '/\b(?:CREATE\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|DROP\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+EXISTS)?|INSERT\s+(?:IGNORE\s+)?(?:INTO\s+)?|REPLACE\s+(?:INTO\s+)?|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?|RENAME\s+TABLE)\s+' . $identifier . '/i',
            '/\bUPDATE\s+' . $identifier . '\s+SET\b/i',
            '/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+`?[A-Za-z0-9_$]+`?\s+ON\s+' . $identifier . '/i',
        ];

        $hasWriteSyntax = preg_match(
            '/\b(?:CREATE\s+(?:TEMPORARY\s+)?TABLE|ALTER\s+TABLE|DROP\s+(?:TEMPORARY\s+)?TABLE|INSERT|REPLACE|UPDATE|DELETE|TRUNCATE|RENAME\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX)\b/i',
            $sql
        ) === 1;
        foreach ($writePatterns as $pattern) {
            if (preg_match_all($pattern, $sql, $matches)) {
                foreach ($matches[1] as $token) {
                    $targets[] = self::normalizeIdentifier($token);
                }
            }
        }
        if (preg_match_all('/\bRENAME\s+TABLE\s+(.+?)(?:;|$)/is', $sql, $renameMatches)) {
            foreach ($renameMatches[1] as $renameList) {
                if (preg_match_all('/(?:^|,)\s*' . $identifier . '\s+TO\s+' . $identifier . '/i', $renameList, $pairs)) {
                    $targets = array_merge($targets, array_map([self::class, 'normalizeIdentifier'], $pairs[1]));
                    $targets = array_merge($targets, array_map([self::class, 'normalizeIdentifier'], $pairs[2]));
                }
            }
        }
        if (preg_match_all('/\bDROP\s+TABLE(?:\s+IF\s+EXISTS)?\s+(.+?)(?:;|$)/is', $sql, $dropMatches)) {
            foreach ($dropMatches[1] as $dropList) {
                foreach (preg_split('/\s*,\s*/', trim($dropList)) ?: [] as $token) {
                    if (preg_match('/^' . $identifier . '$/i', $token, $match)) {
                        $targets[] = self::normalizeIdentifier($match[1]);
                    }
                }
            }
        }

        if ($hasWriteSyntax && $targets === []) {
            throw new RuntimeException("Migration {$filename} has an unrecognized write target");
        }

        foreach (array_unique($targets) as $table) {
            if (preg_match('/^wx_[a-z0-9_]+$/', $table) !== 1) {
                throw new RuntimeException("Migration {$filename} targets non-owned table: {$table}");
            }
        }
    }

    private static function normalizeIdentifier(string $token): string
    {
        return strtolower(str_replace(['`', ' '], '', trim($token)));
    }
}

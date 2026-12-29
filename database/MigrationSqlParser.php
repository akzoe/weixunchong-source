<?php
declare(strict_types=1);

final class MigrationSqlParser
{
    /** @return string[] */
    public static function statements(string $sql): array
    {
        $delimiter = ';';
        $buffer = '';
        $statements = [];
        $lines = preg_split('/\r\n|\n|\r/', $sql) ?: [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*(--(?:\s|$)|#)/', $line) === 1) {
                continue;
            }
            if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $matches)) {
                self::append($statements, $buffer);
                $buffer = '';
                $delimiter = $matches[1];
                continue;
            }

            $buffer .= $line . "\n";
            while (($position = self::findDelimiterOutsideQuotedText($buffer, $delimiter)) !== null) {
                self::append($statements, substr($buffer, 0, $position));
                $buffer = substr($buffer, $position + strlen($delimiter));
            }
        }
        self::append($statements, $buffer);

        return $statements;
    }

    private static function findDelimiterOutsideQuotedText(string $sql, string $delimiter): ?int
    {
        if ($delimiter === '') {
            return null;
        }

        $length = strlen($sql);
        $delimiterLength = strlen($delimiter);
        $quote = null;
        for ($position = 0; $position <= $length - $delimiterLength; $position++) {
            $character = $sql[$position];
            if ($quote !== null) {
                if ($character === '\\') {
                    $position++;
                    continue;
                }
                if ($character !== $quote) {
                    continue;
                }
                if ($position + 1 < $length && $sql[$position + 1] === $quote) {
                    $position++;
                    continue;
                }
                $quote = null;
                continue;
            }

            if ($character === "'" || $character === '"' || $character === '`') {
                $quote = $character;
                continue;
            }
            if (substr_compare($sql, $delimiter, $position, $delimiterLength) === 0) {
                return $position;
            }
        }

        return null;
    }

    /** @param string[] $statements */
    private static function append(array &$statements, string $candidate): void
    {
        $statement = trim($candidate);
        if ($statement === '') {
            return;
        }
        $withoutBlocks = preg_replace('/\/\*.*?\*\//s', '', $statement);
        if (trim((string) $withoutBlocks) !== '') {
            $statements[] = $statement;
        }
    }
}

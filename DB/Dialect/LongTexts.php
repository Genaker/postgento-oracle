<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Long texts (CLOB) in DISTINCT, GROUP BY, ORDER BY and comparisons.
 *
 * Oracle ends such a query with an error, and only then it is corrected. A text that is returned is never cut: a text
 * over 32,767 bytes in GROUP BY stays an error. Conditions and sorting use the first 8,000 letters.
 */
class LongTexts
{
    private const TOKENS = '/\'(?:[^\']|\'\')*\'|"[^"]*"(?:\s*\.\s*(?:"[^"]*"|\w+))?|`[^`]*`(?:\s*\.\s*(?:`[^`]*`|\w+))?'
        . '|[a-z_]\w*(?:\s*\.\s*(?:"[^"]*"|`[^`]*`|\w+))?|[(),]/i';

    /** The texts of the result are compared too */
    private const UNIQUE = '/\bselect\s+distinct\b|\bgroup\s+by\b|\bunion\b(?!\s+all\b)|\b(?:min|max|any_value)\s*\(/i';

    private const CLAUSES = [
        'select', 'distinct', 'from', 'where', 'on', 'having', 'group', 'order', 'set', 'union', 'using', 'join',
    ];

    /** The end of a long text that was made short for a comparison */
    private const SHORTENED = ') collate binary_ci';

    /** The clauses in which only the start of the text is needed */
    private const CONDITIONS = ['where', 'on', 'having', 'order'];

    /** The question about the columns is a query with LIKE too */
    private bool $isReading = false;

    public function __construct(private readonly ColumnKinds $columnKinds)
    {
    }

    /**
     * Correct a query
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function correct(string $sql, callable $describe): string
    {
        $kinds = $this->columnKinds->read($sql, $describe);
        // Not only by the names without a table: a number of another table can have the same name
        if (!in_array(ColumnKinds::LONG_TEXT, array_merge(...array_map('array_values', array_values($kinds))), true)) {
            return $sql;
        }
        $isUnique = (bool) preg_match(self::UNIQUE, $sql);
        preg_match_all(self::TOKENS, $sql, $matches, PREG_OFFSET_CAPTURE);
        $result = '';
        $end = 0;
        $clauses = [''];
        $before = '';
        $isLong = false;
        $aliases = [];
        foreach ($matches[0] as $i => [$token, $offset]) {
            $word = strtolower($token);
            $after = strtolower($matches[0][$i + 1][0] ?? '');
            if ($token === ',' && count($clauses) === 1) {
                $isLong = false;
            } elseif ($before === 'as' && $isLong && !$isUnique && $clauses === ['select']) {
                $aliases[trim($word, '"`')] = true;
            }
            if ($token === '(') {
                $clauses[] = end($clauses);
            } elseif ($token === ')' && count($clauses) > 1) {
                array_pop($clauses);
            } elseif (in_array($word, self::CLAUSES, true)) {
                $clauses[count($clauses) - 1] = $word === 'distinct' ? 'select' : $word;
            } elseif ($token[0] !== "'" && $before !== 'as' && $after !== '('
                && ($sql[$offset - 1] ?? '') !== ':' // a parameter can have the name of a column
                && $this->columnKinds->of($token, $kinds) === ColumnKinds::LONG_TEXT
                && !preg_match('/\b(?:to_char|dbms_lob\.substr)\($/', substr($sql, max(0, $offset - 20), min(20, $offset)))
            ) {
                $isLong = $isLong || in_array($before, ['select', ',', 'then', 'else'], true);
                $text = $this->text($token, end($clauses), $isUnique);
                if ($text !== $token && in_array($before, ['select', 'distinct', ','], true)
                    && end($clauses) === 'select' && in_array($after, [',', 'from'], true)
                    && $this->isColumn($matches[0], $i)
                ) {
                    $parts = explode('.', $token);
                    $text .= ' AS "' . trim(end($parts), " \"`\n") . '"';
                }
                $result .= substr($sql, $end, $offset - $end) . $text;
                $end = $offset + strlen($token);
            } elseif ($clauses === ['order'] && isset($aliases[trim($word, '"`')])) {
                // Sorted by the name that the long text has in the result
                $result .= substr($sql, $end, $offset - $end) . $this->text($token, 'order', false);
                $end = $offset + strlen($token);
            }
            $before = $word;
        }
        return $result . substr($sql, $end);
    }

    /**
     * Search in long texts without regard to the letter case, as in MySQL: Oracle gives no error there
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function ignoreCase(string $sql, callable $describe): string
    {
        if ($this->isReading || stripos($sql, 'like') === false) {
            return $sql;
        }
        $kinds = null;
        return (string) preg_replace_callback(
            '/(?<![\w."`])((?:["`]?\w+["`]?\s*\.\s*)?["`]?[a-z_]\w*["`]?)(\s+(?:not\s+)?like\s+)'
            . '(\'(?:[^\']|\'\')*\'|\?|:\w+)/i',
            function (array $match) use ($sql, $describe, &$kinds): string {
                $kinds ??= $this->kinds($sql, $describe);
                return $this->columnKinds->of($match[1], $kinds) === ColumnKinds::LONG_TEXT
                    ? "lower($match[1])$match[2]lower($match[3])"
                    : $match[0];
            },
            $sql
        );
    }

    /**
     * DISTINCT for texts that are too long for it: they are the same if the length and the first 32,000 letters are
     */
    public function distinct(string $sql): string
    {
        $level = '(?:[^()\']|\'(?:[^\']|\'\')*\'|(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\)))';
        if (!preg_match("/^\\s*select\\s+distinct\\s(?<columns>$level+?)\\s(?<from>from\\s.*)$/is", $sql, $match)
            || !str_contains($match['columns'], self::SHORTENED)
            || preg_match('/\b(?:order\s+by|group\s+by|union|fetch)\b/i', $match['from'])
        ) {
            return $sql;
        }
        preg_match_all("/(?:(?!,)$level)+/s", $match['columns'], $columns);
        $names = $values = $keys = [];
        foreach ($columns[0] as $column) {
            if (!preg_match('/^\s*(?<value>.*?)(?:\s+as\s+"?(?<alias>\w+)"?)?\s*$/is', $column, $part)) {
                return $sql;
            }
            $value = $part['value'];
            $names[] = $name = '"' . ($part['alias'] ?? trim((string) strrchr('.' . $value, '.'), '."`')) . '"';
            if (str_ends_with($value, self::SHORTENED)) {
                $value = substr($value, strlen('to_char('), -strlen(self::SHORTENED));
                $keys[] = "dbms_lob.getlength($value)";
                foreach ([1, 8001, 16001, 24001] as $start) {
                    $keys[] = "dbms_lob.substr($value, 8000, $start) collate binary_ci";
                }
            } else {
                $keys[] = $value;
            }
            $values[] = "$value AS $name";
        }
        return 'SELECT ' . implode(', ', $names) . ' FROM (SELECT ' . implode(', ', $values)
            . ', ROW_NUMBER() OVER (PARTITION BY ' . implode(', ', $keys) . ' ORDER BY NULL) AS "same_text" '
            . $match['from'] . ') "texts" WHERE "same_text" = 1';
    }

    /**
     * Read values as long texts where castToText() has made short ones: the values of attributes are read in this way
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function widen(string $sql, callable $describe): string
    {
        $level = '(?:[^()\']|\'(?:[^\']|\'\')*\'|(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\)))';
        preg_match_all("/(?:(?!\\bunion\\s+all\\b)$level)+|\\bunion\\s+all\\b/is", $sql, $parts);
        if (implode('', $parts[0]) !== $sql) {
            return $sql;
        }
        return implode(' ', array_map(
            fn (string $part) => $this->distinct($this->widenPart($part, $describe)),
            $parts[0]
        ));
    }

    /**
     * Read the values of one select as long texts
     */
    private function widenPart(string $sql, callable $describe): string
    {
        $isDistinct = (bool) preg_match('/^\s*select\s+distinct\b/i', $sql);
        $column = '["`]?\w+["`]?\.["`]?\w+["`]?';
        return (string) preg_replace_callback(
            "/\\bTO_CHAR\\((?:($column)(,\\s*'[^']*')?|(CASE\\s(?:(?!\\b(?:TO_CHAR|CASE|END)\\b).)*\\sEND))\\)/s",
            function (array $match) use ($sql, $describe, $isDistinct, $column): string {
                $offset = $match[0][1];
                if ($match[1][0] !== null) {
                    $text = $this->longText($sql, $offset, $match[1][0], (string) $match[2][0], $describe);
                } else {
                    $text = (string) preg_replace_callback(
                        "/(\\b(?:THEN|ELSE)\\s+)($column)(?=\\s+(?:WHEN|ELSE|END)\\b)/",
                        fn (array $value) => $value[1]
                            . ($this->longText($sql, $offset, $value[2], '', $describe) ?? $value[2]),
                        $match[3][0],
                        count: $count
                    );
                    // All the values have to be long texts, or none
                    $text = $count === preg_match_all('/\b(?:THEN|ELSE)\b/', $match[3][0]) ? $text : null;
                }
                // DISTINCT takes no long texts: distinct() knows them by this
                return match (true) {
                    $text === null => $match[0][0],
                    $isDistinct => "to_char($text" . self::SHORTENED,
                    default => $text,
                };
            },
            $sql,
            flags: PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL
        );
    }

    /**
     * Get a column as a long text, null if its table is not known
     */
    private function longText(string $sql, int $offset, string $name, string $pattern, callable $describe): ?string
    {
        // The parts of a UNION have the same alias for different tables
        $from = '/\b(?:FROM|JOIN)\s+["`]?\w+["`]?\s+(?:AS\s+)?["`]?' . trim(strstr($name, '.', true), '"`') . '["`]?(?!\w)/i';
        if (!preg_match($from, $sql, $table, 0, $offset)) {
            return null;
        }
        return match ($this->columnKinds->of($name, $this->columnKinds->read($table[0], $describe))) {
            ColumnKinds::LONG_TEXT => $name,
            ColumnKinds::TEXT => "to_clob($name collate using_nls_comp)",
            default => "to_clob(to_char($name$pattern))",
        };
    }

    /**
     * Get the text that Oracle can compare
     */
    private function text(string $name, string $clause, bool $isUnique): string
    {
        if ($isUnique && in_array($clause, ['select', 'group', 'order', 'having'], true)) {
            return "to_char($name" . self::SHORTENED;
        }
        return in_array($clause, self::CONDITIONS, true)
            ? "dbms_lob.substr($name, 8000, 1) collate binary_ci"
            : $name;
    }

    /**
     * Get the kinds of the columns in the query
     */
    private function kinds(string $sql, callable $describe): array
    {
        $this->isReading = true;
        try {
            return $this->columnKinds->read($sql, $describe);
        } finally {
            $this->isReading = false;
        }
    }

    /**
     * Whether the word is a column of the result itself, not a parameter of a function
     */
    private function isColumn(array $tokens, int $position): bool
    {
        $depth = 0;
        while (--$position >= 0) {
            $token = strtolower($tokens[$position][0]);
            $depth += ['(' => -1, ')' => 1][$token] ?? 0;
            if ($depth < 0) {
                return false;
            }
            if ($depth === 0 && $token === 'select') {
                return true;
            }
        }
        return false;
    }
}

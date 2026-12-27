<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Functions of MySQL that Magento and extensions write into the text of a query.
 *
 * The query is translated only after Oracle refused it, so all others cost nothing.
 */
class MysqlFunctions
{
    private const CALL = '/\'(?:[^\']|\'\')*\'(*SKIP)(*FAIL)'
        . '|(?<![\w."`$])(IFNULL|IF|GROUP_CONCAT|CONCAT_WS|TIMESTAMPDIFF|UTC_TIMESTAMP|UNIX_TIMESTAMP|TIME_TO_SEC)\s*\(/i';

    private const CONDITION = '/[<>=]|\b(?:is|like|in|between|and|or|not|exists)\b/i';

    /** Words of three letters and more that InnoDB does not search */
    private const USUAL_WORDS = ['about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'was', 'what', 'when',
        'where', 'who', 'will', 'with', 'und', 'www'];

    private const TEXT_SEARCH = '/\bMATCH\s*\(([^()]*)\)\s*AGAINST\s*\(\s*(\'(?:[^\']|\'\')*\'|chr\(0\))(\s+(?:IN|WITH)\b[^)]*)?\s*\)/i';

    /** A text, then what MySQL alone writes without the brackets of a function */
    private const REGEXP = '/(\'(?:[^\']|\'\')*\')(*SKIP)(*FAIL)'
        . '|(?<![\w."`])(?<binary>BINARY\s+)?(?<value>[\w."`]+)\s+(?<not>NOT\s+)?(?:REGEXP|RLIKE)\s+(?<pattern>\?|:\w+|(?1))/i';
    private const INDEX_HINT = '/\'(?:[^\']|\'\')*\'(*SKIP)(*FAIL)|\b(?:FORCE|USE|IGNORE)\s+INDEX\s*\([^()]*\)/i';
    /** Oracle has no AS between a table and its short name */
    private const TABLE_AS = '/\'(?:[^\']|\'\')*\'(*SKIP)(*FAIL)|\b((?:FROM|JOIN)\s+[\w."`]+'
        . '|(?:FROM|JOIN)\s*(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?2))*\)))\s+AS\s+(?=[\w"`])/i';
    /** DELETE of a part of the rows */
    /** The limit of a select, which can stand in brackets */
    private const LIMIT = '/\'(?:[^\']|\'\')*\'(*SKIP)(*FAIL)|"[^"]*"(*SKIP)(*FAIL)'
        . '|\bLIMIT\s+(?<first>\d+)(?:\s*(?<sign>,|\bOFFSET\b)\s*(?<second>\d+))?(?=\s*(?:\)|;|$))/i';
    private const DELETE_LIMIT = '/^(\s*DELETE\s+FROM\s+[\w."`]+)(?:\s+WHERE\s+((?:(?!\bORDER\s+BY\b).)*?))?\s+LIMIT\s+(\d+)\s*$/is';
    /** The number of FIND_IN_SET as a whole condition */
    private const FOUND_IN_SET = '/\b(?:WHERE|AND|OR|NOT|ON|WHEN|HAVING)\b[\s(]*\bFIND_IN_SET\s*(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\))'
        . '(?!\s*(?:[<>=!+*\/-]|IS\b|IN\b|BETWEEN\b))/i';

    /**
     * Translate a query, the same text is returned if there is nothing to translate
     */
    public function translate(string $sql): string
    {
        $sql = (string) preg_replace_callback(
            self::TEXT_SEARCH,
            fn (array $match): string => $this->search(explode(',', $match[1]), $match[2] === EmptyText::SQL ? '' : substr($match[2], 1, -1), $match[3] ?? ''),
            $sql
        );
        $sql = (string) preg_replace_callback(
            self::REGEXP,
            static fn (array $match): string => (trim($match['not']) === '' ? '' : 'NOT ')
                . "REGEXP_LIKE($match[value], $match[pattern], '" . ($match['binary'] === '' ? 'i' : 'c') . "')",
            $sql
        );
        $sql = (string) preg_replace_callback(
            self::DELETE_LIMIT,
            static fn (array $match): string => $match[1] . ' WHERE ' . ($match[2] === '' ? '' : "($match[2]) AND ") . "rownum <= $match[3]",
            $sql
        );
        $sql = (string) preg_replace_callback(
            self::LIMIT,
            static fn (array $match): string => match ($match['sign'] ?? '') {
                '' => "FETCH NEXT $match[first] ROWS ONLY",
                ',' => "OFFSET $match[first] ROWS FETCH NEXT $match[second] ROWS ONLY",
                default => "OFFSET $match[second] ROWS FETCH NEXT $match[first] ROWS ONLY",
            },
            $sql
        );
        $sql = (string) preg_replace([self::INDEX_HINT, self::TABLE_AS, self::FOUND_IN_SET], ['', '$1 ', '$0 > 0'], $sql);
        $from = 0;
        while (preg_match(self::CALL, $sql, $match, PREG_OFFSET_CAPTURE, $from)) {
            $start = $match[0][1];
            $open = $start + strlen($match[0][0]);
            $arguments = $this->arguments($sql, $open, $end);
            $new = $arguments === null ? null : $this->call(strtoupper($match[1][0]), $arguments);
            if ($new === null) {
                $from = $open;
                continue;
            }
            // The arguments may have such functions too, so the search goes on from the same place
            $sql = substr($sql, 0, $start) . $new . substr($sql, $end);
            $from = $start;
        }
        return (string) preg_replace(
            '/\'(?:[^\']|\'\')*\'(*SKIP)(*FAIL)|\binterval\s+(\d+)\s+(second|minute|hour|day|month|year)\b/i',
            "interval '$1' $2",
            $sql
        );
    }

    /**
     * MySQL takes "product" for a text. Only the name that Oracle did not find is changed, and only in a comparison.
     */
    public function quotedText(string $sql, string $error): string
    {
        if (!preg_match('/ORA-00904: "([^"]+)": invalid identifier/', $error, $match)) {
            return $sql;
        }
        return (string) preg_replace_callback(
            '/((?:[<>=]|\bLIKE)\s*)"(' . preg_quote($match[1], '/') . ')"(?!\s*\.)/i',
            static fn (array $found): string => $found[1] . "'" . str_replace("'", "''", $found[2]) . "'",
            $sql
        );
    }

    /**
     * A column can be a whole condition in MySQL: a text is the number it starts with, and 0 is false
     */
    public function textConditions(string $sql): string
    {
        $name = '(?:"?\w+"?\.)?"?[a-z_]\w*"?';
        return (string) preg_replace(
            '/\'(?:[^\']|\'\')*\'(*SKIP)(*FAIL)|\bBETWEEN\s+\S+\s+AND\b(*SKIP)(*FAIL)'
            . '|(\b(?:WHERE|AND|OR|NOT|ON|WHEN|HAVING)\s*\(\s*|\b(?:WHERE|AND|OR|WHEN|HAVING)\s+)(?!NOT\b|EXISTS\b)(' . $name . ')'
            . '(?=\s*(?:\)|$|(?:AND|OR|THEN|GROUP|ORDER|FETCH)\b))/i',
            "$1nvl(to_number(regexp_substr($2, '^\s*[-+]?\d+(\.\d+)?')), 0) <> 0",
            $sql
        );
    }

    /**
     * Search words in columns.
     *
     * Without a mode (lists of the admin) a part of a word is found too, and every word must be in one of the columns.
     * With a mode (synonyms) it is as in MySQL: one word is enough, and only whole words are found.
     */
    private function search(array $columns, string $text, string $mode): string
    {
        if ($mode !== '') {
            return $this->searchWholeWords($columns, $text);
        }
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $conditions = [];
        foreach ($words as $word) {
            $word = "'%" . addcslashes($word, '%_\\') . "%' ESCAPE '\\'";
            $conditions[] = '(' . implode(
                ' OR ',
                array_map(static fn (string $column) => trim($column) . ' LIKE ' . $word, $columns)
            ) . ')';
        }
        return $conditions ? '(' . implode(' AND ', $conditions) . ')' : '(1 = 0)';
    }

    /**
     * MySQL does not keep words shorter than three letters and the most usual words in its index
     */
    private function searchWholeWords(array $columns, string $text): string
    {
        $words = array_filter(
            preg_split('/[^\p{L}\p{N}_]+/u', $text, -1, PREG_SPLIT_NO_EMPTY),
            static fn (string $word): bool => mb_strlen($word) > 2 && !in_array(mb_strtolower($word), self::USUAL_WORDS, true)
        );
        if (!$words) {
            return '(1 = 0)';
        }
        $pattern = "'(^|[^[:alnum:]_])(" . implode('|', array_unique($words)) . ")([^[:alnum:]_]|$)', 'i'";
        return '(' . implode(
            ' OR ',
            array_map(static fn (string $column) => 'REGEXP_LIKE(' . trim($column) . ", $pattern)", $columns)
        ) . ')';
    }

    /**
     * Write one function for Oracle
     */
    private function call(string $name, array $arguments): ?string
    {
        $count = count($arguments);
        return match (true) {
            $name === 'IFNULL' && $count === 2 => "NVL($arguments[0], $arguments[1])",
            $name === 'IF' && $count === 3 => 'CASE WHEN ' . $this->condition($arguments[0])
                . " THEN $arguments[1] ELSE $arguments[2] END",
            $name === 'UTC_TIMESTAMP' => 'sys_extract_utc(systimestamp)',
            $name === 'TIME_TO_SEC' => $this->secondsBetween($arguments[0]),
            $name === 'UNIX_TIMESTAMP' => $this->seconds($arguments[0] ?? ''),
            $name === 'TIMESTAMPDIFF' && $count === 3 => $this->difference(...$arguments),
            $name === 'CONCAT_WS' && $count > 1 => $this->joined($arguments),
            $name === 'GROUP_CONCAT' => $this->grouped(implode(', ', $arguments)),
            default => null,
        };
    }

    /**
     * In MySQL a number is a condition too
     */
    private function condition(string $sql): string
    {
        return preg_match(self::CONDITION, $sql) ? $sql : "$sql <> 0";
    }

    /**
     * Only whole units count. A timestamp plus 0 is a date, and two dates give a number of days.
     */
    private function difference(string $unit, string $from, string $to): ?string
    {
        $parts = ['SECOND' => 86400, 'MINUTE' => 1440, 'HOUR' => 24, 'DAY' => 1][strtoupper($unit)] ?? null;
        return $parts === null
            ? null
            : "trunc(round((($to + 0) - ($from + 0)) * 86400) / " . 86400 / $parts . ')';
    }

    /**
     * TIME_TO_SEC(TIMEDIFF(to, from))
     */
    private function secondsBetween(string $sql): ?string
    {
        if (!preg_match('/^TIMEDIFF\s*\(/i', $sql, $match)) {
            return null;
        }
        $arguments = $this->arguments($sql, strlen($match[0]), $end);
        return count($arguments ?? []) === 2 ? $this->difference('SECOND', $arguments[1], $arguments[0]) : null;
    }

    /**
     * Seconds since 1970. Magento keeps all times in UTC.
     */
    private function seconds(string $time): string
    {
        // A started second does not count, but a timestamp plus 0 rounds it up
        $time = $time === ''
            ? "to_timestamp(to_char(sys_extract_utc(systimestamp), 'YYYY-MM-DD HH24:MI:SS'), 'YYYY-MM-DD HH24:MI:SS')"
            : "to_timestamp($time)";
        return "round((($time + 0) - to_date('1970-01-01', 'YYYY-MM-DD')) * 86400)";
    }

    /**
     * CONCAT_WS leaves out the values that are null
     */
    private function joined(array $arguments): string
    {
        $separator = $this->text(array_shift($arguments));
        $all = implode(' || ', array_map(static fn (string $value) => "nvl2($value, $separator || $value, null)", $arguments));
        return "substr($all, length($separator) + 1)";
    }

    private function grouped(string $sql): string
    {
        $separator = "','";
        if (preg_match('/^(.*?)\s+separator\s+(\'(?:[^\']|\'\')*\'|"[^"]*")\s*$/is', $sql, $match)) {
            [, $sql, $separator] = $match;
        }
        $order = null;
        if (preg_match('/^(.*)\s+order\s+by\s+(.*)$/is', $sql, $match)) {
            [, $sql, $order] = $match;
        }
        $order ??= preg_replace('/^\s*distinct\s+/i', '', $sql);
        return "LISTAGG($sql, " . $this->text($separator) . ") WITHIN GROUP (ORDER BY $order)";
    }

    /**
     * In MySQL a text can stand in double quotes
     */
    private function text(string $sql): string
    {
        return $sql[0] === '"' ? "'" . str_replace("'", "''", substr($sql, 1, -1)) . "'" : $sql;
    }

    /**
     * Read the arguments of a function up to its closing parenthesis
     */
    private function arguments(string $sql, int $open, ?int &$end): ?array
    {
        $arguments = [];
        $depth = 0;
        $start = $open;
        preg_match_all('/\'(?:[^\']|\'\')*\'|"[^"]*"|`[^`]*`|[(),]/', $sql, $matches, PREG_OFFSET_CAPTURE, $open);
        foreach ($matches[0] as [$token, $offset]) {
            if ($token === '(') {
                $depth++;
            } elseif ($depth === 0 && ($token === ',' || $token === ')')) {
                $arguments[] = trim(substr($sql, $start, $offset - $start));
                $start = $offset + 1;
                if ($token === ')') {
                    $end = $start;
                    return $arguments;
                }
            } elseif ($token === ')') {
                $depth--;
            }
        }
        return null;
    }
}

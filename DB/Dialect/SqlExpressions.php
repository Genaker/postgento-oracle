<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;

/**
 * The SQL expressions of AdapterInterface in the SQL of Oracle
 */
class SqlExpressions
{
    private const DATE_PARTS = [
        '%Y' => 'YYYY', '%y' => 'YY', '%m' => 'MM', '%d' => 'DD', '%H' => 'HH24', '%h' => 'HH12', '%i' => 'MI',
        '%s' => 'SS', '%S' => 'SS', '%M' => 'FMMonthFM', '%b' => 'Mon', '%W' => 'FMDayFM', '%a' => 'Dy', '%p' => 'AM',
        '%j' => 'DDD', '%e' => 'FMDDFM', '%c' => 'FMMMFM', '%T' => 'HH24:MI:SS', '%u' => 'IW',
    ];

    private const CONDITIONS = [
        'eq' => '{{fieldName}} = ?',
        'neq' => '{{fieldName}} != ?',
        'like' => '{{fieldName}} LIKE ?',
        'nlike' => '{{fieldName}} NOT LIKE ?',
        'in' => '{{fieldName}} IN(?)',
        'nin' => '{{fieldName}} NOT IN(?)',
        'is' => '{{fieldName}} IS ?',
        'notnull' => '{{fieldName}} IS NOT NULL',
        'null' => '{{fieldName}} IS NULL',
        'gt' => '{{fieldName}} > ?',
        'lt' => '{{fieldName}} < ?',
        'gteq' => '{{fieldName}} >= ?',
        'lteq' => '{{fieldName}} <= ?',
        'finset' => "INSTR(',' || {{fieldName}} || ',', ',' || ? || ',') > 0",
        'nfinset' => "INSTR(',' || {{fieldName}} || ',', ',' || ? || ',') = 0",
        'regexp' => 'REGEXP_LIKE({{fieldName}}, ?)',
        'from' => '{{fieldName}} >= ?',
        'to' => '{{fieldName}} <= ?',
        'seq' => null,
        'sneq' => null,
    ];

    /**
     * Build a condition with two results
     */
    public function check(mixed $expression, mixed $true, mixed $false): \Zend_Db_Expr
    {
        [$true, $false] = [
            $this->conditionToNumber($this->largestNumber($true), $false),
            $this->conditionToNumber($this->largestNumber($false), $true),
        ];
        return new \Zend_Db_Expr(sprintf('CASE WHEN (%s) THEN %s ELSE %s END', $expression, $true, $false));
    }

    /**
     * A condition is a number in MySQL. Both results of CASE must have one type in Oracle.
     */
    private function conditionToNumber(mixed $value, mixed $other): mixed
    {
        if ($value instanceof Select || $other instanceof Select
            || !is_numeric((string) $other) || is_numeric((string) $value)
        ) {
            return $value;
        }
        // What is inside of brackets, quotes and CASE does not decide what the whole expression returns.
        $outer = preg_replace(
            [
                "/'[^']*+(?:''[^']*+)*+'/",
                '/(\((?:[^()]++|(?1))*+\))/',
                '/\bCASE\b(?:(?!\b(?:CASE|END)\b).)*+(?:(?R)(?:(?!\b(?:CASE|END)\b).)*+)*+\bEND\b/is',
            ],
            ["''", '()', 'x'],
            (string) $value
        );
        return preg_match('/[=<>]|\b(?:AND|OR|IS|IN|LIKE|BETWEEN)\b/i', (string) $outer)
            ? "CASE WHEN $value THEN 1 ELSE 0 END"
            : $value;
    }

    /**
     * Magento writes "no limit" as ~0, the largest number of MySQL
     */
    private function largestNumber(mixed $value): mixed
    {
        return (string) $value === '~0' ? '18446744073709551615' : $value;
    }

    /**
     * Replace NULL
     */
    public function ifNull(mixed $expression, mixed $value): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(sprintf('COALESCE((%s), %s)', $expression, $this->largestNumber($value)));
    }

    /**
     * Build CASE
     */
    public function caseSql(string $name, array $results, mixed $default): \Zend_Db_Expr
    {
        $sql = 'CASE ' . $name;
        foreach ($results as $case => $result) {
            $sql .= ' WHEN ' . $case . ' THEN ' . $result;
        }
        return new \Zend_Db_Expr($sql . ($default === null ? '' : ' ELSE ' . $default) . ' END');
    }

    /**
     * Join texts. As in MySQL, without a separator the result is NULL if one of them is, with it NULL is left out.
     */
    public function concat(AdapterInterface $adapter, array $data, ?string $separator): \Zend_Db_Expr
    {
        $data = array_map('strval', array_values($data));
        if ($separator !== null) {
            $quoted = $adapter->quote($separator);
            $parts = array_map(fn (string $item) => "CASE WHEN $item IS NOT NULL THEN $quoted || $item END", $data);
            $sql = sprintf('SUBSTR(%s, %d)', implode(' || ', $parts), mb_strlen($separator) + 1);
            return new \Zend_Db_Expr($this->withoutEmptyMarks($sql));
        }
        $sql = $this->withoutEmptyMarks(implode(' || ', $data));
        $unknown = array_filter($data, static fn (string $item) => !preg_match("/^'(?:[^']|'')*'$/", $item));
        if (!$unknown) {
            return new \Zend_Db_Expr($sql);
        }
        $conditions = implode(' OR ', array_map(static fn (string $item) => "$item IS NULL", $unknown));
        // Magento takes a text without brackets around it for the name of a column
        return new \Zend_Db_Expr("(CASE WHEN $conditions THEN NULL ELSE $sql END)");
    }

    /**
     * An empty text is stored as a character; it must not stay inside of a joined text
     */
    private function withoutEmptyMarks(string $sql): string
    {
        // NVL turns the empty text into a long one if the other is long, COALESCE does not
        return sprintf('NVL(REPLACE(%s, %s), %2$s)', $sql, EmptyText::SQL);
    }

    /**
     * Get the length of a text
     */
    public function length(string $text): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(sprintf('(CASE WHEN %s = %s THEN 0 ELSE LENGTH(%1$s) END)', $text, EmptyText::SQL));
    }

    /**
     * Join the texts of a group
     */
    public function groupConcat(
        AdapterInterface $adapter,
        string $expression,
        string $separator,
        mixed $orderBy,
        bool $isDistinct
    ): \Zend_Db_Expr {
        return new \Zend_Db_Expr(sprintf(
            'LISTAGG(%sTO_CHAR(%s), %s) WITHIN GROUP (ORDER BY %s)',
            $isDistinct ? 'DISTINCT ' : '',
            $expression,
            $separator === '' ? 'NULL' : $adapter->quote($separator),
            $orderBy ?? ($isDistinct ? "TO_CHAR($expression)" : 'NULL')
        ));
    }

    /**
     * Get the position of a value in a list
     */
    public function field(string $expression, array $values): \Zend_Db_Expr
    {
        if (!$values) {
            return new \Zend_Db_Expr('NULL');
        }
        $sql = '';
        foreach (array_values($values) as $position => $value) {
            $sql .= sprintf(' WHEN %s = %s THEN %d', $expression, $value, $position + 1);
        }
        return new \Zend_Db_Expr('(CASE' . $sql . ' ELSE 0 END)');
    }

    /**
     * Add an interval to a date, or take it away
     */
    public function dateAdd(mixed $date, int $interval, string $unit): \Zend_Db_Expr
    {
        $date = $this->asTime((string) $date);
        $unit = $this->unit($unit);
        if ($unit === 'YEAR' || $unit === 'MONTH') {
            $months = $unit === 'YEAR' ? $interval * 12 : $interval;
            // ADD_MONTHS makes the last day of a month out of the last day of a month: 28 February + 1 is 31 March.
            $moved = "ADD_MONTHS($date, $months)";
            return new \Zend_Db_Expr(sprintf(
                'CAST(%1$s - GREATEST(EXTRACT(DAY FROM %1$s) - EXTRACT(DAY FROM %2$s), 0) AS TIMESTAMP(0))',
                $moved,
                $date
            ));
        }
        return new \Zend_Db_Expr("($date + NUMTODSINTERVAL($interval, '$unit'))");
    }

    /**
     * Get the name of a unit in Oracle: HOUR for HOURS
     */
    private function unit(string $unit): string
    {
        $name = rtrim(strtoupper($unit), 'S');
        if (!in_array($name, ['YEAR', 'MONTH', 'DAY', 'HOUR', 'MINUTE', 'SECOND'], true)) {
            throw new \Zend_Db_Exception(sprintf('Undefined interval unit "%s" specified', $unit));
        }
        return $name;
    }

    /**
     * A date that is written as a text needs its type
     */
    private function asTime(string $date): string
    {
        return preg_match("/^\s*'/", $date) ? "CAST($date AS TIMESTAMP(0))" : $date;
    }

    /**
     * Format a date with the pattern of MySQL
     */
    public function dateFormat(mixed $date, string $format): \Zend_Db_Expr
    {
        $pattern = '';
        foreach (preg_split('/(%.)/', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            $pattern .= self::DATE_PARTS[$part]
                ?? (preg_match('/^[-\/,.;: ]+$/', $part) ? $part : '"' . ltrim(str_replace('"', '', $part), '%') . '"');
        }
        return new \Zend_Db_Expr(sprintf(
            "TO_CHAR(%s, '%s', 'NLS_DATE_LANGUAGE=ENGLISH')",
            $this->asTime((string) $date),
            str_replace("'", "''", $pattern)
        ));
    }

    /**
     * Get the date without the time
     */
    public function datePart(mixed $date): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(sprintf('TRUNC(%s)', $this->asTime((string) $date)));
    }

    /**
     * Get a part of a date
     */
    public function dateExtract(mixed $date, string $unit): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(sprintf('EXTRACT(%s FROM CAST(%s AS TIMESTAMP(0)))', $this->unit($unit), $date));
    }

    /**
     * Get a part of a text
     */
    public function substring(string $text, mixed $position, mixed $length): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(sprintf(
            '(CASE WHEN %1$s IS NOT NULL THEN COALESCE(SUBSTR(%1$s, %2$s%3$s), %4$s) END)',
            $text,
            $position,
            $length === null ? '' : ', ' . $length,
            EmptyText::SQL
        ));
    }

    /**
     * Say that a backslash hides the meaning of % and _, which MySQL does by itself
     */
    public function withEscape(string $condition, string $pattern): string
    {
        return preg_match('/\bLIKE\s+\?\s*\)*\s*$/i', $condition) && str_contains($pattern, '\\')
            ? preg_replace('/\?(\s*\)*\s*)$/', '? ESCAPE \'\\\\\'${1}', $condition)
            : $condition;
    }

    /**
     * A backslash before another character is just left out by MySQL, for Oracle it is an error
     */
    public function likePattern(string $pattern): string
    {
        return (string) preg_replace('/\\\\(?![%_\\\\])((?:.|$))/su', '$1', $pattern);
    }

    /**
     * Build a condition from the array that Magento uses
     */
    public function condition(AdapterInterface $adapter, string $field, mixed $condition): string
    {
        if (!is_array($condition)) {
            return $this->quoted($adapter, 'eq', $field, (string) $condition);
        }
        if (isset($condition['from']) || isset($condition['to'])) {
            $parts = [];
            foreach (['from', 'to'] as $key) {
                if (isset($condition[$key])) {
                    $parts[] = $this->quoted($adapter, $key, $field, $condition[$key]);
                }
            }
            return implode(' AND ', $parts);
        }
        $key = key(array_intersect_key($condition, self::CONDITIONS));
        if ($key === null) {
            $parts = array_map(fn ($item) => '(' . $this->condition($adapter, $field, $item) . ')', $condition);
            return '(' . implode(' OR ', $parts) . ')';
        }
        $value = $condition[$key];
        if ($key === 'seq' || $key === 'sneq') {
            $isEmpty = (string) $value === '';
            $key = $key === 'seq' ? ($isEmpty ? 'null' : 'eq') : ($isEmpty ? 'notnull' : 'neq');
        }
        if (($key === 'in' || $key === 'nin') && is_string($value)) {
            $value = explode(',', $value);
        }
        return $this->quoted($adapter, $key, $field, $value);
    }

    /**
     * Put the field and the value into a condition
     */
    private function quoted(AdapterInterface $adapter, string $key, string $field, mixed $value): string
    {
        $text = str_replace('{{fieldName}}', $field, self::CONDITIONS[$key]);
        return $key === 'null' || $key === 'notnull' ? $text : $adapter->quoteInto($text, $value);
    }
}

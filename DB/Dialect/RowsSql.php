<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Writes many rows with one statement.
 *
 * The rows go in one parameter, as JSON. So the SQL is the same for any number of rows, and Oracle prepares it once:
 * 500 rows take about 20 ms, and with a parameter for each value about 700 ms.
 */
class RowsSql
{
    /** The driver takes at most 32767 bytes in one parameter */
    public const PIECE = 30000;
    /** A hash join would mix the rows */
    private const IN_ORDER = 'no_merge(s) leading(s) use_nl(t)';
    private const LONG_TEXT = ['mediumtext', 'longtext', 'json'];
    private const BINARY = ['blob', 'mediumblob', 'longblob', 'tinyblob', 'varbinary', 'binary'];

    /**
     * Build the source of the rows
     *
     * @return array{string, array} SQL and its parameters
     */
    public function source(array $describe, array $columns, array $rows): array
    {
        $values = $long = [];
        $isPlain = true;
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $column) {
                $value = $row[$column];
                $isPlain = $isPlain && !$value instanceof \Zend_Db_Expr;
                $text = $this->toText($describe[$column] ?? null, $value);
                if ($this->isLongBinary($describe[$column] ?? null, $text)) {
                    $long[$column] = true;
                }
                $line[] = $text;
            }
            $values[] = $line;
        }
        return $isPlain
            ? $this->fromJson($describe, $columns, json_encode($values, JSON_THROW_ON_ERROR), $long)
            : $this->fromDual($describe, $columns, $values);
    }

    /**
     * Read the rows from JSON, where each row is a list of values from toText()
     *
     * @param array<string, bool> $long Binary columns with a value that hextoraw() does not take
     * @return array{string, string[]} SQL and its parameters
     */
    public function fromJson(array $describe, array $columns, string $json, array $long = []): array
    {
        $parts = $selected = [];
        foreach ($columns as $position => $column) {
            $name = Name::quote($column);
            $type = $describe[$column]['DATA_TYPE'] ?? '';
            $parts[] = sprintf(
                "%s %s path '$[%d]' error on error null on empty",
                $name,
                in_array($type, self::LONG_TEXT, true) || isset($long[$column]) ? 'clob' : 'varchar2(32767)',
                $position
            );
            $selected[] = (isset($long[$column]) ? "blob_from_hex($name)" : $this->value($describe[$column] ?? null, $name))
                . ' ' . $name;
        }
        $pieces = str_split($json, self::PIECE);
        $sent = count($pieces) === 1 ? '?' : implode(' || ', array_fill(0, count($pieces), 'to_clob(?)'));
        return [
            sprintf("select %s from json_table(%s, '$[*]' columns (%s))", implode(', ', $selected), $sent, implode(', ', $parts)),
            $pieces,
        ];
    }

    /**
     * Rows with SQL expressions, each in its own select
     */
    private function fromDual(array $describe, array $columns, array $rows): array
    {
        $bind = $selects = [];
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $position => $column) {
                $value = $row[$position];
                [$sql, $parameters] = $this->parameter($describe[$column] ?? null, $value);
                array_push($bind, ...$parameters);
                $line[] = $sql . ' ' . Name::quote($column);
            }
            $selects[] = 'select ' . implode(', ', $line) . ' from dual';
        }
        return [implode(' union all ', $selects), $bind];
    }

    /**
     * Turn a value into the text that is sent. Binary data goes as hexadecimal numbers.
     */
    public function toText(?array $column, mixed $value): mixed
    {
        if ($value === null || $value instanceof \Zend_Db_Expr) {
            return $value;
        }
        return in_array($column['DATA_TYPE'] ?? '', self::BINARY, true)
            ? bin2hex(EmptyText::toDatabase((string) $value))
            : EmptyText::toDatabase((string) $value);
    }

    /**
     * Whether the value has more digits than hextoraw() takes
     */
    private function isLongBinary(?array $column, mixed $text): bool
    {
        return is_string($text) && strlen($text) > self::PIECE && str_contains($column['DATA_TYPE'] ?? '', 'blob');
    }

    /**
     * Get the SQL of one value and its parameters. A long binary value goes in pieces.
     *
     * @param array|null $column
     * @param mixed $text Value from toText()
     * @return array{string, array}
     */
    public function parameter(?array $column, mixed $text): array
    {
        if ($text instanceof \Zend_Db_Expr) {
            return [(string) $text, []];
        }
        if (!$this->isLongBinary($column, $text)) {
            return [$this->value($column, '?'), [$text]];
        }
        $pieces = str_split($text, self::PIECE);
        return ['blob_from_hex(' . implode(' || ', array_fill(0, count($pieces), 'to_clob(?)')) . ')', $pieces];
    }

    /**
     * Get the SQL that turns the sent text into the value of the column
     */
    public function value(?array $column, string $sql): string
    {
        $type = $column['DATA_TYPE'] ?? '';
        if (!in_array($type, self::BINARY, true)) {
            return $sql;
        }
        return str_contains($type, 'blob') ? "to_blob(hextoraw($sql))" : "hextoraw($sql)";
    }

    /**
     * Build MERGE: change the rows that are there by one of the keys, add the others
     *
     * @param string[][] $keys Columns of each key
     * @param array<string, string> $updates Column => SQL, where t is the stored row and s the new one
     * @param bool $isInOrder Take the new rows one after another, so that they get their ids in this order, as in MySQL
     */
    public function merge(
        string $table,
        string $source,
        array $columns,
        array $keys,
        array $updates,
        bool $isInOrder = false
    ): string {
        $conditions = [];
        foreach ($keys as $key) {
            $conditions[] = implode(' and ', array_map(
                static fn (string $column) => sprintf('t.%1$s = s.%1$s', Name::quote($column)),
                $key
            ));
        }
        // Oracle often plans the first MERGE while the table is empty. It then takes any index, even one where all rows have
        // the same value, and keeps this plan when the table has grown. So it is told which index has the key.
        $hints = count($keys) === 1 ? [sprintf('index(t (%s))', strtoupper(implode(' ', reset($keys))))] : [];
        if ($isInOrder) {
            array_unshift($hints, self::IN_ORDER);
        }
        $hint = $hints ? ' /*+ ' . implode(' ', $hints) . ' */' : '';
        return $this->mergeOn($table, $source, $columns, implode(' or ', $conditions), $updates, $hint);
    }

    /**
     * Build MERGE for a table with several keys. As in MySQL, a row is there if it has any of them, the primary one first.
     *
     * @param string[][] $keys Columns of each key, the primary one is the last
     * @param array<string, string> $updates Column => SQL, where t is the stored row and s the new one
     */
    public function mergeByAnyKey(
        string $table,
        string $source,
        array $columns,
        array $keys,
        array $updates,
        bool $isInOrder = false
    ): string {
        $found = array_map(static fn (array $key): string => sprintf(
            '(select k.rowid from %s k where %s)',
            Name::quote($table),
            implode(' and ', array_map(static fn (string $column) => sprintf('k.%1$s = n.%1$s', Name::quote($column)), $key))
        ), array_reverse($keys));
        $source = 'select n.*, coalesce(' . implode(', ', $found) . ") stored_rowid from ($source) n";
        $hint = $isInOrder ? ' /*+ ' . self::IN_ORDER . ' */' : '';
        return $this->mergeOn($table, $source, $columns, 't.rowid = s.stored_rowid', $updates, $hint);
    }

    private function mergeOn(
        string $table,
        string $source,
        array $columns,
        string $condition,
        array $updates,
        string $hint = ''
    ): string {
        $set = [];
        foreach ($updates as $column => $sql) {
            $set[] = 't.' . Name::quote($column) . ' = ' . $sql;
        }
        $names = array_map(Name::quote(...), $columns);
        return sprintf(
            'merge%s into %s t using (%s) s on (%s)%s when not matched then insert (%s) values (s.%s)',
            $hint,
            Name::quote($table),
            $source,
            $condition,
            $set ? ' when matched then update set ' . implode(', ', $set) : '',
            implode(', ', $names),
            implode(', s.', $names)
        );
    }

    /**
     * Prepare a select whose rows are written to a table
     *
     * Oracle tries to divide OR and IN into several queries. For the selects of the indexers with 15 tables and more that
     * takes most of the time, 0.4 s of 0.5 s, each time: their temporary tables have a new name every time.
     */
    public function selectToWrite(string $select): string
    {
        return (string) preg_replace('/^\s*\(?\s*select\b(?!\s*\/\*\+)/i', '$0 /*+ no_expand */', $select, 1);
    }

    /**
     * Translate "col = expression" of ON DUPLICATE KEY UPDATE: VALUES(col) is the new value, col the stored one
     */
    public function updateExpression(string $expression, array $columns): string
    {
        $names = array_combine(array_map('strtolower', $columns), $columns);
        return (string) preg_replace_callback(
            '/\'(?:[^\']|\'\')*\''
            . '|\bVALUES\s*\(\s*["`]?(?<new>\w+)["`]?\s*\)'
            . '|(?<![\w."`])(?<quote>["`]?)(?<name>[a-z_]\w*)\k<quote>(?![\w"`]|\s*[.(])/i',
            static function (array $match) use ($names): string {
                if (($match['new'] ?? '') !== '') {
                    return 's.' . Name::quote($names[strtolower($match['new'])] ?? $match['new']);
                }
                $column = $names[strtolower($match['name'] ?? '')] ?? null;
                return $column === null ? $match[0] : 't.' . Name::quote($column);
            },
            $expression
        );
    }
}

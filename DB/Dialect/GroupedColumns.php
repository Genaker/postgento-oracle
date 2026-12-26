<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Genaker\OracleCompat\DB\OracleSelect;
use Magento\Framework\DB\Select;

/**
 * MySQL lets a grouped select read columns that are not in GROUP BY and takes the value of any row.
 * Oracle wants that to be written: ANY_VALUE(column).
 */
class GroupedColumns
{
    private const AGGREGATE = '/\b(?:COUNT|SUM|MIN|MAX|AVG|LISTAGG|ANY_VALUE|STDDEV\w*|VAR\w*|JSON_\w*AGG)\s*\(/i';
    /** Texts and whole aggregates stay as they are, then come the columns with a table */
    private const MIXED = '/\'(?:[^\']|\'\')*\''
        . '|\b(?:COUNT|SUM|MIN|MAX|AVG|LISTAGG|ANY_VALUE|STDDEV\w*|VAR\w*|JSON_\w*AGG)\s*(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\))'
        . '|(?<![\w."`:])(?<column>["`]?[a-z_]\w*["`]?\s*\.\s*["`]?\w+["`]?)(?!\s*\()/i';
    private const CONSTANT = '/^\s*\(*\s*(?:-?\d+(?:\.\d+)?|\'(?:[^\']|\'\')*\'|NULL|chr\(0\))\s*\)*\s*$/i';

    /**
     * Adjust the columns and the sorting
     */
    public function adjust(OracleSelect $select): void
    {
        $adapter = $select->getConnection();
        $grouped = [];
        foreach ($select->getPart(Select::GROUP) as $item) {
            $grouped[] = $item instanceof \Zend_Db_Expr ? (string) $item : $adapter->quoteIdentifier($item);
        }
        $columns = $aliases = [];
        foreach ($select->getPart(Select::COLUMNS) as [$table, $column, $alias]) {
            if ($column === Select::SQL_WILDCARD) {
                array_push($columns, ...$this->allColumns($select, (string) $table));
                continue;
            }
            $columns[] = [$table, $column, $alias];
        }
        foreach ($columns as $key => [$table, $column, $alias]) {
            $name = $alias ?? (is_string($column) ? $column : null);
            if ($name !== null) {
                $aliases[] = $adapter->quoteIdentifier([$name]);
            }
            $sql = $this->sql($adapter, $table, $column);
            if (!$this->isAllowed($sql, $grouped, $name === null ? null : $adapter->quoteIdentifier([$name]))) {
                $columns[$key] = [$table, new \Zend_Db_Expr("ANY_VALUE($sql)"), $name];
            } elseif ($column instanceof \Zend_Db_Expr && ($mixed = $this->mixed($sql, $grouped)) !== $sql) {
                $columns[$key] = [$table, new \Zend_Db_Expr($mixed), $name];
            }
        }
        $select->setColumnParts($columns);
        $order = [];
        foreach ($select->getPart(Select::ORDER) ?: [] as $item) {
            [$value, $direction] = is_array($item) ? $item : [$item, null];
            if (is_string($value)) {
                $sql = $adapter->quoteIdentifier($value);
                if (!in_array($sql, $aliases, true) && !$this->isAllowed($sql, $grouped, null)) {
                    $value = new \Zend_Db_Expr("ANY_VALUE($sql)");
                }
            }
            $order[] = $direction === null ? $value : [$value, $direction];
        }
        $select->setOrderParts($order);
    }

    /**
     * Write ANY_VALUE for the columns that stand beside an aggregate in one expression
     */
    private function mixed(string $sql, array $grouped): string
    {
        if (!preg_match(self::AGGREGATE, $sql) || preg_match('/\b(?:select|over)\b/i', $sql)) {
            return $sql;
        }
        $grouped = array_map($this->plain(...), $grouped);
        return (string) preg_replace_callback(
            self::MIXED,
            fn (array $match): string => !isset($match['column']) || in_array($this->plain($match['column']), $grouped, true)
                ? $match[0]
                : "ANY_VALUE($match[0])",
            $sql,
            flags: PREG_UNMATCHED_AS_NULL
        );
    }

    /**
     * Get a name without quotes, in small letters
     */
    private function plain(string $name): string
    {
        return strtolower((string) preg_replace('/["`\s]/', '', $name));
    }

    /**
     * Check whether Oracle takes the expression as it is
     */
    private function isAllowed(string $sql, array $grouped, ?string $alias): bool
    {
        if (preg_match(self::AGGREGATE, $sql) || preg_match(self::CONSTANT, $sql)) {
            return true;
        }
        $last = strrchr($sql, '.');
        foreach ($grouped as $item) {
            if ($item === $sql || $item === $alias && !str_contains($sql, $item)
                || $last === '.' . $item || strrchr($item, '.') === '.' . $sql
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get the SQL of a column
     */
    private function sql($adapter, $table, $column): string
    {
        if ($column instanceof Select) {
            return '(' . $column . ')';
        }
        if ($column instanceof \Zend_Db_Expr) {
            return (string) $column;
        }
        return $adapter->quoteIdentifier($table ? [$table, $column] : [$column]);
    }

    /**
     * Name every column of a table instead of "*"
     */
    private function allColumns(Select $select, string $table): array
    {
        $result = [];
        foreach ($select->getPart(Select::FROM) as $alias => $from) {
            if ($table !== '' && $alias !== $table) {
                continue;
            }
            if (!is_string($from['tableName'])) {
                $result[] = [$alias, Select::SQL_WILDCARD, null];
                continue;
            }
            foreach (array_keys($select->getConnection()->describeTable($from['tableName'])) as $column) {
                $result[] = [$alias, $column, null];
            }
        }
        return $result;
    }
}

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
    private const AGGREGATE = '/\b(?:COUNT|SUM|MIN|MAX|AVG|LISTAGG|GROUP_CONCAT|ANY_VALUE|STDDEV\w*|VAR\w*|JSON_\w*AGG)\s*\(/i';
    /** Texts and whole aggregates stay as they are, then come the columns with a table */
    private const MIXED = '/\'(?:[^\']|\'\')*\''
        . '|\b(?:COUNT|SUM|MIN|MAX|AVG|LISTAGG|GROUP_CONCAT|ANY_VALUE|STDDEV\w*|VAR\w*|JSON_\w*AGG)\s*(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\))(?:\s*WITHIN\s+GROUP\s*(?1))?'
        . '|(?<![\w."`:])(?:(?<column>["`]?[a-z_]\w*["`]?\s*\.\s*["`]?\w+["`]?)|["`]?(?<bare>[a-z_]\w*)["`]?)'
        . '(?![\w"`]|\s*[(.])/i';
    private const CONSTANT = '/^\s*\(*\s*(?:-?\d+(?:\.\d+)?|\'(?:[^\']|\'\')*\'|NULL|chr\(0\))\s*\)*\s*$/i';

    /** A select inside of an expression, and a function over a window: their aggregates do not group this select */
    private const INNER = '/\(\s*SELECT\b(?:[^()\']|\'(?:[^\']|\'\')*\'|(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\)))*\)'
        . '|\b\w+\s*(?1)\s*OVER\s*(?1)/i';

    /**
     * Whether the select makes groups: GROUP BY, or an aggregate beside other columns
     */
    public function isGrouped(OracleSelect $select): bool
    {
        if ($select->getPart(Select::GROUP)) {
            return true;
        }
        $columns = $select->getPart(Select::COLUMNS);
        if (count($columns) < 2) {
            return false;
        }
        foreach ($columns as [, $column]) {
            if ($column instanceof \Zend_Db_Expr && $this->hasAggregate((string) $column)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an expression counts something over many rows
     */
    public function hasAggregate(string $sql): bool
    {
        return preg_match(self::AGGREGATE, $sql) && preg_match(self::AGGREGATE, (string) preg_replace(self::INNER, '', $sql));
    }

    /**
     * GROUP BY website_id takes the selected column when several tables have it, Oracle calls the name ambiguous
     */
    private function groupsWithTable(OracleSelect $select): array
    {
        $tables = [];
        foreach ($select->getPart(Select::COLUMNS) as [$table, $column, $alias]) {
            if (is_string($column) && $table && ($alias ?? $column) === $column) {
                $tables[$column] ??= $table;
            }
        }
        return array_map(
            static fn ($item) => is_string($item) && isset($tables[$item]) ? $tables[$item] . '.' . $item : $item,
            $select->getPart(Select::GROUP)
        );
    }

    /**
     * Adjust the columns, the conditions of the groups and the sorting
     */
    public function adjust(OracleSelect $select): void
    {
        $adapter = $select->getConnection();
        $select->setGroupParts($this->groupsWithTable($select));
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
            } elseif ($column instanceof \Zend_Db_Expr && $this->hasAggregate($sql)
                && ($mixed = $this->mixed($sql, $grouped, $select)) !== $sql) {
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
            } elseif ($value instanceof \Zend_Db_Expr) {
                $value = new \Zend_Db_Expr($this->mixed((string) $value, $grouped, $select, $aliases));
            }
            $order[] = $direction === null ? $value : [$value, $direction];
        }
        $select->setOrderParts($order);
        $select->setHavingParts(array_map(
            fn (string $condition): string => $this->mixed($condition, $grouped, $select, $aliases),
            $select->getPart(Select::HAVING) ?: []
        ));
    }

    /**
     * Write ANY_VALUE for the columns that stand beside an aggregate in one expression
     */
    private function mixed(string $sql, array $grouped, Select $select, array $aliases = []): string
    {
        if (preg_match('/\b(?:select|over)\b/i', $sql)) {
            return $sql;
        }
        $grouped = array_map($this->plain(...), $grouped);
        $names = [];
        foreach ($this->allColumns($select, '') as [, $name]) {
            $names[$name] = true;
        }
        foreach (array_merge($grouped, array_map($this->plain(...), $aliases)) as $name) {
            unset($names[ltrim((string) strrchr('.' . $name, '.'), '.')]);
        }
        return (string) preg_replace_callback(
            self::MIXED,
            fn (array $match): string => match (true) {
                isset($match['column']) => !in_array($this->plain($match['column']), $grouped, true),
                default => isset($match['bare'], $names[strtolower($match['bare'])]),
            } ? "ANY_VALUE($match[0])" : $match[0],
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
        if ($this->hasAggregate($sql) || preg_match(self::CONSTANT, $sql) || preg_match('/\)\s*OVER\s*\(/i', $sql)) {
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
    public function allColumns(Select $select, string $table): array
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

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Genaker\OracleCompat\DB\OracleSelect;
use Magento\Framework\DB\Select;

/**
 * SELECT DISTINCT name ORDER BY id: MySQL sorts by a column that is not in the result, Oracle does not.
 *
 * The sorted values become columns of an inner select, and the outer one takes the smallest of them for every row.
 */
class DistinctOrder
{
    private const SORT = 'sort_by_';

    /**
     * Get the whole SQL without the limit, null if the select needs no change
     *
     * @param OracleSelect $select Its groups are adjusted already
     */
    public function assemble(OracleSelect $select): ?string
    {
        $order = $select->getPart(Select::ORDER);
        if (!$order || !$select->getPart(Select::DISTINCT) || $select->getPart(Select::UNION)) {
            return null;
        }
        $adapter = $select->getConnection();
        $names = $known = $aliases = [];
        $columns = $this->columns($select);
        foreach ($columns as [$table, $column, $alias]) {
            $name = $alias ?? $column;
            if (!is_string($name) || $name === Select::SQL_WILDCARD) {
                return null;
            }
            $names[] = $name = $adapter->quoteIdentifier([$name]);
            $sql = is_string($column) ? $adapter->quoteIdentifier($table ? [$table, $column] : [$column]) : (string) $column;
            $known[$this->plain($name)] = $known[$this->plain($sql)] = $name;
            if ($alias !== null && $this->plain($alias) !== $this->plain($sql)) {
                $aliases[$this->plain($alias)] = $sql;
            }
        }
        $outer = [];
        $isChanged = false;
        foreach ($order as $position => $item) {
            [$value, $direction] = is_array($item) ? $item : [$item, null];
            $sql = is_string($value) ? $adapter->quoteIdentifier($value) : (string) $value;
            if ($direction === null && preg_match('/^(.*\S)(?:\s+|(?<=\)))(asc|desc)\s*$/is', $sql, $match)) {
                [, $sql, $direction] = $match;
            }
            $name = $known[$this->plain($sql)] ?? null;
            if ($name === null) {
                $columns[] = [null, new \Zend_Db_Expr($this->withoutAliases($sql, $aliases)), self::SORT . $position];
                $name = 'MIN(' . $adapter->quoteIdentifier([self::SORT . $position]) . ')';
                $isChanged = true;
            }
            $outer[] = $name . ' ' . EmptyFirst::direction($direction);
        }
        if (!$isChanged) {
            return null;
        }
        $inner = clone $select;
        $inner->reset(Select::ORDER)->distinct(false);
        $inner->setColumnParts($columns);
        $names = implode(', ', $names);
        return "SELECT $names FROM (" . $inner->assembleAsIs() . ") \"rows_to_sort\" GROUP BY $names ORDER BY "
            . implode(', ', $outer);
    }

    /**
     * Put the expressions of the result in place of their names: the inner select does not know the names yet
     */
    private function withoutAliases(string $sql, array $aliases): string
    {
        return (string) preg_replace_callback(
            '/\'(?:[^\']|\'\')*\'(*SKIP)(*F)|(?<![\w.":`])["`]?([a-z_]\w*)["`]?(?![\w"`]|\s*[.(])/i',
            static fn (array $match): string => isset($aliases[strtolower($match[1])])
                ? '(' . $aliases[strtolower($match[1])] . ')' : $match[0],
            $sql
        );
    }

    /**
     * Name every column of the result once
     */
    private function columns(OracleSelect $select): array
    {
        $columns = [];
        foreach ($select->getPart(Select::COLUMNS) as $item) {
            [$table, $column, $alias] = $item;
            $all = $column === Select::SQL_WILDCARD ? (new GroupedColumns())->allColumns($select, (string) $table) : [$item];
            foreach ($all as [$table, $column, $alias]) {
                $name = $alias ?? (is_string($column) ? $column : count($columns));
                // PHP gets only the last one of columns with the same name
                unset($columns[$name]);
                $columns[$name] = [$table, $column, $alias];
            }
        }
        return array_values($columns);
    }

    /**
     * Get a text without quotes, in small letters
     */
    private function plain(string $sql): string
    {
        return strtolower((string) preg_replace('/["`\s]/', '', $sql));
    }
}

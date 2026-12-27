<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Genaker\OracleCompat\DB\OracleSelect;
use Magento\Framework\DB\Select;

/**
 * The order of rows that the select itself leaves open.
 *
 * MySQL reads a table by its primary key and groups by their values, and Magento got used to it. Oracle returns rows
 * as they lie in the table, so the key becomes the last thing to sort by.
 */
class RowOrder
{
    /**
     * Get a select with the whole order, the same one if there is nothing to add
     */
    public function sort(OracleSelect $select): OracleSelect
    {
        $terms = $this->terms($select);
        if (!$terms) {
            return $select;
        }
        $copy = clone $select;
        $copy->order($terms);
        return $copy;
    }

    /**
     * Get what is to be added to ORDER BY
     */
    private function terms(OracleSelect $select): array
    {
        $from = $select->getPart(Select::FROM);
        if (!$from || $select->getPart(Select::DISTINCT) || $select->getPart(Select::UNION)) {
            return [];
        }
        $group = $select->getPart(Select::GROUP);
        if ($group) {
            return $select->getPart(Select::ORDER) ? [] : $this->groups($select, $group);
        }
        if ($select->getPart(Select::HAVING)) {
            return [];
        }
        $groupedColumns = new GroupedColumns();
        foreach ($select->getPart(Select::COLUMNS) as [, $column]) {
            // Some selects of the core write DISTINCT into the first column
            if ($groupedColumns->hasAggregate((string) $column) || preg_match('/^\s*distinct\b/i', (string) $column)) {
                return [];
            }
        }
        $alias = (string) array_key_first($from);
        $table = $from[$alias]['tableName'];
        $key = [];
        foreach (is_string($table) ? $select->getConnection()->describeTable($table) : [] as $name => $column) {
            if ($column['PRIMARY']) {
                $key[$column['PRIMARY_POSITION']] = $alias . '.' . $name;
            }
        }
        ksort($key);
        return array_values(array_diff($key, $this->sorted($select, $alias)));
    }

    /**
     * Get the columns of the first table that the select sorts by itself. Each of them once: if the key comes twice,
     * Oracle does not see that an index has the order already, and sorts the whole table for the first 20 rows.
     *
     * @return string[]
     */
    private function sorted(OracleSelect $select, string $alias): array
    {
        $aliases = array_column($select->getPart(Select::COLUMNS), 2);
        $isOnlyTable = count($select->getPart(Select::FROM)) === 1;
        $columns = [];
        foreach ($select->getPart(Select::ORDER) ?: [] as $item) {
            $isColumn = preg_match(
                '/^\s*(?:["`]?(\w+)["`]?\s*\.\s*)?["`]?(\w+)["`]?(?:\s+(?:asc|desc))?\s*$/i',
                (string) (is_array($item) ? $item[0] : $item),
                $match,
                PREG_UNMATCHED_AS_NULL
            );
            if ($isColumn && ($match[1] === $alias
                || $match[1] === null && $isOnlyTable && !in_array($match[2], $aliases, true))
            ) {
                $columns[] = $alias . '.' . $match[2];
            }
        }
        return $columns;
    }

    /**
     * Sort by the groups. In ORDER BY Oracle takes a name for the column of the result, not of the table: an expression
     * that is selected is sorted by its name there, and another one that has such a name inside is left out.
     */
    private function groups(OracleSelect $select, array $group): array
    {
        $names = [];
        foreach ($select->getPart(Select::COLUMNS) as [, $column, $alias]) {
            if ($alias !== null) {
                $names[$alias] = (string) $column;
            }
        }
        $terms = [];
        foreach ($group as $item) {
            if (!$item instanceof \Zend_Db_Expr) {
                $terms[] = $item;
                continue;
            }
            $name = array_search((string) $item, $names, true);
            if ($name !== false) {
                $terms[] = new \Zend_Db_Expr($select->getConnection()->quoteIdentifier([$name]));
            } elseif (!array_intersect_key($names, array_flip(preg_split('/\W+/', (string) $item)))) {
                $terms[] = $item;
            }
        }
        return $terms;
    }
}

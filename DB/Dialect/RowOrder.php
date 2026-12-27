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
            return $select->getPart(Select::ORDER) ? [] : $group;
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
        return array_values($key);
    }
}

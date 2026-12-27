<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * UPDATE and DELETE with the tables and conditions of a select
 */
class SelectWriteSql
{
    /**
     * Update a table from the tables that are joined in the select
     */
    public function update(AdapterInterface $adapter, Select $select, string|array $table): string
    {
        $alias = is_array($table) ? key($table) : $table;
        $target = $adapter->quoteIdentifier($alias);
        $values = $set = [];
        foreach ($select->getPart(Select::COLUMNS) as [$from, $column, $name]) {
            $sql = $column instanceof \Zend_Db_Expr || !$from ? (string) $column : $adapter->quoteIdentifier([$from, $column]);
            $value = 'c' . count($values);
            $values[] = "$sql $value";
            $set[] = 't.' . $adapter->quoteIdentifier([$name ?: $column]) . " = s.$value";
        }
        if (!$values) {
            throw new LocalizedException(new Phrase('The columns for UPDATE statement are not defined'));
        }
        $name = is_array($table) ? current($table) : $table;
        $from = $adapter->quoteTableAs($name, $alias);
        foreach ($select->getPart(Select::FROM) as $joined => $part) {
            $type = $part['joinType'] === Select::FROM ? Select::INNER_JOIN : $part['joinType'];
            $condition = $part['joinCondition'] ?: '1 = 1';
            $from .= sprintf(' %s %s ON %s', strtoupper($type), $adapter->quoteTableAs($part['tableName'], $joined), $condition);
        }
        $where = $select->getPart(Select::WHERE);
        // A row of the target that has several joined rows takes the values of one of them, as in MySQL.
        return sprintf(
            'merge into %s t using (select * from (select %s.rowid rid, %s, row_number() over (partition by %2$s.rowid'
            . ' order by null) nr from %s%s) where nr = 1) s on (t.rowid = s.rid) when matched then update set %s',
            $adapter->quoteIdentifier($name),
            $target,
            implode(', ', $values),
            $from,
            $where ? ' where ' . implode(' ', $where) : '',
            implode(', ', $set)
        );
    }

    /**
     * Delete the rows of a table that the select finds
     */
    public function delete(AdapterInterface $adapter, Select $select, string $table): string
    {
        $alias = $name = $table;
        foreach ($select->getPart(Select::FROM) as $key => $part) {
            if ($part['tableName'] === $table || $key === $table) {
                [$alias, $name] = [$key, $part['tableName']];
                break;
            }
        }
        $rows = clone $select;
        $rows->reset(Select::DISTINCT)->reset(Select::COLUMNS);
        $rows->columns(new \Zend_Db_Expr($adapter->quoteIdentifier($alias) . '.rowid'));
        return sprintf('DELETE FROM %s WHERE rowid IN (%s)', $adapter->quoteIdentifier($name), $rows->assemble());
    }
}

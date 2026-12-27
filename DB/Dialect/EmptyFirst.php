<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Genaker\OracleCompat\DB\OracleSelect;
use Magento\Framework\DB\Select;

/**
 * The place of empty values in a sorted result: MySQL takes NULL for the smallest value, Oracle for the largest one.
 *
 * A column that is never empty stays as it is, so that Oracle can take the order from an index.
 */
class EmptyFirst
{
    /**
     * Get the sorting that gives the order of MySQL, null if nothing is to be changed
     */
    public function order(OracleSelect $select): ?array
    {
        $order = $select->getPart(Select::ORDER) ?: [];
        $isChanged = false;
        foreach ($order as &$item) {
            [$value, $direction] = is_array($item) ? $item : [$item, null];
            $isExpression = $value instanceof \Zend_Db_Expr;
            $value = (string) $value;
            if (preg_match('/\bnulls\s+(?:first|last)\s*$/i', $value . ' ' . $direction)) {
                continue;
            }
            if ($direction === null && preg_match('/^(.*\S)(?:\s+|(?<=\)))(asc|desc)\s*$/is', $value, $match)) {
                [, $value, $direction] = $match;
            }
            if ($this->canBeEmpty($select, $value)) {
                $item = [$isExpression ? new \Zend_Db_Expr($value) : $value, self::direction($direction)];
                $isChanged = true;
            }
        }
        return $isChanged ? $order : null;
    }

    /**
     * Get the direction with the place of the empty values
     */
    public static function direction(?string $direction): string
    {
        $direction = strtoupper(trim($direction ?: Select::SQL_ASC));
        return $direction . ($direction === Select::SQL_DESC ? ' NULLS LAST' : ' NULLS FIRST');
    }

    private function canBeEmpty(OracleSelect $select, string $sql): bool
    {
        if (!preg_match('/^\s*(?:["`]?(\w+)["`]?\s*\.\s*)?["`]?([a-z_]\w*)["`]?\s*$/i', $sql, $match)) {
            // Several values in one text: nothing can be added after each of them here
            $level = preg_replace('/\'(?:[^\']|\'\')*\'|(\((?:[^()\']++|\'(?:[^\']|\'\')*\'|(?1))*+\))/', '', $sql);
            return !str_contains((string) $level, ',');
        }
        [, $table, $name] = $match;
        $from = $select->getPart(Select::FROM);
        if ($table === '') {
            foreach ($select->getPart(Select::COLUMNS) as [$source, $column, $alias]) {
                if ($alias !== null && strcasecmp($alias, $name) === 0) {
                    if (!is_string($column)) {
                        return true;
                    }
                    [$table, $name] = [(string) $source, $column];
                    break;
                }
            }
        }
        foreach ($from as $alias => $join) {
            if (($table !== '' && strcasecmp($table, (string) $alias) !== 0) || !is_string($join['tableName'])) {
                continue;
            }
            $column = $select->getConnection()->describeTable($join['tableName'])[strtolower($name)] ?? null;
            if ($column !== null) {
                // A row that is not found by an outer join has no values at all
                return $column['NULLABLE'] || $join['joinType'] === Select::LEFT_JOIN
                    || array_intersect([Select::RIGHT_JOIN, Select::FULL_JOIN], array_column($from, 'joinType'));
            }
        }
        return true;
    }
}

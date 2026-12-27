<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Genaker\OracleCompat\DB\Dialect\DistinctOrder;
use Genaker\OracleCompat\DB\Dialect\GroupedColumns;
use Magento\Framework\DB\Select;

/**
 * A select in the SQL of Oracle
 */
class OracleSelect extends Select
{
    /** Something in brackets, a function around everything, or CASE */
    private const EXPRESSION = '/^\s*(?:\w*\s*(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\))|case\s.*\send)(?:\s+(?:asc|desc))?\s*$/is';

    /**
     * @inheritDoc
     */
    public function assemble()
    {
        $count = (int) $this->getPart(self::LIMIT_COUNT);
        $offset = (int) $this->getPart(self::LIMIT_OFFSET);
        $isForUpdate = (bool) $this->getPart(self::FOR_UPDATE);
        $groupedColumns = new GroupedColumns();
        $isGrouped = $groupedColumns->isGrouped($this);
        $columns = $this->columnsWithoutRepeated();
        $order = $isGrouped ? null : $this->clearOrder();
        if (!$count && !$offset && !$isForUpdate && !$isGrouped && $order === null && $columns === null
            && !($this->getPart(self::DISTINCT) && $this->getPart(self::ORDER))
        ) {
            return parent::assemble();
        }
        $copy = clone $this;
        $copy->reset(self::LIMIT_COUNT)->reset(self::LIMIT_OFFSET);
        $copy->forUpdate(false);
        if ($columns !== null) {
            $copy->setColumnParts($columns);
        }
        if ($isGrouped) {
            $groupedColumns->adjust($copy);
        }
        if ($order !== null) {
            $copy->setOrderParts($order);
        }
        return ((new DistinctOrder())->assemble($copy) ?? $copy->assembleAsIs())
            . ($offset ? " OFFSET $offset ROWS" : '')
            . ($count ? " FETCH NEXT $count ROWS ONLY" : '')
            . ($isForUpdate ? ' FOR UPDATE' : '');
    }

    /**
     * An expression can be a text. Magento knows it only by a function without other brackets inside, as IF(...).
     *
     * @inheritDoc
     */
    public function group($spec)
    {
        return parent::group(array_map(
            static fn ($item) => is_string($item) && preg_match(self::EXPRESSION, $item) ? new \Zend_Db_Expr($item) : $item,
            is_array($spec) ? $spec : [$spec]
        ));
    }

    /**
     * @inheritDoc
     */
    public function order($spec)
    {
        return parent::order(array_map(
            static fn ($item) => is_string($item) && preg_match(self::EXPRESSION, $item) ? new \Zend_Db_Expr($item) : $item,
            is_array($spec) ? $spec : [$spec]
        ));
    }

    /**
     * Replace the columns
     */
    public function setColumnParts(array $columns): void
    {
        $this->_parts[self::COLUMNS] = $columns;
    }

    /**
     * Replace the sorting
     */
    public function setOrderParts(array $order): void
    {
        $this->_parts[self::ORDER] = $order;
    }

    /**
     * Replace the conditions of the groups
     */
    public function setHavingParts(array $having): void
    {
        $this->_parts[self::HAVING] = $having;
    }

    /**
     * Two columns of the result have the name that sorts it. PHP gets only the last one, so the first is left out.
     */
    private function columnsWithoutRepeated(): ?array
    {
        $last = [];
        $columns = $this->getPart(self::COLUMNS);
        foreach ($columns as $key => [, $column, $alias]) {
            $name = $alias ?? $column;
            if (is_string($name) && $name !== self::SQL_WILDCARD) {
                $last[$name][] = $key;
            }
        }
        $isChanged = false;
        foreach ($this->getPart(self::ORDER) ?: [] as $item) {
            $name = preg_match('/^\s*["`]?(\w+)["`]?(?:\s+(?:asc|desc))?\s*$/i', (string) (is_array($item) ? $item[0] : $item), $match)
                ? $match[1] : '';
            foreach (array_slice($last[$name] ?? [], 0, -1) as $key) {
                unset($columns[$key]);
                $isChanged = true;
            }
        }
        return $isChanged ? array_values($columns) : null;
    }

    /**
     * Name the table in the sorting if two of them can have the column: MySQL takes the column of the result
     *
     * @return array|null Null if nothing is to be changed
     */
    private function clearOrder(): ?array
    {
        $order = $this->getPart(self::ORDER);
        if (!$order || count($this->getPart(self::FROM)) < 2) {
            return null;
        }
        $isChanged = false;
        foreach ($order as &$item) {
            [$value, $direction] = is_array($item) ? $item : [$item, null];
            if (!preg_match('/^\s*["`]?(\w+)["`]?(?:\s+(asc|desc))?\s*$/i', (string) $value, $match)) {
                continue;
            }
            $sql = $this->columnOfResult($match[1]);
            if ($sql !== null) {
                $item = [new \Zend_Db_Expr($sql), $direction ?? $match[2] ?? self::SQL_ASC];
                $isChanged = true;
            }
        }
        return $isChanged ? $order : null;
    }

    /**
     * Get the SQL of a column that comes with "*", null if the name is clear
     */
    private function columnOfResult(string $name): ?string
    {
        $adapter = $this->getConnection();
        $found = $own = null;
        foreach ($this->getPart(self::COLUMNS) as [$table, $column, $alias]) {
            if ($column === self::SQL_WILDCARD) {
                $source = $this->getPart(self::FROM)[$table]['tableName'] ?? null;
                if (is_string($source) && isset($adapter->describeTable($source)[$name])) {
                    $found ??= $adapter->quoteIdentifier([$table, $name]);
                }
            } elseif (($alias ?? $column) === $name) {
                $own = $column instanceof \Zend_Db_Expr ? (string) $column : $adapter->quoteIdentifier([$table, $column]);
            }
        }
        // With only one of them Oracle knows the column by the name in the result.
        return $found === null ? null : $own ?? $found;
    }

    /**
     * Build the SQL without changes
     */
    public function assembleAsIs(): string
    {
        return (string) parent::assemble();
    }
}

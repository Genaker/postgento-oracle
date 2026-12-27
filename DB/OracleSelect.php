<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Genaker\OracleCompat\DB\Dialect\DecimalScale;
use Genaker\OracleCompat\DB\Dialect\DistinctOrder;
use Genaker\OracleCompat\DB\Dialect\EmptyFirst;
use Genaker\OracleCompat\DB\Dialect\GroupedColumns;
use Genaker\OracleCompat\DB\Dialect\RowOrder;
use Magento\Framework\DB\Select;

/**
 * A select in the SQL of Oracle
 */
class OracleSelect extends Select
{
    /** Something in brackets, a function around everything, or CASE */
    private const EXPRESSION = '/^\s*(?:\w*\s*(\((?:[^()\']|\'(?:[^\']|\'\')*\'|(?1))*\))|case\s.*\send)(?:\s+(?:asc|desc))?\s*$/is';

    /** Two simple values in brackets with a sign of comparison between them */
    private const COMPARISON = '/^\s*\(\s*[\w."`]+\s*(?:[<>]=?|<>|!=|=)\s*(?:[\w."`]+|\'(?:[^\']|\'\')*\')\s*\)\s*$/';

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
        $columns = $this->columnsWithDigits($this->columnsWithoutRepeated());
        $order = $isGrouped ? null : $this->clearOrder();
        if (!$count && !$offset && !$isForUpdate && !$isGrouped && $order === null && $columns === null
            && $this->orderByPosition() === null
            && !($this->getPart(self::DISTINCT) && $this->getPart(self::ORDER))
        ) {
            return $this->assembleAsIs();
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
        $copy->setOrderParts($copy->orderByPosition() ?? $copy->getPart(self::ORDER));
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
     * A comparison as a column: MySQL gives 1 or 0, some drivers of Oracle cannot read its TRUE and FALSE
     *
     * @inheritDoc
     */
    protected function _tableCols($correlationName, $cols, $afterCorrelationName = null)
    {
        parent::_tableCols($correlationName, $cols, $afterCorrelationName);
        foreach ($this->_parts[self::COLUMNS] as &$column) {
            if ($column[1] instanceof \Zend_Db_Expr && preg_match(self::COMPARISON, (string) $column[1])) {
                $column[1] = new \Zend_Db_Expr("CASE WHEN $column[1] THEN 1 WHEN NOT $column[1] THEN 0 END");
            }
        }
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
     * Replace the selects of a union
     */
    public function setUnionParts(array $union): void
    {
        $this->_parts[self::UNION] = $union;
    }

    /**
     * Replace the groups
     */
    public function setGroupParts(array $group): void
    {
        $this->_parts[self::GROUP] = $group;
    }

    /**
     * Replace the conditions of the groups
     */
    public function setHavingParts(array $having): void
    {
        $this->_parts[self::HAVING] = $having;
    }

    /**
     * Two columns of the result have the name that sorts it: with "*" their places are not known, and PHP gets only the
     * last one, so the first is left out.
     */
    private function columnsWithoutRepeated(): ?array
    {
        if ($this->hasKnownPlaces()) {
            return null;
        }
        $columns = $this->getPart(self::COLUMNS);
        $isChanged = false;
        foreach ($this->repeatedInOrder() as $keys) {
            foreach (array_slice($keys, 0, -1) as $key) {
                unset($columns[$key]);
                $isChanged = true;
            }
        }
        return $isChanged ? array_values($columns) : null;
    }

    /**
     * Two columns of the result have the name that sorts it: the last one is taken by its place
     */
    private function orderByPosition(): ?array
    {
        $order = $this->getPart(self::ORDER) ?: [];
        $repeated = $this->hasKnownPlaces() ? $this->repeatedInOrder() : [];
        foreach ($repeated as $key => $columns) {
            $direction = is_array($order[$key]) ? $order[$key][1]
                : (preg_match('/\sdesc\s*$/i', (string) $order[$key]) ? self::SQL_DESC : self::SQL_ASC);
            $order[$key] = [new \Zend_Db_Expr((string) (end($columns) + 1)), $direction];
        }
        return $repeated ? $order : null;
    }

    private function hasKnownPlaces(): bool
    {
        return !$this->getPart(self::DISTINCT)
            && !in_array(self::SQL_WILDCARD, array_column($this->getPart(self::COLUMNS), 1), true);
    }

    /**
     * Get the places of the columns with one name, for each part of ORDER BY that has such a name
     *
     * @return array<int, int[]>
     */
    private function repeatedInOrder(): array
    {
        $places = $result = [];
        foreach (array_values($this->getPart(self::COLUMNS)) as $key => [, $column, $alias]) {
            $name = $alias ?? $column;
            if (is_string($name) && $name !== self::SQL_WILDCARD) {
                $places[strtolower($name)][] = $key;
            }
        }
        foreach ($this->getPart(self::ORDER) ?: [] as $key => $item) {
            $isName = preg_match(
                '/^\s*(?:["`]?\w+["`]?\s*\.\s*)?["`]?([a-z_]\w*)["`]?(?:\s+(?:asc|desc))?\s*$/i',
                (string) (is_array($item) ? $item[0] : $item),
                $match
            );
            if ($isName && count($places[strtolower($match[1])] ?? []) > 1) {
                $result[$key] = $places[strtolower($match[1])];
            }
        }
        return $result;
    }

    /**
     * Give the calculated decimal values the digits after the point that MySQL gives
     */
    private function columnsWithDigits(?array $changed): ?array
    {
        // With DISTINCT Oracle sorts only by what is selected, so an expression of ORDER BY stays the same in both places
        $sorted = $this->getPart(self::DISTINCT) ? array_map(
            static fn ($item) => preg_replace('/\s+(?:asc|desc)\s*$/i', '', (string) (is_array($item) ? $item[0] : $item)),
            $this->getPart(self::ORDER) ?: []
        ) : [];
        $columns = $changed ?? $this->getPart(self::COLUMNS);
        $decimalScale = new DecimalScale();
        foreach ($columns as $key => [, $column, $alias]) {
            $sql = $column instanceof \Zend_Db_Expr && $alias !== null && !in_array((string) $column, $sorted, true)
                ? $decimalScale->cast((string) $column, $this->digitsOf(...)) : null;
            if ($sql !== null) {
                $columns[$key][1] = new \Zend_Db_Expr($sql);
                $changed = $columns;
            }
        }
        return $changed === null ? null : $columns;
    }

    /**
     * Get the digits after the point of a column, null if it is not a number or not known
     */
    private function digitsOf(string $name): ?int
    {
        $parts = array_map(static fn (string $part) => trim($part, " \"`\n"), explode('.', $name));
        $column = strtolower((string) array_pop($parts));
        foreach ($this->getPart(self::FROM) as $alias => $from) {
            if (!is_string($from['tableName']) || ($parts && strcasecmp($parts[0], (string) $alias) !== 0)) {
                continue;
            }
            $found = $this->getConnection()->describeTable($from['tableName'])[$column] ?? null;
            if ($found !== null) {
                return match (true) {
                    $found['DATA_TYPE'] === 'decimal' => (int) $found['SCALE'],
                    str_ends_with($found['DATA_TYPE'], 'int') => 0,
                    default => null,
                };
            }
        }
        return null;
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
     * The SQL to run on its own, not inside another query
     */
    public function assembleForResult(): string
    {
        return (new RowOrder())->sort($this)->assemble();
    }

    /**
     * Build the SQL without changes, only with the empty values where MySQL puts them
     */
    public function assembleAsIs(): string
    {
        $order = $this->_parts[self::ORDER];
        $this->_parts[self::ORDER] = (new EmptyFirst())->order($this) ?? $order;
        try {
            return (string) parent::assemble();
        } finally {
            $this->_parts[self::ORDER] = $order;
        }
    }
}

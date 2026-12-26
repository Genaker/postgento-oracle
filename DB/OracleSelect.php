<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Genaker\OracleCompat\DB\Dialect\GroupedColumns;
use Magento\Framework\DB\Select;

/**
 * A select in the SQL of Oracle
 */
class OracleSelect extends Select
{
    /**
     * @inheritDoc
     */
    public function assemble()
    {
        $count = (int) $this->getPart(self::LIMIT_COUNT);
        $offset = (int) $this->getPart(self::LIMIT_OFFSET);
        $isForUpdate = (bool) $this->getPart(self::FOR_UPDATE);
        $isGrouped = (bool) $this->getPart(self::GROUP);
        if (!$count && !$offset && !$isForUpdate && !$isGrouped) {
            return parent::assemble();
        }
        $copy = clone $this;
        $copy->reset(self::LIMIT_COUNT)->reset(self::LIMIT_OFFSET);
        $copy->forUpdate(false);
        if ($isGrouped) {
            (new GroupedColumns())->adjust($copy);
        }
        return $copy->assembleAsIs()
            . ($offset ? " OFFSET $offset ROWS" : '')
            . ($count ? " FETCH NEXT $count ROWS ONLY" : '')
            . ($isForUpdate ? ' FOR UPDATE' : '');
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
     * Build the SQL without changes
     */
    private function assembleAsIs(): string
    {
        return (string) parent::assemble();
    }
}

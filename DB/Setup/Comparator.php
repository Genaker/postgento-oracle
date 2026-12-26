<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Setup;

use Genaker\OracleCompat\DB\Engine;
use Magento\Framework\Setup\Declaration\Schema\Comparator as MagentoComparator;
use Magento\Framework\Setup\Declaration\Schema\Dto\Column;
use Magento\Framework\Setup\Declaration\Schema\Dto\ElementInterface;
use Magento\Framework\Setup\Declaration\Schema\Dto\Index;
use Magento\Framework\Setup\Declaration\Schema\Dto\Table;

/**
 * Compares a declared element with the one in Oracle
 */
class Comparator extends MagentoComparator
{
    public function __construct(private readonly Engine $engine, private readonly ElementData $elementData)
    {
    }

    /**
     * @inheritDoc
     */
    public function compare(ElementInterface $first, ElementInterface $second)
    {
        if (!$this->engine->isOracle()) {
            return parent::compare($first, $second);
        }
        if ($first instanceof Column && $second instanceof Column) {
            return $this->elementData->signature($first) === $this->elementData->signature($second);
        }
        if ($first instanceof Table && $second instanceof Table) {
            // Engine, charset, collation and comment are options of MySQL.
            return $first->getResource() === $second->getResource();
        }
        if ($first instanceof Index && $second instanceof Index) {
            return $first->getColumnNames() === $second->getColumnNames();
        }
        return parent::compare($first, $second);
    }
}

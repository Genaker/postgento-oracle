<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Setup;

use Genaker\OracleCompat\DB\Engine;
use Magento\Framework\DB\Adapter\SqlVersionProvider;
use Magento\Framework\Setup\Declaration\Schema\Db\DefinitionAggregator as MagentoDefinitionAggregator;
use Magento\Framework\Setup\Declaration\Schema\Dto\ElementInterface;

/**
 * Magento passes the definition of an element to the schema writer as text: MySQL's SQL. For Oracle this text is JSON
 * with the element itself, and the writer makes the SQL.
 */
class DefinitionAggregator extends MagentoDefinitionAggregator
{
    public function __construct(
        SqlVersionProvider $sqlVersionProvider,
        private readonly Engine $engine,
        private readonly ElementData $elementData,
        array $definitionProcessors
    ) {
        parent::__construct($sqlVersionProvider, $definitionProcessors);
    }

    /**
     * @inheritDoc
     */
    public function toDefinition(ElementInterface $column)
    {
        return $this->engine->isOracle()
            ? json_encode($this->elementData->of($column), JSON_THROW_ON_ERROR)
            : parent::toDefinition($column);
    }
}

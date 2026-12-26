<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Magento\Framework\DB\Platform\Quote;

/**
 * Quotes names for the database the shop is installed on
 */
class EngineQuote extends OracleQuote
{
    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * @inheritDoc
     */
    public function quoteTableAs($identifier, $alias = null)
    {
        return $this->engine->isOracle()
            ? parent::quoteTableAs($identifier, $alias)
            : Quote::quoteTableAs($identifier, $alias);
    }

    /**
     * @inheritDoc
     */
    protected function getQuoteIdentifierSymbol()
    {
        return $this->engine->isOracle() ? parent::getQuoteIdentifierSymbol() : Quote::getQuoteIdentifierSymbol();
    }
}

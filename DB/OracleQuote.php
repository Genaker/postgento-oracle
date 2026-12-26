<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Magento\Framework\DB\Platform\Quote;

/**
 * Quotes names for Oracle, which does not take AS before the alias of a table
 */
class OracleQuote extends Quote
{
    /**
     * @inheritDoc
     */
    public function quoteTableAs($identifier, $alias = null)
    {
        $quoted = $this->quoteIdentifierAs($identifier);
        if ($alias === null || (is_string($identifier) && $this->lastPart($identifier) === $alias)) {
            return $quoted;
        }
        if ($identifier instanceof \Zend_Db_Expr && !preg_match('/^\s*(\(|[\w".#$]+\s*$)/', $quoted)) {
            // For example a name that already has its alias
            return $quoted;
        }
        return $quoted . ' ' . $this->replaceQuoteSymbol($alias);
    }

    /**
     * @inheritDoc
     */
    protected function getQuoteIdentifierSymbol()
    {
        return '"';
    }

    /**
     * Get the name without the schema
     */
    private function lastPart(string $identifier): string
    {
        $parts = explode('.', $identifier);
        return end($parts);
    }
}

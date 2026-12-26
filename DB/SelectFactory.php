<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Creates selects for Oracle
 */
class SelectFactory extends \Magento\Framework\DB\SelectFactory
{
    /**
     * @inheritDoc
     */
    public function create(AdapterInterface $adapter)
    {
        return new OracleSelect($adapter, $this->selectRenderer, $this->parts);
    }
}

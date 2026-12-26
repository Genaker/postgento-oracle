<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration\Framework;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Magento\TestFramework\Db\Adapter\TransactionInterface;

/**
 * Lets Magento's test framework keep every test in a transaction
 */
class TransactionalAdapter extends Oracle implements TransactionInterface
{
    /**
     * @inheritDoc
     */
    public function beginTransparentTransaction()
    {
        return $this->beginTransaction();
    }

    /**
     * @inheritDoc
     */
    public function commitTransparentTransaction()
    {
        return $this->commit();
    }

    /**
     * @inheritDoc
     */
    public function rollbackTransparentTransaction()
    {
        return $this->rollBack();
    }
}

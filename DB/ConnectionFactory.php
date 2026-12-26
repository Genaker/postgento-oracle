<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Magento\Framework\App\ResourceConnection\ConnectionFactory as MagentoConnectionFactory;
use Magento\Framework\DB\Adapter\DdlCache;

/**
 * Gives the Oracle adapter to connections with the engine "oracle"
 */
class ConnectionFactory extends MagentoConnectionFactory
{
    /**
     * @inheritDoc
     */
    public function create(array $connectionConfig)
    {
        if (!$this->objectManager->get(Engine::class)->isOracleConfig($connectionConfig)) {
            return parent::create($connectionConfig);
        }
        $connection = $this->objectManager->create(Oracle::class, ['config' => $connectionConfig])->getConnection();
        $connection->setCacheAdapter($this->objectManager->get(DdlCache::class));
        return $connection;
    }
}

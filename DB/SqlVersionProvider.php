<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Magento\Framework\App\ResourceConnection;

/**
 * Magento asks for the version only to choose between forms of MySQL's SQL. The adapter reads the one of MySQL 8.4.
 */
class SqlVersionProvider extends \Magento\Framework\DB\Adapter\SqlVersionProvider
{
    public function __construct(
        ResourceConnection $resourceConnection,
        private readonly Engine $engine,
        array $supportedVersionPatterns = []
    ) {
        parent::__construct($resourceConnection, $supportedVersionPatterns);
    }

    /**
     * @inheritDoc
     */
    public function getSqlVersion(string $resource = ResourceConnection::DEFAULT_CONNECTION): string
    {
        return $this->engine->isOracle() ? self::MYSQL_8_4_VERSION . '0' : parent::getSqlVersion($resource);
    }

    /**
     * @inheritDoc
     */
    public function isMysqlGte8029(): bool
    {
        return $this->engine->isOracle() || parent::isMysqlGte8029();
    }

    /**
     * @inheritDoc
     */
    public function isMariaDbEngine(): bool
    {
        return !$this->engine->isOracle() && parent::isMariaDbEngine();
    }

    /**
     * @inheritDoc
     */
    public function getMariaDbSuffixKey(): string
    {
        return $this->engine->isOracle() ? self::MARIA_DB_10_6_11_VERSION : parent::getMariaDbSuffixKey();
    }
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Setup;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Genaker\OracleCompat\DB\Connection\Functions;
use Genaker\OracleCompat\DB\Dialect\OrderSearch;
use Genaker\OracleCompat\DB\Setup\IndexTables;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Creates the functions of the module, prepares the tables of the indexers and the index of the order search at every
 * setup:install and setup:upgrade
 */
class Recurring implements InstallSchemaInterface
{
    public function __construct(
        private readonly Functions $functions,
        private readonly IndexTables $indexTables,
        private readonly OrderSearch $orderSearch
    ) {
    }

    /**
     * @inheritDoc
     */
    public function install(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $adapter = $setup->getConnection();
        if ($adapter instanceof Oracle) {
            $this->functions->createAll($adapter->getConnection());
            $this->indexTables->forgetStatistics($adapter);
            $this->orderSearch->createIndex($adapter, $setup->getTable($this->orderSearch->tableName()));
        }
    }
}

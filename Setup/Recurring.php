<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Setup;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Genaker\OracleCompat\DB\Connection\Functions;
use Genaker\OracleCompat\DB\Setup\IndexTables;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Creates the functions of the module and prepares the tables of the indexers at every setup:install and setup:upgrade
 */
class Recurring implements InstallSchemaInterface
{
    public function __construct(private readonly Functions $functions, private readonly IndexTables $indexTables)
    {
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
        }
    }
}

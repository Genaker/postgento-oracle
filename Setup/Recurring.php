<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Setup;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Genaker\OracleCompat\DB\Connection\Functions;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Creates the functions of the module at every setup:install and setup:upgrade
 */
class Recurring implements InstallSchemaInterface
{
    public function __construct(private readonly Functions $functions)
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
        }
    }
}

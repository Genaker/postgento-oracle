<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Genaker\OracleCompat\DB\Adapter\Pdo\OracleFactory;
use Magento\Framework\App\ResourceConnection\ConnectionAdapterInterface;
use Magento\Framework\DB\LoggerInterface;
use Magento\Framework\DB\Profiler;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Model\ResourceModel\Type\Db;

/**
 * Makes a connection from the settings in env.php
 */
class Oracle extends Db implements ConnectionAdapterInterface
{
    private array $config;

    public function __construct(array $config, private readonly OracleFactory $factory)
    {
        foreach (['host', 'dbname', 'username', 'password'] as $name) {
            if (!isset($config[$name])) {
                throw new \InvalidArgumentException("Oracle adapter: the option '$name' is missing");
            }
        }
        $this->config = $config + ['type' => 'pdo_oci'];
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    public function getConnection(?LoggerInterface $logger = null, ?SelectFactory $selectFactory = null)
    {
        $connection = $this->factory->create(Adapter\Pdo\Oracle::class, $this->config, $logger);
        $profiler = $connection->getProfiler();
        if ($profiler instanceof Profiler) {
            $profiler->setType($this->config['type']);
            $profiler->setHost($this->config['host']);
        }
        return $connection;
    }
}

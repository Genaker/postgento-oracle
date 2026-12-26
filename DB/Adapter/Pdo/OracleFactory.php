<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Adapter\Pdo;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\LoggerInterface;
use Magento\Framework\ObjectManagerInterface;

/**
 * Creates the adapter
 */
class OracleFactory
{
    public function __construct(private readonly ObjectManagerInterface $objectManager)
    {
    }

    /**
     * Create the adapter
     */
    public function create(string $class, array $config, ?LoggerInterface $logger = null): AdapterInterface
    {
        return $this->objectManager->create($class, ['config' => $config] + ($logger ? ['logger' => $logger] : []));
    }
}

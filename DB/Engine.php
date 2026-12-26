<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB;

use Magento\Framework\App\DeploymentConfig;

/**
 * Tells whether the shop was installed on Oracle. If not, the module changes nothing.
 */
class Engine
{
    public const NAMES = ['oracle', 'oci'];

    public function __construct(private readonly DeploymentConfig $deploymentConfig)
    {
    }

    /**
     * Whether the main connection of the shop goes to Oracle
     */
    public function isOracle(): bool
    {
        return $this->isOracleConfig((array) $this->deploymentConfig->get('db/connection/default'));
    }

    /**
     * Whether these settings of a connection are for Oracle
     */
    public function isOracleConfig(array $config): bool
    {
        return in_array(strtolower((string) ($config['engine'] ?? '')), self::NAMES, true);
    }
}

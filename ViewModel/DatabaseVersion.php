<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\ViewModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\View\Element\Block\ArgumentInterface;

/**
 * Gives the name and the version of the database for the footer of the admin
 *
 * The connection knows both already, so no query is sent.
 */
class DatabaseVersion implements ArgumentInterface
{
    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(private readonly ResourceConnection $resourceConnection)
    {
    }

    /**
     * Get the name and the version of the database
     *
     * @return string[] Empty if the shop runs on another database
     */
    public function get(): array
    {
        $pdo = $this->resourceConnection->getConnection()->getConnection();
        if (!$pdo instanceof \PDO || $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'oci') {
            return [];
        }
        // Oracle AI Database 26ai Free Release 23.26.4.0.0 - Develop, Learn, and Run for Free
        return preg_match('/^(.+?) Release ([\d.]+)/', (string) $pdo->getAttribute(\PDO::ATTR_SERVER_INFO), $match)
            ? [$match[1], $match[2]]
            : ['Oracle', (string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION)];
    }
}

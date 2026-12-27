<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Compat\Setup;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Genaker\OracleCompat\DB\Engine;
use Magento\Framework\App\ResourceConnection;
use Magento\Setup\Model\FixtureGenerator\SqlCollector;

/**
 * The generator of test data saves one product and repeats its rows with other values. Magento reads these rows from the
 * text of the queries, which must be of MySQL for that. The adapter for Oracle knows them without the text.
 */
class GiveWrittenRows
{
    /** @var array<int, array{array[], string}> */
    private array $written = [];

    public function __construct(private readonly Engine $engine, private readonly ResourceConnection $resourceConnection)
    {
    }

    /**
     * Start to remember
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterEnable(SqlCollector $subject): void
    {
        $this->adapter()?->rememberWritten(true);
    }

    /**
     * Stop and keep the rows
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterDisable(SqlCollector $subject): void
    {
        $this->written = $this->adapter()?->rememberWritten(false) ?? [];
    }

    /**
     * Give the rows
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetSql(SqlCollector $subject, array $result): array
    {
        return $this->engine->isOracle() ? $this->written : $result;
    }

    private function adapter(): ?Oracle
    {
        $connection = $this->engine->isOracle() ? $this->resourceConnection->getConnection() : null;
        return $connection instanceof Oracle ? $connection : null;
    }
}

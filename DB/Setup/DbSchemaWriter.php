<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Setup;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Genaker\OracleCompat\DB\Engine;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\SqlVersionProvider;
use Magento\Framework\Setup\Declaration\Schema\Db\MySQL\DbSchemaWriter as MysqlDbSchemaWriter;
use Magento\Framework\Setup\Declaration\Schema\Db\Statement;
use Magento\Framework\Setup\Declaration\Schema\Db\StatementAggregator;
use Magento\Framework\Setup\Declaration\Schema\Db\StatementFactory;
use Magento\Framework\Setup\Declaration\Schema\DryRunLogger;
use Magento\Framework\Setup\Declaration\Schema\Dto\Column;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Reference;
use Magento\Framework\Setup\Declaration\Schema\Dto\Factories\Table;

/**
 * Creates and changes the tables of db_schema.xml in Oracle
 */
class DbSchemaWriter extends MysqlDbSchemaWriter
{
    /** MySQL makes all changes of a table at once, Oracle needs them in an order that is always possible */
    private const ORDER = [
        'drop ' . Reference::TYPE, 'drop index', 'drop unique', 'drop primary', 'add ' . Column::TYPE, 'modify',
        'drop ' . Column::TYPE, 'add primary', 'add unique', 'add index', 'reset', 'add ' . Reference::TYPE,
    ];

    public function __construct(
        private readonly ResourceConnection $connections,
        private readonly StatementFactory $statements,
        private readonly DryRunLogger $logger,
        SqlVersionProvider $sqlVersionProvider,
        private readonly Engine $engine,
        ?Table $dtoFactoriesTable = null,
        array $tableOptions = []
    ) {
        parent::__construct(
            $connections,
            $statements,
            $logger,
            $sqlVersionProvider,
            $dtoFactoriesTable,
            $tableOptions
        );
    }

    /**
     * @inheritDoc
     */
    public function createTable($tableName, $resource, array $definition, array $options)
    {
        if (!$this->engine->isOracle()) {
            return parent::createTable($tableName, $resource, $definition, $options);
        }
        return $this->statement($tableName, $tableName, self::CREATE_TYPE, $resource, 'create', array_map(
            static fn (string $element) => json_decode($element, true, 512, JSON_THROW_ON_ERROR),
            array_values($definition)
        ));
    }

    /**
     * @inheritDoc
     */
    public function dropTable($tableName, $resource)
    {
        return $this->engine->isOracle()
            ? $this->statement($tableName, $tableName, self::DROP_TYPE, $resource, 'drop table')
            : parent::dropTable($tableName, $resource);
    }

    /**
     * @inheritDoc
     */
    public function addElement($elementName, $resource, $tableName, $elementDefinition, $elementType)
    {
        if (!$this->engine->isOracle()) {
            return parent::addElement($elementName, $resource, $tableName, $elementDefinition, $elementType);
        }
        $element = json_decode($elementDefinition, true, 512, JSON_THROW_ON_ERROR);
        return $this->statement($elementName, $tableName, self::ALTER_TYPE, $resource, 'add ' . $elementType, $element);
    }

    /**
     * @inheritDoc
     */
    public function modifyColumn($columnName, $resource, $tableName, $columnDefinition)
    {
        if (!$this->engine->isOracle()) {
            return parent::modifyColumn($columnName, $resource, $tableName, $columnDefinition);
        }
        $column = json_decode($columnDefinition, true, 512, JSON_THROW_ON_ERROR);
        return $this->statement($columnName, $tableName, self::ALTER_TYPE, $resource, 'modify', $column);
    }

    /**
     * @inheritDoc
     */
    public function modifyTableOption($tableName, $resource, $optionName, $optionValue)
    {
        return $this->engine->isOracle()
            ? $this->statement($tableName, $tableName, self::ALTER_TYPE, $resource, 'option')
            : parent::modifyTableOption($tableName, $resource, $optionName, $optionValue);
    }

    /**
     * @inheritDoc
     */
    public function dropElement($resource, $elementName, $tableName, $type)
    {
        return $this->engine->isOracle()
            ? $this->statement($elementName, $tableName, self::ALTER_TYPE, $resource, 'drop ' . $type, [$elementName])
            : parent::dropElement($resource, $elementName, $tableName, $type);
    }

    /**
     * @inheritDoc
     */
    public function resetAutoIncrement($tableName, $resource)
    {
        return $this->engine->isOracle()
            ? $this->statement('RESET_AUTOINCREMENT_' . $tableName, $tableName, self::ALTER_TYPE, $resource, 'reset')
            : parent::resetAutoIncrement($tableName, $resource);
    }

    /**
     * @inheritDoc
     */
    public function compile(StatementAggregator $statementAggregator, $dryRun)
    {
        if (!$this->engine->isOracle()) {
            parent::compile($statementAggregator, $dryRun);
            return;
        }
        foreach ($statementAggregator->getStatementsBank() as $bank) {
            $changes = array_map(
                static fn (Statement $statement) => json_decode($statement->getStatement(), true, 512, JSON_THROW_ON_ERROR),
                $bank
            );
            usort($changes, static fn (array $first, array $second) => array_search($first[0], self::ORDER, true)
                <=> array_search($second[0], self::ORDER, true));
            $statement = end($bank);
            $table = $statement->getTableName();
            $adapter = $this->connections->getConnection($statement->getResource());
            foreach ($changes as [$action, $data]) {
                $dryRun
                    ? $this->logger->log("$action $table: " . json_encode($data))
                    : $this->change($adapter, $table, $action, $data);
            }
            if (!$dryRun) {
                array_map('call_user_func', $statement->getTriggers());
            }
        }
    }

    /**
     * Make one change
     */
    private function change(Oracle $adapter, string $table, string $action, array $data): void
    {
        match ($action) {
            'create' => $adapter->createDeclaredTable($table, $data),
            'drop table' => $adapter->dropTable($table),
            'add ' . Column::TYPE => $adapter->addDeclaredColumn($table, $data),
            'modify' => $adapter->modifyDeclaredColumn($table, $data),
            'drop ' . Column::TYPE => $adapter->dropColumn($table, $data[0]),
            'add ' . Reference::TYPE => $adapter->addForeignKey(
                $data['FK_NAME'],
                $table,
                $data['COLUMN_NAME'],
                $data['REF_TABLE_NAME'],
                $data['REF_COLUMN_NAME'],
                $data['ON_DELETE']
            ),
            'drop ' . Reference::TYPE => $adapter->dropForeignKey($table, $data[0]),
            'add primary', 'add unique', 'add index' => $adapter->addIndex($table, ...$data),
            'drop primary', 'drop unique', 'drop index' => $adapter->dropIndex($table, $data[0]),
            'reset' => $adapter->resetIdentity($table),
            'option' => null,
        };
    }

    /**
     * Keep a change until all changes of the table are known
     */
    private function statement(
        string $name,
        string $table,
        string $type,
        string $resource,
        string $action,
        array $data = []
    ): Statement {
        $arguments = [$name, $table, $type, json_encode([$action, $data], JSON_THROW_ON_ERROR), $resource];
        // The last argument lets Magento add a foreign key separately from dropping the one with the same name.
        return $this->statements->create(...[...$arguments, substr((string) strrchr($action, ' '), 1)]);
    }
}

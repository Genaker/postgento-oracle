<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Setup;

use Genaker\OracleCompat\DB\Engine;
use Genaker\OracleCompat\DB\Introspection\SchemaIntrospector;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\Declaration\Schema\Db\DefinitionAggregator;
use Magento\Framework\Setup\Declaration\Schema\Db\MySQL\DbSchemaReader as MysqlDbSchemaReader;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Reference;

/**
 * Reads the tables of Oracle in the form that Magento compares with db_schema.xml
 */
class DbSchemaReader extends MysqlDbSchemaReader
{
    /** @var array<string, array> What was read for all tables at once, by connection */
    private array $schema = [];

    public function __construct(
        private readonly ResourceConnection $connections,
        DefinitionAggregator $definitionAggregator,
        private readonly Engine $engine,
        private readonly SchemaIntrospector $introspector
    ) {
        parent::__construct($connections, $definitionAggregator);
    }

    /**
     * @inheritDoc
     */
    public function readTables($resource)
    {
        if (!$this->engine->isOracle()) {
            return parent::readTables($resource);
        }
        $adapter = $this->connections->getConnection($resource);
        $this->schema[$resource] = $this->introspector->schema($adapter);
        return $this->introspector->tables($adapter);
    }

    /**
     * @inheritDoc
     */
    public function getTableOptions($tableName, $resource)
    {
        return $this->engine->isOracle()
            ? ['engine' => 'innodb', 'comment' => '', 'collation' => 'utf8mb4_general_ci', 'charset' => 'utf8mb4']
            : parent::getTableOptions($tableName, $resource);
    }

    /**
     * @inheritDoc
     */
    public function readColumns($tableName, $resource)
    {
        if (!$this->engine->isOracle()) {
            return parent::readColumns($tableName, $resource);
        }
        $result = [];
        foreach ($this->table($tableName, $resource)['columns'] as $name => $column) {
            $result[$name] = [
                'name' => $name,
                'type' => $column['DATA_TYPE'],
                'nullable' => $column['NULLABLE'],
                'identity' => $column['IDENTITY'],
                'unsigned' => (bool) $column['UNSIGNED'],
                'default' => $column['DEFAULT'],
                'length' => $column['LENGTH'],
                'precision' => $column['PRECISION'],
                'scale' => $column['SCALE'],
                'on_update' => $column['ON_UPDATE'],
                'comment' => null,
            ];
        }
        return $result;
    }

    /**
     * @inheritDoc
     */
    public function readIndexes($tableName, $resource)
    {
        return $this->engine->isOracle()
            ? $this->keys($tableName, $resource, [AdapterInterface::INDEX_TYPE_INDEX, AdapterInterface::INDEX_TYPE_FULLTEXT])
            : parent::readIndexes($tableName, $resource);
    }

    /**
     * @inheritDoc
     */
    public function readConstraints($tableName, $resource)
    {
        return $this->engine->isOracle()
            ? $this->keys($tableName, $resource, [AdapterInterface::INDEX_TYPE_PRIMARY, AdapterInterface::INDEX_TYPE_UNIQUE])
            : parent::readConstraints($tableName, $resource);
    }

    /**
     * @inheritDoc
     */
    public function readReferences($tableName, $resource)
    {
        if (!$this->engine->isOracle()) {
            return parent::readReferences($tableName, $resource);
        }
        $result = [];
        foreach ($this->table($tableName, $resource)['foreignKeys'] as $key) {
            $result[$key['FK_NAME']] = [
                'type' => Reference::TYPE,
                'name' => $key['FK_NAME'],
                'column' => $key['COLUMN_NAME'],
                'referenceTable' => $key['REF_TABLE_NAME'],
                'referenceColumn' => $key['REF_COLUMN_NAME'],
                'onDelete' => $key['ON_DELETE'] ?: 'NO ACTION',
            ];
        }
        return $result;
    }

    /**
     * Indexes of some types
     */
    private function keys(string $table, string $resource, array $types): array
    {
        $result = [];
        foreach ($this->table($table, $resource)['indexes'] as $index) {
            if (in_array($index['INDEX_TYPE'], $types, true)) {
                $isFulltext = $index['INDEX_TYPE'] === AdapterInterface::INDEX_TYPE_FULLTEXT;
                $result[$index['KEY_NAME']] = [
                    'name' => $index['KEY_NAME'],
                    'type' => $isFulltext ? AdapterInterface::INDEX_TYPE_INDEX : $index['INDEX_TYPE'],
                    'indexType' => $isFulltext ? AdapterInterface::INDEX_TYPE_FULLTEXT : 'btree',
                    'column' => array_combine($index['COLUMNS_LIST'], $index['COLUMNS_LIST']),
                ];
            }
        }
        return $result;
    }

    /**
     * What is known about a table
     */
    private function table(string $table, string $resource): array
    {
        $this->schema[$resource] ??= $this->introspector->schema($this->connections->getConnection($resource));
        return $this->schema[$resource][$table] ?? ['columns' => [], 'indexes' => [], 'foreignKeys' => []];
    }
}

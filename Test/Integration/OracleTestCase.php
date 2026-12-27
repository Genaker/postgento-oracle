<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Genaker\OracleCompat\DB\Connection\BindCoercer;
use Genaker\OracleCompat\DB\Connection\ConnectionFactory;
use Genaker\OracleCompat\DB\Connection\DdlCache;
use Genaker\OracleCompat\DB\Connection\ExceptionMapper;
use Genaker\OracleCompat\DB\Connection\Functions;
use Genaker\OracleCompat\DB\Connection\Sequences;
use Genaker\OracleCompat\DB\Dialect\BinaryColumns;
use Genaker\OracleCompat\DB\Dialect\ColumnsAsText;
use Genaker\OracleCompat\DB\Dialect\ColumnType;
use Genaker\OracleCompat\DB\Dialect\ColumnKinds;
use Genaker\OracleCompat\DB\Dialect\LongTexts;
use Genaker\OracleCompat\DB\Dialect\MixedComparison;
use Genaker\OracleCompat\DB\Dialect\MysqlFunctions;
use Genaker\OracleCompat\DB\Dialect\MysqlStatements;
use Genaker\OracleCompat\DB\Dialect\RowsSql;
use Genaker\OracleCompat\DB\Dialect\SelectWriteSql;
use Genaker\OracleCompat\DB\Dialect\SqlExpressions;
use Genaker\OracleCompat\DB\Dialect\SqlText;
use Genaker\OracleCompat\DB\Dialect\TableSql;
use Genaker\OracleCompat\DB\Introspection\SchemaIntrospector;
use Genaker\OracleCompat\DB\OracleQuote;
use Genaker\OracleCompat\DB\SelectFactory;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Logger\Quiet;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Setup\SchemaListener;
use Magento\Framework\Stdlib\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * Runs the adapter on a real Oracle, without an installed Magento
 */
abstract class OracleTestCase extends TestCase
{
    protected const TABLE = 'oc_product';
    protected const PRICE = 'oc_price';

    private static ?Oracle $shared = null;
    protected Oracle $db;

    protected function setUp(): void
    {
        $this->db = self::$shared ??= $this->connect();
        $objects = $this->createStub(ObjectManagerInterface::class);
        $objects->method('get')->willReturnCallback(fn (string $class) => $this->createStub($class));
        ObjectManager::setInstance($objects);
        $listener = new \ReflectionProperty(Oracle::class, 'schemaListener');
        $listener->setValue($this->db, $this->createStub(SchemaListener::class));
        foreach ($this->db->getTables('oc\_%') as $table) {
            $this->db->dropTable($table);
        }
    }

    protected function tearDown(): void
    {
        while ($this->db->getTransactionLevel()) {
            $this->db->rollBack();
        }
    }

    protected function connect(): Oracle
    {
        $quote = new OracleQuote();
        $renderers = [];
        $parts = ['distinct', 'columns', 'union', 'from', 'where', 'group', 'having', 'order', 'limitcount', 'forupdate'];
        foreach ($parts as $sort => $part) {
            $name = ['limitcount' => 'Limit', 'forupdate' => 'ForUpdate'][$part] ?? ucfirst($part);
            $class = 'Magento\\Framework\\DB\\Select\\' . $name . 'Renderer';
            $renderers[$part] = ['renderer' => new $class($quote), 'sort' => $sort, 'part' => $part];
        }
        $types = new ColumnType();
        return new Oracle(
            new Quiet(),
            new SelectFactory(new SelectRenderer($renderers)),
            new DateTime(),
            new ConnectionFactory(new Functions()),
            new ExceptionMapper(),
            new BindCoercer(),
            new DdlCache(new Json()),
            new Sequences(),
            new SchemaIntrospector($types),
            $types,
            new TableSql($types),
            new RowsSql(),
            new SqlExpressions(),
            new SelectWriteSql(),
            new SqlText(),
            new MysqlStatements(),
            new Functions(),
            new MixedComparison(new ColumnKinds()),
            new LongTexts(new ColumnKinds()),
            new BinaryColumns(new ColumnKinds()),
            new ColumnsAsText(),
            new MysqlFunctions(),
            new \Genaker\OracleCompat\DB\Dialect\AggregateWithSelect(),
            new \Genaker\OracleCompat\DB\Dialect\LongLists(),
            new \Genaker\OracleCompat\DB\Dialect\OrderSearch(),
            new \Genaker\OracleCompat\DB\Connection\TemporaryTables(new Functions()),
            new \Genaker\OracleCompat\DB\Dialect\ShortTexts(),
            [
                'host' => getenv('ORACLE_HOST'),
                'dbname' => getenv('ORACLE_SERVICE'),
                'username' => getenv('ORACLE_USER'),
                'password' => getenv('ORACLE_PASSWORD'),
            ]
        );
    }

    protected function createProducts(): void
    {
        $this->db->createTable(
            $this->db->newTable(self::TABLE)
                ->addColumn('id', Table::TYPE_INTEGER, null, ['identity' => true, 'unsigned' => true, 'nullable' => false, 'primary' => true])
                ->addColumn('sku', Table::TYPE_TEXT, 64, ['nullable' => false])
                ->addColumn('name', Table::TYPE_TEXT, 255, [])
                ->addColumn('store_id', Table::TYPE_SMALLINT, null, ['unsigned' => true, 'nullable' => false, 'default' => '0'])
                ->addColumn('price', Table::TYPE_DECIMAL, '12,4', [])
                ->addColumn('body', Table::TYPE_TEXT, '2M', [])
                ->addColumn('file', Table::TYPE_BLOB, '64k', [])
                ->addColumn('day', Table::TYPE_DATE, null, [])
                ->addColumn('created_at', Table::TYPE_TIMESTAMP, null, ['nullable' => false, 'default' => Table::TIMESTAMP_INIT])
                ->addColumn('updated_at', Table::TYPE_TIMESTAMP, null, ['nullable' => false, 'default' => Table::TIMESTAMP_INIT_UPDATE])
                ->addIndex('UNQ_SKU', ['sku'], ['type' => 'unique'])
                ->addIndex('IDX_NAME_STORE', ['name', 'store_id'])
        );
    }

    protected function createPrices(): void
    {
        $this->db->createTable(
            $this->db->newTable(self::PRICE)
                ->addColumn('product_id', Table::TYPE_INTEGER, null, ['unsigned' => true, 'nullable' => false])
                ->addColumn('group_id', Table::TYPE_SMALLINT, null, [])
                ->addColumn('value', Table::TYPE_DECIMAL, '12,2', ['nullable' => false, 'default' => '0.00'])
                ->addColumn('note', Table::TYPE_TEXT, 50, ['nullable' => false])
                ->addIndex('UNQ_PRODUCT_GROUP', ['product_id', 'group_id'], ['type' => 'unique'])
                ->addForeignKey('FK_OC_PRICE', 'product_id', self::TABLE, 'id', Table::ACTION_CASCADE)
        );
    }

    protected function addProducts(int $count = 3): void
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['sku' => "SKU-$i", 'name' => $i % 2 ? 'odd' : 'even', 'store_id' => $i, 'price' => $i * 1.5];
        }
        $this->db->insertMultiple(self::TABLE, $rows);
    }

    protected function from(string $table = self::TABLE, mixed $columns = '*'): Select
    {
        return $this->db->select()->from(['p' => $table], $columns);
    }
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Dialect\ColumnType;
use Genaker\OracleCompat\DB\Dialect\TableSql;
use Genaker\OracleCompat\DB\Introspection\SchemaIntrospector;
use Genaker\OracleCompat\DB\Setup\ElementData;
use Magento\Framework\Setup\Declaration\Schema\Dto\Column;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\Blob;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\Boolean;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\Date;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\Integer;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\Real;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\StringBinary;
use Magento\Framework\Setup\Declaration\Schema\Dto\Columns\Timestamp;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Internal;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Reference;
use Magento\Framework\Setup\Declaration\Schema\Dto\Index;
use Magento\Framework\Setup\Declaration\Schema\Dto\Table;

/**
 * Tables of db_schema.xml: what is created must read back as the same, or setup:upgrade would change it every time
 */
class DeclaredSchemaTest extends OracleTestCase
{
    private ElementData $elements;
    private Table $table;

    protected function setUp(): void
    {
        parent::setUp();
        $types = new ColumnType();
        $this->elements = new ElementData($types, new TableSql($types));
        $this->table = $this->dto('oc_declared');
    }

    public function testColumnsReadBackTheSame(): void
    {
        $columns = $this->columns();
        $this->db->createDeclaredTable('oc_declared', array_map($this->elements->of(...), array_values($columns)));

        $read = $this->db->describeTable('oc_declared');
        foreach ($columns as $name => $column) {
            $this->assertSame($this->elements->signature($column), $this->elements->signature($this->read($name, $read[$name])), $name);
        }
        $this->assertCount(count($columns), $read);
    }

    public function testAColumnCanBeAddedChangedAndMadeAnIdentity(): void
    {
        $int = fn (bool $isIdentity) => new Integer('id', 'int', $this->table, null, false, true, $isIdentity);
        $this->db->createDeclaredTable('oc_declared', [
            $this->elements->of($int(false)),
            $this->elements->of(new Internal('PRIMARY', 'primary', $this->table, 'PRIMARY', [$int(false)])),
        ]);
        $this->db->insert('oc_declared', ['id' => 7]);
        $this->db->modifyDeclaredColumn('oc_declared', $this->elements->of($int(true)));
        $time = new Timestamp('changed', 'timestamp', $this->table, 'CURRENT_TIMESTAMP', false, 'CURRENT_TIMESTAMP');
        $this->db->addDeclaredColumn('oc_declared', $this->elements->of($time));

        $this->assertTrue($this->db->describeTable('oc_declared')['changed']['ON_UPDATE']);
        $this->db->insert('oc_declared', ['changed' => '2020-01-01 00:00:00']);
        $this->assertSame('8', $this->db->lastInsertId('oc_declared'));

        $time = new Timestamp('changed', 'timestamp', $this->table, 'CURRENT_TIMESTAMP', false);
        $this->db->modifyDeclaredColumn('oc_declared', $this->elements->of($time));
        $this->assertFalse($this->db->describeTable('oc_declared')['changed']['ON_UPDATE']);
    }

    public function testIndexesOnTheSameColumnsAndFulltextOnesAreRemembered(): void
    {
        $columns = $this->columns();
        $columns = ['id' => $columns['id'], 'code' => $columns['code']];
        $this->db->createDeclaredTable('oc_declared', array_map($this->elements->of(...), [
            ...array_values($columns),
            new Internal('PRIMARY', 'primary', $this->table, 'PRIMARY', [$columns['id']]),
            new Index('OC_ID', 'index', $this->table, [$columns['id']], 'btree', 'OC_ID'),
            new Index('OC_CODE', 'index', $this->table, [$columns['code']], 'btree', 'OC_CODE'),
            new Internal('OC_UNIQUE', 'unique', $this->table, 'OC_UNIQUE', [$columns['code']]),
            new Index('OC_TEXT', 'index', $this->table, [$columns['code']], 'fulltext', 'OC_TEXT'),
        ]));

        $types = array_column($this->db->getIndexList('oc_declared'), 'INDEX_TYPE', 'KEY_NAME');
        ksort($types);
        $this->assertSame([
            'OC_CODE' => 'index', 'OC_ID' => 'index', 'OC_TEXT' => 'fulltext', 'OC_UNIQUE' => 'unique', 'PRIMARY' => 'primary',
        ], $types);

        // The plain index was covered by the unique one, now it must become real.
        $this->db->dropIndex('oc_declared', 'OC_UNIQUE');
        $this->assertNotNull($this->db->getIndexList('oc_declared')['OC_CODE']['RELATION_NAME']);
        // And the other way round
        $this->db->addIndex('oc_declared', 'OC_UNIQUE', ['code'], 'unique');
        $indexes = $this->db->getIndexList('oc_declared');
        $this->assertSame([null, 'unique'], [$indexes['OC_CODE']['RELATION_NAME'], $indexes['OC_UNIQUE']['INDEX_TYPE']]);
        $this->db->dropIndex('oc_declared', 'OC_TEXT');
        $this->assertArrayNotHasKey('OC_TEXT', $this->db->getIndexList('oc_declared'));
    }

    public function testAForeignKeyCanGoToAUniqueKey(): void
    {
        $columns = $this->columns();
        $this->db->createDeclaredTable('oc_declared', array_map($this->elements->of(...), [
            $columns['id'],
            $columns['code'],
            new Internal('OC_UNIQUE', 'unique', $this->table, 'OC_UNIQUE', [$columns['code']]),
        ]));
        $child = $this->dto('oc_child');
        $code = new StringBinary('code', 'varchar', $child, 32, false);
        $key = new Reference('OC_FK', 'foreign', $child, 'OC_FK', $code, $this->table, $columns['code'], 'CASCADE');
        $this->db->createDeclaredTable('oc_child', array_map($this->elements->of(...), [$code, $key]));

        $this->db->insert('oc_declared', ['code' => 'a']);
        $this->db->insert('oc_child', ['code' => 'A']);
        $this->db->delete('oc_declared', ['code = ?' => 'a']);
        $this->assertSame('0', $this->db->fetchOne('select count(*) from "oc_child"'));

        $this->db->dropForeignKey('oc_child', 'OC_FK')->dropIndex('oc_declared', 'OC_UNIQUE');
        $this->assertSame([], $this->db->getIndexList('oc_declared'));
    }

    public function testAllTablesAreReadAtOnce(): void
    {
        $this->createProducts();
        $this->createPrices();

        $introspector = new SchemaIntrospector(new ColumnType());
        $schema = $introspector->schema($this->db);

        $this->assertContains(self::PRICE, $introspector->tables($this->db));
        $this->assertSame($this->db->describeTable(self::PRODUCTS), $schema[self::PRODUCTS]['columns']);
        $this->assertEquals($this->db->getIndexList(self::PRICE), $schema[self::PRICE]['indexes']);
        $this->assertSame($this->db->getForeignKeys(self::PRICE), $schema[self::PRICE]['foreignKeys']);
    }

    private const PRODUCTS = self::TABLE;

    /**
     * @return array<string, Column>
     */
    private function columns(): array
    {
        $table = $this->table;
        $columns = [
            new Integer('id', 'int', $table, null, false, true, true),
            new Integer('small', 'smallint', $table, null, false, true, false, 0),
            new Integer('no_default', 'bigint', $table, null, false),
            new Integer('empty_number', 'int', $table, null, true),
            new Boolean('is_on', 'boolean', $table, false, true),
            new Real('price', 'decimal', $table, 20, 4, true, false, 0.0),
            new Real('rate', 'decimal', $table, 12, 4, false, true, 1.5),
            new Real('weight', 'float', $table, 0, 0),
            new StringBinary('code', 'varchar', $table, 32, false),
            new StringBinary('title', 'varchar', $table, 255, true, ''),
            new StringBinary('kind', 'varchar', $table, 20, false, "it's"),
            new StringBinary('uuid', 'varbinary', $table, 39),
            new Blob('body', 'text', $table),
            new Blob('page', 'mediumtext', $table, false),
            new Blob('picture', 'blob', $table),
            new Date('day', 'date', $table),
            new Timestamp('created', 'timestamp', $table, 'CURRENT_TIMESTAMP', false),
            new Timestamp('updated', 'timestamp', $table, 'CURRENT_TIMESTAMP', false, 'CURRENT_TIMESTAMP'),
            new Timestamp('ended', 'datetime', $table, 'NULL', true),
            new Timestamp('zero', 'timestamp', $table, '0', false),
        ];
        return array_combine(array_map(static fn (Column $column) => $column->getName(), $columns), $columns);
    }

    /**
     * Make the element that Magento makes of a column in the database
     */
    private function read(string $name, array $column): Column
    {
        ['DATA_TYPE' => $type, 'NULLABLE' => $isNullable, 'DEFAULT' => $default] = $column;
        return match ($type) {
            'int', 'smallint', 'bigint', 'tinyint' => new Integer(
                $name,
                $type,
                $this->table,
                null,
                $isNullable,
                (bool) $column['UNSIGNED'],
                $column['IDENTITY'],
                $default === null ? null : (int) $default
            ),
            'decimal', 'float' => new Real(
                $name,
                $type,
                $this->table,
                (int) $column['PRECISION'],
                (int) $column['SCALE'],
                $isNullable,
                (bool) $column['UNSIGNED'],
                $default === null ? null : (float) $default
            ),
            'varchar', 'varbinary' => new StringBinary($name, $type, $this->table, $column['LENGTH'], $isNullable, $default),
            'date' => new Date($name, $type, $this->table, $isNullable),
            'timestamp', 'datetime' => new Timestamp(
                $name,
                $type,
                $this->table,
                $default ?? 'NULL',
                $isNullable,
                $column['ON_UPDATE'] ? 'CURRENT_TIMESTAMP' : null
            ),
            default => new Blob($name, $type, $this->table, $isNullable),
        };
    }

    private function dto(string $name): Table
    {
        return new Table($name, 'table', $name, 'default', 'innodb', 'utf8mb4', 'utf8mb4_general_ci', '');
    }
}

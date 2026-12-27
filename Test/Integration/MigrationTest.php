<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Connection\Functions;
use Genaker\OracleCompat\DB\Dialect\RowsSql;
use Genaker\OracleCompat\DB\Engine;
use Genaker\OracleCompat\DB\Setup\IndexTables;
use Genaker\OracleCompat\Migration\MysqlSource;
use Genaker\OracleCompat\Migration\OracleTarget;
use Genaker\OracleCompat\Migration\Progress;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Ddl\Table;

/**
 * Writes rows as they come from MySQL
 */
class MigrationTest extends OracleTestCase
{
    private OracleTarget $target;

    protected function setUp(): void
    {
        parent::setUp();
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name) => 'oc_' . $name);
        $resource->method('getTablePrefix')->willReturn('oc_');
        $this->target = new OracleTarget($resource, $this->createStub(Engine::class), new RowsSql(), new IndexTables(), new Functions());
    }

    private function copy(string $table, array $names, array $rows, ?callable $check = null): int
    {
        $columns = array_replace(array_flip($names), array_intersect_key($this->target->columns($table), array_flip($names)));
        return $this->target->copy($table, $columns, $rows, $check ?? static fn () => null);
    }

    public function testValuesAreTheSameAfterTheCopy(): void
    {
        $this->createProducts();
        $this->target->prepare(['product' => 3]);
        $file = random_bytes(100000);
        $body = str_repeat("Опис \u{1F600} \"x\"\\\n", 20000);
        $names = ['id', 'sku', 'name', 'price', 'body', 'file', 'day', 'created_at'];
        $rows = [
            ['7', 'a?:b', '', '0.5000', $body, $file, '2026-12-26', '2026-12-26 10:11:12'],
            ['9', 'Ї', null, null, null, "\0\xff", null, '0000-00-00 00:00:00'],
            ['8', 'c', "tab\t'\"", '-3.2500', '', '', '0000-00-00', '2026-01-01 00:00:00'],
        ];

        self::assertSame(3, $this->copy('product', $names, $rows));

        $rows[1][7] = '1970-01-01 00:00:00';
        $rows[2][6] = null;
        $stored = $this->db->fetchAll($this->from(columns: $names)->order(new \Zend_Db_Expr("decode(id, 7, 1, 9, 2, 3)")));
        self::assertSame($rows, array_map('array_values', $stored));
    }

    public function testTotalsAreCountedAsInMysql(): void
    {
        $this->createProducts();
        $this->copy('product', ['id', 'sku', 'name', 'price', 'body', 'file'], [
            ['1', 'ab', '', '0.2500', "\u{1F600}", "\0\0\0"],
            ['2', 'Ї', null, '0.2500', null, ''],
        ]);
        $columns = array_intersect_key(
            $this->target->columns('product'),
            array_flip(['id', 'sku', 'name', 'price', 'body', 'file', 'day'])
        );

        self::assertSame(
            ['2', 'id' => '3', 'sku' => '3', 'name' => '0', 'price' => '.5', 'body' => '2', 'file' => '3', 'day' => '0'],
            array_combine([0, ...array_keys($columns)], $this->target->totals('product', $columns))
        );
    }

    public function testManyRowsAreWrittenInPieces(): void
    {
        $this->createProducts();
        $rows = static function (): \Generator {
            for ($i = 1; $i <= 5000; $i++) {
                yield [(string) $i, "SKU-$i", "Name $i"];
            }
        };
        $columns = array_intersect_key($this->target->columns('product'), ['id' => 1, 'sku' => 1, 'name' => 1]);

        self::assertSame(5000, $this->target->copy('product', $columns, $rows(), static fn () => null));
        self::assertEquals([5000, 12502500], array_values($this->db->fetchRow('select count(*), sum(id) from oc_product')));
    }

    public function testATableThatFailedTheCheckIsLeftEmpty(): void
    {
        $this->createProducts();
        try {
            $this->copy('product', ['id', 'sku'], [['1', 'a']], static fn () => throw new \RuntimeException('differs'));
            self::fail('The error was lost');
        } catch (\RuntimeException $e) {
            self::assertSame('differs', $e->getMessage());
        }
        self::assertFalse($this->target->hasRows('product'));
        self::assertSame(0, $this->db->getTransactionLevel());
    }

    public function testRowsWithoutAParentAreCopiedAndReported(): void
    {
        $this->createProducts();
        $this->createPrices();
        $progress = $this->createStub(Progress::class);
        $this->target->prepare(['price' => 5000, 'product' => 5000]);
        self::assertNotEmpty($this->off("select index_name from user_indexes where status = 'UNUSABLE'"));
        $this->copy('price', ['product_id', 'group_id', 'value', 'note'], [['5', '1', '1.00', ''], ['1', '1', '2.00', 'x']]);
        $this->copy('product', ['id', 'sku'], [['1', 'a']]);

        self::assertSame(['oc_price: fk_oc_price to oc_product'], $this->target->restore($progress));

        self::assertSame([], $this->off("select index_name from user_indexes where status = 'UNUSABLE'"));
        self::assertSame([], $this->off("select table_name from user_triggers where status = 'DISABLED'"));
        $this->expectException(\Zend_Db_Exception::class);
        $this->db->insert('oc_price', ['product_id' => 77, 'group_id' => 1, 'note' => '']);
    }

    public function testASecondCopyRepairsWhatTheFirstOneLeftOff(): void
    {
        $this->createProducts();
        $this->createPrices();
        $this->target->prepare(['price' => 5000, 'product' => 5000]);
        $this->copy('product', ['id', 'sku'], [['1', 'a']]);

        $this->target->prepare(['price' => 5000, 'product' => 5000]);
        self::assertFalse($this->target->hasRows('product'));
        $this->copy('product', ['id', 'sku'], [['1', 'b']]);

        self::assertSame([], $this->target->restore($this->createStub(Progress::class)));
        self::assertSame([], $this->off("select constraint_name from user_constraints where status = 'DISABLED'"));
    }

    public function testNewRowsGoOnWithTheNumberOfMysql(): void
    {
        $this->createProducts();
        $this->copy('product', ['id', 'sku'], [['5', 'a']]);

        $this->target->continueIds('product', 20);
        $this->db->insert('oc_product', ['sku' => 'b']);
        self::assertEquals(20, $this->db->lastInsertId());

        $this->target->continueIds('product', 3);
        $this->db->insert('oc_product', ['sku' => 'c']);
        self::assertEquals(21, $this->db->lastInsertId());
    }

    public function testTheSearchEngineOfTheNewStoreStays(): void
    {
        $this->db->createTable(
            $this->db->newTable('oc_core_config_data')
                ->addColumn('config_id', Table::TYPE_INTEGER, null, ['identity' => true, 'nullable' => false, 'primary' => true])
                ->addColumn('scope', Table::TYPE_TEXT, 8, ['nullable' => false])
                ->addColumn('scope_id', Table::TYPE_INTEGER, null, ['nullable' => false])
                ->addColumn('path', Table::TYPE_TEXT, 255, ['nullable' => false])
                ->addColumn('value', Table::TYPE_TEXT, '64k', [])
        );
        $host = 'catalog/search/opensearch_server_hostname';
        $this->db->insertMultiple('oc_core_config_data', [
            ['scope' => 'default', 'scope_id' => 0, 'path' => $host, 'value' => 'new'],
            ['scope' => 'default', 'scope_id' => 0, 'path' => 'web/url', 'value' => 'new'],
        ]);
        $this->target->prepare(['core_config_data' => 2]);

        $this->copy('core_config_data', ['config_id', 'scope', 'scope_id', 'path', 'value'], [
            ['1', 'default', '0', $host, 'old'],
            ['2', 'default', '0', 'web/url', 'old'],
        ]);

        self::assertEquals(
            [$host => 'new', 'web/url' => 'old'],
            $this->db->fetchPairs('select path, value from oc_core_config_data')
        );
    }

    public function testATableThatCannotBeCreatedLeavesNothing(): void
    {
        $source = $this->createStub(MysqlSource::class);
        $source->method('definition')->willReturn(
            $this->db->newTable('oc_label')
                ->addColumn('id', Table::TYPE_INTEGER, null, ['nullable' => false, 'primary' => true])
                ->addIndex('IDX_MISSING', ['missing'])
        );
        try {
            $this->target->createTable($source, 'label');
            self::fail('The error was lost');
        } catch (\Exception) {
            self::assertFalse($this->db->isTableExists('oc_label'));
        }
    }

    private function off(string $sql): array
    {
        return $this->db->fetchCol($sql);
    }
}

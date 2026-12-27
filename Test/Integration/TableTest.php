<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Ddl\Trigger;

class TableTest extends OracleTestCase
{
    public function testTheDatabaseIsLeftEmptyBeforeANewInstallation(): void
    {
        if ($this->db->getTables()) {
            $this->markTestSkipped('The test empties the database, and this one has tables of somebody else.');
        }
        $this->createProducts();
        $this->db->query('create view oc_view as select id from oc_product');
        $temporary = $this->db->createTableByDdl(self::TABLE, 'oc_temporary');
        $this->db->createTemporaryTable($temporary);
        $this->db->insert('oc_temporary', ['sku' => 'A']);

        $this->db->query('DROP DATABASE IF EXISTS ' . $this->db->quoteIdentifier('FREEPDB1'));
        $this->db->query('CREATE DATABASE IF NOT EXISTS ' . $this->db->quoteIdentifier('FREEPDB1'));

        $this->assertSame('0', $this->db->fetchOne('select count(*) from user_objects where object_type <> \'LOB\''));
        $this->assertFalse($this->db->isTableExists(self::TABLE));
        $this->createProducts();
        $this->db->insert(self::TABLE, ['sku' => 'B']);
        $this->assertSame('1', $this->db->lastInsertId(self::TABLE));
        $this->assertSame('2', $this->db->fetchOne("SELECT FIND_IN_SET('b', 'a,b')"));
    }

    public function testColumnsAreDescribedAsInMysql(): void
    {
        $this->createProducts();

        $columns = $this->db->describeTable(self::TABLE);

        $this->assertSame(
            ['id', 'sku', 'name', 'store_id', 'price', 'body', 'file', 'day', 'created_at', 'updated_at'],
            array_keys($columns)
        );
        $this->assertSame(
            ['int', 'varchar', 'varchar', 'smallint', 'decimal', 'mediumtext', 'blob', 'date', 'timestamp', 'timestamp'],
            array_column($columns, 'DATA_TYPE')
        );
        $this->assertTrue($columns['id']['IDENTITY'] && $columns['id']['PRIMARY'] && $columns['id']['UNSIGNED']);
        $this->assertSame([false, null, 64], [$columns['sku']['NULLABLE'], $columns['sku']['DEFAULT'], $columns['sku']['LENGTH']]);
        $this->assertSame([12, 4], [$columns['price']['PRECISION'], $columns['price']['SCALE']]);
        $this->assertSame(['0', 'CURRENT_TIMESTAMP'], [$columns['store_id']['DEFAULT'], $columns['created_at']['DEFAULT']]);
        $this->assertSame('id', $this->db->getAutoIncrementField(self::TABLE));
    }

    public function testIndexesAndForeignKeys(): void
    {
        $this->createProducts();
        $this->createPrices();

        $indexes = $this->db->getIndexList(self::PRICE);
        $keys = $this->db->getForeignKeys(self::PRICE);

        $this->assertSame(['product_id', 'group_id'], $indexes['UNQ_PRODUCT_GROUP']['COLUMNS_LIST']);
        $this->assertSame('unique', $indexes['UNQ_PRODUCT_GROUP']['INDEX_TYPE']);
        $this->assertSame([self::TABLE, 'id', 'CASCADE'], [
            $keys['OC_PRICE']['REF_TABLE_NAME'], $keys['OC_PRICE']['REF_COLUMN_NAME'], $keys['OC_PRICE']['ON_DELETE'],
        ]);
        $this->db->dropForeignKey(self::PRICE, 'FK_OC_PRICE')->dropIndex(self::PRICE, 'UNQ_PRODUCT_GROUP');
        $this->assertSame([], $this->db->getForeignKeys(self::PRICE));
        $this->assertSame([], $this->db->getIndexList(self::PRICE));
    }

    public function testNullIsAllowedManyTimesInAUniqueKey(): void
    {
        $this->createProducts();
        $this->createPrices();
        $this->addProducts();
        $row = ['product_id' => 1, 'group_id' => null, 'value' => 1];
        $this->db->insert(self::PRICE, $row);
        $this->db->insert(self::PRICE, $row);
        $this->db->insert(self::PRICE, ['group_id' => 5] + $row);

        $this->expectException(DuplicateException::class);
        $this->db->insert(self::PRICE, ['group_id' => 5] + $row);
    }

    public function testColumnsCanBeChanged(): void
    {
        $this->createProducts();
        $this->addProducts();

        $this->db->addColumn(self::TABLE, 'color', ['type' => Table::TYPE_TEXT, 'length' => 20, 'nullable' => false, 'comment' => 'c']);
        $this->assertSame('', $this->db->fetchOne($this->from(self::TABLE, 'color')->limit(1)));
        $this->db->changeColumn(self::TABLE, 'color', 'colour', ['type' => Table::TYPE_TEXT, 'length' => 40, 'comment' => 'c']);
        $colour = $this->db->describeTable(self::TABLE)['colour'];
        $this->assertSame([40, true, null], [$colour['LENGTH'], $colour['NULLABLE'], $colour['DEFAULT']]);
        $this->db->modifyColumn(self::TABLE, 'store_id', ['type' => Table::TYPE_INTEGER, 'nullable' => false, 'default' => 7, 'comment' => 's']);
        $this->assertSame('7', $this->db->describeTable(self::TABLE)['store_id']['DEFAULT']);
        $this->db->dropColumn(self::TABLE, 'store_id');
        $this->assertSame(['name'], $this->db->getIndexList(self::TABLE)['IDX_NAME_STORE']['COLUMNS_LIST']);
    }

    public function testCopyAndSwapOfTables(): void
    {
        $this->createProducts();
        $this->addProducts();
        $this->db->createTableLike('oc_product_new', self::TABLE);
        $this->assertEquals(
            array_keys($this->db->getIndexList(self::TABLE)),
            array_keys($this->db->getIndexList('oc_product_new'))
        );
        $this->db->query($this->db->insertFromSelect($this->from(), 'oc_product_new'));

        $this->db->renameTablesBatch([
            ['oldName' => self::TABLE, 'newName' => 'oc_product_old'],
            ['oldName' => 'oc_product_new', 'newName' => self::TABLE],
        ]);
        $this->db->dropTable('oc_product_old');

        $this->db->insert(self::TABLE, ['sku' => 'after the swap']);
        // A number can be left out, as MySQL does after INSERT ... SELECT, but none is given twice
        $this->assertGreaterThan(3, (int) $this->db->lastInsertId());
        $this->assertCount(4, $this->db->fetchAll($this->from()));
        $this->assertCount(1, $this->db->fetchCol(
            "select sequence_name from user_sequences where sequence_name like 'SEQ_OC_PRODUCT%'"
        ));
    }

    public function testTruncateStartsIdsFromOne(): void
    {
        $this->createProducts();
        $this->addProducts();
        $this->db->truncateTable(self::TABLE);
        $this->db->insert(self::TABLE, ['sku' => 'first']);

        $this->assertSame('1', $this->db->lastInsertId(self::TABLE));
    }

    public function testTemporaryTables(): void
    {
        $this->createProducts();
        $this->addProducts();

        $this->db->createTemporaryTableFromSelect(
            'oc_tmp',
            ['PRIMARY KEY("name")'],
            $this->from(self::TABLE, ['name', 'price'])->where('store_id > :store')->bind([':store' => 0])
        );
        $this->assertSame(['even', 'odd'], $this->db->fetchCol('select "name" from "oc_tmp" order by 1'));
        $this->db->dropTemporaryTable('oc_tmp');
        $this->db->dropTemporaryTable(self::TABLE);

        $this->assertFalse($this->db->isTableExists('oc_tmp'));
        $this->assertTrue($this->db->isTableExists(self::TABLE));
    }

    /**
     * In MySQL a temporary table belongs to its connection, and nothing is left of it when a process is killed
     */
    public function testATemporaryTableOfAnotherConnection(): void
    {
        $this->createProducts();
        $this->addProducts();
        $make = [
            fn ($db) => $db->createTemporaryTableLike('oc_tmp', self::TABLE),
            fn ($db) => $db->createTemporaryTable(
                $db->newTable('oc_tmp')->addColumn('sku', Table::TYPE_TEXT, 20, [])
            ),
            fn ($db) => $db->createTemporaryTableFromSelect('oc_tmp', ['PRIMARY KEY("sku")'], $this->from(self::TABLE, ['sku'])),
        ];
        foreach ($make as $create) {
            foreach ([false, true] as $isInTransaction) {
                $other = $this->connect();
                $create($other);
                $other->insert('oc_tmp', ['sku' => 'of the other']);

                if ($isInTransaction) {
                    $this->db->beginTransaction();
                }
                $create($this->db);
                $this->db->insert('oc_tmp', ['sku' => 'mine']);
                $this->assertNotContains('of the other', $this->db->fetchCol('select "sku" from "oc_tmp"'));
                $this->assertContains('of the other', $other->fetchCol('select "sku" from "oc_tmp"'));
                $this->db->dropTemporaryTable('oc_tmp');
                if ($isInTransaction) {
                    $this->db->commit();
                }
                $this->assertContains('of the other', $other->fetchCol('select "sku" from "oc_tmp"'));

                // The other process ends without DROP, the table is made again
                $other->closeConnection();
                $this->waitUntilNobodyUses('oc_tmp');
                $create($this->db);
                $this->db->insert('oc_tmp', ['sku' => 'mine']);
                $this->assertContains('mine', $this->db->fetchCol('select "sku" from "oc_tmp"'));
                $this->db->dropTemporaryTable('oc_tmp');
                $this->assertFalse($this->db->isTableExists('oc_tmp'));
            }
        }
    }

    /**
     * Oracle ends a session a moment after its connection is closed, until then the table counts as used
     */
    private function waitUntilNobodyUses(string $table): void
    {
        $tables = new \Genaker\OracleCompat\DB\Connection\TemporaryTables(new \Genaker\OracleCompat\DB\Connection\Functions());
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if ($tables->takeAlone($this->db->getConnection(), $table)) {
                $tables->release($this->db->getConnection(), $table);
                return;
            }
            usleep(100000);
        }
        $this->fail("Oracle did not end the other session in 10 seconds, $table is still in use");
    }

    /**
     * Two processes that rebuild the same index: the table is still empty when the other one drops it
     */
    public function testAnEmptyTemporaryTableOfAnotherConnectionStays(): void
    {
        $this->createProducts();
        foreach ([false, true] as $ifNotExists) {
            foreach ([false, true] as $isInTransaction) {
                $other = $this->connect();
                $other->createTemporaryTableLike('oc_tmp', self::TABLE, $ifNotExists);
                if ($isInTransaction) {
                    $this->db->beginTransaction();
                }
                $this->db->createTemporaryTableLike('oc_tmp', self::TABLE, $ifNotExists);
                $this->db->dropTemporaryTable('oc_tmp');
                if ($isInTransaction) {
                    $this->db->commit();
                }
                $other->insert('oc_tmp', ['sku' => 'of the other']);
                $this->assertSame(['of the other'], $other->fetchCol('select "sku" from "oc_tmp"'));

                $other->dropTemporaryTable('oc_tmp');
                $this->assertFalse($this->db->isTableExists('oc_tmp'));
                $other->closeConnection();
            }
        }
    }

    /**
     * An indexer makes and drops the same table for each part of the products, Oracle keeps it empty in between
     */
    public function testATemporaryTableIsEmptiedInATransaction(): void
    {
        $this->createProducts();
        $this->db->createTemporaryTableLike('oc_emptied', self::TABLE);
        $this->db->beginTransaction();
        $this->db->insert('oc_emptied', ['sku' => 'A']);
        $this->db->insert(self::TABLE, ['sku' => 'kept open']);
        $this->db->truncateTable('oc_emptied');
        $this->assertSame([], $this->db->fetchCol('select "sku" from "oc_emptied"'));
        // Dropped by the method for all tables, and made again
        $this->db->insert('oc_emptied', ['sku' => 'B']);
        $this->db->dropTable('oc_emptied');
        $this->assertFalse($this->db->isTableExists('oc_emptied'));
        $this->db->createTemporaryTableLike('oc_emptied', self::TABLE);
        $this->assertSame([], $this->db->fetchCol('select "sku" from "oc_emptied"'));
        $this->db->rollBack();
        $this->assertSame([], $this->db->fetchCol($this->db->select()->from(self::TABLE, 'sku')->where('sku = ?', 'kept open')));
        $this->db->dropTemporaryTable('oc_emptied');
    }

    public function testATemporaryTableIsReused(): void
    {
        $this->createProducts();
        $made = function (): string {
            $this->db->createTemporaryTableLike('oc_reused', self::TABLE);
            $this->assertSame([], $this->db->fetchCol('select "sku" from "oc_reused"'));
            $this->db->insert('oc_reused', ['sku' => 'A']);
            $this->assertSame('1', $this->db->lastInsertId('oc_reused'));
            $id = $this->db->fetchOne("select object_id from user_objects where object_name = 'OC_REUSED'");
            $this->db->dropTemporaryTable('oc_reused');
            $this->assertFalse($this->db->isTableExists('oc_reused'));
            $this->assertTrue($this->db->dropTemporaryTable('oc_reused'));
            return $id;
        };
        $first = $made();
        $second = $made();
        $this->assertNotSame($first, $second, 'A table that is dropped once is not kept');
        $this->assertSame($second, $made());

        // The original has another column now, and so has the copy
        $this->db->addColumn(self::TABLE, 'later', ['type' => Table::TYPE_INTEGER, 'comment' => 'Later']);
        $this->assertNotSame($second, $third = $made());
        $this->db->createTemporaryTableLike('oc_reused', self::TABLE);
        $this->assertTrue($this->db->tableColumnExists('oc_reused', 'later'));

        // A copy that was changed is not given to the next one
        $this->db->addColumn('oc_reused', 'own', ['type' => Table::TYPE_INTEGER, 'comment' => 'Own']);
        $this->db->dropTemporaryTable('oc_reused');
        $this->db->createTemporaryTableLike('oc_reused', self::TABLE);
        $this->assertFalse($this->db->tableColumnExists('oc_reused', 'own'));
        $this->db->dropTemporaryTable('oc_reused');
        $this->assertSame($made(), $made());

        // Another table can have the name
        $this->db->createTable($this->db->newTable('oc_reused')->addColumn('note', Table::TYPE_TEXT, 20)->setComment('Notes'));
        $this->assertSame(['note'], array_keys($this->db->describeTable('oc_reused')));
        $this->db->dropTable('oc_reused');
    }

    /**
     * Magento asks for its table before each part of the work, the database is asked once
     */
    public function testATemporaryTableThatIsThereIsNotLookedUpAgain(): void
    {
        $this->createProducts();
        $this->db->createTemporaryTableLike('oc_tmp', self::TABLE, true);
        $this->db->insert('oc_tmp', ['sku' => 'stays']);
        $this->db->getProfiler()->setEnabled(true)->clear();
        $this->db->createTemporaryTableLike('oc_tmp', self::TABLE, true);
        $queries = array_map(static fn ($query) => $query->getQuery(), $this->db->getProfiler()->getQueryProfiles() ?: []);
        $this->db->getProfiler()->setEnabled(false);

        $this->assertStringNotContainsString('user_tables', implode("\n", $queries));
        $this->assertSame(['stays'], $this->db->fetchCol('select "sku" from "oc_tmp"'));
        $this->db->dropTemporaryTable('oc_tmp');
        $this->assertFalse($this->db->isTableExists('oc_tmp'));
        $this->db->createTemporaryTableLike('oc_tmp', self::TABLE, true);
        $this->assertSame([], $this->db->fetchCol('select "sku" from "oc_tmp"'));
        $this->db->dropTemporaryTable('oc_tmp');
    }

    public function testAKeyIsAddedToATemporaryTableWithRows(): void
    {
        $this->createProducts();
        $this->addProducts();
        $this->db->createTemporaryTable(
            $this->db->newTable('oc_tmp')->addColumn('id', 'integer')->addColumn('sku', 'text', 64)
        );
        $this->db->query($this->db->insertFromSelect($this->from(self::TABLE, ['id', 'sku']), 'oc_tmp', ['id', 'sku']));
        $before = $this->db->fetchAll($this->from('oc_tmp')->order('id'));
        $this->db->addIndex('oc_tmp', 'id', ['id'], AdapterInterface::INDEX_TYPE_PRIMARY);
        $this->db->addIndex('oc_tmp', 'IDX_SKU', ['sku']);

        $this->assertNotEmpty($before);
        $this->assertSame($before, $this->db->fetchAll($this->from('oc_tmp')));
        $this->assertSame(['PRIMARY', 'IDX_SKU'], array_keys($this->db->getIndexList('oc_tmp')));
        $this->assertSame([], $this->db->fetchCol("select table_name from user_tables where table_name like 'ASIDE%'"));
        $this->db->dropTemporaryTable('oc_tmp');
    }

    /**
     * As in MySQL, work with temporary tables does not end the open transaction
     */
    public function testTemporaryTablesLeaveTheTransactionOpen(): void
    {
        $this->createProducts();
        $this->addProducts();
        $count = $this->db->fetchOne($this->from(self::TABLE, ['count(*)']));

        $this->db->beginTransaction();
        $this->db->delete(self::TABLE);
        $this->db->insert(self::TABLE, ['sku' => 'only here', 'name' => "it's"]);
        for ($i = 0; $i < 2; $i++) {
            $this->db->createTemporaryTableFromSelect('oc_tmp', ['PRIMARY KEY("name")'], $this->from(self::TABLE, ['name']));
            $this->assertSame(["it's"], $this->db->fetchCol('select "name" from "oc_tmp"'));
            $this->db->dropTemporaryTable('oc_tmp');
            $this->assertFalse($this->db->isTableExists('oc_tmp'));

            $this->db->createTemporaryTableLike('oc_tmp', self::TABLE);
            $this->db->insert('oc_tmp', ['sku' => 'copy']);
            $this->assertSame('1', $this->db->lastInsertId('oc_tmp'));
            $this->db->dropTemporaryTable('oc_tmp');

            $table = $this->db->newTable('oc_tmp')
                ->addColumn('id', Table::TYPE_INTEGER, null, ['identity' => true, 'primary' => true, 'nullable' => false])
                ->addColumn('note', Table::TYPE_TEXT, 20, ['default' => "a'b"]);
            $this->db->createTemporaryTable($table);
            $this->db->insert('oc_tmp', ['id' => 5]);
            $this->assertSame("a'b", $this->db->fetchOne('select "note" from "oc_tmp"'));
            $this->db->dropTemporaryTable('oc_tmp');
        }
        $this->db->rollBack();

        $this->assertSame($count, $this->db->fetchOne($this->from(self::TABLE, ['count(*)'])));
        $this->assertSame(
            '0',
            $this->db->fetchOne("select count(*) from user_tables where table_name like 'DROPPED%'"),
            'Dropped tables are removed after the transaction'
        );
    }

    /**
     * Magento makes tables for a new store while the store is being saved
     */
    public function testNewTablesLeaveTheTransactionOpen(): void
    {
        $this->createProducts();
        $this->createPrices();
        $this->db->beginTransaction();
        $this->db->insert(self::TABLE, ['sku' => 'only here']);
        $table = $this->db->newTable('oc_new')
            ->addColumn('id', Table::TYPE_INTEGER, null, ['identity' => true, 'primary' => true, 'nullable' => false])
            ->addColumn('note', Table::TYPE_TEXT, 20, ['default' => "a'b"])
            ->addIndex('IDX_NOTE', ['note']);
        $this->db->createTable($table);
        $this->db->createTableLike('oc_like', self::PRICE);
        $this->db->insert('oc_new', ['id' => 5]);
        $this->db->dropTable('oc_like');
        $this->db->rollBack();

        $this->assertTrue($this->db->isTableExists('oc_new'));
        $this->assertFalse($this->db->isTableExists('oc_like'));
        $this->assertSame('0', $this->db->fetchOne('select count(*) from oc_new'));
        $this->assertSame('0', $this->db->fetchOne($this->from(self::TABLE, ['count(*)'])));
    }

    /**
     * A table that the transaction has changed cannot be changed from outside. Then the transaction ends, as in MySQL.
     */
    public function testAChangedTableInATransaction(): void
    {
        $this->createProducts();
        $this->db->beginTransaction();
        $this->db->insert(self::TABLE, ['sku' => 'a']);
        $this->db->addColumn(self::TABLE, 'more', ['type' => Table::TYPE_INTEGER, 'comment' => 'More']);
        $this->db->commit();

        $this->assertTrue($this->db->tableColumnExists(self::TABLE, 'more'));
        $this->assertSame(['a'], $this->db->fetchCol($this->from(self::TABLE, 'sku')));
    }

    public function testTriggerOfAChangelog(): void
    {
        $this->createProducts();
        $this->db->createTable(
            $this->db->newTable('oc_cl')
                ->addColumn('version_id', Table::TYPE_INTEGER, null, ['identity' => true, 'nullable' => false, 'primary' => true])
                ->addColumn('entity_id', Table::TYPE_INTEGER, null, ['nullable' => false])
        );
        $this->addProducts();
        $trigger = (new Trigger())->setName('trg_oc')->setTime('AFTER')->setEvent('UPDATE')->setTable(self::TABLE);
        $trigger->addStatement(
            'IF (NOT(NEW."name" <=> OLD."name") OR NOT(NEW."price" <=> OLD."price"))'
            . ' THEN INSERT IGNORE INTO "oc_cl" ("entity_id") VALUES (NEW."id"); END IF;'
        );
        $this->db->createTrigger($trigger);

        $this->db->update(self::TABLE, ['name' => 'odd'], ['id = ?' => 1]);
        $this->db->update(self::TABLE, ['name' => null], ['id = ?' => 2]);
        $this->db->update(self::TABLE, ['price' => 8], ['id = ?' => 3]);

        $this->assertSame(['2', '3'], $this->db->fetchCol('select "entity_id" from "oc_cl" order by 1'));
        $this->assertCount(10, $this->db->describeTable(self::TABLE));
        $this->db->modifyColumn(self::TABLE, 'name', ['type' => Table::TYPE_TEXT, 'length' => 100, 'comment' => 'n']);
        $this->db->update(self::TABLE, ['name' => 'ODD'], ['id = ?' => 1]);
        $this->assertSame('1', $this->db->fetchOne('select "entity_id" from "oc_cl" order by "version_id" desc'));
    }

    public function testTimeOfTheUpdateIsSetByItself(): void
    {
        $this->createProducts();
        $this->db->insert(self::TABLE, ['sku' => 'a', 'updated_at' => '2020-01-01 00:00:00']);
        $this->assertSame('2020-01-01 00:00:00', $this->db->fetchOne($this->from(self::TABLE, 'updated_at')));

        $this->db->update(self::TABLE, ['name' => 'x']);

        $time = $this->db->fetchOne($this->from(self::TABLE, 'updated_at'));
        $this->assertEqualsWithDelta(time(), strtotime($time . ' UTC'), 120);
    }

    public function testNumbersOfDocumentsAreNotKeptInMemory(): void
    {
        foreach (['oc_sequence_invoice_1' => '0', self::TABLE => '20'] as $table => $cached) {
            $this->db->dropTable($table);
            $this->db->createTable($this->db->newTable($table)->addColumn('sequence_value', Table::TYPE_INTEGER, null, [
                'identity' => true, 'unsigned' => true, 'nullable' => false, 'primary' => true,
            ]));
            $this->assertSame($cached, (string) $this->db->fetchOne(
                'select cache_size from user_sequences where sequence_name like :of_name',
                ['of_name' => 'SEQ_' . strtoupper($table) . '%']
            ));
            $this->db->insert($table, []);
            $this->assertSame('1', (string) $this->db->lastInsertId($table));
            $this->db->dropTable($table);
        }
    }
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Dialect\RowsSql;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;

class WriteTest extends OracleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProducts();
        $this->createPrices();
    }

    public function testEmptyTextAndNullAreDifferent(): void
    {
        $this->db->insert(self::TABLE, ['sku' => '', 'name' => '']);
        $this->db->insert(self::TABLE, ['sku' => 'b', 'name' => null]);
        $this->db->insertMultiple(self::TABLE, [['sku' => 'c', 'name' => ''], ['sku' => 'd', 'name' => 'x']]);

        $this->assertSame(['' => '', 'b' => null, 'c' => '', 'd' => 'x'], $this->db->fetchPairs(
            $this->from(self::TABLE, ['sku', 'name'])->order('id')
        ));
        $ids = fn (string $where, mixed $value = null) => $this->db->fetchCol(
            $this->from(self::TABLE, 'id')->where($where, $value)->order('id')
        );
        $this->assertSame(['1', '3'], $ids('name = ?', ''));
        $this->assertSame(['1', '3'], $ids("name = ''"));
        $this->assertSame(['1', '3'], $ids("name != 'x'"));
        $this->assertSame(['2'], $ids('name IS NULL'));
        $this->assertSame('1', $this->db->fetchOne('select "id" from "oc_product" where "sku" = :sku', ['sku' => '']));
    }

    public function testNewIds(): void
    {
        $this->db->insert(self::TABLE, ['id' => null, 'sku' => 'a']);
        $this->assertSame('1', $this->db->lastInsertId());
        $this->db->insertMultiple(self::TABLE, [['sku' => 'b'], ['sku' => 'c'], ['sku' => 'd']]);
        $this->assertSame('2', $this->db->lastInsertId());
        $this->db->insert(self::TABLE, ['id' => 50, 'sku' => 'e']);
        $this->assertSame('50', $this->db->lastInsertId());
        $this->db->insert(self::TABLE, ['sku' => 'f']);
        $this->assertSame('51', $this->db->lastInsertId());
        $this->db->query('INSERT INTO "oc_product" ("id", "sku") VALUES (90, \'g\')');
        $this->db->insert(self::TABLE, ['sku' => 'h']);
        $this->assertSame('91', $this->db->lastInsertId());
        $this->db->insert(self::TABLE, ['id' => 0, 'sku' => 'zero']);
        $this->assertSame('zero', $this->db->fetchOne($this->from(self::TABLE, 'sku')->where('id = 0')));
    }

    public function testAnIdWrittenByHandIsNotGivenAgain(): void
    {
        $this->db->insert(self::TABLE, ['id' => 153, 'sku' => 'first']);
        $this->db->insert(self::TABLE, ['sku' => 'second']);
        $this->db->insert(self::TABLE, ['id' => 156, 'sku' => 'third']);
        foreach (['a', 'b', 'c', 'd'] as $sku) {
            $this->db->insert(self::TABLE, ['sku' => $sku]);
        }

        $this->assertSame('7', $this->db->fetchOne($this->from(self::TABLE, 'COUNT(*)')));
        $this->assertGreaterThan(156, (int) $this->db->fetchOne($this->from(self::TABLE, 'id')->where('sku = ?', 'a')));
    }

    public function testAPartIsTakenOutOfALongText(): void
    {
        $this->db->insertMultiple(self::TABLE, [
            ['sku' => 'a', 'body' => '11,12,13'], ['sku' => 'b', 'body' => '12'], ['sku' => 'c', 'body' => ''], ['sku' => 'd', 'body' => '7'],
        ]);
        // As the core removes a deleted option from the values of a multiselect attribute
        $list = $this->db->getConcatSql(["','", 'body', "','"]);
        $this->db->update(
            self::TABLE,
            ['body' => new \Zend_Db_Expr($this->db->quoteInto("TRIM(BOTH ',' FROM REPLACE($list,',?,',','))", 12))],
            'sku != \'c\''
        );
        $this->assertSame(['11,13', '', '', '7'], $this->db->fetchCol($this->from(self::TABLE, 'body')));
    }

    public function testRowsOfAUnionAreCopied(): void
    {
        $this->db->insertMultiple(self::TABLE, [['sku' => 'a', 'price' => 1], ['sku' => 'b', 'price' => 2], ['sku' => 'c', 'price' => 3]]);
        $this->db->createTable(
            $this->db->newTable('oc_copy')
                ->addColumn('product_id', 'integer', null, ['nullable' => false, 'primary' => true])
                ->addColumn('value', 'decimal', '12,4', ['nullable' => false])
                ->addColumn('source_id', 'integer', null, ['nullable' => false])
        );
        $part = fn (int $id) => $this->from(self::TABLE, ['p.id', 'amount' => 'p.price', 'source' => 'p.id'])->where('p.id = ?', $id);
        $union = fn (int $one, int $two) => $this->db->select()->union([$part($one), $part($two)]);
        $rows = fn () => $this->db->fetchAll($this->from('oc_copy'));

        $this->db->query($this->db->insertFromSelect($union(1, 2), 'oc_copy'));
        $this->assertSame([
            ['product_id' => '1', 'value' => '1.0000', 'source_id' => '1'],
            ['product_id' => '2', 'value' => '2.0000', 'source_id' => '2'],
        ], $rows());

        $this->db->update(self::TABLE, ['price' => 20], ['id = ?' => 2]);
        $this->db->query($this->db->insertFromSelect(
            $union(2, 3),
            'oc_copy',
            ['product_id', 'value', 'source_id'],
            AdapterInterface::INSERT_ON_DUPLICATE
        ));
        $this->assertSame(['1.0000', '20.0000', '3.0000'], array_column($rows(), 'value'));
    }

    public function testIdsCopiedIntoATableAreNotGivenAgain(): void
    {
        $this->db->insertMultiple(self::TABLE, [['sku' => 'a'], ['sku' => 'b'], ['sku' => 'c']]);
        $this->db->createTable($this->db->createTableByDdl(self::TABLE, 'oc_copy'));
        $this->db->query($this->db->insertFromSelect($this->from(self::TABLE), 'oc_copy'));
        $this->db->renameTablesBatch([
            ['oldName' => self::TABLE, 'newName' => 'oc_backup'],
            ['oldName' => 'oc_copy', 'newName' => self::TABLE],
        ]);
        $this->db->dropTable('oc_backup');
        $this->db->insert(self::TABLE, ['sku' => 'd']);

        $this->assertGreaterThan(3, (int) $this->db->lastInsertId());
        $this->assertSame(['a', 'b', 'c', 'd'], $this->db->fetchCol($this->from(self::TABLE, 'sku')->order('id')));
    }

    public function testAnIdWrittenByHandDoesNotCloseTheTransaction(): void
    {
        $this->db->beginTransaction();
        $this->db->insert(self::TABLE, ['id' => 700, 'sku' => 'a']);
        $this->db->insert(self::TABLE, ['sku' => 'b']);
        $this->db->rollBack();

        $this->assertSame([], $this->db->fetchAll($this->from()));
    }

    public function testValuesAreReadAsInMysql(): void
    {
        $file = random_bytes(5000);
        $body = str_repeat('Довгий текст ', 20000);
        $row = [
            'sku' => "it's a \\ \"test\" ?:x", 'price' => '0.5', 'body' => $body, 'file' => $file,
            'day' => '2026-02-03', 'created_at' => '2026-02-03 04:05:06', 'store_id' => true,
        ];
        $this->db->insert(self::TABLE, $row);
        $this->db->insertMultiple(self::TABLE, [['sku' => '2'] + $row, ['sku' => '3'] + $row]);
        $this->db->update(self::TABLE, ['name' => 'n', 'body' => $body . '!', 'price' => -0.25], ['id = ?' => 3]);

        $rows = $this->db->fetchAll($this->from()->order('id'));
        $this->assertSame(['0.5000', $body, $file, '2026-02-03', '2026-02-03 04:05:06', '1'], [
            $rows[0]['price'], $rows[0]['body'], $rows[0]['file'], $rows[0]['day'], $rows[0]['created_at'], $rows[0]['store_id'],
        ]);
        $this->assertSame([$row['sku'], $body, $file], [$rows[0]['sku'], $rows[1]['body'], $rows[1]['file']]);
        $this->assertSame(['-0.2500', $body . '!', 'n'], [$rows[2]['price'], $rows[2]['body'], $rows[2]['name']]);
    }

    public function testInsertOnDuplicate(): void
    {
        $this->addProducts();
        $this->db->insertOnDuplicate(self::TABLE, [
            ['sku' => 'sku-1', 'name' => 'new', 'price' => 10],
            ['sku' => 'SKU-9', 'name' => 'added', 'price' => 9],
            ['sku' => 'SKU-9', 'name' => 'added twice', 'price' => 11],
        ], ['name', 'price' => new \Zend_Db_Expr('price + VALUES(price)')]);

        $this->assertSame(
            ['SKU-1' => 'new', 'SKU-2' => 'even', 'SKU-3' => 'odd', 'SKU-9' => 'added twice'],
            $this->db->fetchPairs($this->from(self::TABLE, ['sku', 'name'])->order('sku'))
        );
        $this->assertSame(
            ['11.5000', '20.0000'],
            $this->db->fetchCol($this->from(self::TABLE, 'price')->where('sku IN (?)', ['SKU-1', 'SKU-9'])->order('sku'))
        );
    }

    public function testInsertOnDuplicateByTheIdChangesTheOtherKey(): void
    {
        $this->addProducts();
        $this->db->insertOnDuplicate(self::TABLE, ['id' => 2, 'sku' => 'renamed']);

        $this->assertSame('renamed', $this->db->fetchOne($this->from(self::TABLE, 'sku')->where('id = 2')));
        $this->assertCount(3, $this->db->fetchAll($this->from()));
    }

    /**
     * MySQL numbers new rows in the order in which they are given, and Magento reads them in the order of the ids
     */
    public function testNewRowsGetTheirIdsInTheGivenOrder(): void
    {
        $skus = array_map(static fn (int $number): string => substr(md5((string) $number), 0, 12), range(1, 300));
        $rows = array_map(static fn (string $sku): array => ['sku' => $sku, 'name' => 'n' . $sku], $skus);
        $inOrder = fn (): array => $this->db->fetchCol($this->from(self::TABLE, 'sku')->order('id'));

        $this->db->insertArray(self::TABLE, ['sku', 'name'], $rows, AdapterInterface::INSERT_IGNORE);
        $this->assertSame($skus, $inOrder());
        $this->db->delete(self::TABLE);
        $this->db->insertOnDuplicate(self::TABLE, $rows, ['name']);
        $this->assertSame($skus, $inOrder());
        $this->db->delete(self::TABLE);
        $this->db->insertMultiple(self::TABLE, $rows);
        $this->assertSame($skus, $inOrder());
        $this->db->delete(self::TABLE);
        $this->db->insertArray(self::TABLE, ['sku'], ['mediagallery', 'magento'], AdapterInterface::INSERT_IGNORE);
        $this->assertSame(['mediagallery', 'magento'], $inOrder());
    }

    public function testInsertIgnore(): void
    {
        $this->addProducts();
        $count = $this->db->insertArray(
            self::TABLE,
            ['sku', 'name'],
            [['SKU-1', 'ignored'], ['SKU-8', 'added'], ['SKU-8', 'ignored']],
            AdapterInterface::INSERT_IGNORE
        );

        $this->assertSame(1, $count);
        $this->assertSame('odd', $this->db->fetchOne($this->from(self::TABLE, 'name')->where("sku = 'SKU-1'")));
        $this->assertSame('added', $this->db->fetchOne($this->from(self::TABLE, 'name')->where("sku = 'SKU-8'")));
    }

    public function testInsertFromSelect(): void
    {
        $this->addProducts();
        $select = $this->from(self::TABLE, ['id', new \Zend_Db_Expr('5'), 'price']);
        $fields = ['product_id', 'group_id', 'value'];
        $this->db->query($this->db->insertFromSelect($select, self::PRICE, $fields));
        $this->db->update(self::TABLE, ['price' => 100], ['id = ?' => 1]);
        $twice = $this->db->select()->from(['p' => self::TABLE], ['id', new \Zend_Db_Expr('5'), 'price'])
            ->join(['q' => self::PRICE], 'q.product_id > 1', []);

        $this->db->query($this->db->insertFromSelect($twice, self::PRICE, $fields, AdapterInterface::INSERT_IGNORE));
        $this->assertSame('1.50', $this->db->fetchOne($this->from(self::PRICE, 'value')->where('product_id = 1')));
        $this->db->query($this->db->insertFromSelect($select, self::PRICE, $fields, AdapterInterface::INSERT_ON_DUPLICATE));

        $this->assertSame(
            ['1' => '100.00', '2' => '3.00', '3' => '4.50'],
            $this->db->fetchPairs($this->from(self::PRICE, ['product_id', 'value'])->order('product_id'))
        );
    }

    public function testALongTextIsTakenFromAJoinedTable(): void
    {
        $this->addProducts();
        $long = str_repeat('Довгий ', 6000);
        $this->db->update(self::TABLE, ['body' => $long], ['id = ?' => 1]);
        $select = $this->db->select()->join(['q' => self::TABLE], 'q.id = 1', ['body'])->where('p.id = 2');
        $this->assertSame(1, $this->db->query($this->db->updateFromSelect($select, ['p' => self::TABLE]))->rowCount());
        $this->assertSame($long, $this->db->fetchOne($this->from(self::TABLE, 'body')->where('id = 2')));
    }

    public function testUpdateAndDeleteFromSelect(): void
    {
        $this->addProducts();
        $this->db->insertMultiple(self::PRICE, [
            ['product_id' => 1, 'group_id' => 1, 'value' => 70, 'note' => ''],
            ['product_id' => 2, 'group_id' => 1, 'value' => 80, 'note' => ''],
        ]);
        $select = $this->db->select()->join(['r' => self::PRICE], 'r.product_id = p.id', ['price' => 'value', 'name' => 'note'])
            ->where('p.id < ?', 9);
        $this->assertSame(2, $this->db->query($this->db->updateFromSelect($select, ['p' => self::TABLE]))->rowCount());
        $this->assertSame(
            ['70.0000', '80.0000', '4.5000'],
            $this->db->fetchCol($this->from(self::TABLE, 'price')->order('id'))
        );

        $select = $this->from()->join(['r' => self::PRICE], 'r.product_id = p.id', [])->where('r.value = 80');
        $this->db->query($this->db->deleteFromSelect($select, 'p'));
        $this->assertSame(['1', '3'], $this->db->fetchCol($this->from(self::TABLE, 'id')->order('id')));
        $this->assertSame(1, $this->db->delete(self::TABLE, ['id = ?' => 1]));
        $this->assertSame([], $this->db->fetchAll($this->from(self::PRICE)));
    }

    public function testAnErrorLeavesTheTransactionOpen(): void
    {
        $this->db->beginTransaction();
        $this->db->insert(self::TABLE, ['sku' => 'a']);
        try {
            $this->db->insert(self::TABLE, ['sku' => 'A']);
            $this->fail('The key was written twice');
        } catch (DuplicateException) {
            $this->db->insert(self::TABLE, ['sku' => 'b']);
        }
        $this->db->commit();

        $this->assertSame(['a', 'b'], $this->db->fetchCol($this->from(self::TABLE, 'sku')->order('id')));
    }

    public function testBinaryFilesKeepTheirBytes(): void
    {
        $files = ['', "a\0b", "\0\0", 'text', null];
        foreach ($files as $key => $file) {
            $this->db->insert(self::TABLE, ['id' => $key + 1, 'sku' => "file-$key", 'file' => $file]);
        }

        $this->assertSame($files, $this->db->fetchCol($this->from(self::TABLE, 'file')->order('id')));

        $insert = 'INSERT INTO `oc_product` (`id`, `sku`, `file`) VALUES ';
        $this->db->query($insert . '(:id, :sku, :file)', ['id' => 6, 'sku' => 'file-6', 'file' => '{"entity_id":1}']);
        $this->db->query($insert . "(7, 'file-7', 'text'), (8, 'file-8', null), (9, 'file-9', '')");
        $this->assertSame(
            ['{"entity_id":1}', 'text', null, ''],
            $this->db->fetchCol($this->from(self::TABLE, 'file')->where('id > 5')->order('id'))
        );
    }

    public function testManyRows(): void
    {
        $this->addProducts(3000);

        $this->assertSame('3000', $this->db->fetchOne($this->from(self::TABLE, 'COUNT(*)')));
        $this->assertSame('SKU-3000', $this->db->fetchOne($this->from(self::TABLE, 'sku')->where('id = ?', 3000)));
    }

    public function testStockIsTakenWithCase(): void
    {
        $this->addProducts(3);
        $this->db->update(self::TABLE, ['price' => 10]);
        $changes = $this->db->getCaseSql('id', [1 => "price-'1'", 2 => "price-'2.5'"], 'price');
        $this->db->update(self::TABLE, ['price' => $changes], ['id IN (?)' => ['1', '2'], 'store_id < ?' => '99']);
        $this->db->query("UPDATE oc_product SET price = CASE id WHEN '3' THEN price-'4' ELSE price END WHERE (id IN ('3'))");
        $this->db->query("UPDATE oc_product SET name = CASE sku WHEN 5 THEN 'no' WHEN 'SKU-3' THEN 'yes' END WHERE id = 3");

        $this->assertSame(
            ['1' => '9.0000', '2' => '7.5000', '3' => '6.0000'],
            $this->db->fetchPairs($this->from(self::TABLE, ['id', 'price'])->order('id'))
        );
        $this->assertSame('yes', $this->db->fetchOne($this->from(self::TABLE, 'name')->where('id = 3')));
    }

    public function testCommitWithAnOpenLongText(): void
    {
        $this->addProducts(2);
        $this->db->update(self::TABLE, ['body' => str_repeat('long ', 5000)]);

        $this->db->beginTransaction();
        $this->db->update(self::TABLE, ['name' => 'written'], ['id = ?' => 1]);
        $statement = $this->db->getConnection()->query('select body from oc_product');
        $open = $statement->fetch(\PDO::FETCH_NUM);
        $this->db->commit();
        $this->assertIsResource($open[0]);
        unset($open, $statement);

        $this->assertFalse($this->db->getConnection()->inTransaction());
        $this->db->beginTransaction();
        $this->db->update(self::TABLE, ['name' => 'not written'], ['id = ?' => 1]);
        $this->db->rollBack();
        $this->assertSame('written', $this->db->fetchOne($this->from(self::TABLE, 'name')->where('id = 1')));
    }

    /**
     * The grid of orders is written so when an order gets another number
     */
    public function testARowIsFoundByAnyOfItsKeys(): void
    {
        $this->addProducts();
        $this->db->addIndex(self::TABLE, 'OC_ANY_KEY', ['sku', 'store_id'], 'unique');

        $select = $this->from(self::TABLE, ['id', 'sku' => new \Zend_Db_Expr("CONCAT('new ', p.id)"), 'store_id', 'name'])
            ->where('id < 3');
        $this->db->query($this->db->insertFromSelect($select, self::TABLE, ['id', 'sku', 'store_id', 'name'], 1));
        $this->assertSame(['new 1', 'new 2', 'SKU-3'], $this->db->fetchCol($this->from(self::TABLE, 'sku')->order('id')));

        // The first by its id, the second by its sku, and the last is new
        $this->db->insertOnDuplicate(self::TABLE, [
            ['id' => 1, 'sku' => 'by id', 'store_id' => 1, 'name' => 'a'],
            ['id' => null, 'sku' => 'new 2', 'store_id' => 2, 'name' => 'b'],
            ['id' => null, 'sku' => 'last', 'store_id' => 2, 'name' => 'c'],
        ]);
        $this->assertSame(
            ['by id' => 'a', 'new 2' => 'b', 'SKU-3' => 'odd', 'last' => 'c'],
            $this->db->fetchPairs($this->from(self::TABLE, ['sku', 'name'])->order('id'))
        );
    }

    public function testWrittenRowsAreRememberedOnce(): void
    {
        $this->db->insert(self::TABLE, ['sku' => 'before']);
        $this->db->rememberWritten(true);
        $this->db->insert(self::TABLE, ['sku' => 'a']);
        $this->db->insertMultiple(self::TABLE, [['sku' => 'b', 'id' => 70], ['sku' => 'c', 'id' => 71]]);
        $this->db->insertMultiple(self::TABLE, [['sku' => 'd']]);
        $price = ['product_id' => 1, 'group_id' => 1, 'value' => 7, 'note' => 'x'];
        $this->db->insertOnDuplicate(self::PRICE, $price, ['value']);
        $this->db->insertOnDuplicate(self::TABLE, ['name' => 'no key'], ['name']);

        $this->assertSame([
            [[['sku' => 'a', 'id' => null]], self::TABLE],
            [[['sku' => 'b', 'id' => 70], ['sku' => 'c', 'id' => 71]], self::TABLE],
            [[['sku' => 'd', 'id' => null]], self::TABLE],
            [[$price], self::PRICE],
            [[['name' => 'no key', 'id' => null]], self::TABLE],
        ], $this->db->rememberWritten(false));
        $this->db->insert(self::TABLE, ['sku' => 'after']);
        $this->assertSame([], $this->db->rememberWritten(false));
    }

    public function testNullFromASelectBecomesZeroOrAnEmptyText(): void
    {
        $this->db->createTable(
            $this->db->newTable('oc_not_null')
                ->addColumn('id', 'integer', null, ['nullable' => false, 'primary' => true])
                ->addColumn('number', 'decimal', '12,4', ['nullable' => false])
                ->addColumn('note', 'text', 20, ['nullable' => false])
        );
        $this->addProducts();
        foreach ([0, 1] as $mode) {
            $select = $this->from(self::TABLE, ['id', 'number' => new \Zend_Db_Expr('NULL'), 'note' => new \Zend_Db_Expr('NULL')])
                ->where('id = 1');
            $this->db->query($this->db->insertFromSelect($select, 'oc_not_null', ['id', 'number', 'note'], $mode));
            $this->assertSame(['id' => '1', 'number' => '0.0000', 'note' => ''], $this->db->fetchRow($this->from('oc_not_null')));
        }

        // IF() is not known to Oracle, so this query is corrected first and gets the zero after that
        $select = $this->from(self::TABLE, ['id', 'number' => new \Zend_Db_Expr('IF(id, NULL, 5)'), 'note' => 'sku'])
            ->where('id = 2');
        $this->db->query($this->db->insertFromSelect($select, 'oc_not_null', ['id', 'number', 'note'], 1));
        $this->assertSame('0.0000', $this->db->fetchOne($this->from('oc_not_null', 'number')->where('id = 2')));

        // Several rows are written as in MySQL
        $rows = [['id' => 3, 'number' => null, 'note' => null], ['id' => 4, 'number' => 7, 'note' => 'x']];
        $this->db->insertOnDuplicate('oc_not_null', $rows, ['number', 'note']);
        $this->db->insertMultiple('oc_not_null', [['id' => 5, 'number' => null, 'note' => null], ['id' => 6, 'number' => 1, 'note' => 'y']]);
        foreach ([3, 5] as $id) {
            $row = $this->db->fetchRow($this->from('oc_not_null')->where('id = ?', $id));
            $this->assertSame(['id' => (string) $id, 'number' => '0.0000', 'note' => ''], $row);
        }
    }

    /**
     * The stock index: Oracle knew the table as empty and read all rows of the stock for each product
     */
    public function testRowsAreFoundByTheirKeyThoughOracleThinksTheTableIsEmpty(): void
    {
        $this->db->addIndex(self::PRICE, 'IDX_GROUP', ['group_id']);
        $this->db->query("begin dbms_stats.gather_table_stats(user, 'OC_PRICE'); end;");
        [$source] = (new RowsSql())->source($this->db->describeTable(self::PRICE), ['group_id', 'product_id'], [[
            'group_id' => 1, 'product_id' => 1,
        ]]);
        $sql = (new RowsSql())->merge(
            self::PRICE,
            str_replace('?', "'[[1,1]]'", $source),
            ['group_id', 'product_id'],
            [['product_id', 'group_id']],
            []
        );

        $this->db->getConnection()->exec('explain plan for ' . $sql);

        $used = $this->db->fetchCol(
            "select object_name from plan_table where operation = 'INDEX' order by timestamp desc fetch first 1 row only"
        );
        self::assertStringStartsWith('UNQ_PRODUCT_GROUP', $used[0]);
        $this->db->getConnection()->exec('delete from plan_table');
    }

    public function testALongBinaryFileKeepsItsBytes(): void
    {
        $files = [1 => random_bytes(16384), random_bytes(300000), 'short', random_bytes(40000)];

        $this->db->insert(self::TABLE, ['id' => 1, 'sku' => 'f1', 'file' => $files[1], 'body' => str_repeat('text', 20000)]);
        $this->db->insertMultiple(self::TABLE, [
            ['id' => 2, 'sku' => 'f2', 'file' => $files[2]],
            ['id' => 3, 'sku' => 'f3', 'file' => $files[3]],
        ]);
        $this->db->insert(self::TABLE, ['id' => 4, 'sku' => 'f4']);
        $this->db->update(self::TABLE, ['file' => $files[4]], 'id = 4');
        $this->db->insertOnDuplicate(self::TABLE, ['id' => 3, 'sku' => 'f3', 'file' => $files[2]], ['file']);
        $files[3] = $files[2];

        $this->assertSame($files, $this->db->fetchPairs($this->from(self::TABLE, ['id', 'file'])->order('id')));
    }

    /**
     * Without the hint Oracle plans the selects of the indexers for half a second each time
     */
    public function testASelectToWriteIsPlannedWithoutExpandingOr(): void
    {
        $this->addProducts();
        $this->db->createTemporaryTableLike('oc_copy', self::TABLE);
        $select = $this->from(self::TABLE)->where('id = 1 OR sku IN (?)', ['none']);

        $sql = $this->db->insertFromSelect($select, 'oc_copy');
        $this->assertStringContainsStringIgnoringCase('select /*+ no_expand */', $sql);
        $this->db->query($sql);
        $this->assertEquals($this->db->fetchAll($select), $this->db->fetchAll($this->from('oc_copy')));

        $rows = new \Genaker\OracleCompat\DB\Dialect\RowsSql();
        $this->assertSame('select /*+ full(t) */ 1 from t', $rows->selectToWrite('select /*+ full(t) */ 1 from t'));
    }
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\TableNotFoundException;

class SelectTest extends OracleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProducts();
        $this->createPrices();
        $this->addProducts(6);
    }

    public function testLimit(): void
    {
        $page = $this->from(self::TABLE, 'id')->order('id DESC');

        $this->assertSame(['6', '5'], $this->db->fetchCol((clone $page)->limit(2)));
        $this->assertSame(['4', '3'], $this->db->fetchCol((clone $page)->limitPage(2, 2)));
        $this->assertSame(['6'], $this->db->fetchCol((clone $page)->limit(1)->forUpdate(true)));
    }

    public function testGroupReadsOtherColumns(): void
    {
        $select = $this->from(self::TABLE, ['name', 'sku', 'n' => new \Zend_Db_Expr('COUNT(*)'), 'price'])
            ->group('name')->having('COUNT(*) > 1')->order('name');
        $rows = $this->db->fetchAll($select);
        $this->assertSame([['even', '3'], ['odd', '3']], array_map(static fn (array $row) => [$row['name'], $row['n']], $rows));

        $rows = $this->db->fetchAll($this->from()->joinLeft(['q' => self::PRICE], 'q.product_id = p.id', [])
            ->reset(\Magento\Framework\DB\Select::COLUMNS)->columns(['q.*', 'id', 'sku', 'userName' => 'name'])
            ->group('p.id')->order('sku'));
        $this->assertCount(6, $rows);
        $this->assertSame(['SKU-1', 'odd'], [$rows[0]['sku'], $rows[0]['userName']]);
    }

    public function testColumnsBesideAnAggregate(): void
    {
        $select = $this->from(self::TABLE, [
            'n' => new \Zend_Db_Expr("CASE WHEN p.store_id = 0 AND p.name <> 'p.sku' THEN 1 ELSE MAX(IFNULL(p.id, 0)) END"),
            'same' => new \Zend_Db_Expr('p.name || MIN(p.id)'),
            'bare' => new \Zend_Db_Expr("CASE WHEN store_id = 1 AND 'price' <> name THEN MAX(id) END"),
        ])->group('p.name')->order('name');
        $this->assertStringContainsString("ANY_VALUE(p.store_id) = 0 AND p.name <> 'p.sku'", (string) $select);
        $this->db->update(self::TABLE, ['store_id' => 1]);
        $this->assertSame([['n' => '6', 'same' => 'even2', 'bare' => '6'], ['n' => '5', 'same' => 'odd1', 'bare' => '5']], $this->db->fetchAll($select));
    }

    public function testFunctionsOfMysqlInTheText(): void
    {
        $this->db->update(self::TABLE, ['price' => null, 'name' => "IF(1, 2)"], ['id = ?' => 1]);
        $one = fn (string $sql, string $where = 'id = 1') => $this->db->fetchOne("SELECT $sql AS `v` FROM `oc_product` WHERE $where");

        $this->assertSame('7', $one('IFNULL(price, 7)'));
        $this->assertSame('yes', $one("IF(IFNULL(price, 0) = 0, 'yes', IF(id, 'a', 'b'))"));
        $this->assertSame('a', $one("IF(price > 0, 'yes', IF(id, 'a', 'b'))"));
        $this->assertSame('IF(1, 2)', $one("IF(name = 'IF(1, 2)', name, 'no')"));
        $this->assertSame('1,2,3', $one("GROUP_CONCAT(id SEPARATOR ',')", 'id < 4'));
        $this->assertSame('3; 2; 1', $one("GROUP_CONCAT(DISTINCT id ORDER BY id DESC SEPARATOR '; ')", 'id < 4'));
        $this->assertSame('1 SKU-1', $one('CONCAT_WS(" ", id, price, sku)'));
        $this->assertSame('2', $one("TIMESTAMPDIFF(DAY, TIMESTAMP '2026-01-01 10:00:00', TIMESTAMP '2026-01-04 09:00:00')"));
        $this->assertSame('1', $one('COUNT(*)', 'id = 1 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY'));
        $this->assertSame('0', $one('COUNT(*)', 'id = 1 AND created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY'));
    }

    public function testAComparisonAsAColumn(): void
    {
        $this->db->update(self::TABLE, ['price' => null], ['id = ?' => 3]);
        $select = $this->from(self::TABLE, ['(id < 2) AS isFirst', 'known' => new \Zend_Db_Expr('(price > 0)')])
            ->where('id IN (?)', [1, 2, 3])->order('id');
        $this->assertStringContainsString('CASE WHEN (id < 2) THEN 1', (string) $select);
        $rows = $this->db->fetchAll($select);
        $this->assertSame(['1', '0', '0'], array_column($rows, 'isFirst'));
        $this->assertSame([true, true, false], array_map(static fn (array $row) => $row['known'] !== null, $rows));
    }

    public function testCalculatedDecimalsKeepTheirDigits(): void
    {
        $this->db->update(self::TABLE, ['price' => null], ['id = ?' => 1]);
        $this->db->update(self::TABLE, ['price' => 2], ['id = ?' => 2]);
        $value = fn (string $sql, int $id = 1) => $this->db->fetchOne(
            $this->from(self::TABLE, ['v' => new \Zend_Db_Expr($sql)])->where('id = ?', $id)
        );

        $this->assertSame('0.0000', $value((string) $this->db->getIfNullSql('p.price', '0')));
        $this->assertSame('2.0000', $value('IFNULL(price, id)', 2));
        $this->assertSame('2.0000', $value('SUM(`p`.`price`)', 2));
        $this->assertSame('5.00000', $value('price * 2.5', 2));
        $this->assertSame('3.0000', $value("(CASE WHEN name = 'then' THEN NULL WHEN id > 1 THEN price + 1 ELSE 0 END)", 2));
        $this->assertNull($value('MAX(price)'));
        $this->assertSame('none', $value("CASE WHEN price > 0 THEN 'some' ELSE 'none' END"));
        $this->assertSame('1', $value('MAX(id)'));
        $this->assertSame('1', $value('price / 2', 2));
        $grouped = $this->from(self::TABLE, ['v' => new \Zend_Db_Expr('MIN(price)'), 'store_id'])->where('id = 2')->group('store_id')->order('v');
        $this->assertSame('2.0000', $this->db->fetchOne($grouped));
    }

    public function testAPriceOfAnotherTableKeepsItsDigits(): void
    {
        $this->db->createTable(
            $this->db->newTable('oc_special')
                ->addColumn('product_id', 'integer', null, ['nullable' => false, 'primary' => true])
                ->addColumn('price', 'decimal', '20,6', ['nullable' => false])
        );
        $this->db->insert('oc_special', ['product_id' => 2, 'price' => 40]);
        $select = $this->from(self::TABLE, ['id', 'sku', 'price'])->joinLeft(['special' => 'oc_special'], 'special.product_id = p.id', [
            'price' => $this->db->getCheckSql('special.price IS NOT NULL', 'special.price', 'p.price'),
        ])->where('p.id = 2');

        $this->assertSame('40.000000', $this->db->fetchRow($select)['price']);
        $this->assertSame('40.000000', $this->db->fetchRow($select->order('p.sku'))['price']);
        $this->assertSame('40.000000', $this->db->fetchRow($select->distinct())['price']);
        $sum = new \Zend_Db_Expr('(p.price + p.price)');
        $this->assertCount(6, $this->db->fetchAll($this->from(self::TABLE, ['sum' => $sum])->columns('id')->distinct()->order($sum)));
    }

    public function testAnEmptyTextIsNotFoundInATextSearch(): void
    {
        $this->assertSame([], $this->db->fetchAll("SELECT * FROM `oc_product` WHERE (MATCH (name) AGAINST ('' IN BOOLEAN MODE))"));
        $this->assertSame([], $this->db->fetchAll(
            $this->from(self::TABLE)->where('MATCH (name) AGAINST (' . $this->db->quote('') . ' IN BOOLEAN MODE)')
        ));
    }

    public function testSynonymsAreWholeWords(): void
    {
        $this->db->update(self::TABLE, ['name' => 'british,english'], ['id = ?' => 1]);
        $this->db->update(self::TABLE, ['name' => 'big,huge,Enormous'], ['id = ?' => 2]);
        $this->db->update(self::TABLE, ['name' => 'природній,Київ'], ['id = ?' => 3]);
        $find = fn (string $words): array => $this->db->fetchCol(
            $this->from(self::TABLE, ['id'])->where('MATCH (name) AGAINST (? IN BOOLEAN MODE)', $words)->order('id')
        );
        $this->assertSame(['2'], $find('universe is enormous'));
        $this->assertSame(['1', '2'], $find('+English huge*'));
        $this->assertSame(['3'], $find("київ o'n"));
        $this->assertSame([], $find('engl is the'));
    }

    public function testATextColumnIsACondition(): void
    {
        $this->db->update(self::TABLE, ['name' => null]);
        foreach ([1 => '100000001', 2 => '0', 3 => 'blue', 4 => '7 days'] as $id => $name) {
            $this->db->update(self::TABLE, ['name' => $name], ['id = ?' => $id]);
        }
        $this->assertSame(['1', '4'], $this->db->fetchCol($this->from(self::TABLE, ['id'])->where('name', 'x')->order('id')));
        $this->assertSame(
            ['4'],
            $this->db->fetchCol($this->from(self::TABLE, ['id'])->where('id > 1 AND name')->order('id'))
        );
    }

    public function testATextInDoubleQuotes(): void
    {
        $this->db->update(self::TABLE, ['name' => 'product'], ['id = ?' => 2]);
        $this->assertSame(['2'], $this->db->fetchCol($this->from(self::TABLE, ['id'])->where('p.name = "product"')));
        $this->expectException(\Exception::class);
        $this->db->fetchCol('SELECT "nothing" FROM "oc_product"');
    }

    public function testATextThatLooksLikeAHugeNumber(): void
    {
        $this->assertCount(6, $this->db->fetchCol($this->from(self::TABLE, ['id'])->where('id NOT IN (?)', ['569e2277752'])));
        $this->assertSame(['5'], $this->db->fetchCol($this->from(self::TABLE, ['id'])->where('id IN (?)', ['5abc', '7e999'])));
    }

    public function testALongTextBesideANumberWithTheSameName(): void
    {
        $this->db->delete(self::PRICE);
        $this->db->insert(self::PRICE, ['product_id' => 1, 'value' => 3]);
        $this->db->update(self::TABLE, ['body' => '441,442'], ['id = ?' => 1]);
        $this->db->update(self::TABLE, ['body' => str_repeat('слово ', 9000)], ['id = ?' => 2]);
        $texts = $this->db->select()->from(self::TABLE, ['id', 'value' => 'body']);
        $this->db->query('create table oc_text as ' . $texts);
        foreach (["t.value IN ('441,442')", "FIND_IN_SET('442', t.value) > 0", "t.value IN ('1') OR FIND_IN_SET('441', t.value) > 0"] as $where) {
            $select = $this->db->select()->distinct()->from(['n' => self::PRICE], ['product_id'])
                ->joinRight(['t' => 'oc_text'], 't.id = n.product_id', [])
                ->where($where);
            $this->assertSame(['1'], $this->db->fetchCol($select), $where);
        }
    }

    public function testNamesOfTablesAreInSmallLetters(): void
    {
        $this->assertContains(self::TABLE, $this->db->listTables());
        $this->assertSame($this->db->getTables(), $this->db->listTables());
    }

    public function testAGroupIsTheSelectedColumnWhenSeveralTablesHaveIt(): void
    {
        $select = $this->db->select()
            ->from(['p' => self::TABLE], ['store_id', 'n' => 'COUNT(*)'])
            ->join(['o' => self::TABLE], 'o.id = p.id', [])
            ->group('store_id')
            ->order('store_id');
        $this->assertSame(
            $this->db->fetchPairs('select store_id, count(*) from oc_product group by store_id order by store_id'),
            $this->db->fetchPairs($select)
        );
    }

    public function testDeleteWithALimit(): void
    {
        $delete = 'DELETE FROM `oc_product` WHERE id < 6 LIMIT 3';
        $this->assertSame(3, $this->db->query($delete)->rowCount());
        $this->assertSame(2, $this->db->query($delete)->rowCount());
        $this->assertSame(0, $this->db->query($delete)->rowCount());
        $this->assertSame(['6'], $this->db->fetchCol($this->from(self::TABLE, ['id'])));
    }

    public function testAggregateWithoutGroups(): void
    {
        $inner = new \Zend_Db_Expr("(CASE WHEN (SELECT COUNT(*) FROM oc_price q WHERE q.product_id = p.id) = 0 THEN 0 ELSE 1 END)");
        $this->assertCount(6, $this->db->fetchAll($this->from(self::TABLE, ['id', 'status' => $inner])));

        $row = $this->db->fetchRow($this->from(self::TABLE, [new \Zend_Db_Expr('COUNT(*)'), 'status' => $inner, 'store_id']));
        $this->assertSame(['6', '0'], [current($row), $row['status']]);
        $numbered = $this->from(self::TABLE, ['id', 'n' => new \Zend_Db_Expr('COUNT(*) OVER (PARTITION BY name)')]);
        $this->assertCount(6, $this->db->fetchAll($numbered));
    }

    public function testSortingOfGroupsByAnExpression(): void
    {
        $select = $this->from(self::TABLE, ['name', 'top' => new \Zend_Db_Expr('MAX(id)')])->group('name');
        $order = fn (string $sql) => $this->db->fetchCol((clone $select)->order(new \Zend_Db_Expr($sql)));

        $this->assertSame(['odd', 'even'], $order('p.store_id * 0, name DESC'));
        $this->assertSame(['even', 'odd'], $order('top DESC'));
        $this->assertSame(['even', 'odd'], $order('COALESCE(price, 0) * 0, MAX(p.id) DESC'));
    }

    public function testSortingByANameOfTwoTables(): void
    {
        $select = $this->from(self::TABLE, '*')->joinLeft(['o' => self::TABLE], 'o.id = 7 - p.id', []);
        $ids = fn (\Magento\Framework\DB\Select $select) => implode(array_column($this->db->fetchAll($select), 'id'));

        $this->assertSame('654321', $ids((clone $select)->order(new \Zend_Db_Expr('sku DESC'))));
        $this->assertSame('123456', $ids((clone $select)->order('sku ASC')));
        // The own column with the same name goes first
        $select->columns(['sku' => new \Zend_Db_Expr('COALESCE(o.sku, p.sku)')]);
        $this->assertSame('654', $ids((clone $select)->order('sku')->limit(3)));
    }

    public function testTextSearch(): void
    {
        $this->db->update(self::TABLE, ['name' => 'Anna 100%', 'body' => '{{block block_id="5"}} Blue'], ['id = ?' => 2]);
        $this->db->update(self::TABLE, ['name' => 'Anna 1000', 'body' => '{{block block_id="55"}}'], ['id = ?' => 3]);
        $find = fn (string $sql, string $text) => implode(
            $this->db->fetchCol($this->from(self::TABLE, 'id')->where($sql, $text)->order('id'))
        );

        $this->assertSame('23', $find('MATCH(`p`.name,`p`.body) AGAINST(?)', 'anna'));
        $this->assertSame('2', $find('MATCH(`p`.name,`p`.body) AGAINST(?)', 'blue ann'));
        $this->assertSame('2', $find('MATCH(name) AGAINST(?)', '100%'));
        $this->assertSame('2', $find('MATCH (sku, body) AGAINST (?)', 'block_id="5"'));
        $this->assertSame('3', $find('MATCH (name) AGAINST (? IN BOOLEAN MODE)', '+1000 "word"'));
        $this->assertSame('', $find('MATCH(name) AGAINST(?)', ' '));
        $this->assertSame('', $find('MATCH(name) AGAINST(?)', "o'n"));
    }

    public function testVeryLongValueInAUnion(): void
    {
        $long = str_repeat('Довгий ', 6000);
        $this->db->update(self::TABLE, ['body' => $long, 'name' => null], ['id = ?' => 1]);
        $parts = [];
        foreach (['name', 'body', 'store_id', 'created_at'] as $column) {
            $parts[] = $this->from(self::TABLE, ['value' => $this->db->castToText('p.' . $column)])->where('p.id = 1');
        }
        $values = $this->db->fetchCol($this->db->select()->from(
            ['u' => $this->db->select()->union($parts, \Magento\Framework\DB\Select::SQL_UNION_ALL)]
        ));

        $this->assertSame([null, $long, '1'], array_slice($values, 0, 3));
        $this->db->insertMultiple(self::TABLE, array_map(
            static fn (int $i) => ['sku' => 'N' . $i, 'name' => 'n', 'body' => 'short'],
            range(1, 1500)
        ));
        $this->db->update(self::TABLE, ['body' => 'short'], ['id = ?' => 1]);
        $last = $this->db->fetchOne('SELECT MAX(id) FROM oc_product');
        $this->db->update(self::TABLE, ['body' => $long], ['id = ?' => $last]);
        // Oracle reads the last row, and finds the long text, after it has given many others
        $select = $this->from(self::TABLE, ['id', 'value' => $this->db->castToText('p.body')])->order('id');
        $this->assertCount(1506, $all = $this->db->fetchAll($select));
        $this->assertSame($long, end($all)['value']);
        $statement = $this->db->query($select);
        $this->assertSame('1', $statement->fetch()['id']);
        $this->assertCount(1505, $statement->fetchAll());
        $this->assertFalse($statement->fetch());
        $joined = $this->from(self::TABLE, [])->joinLeft(['q' => self::TABLE], 'q.id = p.id', ['v' => $this->db->castToText('q.body')])
            ->columns(['n' => $this->db->castToText('p.name')])->where('p.id = ?', $last);
        $this->assertSame([['v' => $long, 'n' => 'n']], $this->db->fetchAll($joined));
        $this->assertCount(1506, $this->db->fetchPairs($select));
        $this->assertCount(1506, $this->db->fetchAssoc($select));

        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $values[3]);
    }

    public function testDistinctSortedByAnotherColumn(): void
    {
        $select = $this->from(self::TABLE, 'name')->distinct();

        $this->assertSame(['odd', 'even'], $this->db->fetchCol((clone $select)->order('p.id')));
        $this->assertSame(['even', 'odd'], $this->db->fetchCol((clone $select)->order('name ASC')));
        $this->assertSame(['odd'], $this->db->fetchCol((clone $select)->order(['p.id ASC', 'p.name DESC'])->limit(1)));
        $rows = $this->db->fetchAll(
            (clone $select)->columns(['N' => new \Zend_Db_Expr('COUNT(*)')])->group('p.name')->order('p.sku DESC')
        );
        $this->assertCount(2, $rows);
        $this->assertSame(['name', 'N'], array_keys($rows[0]));
        $this->assertSame('2', $this->db->fetchOne($this->db->select()->from((clone $select)->order('p.id'), 'COUNT(*)')));
    }

    public function testDistinctSortedByAnExpressionWithNamesOfTheResult(): void
    {
        $select = $this->from(self::TABLE, ['name', 'cost' => 'price', 'twice' => new \Zend_Db_Expr('p.id * 2')])->distinct()
            ->where('id < 4')->order(new \Zend_Db_Expr('(LEAST(twice, COALESCE((cost), twice)) * p.store_id) desc'))
            ->order('twice DESC');

        $this->assertSame(['6', '4', '2'], array_column($this->db->fetchAll($select), 'twice'));
    }

    public function testExpressionsAsTextInGroupsAndInTheSorting(): void
    {
        $range = (string) $this->db->getConcatSql([$this->db->getDateFormatSql('created_at', '%Y'), $this->db->quote('-00')]);
        $select = $this->from(self::TABLE, ['n' => 'COUNT(p.id)', 'range' => $range])->group($range)->order('range', 'ASC');
        $this->assertSame([['n' => '6', 'range' => gmdate('Y') . '-00']], $this->db->fetchAll($select));

        $range = (string) $this->db->getDateFormatSql($this->db->getDateAddSql('p.created_at', 0, 'HOUR'), '%Y');
        $this->assertSame([gmdate('Y')], $this->db->fetchCol($this->from(self::TABLE, ['range' => $range])->group($range)));

        $first = (string) $this->db->getCheckSql('p.id > 4', '0', 'p.id');
        $this->assertSame(['5', '6', '1'], $this->db->fetchCol($this->from(self::TABLE, 'id')->order([$first . ' asc', 'id'])->limit(3)));
    }

    public function testDecimalsAndDatesAsText(): void
    {
        $this->db->update(self::TABLE, ['price' => 10, 'day' => '2026-12-26', 'body' => 'long'], 'id = 1');
        $this->db->update(self::TABLE, ['price' => -0.5], 'id = 2');
        $text = fn (string $table, string $column, string $where) => $this->db->select()
            ->from(['t' => $table], ['v' => $this->db->castToText('t.' . $column)])->where($where);
        $this->db->insert(self::PRICE, ['product_id' => 1, 'group_id' => 1, 'value' => 7, 'note' => 'x']);
        $parts = [
            $text(self::TABLE, 'price', 'id < 3'), $text(self::PRICE, 'value', 'product_id = 1'),
            $text(self::TABLE, 'day', 'id = 1'), $text(self::TABLE, 'id', 'id = 1'),
        ];

        $values = $this->db->fetchCol($this->db->select()->union($parts, 'UNION ALL'));
        sort($values, SORT_STRING);
        $this->assertSame(['-0.5000', '1', '10.0000', '2026-12-26', '7.00'], $values);

        $this->db->update(self::TABLE, ['body' => str_repeat('a', 40000)], 'id = 1');
        $parts[] = $text(self::TABLE, 'body', 'id = 1');
        $values = $this->db->fetchCol($this->db->select()->union($parts, 'UNION ALL'));
        $this->assertContains('10.0000', $values);
        $this->assertContains(str_repeat('a', 40000), $values);
    }

    public function testADateIsComparedWithATime(): void
    {
        $this->db->update(self::TABLE, ['day' => '2026-12-26'], 'id = 1');
        $ids = fn (string $where, string $day): array
            => $this->db->fetchCol($this->from(self::TABLE, 'id')->where($where), ['day' => $day]);

        $this->assertSame(['1'], $ids('day = :day', '2026-12-26'));
        $this->assertSame(['1'], $ids('day = :day', '2026-12-26 00:00:00'));
        $this->assertSame(['1'], $ids(':day BETWEEN day AND day', '2026-12-26 00:00:00'));
        $this->assertSame(['1'], $ids('day < :day', '2026-12-26 00:00:01'));
        $this->assertSame('2026-12-26', $this->db->fetchOne($this->from(self::TABLE, 'day')->where('id = 1')));
        $day = $this->db->getDatePartSql('created_at');
        $this->assertSame(gmdate('Y-m-d'), $this->db->fetchOne($this->from(self::TABLE, ['d' => $day])->where('id = 1')));
    }

    public function testRowsInALoop(): void
    {
        $this->db->update(self::TABLE, ['body' => new \Zend_Db_Expr("'text ' || id")]);
        $statement = $this->db->query($this->from(self::TABLE, ['id', 'body'])->where('id < 4')->order('id'));
        $statement->setFetchMode(\Zend_Db::FETCH_NUM);
        $rows = $statement->getIterator();
        $rows->rewind();
        $this->assertSame(['1', 'text 1'], $rows->current());
        $rows->next();
        // Magento sends other queries between the rows of an import.
        $this->assertSame('text 6', $this->db->fetchOne('select body from oc_product where id = 6'));
        $this->assertSame(['2', 'text 2'], $rows->current());

        $read = [];
        foreach ($this->db->query($this->from(self::TABLE, ['id', 'body'])->where('id > 4')->order('id')) as $row) {
            $read[] = $row;
        }
        $this->assertSame([['id' => '5', 'body' => 'text 5'], ['id' => '6', 'body' => 'text 6']], $read);
    }

    public function testLetterCaseDoesNotMatter(): void
    {
        $find = fn (string $where, string $value) => $this->db->fetchCol($this->from(self::TABLE, 'id')->where($where, $value));

        $this->assertSame(['2'], $find('sku = ?', 'sku-2'));
        $this->assertCount(6, $find('sku LIKE ?', 'sku%'));
        $this->assertSame([], $find('sku LIKE ?', 'sku\_%'));
        $this->assertCount(6, $find('sku LIKE ?', '%k\u-%'));
        $this->assertSame(
            ['3'],
            $this->db->fetchCol('select "id" from "oc_product" where "sku" = :date', ['date' => 'sku-3', 'unused' => 1])
        );
    }

    public function testConditions(): void
    {
        $find = fn (string $field, mixed $condition) => implode(',', $this->db->fetchCol(
            $this->from(self::TABLE, 'id')->where($this->db->prepareSqlCondition($field, $condition))->order('id')
        ));
        $this->db->update(self::TABLE, ['name' => '1,22,3'], ['id = ?' => 6]);

        $this->assertSame('6', $find('name', ['finset' => 22]));
        $this->assertSame('', $find('name', ['finset' => 2]));
        $this->assertSame('2,3', $find('id', ['from' => 2, 'to' => 3]));
        $this->assertSame('1,4', $find('id', [['eq' => 1], ['eq' => 4]]));
        $this->assertSame('1,2', $find('id', ['in' => '1,2']));
        $this->assertSame('', $find('id', ['in' => []]));
        $this->assertSame('1,2,3,4,5', $find('name', ['nlike' => '1,%']));
        $this->assertSame('1,3,5', $find('name', ['regexp' => '^od']));
    }

    public function testExpressions(): void
    {
        $value = fn (mixed $sql) => $this->db->fetchOne("select $sql from dual");
        $db = $this->db;

        $this->assertSame('a-', $value($db->getConcatSql(["'a'", "'-'", 'chr(0)'])));
        $this->assertNull($value($db->getConcatSql(["'a'", 'NULL'])));
        $this->assertSame('a, b', $value($db->getConcatSql(["'a'", 'NULL', "'b'"], ', ')));
        $this->assertSame('0', $value($db->getLengthSql("''")));
        $this->assertSame('1', $value($db->getCheckSql('1 = 1', '2 > 1', '0')));
        $this->assertSame('18446744073709551615', $value($db->getIfNullSql('NULL', '~0')));
        $this->assertSame('', $value($db->getIfNullSql('NULL', "''")));
        $this->assertSame('2', $value($db->getFieldSql("'b'", ['a', 'b'])));
        $this->assertNull($value($db->getLeastSql(['1', 'NULL'])));
        $this->assertSame('bc', $value($db->getSubstringSql("'abc'", 2)));
        $this->assertSame('', $value($db->getSubstringSql("'abc'", 9)));

        $day = "'2026-02-28 10:11:12'";
        $this->assertSame('2026-03-28 10:11:12', $value($db->getDateAddSql($day, 1, AdapterInterface::INTERVAL_MONTH)));
        $this->assertSame('2024-02-29 00:00:00', $value(
            $db->getDateSubSql("'2024-03-31'", 1, AdapterInterface::INTERVAL_MONTH)
        ));
        $this->assertSame('2026-02-28 09:11:12', $value($db->getDateSubSql($day, 1, AdapterInterface::INTERVAL_HOUR)));
        $this->assertSame('2026-02-28', $value($db->getDatePartSql($day)));
        $this->assertSame('2026-02 day 28', $value($db->getDateFormatSql($day, '%Y-%m day %d')));
        $this->assertSame('10', $value($db->getDateExtractSql($day, AdapterInterface::INTERVAL_HOUR)));
    }

    public function testGroupConcat(): void
    {
        $select = $this->from(self::TABLE, ['name', 'ids' => $this->db->getGroupConcatSql('id', '-', 'id DESC')])->group('name');

        $this->assertSame(['even' => '6-4-2', 'odd' => '5-3-1'], $this->db->fetchPairs($select->order('name')));
    }

    public function testUnionAndSubselect(): void
    {
        $union = $this->db->select()->union([
            $this->from(self::TABLE, 'id')->where('id = 1'),
            $this->from(self::TABLE, 'id')->where('id = 2'),
        ]);
        $select = $this->db->select()->from(['u' => $union], ['id'])
            ->joinLeft(['p' => self::TABLE], 'p.id = u.id', ['sku'])->order('u.id');

        $this->assertSame(['1' => 'SKU-1', '2' => 'SKU-2'], $this->db->fetchPairs($select));
        $this->assertSame('6', $this->db->fetchOne(
            $this->db->select()->from(['all' => $this->from()], ['n' => new \Zend_Db_Expr('COUNT(*)')])
        ));
    }

    public function testMissingTable(): void
    {
        $this->expectException(TableNotFoundException::class);
        $this->db->fetchAll('select * from "oc_nothing"');
    }

    public function testNumbersAreComparedWithTextsAsInMysql(): void
    {
        $this->db->insert(self::TABLE, ['sku' => '2', 'name' => 'zero', 'store_id' => 0]);
        $names = fn (string $condition, array $bind = []) => $this->db->fetchCol(
            "select \"name\" from \"oc_product\" \"p\" where $condition order by \"p\".\"id\"",
            $bind
        );

        $this->assertSame(['zero'], $names("\"p\".\"store_id\" IN('')"));
        $this->assertSame(['zero'], $this->db->fetchCol($this->from(self::TABLE, 'name')->where('p.store_id IN (?)', [''])));
        $this->assertSame(['odd', 'zero'], $names("\"p\".\"store_id\" IN('', '1x')"));
        $this->assertSame(['zero'], $names('p.store_id = :store', [':store' => 'none']));
        $this->assertSame(['zero'], $names('name <> ? and store_id = ?', ['odd', '']));
        $this->assertSame(['zero'], $names('p.sku = 2'));
        $this->assertSame([], $names('p.sku = p.store_id'));
    }

    public function testVeryLongValuesOfTheSearchIndex(): void
    {
        $long = str_repeat('Довгий ', 6000);
        $this->db->update(self::TABLE, ['body' => $long], ['id = ?' => 1]);
        $parts = [];
        foreach (['name', 'body', 'store_id'] as $column) {
            $value = $this->db->getCheckSql('s.id > 0', 's.' . $column, 'p.' . $column);
            $parts[] = $this->from(self::TABLE, ['id', 'value' => $this->db->castToText($value)])->distinct()
                ->joinLeft(['s' => self::TABLE], 's.id = p.id', [])
                ->joinLeft(['twice' => self::TABLE], 'twice.id < 3', [])
                ->where('p.id = 1');
        }
        $rows = $this->db->fetchAll($this->db->select()->union($parts, \Magento\Framework\DB\Select::SQL_UNION_ALL));

        $this->assertCount(3, $rows);
        $this->assertSame(['1'], array_values(array_unique(array_column($rows, 'id'))));
        $this->assertSame([$long, '1'], array_slice(array_column($rows, 'value'), 1));
    }

    public function testLongTextsAreComparedAsInMysql(): void
    {
        $long = str_repeat('слово ', 2500);
        foreach (['Red', 'red', 'Blue', $long, $long, null] as $i => $body) {
            $this->db->update(self::TABLE, ['body' => $body], ['id = ?' => $i + 1]);
        }
        $lengths = fn (array $texts) => array_map(static fn (?string $text) => mb_strlen((string) $text), $texts);

        $distinct = $this->db->fetchCol($this->from(self::TABLE, 'body')->distinct()->where('body IS NOT NULL'));
        $this->assertCount(3, $distinct);
        $this->assertContains($long, $distinct);
        $rows = $this->db->fetchAll('SELECT DISTINCT "p"."body", "p"."store_id" FROM "oc_product" "p" WHERE p.id = 3');
        $this->assertSame([['body' => 'Blue', 'store_id' => '3']], $rows);

        $this->assertSame(['1', '2'], $this->db->fetchCol($this->from(self::TABLE, 'id')->where('p.body = ?', 'RED')->order('id')));
        $this->assertSame(['1', '2'], $this->db->fetchCol($this->from(self::TABLE, 'id')->where('p.body LIKE ?', 'r%')->order('id')));
        $this->assertSame(['3'], $this->db->fetchCol($this->from(self::TABLE, 'id')->where('p.body IN (?)', ['blue', 'x'])));
        $sorted = $this->db->fetchCol($this->from(self::TABLE, 'body')->where('id < 5')->order(['body', 'id']));
        $this->assertSame([4, 3, 3, 15000], $lengths($sorted));

        $groups = $this->db->fetchPairs(
            $this->from(self::TABLE, ['body', new \Zend_Db_Expr('COUNT(*)')])->where('id < 4')->group('body')->order('body')
        );
        $this->assertSame(['1', '2'], array_values($groups));
        $this->assertSame('Red', $this->db->fetchOne($this->from(self::TABLE, ['m' => new \Zend_Db_Expr('MAX(p.body)')])->where('id = 1')));
        $this->assertSame(1, $this->db->update(self::TABLE, ['body' => 'green'], ['body = ?' => 'BLUE']));

        $this->db->update(self::TABLE, ['body' => str_repeat($long, 2)], ['id = ?' => 6]);
        $this->assertSame([30000], $lengths($this->db->fetchCol($this->from(self::TABLE, 'body')->where('id = 6')->order('body'))));

        $this->db->update(self::TABLE, ['body' => str_repeat($long, 2) . 'x'], ['id = ?' => 5]);
        $this->db->update(self::TABLE, ['body' => str_repeat($long, 2)], ['id = ?' => 4]);
        $texts = $lengths($this->db->fetchCol($this->from(self::TABLE, ['b' => 'body', 'kind' => new \Zend_Db_Expr("COALESCE('a', 'b')")])
            ->distinct()->where('id > ?', 3)));
        sort($texts);
        $this->assertSame([30000, 30001], $texts);

        $this->expectExceptionMessage('ORA-');
        $this->db->fetchCol($this->from(self::TABLE, 'body')->group('body'));
    }

    /**
     * As the index of catalog price rules counts its share of rows
     */
    public function testASelectBesideAnAggregate(): void
    {
        $share = new \Zend_Db_Expr(sprintf('COUNT(*) * 100.0 / NULLIF((SELECT COUNT(*) FROM "%s"), 0)', self::TABLE));

        $select = $this->db->select()->from(self::TABLE, ['share' => $share]);
        $this->assertSame(['share' => '100'], $this->db->fetchRow($select));
        $this->assertSame('0', $this->db->fetchOne($select->where('store_id IN (?)', [100])));
    }

    public function testSortingOfWholeRowsAndOfRepeatedNames(): void
    {
        $this->db->createTable($this->db->newTable('oc_sort')->addColumn('id', 'integer')->addColumn('store_id', 'integer'));
        $this->db->insertMultiple('oc_sort', [['id' => 1, 'store_id' => 7], ['id' => 2, 'store_id' => 8], ['id' => 3, 'store_id' => 9]]);
        $rows = $this->db->fetchAll(
            $this->from('oc_sort', ['*'])->distinct()
                ->join(['s' => 'oc_sort'], 's.id = p.id', ['*', 'twice' => new \Zend_Db_Expr('s.store_id * 2')])
                ->order(new \Zend_Db_Expr('(p.id * -1)ASC'))->limit(2)
        );
        $this->assertSame([2, true], [count($rows), $rows[0]['id'] > $rows[1]['id']]);
        $this->assertSame((int) $rows[0]['store_id'] * 2, (int) $rows[0]['twice']);

        $select = $this->from(self::TABLE, ['number' => 'store_id', 'name'])
            ->columns(['number' => new \Zend_Db_Expr('COUNT(*)')])->group('name')->order('number DESC')->limit(1);
        $this->assertSame($this->db->fetchOne($this->from(self::TABLE, ['c' => new \Zend_Db_Expr('COUNT(*)')])
            ->group('name')->order('c DESC')->limit(1)), $this->db->fetchRow($select)['number']);

        $this->assertNotEmpty($this->db->fetchCol(
            $this->from(self::TABLE, 'id')->where('TIME_TO_SEC(TIMEDIFF(CURRENT_TIMESTAMP, `updated_at`)) >= 0')
        ));
    }

    public function testExpressionsAsTextAndConditionsOfGroups(): void
    {
        // Core sometimes gives an expression as a text
        $row = $this->db->fetchRow($this->from(self::TABLE, [
            'both' => (string) $this->db->getConcatSql(['p.sku', "' '", 'p.name']),
            'part' => (string) $this->db->getSubstringSql('p.sku', 1, 3),
            'size' => (string) $this->db->getLengthSql('p.sku'),
        ])->where('id = 1'));
        $this->assertSame(['part' => 'SKU', 'size' => '5'], array_slice($row, 1));

        $this->assertNotEmpty($this->db->fetchAll(
            $this->from(self::TABLE, ['name', 'all' => new \Zend_Db_Expr('COUNT(*)')])
                ->group('p.name')->having('p.store_id > ?', 0)->having('COUNT(*) > ?', 0)
        ));
    }

    public function testABinaryColumnIsComparedWithText(): void
    {
        $this->db->createTable(
            $this->db->newTable('oc_binary')
                ->addColumn('id', 'integer', null, ['nullable' => false, 'primary' => true])
                ->addColumn('uuid', 'varbinary', 39, [])
        );
        $this->db->insertMultiple('oc_binary', [['id' => 1, 'uuid' => '5a12-c1'], ['id' => 2, 'uuid' => 'b8, e2'], ['id' => 3, 'uuid' => '']]);
        $ids = fn (string $where, $value = null): array
            => $this->db->fetchCol($this->from('oc_binary', 'id')->where($where, $value)->order('id'));

        $this->assertSame(['5a12-c1', 'b8, e2', ''], $this->db->fetchCol($this->from('oc_binary', 'uuid')->order('id')));
        $this->assertSame(['1'], $ids('uuid = ?', '5a12-c1'));
        $this->assertSame(['1'], $ids('p.uuid = ? AND id = 1', '5a12-c1'));
        $this->assertSame(['3'], $ids('uuid = ?', ''));
        $this->assertSame(['2', '3'], $ids('uuid <> ?', '5a12-c1'));
        $this->assertSame(['1', '2'], $ids('uuid IN (?)', ['5a12-c1', 'b8, e2']));
        $this->assertSame(['3'], $ids('uuid NOT IN (?)', ['5a12-c1', 'b8, e2']));
        $this->assertSame('2', $this->db->fetchOne('SELECT id FROM oc_binary WHERE uuid = :uuid', ['uuid' => 'b8, e2']));

        $insert = 'INSERT INTO oc_binary (`id`, `uuid`) VALUES ';
        $this->db->query($insert . '(:id, :uuid);', ['id' => 4, 'uuid' => 'abcd']);
        $this->db->query($insert . "(5, 'uuid-5')");
        $this->db->query($insert . '(?, ?)', [6, null]);
        $this->assertSame(['abcd', 'uuid-5', null], $this->db->fetchCol($this->from('oc_binary', 'uuid')->where('id > 3')->order('id')));

        $this->db->update('oc_binary', ['uuid' => 'new'], ['uuid = ?' => 'b8, e2']);
        $this->assertSame(1, $this->db->delete('oc_binary', ['uuid = ?' => 'new']));
    }

    public function testRowsComeByTheKeyUnlessTheSelectSortsThem(): void
    {
        $this->db->createTable(
            $this->db->newTable('oc_order')
                ->addColumn('id', 'integer', null, ['nullable' => false, 'primary' => true])
                ->addColumn('kind', 'integer', null, ['nullable' => false])
        );
        foreach ([[5, 1], [2, 3], [9, 1], [1, 3], [4, 2]] as [$id, $kind]) {
            $this->db->insert('oc_order', ['id' => $id, 'kind' => $kind]);
        }
        $this->assertSame(['1', '2', '4', '5', '9'], $this->db->fetchCol($this->from('oc_order', 'id')));
        $this->assertSame(['1', '2'], $this->db->fetchCol($this->from('oc_order', 'id')->limit(2)));
        $this->assertSame(['1', '2', '4', '5', '9'], $this->db->fetchCol($this->from('oc_order', 'id')->order('p.kind DESC')));
        $this->assertSame(['1', '2', '3'], $this->db->fetchCol($this->from('oc_order', 'kind')->group('kind')));
        $this->assertSame('5', $this->db->fetchOne($this->from('oc_order', 'COUNT(*)')));
        $this->assertSame(['1', '2', '4', '5', '9'], $this->db->fetchCol($this->from('oc_order', 'id')->forUpdate(true)));

        $inner = $this->from('oc_order', 'id')->where('kind = 3');
        $this->assertStringNotContainsStringIgnoringCase('order by', (string) $inner);
        $this->assertSame(['1', '2'], $this->db->fetchCol($this->from('oc_order', 'id')->where('id IN (?)', $inner)));
    }

    public function testGroupsAreSortedByAnExpressionWithTheNameOfItsColumn(): void
    {
        $day = $this->db->getDateFormatSql('created_at', '%Y-%m-%d');
        $select = $this->from(self::TABLE, ['created_at' => $day, 'number' => new \Zend_Db_Expr('COUNT(*)')])->group($day);
        $this->assertNotEmpty($this->db->fetchAll($select));

        $other = $this->from(self::TABLE, ['created_at' => $day])->group($day)
            ->group($this->db->getDateFormatSql('created_at', '%Y'));
        $this->assertNotEmpty($this->db->fetchAll($other));
    }

    public function testGroupsAreSortedByAColumnThatIsSelectedTwice(): void
    {
        $select = $this->from(self::TABLE, ['store_id', 'name'])
            ->columns(['store_id', 'n' => new \Zend_Db_Expr('COUNT(*)')], 'p')
            ->group('p.store_id');
        $stores = array_map('intval', array_column($this->db->fetchAll($select), 'store_id'));
        $sorted = $stores;
        sort($sorted);
        $this->assertNotEmpty($stores);
        $this->assertSame($sorted, $stores);

        $this->db->delete(self::PRICE);
        foreach ([3, 1, 2, 1] as $i => $group) {
            $this->db->insert(self::PRICE, ['product_id' => $i + 1, 'group_id' => $group, 'value' => 1]);
        }
        $select = $this->db->select()->from(['r' => self::PRICE])
            ->columns(['group_id', 'n' => new \Zend_Db_Expr('COUNT(*)')], 'r')->group('r.group_id');
        $this->assertSame(['1', '2', '3'], array_column($this->db->fetchAll($select), 'group_id'));
    }

    public function testAParameterHasTheNameOfALongText(): void
    {
        $this->db->update(self::TABLE, ['body' => 'Red'], ['id = ?' => 1]);
        $select = $this->from(self::TABLE, 'id')->where('p.body = :body')->where('p.id = :id');
        $this->assertSame('1', $this->db->fetchOne($select, ['body' => 'red', 'id' => 1]));
    }

    public function testAColumnIsReadTwice(): void
    {
        $select = $this->from(self::TABLE, ['id', 'id'])->where('p.id < 3');
        $this->assertSame(['1' => '1', '2' => '2'], array_map('strval', $this->db->fetchPairs($select)));
        $select->order('id DESC');
        $this->assertSame(['2', '1'], array_values($this->db->fetchPairs($select)));
        $select->reset('order')->order('p.id desc')->limit(1);
        $this->assertSame(['2'], array_values($this->db->fetchPairs($select)));
    }

    public function testLimitInsideOfAnotherQuery(): void
    {
        $this->db->query(
            'UPDATE `oc_product` SET `name` = "found" WHERE `id` = (SELECT `s`.`id` FROM oc_product s WHERE `s`.`id` > 1 ORDER BY id LIMIT 1)'
        );
        $this->assertSame(['2'], $this->db->fetchCol($this->from(self::TABLE, 'id')->where('name = ?', 'found')));
        $this->assertSame(['3', '4'], $this->db->fetchCol('SELECT id FROM (SELECT `id` FROM `oc_product` ORDER BY `id` LIMIT 2, 2) `t`'));
        $this->assertSame(['2'], $this->db->fetchCol('SELECT `id` FROM `oc_product` ORDER BY `id` LIMIT 1 OFFSET 1'));
        $count = 'SELECT COUNT(*) FROM (' . $this->from(self::TABLE, 'id')->where("p.sku <> ')'")->limit(2) . ') AS c';
        $this->assertSame('2', $this->db->fetchOne($count));
    }

    public function testLongLists(): void
    {
        $ids = range(3, 9000);
        foreach ([$ids, array_map('strval', $ids)] as $list) {
            $where = $this->db->quoteInto('p.id IN (?)', $list);
            $this->assertStringContainsString('json_table', $where);
            $this->assertSame(['3', '4', '5', '6'], $this->db->fetchCol($this->from(self::TABLE, 'id')->where($where)->order('id')));
            $select = $this->from(self::TABLE, 'id')->where('(p.id NOT IN (?))', $list)->order('id');
            $this->assertSame(['1', '2'], $this->db->fetchCol($select));
        }
        $this->db->update(self::TABLE, ['name' => '007'], ['id = ?' => 1]);
        $this->assertSame([], $this->db->fetchCol($this->from(self::TABLE, 'id')->where('p.name IN (?)', array_map('strval', $ids))));
        $this->assertSame(4, $this->db->delete(self::TABLE, ['id IN (?)' => $ids]));
    }

    public function testReadsAfterTheLastRow(): void
    {
        $statement = $this->db->query($this->from(self::TABLE, 'id')->where('p.id = 1')->order('id'));
        $this->assertSame(['id' => '1'], $statement->fetch());
        $this->assertSame([false, false, false], [$statement->fetch(), $statement->fetch(), $statement->fetchColumn()]);
        $this->assertSame([], $statement->fetchAll());
    }

    public function testQueriesThatDifferOnlyInTheirValues(): void
    {
        $mark = 'M' . random_int(100000, 999999);
        foreach ([1, 2, 3] as $id) {
            $select = $this->from(self::TABLE, ['part' => new \Zend_Db_Expr("SUBSTR(p.sku, 1, 4)"), $mark => new \Zend_Db_Expr('COUNT(*)')])
                ->where('p.id <= ?', $id)->group(new \Zend_Db_Expr("SUBSTR(p.sku, 1, 4)"));
            $this->assertSame(['part' => 'SKU-', $mark => (string) $id], $this->db->fetchRow($select));
        }
    }

    /**
     * Texts up to 8,000 letters come together with the other values, longer ones as CLOB. The result is the same.
     */
    /**
     * The list of products in the admin can be sorted by the description
     */
    public function testSortedByTheNameOfALongText(): void
    {
        $this->db->delete(self::TABLE);
        foreach (['b', null, 'A', str_repeat('c', 9000), 'a'] as $i => $text) {
            $this->db->insert(self::TABLE, ['id' => $i + 1, 'sku' => "t$i", 'body' => $text]);
        }
        $ids = fn ($column, string $way) => array_column($this->db->fetchAll(
            $this->from(self::TABLE, ['id', 'text' => $column])->order("text $way")
        ), 'id');
        $value = new \Zend_Db_Expr("CASE WHEN p.id > 0 THEN p.body ELSE p.body END");
        foreach (['body', $value] as $column) {
            $this->assertSame(['2', '3', '5', '1', '4'], $ids($column, 'ASC'));
            $this->assertSame(['4', '1', '3', '5', '2'], $ids($column, 'DESC'));
        }
        // A number that is made of a long text stays a number
        $length = $this->from(self::TABLE, ['id', 'text' => 'body', 'size' => new \Zend_Db_Expr('LENGTH(p.body)')]);
        $this->assertSame('4', array_column($this->db->fetchAll($length->order(['size DESC', 'text ASC'])), 'id')[0]);
    }

    public function testTextsOfAnyLengthAreReadWhole(): void
    {
        $texts = [
            'short', '', null, str_repeat('ї', 8000), str_repeat('ї', 8001), str_repeat('😀', 8000), str_repeat("a'b\n", 30000), '0',
        ];
        $this->db->delete(self::TABLE);
        foreach ($texts as $i => $text) {
            $this->db->insert(self::TABLE, ['id' => $i + 1, 'sku' => "t$i", 'body' => $text]);
        }
        $select = $this->from(self::TABLE, ['id', 'Body' => 'body', 'sku'])->order('p.id DESC');
        $expected = [];
        foreach (array_reverse($texts, true) as $i => $text) {
            $expected[] = ['id' => (string) ($i + 1), 'Body' => $text, 'sku' => "t$i"];
        }
        $this->assertSame($expected, $this->db->fetchAll($select));
        $this->assertSame(array_map('array_values', $expected), $this->db->fetchAll($select, [], \PDO::FETCH_NUM));
        $this->assertSame($expected, iterator_to_array($this->db->query($select), false));
        $this->assertSame(array_reverse($texts), $this->db->fetchCol($this->from(self::TABLE, 'body')->order('p.id DESC')));
        $this->assertSame($texts[6], $this->db->fetchOne($this->from(self::TABLE, 'body')->where('p.id = ?', 7)));
        $this->assertSame(
            ['id' => '4', 'body' => $texts[3]],
            $this->db->fetchRow('SELECT id, body FROM oc_product WHERE id = :id', ['id' => 4])
        );
        $this->db->beginTransaction();
        $this->assertSame(
            ['id' => '5', 'body' => $texts[4]],
            $this->db->fetchRow($this->from(self::TABLE, ['id', 'body'])->where('p.id = 5')->forUpdate(true))
        );
        $this->db->rollBack();
        // Two columns with one name cannot be read from a subquery
        $two = 'SELECT a.body, b.body, a.id FROM oc_product a JOIN oc_product b ON b.id = a.id WHERE a.id = 1';
        $this->assertSame(['body' => 'short', 'id' => '1'], $this->db->fetchRow($two));
    }

    /**
     * The key once in ORDER BY: twice, and Oracle would read and sort the whole table to give the first rows
     */
    public function testTheKeyIsSortedByOnce(): void
    {
        $byId = [
            $this->from(self::TABLE)->order('p.id DESC'),
            $this->from(self::TABLE)->order(new \Zend_Db_Expr('p.id DESC')),
            $this->from(self::TABLE)->order(['p.id DESC', 'p.name']),
            $this->from(self::TABLE, ['sku'])->order('id DESC'),
        ];
        foreach ($byId as $select) {
            $sql = $select->limit(2)->assembleForResult();
            $this->assertSame(1, preg_match_all('/\bid\b/i', substr($sql, (int) strpos($sql, 'ORDER BY'))), $sql);
            $this->assertSame(['SKU-6', 'SKU-5'], array_column($this->db->fetchAll($select), 'sku'));
        }
        // Another column has the name of the key here, so the key itself is still needed
        $select = $this->from(self::TABLE, ['id' => 'store_id', 'sku'])->order('id DESC');
        $this->assertStringContainsString('"p"."id" ASC', $select->assembleForResult());
    }

    /**
     * MySQL puts empty values first, and last with DESC. Oracle does it the other way round.
     */
    public function testEmptyValuesAreSortedAsInMysql(): void
    {
        $this->db->update(self::TABLE, ['store_id' => 0]);
        $this->db->update(self::TABLE, ['name' => null], 'id IN (2, 5)');
        $this->db->update(self::TABLE, ['name' => 'a'], 'id IN (1, 3, 4, 6)');
        $this->db->update(self::TABLE, ['name' => 'b'], 'id = 6');
        $orders = [
            [['p.name', 'p.id'], ['2', '5', '1', '3', '4', '6']],
            [['name DESC', 'id'], ['6', '1', '3', '4', '2', '5']],
            [[new \Zend_Db_Expr('p.name DESC'), 'id DESC'], ['6', '4', '3', '1', '5', '2']],
            [[new \Zend_Db_Expr('UPPER(p.name)'), 'id'], ['2', '5', '1', '3', '4', '6']],
            [[new \Zend_Db_Expr("CONCAT(p.name, ',') desc"), 'id'], ['6', '1', '3', '4', '2', '5']],
            [[new \Zend_Db_Expr('p.store_id, p.id DESC')], ['6', '5', '4', '3', '2', '1']],
        ];
        foreach ($orders as [$order, $expected]) {
            $this->assertSame($expected, $this->db->fetchCol($this->from(self::TABLE, ['id', 'name'])->order($order)));
            $this->assertSame(
                array_slice($expected, 1, 3),
                $this->db->fetchCol($this->from(self::TABLE, ['id', 'name'])->order($order)->limit(3, 1))
            );
        }
        $this->assertSame([null, 'a', 'b'], $this->db->fetchCol($this->from(self::TABLE, 'name')->distinct()->order('name')));
        $byGroup = $this->from(self::TABLE, ['name', 'c' => 'COUNT(*)'])->group('name');
        $this->assertSame([null, 'a', 'b'], $this->db->fetchCol($byGroup->order('name')));

        // A row that a join does not find has no values, also in a column that is never empty
        $this->db->insert(self::PRICE, ['product_id' => 3, 'group_id' => 1, 'value' => 5, 'note' => 'n']);
        $joined = $this->from(self::TABLE, 'id')->joinLeft(['x' => self::PRICE], 'x.product_id = p.id', [])
            ->order(['x.note DESC', 'p.id']);
        $this->assertSame(['3', '1', '2', '4', '5', '6'], $this->db->fetchCol($joined));

        // The key and other columns that are never empty can be read from an index in their order
        $this->assertStringNotContainsString('NULLS', $this->from(self::TABLE)->order(['p.sku', 'p.id'])->assembleForResult());
    }
}

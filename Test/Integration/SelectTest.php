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
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Dialect\OrderSearch;
use Magento\Framework\DB\Ddl\Table;

class OrderSearchTest extends OracleTestCase
{
    private const GRID = 'oc_sales_order_grid';
    private const COLUMNS = ['increment_id', 'billing_name', 'shipping_name', 'customer_email'];

    protected function setUp(): void
    {
        parent::setUp();
        $table = $this->db->newTable(self::GRID)
            ->addColumn('entity_id', Table::TYPE_INTEGER, null, ['identity' => true, 'primary' => true, 'nullable' => false]);
        foreach (self::COLUMNS as $column) {
            $table->addColumn($column, Table::TYPE_TEXT, 255, []);
        }
        $this->db->createTable($table);
        $this->db->insertMultiple(self::GRID, array_map(static fn (array $row) => array_combine(self::COLUMNS, $row), [
            ['100', 'John Smith', 'Anna Lee', 'john@example.com'],
            ['101', 'Anna SMITHSON', null, ''],
            ['102', 'Per 100% O\'Neil', 'a_b', 'x\\y@example.com'],
            ['103', 'ab', 'cd', null],
        ]));
    }

    /**
     * @dataProvider words
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('words')]
    public function testTheSameOrdersAreFoundWithTheIndex(string $word, array $ids): void
    {
        $search = new OrderSearch();
        $select = $this->select('%' . $word . '%');
        $this->assertSame($ids, $this->db->fetchCol($select));
        $search->createIndex($this->db, self::GRID);
        $search->createIndex($this->db, self::GRID);
        $this->assertSame($ids, $this->db->fetchCol($select));
    }

    public static function words(): array
    {
        return [
            'any letter case' => ['smith', ['1', '2']],
            'capital letters' => ['ANNA', ['1', '2']],
            'part of the number' => ['10', ['1', '2', '3', '4']],
            'e-mail' => ['n@exam', ['1']],
            'escaped percent' => ['0\\%', ['3']],
            'escaped underscore' => ['a\\_b', ['3']],
            'quote' => ["o'n", ['3']],
            'end of one text and start of the next' => ['abcd', []],
            'percent inside belongs to one text' => ['john%lee', []],
            'any letter inside belongs to one text' => ['b_c', []],
        ];
    }

    public function testTheOrdersHaveTheNamesOfTheirFields(): void
    {
        $rows = $this->db->fetchAll($this->select('%smith%')->reset('columns')->columns('*'));
        $this->assertSame(['entity_id', ...self::COLUMNS], array_keys($rows[0]));
        $this->assertSame('John Smith', $rows[0]['billing_name']);
    }

    public function testTheIndexAnswersTheSearch(): void
    {
        (new OrderSearch())->createIndex($this->db, self::GRID);
        $this->db->getConnection()->exec(
            'insert into oc_sales_order_grid (increment_id, billing_name, shipping_name, customer_email)'
            . " select 'n' || level, 'Name ' || level, rpad('x', 200, 'y'), 'a' || level from dual connect by level <= 5000"
        );
        $this->db->getConnection()->exec("begin dbms_stats.gather_table_stats(user, 'OC_SALES_ORDER_GRID'); end;");
        $select = $this->select('%zebra%')->reset('order')->reset('columns')->columns('COUNT(*)');

        $this->assertSame('0', $this->db->fetchOne($select));
        $this->db->query('explain plan for ' . $select->assemble());
        $this->assertContains('OC_SALES_ORDER_GRID_SEARCH', $this->db->fetchCol('select object_name from plan_table'));
    }

    public function testOtherConditionsStay(): void
    {
        $search = new OrderSearch();
        $one = static fn (string $column, string $word = 'a') => "(\"$column\" LIKE '%$word%')";
        $all = implode(' OR ', array_map($one, self::COLUMNS));
        $start = 'SELECT * FROM "sales_order_grid" WHERE ';
        $this->assertStringContainsString('lower(', $search->together("$start($all)"));
        foreach ([
            "$start($all OR (status = 1))",
            "{$start}status = 1 AND $all",
            str_replace('billing_name', 'billing_address', "$start($all)"),
            str_replace($one('billing_name'), $one('billing_name', 'b'), "$start($all)"),
            str_replace('sales_order_grid', 'sales_invoice_grid', "$start($all)"),
        ] as $sql) {
            $this->assertSame($sql, $search->together($sql));
        }
    }

    private function select(string $pattern): \Magento\Framework\DB\Select
    {
        $conditions = array_map(
            fn (string $column) => '(' . $this->db->prepareSqlCondition("main_table.$column", ['like' => $pattern]) . ')',
            self::COLUMNS
        );
        return $this->db->select()->from(['main_table' => self::GRID], 'entity_id')
            ->where(implode(' OR ', $conditions))->order('entity_id');
    }
}

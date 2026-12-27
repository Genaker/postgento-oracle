<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Setup\IndexTables;
use Magento\Framework\DB\Ddl\Table;

class IndexTablesTest extends OracleTestCase
{
    /**
     * With the number of an empty table Oracle chose plans that never ended when the table was full
     */
    public function testOracleDoesNotKeepTheNumberOfRowsOfAnIndexTable(): void
    {
        foreach (['oc_catalog_product_index_price_replica', 'oc_customer'] as $name) {
            $this->db->createTable($this->db->newTable($name)->addColumn('id', Table::TYPE_INTEGER, null, []));
        }
        $this->gather();
        (new IndexTables())->forgetStatistics($this->db);
        (new IndexTables())->forgetStatistics($this->db);
        $this->db->insertMultiple('oc_customer', [['id' => 1], ['id' => 2]]);
        $this->gather();

        self::assertEquals(
            ['oc_catalog_product_index_price_replica' => null, 'oc_customer' => 2],
            $this->db->fetchPairs(
                "select lower(table_name), num_rows from user_tables where table_name like 'OC%' order by table_name"
            )
        );
    }

    /**
     * Oracle counts all tables of the user, as it does at night
     */
    private function gather(): void
    {
        $this->db->getConnection()->exec('begin dbms_stats.gather_schema_stats(user); end;');
    }
}

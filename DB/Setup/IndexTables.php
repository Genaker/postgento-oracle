<?php

declare(strict_types=1);

// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\DB\Setup;

use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Tables that the indexers empty and fill again.
 *
 * Oracle counts the rows of all tables at night or when it is asked to. If such a table is empty at that moment, Oracle
 * plans later queries for an empty table, though it has a million rows: the price index of 125,000 products then takes
 * many minutes. Without the saved numbers Oracle looks into the table when it makes a plan.
 */
class IndexTables
{
    private const NAMES = '(^|_)(catalog_category_product_index.*|catalog_product_index_.*|cataloginventory_stock_status.*'
        . '|catalog_product_bundle_(price|stock)_index|catalogrule_(product|product_price|group_website)(_replica)?'
        . '|catalog_(product|category)_flat_.*|catalogsearch_fulltext_.*|inventory_stock_[0-9]+.*|.*_(replica|tmp|idx|cl))$';

    /**
     * Remove the saved numbers of rows of these tables, and do not let Oracle save them again
     */
    public function forgetStatistics(AdapterInterface $adapter): void
    {
        $adapter->getConnection()->exec(sprintf(
            "begin for t in (select table_name from user_tab_statistics where object_type = 'TABLE' and stattype_locked is null"
            . " and regexp_like(lower(table_name), '%s')) loop"
            . ' dbms_stats.delete_table_stats(user, t.table_name, no_invalidate => false);'
            . ' dbms_stats.lock_table_stats(user, t.table_name); end loop; end;',
            self::NAMES
        ));
    }
}

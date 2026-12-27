<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Unit;

use Genaker\OracleCompat\DB\Dialect\LongLists;
use PHPUnit\Framework\TestCase;

class LongListsTest extends TestCase
{
    public function testOnlyLongListsOfIdsAreChanged(): void
    {
        $lists = new LongLists();
        $ids = range(1, 60);
        $this->assertStringStartsWith("select of_list from json_table('[1,2,", $lists->select('id IN (?)', $ids));
        $this->assertStringContainsString('varchar2', $lists->select('(id in( ? ))', array_map('strval', $ids)));
        $this->assertNull($lists->select('id IN (?)', [1, 2]));
        $this->assertNull($lists->select('FIELD(id, ?)', $ids));
        $this->assertNull($lists->select('id IN (?) OR parent IN (?)', $ids));
        $this->assertNull($lists->select('sku IN (?)', array_map(static fn (int $id) => 'sku-' . $id, $ids)));
        $this->assertNull($lists->select('id IN (?)', 5));
    }

    public function testAListThatIsWrittenIntoTheQueryIsChangedToo(): void
    {
        $lists = new LongLists();
        $ids = implode(', ', range(1, 3000));
        $sql = "select 'it''s IN ($ids)' from a where id IN($ids) and b NOT IN (1,2) and c in ( $ids )";
        $list = "(select of_list from json_table('[" . implode(',', range(1, 3000))
            . "]', '$[*]' columns (of_list number(20) path '$')))";

        $this->assertSame(
            "select 'it''s IN ($ids)' from a where id IN $list and b NOT IN (1,2) and c IN $list",
            $lists->inQuery($sql)
        );
        $short = 'select 1 from a where id in (' . implode(',', range(1, 50)) . ')';
        $this->assertSame($short, $lists->inQuery($short));
    }
}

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
}

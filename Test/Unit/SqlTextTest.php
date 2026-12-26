<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Unit;

use Genaker\OracleCompat\DB\Dialect\SqlText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlTextTest extends TestCase
{
    #[DataProvider('queries')]
    public function testPrepare(string $sql, string $expected, array $bind = [], array $values = [], array $names = []): void
    {
        $this->assertSame([$expected, $values, $names], (new SqlText())->prepare($sql, $bind));
    }

    public static function queries(): array
    {
        return [
            'names' => ['select "sku" from "t" where store_id > 0', 'select "SKU" from "T" where store_id > 0'],
            'empty text' => ["a = '' or a = 'it''s' or a = ''''", "a = chr(0) or a = 'it''s' or a = ''''"],
            'mixed letters come back' => [
                'select a as minPrice, "b" as "userName", COUNT(*)',
                'select a as minPrice, "B" as "USERNAME", COUNT(*)',
                [], [], ['MINPRICE' => 'minPrice', 'USERNAME' => 'userName'],
            ],
            'parameters' => [
                "a = :date and b = ':date' and c = :other",
                "a = :p_date and b = ':date' and c = :other",
                ['date' => 1, ':unused' => 2], [':p_date' => 1],
            ],
            'positions stay' => ['a = ? and "b" = ?', 'a = ? and "B" = ?', [1, ''], [1, '']],
            'reserved column' => ['e.level > 1 and size(x) > date', '"E"."LEVEL" > 1 and size(x) > "DATE"'],
            'text is not touched' => ["'\"a\" level :x'", "'\"a\" level :x'", ['x' => 1], []],
        ];
    }
}

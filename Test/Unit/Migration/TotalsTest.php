<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Unit\Migration;

use Genaker\OracleCompat\Migration\Totals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TotalsTest extends TestCase
{
    #[DataProvider('types')]
    public function testWhatIsComparedDependsOnTheType(string $type, string $expected): void
    {
        self::assertSame($expected, Totals::kind($type));
    }

    public static function types(): array
    {
        return [
            ['int', Totals::SUM],
            ['decimal', Totals::SUM],
            ['varchar', Totals::TEXT],
            ['text', Totals::TEXT],
            ['mediumtext', Totals::LONG_TEXT],
            ['json', Totals::LONG_TEXT],
            ['varbinary', Totals::BYTES],
            ['mediumblob', Totals::BYTES],
            ['timestamp', Totals::DATE],
            ['float', Totals::COUNT],
        ];
    }

    public function testZerosAfterThePointAreNotADifference(): void
    {
        self::assertSame([], Totals::differences(['2', '10.5000', null], ['2', '10.5', null], ['price', 'cost']));
        self::assertSame([], Totals::differences(['2', '10.0000'], ['2', '10'], ['price']));
        self::assertSame([], Totals::differences(['2', '-0.5000'], ['2', '-.5'], ['price']));
    }

    public function testDifferencesAreNamed(): void
    {
        self::assertSame(
            ['number of rows: 100 in MySQL, 10 in Oracle', 'price: NULL in MySQL, 0 in Oracle'],
            Totals::differences(['100', null], ['10', '0'], ['price'])
        );
    }
}

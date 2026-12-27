<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Unit\Migration;

use Genaker\OracleCompat\DB\Dialect\RowsSql;
use Genaker\OracleCompat\Migration\RowEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RowEncoderTest extends TestCase
{
    #[DataProvider('values')]
    public function testValueIsWrittenAsOracleTakesIt(?string $value, string $type, bool $nullable, ?string $expected): void
    {
        $encoder = new RowEncoder(new RowsSql(), ['column' => ['DATA_TYPE' => $type, 'NULLABLE' => $nullable]]);

        self::assertSame([$expected], $encoder->encode([$value]));
    }

    public static function values(): array
    {
        return [
            'null' => [null, 'varchar', true, null],
            'empty text is not null' => ['', 'varchar', true, "\0"],
            'zero byte in a text' => ["a\0b", 'longtext', true, 'ab'],
            'text of one zero byte' => ["\0", 'text', true, "\0"],
            'binary' => ["\0\xff", 'mediumblob', true, '00ff'],
            'number' => ['10.5000', 'decimal', true, '10.5000'],
            'time' => ['2026-12-23 10:00:00.123456', 'datetime', true, '2026-12-23 10:00:00'],
            'zero date' => ['0000-00-00 00:00:00', 'timestamp', true, null],
            'required zero date' => ['0000-00-00', 'date', false, '1970-01-01 00:00:00'],
            'date without a day' => ['2026-12-00', 'date', true, null],
            'text that looks like a zero date' => ['0000-00-00', 'varchar', true, '0000-00-00'],
        ];
    }
}

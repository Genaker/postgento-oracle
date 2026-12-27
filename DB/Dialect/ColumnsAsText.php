<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Decimal numbers and dates that are read as text.
 *
 * MySQL gives all digits after the point of the column, 10.000000, and TO_CHAR of Oracle gives 10. A date has no time.
 */
class ColumnsAsText
{
    /** The question about the columns is a query too */
    private bool $isReading = false;

    /**
     * Add the pattern of the column to TO_CHAR
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function asInMysql(string $sql, callable $describe): string
    {
        if ($this->isReading || !str_contains($sql, 'TO_CHAR(')) {
            return $sql;
        }
        $this->isReading = true;
        try {
            return (string) preg_replace_callback(
                '/\bTO_CHAR\(((?:["`]?(\w+)["`]?\.)?["`]?(\w+)["`]?)\)/',
                function (array $match) use ($sql, $describe): string {
                    [$name, $offset] = $match[1];
                    $column = $this->column($sql, $offset, (string) $match[2][0], $match[3][0], $describe);
                    if (($column['DATA_TYPE'] ?? null) === 'date') {
                        return "TO_CHAR($name, 'YYYY-MM-DD')";
                    }
                    if (($column['DATA_TYPE'] ?? null) !== 'decimal' || (int) $column['SCALE'] <= 0) {
                        return $match[0][0];
                    }
                    $whole = str_repeat('9', max(0, (int) $column['PRECISION'] - (int) $column['SCALE'] - 1)) . '0';
                    return sprintf("TO_CHAR(%s, 'FM%s.%s')", $name, $whole, str_repeat('0', (int) $column['SCALE']));
                },
                $sql,
                flags: PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL
            );
        } finally {
            $this->isReading = false;
        }
    }

    /**
     * Find the column. The parts of a UNION have the same alias for different tables, so the next FROM counts.
     */
    private function column(string $sql, int $offset, string $alias, string $name, callable $describe): ?array
    {
        $alias = $alias === '' ? '' : '(?:' . $alias . '["`]?(?!\w)|\w+["`]?\s+(?:AS\s+)?["`]?' . $alias . '["`]?(?!\w))';
        if (!preg_match('/\b(?:FROM|JOIN)\s+["`]?(?=' . $alias . ')(\w+)/i', $sql, $match, 0, $offset)) {
            return null;
        }
        return array_change_key_case($describe(strtolower($match[1])))[strtolower($name)] ?? null;
    }
}

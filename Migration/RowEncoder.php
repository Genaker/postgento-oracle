<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Migration;

use Genaker\OracleCompat\DB\Dialect\RowsSql;

/**
 * Turns a row of MySQL into the values that Oracle takes
 */
class RowEncoder
{
    private const ZERO_DATE = '/^(?:0000-|\d{4}-00|\d{4}-\d\d-00)/';
    /** Whole seconds, as the columns of Oracle have them */
    private const TIME_LENGTH = 19;

    /** @var array[] */
    private array $columns;

    /**
     * @param RowsSql $rowsSql
     * @param array[] $columns As describeTable() gives them, in the order of the values
     */
    public function __construct(private readonly RowsSql $rowsSql, array $columns)
    {
        $this->columns = array_values($columns);
    }

    /**
     * Encode the values of one row
     *
     * @param array<int, ?string> $row
     * @return array<int, ?string>
     */
    public function encode(array $row): array
    {
        $values = [];
        foreach (array_values($row) as $i => $value) {
            $values[] = $this->rowsSql->toText($this->columns[$i], $this->value($value, $this->columns[$i]));
        }
        return $values;
    }

    /**
     * Change what Oracle does not have
     */
    private function value(?string $value, array $column): ?string
    {
        if ($value === null) {
            return null;
        }
        return match (Totals::kind($column['DATA_TYPE'])) {
            Totals::DATE => match (true) {
                !preg_match(self::ZERO_DATE, $value) => substr($value, 0, self::TIME_LENGTH),
                (bool) $column['NULLABLE'] => null,
                default => '1970-01-01 00:00:00',
            },
            // This character marks an empty text in the database
            Totals::TEXT, Totals::LONG_TEXT => str_replace("\0", '', $value),
            default => $value,
        };
    }
}

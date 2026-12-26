<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Connection;

use Magento\Framework\DB\Statement\Parameter;

/**
 * Turns the values of a row into what the columns accept, as MySQL does without its strict mode
 */
class BindCoercer
{
    private const INTEGERS = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    private const NUMBERS = [...self::INTEGERS, 'decimal', 'float', 'double', 'real'];
    private const TIMES = ['timestamp', 'datetime'];

    /**
     * Prepare one row
     */
    public function coerce(array $describe, array $row): array
    {
        foreach ($row as $name => $value) {
            if ($value instanceof \Zend_Db_Expr) {
                continue;
            }
            if ($value instanceof Parameter) {
                $value = $value->getValue();
            }
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }
            if (is_bool($value)) {
                $value = (int) $value;
            }
            $row[$name] = isset($describe[$name]) ? $this->value($describe[$name], $value) : $value;
        }
        return $row;
    }

    /**
     * Prepare one value
     */
    private function value(array $column, mixed $value): mixed
    {
        $type = $column['DATA_TYPE'];
        if ($column['IDENTITY'] && ($value === null || $value === '')) {
            return null;
        }
        if (in_array($type, self::TIMES, true) || $type === 'date') {
            if ($value === null || $value === '' || str_starts_with((string) $value, '0000')) {
                return $column['NULLABLE'] ? null : gmdate('Y-m-d H:i:s');
            }
            return $type === 'date' ? substr((string) $value, 0, 10) : substr((string) $value, 0, 19);
        }
        if ($value === null) {
            return null;
        }
        if (in_array($type, self::NUMBERS, true)) {
            if (!is_numeric($value)) {
                $value = preg_match('/^\s*[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?/i', (string) $value, $match) ? trim($match[0]) : 0;
            }
            return in_array($type, self::INTEGERS, true) && preg_match('/[.e]/i', (string) $value)
                ? (int) round((float) $value)
                : $value;
        }
        return $type === 'varchar' && $column['LENGTH']
            ? mb_substr((string) $value, 0, $column['LENGTH'])
            : $value;
    }
}

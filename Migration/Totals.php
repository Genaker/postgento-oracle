<?php

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength -- patterns and SQL are easier to read in one line
// phpcs:disable Magento2.Functions.StaticFunction -- functions without state

namespace Genaker\OracleCompat\Migration;

/**
 * What is compared in both databases after the copy: a sum of numbers, a length of texts or a count of values.
 */
class Totals
{
    public const SUM = 'sum';
    public const TEXT = 'text';
    public const LONG_TEXT = 'long text';
    public const BYTES = 'bytes';
    public const DATE = 'date';
    public const COUNT = 'count';

    /**
     * Get how a column type is compared
     *
     * @param string $type
     * @return string
     */
    public static function kind(string $type): string
    {
        return match (true) {
            in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal'], true) => self::SUM,
            in_array($type, ['varchar', 'char', 'text'], true) => self::TEXT,
            in_array($type, ['mediumtext', 'longtext', 'json'], true) => self::LONG_TEXT,
            str_contains($type, 'blob'), str_contains($type, 'binary') => self::BYTES,
            in_array($type, ['date', 'datetime', 'timestamp'], true) => self::DATE,
            default => self::COUNT,
        };
    }

    /**
     * Get the columns whose totals differ
     *
     * @param array $source Totals of the old store
     * @param array $target Totals of the new store
     * @param string[] $columns
     * @return string[] Descriptions of the differences
     */
    public static function differences(array $source, array $target, array $columns): array
    {
        $differences = [];
        foreach (['number of rows', ...$columns] as $i => $name) {
            if (self::normalize($source[$i]) !== self::normalize($target[$i])) {
                $differences[] = sprintf('%s: %s in MySQL, %s in Oracle', $name, $source[$i] ?? 'NULL', $target[$i] ?? 'NULL');
            }
        }
        return $differences;
    }

    /**
     * Remove the zeros at the end of a decimal number
     *
     * @param string|null $number
     * @return string|null
     */
    private static function normalize(?string $number): ?string
    {
        if ($number === null) {
            return null;
        }
        // Oracle writes .5 instead of 0.5
        $number = (string) preg_replace('/^(-?)\./', '${1}0.', $number);
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Keeps an empty text apart from NULL.
 *
 * Oracle stores '' as NULL. Magento needs both: a column can be NOT NULL and empty, and "= ''" must find such rows.
 * So an empty text is stored as one character with the code 0, and taken out again when it is read.
 */
class EmptyText
{
    public const STORED = "\0";
    public const SQL = 'chr(0)';

    /**
     * Turn a value of PHP into the stored one
     */
    public static function toDatabase(mixed $value): mixed
    {
        return $value === '' ? self::STORED : $value;
    }

    /**
     * Turn a stored value into the one of PHP. The character can also be inside, after texts were joined in SQL.
     */
    public static function fromDatabase(mixed $value): mixed
    {
        return is_string($value) && str_contains($value, self::STORED)
            ? str_replace(self::STORED, '', $value)
            : $value;
    }
}

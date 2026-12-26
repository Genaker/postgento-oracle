<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Names of indexes, constraints and sequences.
 *
 * In Oracle they are unique in the whole schema, in Magento only in their table, and a table can be renamed with them.
 * So each of them gets a random ending after "#", which is left out when Magento asks for the name.
 */
class Name
{
    private const MAX_LENGTH = 128;

    /**
     * Quote a name. All names are in capital letters, see SqlText.
     */
    public static function quote(string $name): string
    {
        return '"' . strtoupper(str_replace('"', '', $name)) . '"';
    }

    /**
     * Make a name that no other table has
     */
    public static function unique(string $name): string
    {
        return strtoupper(substr($name, 0, self::MAX_LENGTH - 9) . '#' . bin2hex(random_bytes(4)));
    }

    /**
     * Get the name that Magento gave
     */
    public static function original(string $name): string
    {
        return (string) preg_replace('/#[0-9A-F]{8}$/', '', $name);
    }
}

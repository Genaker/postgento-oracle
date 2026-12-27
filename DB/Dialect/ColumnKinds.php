<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Says what the columns of a query have: numbers, texts, long texts (CLOB) or binary values (RAW, BLOB)
 */
class ColumnKinds
{
    public const NUMBER = 'number';
    public const TEXT = 'text';
    public const LONG_TEXT = 'long text';
    public const BINARY = 'binary';
    public const LONG_BINARY = 'long binary';

    private const KINDS = [
        self::NUMBER => [
            'boolean', 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'float', 'double',
            'real',
        ],
        self::TEXT => ['varchar', 'char', 'text'],
        self::LONG_TEXT => ['mediumtext', 'longtext', 'json'],
        self::BINARY => ['varbinary', 'binary'],
        self::LONG_BINARY => ['blob', 'mediumblob', 'longblob', 'tinyblob'],
    ];

    private const TABLES = '/\b(?:FROM|JOIN|INTO|UPDATE)\s+["`]?(\w+)["`]?(?:\s+(?:AS\s+)?["`]?(\w+)["`]?)?/i';

    /**
     * Get the kinds of all columns of the tables in the query, by the alias and by an empty text for all
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function read(string $sql, callable $describe): array
    {
        $result = ['' => []];
        preg_match_all(self::TABLES, $sql, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as [, $table, $alias]) {
            $kinds = [];
            foreach ($describe(strtolower($table)) as $name => $column) {
                foreach (self::KINDS as $kind => $types) {
                    if (in_array($column['DATA_TYPE'], $types, true)) {
                        $kinds[strtolower($name)] = $kind;
                    }
                }
            }
            $result[strtolower($table)] ??= $kinds;
            if ($alias !== null) {
                $result[strtolower($alias)] = $kinds;
            }
            $result[''] += $kinds;
        }
        return $result;
    }

    /**
     * Get the kind of a column by its name in the query, null if it is not known
     */
    public function of(string $name, array $kinds): ?string
    {
        $parts = array_map(static fn (string $part) => strtolower(trim($part, " \"`\n")), explode('.', $name));
        $column = array_pop($parts);
        return $kinds[$parts ? $parts[0] : ''][$column] ?? null;
    }
}

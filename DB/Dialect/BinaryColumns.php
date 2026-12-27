<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Comparisons of binary columns (RAW) with texts.
 *
 * Oracle gives no error there: it turns the binary value into hexadecimal numbers, so nothing is ever found.
 */
class BinaryColumns
{
    private const VALUE = '\'(?:[^\']|\'\')*\'|\?|:\w+|chr\(0\)';

    private const COMPARISON = '/\'(?:[^\']|\'\')*\'(*SKIP)(*F)'
        . '|(?<![\w."`])((?:["`]?\w+["`]?\s*\.\s*)?["`]?[a-z_]\w*["`]?)(\s*(?:=|<>|!=|<=|>=|<|>)\s*|\s+(?:not\s+)?in\s*\(\s*)'
        . '((?:' . self::VALUE . ')(?:\s*,\s*(?:' . self::VALUE . '))*)/i';

    /** The question about the columns is a query with comparisons too */
    private bool $isReading = false;

    public function __construct(private readonly ColumnKinds $columnKinds)
    {
    }

    /**
     * Turn the texts that a written INSERT puts into binary columns into binary values
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function insert(string $sql, callable $describe): string
    {
        $value = '(?:' . self::VALUE . '|null|-?\d+(?:\.\d+)?)';
        if ($this->isReading || !preg_match(
            '/^\s*insert\s+into\s+["`]?(?<table>\w+)["`]?\s*\((?<names>[^()]*)\)\s*values\s*(?<rows>.*)$/is',
            $sql,
            $match,
            PREG_OFFSET_CAPTURE
        )) {
            return $sql;
        }
        $this->isReading = true;
        try {
            $kinds = $this->columnKinds->read('INTO ' . $match['table'][0], $describe);
        } finally {
            $this->isReading = false;
        }
        $names = explode(',', $match['names'][0]);
        $binary = array_intersect(
            array_map(fn (string $name) => $this->columnKinds->of($name, $kinds), $names),
            [ColumnKinds::BINARY, ColumnKinds::LONG_BINARY]
        );
        if (!$binary) {
            return $sql;
        }
        $rows = preg_replace_callback(
            "/\\(\\s*$value(?:\\s*,\\s*$value)*\\s*\\)/i",
            static function (array $row) use ($binary, $value): string {
                $position = 0;
                return (string) preg_replace_callback(
                    "/$value/i",
                    static function (array $item) use ($binary, &$position): string {
                        $kind = $binary[$position++] ?? null;
                        if ($kind === null || strtolower($item[0]) === 'null') {
                            return $item[0];
                        }
                        $bytes = "utl_raw.cast_to_raw($item[0])";
                        return $kind === ColumnKinds::LONG_BINARY ? "to_blob($bytes)" : $bytes;
                    },
                    $row[0]
                );
            },
            $match['rows'][0]
        );
        return substr($sql, 0, $match['rows'][1]) . $rows;
    }

    /**
     * Turn the texts that are compared with binary columns into binary values
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     */
    public function compare(string $sql, callable $describe): string
    {
        if ($this->isReading || !preg_match(self::COMPARISON, $sql)) {
            return $sql;
        }
        $this->isReading = true;
        try {
            $kinds = $this->columnKinds->read($sql, $describe);
        } finally {
            $this->isReading = false;
        }
        if (!in_array(ColumnKinds::BINARY, $kinds[''], true)) {
            return $sql;
        }
        return (string) preg_replace_callback(
            self::COMPARISON,
            function (array $match) use ($kinds): string {
                if ($this->columnKinds->of($match[1], $kinds) !== ColumnKinds::BINARY) {
                    return $match[0];
                }
                // Only a list in brackets has more than one value
                $isList = str_ends_with(rtrim($match[2]), '(');
                return $match[1] . $match[2]
                    . preg_replace('/' . self::VALUE . '/', 'utl_raw.cast_to_raw($0)', $match[3], $isList ? -1 : 1);
            },
            $sql
        );
    }
}

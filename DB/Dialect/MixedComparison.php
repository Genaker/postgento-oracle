<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Comparisons of numbers with texts.
 *
 * In MySQL the number 5 can be compared with '', and '' is 0 then. Oracle ends such a query with an error. The query is
 * corrected only after this error, so all others cost nothing.
 */
class MixedComparison
{
    private const NAME = '(?:["`]?\w+["`]?\s*\.\s*)?["`]?[a-zA-Z_]\w*["`]?';

    private const VALUE = '(?:\'(?:[^\']|\'\')*\'|chr\(0\)|\?|:\w+|-?\d+(?:\.\d+)?)';

    public function __construct(private readonly ColumnKinds $columnKinds)
    {
    }

    /**
     * Correct a query
     *
     * @param callable $describe Gives the columns of a table, or an empty array
     * @return array{string, array} The query and its parameters
     */
    public function correct(string $sql, array $bind, callable $describe): array
    {
        $types = $this->columnKinds->read($sql, $describe);
        $names = self::NAME;
        $values = self::VALUE;
        $sql = (string) preg_replace_callback(
            "/(?<![\\w.\"`])($names)(\\s*(?:=|<>|!=|<=|>=|<|>)\\s*)($names)(?![\\w.\"`(])/",
            function (array $match) use ($types): string {
                $first = $this->columnKinds->of($match[1], $types);
                $second = $this->columnKinds->of($match[3], $types);
                return match (true) {
                    $first === 'number' && $second === 'text' => 'to_char(' . $match[1] . ')' . $match[2] . $match[3],
                    $first === 'text' && $second === 'number' => $match[1] . $match[2] . 'to_char(' . $match[3] . ')',
                    default => $match[0],
                };
            },
            $sql
        );
        $changed = $bind;
        $sql = (string) preg_replace_callback(
            "/(?<![\\w.\"`])($names)(\\s*(?:=|<>|!=|<=|>=|<|>)\\s*|\\s+(?:NOT\\s+)?IN\\s*\\(\\s*)($values(?:\\s*,\\s*$values)*)/i",
            function (array $match) use ($types, $sql, $bind, &$changed, $values): string {
                $kind = $this->columnKinds->of($match[1][0], $types);
                if ($kind === null) {
                    return $match[0][0];
                }
                $position = $this->parameters(substr($sql, 0, $match[3][1]));
                $list = preg_replace_callback(
                    "/$values/",
                    function (array $value) use ($kind, $bind, &$changed, &$position): string {
                        $value = $value[0];
                        if ($value === '?' || $value[0] === ':') {
                            $key = $value === '?' ? $position++ : (isset($bind[$value]) ? $value : substr($value, 1));
                            if ($kind === 'number' && is_string($bind[$key] ?? null)) {
                                $changed[$key] = $this->number($bind[$key]);
                            }
                            return $value;
                        }
                        if ($value === EmptyText::SQL) {
                            return $kind === 'number' ? "'0'" : $value;
                        }
                        if ($kind === 'number') {
                            return $value[0] === "'" ? "'" . $this->number(substr($value, 1, -1)) . "'" : $value;
                        }
                        return $value[0] === "'" ? $value : "'$value'";
                    },
                    $match[3][0]
                );
                return $match[1][0] . $match[2][0] . $list;
            },
            $sql,
            flags: PREG_OFFSET_CAPTURE
        );
        return [$this->cases($sql, $types), $changed];
    }

    /**
     * Correct CASE number WHEN 'text' THEN
     */
    private function cases(string $sql, array $types): string
    {
        $kind = null;
        return (string) preg_replace_callback(
            '/\bcase\s+(' . self::NAME . ')\s+(?=when\b)|\bcase\b|\bwhen\s+(\'(?:[^\']|\'\')*\'|-?\d+(?:\.\d+)?)(?=\s+then\b)/i',
            function (array $match) use ($types, &$kind): string {
                $value = $match[2] ?? null;
                if ($value === null) {
                    $kind = isset($match[1]) ? $this->columnKinds->of($match[1], $types) : null;
                    return $match[0];
                }
                return 'WHEN ' . match (true) {
                    $kind === ColumnKinds::NUMBER && $value[0] === "'" => $this->number(substr($value, 1, -1)),
                    $kind === ColumnKinds::TEXT && $value[0] !== "'" => "'$value'",
                    default => $value,
                };
            },
            $sql,
            flags: PREG_UNMATCHED_AS_NULL
        );
    }

    /**
     * The number that MySQL reads from a text
     */
    private function number(string $text): string
    {
        if (!preg_match('/^\s*([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)/i', $text, $match)) {
            return '0';
        }
        // A key like 569e2277752 is a number too large for Oracle
        return match (true) {
            (float) $match[1] >= 1e125 => '1e125',
            (float) $match[1] <= -1e125 => '-1e125',
            default => $match[1],
        };
    }

    /**
     * Count the parameters without a name
     */
    private function parameters(string $sql): int
    {
        return substr_count((string) preg_replace("/'(?:[^']|'')*'/", '', $sql), '?');
    }
}

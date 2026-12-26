<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Makes the text of a query ready for Oracle, in one pass and without changing its structure:
 *
 * - Magento writes names with quotes and without them, and Oracle reads a name without quotes in capital letters.
 *   So all names are in capital letters in the database, and results get back the letters that Magento wrote.
 * - '' is written as the character that stands for an empty text, see EmptyText.
 * - Names of parameters get a prefix, because :date or :size are reserved.
 */
class SqlText
{
    /** Reserved in Oracle, and in Magento names of columns that can be written without quotes */
    private const RESERVED_COLUMNS = '/^(?:access|comment|date|file|increment|initial|level|mode|number|option|resource'
        . '|session|share|size|start|uid|user)$/';

    private const TOKENS = '/(?<text>\'[^\']*+(?:\'\'[^\']*+)*+\')|(?:"(?=[^"]*+")|`(?=[^`]*+`))(?<name>[^"`]*+)["`]|(?<![:\w]):(?<parameter>\w+)'
        . '|(?<![\w$#:])(?<word>[a-zA-Z_][\w$#]*+)(?<call>\s*\()?(?<dot>\.)?/';

    /**
     * Prepare the query
     *
     * @return array{string, array, array<string, string>} SQL, its parameters, and the names with other than small letters
     */
    public function prepare(string $sql, array $bind = []): array
    {
        $values = [];
        $isNamed = $bind && !is_int(key($bind));
        foreach ($isNamed ? $bind : [] as $name => $value) {
            $values[ltrim((string) $name, ':')] = $value;
        }
        $used = $names = [];
        $sql = preg_replace_callback(
            self::TOKENS,
            function (array $match) use ($values, &$used, &$names): string {
                if ($match['text'] !== null) {
                    return $match['text'] === "''" ? EmptyText::SQL : $match['text'];
                }
                if ($match['parameter'] !== null) {
                    if (!array_key_exists($match['parameter'], $values)) {
                        return $match[0];
                    }
                    $used[':p_' . $match['parameter']] = $values[$match['parameter']];
                    return ':p_' . $match['parameter'];
                }
                $name = $match['name'] ?? $match['word'];
                if ($name !== strtolower($name) && ($match['name'] !== null || $name !== strtoupper($name))) {
                    $names[strtoupper($name)] = $name;
                }
                if ($match['name'] !== null) {
                    return Name::quote($name);
                }
                if ($match['dot'] !== null) {
                    // An alias can be any word, "values" for example.
                    return Name::quote($name) . '.';
                }
                return $match['call'] === null && preg_match(self::RESERVED_COLUMNS, $name) ? Name::quote($name) : $match[0];
            },
            $sql,
            flags: PREG_UNMATCHED_AS_NULL
        );
        // MySQL does not mind a value that is not in the query.
        return [$sql, $isNamed ? $used : $bind, $names];
    }
}

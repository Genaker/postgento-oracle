<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Writes a long list of ids as one value
 *
 * Oracle looks at every value of `product_id IN (1, 2, ...)` while it prepares a query, again for each table that is
 * joined by the same column. The index of categories spent 43 of its 44 seconds on that. A JSON list is one value.
 */
class LongLists
{
    /** Shorter lists are prepared quickly, and Oracle guesses better how many rows they find */
    private const LONG = 50;

    /** A text in a query has at most 32767 bytes */
    private const MAX_LENGTH = 32000;

    /**
     * Get the query of the list, null if it has to stay as it is
     */
    public function select(string $text, mixed $values): ?string
    {
        if (!is_array($values) || count($values) <= self::LONG || !preg_match('/\bIN\s*\(\s*\?\s*\)[\s)]*$/i', $text)
            || substr_count($text, '?') !== 1
        ) {
            return null;
        }
        $isNumber = true;
        foreach ($values as $value) {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value) && strlen($value) < 20)) {
                return null;
            }
            $isNumber = $isNumber && is_int($value);
        }
        // Numbers in quotes stay texts: the column can be a text too, and 007 is not 7 there.
        $quote = $isNumber ? '' : '"';
        $type = $isNumber ? 'number(20)' : 'varchar2(20)';
        $selects = [];
        $list = '';
        foreach ($values as $value) {
            if (strlen($list) > self::MAX_LENGTH - 30) {
                $selects[] = $list;
                $list = '';
            }
            $list .= ($list === '' ? '' : ',') . $quote . $value . $quote;
        }
        $selects[] = $list;
        return implode(' union all ', array_map(
            static fn (string $list) => "select of_list from json_table('[$list]', '$[*]' columns (of_list $type path '$'))",
            $selects
        ));
    }
}

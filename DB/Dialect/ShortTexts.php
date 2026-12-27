<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Reads long texts (CLOB) that are not really long together with the other values.
 *
 * The driver asks Oracle for each CLOB separately, which takes about 2 milliseconds for each value. So a text of up to
 * 8,000 letters is returned as VARCHAR2. A longer one comes as CLOB in one more column at the end, nothing is cut.
 */
class ShortTexts
{
    /** 4 bytes for a letter at most, and VARCHAR2 takes 32,767 bytes */
    private const LETTERS = 8000;

    /**
     * Get the query that returns the texts in both ways, null if this one has to stay as it is
     *
     * @param string[] $names The columns of the result in their order
     * @param int[] $texts The positions of the long texts
     */
    public function together(string $sql, array $names, array $texts): ?string
    {
        if (!$texts || count(array_unique($names)) !== count($names) || !preg_match('/^[\s(]*(?:select|with)\b/i', $sql)
            || preg_match('/\bfor\s+update\b/i', $sql) || str_contains(implode('', $names), '"')
        ) {
            return null;
        }
        $columns = $long = [];
        foreach ($names as $position => $name) {
            $column = "\"$name\"";
            if (in_array($position, $texts, true)) {
                // TO_CHAR of a CLOB without letters is null
                $isShort = "dbms_lob.getlength($column) <= " . self::LETTERS;
                $columns[] = "case when $isShort then coalesce(to_char($column), " . EmptyText::SQL . ") end $column";
                $long[] = "case when $isShort then null else $column end \"LONG#$position\"";
            } else {
                $columns[] = $column;
            }
        }
        return 'select ' . implode(', ', [...$columns, ...$long]) . " from ($sql\n)";
    }
}

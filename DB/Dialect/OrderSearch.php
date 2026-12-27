<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * The search field of the order list
 *
 * Magento looks for a part of the text in four columns. Oracle has to read the whole table for that and compares without
 * regard to the letter case four times. Here one small index has the four texts together in small letters.
 *
 * It is an ordinary index. Oracle Text finds a rare word faster, but common names more slowly, needs 25 times the space and
 * makes each saved order wait for its index.
 */
class OrderSearch
{
    private const TABLE = 'sales_order_grid';
    private const COLUMNS = ['increment_id', 'billing_name', 'shipping_name', 'customer_email'];
    private const INDEX = '_SEARCH';

    /** Between the texts, so that the end of one and the start of the next are not found together */
    private const SEPARATOR = '||chr(1)||';

    private const CONDITION = '(?:["`]?(\w+)["`]?\s*\.\s*)?["`]?(\w+)["`]?\s+like\s+(\'(?:[^\']|\'\')*\')(\s+escape\s+\'\\\\\')?';

    /**
     * Search in the four texts at once
     */
    public function together(string $sql): string
    {
        if (stripos($sql, self::TABLE) === false || stripos($sql, ' like ') === false) {
            return $sql;
        }
        $one = '(?:\(\s*' . self::CONDITION . '\s*\)|' . self::CONDITION . ')';
        // Only if nothing else is in the same brackets
        $all = "/(?<=\\()\\s*$one(?:\\s+or\\s+$one){" . (count(self::COLUMNS) - 1) . '}\s*(?=\))/i';
        $result = (string) preg_replace_callback(
            $all,
            fn (array $match): string => $this->condition($match[0], $sql) ?? $match[0],
            $sql
        );
        // With shared cursors Oracle takes the 1 in the expression for a parameter and does not find the index
        return $result === $sql ? $sql : (string) preg_replace('/\bselect\b/i', '$0 /*+ cursor_sharing_exact */', $result, 1);
    }

    /**
     * Create the index if it is not there. Magento does not know it, so it stays when the tables are changed.
     */
    public function createIndex(AdapterInterface $adapter, string $table): void
    {
        $name = strtoupper($table);
        $count = $adapter->getConnection()->query(sprintf(
            "select count(*) from user_tab_columns where table_name = '%s' and lower(column_name) in ('%s')"
            . " and not exists (select 1 from user_indexes where index_name = '%s')",
            $name,
            implode("', '", self::COLUMNS),
            $name . self::INDEX
        ))->fetchColumn();
        if ((int) $count === count(self::COLUMNS)) {
            $adapter->getConnection()->exec(sprintf(
                'create index %s on %s (%s)',
                Name::quote($name . self::INDEX),
                Name::quote($name),
                strtoupper($this->texts(''))
            ));
        }
    }

    /**
     * Get the name of the table in Magento without the prefix
     */
    public function tableName(): string
    {
        return self::TABLE;
    }

    private function condition(string $conditions, string $sql): ?string
    {
        preg_match_all('/' . self::CONDITION . '/i', $conditions, $parts, PREG_SET_ORDER);
        $columns = array_map('strtolower', array_column($parts, 2));
        sort($columns);
        $expected = self::COLUMNS;
        sort($expected);
        [, $alias, , $pattern] = $parts[0];
        foreach ($parts as $part) {
            if ($part[1] !== $alias || $part[3] !== $pattern || ($part[4] ?? '') !== ($parts[0][4] ?? '')) {
                return null;
            }
        }
        // "%" inside would find the start in one text and the end in another
        $isPart = preg_match("/^'%((?:[^%_\\\\\\\\]|\\\\\\\\[%_\\\\\\\\])*)%'$/su", $pattern);
        $table = '/\b(?:from|join)\s+["`]?\w*' . self::TABLE . '["`]?'
            . ($alias === '' ? '' : '\s+(?:as\s+)?["`]?' . $alias . '["`]?(?!\w)') . '/i';
        $isEscaped = ($parts[0][4] ?? '') !== '' || !str_contains($pattern, '\\');
        if ($columns !== $expected || !$isPart || !$isEscaped || !preg_match($table, $sql)) {
            return null;
        }
        return $this->texts($alias === '' ? '' : '"' . $alias . '".') . " LIKE lower($pattern)" . ($parts[0][4] ?? '');
    }

    /**
     * The names are in small letters, as Magento writes them: capital ones would come back in the result, see SqlText
     */
    private function texts(string $prefix): string
    {
        return 'lower(' . implode(self::SEPARATOR, array_map(
            static fn (string $column): string => $prefix . '"' . $column . '" collate binary',
            self::COLUMNS
        )) . ')';
    }
}

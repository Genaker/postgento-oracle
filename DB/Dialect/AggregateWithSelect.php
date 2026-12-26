<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Oracle does not take SELECT COUNT(*) / (SELECT ...) FROM table: a select in brackets beside an aggregate.
 * The aggregates are counted in an inner select, and the rest is done with their results.
 */
class AggregateWithSelect
{
    private const TEXT = '\'(?:[^\']|\'\')*\'';
    /** Whatever stands in brackets */
    private const BRACKETS = '(?<brackets>\((?:[^()\']|' . self::TEXT . '|(?&brackets))*\))';
    private const QUERY = '/^\s*SELECT\s(?<columns>(?:[^()\']|' . self::TEXT . '|' . self::BRACKETS . ')+?)\s(?<from>FROM\s.*)$/is';
    private const PARTS = '/' . self::TEXT . '(*SKIP)(*FAIL)'
        . '|\(\s*SELECT\b(?:[^()\']|' . self::TEXT . '|' . self::BRACKETS . ')*\)(*SKIP)(*FAIL)'
        . '|\b(?:COUNT|SUM|MIN|MAX|AVG|LISTAGG|ANY_VALUE)\s*(?&brackets)(?:\s*WITHIN\s+GROUP\s*(?&brackets))?/i';

    /**
     * Correct a query, the same text is returned if it is something else
     */
    public function correct(string $sql): string
    {
        if (!preg_match(self::QUERY, $sql, $match) || preg_match('/\bGROUP\s+BY\b/i', $match['from'])) {
            return $sql;
        }
        $aggregates = [];
        $columns = preg_replace_callback(self::PARTS, static function (array $part) use (&$aggregates): string {
            $name = '"aggregate_' . count($aggregates) . '"';
            $aggregates[] = "$part[0] AS $name";
            return $name;
        }, $match['columns']);
        // The order of the parameters must stay
        if (!$aggregates || str_contains(implode($aggregates), '?')) {
            return $sql;
        }
        return "SELECT $columns FROM (SELECT " . implode(', ', $aggregates) . " $match[from]) \"aggregates\"";
    }
}

<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Magento asks MySQL some things in ways that only MySQL knows. This class asks Oracle the same.
 */
class MysqlStatements
{
    /** Where createTrigger() leaves the text of the trigger as Magento wrote it */
    public const ORIGINAL = '/*MAGENTO*/';

    private const POSSIBLE = '/^\s*(?:SET|SHOW|OPTIMIZE|ANALYZE|EXPLAIN)\s|^\s*SELECT\s+(?:@@|(?:CURRENT_USER|VERSION|DATABASE)\s*\()'
        . '|\binformation_schema\b/i';

    private const TRIGGERS = <<<'SQL'
        select t.trigger_name, lower(t.table_name) table_name, regexp_substr(t.trigger_type, '^\w+') moment,
            t.triggering_event, (
                select case when instr(s.body, '/*MAGENTO ') = 0 then 'NOT FROM MAGENTO' else substr(s.body,
                    instr(s.body, '/*MAGENTO ') + 10, instr(s.body, ' MAGENTO*/') - instr(s.body, '/*MAGENTO ') - 10) end
                from (select listagg(u.text) within group (order by u.line) body from user_source u
                    where u.name = t.trigger_name and u.type = 'TRIGGER') s
            ) statements
        from user_triggers t where t.trigger_name not like 'TRG_ON_UPDATE_%'
        SQL;

    /** The table of MySQL with all triggers */
    private const LIST_OF_TRIGGERS = 'select lower(trigger_name) TRIGGER_NAME, statements ACTION_STATEMENT, moment ACTION_TIMING,'
        . ' triggering_event EVENT_MANIPULATION, table_name EVENT_OBJECT_TABLE,'
        . " lower(sys_context('USERENV', 'SESSION_USER')) TRIGGER_SCHEMA, lower(sys_context('USERENV', 'SESSION_USER')) EVENT_OBJECT_SCHEMA,"
        . " sys_context('USERENV', 'SESSION_USER') DEFINER from (" . self::TRIGGERS . ')';

    /**
     * Get the rows that a query counts: it has to read them, though its result is one number
     */
    private function countedRows(string $select): string
    {
        return (string) preg_replace('/^\s*SELECT\s+COUNT\s*\([^()]*\)(?:\s+AS\s+["`]?\w+["`]?)?\s+(?=FROM\b)/i', 'SELECT 1 ', $select);
    }

    /**
     * Translate a statement. Any other one is given back as it is.
     */
    public function translate(string $sql): string
    {
        if (!preg_match(self::POSSIBLE, $sql)) {
            return $sql;
        }
        $sql = trim($sql, "; \n\r\t");
        $like = preg_match('/\bLIKE\s+([\'"])(.*?)\1/i', $sql, $match) ? $match[2] : '%';
        $like = "'" . str_replace("'", "''", $like) . "'";
        return match (true) {
            // Settings of a MySQL connection
            (bool) preg_match('/^(?:SET|OPTIMIZE|ANALYZE)\s/i', $sql) => 'select 1 from dual',
            // Limits of memory for temporary tables, which indexers ask for. Oracle has none, so a large number.
            (bool) preg_match('/^SELECT\s+@@/i', $sql) => 'select 1073741824 from dual',
            (bool) preg_match('/^SELECT\s+CURRENT_USER\s*\(/i', $sql) => "select sys_context('USERENV', 'SESSION_USER') from dual",
            (bool) preg_match('/^SELECT\s+DATABASE\s*\(/i', $sql) => "select lower(sys_context('USERENV', 'SESSION_USER')) from dual",
            (bool) preg_match('/^SELECT\s+VERSION\s*\(/i', $sql)
                => "select version_full from product_component_version where rownum = 1",
            // Magento reads only how many rows a list has
            (bool) preg_match('/^EXPLAIN\s+(SELECT\b.*)$/is', $sql, $match)
                => 'select count(*) "rows" from (' . $this->countedRows($match[1]) . ')',
            (bool) preg_match('/^SHOW\s+TRIGGERS\b/i', $sql) => 'select lower(trigger_name) "Trigger", table_name "Table"'
                . ' from (' . self::TRIGGERS . ") where table_name like $like escape '\\'",
            (bool) preg_match('/^SHOW\s+CREATE\s+TRIGGER\s+[`"]?(\w+)/i', $sql, $match)
                => "select 'CREATE TRIGGER ' || lower(trigger_name) || ' ' || moment || ' ' || triggering_event || ' ON '"
                . " || table_name || ' FOR EACH ROW BEGIN ' || statements || ' END' \"SQL Original Statement\""
                . ' from (' . self::TRIGGERS . ") where trigger_name = '" . strtoupper($match[1]) . "'",
            (bool) preg_match('/\binformation_schema"?\."?TRIGGERS\b/i', $sql)
                => $this->fromTriggers($sql),
            (bool) preg_match('/^SHOW\s+FULL\s+COLUMNS\s+FROM\s+[`"]?(\w+)/i', $sql, $match)
                => 'select lower(column_name) "Field", lower(data_type) "Type",'
                . " case when data_type in ('VARCHAR2', 'CLOB') then 'utf8mb4_general_ci' end \"Collation\" from user_tab_cols"
                . " where table_name = '" . strtoupper($match[1]) . "' and lower(column_name) like $like escape '\\'",
            (bool) preg_match('/^SHOW\s+TABLE\s+STATUS\b/i', $sql)
                => 'select lower(table_name) "Name", \'innodb\' "Engine", num_rows "Rows",'
                . ' \'utf8mb4_general_ci\' "Collation", \'\' "Comment" from user_tables'
                . " where lower(table_name) like $like escape '\\'",
            (bool) preg_match('/^SHOW\s+TABLES\b/i', $sql)
                => "select lower(table_name) from user_tables where lower(table_name) like $like escape '\\'",
            (bool) preg_match('/^SHOW\s+(?:SESSION\s+|GLOBAL\s+)?VARIABLES\b/i', $sql)
                => 'select null "Variable_name", null "Value" from dual where 1 = 0',
            default => $sql,
        };
    }

    /**
     * Read the list of triggers instead of the table of MySQL. A user of Oracle is the schema, so its name needs no check.
     */
    private function fromTriggers(string $sql): string
    {
        $sql = (string) preg_replace(
            '/(?:[\w`"]+\.)?[`"]?(?:TRIGGER|EVENT_OBJECT)_SCHEMA[`"]?\s*=\s*(\'(?:[^\']|\'\')*\'|\?|:\w+)/i',
            '$1 IS NOT NULL',
            $sql
        );
        return (string) preg_replace_callback(
            '/[`"]?information_schema[`"]?\.[`"]?TRIGGERS[`"]?(\s+AS\b|(?=\s+[`"]))?/i',
            static fn (array $match): string => '(' . self::LIST_OF_TRIGGERS . ')' . (isset($match[1]) ? '' : ' TRIGGERS'),
            $sql
        );
    }
}

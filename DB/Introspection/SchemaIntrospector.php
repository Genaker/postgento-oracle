<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Introspection;

use Genaker\OracleCompat\DB\Dialect\ColumnType;
use Genaker\OracleCompat\DB\Dialect\Name;
use Genaker\OracleCompat\DB\Dialect\TableSql;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Reads the structure of tables from the catalog of Oracle
 */
class SchemaIntrospector
{
    /**
     * "%s" is the condition for one table, or nothing for all of them
     *
     * The name of the annotation is an expression, so that Oracle finds annotations by their table. By the name it would
     * read those of all tables, three times slower.
     */
    private const COLUMNS = <<<'SQL'
        select c.table_name, c.column_name, c.data_type, c.data_default_vc, c.nullable, c.column_id, c.data_precision,
            c.data_scale, case when c.data_type = 'RAW' then c.data_length else c.char_length end chars,
            a.annotation_value annotation
        from user_tab_cols c
        left join user_annotations_usage a on a.object_name = c.table_name and a.column_name = c.column_name
            and a.object_type = 'TABLE' and lower(a.annotation_name) = 'magento'
        where c.hidden_column = 'NO' %s
        order by c.table_name, c.column_id
        SQL;

    private const INDEXES = <<<'SQL'
        select i.table_name, i.index_name, i.uniqueness, a.annotation_value columns_list
        from user_indexes i
        join user_annotations_usage a on a.object_name = i.index_name and a.object_type = 'INDEX'
            and a.annotation_name = 'MAGENTO'
        where 1 = 1 %s
        order by i.index_name
        SQL;

    /** Indexes that are only written down, see TableSql::index() */
    private const DECLARED = <<<'SQL'
        select a.object_name table_name, a.annotation_name index_name, a.annotation_value columns_list
        from user_annotations_usage a
        where a.object_type = 'TABLE' and a.column_name is null and a.annotation_name like 'INDEX:%%' %s
        SQL;

    private const PRIMARY = <<<'SQL'
        select k.table_name, k.constraint_name, n.column_name from user_constraints k
        join user_cons_columns n on n.constraint_name = k.constraint_name
        where k.constraint_type = 'P' %s
        order by k.table_name, n.position
        SQL;

    private const FOREIGN_KEYS = <<<'SQL'
        select k.table_name, k.constraint_name, n.column_name, r.table_name ref_table, m.column_name ref_column,
            k.delete_rule
        from user_constraints k
        join user_cons_columns n on n.constraint_name = k.constraint_name
        join user_constraints r on r.constraint_name = k.r_constraint_name
        join user_cons_columns m on m.constraint_name = r.constraint_name and m.position = n.position
        where k.constraint_type = 'R' %s
        order by k.constraint_name
        SQL;

    private const UPDATED = "select t.table_name, t.trigger_name from user_triggers t"
        . " where t.trigger_name like 'TRG_ON_UPDATE_%%' %s";

    public function __construct(private readonly ColumnType $types)
    {
    }

    /**
     * Get the names of all tables
     */
    public function tables(AdapterInterface $adapter): array
    {
        return array_map(
            'strtolower',
            $adapter->fetchCol("select table_name from user_tables where temporary = 'N' order by table_name")
        );
    }

    /**
     * Describe all tables at once
     *
     * @return array<string, array{columns: array, indexes: array, foreignKeys: array}>
     */
    public function schema(AdapterInterface $adapter): array
    {
        $result = [];
        $read = [
            'columns' => $this->readColumns($adapter),
            'indexes' => $this->readIndexes($adapter),
            'foreignKeys' => $this->readForeignKeys($adapter),
        ];
        foreach (array_keys($read['columns']) as $table) {
            $result[$table] = array_map(static fn (array $tables) => $tables[$table] ?? [], $read);
        }
        return $result;
    }

    /**
     * Describe the columns of a table as describeTable() of Magento does
     */
    public function columns(AdapterInterface $adapter, string $table): array
    {
        return $this->readColumns($adapter, $table)[$table] ?? [];
    }

    /**
     * Describe the indexes of a table
     */
    public function indexes(AdapterInterface $adapter, string $table): array
    {
        return $this->readIndexes($adapter, $table)[$table] ?? [];
    }

    /**
     * Describe the foreign keys of a table
     */
    public function foreignKeys(AdapterInterface $adapter, string $table): array
    {
        return $this->readForeignKeys($adapter, $table)[$table] ?? [];
    }

    /**
     * Read rows about one table or about all, by the name of the table
     */
    private function rows(AdapterInterface $adapter, string $sql, string $column, ?string $table): array
    {
        $result = [];
        $rows = $adapter->fetchAll(
            sprintf($sql, $table === null ? '' : "and $column = :of_table"),
            $table === null ? [] : ['of_table' => strtoupper($table)]
        );
        foreach ($rows as $row) {
            $result[strtolower($row['table_name'])][] = $row;
        }
        return $result;
    }

    /**
     * Read columns
     */
    private function readColumns(AdapterInterface $adapter, ?string $table = null): array
    {
        $result = $primary = $updated = [];
        foreach ($this->rows($adapter, self::PRIMARY, 'k.table_name', $table) as $name => $rows) {
            $primary[$name] = array_flip(array_map('strtolower', array_column($rows, 'column_name')));
        }
        foreach ($this->rows($adapter, self::UPDATED, 't.table_name', $table) as $name => $rows) {
            foreach ($rows as $row) {
                $updated[$name][strtolower(substr(Name::original($row['trigger_name']), strlen('TRG_ON_UPDATE_')))] = true;
            }
        }
        foreach ($this->rows($adapter, self::COLUMNS, 'c.table_name', $table) as $of => $rows) {
            foreach ($rows as $row) {
                $default = (string) $row['data_default_vc'];
                $isImplicit = str_contains((string) $row['annotation'], TableSql::IMPLICIT);
                $name = strtolower($row['column_name']);
                $position = $primary[$of][$name] ?? null;
                $result[$of][$name] = [
                    'SCHEMA_NAME' => null,
                    'TABLE_NAME' => $of,
                    'COLUMN_NAME' => $name,
                    'COLUMN_POSITION' => (int) $row['column_id'],
                    'DEFAULT' => $isImplicit ? null : $this->types->defaultFromDatabase($default),
                    'NULLABLE' => $row['nullable'] === 'Y',
                    'PRIMARY' => $position !== null,
                    'PRIMARY_POSITION' => $position === null ? null : $position + 1,
                    'IDENTITY' => $this->sequence($default) !== null,
                    'SEQUENCE' => $this->sequence($default),
                    'ON_UPDATE' => isset($updated[$of][$name]),
                ] + $this->types->fromDatabase($row);
            }
        }
        return $result;
    }

    /**
     * Read indexes. The key of the result is the name in capitals, as Magento expects it.
     */
    private function readIndexes(AdapterInterface $adapter, ?string $table = null): array
    {
        $result = [];
        foreach ($this->rows($adapter, self::PRIMARY, 'k.table_name', $table) as $of => $rows) {
            $columns = array_map('strtolower', array_column($rows, 'column_name'));
            $result[$of]['PRIMARY'] = $this->index('PRIMARY', $rows[0]['constraint_name'], $columns, 'primary');
        }
        foreach ($this->rows($adapter, self::INDEXES, 'i.table_name', $table) as $of => $rows) {
            foreach ($rows as $row) {
                $name = Name::original($row['index_name']);
                $result[$of][strtoupper($name)] = $this->index(
                    $name,
                    $row['index_name'],
                    explode(',', $row['columns_list']),
                    $row['uniqueness'] === 'UNIQUE' ? AdapterInterface::INDEX_TYPE_UNIQUE : AdapterInterface::INDEX_TYPE_INDEX
                );
            }
        }
        foreach ($this->rows($adapter, self::DECLARED, 'a.object_name', $table) as $of => $rows) {
            foreach ($rows as $row) {
                $name = substr($row['index_name'], strlen(TableSql::DECLARED));
                [$type, $columns] = explode(':', $row['columns_list']);
                $result[$of][strtoupper($name)] = $this->index($name, null, explode(',', $columns), $type);
            }
        }
        return $result;
    }

    /**
     * Describe an index. It has no relation if it is only written down.
     */
    private function index(string $name, ?string $relation, array $columns, string $type): array
    {
        return [
            'SCHEMA_NAME' => null,
            'KEY_NAME' => $name,
            'RELATION_NAME' => $relation,
            'COLUMNS_LIST' => $columns,
            'INDEX_TYPE' => $type,
            'INDEX_METHOD' => $type === AdapterInterface::INDEX_TYPE_FULLTEXT ? 'FULLTEXT' : 'BTREE',
            'type' => $type,
            'fields' => $columns,
        ];
    }

    /**
     * Read foreign keys
     */
    private function readForeignKeys(AdapterInterface $adapter, ?string $table = null): array
    {
        $result = [];
        foreach ($this->rows($adapter, self::FOREIGN_KEYS, 'k.table_name', $table) as $of => $rows) {
            foreach ($rows as $row) {
                $name = Name::original($row['constraint_name']);
                $result[$of][strtoupper((string) preg_replace('/^FK_/i', '', $name))] = [
                    'FK_NAME' => $name,
                    'RELATION_NAME' => $row['constraint_name'],
                    'SCHEMA_NAME' => null,
                    'TABLE_NAME' => $of,
                    'COLUMN_NAME' => strtolower($row['column_name']),
                    'REF_SHEMA_NAME' => null,
                    'REF_TABLE_NAME' => strtolower($row['ref_table']),
                    'REF_COLUMN_NAME' => strtolower($row['ref_column']),
                    'ON_DELETE' => $row['delete_rule'] === 'NO ACTION' ? '' : $row['delete_rule'],
                    'ON_UPDATE' => '',
                ];
            }
        }
        return $result;
    }

    /**
     * Get the sequence that gives the ids, from the default of a column
     */
    private function sequence(string $default): ?string
    {
        return preg_match('/"([^"]+)"\."?nextval"?\s*$/i', $default, $match) ? $match[1] : null;
    }
}

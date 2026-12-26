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
    private const COLUMNS = <<<'SQL'
        select c.column_name, c.data_type, c.data_default_vc, c.nullable, c.column_id, c.data_precision, c.data_scale,
            case when c.data_type = 'RAW' then c.data_length else c.char_length end chars, a.annotation_value annotation,
            p.position
        from user_tab_cols c
        left join user_annotations_usage a on a.object_name = c.table_name and a.column_name = c.column_name
            and a.object_type = 'TABLE' and a.annotation_name = 'MAGENTO'
        left join (
            select n.column_name, n.position from user_constraints k
            join user_cons_columns n on n.constraint_name = k.constraint_name
            where k.table_name = :of_key and k.constraint_type = 'P'
        ) p on p.column_name = c.column_name
        where c.table_name = :of_table and c.hidden_column = 'NO'
        order by c.column_id
        SQL;

    private const INDEXES = <<<'SQL'
        select i.index_name, i.uniqueness, a.annotation_value columns_list
        from user_indexes i
        join user_annotations_usage a on a.object_name = i.index_name and a.object_type = 'INDEX'
            and a.annotation_name = 'MAGENTO'
        where i.table_name = :of_table
        order by i.index_name
        SQL;

    private const PRIMARY = <<<'SQL'
        select k.constraint_name, n.column_name from user_constraints k
        join user_cons_columns n on n.constraint_name = k.constraint_name
        where k.table_name = :of_table and k.constraint_type = 'P' order by n.position
        SQL;

    private const FOREIGN_KEYS = <<<'SQL'
        select k.constraint_name, n.column_name, r.table_name ref_table, m.column_name ref_column, k.delete_rule
        from user_constraints k
        join user_cons_columns n on n.constraint_name = k.constraint_name
        join user_constraints r on r.constraint_name = k.r_constraint_name
        join user_cons_columns m on m.constraint_name = r.constraint_name and m.position = n.position
        where k.table_name = :of_table and k.constraint_type = 'R'
        order by k.constraint_name
        SQL;

    public function __construct(private readonly ColumnType $types)
    {
    }

    /**
     * Describe the columns as MySQL does
     */
    public function columns(AdapterInterface $adapter, string $table): array
    {
        $result = [];
        foreach ($adapter->fetchAll(self::COLUMNS, ['of_key' => strtoupper($table), 'of_table' => strtoupper($table)]) as $row) {
            $default = (string) $row['data_default_vc'];
            $isImplicit = str_contains((string) $row['annotation'], TableSql::IMPLICIT);
            $name = strtolower($row['column_name']);
            $result[$name] = [
                'SCHEMA_NAME' => null,
                'TABLE_NAME' => $table,
                'COLUMN_NAME' => $name,
                'COLUMN_POSITION' => (int) $row['column_id'],
                'DEFAULT' => $isImplicit ? null : $this->types->defaultFromDatabase($default),
                'NULLABLE' => $row['nullable'] === 'Y',
                'PRIMARY' => $row['position'] !== null,
                'PRIMARY_POSITION' => $row['position'] === null ? null : (int) $row['position'],
                'IDENTITY' => $this->sequence($default) !== null,
                'SEQUENCE' => $this->sequence($default),
            ] + $this->types->fromDatabase($row);
        }
        return $result;
    }

    /**
     * List the indexes as MySQL does
     */
    public function indexes(AdapterInterface $adapter, string $table): array
    {
        $result = [];
        $primary = $adapter->fetchPairs(
            'select column_name, constraint_name from (' . self::PRIMARY . ')',
            ['of_table' => strtoupper($table)]
        );
        if ($primary) {
            $result['PRIMARY'] = $this->index('PRIMARY', current($primary), array_map('strtolower', array_keys($primary)), 'primary');
        }
        foreach ($adapter->fetchAll(self::INDEXES, ['of_table' => strtoupper($table)]) as $row) {
            $name = Name::original($row['index_name']);
            $result[strtoupper($name)] = $this->index(
                $name,
                $row['index_name'],
                explode(',', $row['columns_list']),
                $row['uniqueness'] === 'UNIQUE' ? AdapterInterface::INDEX_TYPE_UNIQUE : AdapterInterface::INDEX_TYPE_INDEX
            );
        }
        return $result;
    }

    /**
     * Describe one index
     */
    private function index(string $name, string $relation, array $columns, string $type): array
    {
        return [
            'SCHEMA_NAME' => null,
            'KEY_NAME' => $name,
            'RELATION_NAME' => $relation,
            'COLUMNS_LIST' => $columns,
            'INDEX_TYPE' => $type,
            'INDEX_METHOD' => 'BTREE',
            'type' => $type,
            'fields' => $columns,
        ];
    }

    /**
     * List the foreign keys as MySQL does
     */
    public function foreignKeys(AdapterInterface $adapter, string $table): array
    {
        $result = [];
        foreach ($adapter->fetchAll(self::FOREIGN_KEYS, ['of_table' => strtoupper($table)]) as $row) {
            $name = Name::original($row['constraint_name']);
            $result[strtoupper((string) preg_replace('/^FK_/i', '', $name))] = [
                'FK_NAME' => $name,
                'RELATION_NAME' => $row['constraint_name'],
                'SCHEMA_NAME' => null,
                'TABLE_NAME' => $table,
                'COLUMN_NAME' => strtolower($row['column_name']),
                'REF_SHEMA_NAME' => null,
                'REF_TABLE_NAME' => strtolower($row['ref_table']),
                'REF_COLUMN_NAME' => strtolower($row['ref_column']),
                'ON_DELETE' => $row['delete_rule'] === 'NO ACTION' ? '' : $row['delete_rule'],
                'ON_UPDATE' => '',
            ];
        }
        return $result;
    }

    /**
     * Get the sequence that gives the ids of a column
     */
    private function sequence(string $default): ?string
    {
        return preg_match('/"([^"]+)"\."?nextval"?\s*$/i', $default, $match) ? $match[1] : null;
    }
}

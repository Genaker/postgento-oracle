<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;

/**
 * Builds the SQL of tables, columns and indexes
 */
class TableSql
{
    /** A column that Magento gave no default, though MySQL fills it with 0 or an empty text */
    public const IMPLICIT = 'implicit';

    public function __construct(private readonly ColumnType $types)
    {
    }

    /**
     * Build all statements for a table
     *
     * @return string[]
     */
    public function create(Table $table, bool $isTemporary = false): array
    {
        $indexes = [];
        foreach ($table->getIndexes() as $index) {
            $type = strtolower((string) ($index['TYPE'] ?? ''));
            $indexes[] = [$index['INDEX_NAME'], array_column(array_values($index['COLUMNS']), 'NAME'), $type];
        }
        return $this->createFrom(
            $table->getName(),
            array_map($this->types->fromDdl(...), array_values($table->getColumns())),
            $indexes,
            $isTemporary ? [] : $table->getForeignKeys(),
            $isTemporary
        );
    }

    /**
     * Build all statements for a table from descriptions of its columns
     */
    public function createFrom(string $name, array $columns, array $indexes, array $foreignKeys, bool $isTemporary): array
    {
        $before = $parts = $primary = [];
        foreach ($columns as $column) {
            $sequence = null;
            if ($column['IDENTITY']) {
                $sequence = Name::unique('SEQ_' . $name);
                $before[] = 'create sequence ' . Name::quote($sequence);
            }
            if ($column['PRIMARY']) {
                $primary[(int) $column['PRIMARY_POSITION']][] = $column['COLUMN_NAME'];
            }
            $parts[] = Name::quote($column['COLUMN_NAME']) . ' ' . $this->column($column, $sequence);
        }
        ksort($primary);
        if ($primary) {
            $parts[] = $this->primaryKey(array_merge(...$primary));
        }
        foreach ($foreignKeys as $key) {
            $parts[] = $this->foreignKey(
                $key['FK_NAME'],
                $key['COLUMN_NAME'],
                $key['REF_TABLE_NAME'],
                $key['REF_COLUMN_NAME'],
                (string) $key['ON_DELETE']
            );
        }
        $create = sprintf(
            'create %stable %s (%s)%s',
            $isTemporary ? 'global temporary ' : '',
            Name::quote($name),
            implode(', ', $parts),
            $isTemporary ? ' on commit preserve rows' : ''
        );
        $nullable = array_column($columns, 'NULLABLE', 'COLUMN_NAME');
        $after = [];
        foreach ($indexes as [$indexName, $indexColumns, $type]) {
            array_push($after, ...$this->index($name, $indexName, $indexColumns, $type, $nullable));
        }
        return [...$before, $create, ...$after];
    }

    /**
     * Build the definition of a column
     */
    public function column(array $column, ?string $sequence = null): string
    {
        $annotation = $this->types->annotation($column);
        $default = $this->types->defaultSql($column, $sequence);
        if ($default === '' && !$column['NULLABLE'] && !$column['PRIMARY']) {
            $default = $this->implicitDefault($column);
            $annotation .= ' ' . self::IMPLICIT;
        }
        return $this->types->sql($column) . $default . ($column['NULLABLE'] ? '' : ' not null')
            . sprintf(" annotations (%s '%s')", ColumnType::ANNOTATION, $annotation);
    }

    /**
     * What MySQL writes into a NOT NULL column that got no value
     */
    private function implicitDefault(array $column): string
    {
        $type = $column['DATA_TYPE'];
        return match (true) {
            in_array($type, ['timestamp', 'datetime', 'date'], true) => ' default current_timestamp',
            in_array($type, ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'json'], true)
                => ' default ' . EmptyText::SQL,
            str_contains($type, 'blob') => ' default empty_blob()',
            str_contains($type, 'binary') => " default hextoraw('00')",
            default => ' default 0',
        };
    }

    /**
     * Build the primary key
     */
    public function primaryKey(array $columns): string
    {
        return sprintf('constraint %s primary key (%s)', Name::quote(Name::unique('PRIMARY')), $this->names($columns));
    }

    /**
     * Build a foreign key. Oracle has no RESTRICT, but it does the same when nothing is written.
     */
    public function foreignKey(string $name, string $column, string $refTable, string $refColumn, string $onDelete): string
    {
        return sprintf(
            'constraint %s foreign key (%s) references %s (%s)%s',
            Name::quote(Name::unique($name)),
            Name::quote($column),
            Name::quote($refTable),
            Name::quote($refColumn),
            match (strtoupper($onDelete)) {
                AdapterInterface::FK_ACTION_CASCADE => ' on delete cascade',
                AdapterInterface::FK_ACTION_SET_NULL => ' on delete set null',
                default => '',
            }
        );
    }

    /**
     * Build an index. The names of the columns are kept as an annotation: Oracle hides them behind expressions.
     *
     * In MySQL (1, NULL) can be in a unique key many times, in Oracle once. So the other columns of a key are taken
     * only when no column is NULL, and a plain index stays for the search.
     */
    public function index(string $table, string $name, array $columns, string $type, array $nullable): array
    {
        if ($type === AdapterInterface::INDEX_TYPE_FULLTEXT) {
            return [];
        }
        $sql = "create %sindex %s on %s (%s) annotations (%s '%s')";
        $isUnique = $type === AdapterInterface::INDEX_TYPE_UNIQUE;
        $empty = array_values(array_filter($columns, static fn (string $column) => $nullable[$column] ?? false));
        $statements = [];
        $expressions = $this->names($columns);
        if ($isUnique && $empty && count($columns) > 1) {
            $statements[] = sprintf($sql, '', Name::quote(Name::unique($name)), Name::quote($table), $expressions, 'MAGENTO_SEARCH', '1');
            $condition = implode(' and ', array_map(static fn (string $column) => Name::quote($column) . ' is not null', $empty));
            $expressions = implode(', ', array_map(
                static fn (string $column) => "case when $condition then " . Name::quote($column) . ' end',
                $columns
            ));
        }
        $statements[] = sprintf(
            $sql,
            $isUnique ? 'unique ' : '',
            Name::quote(Name::unique($name)),
            Name::quote($table),
            $expressions,
            ColumnType::ANNOTATION,
            implode(',', $columns)
        );
        return $statements;
    }

    /**
     * Change the time by itself when a row is updated and nobody gave the column a value
     */
    public function updatedAutomatically(string $table, string $column): string
    {
        return sprintf(
            'create or replace trigger %s before update on %s for each row begin'
            . ' if not updating(\'%s\') then :new.%s := current_timestamp; end if; end;',
            Name::quote(Name::unique('TRG_ON_UPDATE_' . $column)),
            Name::quote($table),
            $column,
            Name::quote($column)
        );
    }

    /**
     * Get the name of the copy of a text column that a trigger can read
     */
    public function copyName(string $column): string
    {
        return substr($column, 0, 120) . '$copy';
    }

    /**
     * A trigger cannot read a column that is compared without letter case. This hidden copy takes no space.
     */
    public function addCopy(string $table, string $column): string
    {
        return sprintf(
            'alter table %s add (%s invisible generated always as (%s collate using_nls_comp) virtual)',
            Name::quote($table),
            Name::quote($this->copyName($column)),
            Name::quote($column)
        );
    }

    /**
     * Quote a list of names
     */
    public function names(array $names): string
    {
        return implode(', ', array_map(Name::quote(...), $names));
    }
}

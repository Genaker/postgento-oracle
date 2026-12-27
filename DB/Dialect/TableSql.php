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
    /** The beginning of annotations of a table with indexes that it does not really have */
    public const DECLARED = 'INDEX:';
    /**
     * Tables that number orders, invoices, shipments and credit memos. Oracle keeps the next 20 numbers of a sequence in
     * memory and loses them when the database stops suddenly, and accounting does not like missing invoices.
     */
    private const DOCUMENT_NUMBERS = '/(?:^|_)sequence_[a-z_]+_\d+$/i';

    public function __construct(private readonly ColumnType $types)
    {
    }

    /**
     * Run a change of the structure without a commit of the open transaction
     */
    public function inOwnTransaction(string $sql): string
    {
        // One literal of PL/SQL has at most 32,767 bytes
        $parts = array_map(
            static fn (string $part): string => "to_clob('" . str_replace("'", "''", $part) . "')",
            mb_str_split($sql, 4000)
        );
        return 'declare pragma autonomous_transaction; begin execute immediate ' . implode(' || ', $parts) . '; end;';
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
    public function createFrom(
        string $name,
        array $columns,
        array $indexes,
        array $foreignKeys,
        bool $isTemporary,
        int $start = 1
    ): array {
        $before = $parts = $primary = [];
        foreach ($columns as $column) {
            $sequence = null;
            if ($column['IDENTITY']) {
                $sequence = Name::unique('SEQ_' . $name);
                $before[] = 'create sequence ' . Name::quote($sequence) . ($start > 1 ? ' start with ' . $start : '')
                    . (preg_match(self::DOCUMENT_NUMBERS, $name) ? ' nocache' : '');
            }
            if ($column['PRIMARY']) {
                $primary[(int) $column['PRIMARY_POSITION']][] = $column['COLUMN_NAME'];
            }
            $parts[] = Name::quote($column['COLUMN_NAME']) . ' ' . $this->column($column, $sequence);
        }
        ksort($primary);
        $primary = array_merge(...$primary);
        // Unique keys come first: a plain index on the same columns is not created then, see index().
        usort($indexes, fn (array $first, array $second) => $this->position($first[2]) <=> $this->position($second[2]));
        if ($indexes && $indexes[0][2] === AdapterInterface::INDEX_TYPE_PRIMARY) {
            $primary = array_shift($indexes)[1];
        }
        if ($primary) {
            $parts[] = $this->primaryKey($primary);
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
        $present = [$primary];
        foreach ($indexes as [$indexName, $indexColumns, $type]) {
            array_push($after, ...$this->index($name, $indexName, $indexColumns, $type, $nullable, $present));
            $present[] = $type === AdapterInterface::INDEX_TYPE_FULLTEXT ? [] : $indexColumns;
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
    public function implicitDefault(array $column): string
    {
        $type = $column['DATA_TYPE'];
        return match (true) {
            in_array($type, ['timestamp', 'datetime', 'date'], true) => ColumnType::NOW,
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
     * The order in which indexes are created
     */
    private function position(string $type): int
    {
        $order = [AdapterInterface::INDEX_TYPE_PRIMARY, AdapterInterface::INDEX_TYPE_UNIQUE];
        $position = array_search($type, $order, true);
        return $position === false ? count($order) : $position;
    }

    /**
     * Forget an index that was only written down
     */
    public function forgetIndex(string $table, string $name): string
    {
        return sprintf('alter table %s annotations (drop %s)', Name::quote($table), Name::quote(self::DECLARED . $name));
    }

    /**
     * Build an index. The names of the columns are kept as an annotation: Oracle hides them behind expressions.
     *
     * In MySQL (1, NULL) can be in a unique key many times, in Oracle once. So the other columns of a key are taken
     * only when no column is NULL, and a plain index stays for the search.
     *
     * Oracle takes no second index on the same columns, and there are no fulltext indexes yet. Such an index is only
     * written down as an annotation of the table, so that Magento does not add it again at every setup:upgrade.
     *
     * @param array $present The columns of the indexes that the table has already
     */
    public function index(
        string $table,
        string $name,
        array $columns,
        string $type,
        array $nullable,
        array $present = []
    ): array {
        $isPresent = in_array($columns, $present, true);
        if ($type === AdapterInterface::INDEX_TYPE_FULLTEXT || ($isPresent && $type !== AdapterInterface::INDEX_TYPE_UNIQUE)) {
            return [sprintf(
                "alter table %s annotations (add or replace %s '%s:%s')",
                Name::quote($table),
                Name::quote(self::DECLARED . $name),
                $type,
                implode(',', $columns)
            )];
        }
        $sql = "create %sindex %s on %s (%s) annotations (%s '%s')";
        $isUnique = $type === AdapterInterface::INDEX_TYPE_UNIQUE;
        $empty = array_values(array_filter($columns, static fn (string $column) => $nullable[$column] ?? false));
        $statements = [];
        $expressions = $this->names($columns);
        if ($isUnique && $empty && count($columns) > 1) {
            if (!$isPresent) {
                $search = Name::quote(Name::unique($name));
                $statements[] = sprintf($sql, '', $search, Name::quote($table), $expressions, 'MAGENTO_SEARCH', '1');
            }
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
            . ' if not updating(\'%s\') then :new.%s := current_date; end if; end;',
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

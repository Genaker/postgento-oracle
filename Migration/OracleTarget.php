<?php

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength -- patterns and SQL are easier to read in one line
// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\Migration;

use Genaker\OracleCompat\DB\Dialect\Name;
use Genaker\OracleCompat\DB\Dialect\RowsSql;
use Genaker\OracleCompat\DB\Engine;
use Genaker\OracleCompat\DB\Setup\IndexTables;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * The new store on Oracle.
 *
 * Oracle commits at every change of a structure, so the copy cannot be undone as a whole. Each table is written in its own
 * transaction, and everything that is switched off for the copy is found in the catalog of the database. So after an error
 * the command can be started again, and it ends with the same result.
 */
class OracleTarget
{
    /** Tables with fewer rows are written as fast with their indexes */
    private const LARGE_TABLE = 2000;
    private const STATEMENTS_BETWEEN_COMMITS = 500;
    /** What hextoraw() takes: two digits for each byte */
    private const LONG_BINARY = 32000;
    private const PARENT_NOT_FOUND = 'ORA-02298';
    private const SETTINGS = 'core_config_data';
    private const SEARCH_SETTINGS = "scope = 'default' and regexp_like(path, '^catalog/search/(engine|(opensearch|elasticsearch[0-9]*)_.+)$')";

    /** @var \PDOStatement[] */
    private array $statements = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Engine $engine,
        private readonly RowsSql $rowsSql,
        private readonly IndexTables $indexTables
    ) {
    }

    /**
     * Whether this store works on Oracle
     */
    public function isOracle(): bool
    {
        return $this->engine->isOracle();
    }

    /**
     * Get the service and the user, which together are what MySQL calls a database
     */
    public function database(): string
    {
        return strtolower(implode('/', $this->rows("select sys_context('userenv', 'service_name'), user from dual")[0]));
    }

    /**
     * Get the name for the screen
     */
    public function title(): string
    {
        $version = $this->rows('select max(version_full) from product_component_version')[0][0];
        return 'Oracle ' . strtok((string) $version, '.') . ' ' . $this->database();
    }

    /**
     * Get the names of all tables without the prefix
     *
     * @return string[]
     */
    public function tables(): array
    {
        $prefix = strtolower($this->resourceConnection->getTablePrefix());
        $tables = [];
        foreach ($this->adapter()->listTables() as $name) {
            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $tables[] = substr($name, strlen($prefix));
            }
        }
        return $tables;
    }

    /**
     * Describe the columns of a table
     *
     * @return array<string, array>
     */
    public function columns(string $table): array
    {
        return $this->adapter()->describeTable($this->name($table));
    }

    /**
     * Whether the table has any rows
     */
    public function hasRows(string $table): bool
    {
        return (bool) $this->rows('select count(*) from ' . $this->relation($table) . ' where rownum = 1')[0][0];
    }

    /**
     * Create a table as it is in MySQL, or nothing at all
     */
    public function createTable(MysqlSource $source, string $table): void
    {
        $name = $this->name($table);
        try {
            $this->adapter()->createTable($source->definition($table, $name));
        } catch (\Throwable $e) {
            $this->adapter()->dropTable($name);
            throw $e;
        }
    }

    /**
     * Add a column as it is in MySQL
     */
    public function addColumn(MysqlSource $source, string $table, string $column): void
    {
        $this->adapter()->addColumn($this->name($table), $column, $source->columnDefinition($table, $column));
    }

    /**
     * Empty the tables and switch off what slows the copy down or depends on the order of the tables
     *
     * @param array<string, int> $tables About how many rows each table will get
     */
    public function prepare(array $tables): void
    {
        foreach ($this->rows("select table_name, constraint_name from user_constraints where constraint_type = 'R' and status = 'ENABLED'") as [$table, $key]) {
            $this->pdo()->exec(sprintf('alter table "%s" disable constraint "%s"', $table, $key));
        }
        foreach ($tables as $table => $rows) {
            $this->pdo()->exec('alter table ' . $this->relation($table) . ' disable all triggers');
            if ($table !== self::SETTINGS) {
                $this->clear($table);
            }
            if ($rows >= self::LARGE_TABLE) {
                $this->switchOffIndexes($table);
            }
        }
    }

    /**
     * Remove all rows
     */
    public function clear(string $table): void
    {
        $this->pdo()->exec('truncate table ' . $this->relation($table));
    }

    /**
     * Do not keep the indexes right during the copy. The unique ones have to stay.
     */
    private function switchOffIndexes(string $table): void
    {
        $indexes = $this->rows(
            "select index_name from user_indexes where uniqueness = 'NONUNIQUE' and index_type like '%NORMAL' and table_name = "
            . $this->pdo()->quote(strtoupper($this->name($table)))
        );
        foreach ($indexes as [$index]) {
            $this->pdo()->exec(sprintf('alter index "%s" unusable', $index));
        }
    }

    /**
     * Switch on what is off, also after an earlier copy that ended with an error
     *
     * @return string[] Foreign keys with rows that break them. They are checked only for new rows.
     */
    public function restore(Progress $progress): array
    {
        $indexes = $this->rows("select index_name from user_indexes where status = 'UNUSABLE' order by 1");
        $progress->step('Building indexes', count($indexes), 'indexes');
        foreach ($indexes as [$index]) {
            $progress->item(strtolower(Name::original($index)));
            $this->pdo()->exec(sprintf('alter index "%s" rebuild', $index));
            $progress->advance(1);
        }
        $keys = $this->rows(
            "select k.table_name, k.constraint_name, r.table_name from user_constraints k"
            . ' join user_constraints r on r.constraint_name = k.r_constraint_name'
            . " where k.constraint_type = 'R' and (k.status = 'DISABLED' or k.validated = 'NOT VALIDATED') order by 1, 2"
        );
        $progress->step('Checking links between tables', count($keys), 'links');
        $broken = [];
        foreach ($keys as [$table, $key, $parent]) {
            $progress->item(strtolower($table));
            $sql = sprintf('alter table "%s" enable %%s constraint "%s"', $table, $key);
            try {
                $this->pdo()->exec(sprintf($sql, 'validate'));
            } catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), self::PARENT_NOT_FOUND)) {
                    throw $e;
                }
                $this->pdo()->exec(sprintf($sql, 'novalidate'));
                $broken[] = strtolower($table . ': ' . Name::original($key) . ' to ' . $parent);
            }
            $progress->advance(1);
        }
        foreach ($this->rows("select distinct table_name from user_triggers where status = 'DISABLED'") as [$table]) {
            $this->pdo()->exec(sprintf('alter table "%s" enable all triggers', $table));
        }
        return $broken;
    }

    /**
     * Write the rows of a table and check them. If the check fails, the table is left empty.
     *
     * The settings are replaced in one transaction, so the address of the search engine is there also after an error.
     *
     * @param string $table
     * @param array[] $columns As columns() gives them, in the order of the values
     * @param iterable $rows
     * @param callable $check Throws an exception if the copy is not right
     * @return int Number of rows
     */
    public function copy(string $table, array $columns, iterable $rows, callable $check): int
    {
        $isSettings = $table === self::SETTINGS;
        $this->statements = [];
        $this->adapter()->beginTransaction();
        try {
            $search = $isSettings ? $this->searchSettings() : [];
            if ($isSettings) {
                $this->pdo()->exec('delete from ' . $this->relation($table));
            }
            $count = $this->write($table, $columns, $rows, !$isSettings);
            $check();
            if ($isSettings) {
                $this->writeSearchSettings($search);
            }
            $this->adapter()->commit();
        } catch (\Throwable $e) {
            $this->adapter()->rollBack();
            if (!$isSettings) {
                $this->clear($table);
            }
            throw $e;
        } finally {
            $this->statements = [];
        }
        return $count;
    }

    /**
     * Write the rows in pieces that fit into one parameter
     */
    private function write(string $table, array $columns, iterable $rows, bool $isCommitted): int
    {
        $encoder = new RowEncoder($this->rowsSql, $columns);
        $binary = array_keys(array_filter(
            array_values($columns),
            static fn (array $column) => str_contains($column['DATA_TYPE'], 'blob')
        ));
        $count = $size = $sent = 0;
        $lines = [];
        $send = function () use (&$lines, &$size, &$sent, $table, $columns, $isCommitted): void {
            if (!$lines) {
                return;
            }
            $this->writeJson($table, $columns, '[' . implode(',', $lines) . ']');
            $lines = [];
            $size = 0;
            if ($isCommitted && ++$sent % self::STATEMENTS_BETWEEN_COMMITS === 0) {
                $this->adapter()->commit();
                $this->adapter()->beginTransaction();
            }
        };
        foreach ($rows as $row) {
            $values = $encoder->encode($row);
            $count++;
            foreach ($binary as $position) {
                if (strlen((string) $values[$position]) > self::LONG_BINARY) {
                    $this->writeLongBinary($table, $columns, $values);
                    continue 2;
                }
            }
            $line = json_encode($values, JSON_THROW_ON_ERROR);
            if ($size + strlen($line) + 2 > RowsSql::PIECE) {
                $send();
            }
            $lines[] = $line;
            $size += strlen($line) + 1;
        }
        $send();
        return $count;
    }

    /**
     * Write some rows
     */
    private function writeJson(string $table, array $columns, string $json): void
    {
        [$source, $parameters] = $this->rowsSql->fromJson($columns, array_keys($columns), $json);
        $names = implode(', ', array_map(Name::quote(...), array_keys($columns)));
        $this->execute(sprintf('insert into %s (%s) select %2$s from (%s)', $this->relation($table), $names, $source), $parameters);
    }

    /**
     * Write a row with a binary value that does not fit into one parameter
     */
    private function writeLongBinary(string $table, array $columns, array $values): void
    {
        $declare = $before = $long = $others = $short = $parameters = [];
        foreach (array_keys($columns) as $i => $name) {
            if (!str_contains($columns[$name]['DATA_TYPE'], 'blob') || strlen((string) $values[$i]) <= self::LONG_BINARY) {
                $others[$name] = $columns[$name];
                $short[] = $values[$i];
                continue;
            }
            $pieces = str_split($values[$i], RowsSql::PIECE);
            $long[$name] = "b$i";
            $declare[] = "b$i blob;";
            $before[] = "dbms_lob.createtemporary(b$i, true);"
                . str_repeat(" dbms_lob.append(b$i, to_blob(hextoraw(?)));", count($pieces));
            array_push($parameters, ...$pieces);
        }
        // The other values go as one row of JSON
        [$source, $sent] = $this->rowsSql->fromJson($others, array_keys($others), json_encode([$short], JSON_THROW_ON_ERROR));
        $names = array_map(Name::quote(...), [...array_keys($others), ...array_keys($long)]);
        $selected = [...array_map(Name::quote(...), array_keys($others)), ...array_values($long)];
        $this->execute(
            sprintf(
                'declare %s begin %s insert into %s (%s) select %s from (%s); end;',
                implode(' ', $declare),
                implode(' ', $before),
                $this->relation($table),
                implode(', ', $names),
                implode(', ', $selected),
                $source
            ),
            [...$parameters, ...$sent]
        );
    }

    /**
     * Run a statement. The driver has to know the length of each parameter.
     */
    private function execute(string $sql, array $parameters): void
    {
        $statement = $this->statements[$sql] ??= $this->pdo()->prepare($sql);
        foreach (array_keys($parameters) as $i) {
            $statement->bindParam($i + 1, $parameters[$i], \PDO::PARAM_STR, strlen((string) $parameters[$i]) + 1);
        }
        $statement->execute();
    }

    /**
     * Count the rows and a total for each column
     *
     * @param string $table
     * @param array[] $columns
     * @return array<int, ?string>
     */
    public function totals(string $table, array $columns): array
    {
        $totals = ['count(*)'];
        foreach ($columns as $name => ['DATA_TYPE' => $type]) {
            $column = Name::quote($name);
            $totals[] = match (Totals::kind($type)) {
                Totals::SUM => "sum($column)",
                Totals::TEXT, Totals::LONG_TEXT
                    => "sum(case when $column is not null then nvl(length(replace($column, chr(0))), 0) end)",
                Totals::BYTES => str_contains($type, 'blob')
                    ? "sum(case when dbms_lob.getlength($column) = 1 and dbms_lob.substr($column, 1, 1) = hextoraw('00')"
                        . " then 0 else dbms_lob.getlength($column) end)"
                    : "sum(case when $column = hextoraw('00') then 0 else utl_raw.length($column) end)",
                default => "count($column)",
            };
        }
        return array_map(
            static fn ($value) => $value === null ? null : (string) $value,
            $this->rows('select ' . implode(', ', $totals) . ' from ' . $this->relation($table))[0]
        );
    }

    /**
     * Give new rows the same ids that MySQL would give
     */
    public function continueIds(string $table, ?int $nextId): void
    {
        foreach ($this->columns($table) as $name => $column) {
            if ($column['IDENTITY']) {
                $last = $this->rows(sprintf('select nvl(max(%s), 0) from %s', Name::quote($name), $this->relation($table)))[0][0];
                $this->pdo()->exec(sprintf(
                    'alter sequence %s restart start with %d',
                    Name::quote($column['SEQUENCE']),
                    max(1, (int) $nextId, (int) $last + 1)
                ));
            }
        }
    }

    /**
     * Mark the indexers as not ready, and let Oracle count the rows for its plans
     */
    public function finish(): void
    {
        $this->pdo()->exec('update ' . $this->relation('indexer_state') . " set status = 'invalid'");
        // They are empty now, and the indexers will fill them
        $this->indexTables->forgetStatistics($this->adapter());
        $this->pdo()->exec("begin dbms_stats.gather_schema_stats(user, options => 'GATHER AUTO'); end;");
        $this->adapter()->resetDdlCache();
    }

    /**
     * Read the settings of the search engine
     *
     * @return array<int, array{string, ?string}>
     */
    private function searchSettings(): array
    {
        return $this->rows('select path, value from ' . $this->relation(self::SETTINGS) . ' where ' . self::SEARCH_SETTINGS);
    }

    /**
     * Keep the search engine of the new store. The old one belongs to the old store.
     */
    private function writeSearchSettings(array $settings): void
    {
        if (!$settings) {
            return;
        }
        $table = $this->relation(self::SETTINGS);
        $this->pdo()->exec("delete from $table where " . self::SEARCH_SETTINGS);
        // The next numbers of the sequence can be among the copied ids
        $id = (int) $this->rows("select nvl(max(config_id), 0) from $table")[0][0];
        foreach ($settings as [$path, $value]) {
            $this->execute(
                "insert into $table (config_id, scope, scope_id, path, value) values (?, 'default', 0, ?, ?)",
                [(string) ++$id, $path, $value]
            );
        }
    }

    private function name(string $table): string
    {
        return $this->resourceConnection->getTableName($table);
    }

    private function relation(string $table): string
    {
        return Name::quote($this->name($table));
    }

    private function rows(string $sql): array
    {
        return $this->pdo()->query($sql)->fetchAll(\PDO::FETCH_NUM);
    }

    private function adapter(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    private function pdo(): \PDO
    {
        return $this->adapter()->getConnection();
    }
}

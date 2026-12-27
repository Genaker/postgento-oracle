<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration\Framework;

/**
 * Keeps the data of a database in a file and puts it back. The tables themselves stay as they are.
 */
class Dump
{
    public function __construct(private readonly \PDO $connection, private readonly string $file)
    {
    }

    /**
     * Write all rows, the next ids and the names of the triggers to the file
     */
    public function store(): void
    {
        $data = ['tables' => [], 'triggers' => $this->column('select trigger_name from user_triggers')];
        foreach ($this->tables() as $table) {
            $rows = [];
            foreach ($this->connection->query("select * from \"$table\"", \PDO::FETCH_ASSOC) as $row) {
                $rows[] = array_map(static fn ($value) => is_resource($value) ? stream_get_contents($value) : $value, $row);
            }
            $data['tables'][$table] = $rows;
        }
        $data['sequences'] = $this->sequences();
        // The file gets its name only when it is complete
        file_put_contents($this->file . '.new', serialize($data));
        rename($this->file . '.new', $this->file);
    }

    /**
     * Make the data the same as it was
     */
    public function restore(): void
    {
        $data = unserialize((string) file_get_contents($this->file), ['allowed_classes' => false]);
        foreach (array_diff($this->column('select trigger_name from user_triggers'), $data['triggers']) as $trigger) {
            $this->connection->exec("drop trigger \"$trigger\"");
        }
        foreach (array_diff($this->tables(), array_keys($data['tables'])) as $table) {
            $this->connection->exec("drop table \"$table\" cascade constraints purge");
        }
        $this->foreignKeys('disable');
        try {
            foreach (array_intersect($this->tables(), array_keys($data['tables'])) as $table) {
                if ($this->column("select 1 from \"$table\" fetch first 1 row only")) {
                    $this->connection->exec("truncate table \"$table\"");
                }
                $this->insert($table, $data['tables'][$table]);
            }
        } finally {
            $this->foreignKeys('enable');
        }
        foreach (array_intersect_key($data['sequences'], $this->sequences()) as $sequence => $next) {
            $this->connection->exec("alter sequence \"$sequence\" restart start with $next");
        }
    }

    private function insert(string $table, array $rows): void
    {
        if (!$rows) {
            return;
        }
        $names = '"' . implode('", "', array_keys($rows[0])) . '"';
        $statements = [];
        $this->connection->beginTransaction();
        foreach ($rows as $row) {
            $values = $places = [];
            foreach ($row as $value) {
                // One parameter takes at most 32,767 bytes
                $parts = strlen((string) $value) > 32000 ? mb_str_split($value, 8000) : [$value];
                $places[] = implode(' || ', array_fill(0, count($parts), count($parts) > 1 ? 'to_clob(?)' : '?'));
                array_push($values, ...$parts);
            }
            $sql = "insert into \"$table\" ($names) values (" . implode(', ', $places) . ')';
            $statements[$sql] ??= $this->connection->prepare($sql);
            foreach ($values as $key => $value) {
                $statements[$sql]->bindParam($key + 1, $values[$key], \PDO::PARAM_STR, strlen((string) $value) + 1);
            }
            $statements[$sql]->execute();
        }
        $this->connection->commit();
    }

    private function foreignKeys(string $change): void
    {
        $this->connection->exec("begin
            for c in (select table_name t, constraint_name n from user_constraints where constraint_type = 'R') loop
                execute immediate 'alter table \"' || c.t || '\" $change constraint \"' || c.n || '\"';
            end loop;
        end;");
    }

    /**
     * @return string[]
     */
    private function tables(): array
    {
        return $this->column("select table_name from user_tables where temporary = 'N'");
    }

    /**
     * @return string[] The next number of every sequence
     */
    private function sequences(): array
    {
        return $this->connection->query('select sequence_name, last_number from user_sequences')
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /**
     * @return string[]
     */
    private function column(string $sql): array
    {
        return $this->connection->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }
}

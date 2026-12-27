<?php

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength -- patterns and SQL are easier to read in one line

namespace Genaker\OracleCompat\Migration;

/**
 * Copies the rows of an old MySQL store to a new one that Magento has installed on Oracle.
 *
 * After an error the new store is not complete, and the copy starts from the beginning the next time.
 */
class Migrator
{
    private const ROWS_BETWEEN_REPORTS = 500;

    /**
     * @param MysqlSource $source
     * @param OracleTarget $target
     * @param CoreSchema $coreSchema
     * @param SkippedTables $skippedTables
     */
    public function __construct(
        private readonly MysqlSource $source,
        private readonly OracleTarget $target,
        private readonly CoreSchema $coreSchema,
        private readonly SkippedTables $skippedTables
    ) {
    }

    /**
     * Only reads both databases.
     *
     * @param string[] $skip
     * @return Plan
     */
    public function plan(array $skip = []): Plan
    {
        $plan = new Plan();
        $sourceTables = $this->source->tables();
        $targetTables = array_flip($this->target->tables());
        foreach ($sourceTables as $table => ['next_id' => $nextId, 'rows' => $rows]) {
            $reason = $this->skippedTables->reason($table, $skip);
            if ($reason !== null) {
                $plan->skip[$table] = $reason;
                continue;
            }
            $isNew = !isset($targetTables[strtolower($table)]);
            $old = $this->source->columns($table);
            $new = $isNew ? [] : $this->targetColumns($table, $old);
            $plan->copy[$table] = [
                'core' => $this->coreSchema->hasTable($table),
                'create' => $isNew,
                'add' => $isNew ? [] : array_keys(array_diff_key($old, $new)),
                'next_id' => $nextId,
                'rows' => $rows,
            ];
            $missing = array_filter(
                array_keys(array_diff_key($new, $old)),
                fn ($column) => $this->coreSchema->hasColumn($table, $column)
            );
            if ($missing) {
                $plan->notices[] = "$table: the old store has no " . implode(', ', $missing);
            }
        }
        foreach (array_keys(array_diff_key($targetTables, array_change_key_case($sourceTables))) as $table) {
            if ($this->coreSchema->hasTable($table) && $this->skippedTables->reason($table) === null) {
                $plan->notices[] = "$table: there is no such table in the old store";
            }
        }
        return $plan;
    }

    /**
     * Copy the tables and return the warnings
     *
     * @param Plan $plan
     * @param Progress $progress
     * @return array{rows: int, tables: int, warnings: string[]}
     */
    public function run(Plan $plan, Progress $progress): array
    {
        $warnings = [];
        $progress->step('Preparing the new store');
        $tables = $this->createMissing($plan, $warnings);
        $estimates = array_map(static fn (array $table) => $table['rows'], array_intersect_key($plan->copy, $tables));
        $existing = array_flip($this->target->tables());
        $cleared = array_diff(array_keys(array_intersect_key($plan->skip, $existing)), SkippedTables::KEPT);
        $this->target->prepare($estimates + array_fill_keys($cleared, 0));

        $progress->step('Copying ' . count($tables) . ' tables', array_sum($estimates), 'rows');
        $rows = 0;
        foreach ($tables as $table => $isCore) {
            try {
                $count = $this->copyTable($table, $progress);
            } catch (\Throwable $e) {
                $this->reportOrThrow($isCore, "$table was not copied", $e, $warnings);
                unset($tables[$table]);
                continue;
            }
            $rows += $count;
            $progress->resize($count - $estimates[$table]);
        }
        $progress->step('Checking that the old store has no new orders');
        if ($this->source->hasNewActivity()) {
            throw new \RuntimeException(
                'Orders, carts or customers were saved in the old store during the copy. Turn on its maintenance mode.'
            );
        }
        foreach ($this->target->restore($progress) as $foreignKey) {
            $warnings[] = "Some rows refer to rows that do not exist, as in the old store. $foreignKey";
        }
        $progress->step('Continuing the numbers of rows', count($tables), 'tables');
        foreach (array_keys($tables) as $table) {
            $this->target->continueIds($table, $plan->copy[$table]['next_id']);
            $progress->advance(1);
        }
        $progress->step('Collecting statistics');
        $this->target->finish();
        return ['rows' => $rows, 'tables' => count($tables), 'warnings' => $warnings];
    }

    /**
     * Create the tables and columns that the new store does not have
     *
     * @param Plan $plan
     * @param array $warnings
     * @return array<string, bool> Whether the table is a part of Magento, by name
     */
    private function createMissing(Plan $plan, array &$warnings): array
    {
        $failed = $this->createTables(array_keys(array_filter($plan->copy, static fn (array $table) => $table['create'])));
        $tables = [];
        foreach ($plan->copy as $table => ['core' => $isCore, 'add' => $columns]) {
            if (isset($failed[$table])) {
                $this->reportOrThrow($isCore, "$table was not created", $failed[$table], $warnings);
                continue;
            }
            foreach ($columns as $column) {
                try {
                    $this->target->addColumn($this->source, $table, $column);
                } catch (\Throwable $e) {
                    $isCoreColumn = $this->coreSchema->hasColumn($table, $column);
                    $this->reportOrThrow($isCoreColumn, "$table.$column was not added", $e, $warnings);
                }
            }
            $tables[$table] = $isCore;
        }
        return $tables;
    }

    /**
     * A table can refer to one that is created later, so the failed ones are tried again while others succeed.
     *
     * @param string[] $tables
     * @return array<string, \Throwable> Errors by table
     */
    private function createTables(array $tables): array
    {
        do {
            $failed = [];
            foreach ($tables as $table) {
                try {
                    $this->target->createTable($this->source, $table);
                } catch (\Throwable $e) {
                    $failed[$table] = $e;
                }
            }
            $isProgress = count($failed) < count($tables);
            $tables = array_keys($failed);
        } while ($failed && $isProgress);
        return $failed;
    }

    /**
     * Copy one table
     *
     * @param string $table
     * @param Progress $progress
     * @return int
     */
    private function copyTable(string $table, Progress $progress): int
    {
        $progress->item($table);
        $source = $this->source->columns($table);
        $columns = array_intersect_key($this->targetColumns($table, $source), $source);
        $source = array_replace($columns, array_intersect_key($source, $columns));
        return $this->target->copy(
            $table,
            $columns,
            $this->counted($this->source->read($table, $source), $progress),
            fn () => $this->compare($table, $columns)
        );
    }

    /**
     * Compare the number of rows and the totals of the columns
     *
     * @param string $table
     * @param array[] $columns
     * @return void
     */
    private function compare(string $table, array $columns): void
    {
        $differences = Totals::differences(
            $this->source->totals($table, $columns),
            $this->target->totals($table, $columns),
            array_keys($columns)
        );
        if ($differences) {
            throw new \RuntimeException('The copy differs. ' . implode('; ', $differences));
        }
    }

    /**
     * Describe the columns of the new table, with the names written as in the old one: Oracle has only capital letters
     *
     * @param string $table
     * @param array<string, string> $old Columns of the old table
     * @return array<string, array>
     */
    private function targetColumns(string $table, array $old): array
    {
        $names = array_combine(array_map('strtolower', array_keys($old)), array_keys($old));
        $columns = [];
        foreach ($this->target->columns($table) as $name => $column) {
            $columns[$names[$name] ?? $name] = $column;
        }
        return $columns;
    }

    /**
     * Report the progress while the rows are read
     *
     * @param iterable $rows
     * @param Progress $progress
     * @return \Generator
     */
    private function counted(iterable $rows, Progress $progress): \Generator
    {
        $count = 0;
        foreach ($rows as $row) {
            yield $row;
            if (++$count === self::ROWS_BETWEEN_REPORTS) {
                $progress->advance($count);
                $count = 0;
            }
        }
        $progress->advance($count);
    }

    /**
     * Stop at an error in a core table, otherwise add a warning
     *
     * @param bool $isCore
     * @param string $message
     * @param \Throwable $e
     * @param array $warnings
     * @return void
     */
    private function reportOrThrow(bool $isCore, string $message, \Throwable $e, array &$warnings): void
    {
        $message .= ': ' . strtok($e->getMessage(), "\n");
        if ($isCore) {
            throw new \RuntimeException($message, 0, $e);
        }
        $warnings[] = $message;
    }
}

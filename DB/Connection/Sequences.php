<?php
declare(strict_types=1);
// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\DB\Connection;

use Genaker\OracleCompat\DB\Dialect\Name;

/**
 * Gives ids to new rows, as AUTO_INCREMENT does in MySQL
 */
class Sequences
{
    /** @var array<string, int> The numbers that a sequence has surely passed */
    private array $passed = [];

    /**
     * Take several ids at once
     *
     * @return string[]
     */
    public function take(\PDO $connection, string $sequence, int $count): array
    {
        return $connection
            ->query(sprintf('select %s.nextval from dual connect by level <= %d', Name::quote($sequence), $count))
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Get the last id that this connection got, null if it got none
     */
    public function last(\PDO $connection, string $sequence): ?string
    {
        try {
            return (string) $connection->query(sprintf('select %s.currval from dual', Name::quote($sequence)))->fetchColumn();
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * Go on after an id that was written by hand.
     * The change is made in its own transaction: otherwise Oracle would commit the open one.
     */
    public function moveAfter(\PDO $connection, string $sequence, int $id): void
    {
        if (($this->passed[$sequence] ?? 0) >= $id) {
            return;
        }
        $connection->exec(sprintf(
            'declare pragma autonomous_transaction; n number; c number; begin'
            . " select last_number, cache_size into n, c from user_sequences where sequence_name = '%1\$s';"
            // Oracle keeps some numbers in memory, and last_number is the one after them: only the sequence itself knows
            // whether it has passed an id among them.
            . ' if n > %2$d and n - c <= %2$d then n := %3$s.nextval; end if;'
            . " if n <= %2\$d then execute immediate 'alter sequence %4\$s restart start with %5\$d'; end if; end;",
            str_replace("'", "''", strtoupper($sequence)),
            $id,
            Name::quote($sequence),
            str_replace("'", "''", Name::quote($sequence)),
            $id + 1
        ));
        $this->passed[$sequence] = $id;
    }

    /**
     * Start from 1 again
     */
    public function restart(\PDO $connection, string $sequence): void
    {
        $connection->exec(sprintf(
            "declare pragma autonomous_transaction; begin execute immediate 'alter sequence %s restart start with 1'; end;",
            str_replace("'", "''", Name::quote($sequence))
        ));
        unset($this->passed[$sequence]);
    }
}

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
            'declare pragma autonomous_transaction; n number; begin'
            . " select last_number into n from user_sequences where sequence_name = '%s';"
            . " if n <= %d then execute immediate 'alter sequence %s restart start with %d'; end if; end;",
            str_replace("'", "''", strtoupper($sequence)),
            $id,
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
        $connection->exec(sprintf('alter sequence %s restart start with 1', Name::quote($sequence)));
        unset($this->passed[$sequence]);
    }
}

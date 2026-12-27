<?php
declare(strict_types=1);

// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\DB\Connection;

/**
 * Knows whether another connection works with a temporary table
 *
 * In MySQL each connection has its own temporary tables. In Oracle only the rows are its own, and an empty table can be
 * dropped by anyone. So everyone who works with one holds a lock with its name, which ends with the connection.
 */
class TemporaryTables
{
    private const SHARED = 4;
    private const EXCLUSIVE = 6;
    private const SECONDS = 60;

    /**
     * Become the only one who works with the table, false if there are others
     */
    public function takeAlone(\PDO $connection, string $table): bool
    {
        return $this->lock($connection, $table, self::EXCLUSIVE, 0);
    }

    /**
     * Work with the table together with others, after the one who creates it now is ready
     */
    public function share(\PDO $connection, string $table): bool
    {
        return $this->lock($connection, $table, self::SHARED, self::SECONDS);
    }

    /**
     * Tell that this connection does not need the table any more
     */
    public function release(\PDO $connection, string $table): void
    {
        $this->call($connection, 'answer := sys.dbms_lock.release(id_of);', $table);
    }

    private function lock(\PDO $connection, string $table, int $mode, int $seconds): bool
    {
        // 4: this connection has the lock already, only its kind changes
        $answer = $this->call(
            $connection,
            "answer := sys.dbms_lock.request(id_of, $mode, $seconds);"
            . " if answer = 4 then answer := sys.dbms_lock.convert(id_of, $mode, $seconds); end if;",
            $table
        );
        if ($answer > 1) {
            throw new \Zend_Db_Exception("Oracle did not lock the temporary table $table, DBMS_LOCK answered $answer");
        }
        return $answer === 0;
    }

    private function call(\PDO $connection, string $code, string $table): int
    {
        $answer = 0;
        $name = strtoupper($table);
        $statement = $connection->prepare(
            "declare answer number; id_of number := sys.dbms_utility.get_hash_value("
            . "'TEMPORARY TABLE ' || user || '.' || :of_table, 0, 1073741823); begin $code :answer := answer; end;"
        );
        $statement->bindParam(':of_table', $name);
        $statement->bindParam(':answer', $answer, \PDO::PARAM_INT | \PDO::PARAM_INPUT_OUTPUT, 12);
        $statement->execute();
        return (int) $answer;
    }
}
